<?php
/**
 * Remove owned settings and optionally the event ledger.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

use CodexaWP\RestCrmBridge\Schema;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-schema.php';

if ( ! is_multisite() ) {
	Schema::uninstall();
	return;
}

// Existing installations may have options left over from the standalone bridge.
$wprb_offset = 0;
do {
	$wprb_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 100,
			'offset' => $wprb_offset,
		)
	);
	foreach ( $wprb_sites as $wprb_site ) {
		switch_to_blog( (int) $wprb_site );
		try {
			Schema::uninstall();
		} finally {
			restore_current_blog();
		}
	}
	$wprb_count   = count( $wprb_sites );
	$wprb_offset += $wprb_count;
} while ( 100 === $wprb_count );
