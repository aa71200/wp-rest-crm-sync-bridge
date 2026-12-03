<?php
/**
 * Plugin Name: WP REST CRM Sync Bridge
 * Description: Signed CRM contact webhooks, outbound user sync, and a WordPress admin event log.
 * Version: 1.2.0
 * Author: Amirhossein · CodexaWP
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Text Domain: wp-rest-crm-sync-bridge
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

use CodexaWP\RestCrmBridge\Plugin;
use CodexaWP\RestCrmBridge\Schema;

defined( 'ABSPATH' ) || exit;

define( 'WPRB_VERSION', '1.2.0' );
define( 'WPRB_PATH', plugin_dir_path( __FILE__ ) );

require_once WPRB_PATH . 'includes/class-endpoint-policy.php';
require_once WPRB_PATH . 'includes/class-settings.php';
require_once WPRB_PATH . 'includes/class-schema.php';
require_once WPRB_PATH . 'includes/class-event-store.php';
require_once WPRB_PATH . 'includes/class-auth-verifier.php';
require_once WPRB_PATH . 'includes/class-crm-client.php';
require_once WPRB_PATH . 'includes/class-contact-sync.php';
require_once WPRB_PATH . 'includes/class-rest-controller.php';
require_once WPRB_PATH . 'includes/class-admin-controller.php';
require_once WPRB_PATH . 'includes/class-admin-page.php';
require_once WPRB_PATH . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Schema::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		Plugin::boot( __FILE__ );
	}
);
