<?php
/**
 * WordPress unit tests for the output-buffer capture lifecycle.
 *
 * Named test-zz-buffer.php on purpose: these tests drive the full page
 * replacement pipeline, and some older suites (e.g. test-dam.php) are
 * sensitive to the run order, so this file must load after them.
 *
 * @package     Optimole-WP
 * @subpackage  Tests
 * @copyright   Copyright (c) 2026, ThemeIsle
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 */

/**
 * Class Test_Buffer.
 */
class Test_Buffer extends WP_UnitTestCase {
	const IMG_TAGS = '<div id="wp-custom-header" class="wp-custom-header"><img src="http://example.org/wp-content/themes/twentyseventeen/assets/images/header.jpg" width="2000" height="1200" alt="Test" /></div></div> ';

	/**
	 * The output-buffer nesting level before each test.
	 *
	 * @var int
	 */
	private $base_level = 0;

	public function setUp(): void {
		parent::setUp();
		$settings = new Optml_Settings();
		$settings->update( 'service_data', [
			'cdn_key'    => 'test123',
			'cdn_secret' => '12345',
			'whitelist'  => [ 'example.com', 'example.org' ],
		] );
		$settings->update( 'lazyload', 'disabled' );
		$settings->update( 'cdn', 'enabled' );
		Optml_Url_Replacer::instance()->init();
		Optml_Tag_Replacer::instance()->init();
		Optml_Manager::instance()->init();

		// The shutdown capture is opt-in; most tests below exercise it.
		add_filter( 'optml_capture_at_shutdown', '__return_true' );

		$this->reset_buffer_state();
		$this->base_level = ob_get_level();
	}

	public function tearDown(): void {
		// Make any leftover capture handler a pass-through before cleaning up.
		$this->reset_buffer_state( true );
		while ( ob_get_level() > $this->base_level ) {
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
			if ( ! @ob_end_clean() ) {
				break;
			}
		}
		$this->reset_buffer_state();
		$this->set_error_reader( 'error_get_last' );
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		remove_filter( 'optml_capture_at_shutdown', '__return_false' );
		parent::tearDown();
	}

	/**
	 * Reset Optml_Manager buffer statics between tests.
	 *
	 * @param bool $processed Value for the processed flag.
	 */
	private function reset_buffer_state( $processed = false ) {
		$reflection = new ReflectionClass( Optml_Manager::class );
		foreach ( [ 'ob_started' => false, 'ob_level' => 0, 'ob_processed' => $processed ] as $property => $value ) {
			$prop = $reflection->getProperty( $property );
			$prop->setAccessible( true );
			$prop->setValue( null, $value );
		}
	}

	/**
	 * Swap how Optml_Manager reads the last PHP error.
	 *
	 * @param callable(): (array{type: int, message: string, file: string, line: int}|null) $reader Returns what error_get_last() would.
	 */
	private function set_error_reader( $reader ) {
		$prop = new ReflectionProperty( Optml_Manager::class, 'error_reader' );
		$prop->setAccessible( true );
		$prop->setValue( null, $reader );
	}

	/**
	 * Simulate a request that already died with a fatal error.
	 */
	private function simulate_fatal_error() {
		$this->set_error_reader(
			function () {
				return [
					'type'    => E_ERROR,
					'message' => 'Allowed memory size of 8388608 bytes exhausted',
					'file'    => __FILE__,
					'line'    => __LINE__,
				];
			}
		);
	}

	/**
	 * After a fatal error the default in-handler mode passes the page through unprocessed.
	 */
	public function test_default_mode_passes_page_through_after_fatal_error() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->simulate_fatal_error();
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( self::IMG_TAGS, $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * After a fatal error the shutdown-capture mode echoes the page once, unprocessed,
	 * and late shutdown output is passed through too.
	 */
	public function test_capture_mode_passes_page_through_after_fatal_error() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->simulate_fatal_error();
		$manager->close_buffer();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( self::IMG_TAGS . self::IMG_TAGS, $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * Callbacks on our filters may use output buffering without fataling.
	 *
	 * Before processing moved outside the display handler, the nested
	 * ob_start() below crashed with "Cannot use output buffering in output
	 * buffering display handlers".
	 */
	public function test_filter_callbacks_can_use_output_buffering() {
		$manager = Optml_Manager::instance();
		$probed  = 0;
		add_filter(
			'optml_url_pre_process',
			function ( $html ) use ( &$probed ) {
				ob_start();
				echo 'probe';
				ob_get_clean();
				$probed ++;
				return $html;
			}
		);
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( 1, $probed );
		$this->assertStringContainsString( 'i.optimole.com', $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * A buffer another plugin stacks on top of ours is flushed through its own
	 * handler first, and we process its transformed output — never swallow it.
	 */
	public function test_foreign_buffer_above_is_flushed_first() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		// Third-party handler started after ours, e.g. a minifier.
		ob_start(
			function ( $content ) {
				return $content . '<img src="http://example.org/wp-content/uploads/foreign.jpg">';
			}
		);
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		// Both the page image and the one appended by the foreign handler are optimized.
		$this->assertSame( 2, substr_count( $out, 'i.optimole.com' ) );
		$this->assertStringNotContainsString( '"http://example.org/wp-content/uploads/foreign.jpg', $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * When third-party code force-flushes our buffer before shutdown, the
	 * content is passed through UNPROCESSED: running the filter graph inside a
	 * display handler would make any third-party ob_*() call an uncatchable
	 * fatal. close_buffer() detects the loss without side effects.
	 */
	public function test_third_party_flush_passes_content_through() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		ob_end_flush(); // Third-party force flush of our buffer.
		$this->assertSame( $this->base_level + 1, ob_get_level() );
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'i.optimole.com', $out );
		$this->assertStringContainsString( 'themes/twentyseventeen/assets/images/header.jpg', $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * A third-party flush combined with an output-buffering filter callback
	 * must not fatal. Processing inside the handler would terminate PHP with
	 * "Cannot use output buffering in output buffering display handlers",
	 * which catch ( Throwable ) cannot intercept.
	 */
	public function test_third_party_flush_with_ob_filter_does_not_fatal() {
		$manager = Optml_Manager::instance();
		add_filter(
			'optml_url_pre_process',
			function ( $html ) {
				ob_start();
				echo 'probe';
				ob_get_clean();
				return $html;
			}
		);
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		ob_end_flush(); // Would exit(255) if the handler ran the filter graph.
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'themes/twentyseventeen/assets/images/header.jpg', $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * A foreign buffer that ends up at our recorded nesting level is never
	 * captured or closed: ownership requires our handler identity, not just
	 * the level.
	 */
	public function test_foreign_buffer_at_same_level_is_not_consumed() {
		$manager = Optml_Manager::instance();
		$manager->process_template_redirect_content();
		ob_end_clean(); // Third party discards our buffer...
		ob_start();     // ...and opens its own at the same level.
		echo 'FOREIGN';
		$manager->close_buffer();
		$manager->close_final_buffer();

		$this->assertSame( $this->base_level + 1, ob_get_level() );
		$this->assertSame( 'default output handler', ob_get_status()['name'] );
		$this->assertStringContainsString( 'FOREIGN', ob_get_contents() );
		ob_end_clean();
	}

	/**
	 * Calling process_template_redirect_content() twice must not stack a
	 * second buffer, and the page is processed exactly once.
	 */
	public function test_buffer_started_once() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		$level = ob_get_level();
		$manager->process_template_redirect_content();
		$this->assertSame( $level, ob_get_level() );
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
	}

	/**
	 * An empty buffer closes without output or errors.
	 */
	public function test_empty_buffer_no_output() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		$manager->close_buffer();
		$manager->close_final_buffer();

		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * Output echoed by shutdown callbacks running after close_buffer() is
	 * captured by the re-armed buffer and still processed.
	 */
	public function test_late_shutdown_output_is_processed() {
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( 2, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * Very long URLs (e.g. signed CDN URLs) must not push a replacement
	 * chunk's compiled pattern over PCRE's size limit.
	 */
	public function test_long_url_replacement_stays_within_pcre_limits() {
		$manager = Optml_Manager::instance();
		add_filter(
			'optml_content_url',
			function ( $url ) {
				return 'https://replaced.test/marker';
			}
		);
		$urls = [];
		$html = '';
		for ( $i = 0; $i < 250; $i ++ ) {
			$url    = 'https://example.org/image-' . $i . '.jpg?X-Signature=' . str_repeat( 'a1b2c3d4', 180 ) . '&i=' . $i;
			$urls[] = $url;
			$html  .= '<img src="' . $url . '">';
		}
		$out = $manager->do_url_replacement( $html, $urls );

		$this->assertSame( 250, substr_count( $out, 'https://replaced.test/marker' ) );
		$this->assertStringNotContainsString( 'X-Signature', $out );
	}

	/**
	 * The optml_capture_at_shutdown filter restores the legacy in-handler flow.
	 */
	public function test_legacy_in_handler_mode() {
		add_filter( 'optml_capture_at_shutdown', '__return_false' );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * Without the opt-in the page is processed at shutdown without opening a new buffer.
	 */
	public function test_default_opens_no_buffer_at_shutdown() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		$this->assertSame( $this->base_level + 1, ob_get_level(), 'No buffer is opened at shutdown.' );
		$manager->close_final_buffer();
		$out = ob_get_clean();

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * By default, code that opened a buffer before ours and reads it back on
	 * shutdown priority 0 (FacetWP refresh, Groovy Menu) finds its own buffer on
	 * top, holding the processed page.
	 */
	public function test_default_foreign_buffer_below_can_be_read_back() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$manager = Optml_Manager::instance();
		ob_start();
		ob_start(); // Third-party buffer opened on init, before ours.
		$foreign_level = ob_get_level();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		$this->assertSame( $foreign_level, ob_get_level(), 'The foreign buffer is on top again.' );

		// The third party reads its buffer back on shutdown priority 0.
		$page = ob_get_clean();
		$manager->close_final_buffer();

		$this->assertSame( 1, substr_count( $page, 'i.optimole.com' ) );
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * By default callbacks on our filters may use output buffering: the page is
	 * processed outside the display handler, where a nested ob_start() would
	 * terminate PHP with "Cannot use output buffering in output buffering display handlers".
	 */
	public function test_default_filter_callbacks_can_use_output_buffering_1163() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$probed = 0;
		$probe  = function ( $html ) use ( &$probed ) {
			ob_start();
			echo 'probe';
			ob_get_clean();
			$probed ++;
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$manager->close_final_buffer();
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 1, $probed );
		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * Run the default-mode shutdown sequence after close_buffer(): the
	 * callbacks at core's flush priority, then close_final_buffer().
	 *
	 * Core's wp_ob_end_flush_all() would also close PHPUnit's buffers, so it is
	 * stood in for by a flush down to the test's own outer buffer.
	 *
	 * @param Optml_Manager $manager The manager under test.
	 */
	private function run_core_flush_priority( $manager ) {
		$priority = has_action( 'shutdown', 'wp_ob_end_flush_all' );
		foreach ( $GLOBALS['wp_filter']['shutdown']->callbacks[ $priority ] as $callback ) {
			if ( $callback['function'] === 'wp_ob_end_flush_all' ) {
				while ( ob_get_level() > $this->base_level + 1 ) {
					ob_end_flush();
				}
				continue;
			}
			call_user_func( $callback['function'] );
		}
		$manager->close_final_buffer();
	}

	/**
	 * By default a buffer stacked above ours is left open at close_buffer(); the
	 * page is processed outside the display handler right before core's
	 * wp_ob_end_flush_all() would close our buffer through it.
	 */
	public function test_default_buffer_above_ours_processes_page_outside_handler_1163() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$probe = function ( $html ) {
			ob_start();
			ob_end_clean();
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		ob_start(); // Third-party buffer opened after ours.
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		$this->assertSame( $this->base_level + 3, ob_get_level(), 'The third-party buffer is still open.' );
		$this->assertSame( 'default output handler', ob_get_status()['name'] );

		$this->run_core_flush_priority( $manager );
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * By default the page under a buffer stacked above ours is still processed
	 * outside the display handler when core's wp_ob_end_flush_all() was removed,
	 * or replaced by a flush-all callback after shutdown priority 0.
	 *
	 * @dataProvider removed_core_flush_cases
	 *
	 * @param int|null $replacement_priority Shutdown priority of the flush-all replacing core's, null for none.
	 */
	public function test_default_processes_page_without_core_flush_1163( ?int $replacement_priority ): void {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$probe = function ( string $html ): string {
			ob_start();
			ob_end_clean();
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$base_level   = $this->base_level;
		$flush_to_end = function () use ( $base_level ): void {
			while ( ob_get_level() > $base_level + 1 ) {
				ob_end_flush();
			}
		};
		if ( $replacement_priority !== null ) {
			add_action( 'shutdown', $flush_to_end, $replacement_priority );
		}
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		ob_start(); // Third-party buffer kept above ours, e.g. Autoptimize.
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		// The later shutdown callbacks, in hook order.
		$later = [ [ $manager, 'capture_before_core_flush' ], $flush_to_end ];
		foreach ( $GLOBALS['wp_filter']['shutdown']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( in_array( $callback['function'], $later, true ) ) {
					call_user_func( $callback['function'] );
				}
			}
		}
		$manager->close_final_buffer();
		$flush_to_end(); // PHP's final flush.
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * @return array<string, array{int|null}>
	 */
	public function removed_core_flush_cases(): array {
		return [
			'core flush removed'                 => [ null ],
			'core flush replaced at priority 10' => [ 10 ],
			'core flush replaced at priority 1'  => [ 1 ],
		];
	}

	/**
	 * By default code that opened a buffer after ours and reads it back on
	 * shutdown priority 0 keeps its inserted markup when core's
	 * wp_ob_end_flush_all() was removed, and the page is still processed.
	 */
	public function test_default_foreign_buffer_above_can_be_read_back_without_core_flush(): void {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$probe = function ( string $html ): string {
			ob_start();
			ob_end_clean();
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		ob_start(); // Third-party buffer opened after ours.
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		$this->assertSame( $this->base_level + 3, ob_get_level(), 'The third-party buffer is still open.' );
		$this->assertSame( 0, has_action( 'shutdown', [ $manager, 'capture_before_core_flush' ] ) );

		// The third party reads its buffer back on shutdown priority 0 and inserts its markup.
		$foreign = ob_get_clean();
		$this->assertSame( self::IMG_TAGS, $foreign );
		echo '<nav class="read-back">Menu</nav>' . $foreign; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$manager->capture_before_core_flush();
		$manager->close_final_buffer();
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 1, substr_count( $out, '<nav class="read-back">Menu</nav>' ) );
		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * By default code that opened a buffer after ours and reads it back on
	 * shutdown priority 0 gets its own content, and the page it echoes back
	 * is still processed outside the display handler.
	 */
	public function test_default_foreign_buffer_above_can_be_read_back_1163() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$probe = function ( $html ) {
			ob_start();
			ob_end_clean();
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		ob_start(); // Third-party buffer opened after ours.
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();

		// The third party reads its buffer back on shutdown priority 0.
		$foreign = ob_get_clean();
		$this->assertSame( self::IMG_TAGS, $foreign );
		echo $foreign; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$this->run_core_flush_priority( $manager );
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * A warning earlier in the request still lets the shutdown capture process the page.
	 */
	public function test_default_mode_processes_page_after_a_warning() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$this->set_error_reader(
			function () {
				return [
					'type'    => E_USER_WARNING,
					'message' => 'earlier warning',
					'file'    => __FILE__,
					'line'    => __LINE__,
				];
			}
		);
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$out = ob_get_clean();

		$this->assertSame( 1, substr_count( $out, 'i.optimole.com' ) );
	}

	/**
	 * By default a buffer flushed before shutdown, e.g. by spawn_cron() under
	 * ALTERNATE_WP_CRON after SG Optimizer opened ours on init, is passed through
	 * unprocessed: running our filters inside the display handler would make a
	 * buffering callback an uncatchable fatal.
	 */
	public function test_default_early_flush_passes_content_through_1163() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$probed = 0;
		$probe  = function ( $html ) use ( &$probed ) {
			ob_start();
			ob_end_clean();
			$probed ++;
			return $html;
		};
		add_filter( 'optml_url_pre_process', $probe );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		ob_start(); // spawn_cron() opens a buffer for its redirect body...
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		while ( ob_get_level() > $this->base_level + 1 ) { // ...and flushes all buffers, as wp_ob_end_flush_all() does.
			ob_end_flush();
		}
		$manager->close_buffer();
		$this->run_core_flush_priority( $manager );
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $probe );

		$this->assertSame( 0, $probed );
		$this->assertSame( self::IMG_TAGS, $out );
		$this->assertSame( $this->base_level, ob_get_level() );
	}

	/**
	 * By default an exception thrown during the replacement never breaks the page.
	 */
	public function test_default_exception_passes_content_through() {
		remove_filter( 'optml_capture_at_shutdown', '__return_true' );
		$thrower = function () {
			throw new RuntimeException( 'broken third-party callback' );
		};
		add_filter( 'optml_url_pre_process', $thrower );
		// The bootstrap logger var_dumps into the page buffer.
		remove_all_actions( 'optml_log' );
		$manager = Optml_Manager::instance();
		ob_start();
		$manager->process_template_redirect_content();
		echo self::IMG_TAGS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$manager->close_buffer();
		$out = ob_get_clean();
		remove_filter( 'optml_url_pre_process', $thrower );

		$this->assertSame( self::IMG_TAGS, $out );
	}
}
