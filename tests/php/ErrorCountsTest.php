<?php
/**
 * PHP error counts: collection, grouping, attribution, storage rules and
 * the shared format.
 *
 * @package Site_Portrait
 */

use PHPUnit\Framework\TestCase;
use Site_Portrait\Error_Counts;
use Site_Portrait\Error_Fingerprint;
use Site_Portrait\Error_Recorder;

require_once __DIR__ . '/MemoryErrorStorage.php';

final class ErrorCountsTest extends TestCase {

	const KEY  = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
	const ROOT = '/srv/www/example';

	/** @var float */
	private $now;

	/** @var Error_Recorder */
	private $recorder;

	/** @var MemoryErrorStorage */
	private $storage;

	/** @var int */
	private $handlers = 0;

	protected function setUp(): void {
		$this->now      = (float) strtotime( '2026-12-04 15:00:00 UTC' );
		$this->recorder = new Error_Recorder(
			self::KEY,
			function () {
				return $this->now;
			}
		);
		$this->storage  = new MemoryErrorStorage();
	}

	protected function tearDown(): void {
		while ( $this->handlers > 0 ) {
			restore_error_handler();
			--$this->handlers;
		}
	}

	private function roots() {
		return array(
			'plugins'    => self::ROOT . '/wp-content/plugins',
			'mu_plugins' => self::ROOT . '/wp-content/mu-plugins',
			'themes'     => array( self::ROOT . '/wp-content/themes' ),
			'abspath'    => self::ROOT,
		);
	}

	/**
	 * Installs a "previous" handler that records calls, then the recorder.
	 */
	private function install( array &$previous_calls ) {
		set_error_handler(
			static function ( $errno ) use ( &$previous_calls ) {
				$previous_calls[] = $errno;
				return true;
			}
		);
		++$this->handlers;
		$this->recorder->install_handler();
		++$this->handlers;
	}

	private function portrait_days() {
		$this->recorder->flush( $this->storage, $this->roots() );
		$days = Error_Recorder::days( $this->now );
		return Error_Recorder::format_days(
			$this->storage->read( $days ),
			$days,
			static function ( $type, $slug ) {
				return 'acme-sync' === $slug ? '2.4.1' : null;
			}
		);
	}

	public function test_warning_is_counted_and_previous_handler_called() {
		$previous = array();
		$this->install( $previous );
		trigger_error( 'Something odd', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error

		$this->assertSame( array( E_USER_WARNING ), $previous, 'the previous handler is called' );
		$days = $this->portrait_days();
		$this->assertSame( 1, $days[0]['totals']['warning'] );
		$this->assertSame( 'E_USER_WARNING', $days[0]['groups'][0]['type'] );
		$this->assertSame( 'warning', $days[0]['groups'][0]['level'] );
	}

	public function test_silenced_error_is_ignored() {
		$previous = array();
		$this->install( $previous );
		@trigger_error( 'Silenced', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DevelopmentFunctions.error_log_trigger_error

		$this->assertFalse( $this->recorder->has_counts() );
		$this->assertCount( 1, $previous, 'the previous handler still sees it' );
	}

	public function test_notice_is_ignored() {
		$previous = array();
		$this->install( $previous );
		trigger_error( 'Just a notice', E_USER_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error

		$this->assertFalse( $this->recorder->has_counts() );
	}

	public function test_without_previous_handler_php_handles_the_error() {
		$this->assertFalse( $this->recorder->handle_error( E_WARNING, 'x', '', 0 ) );
	}

	public function test_attribution() {
		$roots = $this->roots();
		$this->assertSame(
			array(
				'component' => array(
					'type' => 'plugin',
					'slug' => 'acme-sync',
				),
				'file'      => 'includes/class-sync.php',
			),
			Error_Fingerprint::attribute( self::ROOT . '/wp-content/plugins/acme-sync/includes/class-sync.php', $roots )
		);
		$this->assertSame( array( 'plugin', 'hello', 'hello.php' ), $this->where( self::ROOT . '/wp-content/plugins/hello.php' ) );
		$this->assertSame( array( 'mu-plugin', 'loader', 'loader.php' ), $this->where( self::ROOT . '/wp-content/mu-plugins/loader.php' ) );
		$this->assertSame( array( 'theme', 'twentytwenty', 'functions.php' ), $this->where( self::ROOT . '/wp-content/themes/twentytwenty/functions.php' ) );
		$this->assertSame( array( 'core', 'wordpress', 'wp-includes/functions.php' ), $this->where( self::ROOT . '/wp-includes/functions.php' ) );
		$this->assertSame( array( 'core', 'wordpress', 'wp-admin/includes/file.php' ), $this->where( self::ROOT . '/wp-admin/includes/file.php' ) );
		$this->assertSame( array( null, null, null ), $this->where( self::ROOT . '/wp-content/object-cache.php' ) );
		$this->assertSame( array( null, null, null ), $this->where( '/usr/share/php/Foo.php' ) );
	}

	private function where( $file ) {
		$result = Error_Fingerprint::attribute( $file, $this->roots() );
		return array( $result['component']['type'] ?? null, $result['component']['slug'] ?? null, $result['file'] );
	}

	public function test_messages_differing_by_values_share_a_group() {
		$file = self::ROOT . '/wp-content/plugins/acme-sync/includes/class-sync.php';
		$this->recorder->record( 'warning', 'E_WARNING', null, $file, 212, 'Undefined array key 42 for user jane@example.com in /srv/www/example/x.php' );
		$this->recorder->record( 'warning', 'E_WARNING', null, $file, 212, 'Undefined array key 7 for user joe@example.org in /srv/www/example/y.php' );
		$this->recorder->record( 'warning', 'E_WARNING', null, $file, 212, 'Another message' );

		$this->assertSame(
			Error_Fingerprint::message_hash( 'Undefined array key 42', self::KEY ),
			Error_Fingerprint::message_hash( 'Undefined array key 1234', self::KEY )
		);
		$days = $this->portrait_days();
		$this->assertCount( 2, $days[0]['groups'] );
		$this->assertSame( 2, $days[0]['groups'][0]['count'] );
		$this->assertSame( 3, $days[0]['totals']['warning'] );
		$this->assertSame(
			array(
				'type'    => 'plugin',
				'slug'    => 'acme-sync',
				'version' => '2.4.1',
			),
			$days[0]['groups'][0]['component']
		);
	}

	public function test_group_id_is_stable_from_day_to_day() {
		$file = self::ROOT . '/wp-content/plugins/acme-sync/a.php';
		$this->recorder->record( 'warning', 'E_WARNING', null, $file, 3, 'Oops 1' );
		$first = $this->portrait_days()[0]['groups'][0]['id'];
		$this->now += 86400;
		$this->recorder->record( 'warning', 'E_WARNING', null, $file, 3, 'Oops 2' );
		$days = $this->portrait_days();
		$this->assertSame( $first, $days[0]['groups'][0]['id'] );
		$this->assertSame( $first, $days[1]['groups'][0]['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $first );
	}

	public function test_wordpress_deprecations_are_counted_apart() {
		$frames = array(
			array(
				'file'     => self::ROOT . '/wp-includes/class-wp-hook.php',
				'line'     => 324,
				'function' => 'do_action',
			),
			array(
				'file'     => self::ROOT . '/wp-includes/functions.php',
				'line'     => 5654,
				'function' => '_deprecated_function',
			),
			array(
				'file'     => self::ROOT . '/wp-content/themes/oldtheme/functions.php',
				'line'     => 12,
				'function' => 'get_page_by_title',
			),
		);
		$this->recorder->record_wp_deprecation( 'deprecated_function_run', array( 'get_page_by_title', 'WP_Query', '6.2.0' ), $frames, self::ROOT, self::ROOT . '/wp-content/plugins/ctrlweb-site-portrait' );
		$this->recorder->record( 'warning', 'E_WARNING', null, self::ROOT . '/wp-content/themes/oldtheme/functions.php', 20, 'w' );

		$days = $this->portrait_days();
		$this->assertSame( 1, $days[0]['totals']['warning'] );
		$this->assertCount( 1, $days[0]['groups'] );
		$this->assertSame( 1, $days[0]['deprecations']['total'] );
		$group = $days[0]['deprecations']['groups'][0];
		$this->assertSame( 'deprecated', $group['level'] );
		$this->assertSame( 'deprecated_function_run', $group['type'] );
		$this->assertSame( 'functions.php', $group['file'] );
		$this->assertSame( 12, $group['line'] );
		$this->assertSame( 'oldtheme', $group['component']['slug'] );
	}

	public function test_wp_debug_deprecation_is_not_counted_twice() {
		$this->assertTrue(
			Error_Fingerprint::raised_by_wp_deprecation(
				array(
					array( 'function' => 'handle_error' ),
					array( 'function' => 'trigger_error' ),
					array( 'function' => 'wp_trigger_error' ),
					array( 'function' => '_deprecated_function' ),
				)
			)
		);
		$this->assertFalse( Error_Fingerprint::raised_by_wp_deprecation( array( array( 'function' => 'my_plugin_function' ) ) ) );
		$this->assertContains( 'deprecated_class_run', Error_Fingerprint::WP_DEPRECATION_HOOKS );
		$this->assertContains( 'deprecated_constructor_run', Error_Fingerprint::WP_DEPRECATION_HOOKS );
	}

	public function test_fatal_errors_and_uncaught_exceptions() {
		$this->recorder->record_fatal(
			array(
				'type'    => E_ERROR,
				'message' => "Uncaught Acme\\SyncException: Remote 500 in /srv/www/example/wp-content/plugins/acme-sync/a.php:9\nStack trace:\n#0 {main}",
				'file'    => self::ROOT . '/wp-content/plugins/acme-sync/a.php',
				'line'    => 9,
			)
		);
		$this->recorder->record_fatal(
			array(
				'type'    => E_PARSE,
				'message' => 'syntax error',
				'file'    => self::ROOT . '/wp-content/plugins/acme-sync/b.php',
				'line'    => 1,
			)
		);
		// Already seen by the error handler: not counted again at shutdown.
		$this->recorder->record_fatal(
			array(
				'type'    => E_USER_ERROR,
				'message' => 'x',
				'file'    => '',
				'line'    => 0,
			)
		);
		$this->recorder->record_fatal( null );

		$days  = $this->portrait_days();
		$types = array_column( $days[0]['groups'], 'type' );
		sort( $types );
		$this->assertSame( array( 'Acme\\SyncException', 'E_PARSE' ), $types );
		$this->assertSame( 2, $days[0]['totals']['critical'] );
		$this->assertNull( $days[0]['groups'][0]['code'] );
	}

	public function test_daily_group_cap() {
		for ( $i = 0; $i < Error_Recorder::DAILY_GROUP_CAP; $i++ ) {
			$this->recorder->record( 'warning', 'E_WARNING', null, self::ROOT . "/wp-content/plugins/p{$i}/a.php", 1, 'm' );
		}
		$this->recorder->flush( $this->storage, $this->roots() );
		$this->assertSame( 200, $this->storage->group_counts( '2026-12-04' )['errors'] );

		$this->recorder->record( 'warning', 'E_WARNING', null, self::ROOT . '/wp-content/plugins/new/a.php', 1, 'm' );
		$this->recorder->record( 'warning', 'E_WARNING', null, self::ROOT . '/wp-content/plugins/p0/a.php', 1, 'm' );
		$this->recorder->record( 'deprecated', 'E_DEPRECATED', null, self::ROOT . '/wp-content/plugins/new/a.php', 1, 'd' );
		$days = $this->portrait_days();

		$this->assertSame( 200, $this->storage->group_counts( '2026-12-04' )['errors'], 'no new error group beyond the cap' );
		$this->assertSame( 1, $this->storage->group_counts( '2026-12-04' )['deprecations'], 'deprecations have their own cap' );
		$this->assertSame( 202, $days[0]['totals']['warning'], 'totals still grow' );
		$this->assertCount( 20, $days[0]['groups'] );
		$this->assertSame( 180, $days[0]['groups_omitted'] );
		$this->assertSame( 2, $days[0]['groups'][0]['count'], 'existing groups still grow' );
	}

	public function test_day_change_and_purge() {
		$file = self::ROOT . '/wp-content/plugins/acme-sync/a.php';
		foreach ( array( 0, 1, 2 ) as $day ) {
			$this->now = (float) strtotime( '2026-12-02 23:59:00 UTC' ) + $day * 86400;
			$this->recorder->record( 'error', 'E_USER_ERROR', null, $file, 1, 'm' );
			$this->recorder->flush( $this->storage, $this->roots() );
		}
		$days = $this->portrait_days();

		$this->assertSame( array( '2026-12-04', '2026-12-03' ), array_column( $days, 'date' ) );
		$this->assertSame( 1, $days[0]['totals']['error'] );
		$this->assertSame( 1, $days[1]['totals']['error'] );
		$this->assertSame( array( '2026-12-03', '2026-12-04' ), array_values( array_unique( array_column( $this->storage->totals, 'day' ) ) ), 'older days are purged' );

		// A day without errors is still listed, with zero totals.
		$this->now += 86400;
		$days       = $this->portrait_days();
		$this->assertSame( '2026-12-05', $days[0]['date'] );
		$this->assertSame(
			array(
				'warning'   => 0,
				'error'     => 0,
				'critical'  => 0,
				'alert'     => 0,
				'emergency' => 0,
			),
			$days[0]['totals']
		);
		$this->assertSame( array(), $days[0]['groups'] );
		$this->assertSame( 0, $days[0]['deprecations']['total'] );
	}

	public function test_option_follows_the_paired_service() {
		$pairing = array( 'service' => array( 'origin' => 'https://service.example' ) );

		$this->assertFalse( Error_Counts::allowed( null, $pairing ), 'off by default' );
		$this->assertTrue(
			Error_Counts::allowed(
				array(
					'origin' => 'HTTPS://Service.Example:443/',
					'since'  => 1,
				),
				$pairing
			),
			'origins are normalised before comparing'
		);
		$this->assertFalse(
			Error_Counts::allowed(
				array(
					'origin' => 'https://other.example',
					'since'  => 1,
				),
				$pairing
			),
			'another service does not inherit it'
		);
		$this->assertFalse(
			Error_Counts::allowed(
				array(
					'origin' => 'https://service.example',
					'since'  => 1,
				),
				null
			),
			'nothing without a pairing'
		);
	}

	public function test_counts_are_not_written_once_the_authorization_changed() {
		$current = array(
			'origin' => 'https://service.example',
			'since'  => 1000,
		);
		$this->assertTrue( Error_Counts::still_authorized( 1000, $current ) );
		$this->assertFalse( Error_Counts::still_authorized( 1000, null ), 'unticked or disconnected during the request' );
		$this->assertFalse(
			Error_Counts::still_authorized(
				1000,
				array(
					'origin' => 'https://service.example',
					'since'  => 2000,
				)
			),
			'authorized again during the request: counting restarted from zero'
		);
		$this->assertFalse( Error_Counts::still_authorized( null, $current ), 'not counting at the start of the request' );
	}

	public function test_origin_normalisation() {
		$this->assertSame( 'https://service.example', Error_Counts::normalize_origin( 'HTTPS://Service.Example/' ) );
		$this->assertSame( 'https://service.example', Error_Counts::normalize_origin( 'https://service.example:443' ) );
		$this->assertSame( 'https://service.example:8443', Error_Counts::normalize_origin( 'https://service.example:8443/path' ) );
		$this->assertSame( 'http://service.test', Error_Counts::normalize_origin( 'http://service.test:80' ) );
		$this->assertNull( Error_Counts::normalize_origin( 'service.example' ) );
	}

	public function test_code_rules() {
		$this->assertNull( Error_Fingerprint::code( 0 ) );
		$this->assertNull( Error_Fingerprint::code( '' ) );
		$this->assertNull( Error_Fingerprint::code( null ) );
		$this->assertSame( '42', Error_Fingerprint::code( 42 ) );
		$this->assertSame( 'HY000', Error_Fingerprint::code( 'HY000' ) );
	}

	public function test_portrait_carries_no_path_and_no_message() {
		$this->recorder->record( 'warning', 'E_WARNING', null, self::ROOT . '/wp-content/plugins/acme-sync/a.php', 3, 'Cannot open /srv/www/example/secret.txt for jane@example.com' );
		$this->recorder->record( 'warning', 'E_WARNING', null, '/usr/share/php/Vendor/Lib.php', 8, 'Library warning' );
		$this->recorder->record_fatal(
			array(
				'type'    => E_ERROR,
				'message' => "Uncaught Exception: boom in /srv/www/example/wp-content/plugins/acme-sync/a.php:3\nStack trace:\n#0 /srv/www/example/index.php(1)",
				'file'    => self::ROOT . '/wp-content/plugins/acme-sync/a.php',
				'line'    => 3,
			)
		);
		$json = json_encode( $this->portrait_days() );

		$this->assertStringNotContainsString( '/srv/', $json );
		$this->assertStringNotContainsString( '/usr/', $json );
		$this->assertStringNotContainsString( 'secret', $json );
		$this->assertStringNotContainsString( 'jane', $json );
		$this->assertStringNotContainsString( 'boom', $json );
		$this->assertStringNotContainsString( 'Library warning', $json );
		$this->assertStringNotContainsString( 'Stack trace', $json );
	}
}
