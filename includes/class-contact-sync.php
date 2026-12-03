<?php
/**
 * Apply inbound contact changes and run recorded outbound attempts.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WP_Error;
use WP_REST_Response;
use WP_User;

/** @phpstan-import-type Event from Event_Store */
final class Contact_Sync {

	private Event_Store $events;
	private CRM_Client $client;

	public function __construct( Event_Store $events, CRM_Client $client ) {
		$this->events = $events;
		$this->client = $client;
	}

	/** @param list<string> $tags Normalized CRM tags. */
	public function receive( string $event_id, string $email, string $status, array $tags ): WP_REST_Response|WP_Error {
		$claim = $this->events->claim( 'i:' . $event_id, 'inbound', 0, 'crm-webhook' );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}

		$duplicate = new WP_REST_Response(
			array(
				'processed' => false,
				'duplicate' => true,
				'event_id'  => $event_id,
			),
			200
		);
		if ( ! $claim['owned'] ) {
			return $duplicate;
		}

		$event = $claim['event'];
		if ( time() < (int) get_option( Schema::LEGACY_UNTIL ) && false !== get_transient( 'wprb_evt_' . md5( $event_id ) ) ) {
			return $this->events->finish( $event['id'], $event['attempt_token'], 'processed', 0, 200, 'legacy_duplicate' )
				? $duplicate : Event_Store::unavailable();
		}

		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof WP_User ) {
			if ( ! $this->events->finish( $event['id'], $event['attempt_token'], 'processed', 0, 202, 'user_not_found' ) ) {
				return Event_Store::unavailable();
			}
			return new WP_REST_Response(
				array(
					'processed' => false,
					'reason'    => 'user_not_found',
					'event_id'  => $event_id,
				),
				202
			);
		}

		$fields = array(
			'_wprb_crm_status'     => $status,
			'_wprb_crm_tags'       => $tags,
			'_wprb_last_event_id'  => $event_id,
			'_wprb_last_synced_at' => gmdate( 'c' ),
		);
		foreach ( $fields as $key => $value ) {
			if ( ! update_user_meta( $user->ID, $key, wp_slash( $value ) ) && get_user_meta( $user->ID, $key, true ) !== $value ) {
				$message = __( 'The WordPress contact could not be updated.', 'wp-rest-crm-sync-bridge' );
				if ( ! $this->events->finish( $event['id'], $event['attempt_token'], 'failed', $user->ID, 503, 'contact_update', 'wprb_contact_update', $message ) ) {
					return Event_Store::unavailable();
				}
				return new WP_Error( 'wprb_contact_update', $message, array( 'status' => 503 ) );
			}
		}

		if ( ! $this->events->finish( $event['id'], $event['attempt_token'], 'processed', $user->ID, 200, $status ) ) {
			return Event_Store::unavailable();
		}
		return new WP_REST_Response(
			array(
				'processed' => true,
				'duplicate' => false,
				'event_id'  => $event_id,
				'user_id'   => $user->ID,
				'status'    => $status,
			),
			200
		);
	}

	public function send( int $user_id ): WP_REST_Response|WP_Error {
		$request = $this->outbound_request( $user_id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$key   = 'wp-user-' . $user_id . '-' . wp_generate_uuid4();
		$claim = $this->events->claim( 'o:' . wp_generate_uuid4(), 'outbound', $user_id, $request['host'], $request['fingerprint'], $key );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
		if ( ! $claim['owned'] ) {
			return Event_Store::unavailable();
		}
		return $this->attempt( $claim['event'], $claim['event']['attempt_token'], $request['endpoint'], $request['body'] );
	}

	public function schedule_user_sync( int $user_id ): void {
		if ( $user_id < 1 || ! Settings::auto_sync_enabled() ) {
			return;
		}
		if ( false === wp_next_scheduled( Schema::ASYNC_SYNC_CRON, array( $user_id ) ) ) {
			wp_schedule_single_event( time(), Schema::ASYNC_SYNC_CRON, array( $user_id ) );
		}
	}

	public function run_scheduled_sync( int $user_id ): void {
		if ( $user_id > 0 && Settings::auto_sync_enabled() ) {
			$this->send( $user_id );
		}
	}

	public function retry( int $id ): WP_REST_Response|WP_Error {
		$event = $this->events->find( $id );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		if ( 'outbound' !== $event['direction'] || 'failed' !== $event['status'] || '' === $event['fingerprint'] ) {
			return new WP_Error( 'wprb_retry_conflict', __( 'Only failed outbound attempts can be retried.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 409 ) );
		}
		$request = $this->outbound_request( $event['user_id'] );
		if ( is_wp_error( $request ) || ! hash_equals( $event['fingerprint'], $request['fingerprint'] ) ) {
			return new WP_Error( 'wprb_retry_changed', __( 'The contact or destination changed. Start a new manual sync.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 409 ) );
		}
		$token = $this->events->retry( $event );
		return is_wp_error( $token ) ? $token : $this->attempt( $event, $token, $request['endpoint'], $request['body'] );
	}

	/** @return array{body: string, endpoint: string, host: string, fingerprint: string}|WP_Error */
	private function outbound_request( int $user_id ): array|WP_Error {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'wprb_user_not_found', __( 'The requested WordPress user does not exist.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 404 ) );
		}
		$body = wp_json_encode(
			array(
				'source'       => 'wordpress',
				'site_url'     => home_url(),
				'wp_user_id'   => $user->ID,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
				'roles'        => array_values( $user->roles ),
				'crm_status'   => (string) get_user_meta( $user->ID, '_wprb_crm_status', true ),
			)
		);
		if ( false === $body ) {
			return new WP_Error( 'wprb_encode_failed', __( 'The contact could not be encoded.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 500 ) );
		}

		$endpoint = Settings::value( 'endpoint' );
		$target   = Endpoint_Policy::parse( $endpoint );
		return array(
			'body'        => $body,
			'endpoint'    => $target['url'] ?? $endpoint,
			'host'        => $target['host'] ?? '',
			'fingerprint' => null === $target ? '' : hash( 'sha256', $target['url'] . "\n" . $body ),
		);
	}

	/** @param Event $event Claimed attempt. */
	private function attempt( array $event, string $token, string $endpoint, string $body ): WP_REST_Response|WP_Error {
		$result = $this->client->push_contact( $body, $endpoint, $event['idempotency_key'] );
		if ( is_wp_error( $result ) ) {
			$error    = $result->get_error_data();
			$upstream = is_array( $error ) && isset( $error['upstream_code'] ) ? (int) $error['upstream_code'] : null;
			if ( ! $this->events->finish( $event['id'], $token, 'failed', $event['user_id'], $upstream, 'outbound_contact', (string) $result->get_error_code(), $result->get_error_message() ) ) {
				return Event_Store::unavailable();
			}
			return $result;
		}

		if ( ! $this->events->finish( $event['id'], $token, 'processed', $event['user_id'], $result, 'outbound_contact' ) ) {
			return Event_Store::unavailable();
		}
		update_user_meta( $event['user_id'], '_wprb_last_pushed_at', gmdate( 'c' ) );
		return new WP_REST_Response(
			array(
				'synced'          => true,
				'user_id'         => $event['user_id'],
				'idempotency_key' => $event['idempotency_key'],
				'upstream_code'   => $result,
				'event_id'        => substr( $event['event_id'], 2 ),
			),
			200
		);
	}
}
