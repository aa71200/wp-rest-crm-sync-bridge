<?php
/**
 * Exercise the unique ledger across concurrent WordPress processes.
 *
 * @package CodexaWP\RestCrmBridge\Tests
 */

namespace CodexaWP\RestCrmBridge\Tests;

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The isolated test exchanges JSON with independent PHP processes over CLI pipes.
use CodexaWP\RestCrmBridge\Event_Store;
use CodexaWP\RestCrmBridge\Schema;
use CodexaWP\RestCrmBridge\Settings;
use PHPUnit\Framework\TestCase;

final class Concurrency_Test extends TestCase {

	public function test_parallel_webhooks_can_only_update_the_contact_once(): void {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The worker processes must see committed test fixtures.
		$old    = get_option( Settings::OPTION );
		$secret = 'overlap-secret-used-only-by-test-workers';
		$key    = 'concurrent-' . wp_generate_uuid4();
		$email  = wp_generate_uuid4() . '@example.test';
		$user   = wp_insert_user(
			array(
				'user_login' => $email,
				'user_email' => $email,
				'user_pass'  => wp_generate_password(),
			)
		);
		self::assertIsInt( $user );
		$signal = tempnam( sys_get_temp_dir(), 'wprb-' );
		self::assertIsString( $signal );
		update_option( Settings::OPTION, array( 'webhook_secret' => $secret ) );
		$fixture = base64_encode(
			wp_json_encode(
				array(
					'event_id' => $key,
					'email'    => $email,
					'status'   => 'qualified',
				)
			)
		); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Pass JSON without command-line quoting differences across platforms.
		$first   = null;

		try {
			$first    = $this->start( $fixture, $secret, $signal, 'first' );
			$deadline = microtime( true ) + 10;
			while ( ! is_file( $signal . '.entered' ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
				clearstatcache();
			}
			self::assertFileExists( $signal . '.entered', 'The first WordPress delivery did not reach its metadata write.' );

			$second    = $this->start( $fixture, $secret, $signal, 'second' );
			$duplicate = $this->finish( $second );
			$owner     = $this->finish( $first );
			$first     = null;
			self::assertSame( 200, $owner['http'] );
			self::assertSame( 200, $duplicate['http'] );
			self::assertTrue( $owner['result']['processed'] );
			self::assertTrue( $duplicate['result']['duplicate'] );
			self::assertSame( 1, $owner['writes'] );
			self::assertSame( 0, $duplicate['writes'] );
			self::assertSame( 'qualified', get_user_meta( $user, '_wprb_crm_status', true ) );
			$events = ( new Event_Store() )->page( 'inbound', 'processed', 1, 100 );
			self::assertCount( 1, array_filter( $events['items'], static fn( array $row ): bool => $row['event_id'] === $key ) );
		} finally {
			if ( is_array( $first ) && is_resource( $first[0] ) ) {
				proc_terminate( $first[0] );
				foreach ( $first[1] as $pipe ) {
					if ( is_resource( $pipe ) ) {
						fclose( $pipe );
					}
				}
				proc_close( $first[0] );
			}
			foreach ( array( $signal, $signal . '.entered', $signal . '.second' ) as $path ) {
				wp_delete_file( $path );
			}
			wp_delete_user( $user );
			$wpdb->delete( Schema::table(), array( 'event_id' => 'i:' . $key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove only this test's committed row.
			update_option( Settings::OPTION, $old );
		}
	}

	/** @return array{resource, array<int, resource>} */
	private function start( string $fixture, string $secret, string $signal, string $mode ): array {
		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/webhook-worker.php', $fixture, $secret, $signal, $mode ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		return array( $process, $pipes );
	}

	/**
	 * @param array{resource, array<int, resource>} $worker Worker process and pipes.
	 * @return array<string, mixed>
	 */
	private function finish( array $worker ): array {
		list( $process, $pipes ) = $worker;
		$out                     = stream_get_contents( $pipes[1] );
		$stderr                  = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), (string) $stderr );
		$result = json_decode( (string) $out, true );
		self::assertIsArray( $result, (string) $out . (string) $stderr );
		return $result;
	}

	public function test_constant_locked_endpoint_allows_saving_unrelated_settings(): void {
		global $wpdb;
		$wpdb->query( 'SET autocommit = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The worker process must read and update committed options without transaction contention.
		$code   = <<<'PHP'
<?php
define( 'WPRB_CRM_ENDPOINT', 'https://locked.example.test/webhook' );
$tests_dir = getcwd();
require $tests_dir . '/wordpress-config.php';
require ABSPATH . 'wp-settings.php';
$plugin = dirname( $tests_dir ) . '/wp-rest-crm-sync-bridge.php';
require $plugin;
$previous = get_option( \CodexaWP\RestCrmBridge\Settings::OPTION );
try {
	update_option( \CodexaWP\RestCrmBridge\Settings::OPTION, array( 'allowed_hosts' => array( 'other.example.test' ) ), false );
	$saved    = \CodexaWP\RestCrmBridge\Settings::save( array( 'retention_days' => 21, 'auto_sync_on_update' => true ) );
	$rejected = \CodexaWP\RestCrmBridge\Settings::save( array( 'endpoint' => 'https://other.example.test/v1' ) );
	echo "\nJSON:" . wp_json_encode(
		array(
			'saved'          => $saved,
			'retention_days' => \CodexaWP\RestCrmBridge\Settings::retention_days(),
			'rejected_code'  => is_wp_error( $rejected ) ? $rejected->get_error_code() : '',
			'rejected_field' => is_wp_error( $rejected ) ? ( $rejected->get_error_data()['field'] ?? '' ) : '',
		)
	) . "\n";
} finally {
	if ( false === $previous ) {
		delete_option( \CodexaWP\RestCrmBridge\Settings::OPTION );
	} else {
		update_option( \CodexaWP\RestCrmBridge\Settings::OPTION, $previous, false );
	}
}
PHP;
		$script = wp_tempnam( 'wprb-locked-' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		self::assertNotFalse( file_put_contents( $script, $code ) );
		try {
			$process = proc_open(
				array( PHP_BINARY, $script ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				dirname( __DIR__ )
			);
			self::assertIsResource( $process );
			fclose( $pipes[0] );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code_exit = proc_close( $process );
			self::assertSame( 0, $code_exit, (string) $stderr );
			self::assertSame( 1, preg_match( '/^JSON:(\{.*\})$/m', (string) $stdout, $match ), 'stdout=' . (string) $stdout . ' stderr=' . (string) $stderr );
			$decoded = json_decode( $match[1], true );
			self::assertIsArray( $decoded );
			self::assertTrue( $decoded['saved'] );
			self::assertSame( 21, $decoded['retention_days'] );
			self::assertSame( 'wprb_invalid_settings', $decoded['rejected_code'] );
			self::assertSame( 'endpoint', $decoded['rejected_field'] );
		} finally {
			wp_delete_file( $script );
		}
	}
}
