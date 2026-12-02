<?php
/**
 * Run a signed REST delivery in a separate test-process database connection.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

use CodexaWP\RestCrmBridge\Auth_Verifier;
use CodexaWP\RestCrmBridge\Plugin;
use CodexaWP\RestCrmBridge\Rest_Controller;

if ( 'cli' !== PHP_SAPI || 5 !== count( $argv ) ) {
	exit( 1 );
}
require __DIR__ . '/wordpress-config.php';
require ABSPATH . 'wp-settings.php';
$wprb_plugin = dirname( __DIR__ ) . '/wp-rest-crm-sync-bridge.php';
require $wprb_plugin;
Plugin::boot( $wprb_plugin );

list( , $wprb_fixture, $wprb_secret, $wprb_barrier, $wprb_mode ) = $argv;
$wprb_writes = 0;

if ( 'first' === $wprb_mode ) {
	add_filter(
		'update_user_metadata',
		static function ( $check, $user_id, $key ) use ( $wprb_barrier ) {
			if ( '_wprb_crm_status' === $key ) {
				file_put_contents( $wprb_barrier . '.entered', '1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$until = microtime( true ) + 12;
				while ( ! is_file( $wprb_barrier . '.second' ) && microtime( true ) < $until ) {
					usleep( 20000 );
					clearstatcache();
				}
				if ( ! is_file( $wprb_barrier . '.second' ) ) {
					throw new RuntimeException( 'The overlapping delivery did not finish.' );
				}
			}
			return $check;
		},
		10,
		3
	);
}

$wprb_count_write = static function ( $meta_id, $user_id, $key ) use ( &$wprb_writes ): void {
	if ( '_wprb_crm_status' === $key ) {
		++$wprb_writes;
	}
};
add_action( 'added_user_meta', $wprb_count_write, 10, 3 );
add_action( 'updated_user_meta', $wprb_count_write, 10, 3 );

$wprb_body    = base64_decode( $wprb_fixture, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the test fixture supplied on the CLI.
$wprb_time    = (string) time();
$wprb_request = new WP_REST_Request( 'POST', Rest_Controller::WEBHOOK );
$wprb_request->set_header( 'Content-Type', 'application/json' );
$wprb_request->set_header( 'X-WPRB-Timestamp', $wprb_time );
$wprb_request->set_header( 'X-WPRB-Signature', Auth_Verifier::compute_signature( $wprb_time, $wprb_body, $wprb_secret ) );
$wprb_request->set_body( $wprb_body );
$wprb_response = rest_do_request( $wprb_request );

if ( 'second' === $wprb_mode ) {
	file_put_contents( $wprb_barrier . '.second', '1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
}
echo wp_json_encode(
	array(
		'http'   => $wprb_response->get_status(),
		'result' => $wprb_response->get_data(),
		'writes' => $wprb_writes,
	)
); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Machine-readable test process output.
