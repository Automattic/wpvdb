<?php
/**
 * Runtime detection and compatibility hooks.
 *
 * Loaded early from wpvdb.php before Composer and Action Scheduler bootstrap.
 *
 * @package WPVDB
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wpvdb_is_sqlite' ) ) {
	/**
	 * Whether the active database connection is SQLite.
	 *
	 * The sqlite-database-integration drop in defines these constants from
	 * wp-content/db.php before normal plugins load.
	 *
	 * @return bool
	 */
	function wpvdb_is_sqlite() {
		return ( defined( 'DB_ENGINE' ) && DB_ENGINE === 'sqlite' )
			|| ( defined( 'DATABASE_TYPE' ) && DATABASE_TYPE === 'sqlite' );
	}
}

if ( ! function_exists( 'wpvdb_is_playground_runtime' ) ) {
	/**
	 * Whether wpvdb is running inside a Playground style PHP-WASM runtime.
	 *
	 * This is intentionally separate from SQLite storage detection. A server side
	 * SQLite install may still have cron, loopback HTTP, and normal transports.
	 *
	 * @return bool
	 */
	function wpvdb_is_playground_runtime() {
		return defined( 'WPVDB_PLAYGROUND_RUNTIME' ) && WPVDB_PLAYGROUND_RUNTIME;
	}
}

if ( ! function_exists( 'wpvdb_should_log_to_error_log' ) ) {
	/**
	 * Whether direct error_log() output is enabled for wpvdb.
	 *
	 * @param string $level   Log level.
	 * @param string $message Log message.
	 * @param array  $context Additional context.
	 * @return bool
	 */
	function wpvdb_should_log_to_error_log( $level = 'debug', $message = '', $context = array() ) {
		return defined( 'WP_DEBUG' ) && WP_DEBUG
			&& (bool) apply_filters( 'wpvdb_log_to_error_log', true, $level, $message, $context );
	}
}

add_filter(
	'wpvdb_enable_fallbacks',
	function ( $enabled ) {
		if ( wpvdb_is_sqlite() ) {
			return true;
		}

		return $enabled;
	}
);

add_filter(
	'http_request_args',
	function ( $args, $url ) {
		if ( ! wpvdb_is_playground_runtime() ) {
			return $args;
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return $args;
		}

		$host                      = wp_parse_url( $url, PHP_URL_HOST );
		$path                      = (string) wp_parse_url( $url, PHP_URL_PATH );
		$is_allowed_openai         = 'api.openai.com' === $host;
		$is_allowed_wpcom_ai_proxy = 'public-api.wordpress.com' === $host
		&& strpos( $path, '/wpcom/v2/ai-api-proxy/' ) === 0;

		if ( ! $is_allowed_openai && ! $is_allowed_wpcom_ai_proxy ) {
			return $args;
		}

		if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
			$args['headers'] = array();
		}

		$existing    = isset( $args['headers']['X-Cors-Proxy-Allowed-Request-Headers'] )
		? (string) $args['headers']['X-Cors-Proxy-Allowed-Request-Headers']
		: '';
		$opt_in_list = array();
		foreach ( explode( ',', $existing ) as $token ) {
			$token = strtolower( trim( $token ) );
			if ( '' !== $token && ! in_array( $token, $opt_in_list, true ) ) {
				$opt_in_list[] = $token;
			}
		}
		if ( ! in_array( 'authorization', $opt_in_list, true ) ) {
			$opt_in_list[] = 'authorization';
		}

		$args['headers']['X-Cors-Proxy-Allowed-Request-Headers'] = implode( ',', $opt_in_list );

		return $args;
	},
	10,
	2
);

if ( ! function_exists( 'wpvdb_load_vendor_autoloader' ) ) {
	/**
	 * Load the plugin's Composer autoloader unless another php-ai-client is available.
	 *
	 * Composer registers its loader with prepend, so the bundled pre-release
	 * php-ai-client would shadow the copy WordPress 7.0+ ships. The loader is
	 * unregistered before probing, so the bundled copy can't answer the probe
	 * itself. When another copy is available, the loader stays off: the plugin
	 * requires its own classes directly, Action Scheduler loads itself, and the
	 * Composer packages are only used by the bundled SDK paths, which
	 * Core::get_embedding() skips in that case.
	 *
	 * @param string   $autoload_file Path to vendor/autoload.php.
	 * @param callable $has_ai_client Returns whether php-ai-client is loadable without this plugin's loader.
	 * @return bool Whether the bundled php-ai-client is in use.
	 */
	function wpvdb_load_vendor_autoloader( $autoload_file, $has_ai_client ) {
		if ( ! file_exists( $autoload_file ) ) {
			return false;
		}

		// Not require_once: Composer's autoload.php returns the same cached
		// loader on every include, while require_once returns true on a repeat.
		$loader = require $autoload_file;

		if ( ! $loader instanceof \Composer\Autoload\ClassLoader ) {
			return ! $has_ai_client();
		}

		$loader->unregister();

		if ( $has_ai_client() ) {
			return false;
		}

		$loader->register( true );
		return true;
	}
}

if ( ! function_exists( 'wpvdb_has_other_ai_client' ) ) {
	/**
	 * Whether a php-ai-client other than this plugin's bundled copy is loadable.
	 *
	 * The bundled copy may already be loaded when something else served it
	 * before this plugin's loader was unregistered (a test harness, or code
	 * that included vendor/autoload.php early), so a bare class_exists() would
	 * mistake it for core's.
	 *
	 * @param string $vendor_dir This plugin's vendor directory.
	 * @return bool
	 */
	function wpvdb_has_other_ai_client( $vendor_dir ) {
		$class_name = 'WordPress\\AiClient\\AiClient';

		if ( ! class_exists( $class_name ) ) {
			return false;
		}

		$class_file = realpath( (string) ( new \ReflectionClass( $class_name ) )->getFileName() );
		$vendor_dir = realpath( $vendor_dir );

		if ( false === $class_file || false === $vendor_dir ) {
			return true;
		}

		return 0 !== strpos( $class_file, rtrim( $vendor_dir, '/\\' ) . DIRECTORY_SEPARATOR );
	}
}
