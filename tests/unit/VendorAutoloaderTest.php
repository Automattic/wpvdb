<?php
/**
 * The plugin's Composer loader must stay off when another php-ai-client is
 * available (WordPress 7.0+), so the bundled copy can't shadow it.
 *
 * Each test runs in its own process: autoloader registrations and loaded
 * classes can't be undone within one.
 *
 * @package WPVDB
 */

namespace WPVDB\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/wpvdb-runtime.php';

class VendorAutoloaderTest extends TestCase {

	const AUTOLOAD_FILE = __DIR__ . '/../fixtures/vendor-autoload/autoload.php';

	private function fixture_loader_is_registered() {
		foreach ( spl_autoload_functions() as $autoloader ) {
			if ( is_array( $autoloader ) && $autoloader[0] === ( $GLOBALS['wpvdb_fixture_loader'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_loader_stays_off_when_core_provides_the_ai_client() {
		$bundled = \wpvdb_load_vendor_autoloader( self::AUTOLOAD_FILE, '__return_true' );

		$this->assertFalse( $bundled );
		$this->assertFalse( $this->fixture_loader_is_registered() );
		$this->assertFalse( class_exists( 'WPVDBFixture\\Vendor\\Sample' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_loader_is_used_when_no_other_ai_client_exists() {
		$bundled = \wpvdb_load_vendor_autoloader( self::AUTOLOAD_FILE, '__return_false' );

		$this->assertTrue( $bundled );
		$this->assertSame( $GLOBALS['wpvdb_fixture_loader'], spl_autoload_functions()[0][0], 'The bundled loader keeps its prepended position.' );
		$this->assertTrue( class_exists( 'WPVDBFixture\\Vendor\\Sample' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_probe_runs_without_the_bundled_loader_even_if_it_was_already_included() {
		require self::AUTOLOAD_FILE;
		$registered_during_probe = null;

		\wpvdb_load_vendor_autoloader(
			self::AUTOLOAD_FILE,
			function () use ( &$registered_during_probe ) {
				$registered_during_probe = $this->fixture_loader_is_registered();
				return true;
			}
		);

		$this->assertFalse( $registered_during_probe, 'The bundled copy must not be able to answer the probe for itself.' );
		$this->assertFalse( $this->fixture_loader_is_registered() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_non_composer_autoload_file_still_defers_to_core() {
		$this->assertFalse( \wpvdb_load_vendor_autoloader( __DIR__ . '/../fixtures/vendor-autoload/not-a-loader.php', '__return_true' ) );
	}

	/**
	 * The harness's own loader serves the plugin's bundled copy, which must
	 * not be mistaken for core's.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_plugins_own_bundled_copy_is_not_another_client() {
		$this->assertFalse( \wpvdb_has_other_ai_client( dirname( __DIR__, 2 ) . '/vendor' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_copy_outside_the_plugins_vendor_is_another_client() {
		$this->assertTrue( \wpvdb_has_other_ai_client( __DIR__ . '/../fixtures/vendor-autoload' ) );
	}

	/**
	 * WP Cloud plugin directories can be symlinks, so the probe compares real paths.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_bundled_copy_is_recognized_through_a_symlinked_vendor_path() {
		$link = sys_get_temp_dir() . '/wpvdb-vendor-link-' . getmypid();
		symlink( dirname( __DIR__, 2 ) . '/vendor', $link );

		try {
			$this->assertFalse( \wpvdb_has_other_ai_client( $link ) );
		} finally {
			unlink( $link );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unresolvable_vendor_path_counts_as_another_client() {
		$this->assertTrue( \wpvdb_has_other_ai_client( __DIR__ . '/../fixtures/does-not-exist' ) );
	}

	public function test_missing_vendor_dir_means_no_bundled_client() {
		$this->assertFalse( \wpvdb_load_vendor_autoloader( __DIR__ . '/../fixtures/does-not-exist/autoload.php', '__return_false' ) );
	}
}
