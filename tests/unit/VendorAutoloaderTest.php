<?php
/**
 * The plugin's Composer loader must not serve php-ai-client classes when
 * WordPress provides its own copy.
 *
 * @package WPVDB
 */

namespace WPVDB\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/wpvdb-runtime.php';

/**
 * Stand-in for Composer's ClassLoader that records lookups.
 */
class Recording_Class_Loader {
	/** @var string[] */
	public $requested = array();

	public function loadClass( $class_name ) {
		$this->requested[] = $class_name;
		return false;
	}
}

class VendorAutoloaderTest extends TestCase {

	public function test_php_ai_client_classes_are_left_to_core() {
		$loader   = new Recording_Class_Loader();
		$autoload = \wpvdb_vendor_autoloader( $loader );

		$autoload( 'WordPress\\AiClient\\Providers\\DTO\\ProviderMetadata' );
		$autoload( 'WordPress\\AiClient\\AiClient' );

		$this->assertSame( array(), $loader->requested );
	}

	public function test_other_bundled_classes_still_load() {
		$loader   = new Recording_Class_Loader();
		$autoload = \wpvdb_vendor_autoloader( $loader );

		$autoload( 'Nyholm\\Psr7\\Response' );
		$autoload( 'WordPress\\AI_Client\\HTTP\\WordPress_HTTP_Client' );
		$autoload( 'WordPress\\AiClientDependencies\\Psr\\Http\\Message\\RequestInterface' );

		$this->assertSame(
			array( 'Nyholm\\Psr7\\Response', 'WordPress\\AI_Client\\HTTP\\WordPress_HTTP_Client', 'WordPress\\AiClientDependencies\\Psr\\Http\\Message\\RequestInterface' ),
			$loader->requested
		);
	}
}
