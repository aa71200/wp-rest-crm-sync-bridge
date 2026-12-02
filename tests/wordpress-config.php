<?php
/**
 * Environment-backed configuration for a disposable WordPress database.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress owns these constants.
$wprb_core = getenv( 'WPRB_TEST_CORE' );
$wprb_db   = getenv( 'WPRB_TEST_DB' );
if ( ! $wprb_core || ! is_file( $wprb_core . '/wp-settings.php' ) || ! $wprb_db || ! preg_match( '/(?:^|_)tests(?:_|$)/', $wprb_db ) ) {
	echo "Set WPRB_TEST_CORE and use a disposable WPRB_TEST_DB with a tests name segment.\n";
	exit( 1 );
}

define( 'ABSPATH', rtrim( $wprb_core, '/\\' ) . '/' );
define( 'DB_NAME', $wprb_db );
define( 'DB_USER', false === getenv( 'WPRB_TEST_DB_USER' ) ? 'root' : (string) getenv( 'WPRB_TEST_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'WPRB_TEST_DB_PASSWORD' ) );
define( 'DB_HOST', false === getenv( 'WPRB_TEST_DB_HOST' ) ? '127.0.0.1' : (string) getenv( 'WPRB_TEST_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.test' );
define( 'WP_TESTS_EMAIL', 'test@example.test' );
define( 'WP_TESTS_TITLE', 'CRM Sync Bridge Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );

$table_prefix = 'wprb_test_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads this global.
