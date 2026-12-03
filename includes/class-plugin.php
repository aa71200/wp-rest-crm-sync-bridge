<?php
/**
 * Wire the WordPress lifecycle to the sync services.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

final class Plugin {

	public static function boot( string $file ): void {
		add_action(
			'init',
			static function () use ( $file ): void {
				load_plugin_textdomain( 'wp-rest-crm-sync-bridge', false, dirname( plugin_basename( $file ) ) . '/languages' );
			},
			0
		);

		if ( ! Schema::supports_site() ) {
			add_action( 'admin_notices', array( self::class, 'multisite_notice' ) );
			add_action( 'network_admin_notices', array( self::class, 'multisite_notice' ) );
			return;
		}

		add_action(
			'init',
			static function (): void {
				Schema::prepare();
			}
		);
		$events = new Event_Store();
		$auth   = new Auth_Verifier();
		$sync   = new Contact_Sync( $events, new CRM_Client( new Endpoint_Policy() ) );
		$rest   = new Rest_Controller( $auth, $sync );
		$admin  = new Admin_Controller( $auth, $events, $sync );

		add_filter( 'rest_pre_dispatch', array( $rest, 'authenticate_raw_webhook' ), 0, 3 );
		add_action( 'rest_api_init', array( $rest, 'register_routes' ) );
		add_action( 'rest_api_init', array( $admin, 'register_routes' ) );
		add_action( 'user_register', array( $sync, 'schedule_user_sync' ), 20, 1 );
		add_action( 'profile_update', array( $sync, 'schedule_user_sync' ), 20, 1 );
		add_action( Schema::ASYNC_SYNC_CRON, array( $sync, 'run_scheduled_sync' ), 10, 1 );
		add_action( Schema::CRON, array( $events, 'cleanup' ) );
		( new Admin_Page( $file ) )->hooks();
	}

	public static function activate(): void {
		if ( ! Schema::supports_site() ) {
			wp_die( esc_html__( 'CRM Sync Bridge supports single-site WordPress installations.', 'wp-rest-crm-sync-bridge' ) );
		}
		if ( ! Schema::prepare() ) {
			wp_die( esc_html__( 'CRM Sync Bridge could not prepare its event table.', 'wp-rest-crm-sync-bridge' ) );
		}
	}

	public static function multisite_notice(): void {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'CRM Sync Bridge is paused on this Multisite installation.', 'wp-rest-crm-sync-bridge' ) . '</p></div>';
		}
	}
}
