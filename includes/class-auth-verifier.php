<?php
/**
 * Authentication gates for the webhook and WordPress administrators.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WP_Error;
use WP_REST_Request;

final class Auth_Verifier {

	public const SIGNATURE_HEADER = 'x-wprb-signature';
	public const TIMESTAMP_HEADER = 'x-wprb-timestamp';

	public function verify_admin_request(): bool|WP_Error {
		return current_user_can( 'manage_options' ) ? true : new WP_Error(
			'wprb_forbidden',
			__( 'You do not have permission to manage CRM sync.', 'wp-rest-crm-sync-bridge' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	public function verify_webhook_signature( WP_REST_Request $request ): bool|WP_Error {
		$raw = $request->get_body();
		if ( strlen( $raw ) > 65536 ) {
			return self::failure( 'wprb_body_too_large', __( 'The webhook body exceeds the size limit.', 'wp-rest-crm-sync-bridge' ), 413 );
		}

		$secret = Settings::value( 'webhook_secret' );
		if ( '' === $secret ) {
			return self::failure( 'wprb_secret_missing', __( 'Webhook signing is unavailable.', 'wp-rest-crm-sync-bridge' ), 503 );
		}

		$timestamp = (string) $request->get_header( self::TIMESTAMP_HEADER );
		$signature = strtolower( trim( (string) $request->get_header( self::SIGNATURE_HEADER ) ) );
		if ( ! preg_match( '/^[0-9]{1,12}$/D', $timestamp )
			|| ! preg_match( '/^[0-9a-f]{64}$/D', $signature ) ) {
			return self::failure( 'wprb_missing_auth_headers', __( 'Missing or malformed webhook authentication headers.', 'wp-rest-crm-sync-bridge' ), 401 );
		}

		$now    = time();
		$window = Settings::replay_window();
		if ( (int) $timestamp < $now - $window || (int) $timestamp > $now + $window ) {
			return self::failure( 'wprb_timestamp_expired', __( 'Webhook timestamp is outside the allowed replay window.', 'wp-rest-crm-sync-bridge' ), 401 );
		}
		if ( ! hash_equals( self::compute_signature( $timestamp, $raw, $secret ), $signature ) ) {
			return self::failure( 'wprb_invalid_signature', __( 'Webhook signature verification failed.', 'wp-rest-crm-sync-bridge' ), 401 );
		}
		return true;
	}

	public static function compute_signature( string $timestamp, string $raw_body, string $secret ): string {
		return hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
	}

	private static function failure( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
