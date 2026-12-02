<?php
/**
 * Test installation, settings migration, retention, and opt-in uninstall.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

namespace CodexaWP\RestCrmBridge\Tests;

use CodexaWP\RestCrmBridge\Event_Store;
use CodexaWP\RestCrmBridge\Schema;
use CodexaWP\RestCrmBridge\Settings;
use PHPUnit\Framework\TestCase;

final class Lifecycle_Test extends TestCase {

	public function test_versioned_upgrade_retention_and_both_uninstall_modes(): void {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- dbDelta needs real persistent DDL in this test.
		update_option( Settings::OPTION, array( 'delete_on_uninstall' => true ) );
		Schema::uninstall();

		try {
			update_option( 'wprb_crm_endpoint', 'https://CRM.example.test/api/v1' );
			update_option( 'wprb_webhook_secret', 'legacy-fixture-secret' );
			self::assertTrue( Schema::prepare() );
			self::assertSame( '1', get_option( Schema::VERSION_OPTION ) );
			self::assertSame( array( 'crm.example.test' ), Settings::hosts() );
			self::assertSame( 'legacy-fixture-secret', Settings::value( 'webhook_secret' ) );
			self::assertGreaterThan( time(), get_option( Schema::LEGACY_UNTIL ) );
			self::assertNotFalse( wp_next_scheduled( Schema::CRON ) );

			$store = new Event_Store();
			$old   = $store->claim( 'i:old_retention', 'inbound' )['event'];
			$stale = $store->claim( 'o:stale_attempt', 'outbound' )['event'];
			$fresh = $store->claim( 'i:fresh_attempt', 'inbound' )['event'];
			self::assertTrue( $store->finish( $old['id'], $old['attempt_token'], 'processed', 0, 200, 'lead' ) );
			foreach ( array(
				$old['id']   => 31 * DAY_IN_SECONDS,
				$stale['id'] => HOUR_IN_SECONDS,
			) as $id => $age ) {
				$wpdb->update( Schema::table(), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $age ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$store->cleanup();
			self::assertSame( 'wprb_event_missing', $store->find( $old['id'] )->get_error_code() );
			self::assertSame( 'failed', $store->find( $stale['id'] )['status'] );
			self::assertSame( 'retrying', $store->find( $fresh['id'] )['status'] );

			Schema::uninstall();
			self::assertFalse( wp_next_scheduled( Schema::CRON ) );
			self::assertFalse( get_option( 'wprb_webhook_secret' ) );
			self::assertFalse( get_option( Settings::OPTION ) );
			self::assertTrue( Schema::prepare() );
			self::assertSame( 'failed', $store->find( $stale['id'] )['status'] );
		} finally {
			update_option( Settings::OPTION, array( 'delete_on_uninstall' => true ) );
			Schema::uninstall();
			self::assertFalse( get_option( Schema::VERSION_OPTION ) );
			self::assertTrue( Schema::prepare() );
			self::assertSame( 0, ( new Event_Store() )->page( '', '', 1, 20 )['pagination']['total'] );
		}
	}
}
