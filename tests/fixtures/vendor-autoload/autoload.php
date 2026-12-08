<?php
/**
 * Stand-in for a Composer vendor/autoload.php: registers a prepended loader
 * once and returns the same cached loader on every include.
 *
 * @package WPVDB
 */

if ( ! isset( $GLOBALS['wpvdb_fixture_loader'] ) ) {
	$GLOBALS['wpvdb_fixture_loader'] = new \Composer\Autoload\ClassLoader();
	$GLOBALS['wpvdb_fixture_loader']->addPsr4( 'WPVDBFixture\\Vendor\\', __DIR__ . '/src/' );
	$GLOBALS['wpvdb_fixture_loader']->register( true );
}

return $GLOBALS['wpvdb_fixture_loader'];
