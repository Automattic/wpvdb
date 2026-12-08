<?php
/**
 * Global HTTP function stubs for separate-process tests.
 *
 * Loaded only inside those tests, so their definitions don't leak into
 * other test files that define their own guarded stubs.
 *
 * @package WPVDB
 */

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['wpvdb_test_http_requests'][] = compact( 'url', 'args' );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"data":[{"embedding":[0.1,0.2]}]}',
		);
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return $response['response']['code'];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return $response['body'];
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
}
