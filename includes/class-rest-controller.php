<?php
/**
 * Versioned endpoints used by existing CRM integrations.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WeakMap;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class Rest_Controller extends WP_REST_Controller {

	public const NAMESPACE         = 'crm-sync/v1';
	public const WEBHOOK           = '/' . self::NAMESPACE . '/webhook/contact';
	private const ALLOWED_STATUSES = array( 'lead', 'qualified', 'customer', 'inactive' );

	private Auth_Verifier $auth;
	private Contact_Sync $sync;
	/** @var WeakMap<WP_REST_Request, bool> */
	private WeakMap $verified;

	public function __construct( Auth_Verifier $auth, Contact_Sync $sync ) {
		$this->namespace = self::NAMESPACE;
		$this->auth      = $auth;
		$this->sync      = $sync;
		$this->verified  = new WeakMap();
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/webhook/contact',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_inbound_webhook' ),
				'permission_callback' => array( $this, 'allow_webhook' ),
				'allow_batch'         => array( 'v1' => false ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/sync/user/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_outbound_user_sync' ),
				'permission_callback' => array( $this->auth, 'verify_admin_request' ),
			)
		);
	}

	public function authenticate_raw_webhook( mixed $response, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		if ( 'POST' !== $request->get_method() || 0 !== strcasecmp( self::WEBHOOK, $request->get_route() ) ) {
			return $response;
		}
		// Core parses JSON in has_valid_params(), before a route's permission callback.
		$result = $this->auth->verify_webhook_signature( $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->verified[ $request ] = true;
		return $response;
	}

	public function allow_webhook( WP_REST_Request $request ): bool|WP_Error {
		return ( $this->verified[ $request ] ?? false ) ? true : new WP_Error(
			'wprb_invalid_signature',
			__( 'Webhook signature verification failed.', 'wp-rest-crm-sync-bridge' ),
			array( 'status' => 401 )
		);
	}

	public function handle_inbound_webhook( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		unset( $this->verified[ $request ] );
		if ( ! $request->is_json_content_type() ) {
			return new WP_Error( 'wprb_json_required', __( 'A JSON webhook body is required.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 415 ) );
		}

		$payload = json_decode( $request->get_body(), false, 32 );
		if ( ! $payload instanceof \stdClass ) {
			return new WP_Error( 'wprb_invalid_payload', __( 'The webhook must contain a JSON object.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 400 ) );
		}
		$data = get_object_vars( $payload );

		// Signed JSON is the only source for contact fields. REST query defaults cannot fill missing fields.
		$schema = array(
			'event_id' => array(
				'type'      => 'string',
				'minLength' => 6,
				'maxLength' => 100,
			),
			'email'    => array(
				'type'      => 'string',
				'format'    => 'email',
				'maxLength' => 254,
			),
			'status'   => array(
				'type' => 'string',
				'enum' => self::ALLOWED_STATUSES,
			),
		);
		foreach ( $schema as $field => $rule ) {
			if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] )
				|| is_wp_error( rest_validate_value_from_schema( $data[ $field ], $rule, $field ) ) ) {
				return self::invalid_field( $field );
			}
		}

		$event_id = sanitize_text_field( $data['event_id'] );
		$email    = sanitize_email( $data['email'] );
		if ( is_wp_error( rest_validate_value_from_schema( $event_id, $schema['event_id'], 'event_id' ) ) || strlen( $event_id ) > 400 ) {
			return self::invalid_field( 'event_id' );
		}
		if ( ! is_email( $email ) ) {
			return self::invalid_field( 'email' );
		}

		$tags = array_key_exists( 'tags', $data ) ? $data['tags'] : array();
		if ( ! is_array( $tags ) || array_values( $tags ) !== $tags || count( $tags ) > 100 ) {
			return self::invalid_field( 'tags' );
		}
		foreach ( $tags as $tag ) {
			if ( ! is_string( $tag ) || strlen( $tag ) > 200 ) {
				return self::invalid_field( 'tags' );
			}
		}
		$clean = self::sanitize_tags( $tags );
		return $this->sync->receive( $event_id, $email, $data['status'], $clean );
	}

	/**
	 * @param list<string> $tags Raw webhook tag strings.
	 * @return list<string>
	 */
	private static function sanitize_tags( array $tags ): array {
		$clean = array();
		foreach ( $tags as $tag ) {
			$sanitized  = trim( sanitize_text_field( $tag ) );
			$normalized = preg_replace( '/\s+/u', ' ', $sanitized );
			$value      = is_string( $normalized ) ? $normalized : $sanitized;
			if ( '' !== $value ) {
				$clean[ $value ] = $value;
			}
		}
		return array_values( $clean );
	}

	public function handle_outbound_user_sync( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = self::route_id( $request );
		return $id > 0 ? $this->sync->send( $id ) : self::invalid_field( 'id' );
	}

	public static function route_id( WP_REST_Request $request ): int {
		$value = $request->get_url_params()['id'] ?? '';
		$id    = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return is_int( $id ) ? $id : 0;
	}

	private static function invalid_field( string $field ): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			__( 'A required field is missing or invalid.', 'wp-rest-crm-sync-bridge' ),
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
