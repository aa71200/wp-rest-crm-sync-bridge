<?php
/**
 * Atomic event claims and history queries.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WP_Error;

/**
 * @phpstan-type Event array{id: int, event_id: string, direction: string, status: string, user_id: int, endpoint_or_source: string, http_status: int|null, summary: string, error_code: string, error_message: string, attempts: int, attempt_token: string, fingerprint: string, idempotency_key: string, created_at: string, updated_at: string}
 */
final class Event_Store {

	/** @return array{owned: bool, event: Event}|WP_Error */
	public function claim( string $key, string $direction, int $user_id = 0, string $source = '', string $fingerprint = '', string $idempotency_key = '' ): array|WP_Error {
		global $wpdb;

		if ( ! Schema::ready() ) {
			return self::unavailable();
		}

		$token = wp_generate_uuid4();
		$now   = self::now();
		// Ownership comes from the token written by the UNIQUE insert, independent of MySQL's affected-row mode.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (event_id, direction, status, user_id, endpoint_or_source, fingerprint, idempotency_key, attempt_token, created_at, updated_at)
			 VALUES (%s, %s, 'retrying', %d, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE id = id",
				Schema::table(),
				$key,
				$direction,
				$user_id,
				$source,
				$fingerprint,
				$idempotency_key,
				$token,
				$now,
				$now
			)
		);
		if ( false === $inserted ) {
			return self::unavailable();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s', Schema::table(), $key ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return self::unavailable();
		}
		$event = self::record( $row );
		return array(
			'owned' => hash_equals( $event['attempt_token'], $token ),
			'event' => $event,
		);
	}

	/** @return Event|WP_Error */
	public function find( int $id ): array|WP_Error {
		global $wpdb;
		if ( ! Schema::ready() ) {
			return self::unavailable();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table(), $id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return self::unavailable();
		}
		return is_array( $row ) ? self::record( $row ) : new WP_Error( 'wprb_event_missing', __( 'The sync event no longer exists.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 404 ) );
	}

	/** @param Event $event Previous attempt. */
	public function retry( array $event ): string|WP_Error {
		global $wpdb;
		$token = wp_generate_uuid4();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'retrying', attempts = attempts + 1, attempt_token = %s, updated_at = %s,
				http_status = NULL, error_code = '', error_message = ''
			 WHERE id = %d AND direction = 'outbound' AND status = 'failed' AND attempt_token = %s",
				Schema::table(),
				$token,
				self::now(),
				$event['id'],
				$event['attempt_token']
			)
		);

		if ( false === $changed ) {
			return self::unavailable();
		}
		return 1 === $changed ? $token : new WP_Error( 'wprb_retry_conflict', __( 'The event changed. Refresh the log before retrying.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 409 ) );
	}

	public function finish( int $id, string $token, string $status, int $user_id, ?int $http_status, string $summary, string $code = '', string $message = '' ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changed = $wpdb->update(
			Schema::table(),
			array(
				'status'        => $status,
				'user_id'       => $user_id,
				'http_status'   => $http_status,
				'summary'       => sanitize_text_field( $summary ),
				'error_code'    => sanitize_key( $code ),
				'error_message' => sanitize_text_field( $message ),
				'updated_at'    => self::now(),
			),
			array(
				'id'            => $id,
				'attempt_token' => $token,
				'status'        => 'retrying',
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);
		return 1 === $changed;
	}

	/** @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}|WP_Error */
	public function page( string $direction, string $status, int $page, int $limit ): array|WP_Error {
		global $wpdb;
		if ( ! Schema::ready() ) {
			return self::unavailable();
		}

		$offset               = ( $page - 1 ) * $limit;
		list( $total, $rows ) = $this->query_page( $direction, $status, $limit, $offset );

		if ( null === $total || ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return self::unavailable();
		}
		return array(
			'items'      => array_map( static fn( array $row ): array => self::public_record( self::record( $row ) ), $rows ),
			'pagination' => array(
				'page'        => $page,
				'per_page'    => $limit,
				'total'       => (int) $total,
				'total_pages' => (int) ceil( (int) $total / $limit ),
			),
		);
	}

	/**
	 * Execute the matching filtered COUNT/SELECT queries so MySQL can use table indexes directly.
	 *
	 * @return array{0: string|null, 1: list<array<string, mixed>>|null}
	 */
	private function query_page( string $direction, string $status, int $limit, int $offset ): array {
		global $wpdb;

		$table = Schema::table();
		if ( '' !== $direction && '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE direction = %s AND status = %s', $table, $direction, $status ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE direction = %s AND status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $direction, $status, $limit, $offset ), ARRAY_A );
			return array( $total, is_array( $rows ) ? array_values( $rows ) : null );
		}

		if ( '' !== $direction ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE direction = %s', $table, $direction ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE direction = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $direction, $limit, $offset ), ARRAY_A );
			return array( $total, is_array( $rows ) ? array_values( $rows ) : null );
		}

		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $status ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $status, $limit, $offset ), ARRAY_A );
			return array( $total, is_array( $rows ) ? array_values( $rows ) : null );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array( $total, is_array( $rows ) ? array_values( $rows ) : null );
	}

	public function cleanup( ?int $now = null ): void {
		global $wpdb;

		if ( ! Schema::ready() ) {
			return;
		}
		$now ??= time();
		// Mark stale attempts terminal before purging old terminal history.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'failed', error_code = 'wprb_attempt_interrupted', error_message = %s, updated_at = %s
			 WHERE status = 'retrying' AND updated_at < %s",
				Schema::table(),
				__( 'The attempt was interrupted before completion.', 'wp-rest-crm-sync-bridge' ),
				self::now( $now ),
				self::now( $now - 15 * MINUTE_IN_SECONDS )
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE status IN ('failed', 'processed') AND updated_at < %s",
				Schema::table(),
				self::now( $now - Settings::retention_days() * DAY_IN_SECONDS )
			)
		);

		if ( (int) get_option( Schema::LEGACY_UNTIL ) <= $now ) {
			delete_option( Schema::LEGACY_UNTIL );
		}
	}

	public static function unavailable(): WP_Error {
		return new WP_Error( 'wprb_store_unavailable', __( 'The sync event store is unavailable.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 503 ) );
	}

	/**
	 * @param array<string, mixed> $row Database row.
	 * @return Event
	 */
	private static function record( array $row ): array {
		return array(
			'id'                 => (int) $row['id'],
			'event_id'           => (string) $row['event_id'],
			'direction'          => (string) $row['direction'],
			'status'             => (string) $row['status'],
			'user_id'            => (int) $row['user_id'],
			'endpoint_or_source' => (string) $row['endpoint_or_source'],
			'http_status'        => null === $row['http_status'] ? null : (int) $row['http_status'],
			'summary'            => (string) $row['summary'],
			'error_code'         => (string) $row['error_code'],
			'error_message'      => (string) $row['error_message'],
			'attempts'           => (int) $row['attempts'],
			'attempt_token'      => (string) $row['attempt_token'],
			'fingerprint'        => (string) $row['fingerprint'],
			'idempotency_key'    => (string) $row['idempotency_key'],
			'created_at'         => (string) $row['created_at'],
			'updated_at'         => (string) $row['updated_at'],
		);
	}

	/**
	 * @param Event $event Internal event.
	 * @return array<string, mixed>
	 */
	private static function public_record( array $event ): array {
		$event['event_id'] = substr( $event['event_id'], 2 );
		$retryable         = 'outbound' === $event['direction'] && 'failed' === $event['status'] && '' !== $event['fingerprint'];
		unset( $event['attempt_token'], $event['fingerprint'], $event['idempotency_key'] );
		return $event + array( 'retryable' => $retryable );
	}

	private static function now( ?int $time = null ): string {
		return gmdate( 'Y-m-d H:i:s', $time ?? time() );
	}
}
