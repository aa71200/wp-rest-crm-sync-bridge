<?php
/**
 * Event storage lifecycle.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

final class Schema {

	public const VERSION_OPTION  = 'wprb_db_version';
	public const LEGACY_UNTIL    = 'wprb_legacy_dedupe_until';
	public const CRON            = 'wprb_clean_sync_events';
	public const ASYNC_SYNC_CRON = 'wprb_async_user_sync';
	private const VERSION        = '1';
	private const TABLE_MARKER   = 'WP REST CRM Sync Bridge event ledger';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'crm_sync_events';
	}

	public static function ready(): bool {
		return self::VERSION === get_option( self::VERSION_OPTION );
	}

	public static function supports_site(): bool {
		return ! is_multisite();
	}

	public static function prepare(): bool {
		if ( ! self::supports_site() ) {
			return false;
		}
		if ( ! self::ready() && ! self::upgrade() ) {
			return false;
		}
		if ( false === wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON );
		}
		return true;
	}

	private static function upgrade(): bool {
		global $wpdb;

		$table    = self::table();
		$database = $wpdb->get_var( 'SELECT DATABASE()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Use the physical database name to scope the advisory lock.
		$lock     = 'wprb-schema-' . md5( (string) $database . ':' . $table );
		// dbDelta performs DDL, which cannot share a transaction with the version option.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}

		try {
			if ( self::ready() ) {
				return true;
			}

			$existing = self::table_info();
			if ( $existing && ( self::TABLE_MARKER !== $existing['TABLE_COMMENT'] || 'INNODB' !== strtoupper( $existing['ENGINE'] ) ) ) {
				return false;
			}

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$collation = $wpdb->get_charset_collate();
			$marker    = self::TABLE_MARKER;
			dbDelta(
				"CREATE TABLE {$table} (
					id bigint unsigned NOT NULL AUTO_INCREMENT,
					event_id varbinary(404) NOT NULL,
					direction varchar(8) NOT NULL,
					status varchar(12) NOT NULL,
					user_id bigint unsigned NOT NULL DEFAULT 0,
					endpoint_or_source varchar(253) NOT NULL DEFAULT '',
					http_status smallint unsigned DEFAULT NULL,
					summary varchar(250) NOT NULL DEFAULT '',
					error_code varchar(80) NOT NULL DEFAULT '',
					error_message varchar(250) NOT NULL DEFAULT '',
					attempts int unsigned NOT NULL DEFAULT 1,
					attempt_token char(36) NOT NULL,
					fingerprint char(64) NOT NULL DEFAULT '',
					idempotency_key varchar(100) NOT NULL DEFAULT '',
					created_at datetime NOT NULL,
					updated_at datetime NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY event_id (event_id),
					KEY status_updated (status,updated_at),
					KEY direction_status_id (direction,status,id)
				) ENGINE=InnoDB {$collation} COMMENT='{$marker}';"
			);

			$verified = self::table_info();
			$unique   = $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'event_id' AND Non_unique = 0", $table ), 4 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $verified || self::TABLE_MARKER !== $verified['TABLE_COMMENT']
				|| 'INNODB' !== strtoupper( $verified['ENGINE'] ) || array( 'event_id' ) !== $unique ) {
				return false;
			}

			if ( false === get_option( Settings::OPTION, false ) && Settings::has_legacy_settings() ) {
				add_option( self::LEGACY_UNTIL, time() + DAY_IN_SECONDS, '', false );
			}
			if ( ! Settings::migrate() ) {
				return false;
			}
			update_option( self::VERSION_OPTION, self::VERSION, false );
			return self::ready();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** @return array{TABLE_COMMENT: string, ENGINE: string}|null */
	private static function table_info(): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This verifies the engine and ownership before DDL.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT TABLE_COMMENT, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', self::table() ), ARRAY_A );
		return is_array( $row ) && isset( $row['TABLE_COMMENT'], $row['ENGINE'] )
			? array(
				'TABLE_COMMENT' => (string) $row['TABLE_COMMENT'],
				'ENGINE'        => (string) $row['ENGINE'],
			)
			: null;
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		wp_unschedule_hook( self::ASYNC_SYNC_CRON );
	}

	public static function uninstall(): void {
		global $wpdb;

		self::deactivate();
		$info = self::table_info();
		if ( Settings::delete_requested() && self::TABLE_MARKER === ( $info['TABLE_COMMENT'] ?? '' ) ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		Settings::clear();
		delete_option( self::LEGACY_UNTIL );
		delete_option( self::VERSION_OPTION );
	}
}
