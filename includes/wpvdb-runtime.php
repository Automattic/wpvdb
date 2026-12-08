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

if ( ! function_exists( 'wpvdb_vendor_autoloader' ) ) {
	/**
	 * Wrap the plugin's Composer class loader so it never serves php-ai-client classes.
	 *
	 * Used when WordPress provides its own php-ai-client (7.0+). Every other
	 * namespace is still resolved by the plugin's loader.
	 *
	 * @param object $loader Composer ClassLoader, or anything with a loadClass() method.
	 * @return callable Autoloader for spl_autoload_register().
	 */
	function wpvdb_vendor_autoloader( $loader ) {
		return static function ( $class_name ) use ( $loader ) {
			if ( 0 === strncmp( $class_name, 'WordPress\\AiClient\\', 19 ) ) {
				return;
			}

			$loader->loadClass( $class_name );
		};
	}
}
