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

	public function test_missing_vendor_dir_means_no_bundled_client() {
		$this->assertFalse( \wpvdb_load_vendor_autoloader( __DIR__ . '/../fixtures/does-not-exist/autoload.php', '__return_false' ) );
	}
}
