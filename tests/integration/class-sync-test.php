<?php
/**
 * WordPress REST, credential write-only behavior, and guarded HTTP integration.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

namespace CodexaWP\RestCrmBridge\Tests;

use CodexaWP\RestCrmBridge\Auth_Verifier;
use CodexaWP\RestCrmBridge\Contact_Sync;
use CodexaWP\RestCrmBridge\CRM_Client;
use CodexaWP\RestCrmBridge\Endpoint_Policy;
use CodexaWP\RestCrmBridge\Event_Store;
use CodexaWP\RestCrmBridge\Rest_Controller;
use CodexaWP\RestCrmBridge\Schema;
use CodexaWP\RestCrmBridge\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class Sync_Test extends WP_UnitTestCase {

	private const SECRET = 'integration-secret-used-only-on-test-fixtures';

	public function set_up(): void {
		parent::set_up();
		update_option( Settings::OPTION, array( 'webhook_secret' => self::SECRET ) );
	}

	public function test_authentication_precedes_json_validation_and_query_fields_are_ignored(): void {
		$now = (string) time();
		$bad = $this->webhook( '{ broken', $now, str_repeat( '0', 64 ) );
		self::assertSame( 401, $bad->get_status() );
		self::assertSame( 'wprb_invalid_signature', $bad->get_data()['code'] );
		self::assertSame( 400, $this->webhook( '{ broken', $now )->get_status() );
		self::assertSame( 401, $this->webhook( '{}', (string) ( time() - 301 ) )->get_status() );
		self::assertSame( 401, $this->webhook( '{}', (string) ( time() + 301 ) )->get_status() );

		$response = $this->webhook( '{"event_id":"evt_a01","status":"lead"}', $now, null, array( 'email' => 'contact@example.test' ) );
		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'email', $response->get_data()['data']['field'] );
		self::assertSame( 400, $this->webhook( '{"event_id":"evt_a01","email":"x@example.test","status":"unsupported"}', $now )->get_status() );
		self::assertSame( 400, $this->webhook( '{"event_id":"evt_a01","email":"x@example.test","status":"lead","tags":[12]}', $now )->get_status() );
		self::assertSame( 400, $this->webhook( '{"event_id":"evt_a01","email":"x@example.test","status":"lead","tags":{"0":"not-an-array"}}', $now )->get_status() );
		self::assertSame( 413, $this->webhook( str_repeat( ' ', 65537 ), $now )->get_status() );

		$mixed_case = new WP_REST_Request( 'POST', strtoupper( Rest_Controller::WEBHOOK ) );
		$mixed_case->set_header( 'Content-Type', 'application/json' );
		$mixed_case->set_body( '{ malformed' );
		self::assertSame( 401, rest_do_request( $mixed_case )->get_status() );
	}

	public function test_repeated_delivery_and_legacy_tombstone(): void {
		$id    = self::factory()->user->create( array( 'user_email' => 'contact@example.test' ) );
		$now   = (string) time();
		$body  = "{\n \"event_id\": \"evt_first\", \"email\":\"contact@example.test\", \"status\":\"qualified\", \"tags\":[\"<b>VIP</b>   Tier  \",\"VIP Tier\",\"viptier\"]\n}";
		$valid = $this->webhook( $body, $now );
		self::assertSame( 200, $valid->get_status() );
		self::assertTrue( $valid->get_data()['processed'] );
		self::assertSame( array( 'VIP Tier', 'viptier' ), get_user_meta( $id, '_wprb_crm_tags', true ) );
		self::assertSame( 'qualified', get_user_meta( $id, '_wprb_crm_status', true ) );
		self::assertTrue( $this->webhook( $body, $now )->get_data()['duplicate'] );
		self::assertTrue( $this->webhook( str_replace( 'qualified', 'inactive', $body ), $now )->get_data()['duplicate'] );
		self::assertSame( 'qualified', get_user_meta( $id, '_wprb_crm_status', true ) );
		self::assertSame( 401, $this->webhook( str_replace( "\n", '', $body ), $now, Auth_Verifier::compute_signature( $now, $body, self::SECRET ) )->get_status() );

		update_option( Schema::LEGACY_UNTIL, time() + 30 );
		set_transient( 'wprb_evt_' . md5( 'evt_old' ), 'processed', 60 );
		$legacy = str_replace( array( 'evt_first', 'qualified' ), array( 'evt_old', 'inactive' ), $body );
		self::assertTrue( $this->webhook( $legacy, $now )->get_data()['duplicate'] );
		self::assertSame( 'qualified', get_user_meta( $id, '_wprb_crm_status', true ) );

		$missing = str_replace( array( 'evt_first', 'contact@example.test' ), array( 'evt_missing', 'missing@example.test' ), $body );
		self::assertSame( 202, $this->webhook( $missing, $now )->get_status() );
		self::assertTrue( $this->webhook( $missing, $now )->get_data()['duplicate'] );
	}

	public function test_admin_routes_authorize_and_settings_do_not_echo_secrets(): void {
		$routes = array( '/crm-sync/v1/events', '/crm-sync/v1/settings', '/crm-sync/v1/users' );
		foreach ( array(
			0 => 401,
			self::factory()->user->create( array( 'role' => 'subscriber' ) ) => 403,
			self::factory()->user->create( array( 'role' => 'administrator' ) ) => 200,
		) as $uid => $expected ) {
			wp_set_current_user( $uid );
			foreach ( $routes as $route ) {
				$request = new WP_REST_Request( 'GET', $route );
				if ( str_ends_with( $route, '/users' ) ) {
					$request->set_query_params( array( 'search' => 'admin' ) );
				}
				self::assertSame( $expected, rest_do_request( $request )->get_status(), $route );
			}
		}

		$token   = 'test-token-only-for-admin-route';
		$new     = 'rotated-for-this-real-integration-test';
		$data    = array(
			'endpoint'       => 'https://crm.example.test/v1/contact',
			'allowed_hosts'  => array( 'CRM.EXAMPLE.TEST' ),
			'api_token'      => $token,
			'webhook_secret' => $new,
			'replay_window'  => 600,
			'retention_days' => 14,
		);
		$request = new WP_REST_Request( 'POST', '/crm-sync/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
		$result = rest_do_request( $request );
		self::assertSame( 200, $result->get_status() );
		self::assertSame( 'no-store', $result->get_headers()['Cache-Control'] );
		self::assertSame( array( 'crm.example.test' ), $result->get_data()['allowed_hosts'] );
		self::assertTrue( $result->get_data()['credentials']['api_token']['configured'] );
		self::assertSame( $token, Settings::value( 'api_token' ) );
		foreach ( array( $result, rest_do_request( new WP_REST_Request( 'GET', '/crm-sync/v1/settings' ) ) ) as $response ) {
			$json = wp_json_encode( $response->get_data() );
			foreach ( array( self::SECRET, $token, $new ) as $secret ) {
				self::assertStringNotContainsString( $secret, $json );
			}
		}
		self::assertSame( 401, $this->webhook( '{}', (string) time() )->get_status() );
		self::assertSame( 400, $this->webhook( '{}', (string) time(), Auth_Verifier::compute_signature( (string) time(), '{}', $new ) )->get_status() );
		self::assertInstanceOf( WP_Error::class, Settings::save( array( 'allowed_hosts' => array( '*.example.test' ) ) ) );
		self::assertInstanceOf( WP_Error::class, Settings::save( array( 'retention_days' => 0 ) ) );
		wp_set_current_user( 0 );
	}

	public function test_outbound_rejection_and_retry_contract(): void {
		$id      = self::factory()->user->create(
			array(
				'user_email'   => 'send@example.test',
				'display_name' => 'Before Update',
			)
		);
		$options = array(
			'endpoint'      => 'https://crm.example.test/contact',
			'allowed_hosts' => array( 'crm.example.test' ),
			'api_token'     => 'integration-api-token',
		);
		update_option( Settings::OPTION, $options );
		$requests = array();
		$upstream = 503;
		$trap     = static function ( $pre, $args, $url ) use ( &$requests, &$upstream ) {
			$requests[] = array( $url, $args );
			return array(
				'response' => array(
					'code'    => $upstream,
					'message' => '',
				),
				'body'     => 'upstream-sensitive-data',
			);
		};
		add_filter( 'pre_http_request', $trap, 10, 3 );
		try {
			foreach ( array( 'http://crm.example.test/contact', 'https://disallowed.example.test/contact', 'https://crm.example.test:8443/contact' ) as $target ) {
				$client = new CRM_Client( new Endpoint_Policy( static fn(): array => array( '93.184.216.34' ) ) );
				self::assertSame( 'wprb_destination_denied', $client->push_contact( '{}', $target, 'fixture' )->get_error_code() );
			}
			foreach ( array( array( '127.0.0.1' ), array( '100.64.1.2' ), array( '93.184.216.34', 'fe80::1' ), array( '::ffff:127.0.0.1' ), array( '169.254.169.254' ) ) as $records ) {
				$client = new CRM_Client( new Endpoint_Policy( static fn(): array => $records ) );
				self::assertSame( 'wprb_destination_denied', $client->push_contact( '{}', $options['endpoint'], 'fixture' )->get_error_code() );
			}
			self::assertCount( 0, $requests );

			$events = new Event_Store();
			$sync   = new Contact_Sync( $events, new CRM_Client( new Endpoint_Policy( static fn(): array => array( '93.184.216.34', '2606:4700::1111' ) ) ) );
			self::assertSame( 'wprb_crm_rejected', $sync->send( $id )->get_error_code() );
			$failed = $events->page( 'outbound', 'failed', 1, 20 )['items'][0];
			self::assertTrue( $failed['retryable'] );
			self::assertSame( 503, $failed['http_status'] );
			self::assertStringNotContainsString( 'upstream-sensitive-data', wp_json_encode( $failed ) );
			self::assertTrue( $requests[0][1]['reject_unsafe_urls'] );
			self::assertSame( 0, $requests[0][1]['redirection'] );
			self::assertSame( 'Bearer integration-api-token', $requests[0][1]['headers']['Authorization'] );

			$upstream = 204;
			self::assertSame( 200, $sync->retry( $failed['id'] )->get_status() );
			self::assertSame( $requests[0][1]['headers']['Idempotency-Key'], $requests[1][1]['headers']['Idempotency-Key'] );
			self::assertSame( 2, $events->find( $failed['id'] )['attempts'] );
			self::assertSame( 'wprb_retry_conflict', $sync->retry( $failed['id'] )->get_error_code() );

			$upstream = 500;
			$sync->send( $id );
			$failed = $events->page( 'outbound', 'failed', 1, 20 )['items'][0];
			wp_update_user(
				array(
					'ID'           => $id,
					'display_name' => 'New Contact Name',
				)
			);
			self::assertSame( 'wprb_retry_changed', $sync->retry( $failed['id'] )->get_error_code() );
			self::assertCount( 3, $requests );
		} finally {
			remove_filter( 'pre_http_request', $trap, 10 );
		}
	}

	public function test_wordpress_reaches_the_pinned_curl_transport_before_any_socket_write(): void {
		update_option( 'home', 'https://crm.example.test' );
		update_option( Settings::OPTION, array( 'allowed_hosts' => array( 'crm.example.test' ) ) );
		$client = new CRM_Client( new Endpoint_Policy( static fn(): array => array( '93.184.216.34' ) ) );
		$ready  = 0;
		$verify = static function ( \CurlHandle $handle ) use ( &$ready ): void {
			self::assertInstanceOf( \CurlHandle::class, $handle );
			++$ready;
			throw new \RuntimeException( 'Stop the test before cURL opens a socket.' );
		};
		// WordPress dispatches this immediately after http_api_curl installs the connection pin.
		add_action( 'requests-curl.before_send', $verify, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		try {
			$result = $client->push_contact( '{}', 'https://crm.example.test/contact', 'transport-fixture' );
			self::assertSame( 'wprb_remote_error', $result->get_error_code() );
			self::assertSame( 1, $ready );
		} finally {
			remove_action( 'requests-curl.before_send', $verify, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
	}

	public function test_unified_namespace_bounce_back_keys_secret_clear_filtering_and_async_sync(): void {
		self::assertSame( 'crm-sync/v1', Rest_Controller::NAMESPACE );
		self::assertSame( '/crm-sync/v1/webhook/contact', Rest_Controller::WEBHOOK );

		$user_id  = self::factory()->user->create(
			array(
				'user_email'   => 'bounce@example.test',
				'display_name' => 'Bounce Contact',
			)
		);
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		update_option( 'wprb_crm_api_key', 'legacy-api-key' );
		update_option(
			Settings::OPTION,
			array(
				'endpoint'      => 'https://crm.example.test/contact',
				'allowed_hosts' => array( 'crm.example.test' ),
				'api_token'     => 'stored-token-value',
			)
		);

		$requests = array();
		$trap     = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = array( $url, $args );
			return array(
				'response' => array(
					'code'    => 200,
					'message' => '',
				),
				'body'     => '{}',
			);
		};
		add_filter( 'pre_http_request', $trap, 10, 3 );
		try {
			$sync = new Contact_Sync( new Event_Store(), new CRM_Client( new Endpoint_Policy( static fn(): array => array( '93.184.216.34' ) ) ) );

			// Bounce-back status change (lead -> qualified -> lead) must emit three distinct Idempotency-Keys.
			update_user_meta( $user_id, '_wprb_crm_status', 'lead' );
			self::assertSame( 200, $sync->send( $user_id )->get_status() );
			update_user_meta( $user_id, '_wprb_crm_status', 'qualified' );
			self::assertSame( 200, $sync->send( $user_id )->get_status() );
			update_user_meta( $user_id, '_wprb_crm_status', 'lead' );
			self::assertSame( 200, $sync->send( $user_id )->get_status() );

			$keys = array(
				$requests[0][1]['headers']['Idempotency-Key'],
				$requests[1][1]['headers']['Idempotency-Key'],
				$requests[2][1]['headers']['Idempotency-Key'],
			);
			self::assertCount( 3, array_unique( $keys ) );

			// Clearing credentials clears both option and legacy fallback.
			wp_set_current_user( $admin_id );
			$clear_req = new WP_REST_Request( 'POST', '/crm-sync/v1/settings' );
			$clear_req->set_header( 'Content-Type', 'application/json' );
			$clear_req->set_body(
				wp_json_encode(
					array(
						'clear_api_token'      => true,
						'clear_webhook_secret' => true,
						'auto_sync_on_update'  => true,
					)
				)
			);
			$clear_res = rest_do_request( $clear_req );
			self::assertSame( 200, $clear_res->get_status() );
			self::assertFalse( $clear_res->get_data()['credentials']['api_token']['configured'] );
			self::assertFalse( $clear_res->get_data()['credentials']['webhook_secret']['configured'] );
			self::assertTrue( $clear_res->get_data()['auto_sync_on_update'] );
			self::assertSame( '', Settings::value( 'api_token' ) );
			self::assertSame( '', Settings::value( 'webhook_secret' ) );

			// Filtered Event_Store queries return exact direction/status subsets.
			$store = new Event_Store();
			$claim = $store->claim( 'i:filter-check-' . wp_generate_uuid4(), 'inbound', $user_id, 'crm-webhook' );
			$store->finish( $claim['event']['id'], $claim['event']['attempt_token'], 'processed', $user_id, 200, 'lead' );
			$in_only  = $store->page( 'inbound', 'processed', 1, 50 );
			$out_only = $store->page( 'outbound', 'processed', 1, 50 );
			self::assertNotEmpty( $in_only['items'] );
			self::assertNotEmpty( $out_only['items'] );
			foreach ( $in_only['items'] as $row ) {
				self::assertSame( 'inbound', $row['direction'] );
				self::assertSame( 'processed', $row['status'] );
			}
			foreach ( $out_only['items'] as $row ) {
				self::assertSame( 'outbound', $row['direction'] );
				self::assertSame( 'processed', $row['status'] );
			}

			// Opt-in async sync schedules a single WP-Cron push only when auto_sync_on_update is enabled.
			wp_unschedule_hook( Schema::ASYNC_SYNC_CRON );
			Settings::save( array( 'auto_sync_on_update' => false ) );
			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => 'No Auto Sync',
				)
			);
			self::assertFalse( wp_next_scheduled( Schema::ASYNC_SYNC_CRON, array( $user_id ) ) );

			Settings::save( array( 'auto_sync_on_update' => true ) );
			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => 'Async Triggered',
				)
			);
			self::assertIsInt( wp_next_scheduled( Schema::ASYNC_SYNC_CRON, array( $user_id ) ) );

			// Clear allowed_hosts directly so live Endpoint_Policy rejects immediately without DNS stalls.
			update_option(
				Settings::OPTION,
				array(
					'endpoint'            => 'https://crm.example.test/contact',
					'allowed_hosts'       => array(),
					'api_token'           => 'stored-token-value',
					'auto_sync_on_update' => true,
				),
				false
			);

			// Unified REST sync route resolves crm-sync/v1 while legacy codexawp-crm/v1 returns 404.
			$legacy_route = rest_do_request( new WP_REST_Request( 'POST', '/codexawp-crm/v1/sync/user/' . $user_id ) );
			self::assertSame( 404, $legacy_route->get_status() );
			$unified_route = rest_do_request( new WP_REST_Request( 'POST', '/crm-sync/v1/sync/user/' . $user_id ) );
			self::assertSame( 400, $unified_route->get_status() );
			self::assertSame( 'wprb_destination_denied', $unified_route->get_data()['code'] );

			// Scheduled WP-Cron hook invokes Contact_Sync::send() and records an outbound attempt.
			$before_events = $store->page( 'outbound', '', 1, 50 )['pagination']['total'];
			do_action( Schema::ASYNC_SYNC_CRON, $user_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Literal plugin hook constant.
			self::assertSame( $before_events + 1, $store->page( 'outbound', '', 1, 50 )['pagination']['total'] );
		} finally {
			wp_set_current_user( 0 );
			wp_unschedule_hook( Schema::ASYNC_SYNC_CRON );
			remove_filter( 'pre_http_request', $trap, 10 );
		}
	}

	/** @param array<string, string> $query Unsigned query fields. */
	private function webhook( string $body, string $timestamp, ?string $signature = null, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', Rest_Controller::WEBHOOK );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WPRB-Timestamp', $timestamp );
		$request->set_header( 'X-WPRB-Signature', $signature ?? Auth_Verifier::compute_signature( $timestamp, $body, self::SECRET ) );
		$request->set_body( $body );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}
}
