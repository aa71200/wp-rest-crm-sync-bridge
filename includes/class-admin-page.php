<?php
/**
 * Mount the React application on the Tools screen.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

final class Admin_Page {

	private const SLUG = 'wprb-crm-sync';
	private string $file;
	private string $path;
	private string $screen = '';

	public function __construct( string $file ) {
		$this->file = $file;
		$this->path = plugin_dir_path( $file );
	}

	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function register(): void {
		$page         = add_management_page(
			__( 'CRM Sync Bridge', 'wp-rest-crm-sync-bridge' ),
			__( 'CRM Sync Bridge', 'wp-rest-crm-sync-bridge' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
		$this->screen = is_string( $page ) ? $page : '';
	}

	public function enqueue( string $screen ): void {
		if ( $screen !== $this->screen || ! $this->assets_present() ) {
			return;
		}

		$asset = require $this->path . 'build/index.asset.php';
		wp_enqueue_script( self::SLUG, plugins_url( 'build/index.js', $this->file ), $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( self::SLUG, plugins_url( 'build/index.css', $this->file ), array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::SLUG, 'rtl', 'replace' );
		wp_set_script_translations( self::SLUG, 'wp-rest-crm-sync-bridge', $this->path . 'languages' );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'CRM Sync Bridge', 'wp-rest-crm-sync-bridge' ) . '</h1>';
		if ( ! $this->assets_present() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The admin build is missing. Install the plugin ZIP or build the source with npm run build.', 'wp-rest-crm-sync-bridge' ) . '</p></div>';
		} else {
			echo '<div id="wprb-admin"></div>';
		}
		echo '</div>';
	}

	private function assets_present(): bool {
		return is_readable( $this->path . 'build/index.asset.php' )
			&& is_readable( $this->path . 'build/index.js' ) && is_readable( $this->path . 'build/index.css' );
	}
}
