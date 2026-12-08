<?php
/**
 * Security utilities for WPVDB.
 *
 * @package WPVDB
 */

namespace WPVDB;

defined( 'ABSPATH' ) || exit;

/**
 * Security utilities for WPVDB
 */
class Security {

	/**
	 * Rate limiting cache key prefix
	 */
	const RATE_LIMIT_PREFIX = 'wpvdb_rate_limit_';

	/**
	 * Default rate limits (requests per minute)
	 */
	const DEFAULT_LIMITS = array(
		'embed'   => 60,    // 60 embedding requests per minute
		'query'   => 120,   // 120 queries per minute
		'vectors' => 60,  // 60 vector inserts per minute
		'reembed' => 30,  // 30 re-embed requests per minute
	);

	/**
	 * Check rate limit for current user/IP
	 *
	 * @param string $endpoint Endpoint name (embed, query, vectors).
	 * @param int    $limit Custom limit override.
	 * @return bool|\WP_Error True if allowed, WP_Error if rate limited
	 */
	public static function check_rate_limit( $endpoint, $limit = null ) {
		$endpoint = sanitize_key( $endpoint );

		// Get limit for this endpoint.
		if ( null === $limit ) {
			$limit = isset( self::DEFAULT_LIMITS[ $endpoint ] ) ? self::DEFAULT_LIMITS[ $endpoint ] : 60;
		}

		// Apply filter to allow customization.
		$limit = apply_filters( 'wpvdb_rate_limit', $limit, $endpoint );

		// Skip rate limiting if disabled.
		if ( $limit <= 0 ) {
			return true;
		}

		// Get identifier for rate limiting (user ID or IP).
		$identifier = self::get_rate_limit_identifier();
		$cache_key  = self::RATE_LIMIT_PREFIX . $endpoint . '_' . $identifier;

		// The window is fixed: it starts with the first request and ends a
		// minute later, however many requests arrive in between.
		$window = get_transient( $cache_key );
		$now    = time();

		if ( ! is_array( $window ) || ! isset( $window['count'], $window['start'] ) || $now - (int) $window['start'] >= MINUTE_IN_SECONDS ) {
			set_transient(
				$cache_key,
				array(
					'count' => 1,
					'start' => $now,
				),
				MINUTE_IN_SECONDS
			);
			return true;
		}

		if ( (int) $window['count'] >= $limit ) {
			return new \WP_Error(
				'rate_limit_exceeded',
				sprintf(
					__( 'Rate limit exceeded. Maximum %1$d requests per minute allowed for %2$s endpoint.', 'wpvdb' ),
					$limit,
					$endpoint
				),
				array( 'status' => 429 )
			);
		}

		// Count the request without extending the window.
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $cache_key, $window, max( 1, MINUTE_IN_SECONDS - ( $now - (int) $window['start'] ) ) );

		return true;
	}

	/**
	 * Get identifier for rate limiting
	 *
	 * @return string
	 */
	private static function get_rate_limit_identifier() {
		// Use user ID if logged in.
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return 'user_' . $user_id;
		}

		// Fall back to the peer address (hashed for privacy). A request with no
		// usable peer address gets one shared bucket, which only limits more.
		$ip = self::get_rate_limit_network( self::get_client_ip() );
		return 'ip_' . hash( 'sha256', ( '' !== $ip ? $ip : 'unknown' ) . wp_salt( 'nonce' ) );
	}

	/**
	 * Reduce a client address to the network that is counted as one caller.
	 *
	 * An IPv6 client usually has a whole /64 to pick source addresses from, so
	 * the limit is kept per /64. IPv4-mapped IPv6 addresses count as the IPv4
	 * address they wrap.
	 *
	 * @param string $ip Client IP address.
	 * @return string
	 */
	private static function get_rate_limit_network( $ip ) {
		$packed = '' !== $ip ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input falls through unchanged.

		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}

		if ( 0 === strpos( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Get the client IP address used to key anonymous rate limits.
	 *
	 * The transport peer address (REMOTE_ADDR) is the only value a client
	 * cannot choose, so it is the default. Forwarding headers are read only
	 * when the peer is a proxy the operator declared through the
	 * `wpvdb_trusted_proxies` filter, and then the right-most address that is
	 * not itself a trusted proxy wins, because every hop to the left of it was
	 * written by the client.
	 *
	 * @return string Client IP address, or an empty string when the peer address is unknown.
	 */
	private static function get_client_ip() {
		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- Validated as an IP below; only used to key uncached REST rate limits.
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';

		if ( ! filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		/**
		 * Filters the reverse proxies whose forwarding headers wpvdb may trust.
		 *
		 * Entries are IP addresses or CIDR ranges (IPv4 or IPv6). The default is
		 * empty: forwarding headers are ignored and REMOTE_ADDR is used as is.
		 *
		 * @param string[] $proxies Trusted proxy addresses or ranges.
		 */
		$trusted_proxies = array_filter( array_map( 'strval', (array) apply_filters( 'wpvdb_trusted_proxies', array() ) ) );

		if ( empty( $trusted_proxies ) || ! self::ip_matches_any( $remote_addr, $trusted_proxies ) ) {
			return $remote_addr;
		}

		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Read only behind a declared trusted proxy; each hop is validated as an IP.
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		$hops      = array_reverse( array_map( 'trim', explode( ',', $forwarded ) ) );

		foreach ( $hops as $hop ) {
			if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) {
				// A malformed entry means the chain cannot be trusted past this point.
				break;
			}

			if ( ! self::ip_matches_any( $hop, $trusted_proxies ) ) {
				return $hop;
			}
		}

		return $remote_addr;
	}

	/**
	 * Whether an IP address matches any of the given addresses or CIDR ranges.
	 *
	 * @param string   $ip     IP address.
	 * @param string[] $ranges IP addresses or CIDR ranges.
	 * @return bool
	 */
	private static function ip_matches_any( $ip, array $ranges ) {
		$ip_bin = inet_pton( $ip );
		if ( false === $ip_bin ) {
			return false;
		}

		foreach ( $ranges as $range ) {
			$parts   = explode( '/', trim( $range ), 2 );
			$net_bin = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid entries are skipped.

			if ( false === $net_bin || strlen( $net_bin ) !== strlen( $ip_bin ) ) {
				continue;
			}

			$max_bits = strlen( $ip_bin ) * 8;
			$bits     = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? min( (int) $parts[1], $max_bits ) : $max_bits;
			$bytes    = intdiv( $bits, 8 );
			$rest     = $bits % 8;

			if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
				continue;
			}

			if ( 0 === $rest ) {
				return true;
			}

			$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
			if ( ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate nonce for admin requests
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @param string           $action Nonce action.
	 * @return bool|\WP_Error
	 */
	public static function verify_nonce( $request, $action = 'wpvdb_nonce' ) {
		// Skip nonce check for non-admin requests if auth is disabled.
		if ( ! Settings::is_auth_required() && ! is_admin() ) {
			return true;
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( empty( $nonce ) ) {
			// Try to get from query param as fallback.
			$nonce = $request->get_param( '_wpnonce' );
		}

		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, $action ) ) {
			return new \WP_Error(
				'invalid_nonce',
				__( 'Security check failed. Please refresh the page and try again.', 'wpvdb' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Log security events
	 *
	 * @param string $event Event type.
	 * @param array  $data Event data.
	 */
	public static function log_security_event( $event, $data = array() ) {
		$log_data = array(
			'event'      => $event,
			'timestamp'  => current_time( 'mysql' ),
			'user_id'    => get_current_user_id(),
			'ip'         => self::get_client_ip(),
			'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ) : '',
			'data'       => $data,
		);

		Logger::debug( 'Security event', $log_data );

		// Allow plugins to hook into security logging.
		do_action( 'wpvdb_security_event', $event, $log_data );
	}

	/**
	 * Sanitize and validate vector embedding array
	 *
	 * @param array $embedding Raw embedding array.
	 * @param int   $max_dimensions Maximum allowed dimensions.
	 * @return array|\WP_Error Sanitized embedding or error
	 */
	public static function validate_embedding( $embedding, $max_dimensions = 8192 ) {
		if ( ! is_array( $embedding ) ) {
			return new \WP_Error( 'invalid_embedding', __( 'Embedding must be an array', 'wpvdb' ), array( 'status' => 400 ) );
		}

		if ( empty( $embedding ) ) {
			return new \WP_Error( 'empty_embedding', __( 'Embedding array cannot be empty', 'wpvdb' ), array( 'status' => 400 ) );
		}

		if ( count( $embedding ) > $max_dimensions ) {
			return new \WP_Error( 'embedding_too_large', sprintf( __( 'Embedding has too many dimensions. Maximum %d allowed.', 'wpvdb' ), $max_dimensions ), array( 'status' => 400 ) );
		}

		$sanitized = array();
		foreach ( $embedding as $i => $value ) {
			if ( ! is_numeric( $value ) ) {
				return new \WP_Error( 'invalid_embedding_value', sprintf( __( 'Embedding value at index %d is not numeric', 'wpvdb' ), $i ), array( 'status' => 400 ) );
			}

			$float_val = floatval( $value );

			// Check for valid float (not NaN or infinite).
			if ( ! is_finite( $float_val ) ) {
				return new \WP_Error( 'invalid_embedding_value', sprintf( __( 'Embedding value at index %d is not a valid number', 'wpvdb' ), $i ), array( 'status' => 400 ) );
			}

			$sanitized[] = $float_val;
		}

		return $sanitized;
	}

	/**
	 * Check if current user can manage WPVDB
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Escape SQL for vector database operations
	 * Additional escaping for vector-specific SQL
	 *
	 * @param string $value Value to escape.
	 * @return string Escaped value
	 */
	public static function escape_vector_sql( $value ) {
		// Use WordPress's esc_sql and add additional vector-specific escaping.
		$escaped = esc_sql( $value );

		// Remove any potential SQL injection patterns specific to vector operations.
		$escaped = preg_replace( '/[\'";\\\\]/', '', $escaped );

		return $escaped;
	}
}
