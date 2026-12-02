<?php
/**
 * Load the upstream WordPress PHPUnit harness and plugin.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

$wprb_tests = getenv( 'WPRB_TEST_SUITE' );
if ( ! $wprb_tests || ! is_file( $wprb_tests . '/includes/functions.php' ) ) {
	echo "Set WPRB_TEST_SUITE to wordpress-develop/tests/phpunit.\n";
	exit( 1 );
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's test bootstrap reads these constants.
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wordpress-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $wprb_tests . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/wp-rest-crm-sync-bridge.php';
	}
);

require $wprb_tests . '/includes/bootstrap.php';
