<?php
/**
 * Site configuration and write-only credentials.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WP_Error;

final class Settings {

	public const OPTION = 'wprb_settings';

	private const LEGACY = array(
		'endpoint'       => array( 'WPRB_CRM_ENDPOINT', 'wprb_crm_endpoint' ),
		'webhook_secret' => array( 'WPRB_WEBHOOK_SECRET', 'wprb_webhook_secret' ),
		'api_token'      => array( 'WPRB_CRM_API_KEY', 'wprb_crm_api_key' ),
	);

	private const DEFAULTS = array(
		'allowed_hosts'       => array(),
		'replay_window'       => 300,
		'retention_days'      => 30,
		'delete_on_uninstall' => false,
		'auto_sync_on_update' => false,
	);

	private const CLEAR_FLAGS = array(
		'clear_webhook_secret' => 'webhook_secret',
		'clear_api_token'      => 'api_token',
	);

	/** @return array<string, mixed> */
	public static function stored(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function value( string $key ): string {
		list( $constant, $option ) = self::LEGACY[ $key ];
		if ( self::locked( $key ) ) {
			return trim( constant( $constant ) );
		}

		$value = self::stored()[ $key ] ?? get_option( $option, '' );
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function locked( string $key ): bool {
		$name = self::LEGACY[ $key ][0];
		return defined( $name ) && is_string( constant( $name ) );
	}

	public static function has_legacy_settings(): bool {
		foreach ( array_keys( self::LEGACY ) as $key ) {
			if ( '' !== self::value( $key ) ) {
				return true;
			}
		}
		return false;
	}

	public static function migrate(): bool {
		if ( false !== get_option( self::OPTION, false ) ) {
			return true;
		}
		$target = Endpoint_Policy::parse( self::value( 'endpoint' ) );
		$data   = self::DEFAULTS;
		if ( null !== $target ) {
			$data['allowed_hosts'] = array( $target['host'] );
		}
		return add_option( self::OPTION, $data, '', false ) || ! empty( self::stored() );
	}

	/** @return list<string> */
	public static function hosts(): array {
		$value = self::stored()['allowed_hosts'] ?? array();
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	public static function replay_window(): int {
		return self::integer( self::stored()['replay_window'] ?? 300, 60, 3600 ) ?? 300;
	}

	public static function retention_days(): int {
		return self::integer( self::stored()['retention_days'] ?? 30, 1, 365 ) ?? 30;
	}

	public static function delete_requested(): bool {
		return true === ( self::stored()['delete_on_uninstall'] ?? false );
	}

	public static function auto_sync_enabled(): bool {
		return true === ( self::stored()['auto_sync_on_update'] ?? false );
	}

	/** @return array<string, mixed> */
	public static function public_view(): array {
		$endpoint = self::value( 'endpoint' );
		$target   = Endpoint_Policy::parse( $endpoint );

		return array(
			'endpoint'            => $target['url'] ?? '',
			'endpoint_locked'     => self::locked( 'endpoint' ),
			'endpoint_invalid'    => '' !== $endpoint && null === $target,
			'allowed_hosts'       => self::hosts(),
			'replay_window'       => self::replay_window(),
			'retention_days'      => self::retention_days(),
			'delete_on_uninstall' => self::delete_requested(),
			'auto_sync_on_update' => self::auto_sync_enabled(),
			'credentials'         => array(
				'webhook_secret' => self::credential_status( 'webhook_secret' ),
				'api_token'      => self::credential_status( 'api_token' ),
			),
		);
	}

	/** @return array{configured: bool, locked: bool} */
	private static function credential_status( string $key ): array {
		return array(
			'configured' => '' !== self::value( $key ),
			'locked'     => self::locked( $key ),
		);
	}

	/** @param array<string, mixed> $input JSON settings fields. */
	public static function save( array $input ): bool|WP_Error {
		$settings = self::stored() + self::DEFAULTS;
		$known    = array_merge( array_keys( self::DEFAULTS ), array_keys( self::LEGACY ), array_keys( self::CLEAR_FLAGS ) );
		if ( array_diff( array_keys( $input ), $known ) ) {
			return self::invalid( 'settings' );
		}

		foreach ( array(
			'replay_window'  => array( 60, 3600 ),
			'retention_days' => array( 1, 365 ),
		) as $key => $range ) {
			if ( array_key_exists( $key, $input ) ) {
				$value = self::integer( $input[ $key ], $range[0], $range[1] );
				if ( null === $value ) {
					return self::invalid( $key );
				}
				$settings[ $key ] = $value;
			}
		}

		foreach ( array( 'delete_on_uninstall', 'auto_sync_on_update' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				if ( ! is_bool( $input[ $flag ] ) ) {
					return self::invalid( $flag );
				}
				$settings[ $flag ] = $input[ $flag ];
			}
		}

		if ( array_key_exists( 'allowed_hosts', $input ) ) {
			$hosts = $input['allowed_hosts'];
			if ( ! is_array( $hosts ) || array_values( $hosts ) !== $hosts || count( $hosts ) > 30 ) {
				return self::invalid( 'allowed_hosts' );
			}
			$settings['allowed_hosts'] = array();
			foreach ( $hosts as $host ) {
				$normalized = is_string( $host ) ? Endpoint_Policy::normalize_host( trim( $host ) ) : null;
				if ( null === $normalized ) {
					return self::invalid( 'allowed_hosts' );
				}
				$settings['allowed_hosts'][ $normalized ] = $normalized;
			}
			$settings['allowed_hosts'] = array_values( $settings['allowed_hosts'] );
		}

		$endpoint = self::value( 'endpoint' );
		if ( array_key_exists( 'endpoint', $input ) ) {
			if ( self::locked( 'endpoint' ) || ! is_string( $input['endpoint'] ) ) {
				return self::invalid( 'endpoint' );
			}
			$endpoint = trim( $input['endpoint'] );
			$target   = Endpoint_Policy::parse( $endpoint );
			if ( '' !== $endpoint && null === $target ) {
				return self::invalid( 'endpoint' );
			}
			$settings['endpoint'] = $target['url'] ?? '';
		}

		if ( ! self::locked( 'endpoint' ) ) {
			$target = Endpoint_Policy::parse( $endpoint );
			if ( null !== $target && ! in_array( $target['host'], $settings['allowed_hosts'], true ) ) {
				return self::invalid( 'allowed_hosts' );
			}
		}

		$cleared_legacy = array();
		foreach ( self::CLEAR_FLAGS as $flag => $key ) {
			if ( ! array_key_exists( $flag, $input ) ) {
				continue;
			}
			if ( ! is_bool( $input[ $flag ] ) ) {
				return self::invalid( $flag );
			}
			if ( $input[ $flag ] ) {
				if ( self::locked( $key ) || ( array_key_exists( $key, $input ) && '' !== $input[ $key ] ) ) {
					return self::invalid( $key );
				}
				unset( $settings[ $key ] );
				$cleared_legacy[] = self::LEGACY[ $key ][1];
			}
		}

		foreach ( array(
			'webhook_secret' => 32,
			'api_token'      => 1,
		) as $key => $min ) {
			if ( ! array_key_exists( $key, $input ) || '' === $input[ $key ] ) {
				continue;
			}
			$value = $input[ $key ];
			if ( self::locked( $key ) || ! is_string( $value )
				|| strlen( $value ) < $min || strlen( $value ) > 512 || preg_match( '/[^\x21-\x7e]/', $value ) ) {
				return self::invalid( $key );
			}
			$settings[ $key ] = $value;
		}

		$updated = update_option( self::OPTION, $settings, false );
		$saved   = self::stored();
		if ( ! $updated && $settings !== $saved ) {
			return new WP_Error( 'wprb_settings_write', __( 'The settings could not be saved.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 503 ) );
		}
		foreach ( $cleared_legacy as $legacy_option ) {
			delete_option( $legacy_option );
		}
		return true;
	}

	private static function integer( mixed $value, int $minimum, int $maximum ): ?int {
		return is_int( $value ) && $minimum <= $value && $maximum >= $value ? $value : null;
	}

	private static function invalid( string $field ): WP_Error {
		return new WP_Error(
			'wprb_invalid_settings',
			__( 'Check the indicated connection or security setting.', 'wp-rest-crm-sync-bridge' ),
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	public static function clear(): void {
		foreach ( self::LEGACY as list( , $option ) ) {
			delete_option( $option );
		}
		delete_option( self::OPTION );
	}
}
