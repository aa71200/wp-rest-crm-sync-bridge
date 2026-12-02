<?php
/**
 * Send contact changes through the WordPress HTTP API.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use CurlHandle;
use RuntimeException;
use WP_Error;
use WP_HTTP_Proxy;
use WpOrg\Requests\Transport\Curl;

final class CRM_Client {

	private Endpoint_Policy $policy;

	public function __construct( Endpoint_Policy $policy ) {
		$this->policy = $policy;
	}

	public function push_contact( string $body, string $endpoint, string $idempotency_key ): int|WP_Error {
		if ( '' === $endpoint ) {
			return self::error( 'wprb_endpoint_unconfigured', __( 'Configure the CRM endpoint before sending contacts.', 'wp-rest-crm-sync-bridge' ), 503 );
		}

		$target = $this->policy->approve( $endpoint, Settings::hosts() );
		if ( is_wp_error( $target ) ) {
			return self::error( (string) $target->get_error_code(), $target->get_error_message(), 400 );
		}

		$proxy = new WP_HTTP_Proxy();
		if ( ! function_exists( 'curl_init' ) || ! defined( 'CURLOPT_RESOLVE' )
			|| ! Curl::test( array( 'ssl' => true ) )
			|| ( $proxy->is_enabled() && $proxy->send_through_proxy( $target['url'] ) ) ) {
			return self::error( 'wprb_transport_unavailable', __( 'The CRM needs a direct cURL connection with TLS support.', 'wp-rest-crm-sync-bridge' ), 503 );
		}

		$headers = array(
			'Content-Type'    => 'application/json',
			'Accept'          => 'application/json',
			'Idempotency-Key' => $idempotency_key,
		);
		$api_key = Settings::value( 'api_token' );
		if ( '' !== $api_key ) {
			if ( preg_match( '/[\x00-\x20\x7f]/', $api_key ) ) {
				return self::error( 'wprb_token_invalid', __( 'The configured CRM bearer token is invalid.', 'wp-rest-crm-sync-bridge' ), 503 );
			}
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}

		$marker    = wp_generate_uuid4();
		$transport = static function ( string $url, array $request_headers, mixed $data, string $method, array &$options ) use ( $target, $idempotency_key ): void {
			$key = array_change_key_case( $request_headers )['idempotency-key'] ?? '';
			if ( $target['url'] === $url && 'POST' === $method && $idempotency_key === $key ) {
				$options['transport'] = Curl::class;
			}
		};

		$pin = static function ( CurlHandle $handle, array $args, string $url ) use ( $target, $marker ): void {
			$request_marker = $args['wprb_request_marker'] ?? null;
			if ( $marker !== $request_marker ) {
				return;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Pin the WordPress-selected cURL connection to the verified address.
			if ( $target['url'] !== $url || ! curl_setopt_array(
				$handle,
				array(
					CURLOPT_RESOLVE        => array( $target['host'] . ':443:' . $target['ip'] ),
					CURLOPT_PROXY          => '',
					CURLOPT_NOPROXY        => '*',
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
				)
			) ) {
				throw new RuntimeException( 'CRM transport security options could not be applied.' );
			}
		};

		// A second DNS lookup must never select the address used for the actual connection.
		add_action( 'requests-requests.before_request', $transport, PHP_INT_MAX, 5 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		try {
			$response = wp_safe_remote_post(
				$target['url'],
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => 16384,
					'headers'             => $headers,
					'body'                => $body,
					'wprb_request_marker' => $marker,
				)
			);
		} catch ( RuntimeException | \ValueError $error ) {
			$response = new WP_Error( 'wprb_transport_failure' );
		} finally {
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
			remove_action( 'requests-requests.before_request', $transport, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}

		if ( is_wp_error( $response ) ) {
			return self::error( 'wprb_remote_error', __( 'The CRM request could not be completed.', 'wp-rest-crm-sync-bridge' ), 502 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return self::error( 'wprb_crm_rejected', __( 'The CRM did not accept the request.', 'wp-rest-crm-sync-bridge' ), 502, $status > 0 ? $status : null );
		}
		return $status;
	}

	private static function error( string $code, string $message, int $status, ?int $upstream = null ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status'        => $status,
				'upstream_code' => $upstream,
			)
		);
	}
}
