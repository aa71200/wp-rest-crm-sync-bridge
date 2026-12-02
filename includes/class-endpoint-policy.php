<?php
/**
 * Validate CRM destinations before handing them to the HTTP transport.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use Closure;
use WP_Error;

final class Endpoint_Policy {

	/** @var Closure(string): list<string> */
	private Closure $resolve;

	/** @param (Closure(string): list<string>)|null $resolve DNS resolver. */
	public function __construct( ?Closure $resolve = null ) {
		$this->resolve = $resolve ?? static fn( string $host ): array => self::resolve_dns( $host );
	}

	public static function normalize_host( string $host ): ?string {
		$host = strtolower( rtrim( $host, '.' ) );
		return strlen( $host ) <= 253
			&& preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host )
			? $host : null;
	}

	/** @return array{url: string, host: string}|null */
	public static function parse( string $url ): ?array {
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) {
			return null;
		}

		$host = self::normalize_host( $parts['host'] ?? '' );
		if ( null === $host ) {
			return null;
		}

		$target = 'https://' . $host . ( $parts['path'] ?? '/' );
		if ( isset( $parts['query'] ) ) {
			$target .= '?' . $parts['query'];
		}
		return array(
			'url'  => $target,
			'host' => $host,
		);
	}

	/**
	 * @param list<string> $allowed_hosts Administratively approved exact names.
	 * @return array{url: string, host: string, ip: string}|WP_Error
	 */
	public function approve( string $endpoint, array $allowed_hosts ): array|WP_Error {
		$target = self::parse( $endpoint );
		if ( null === $target || ! in_array( $target['host'], $allowed_hosts, true ) ) {
			return self::denied();
		}

		$ips  = ( $this->resolve )( $target['host'] );
		$ipv4 = null;
		foreach ( $ips as $ip ) {
			if ( ! self::public_address( $ip ) ) {
				return self::denied();
			}
			if ( null === $ipv4 && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$ipv4 = $ip;
			}
		}

		// WordPress's own safe HTTP URL check resolves an A record.
		if ( null === $ipv4 || true !== apply_filters( 'wprb_allow_crm_endpoint', true, $target['host'], $ips ) ) {
			return self::denied();
		}
		return $target + array( 'ip' => $ipv4 );
	}

	private static function denied(): WP_Error {
		return new WP_Error( 'wprb_destination_denied', __( 'The CRM destination did not pass the outbound security checks.', 'wp-rest-crm-sync-bridge' ) );
	}

	/** @return list<string> */
	private static function resolve_dns( string $host ): array {
		$pending = array( $host );
		$visited = array();
		$ips     = array();

		while ( $pending ) {
			$name = array_shift( $pending );
			if ( isset( $visited[ $name ] ) ) {
				continue;
			}
			if ( 8 <= count( $visited ) || ! function_exists( 'dns_get_record' ) ) {
				return array();
			}
			$visited[ $name ] = true;
			// Resolver failures are reported as a redacted connection error.
			$records = @dns_get_record( $name, DNS_A | DNS_AAAA | DNS_CNAME ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $records ) {
				return array();
			}
			foreach ( $records as $record ) {
				if ( 'CNAME' === $record['type'] ) {
					$alias = self::normalize_host( $record['target'] ?? '' );
					if ( null === $alias ) {
						return array();
					}
					$pending[] = $alias;
				} elseif ( 'A' === $record['type'] || 'AAAA' === $record['type'] ) {
					$ips[] = $record['ip'] ?? $record['ipv6'] ?? '';
				}
			}
		}

		return array_values( array_unique( $ips ) );
	}

	private static function public_address( string $ip ): bool {
		$address = inet_pton( $ip );
		if ( false === $address ) {
			return false;
		}

		$ipv4    = 4 === strlen( $address );
		$special = $ipv4
			? array( '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3' )
			: array( '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20' );

		if ( ! $ipv4 && ! self::in_range( $address, '2000::/3' ) ) {
			return false;
		}
		foreach ( $special as $range ) {
			if ( self::in_range( $address, $range ) ) {
				return false;
			}
		}
		return true;
	}

	private static function in_range( string $address, string $range ): bool {
		list( $network, $prefix ) = explode( '/', $range, 2 );
		$target                   = inet_pton( $network );
		if ( false === $target ) {
			return false;
		}
		$bytes = intdiv( (int) $prefix, 8 );
		if ( substr( $address, 0, $bytes ) !== substr( $target, 0, $bytes ) ) {
			return false;
		}
		$bits = (int) $prefix % 8;
		return 0 === $bits || 0 === ( ( ord( $address[ $bytes ] ) ^ ord( $target[ $bytes ] ) ) >> ( 8 - $bits ) );
	}
}
