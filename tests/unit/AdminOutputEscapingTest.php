<?php
/**
 * Provider-supplied and post-meta values must render as inert text in wp-admin.
 *
 * @package WPVDB
 */

namespace {
	// Test-only global stubs, guarded so bootstrap.php stays untouched.
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( $text, $domain = 'default' ) {
			return esc_html( $text );
		}
	}

	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return $thing instanceof \WP_Error;
		}
	}

	if ( ! function_exists( 'add_settings_error' ) ) {
		function add_settings_error( $setting, $code, $message, $type = 'error' ) {
			$GLOBALS['wpvdb_test_settings_errors'][] = compact( 'setting', 'code', 'message', 'type' );
		}
	}

	if ( ! function_exists( 'wp_remote_post' ) ) {
		function wp_remote_post( $url, $args = array() ) {
			$GLOBALS['wpvdb_test_http_requests'][] = compact( 'url', 'args' );
			return isset( $GLOBALS['wpvdb_test_http_response'] ) ? $GLOBALS['wpvdb_test_http_response'] : new \WP_Error( 'http_request_failed', 'no stub' );
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		function wp_remote_retrieve_response_code( $response ) {
			return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : '';
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( $response ) {
			return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
		}
	}

	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( $post_id, $key = '', $single = false ) {
			$meta = isset( $GLOBALS['wpvdb_test_post_meta'][ $post_id ] ) ? $GLOBALS['wpvdb_test_post_meta'][ $post_id ] : array();
			return isset( $meta[ $key ] ) ? $meta[ $key ] : '';
		}
	}

	if ( ! function_exists( 'wp_nonce_field' ) ) {
		function wp_nonce_field( $action = -1, $name = '_wpnonce' ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce" />';
		}
	}

	if ( ! function_exists( 'wp_create_nonce' ) ) {
		function wp_create_nonce( $action = -1 ) {
			return 'nonce';
		}
	}

	if ( ! function_exists( 'number_format_i18n' ) ) {
		function number_format_i18n( $number, $decimals = 0 ) {
			return number_format( (float) $number, $decimals );
		}
	}

	if ( ! function_exists( 'date_i18n' ) ) {
		function date_i18n( $format, $timestamp = false ) {
			return gmdate( $format ? $format : 'Y-m-d', false === $timestamp ? time() : (int) $timestamp );
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\Admin;
	use WPVDB\Settings;

	require_once dirname( __DIR__, 2 ) . '/includes/class-wpvdb-admin.php';

	class AdminOutputEscapingTest extends TestCase {

		const PAYLOAD = '<img src=x onerror=alert(1)>';

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['wpvdb_test_settings_errors'] = array();
			$GLOBALS['wpvdb_test_http_requests']   = array();
			$GLOBALS['wpvdb_test_post_meta']       = array();
			unset( $GLOBALS['wpvdb_test_http_response'] );
		}

		protected function tearDown(): void {
			unset( $GLOBALS['wpvdb_test_http_response'], $GLOBALS['wpvdb_test_post_meta'], $GLOBALS['wpvdb_test_settings_errors'], $GLOBALS['wpvdb_test_http_requests'] );
			parent::tearDown();
		}

		public function test_rejected_key_notice_escapes_provider_supplied_text() {
			// Markup in both places provider-related text can come from: the
			// registered provider label and the provider's error response.
			add_filter(
				'wpvdb_available_providers',
				static function ( $providers ) {
					$providers['voyage']['label'] = 'Voyage ' . AdminOutputEscapingTest::PAYLOAD;
					return $providers;
				}
			);
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => self::PAYLOAD ) ),
			);

			Settings::validate_settings(
				array(
					'active_provider' => 'voyage',
					'voyage'          => array(
						'api_key'       => 'pa-new-key',
						'api_base'      => 'https://provider.example.test/v1/',
						'default_model' => 'voyage-4-lite',
					),
				)
			);

			$this->assertCount( 1, $GLOBALS['wpvdb_test_http_requests'], 'The key check must reach the stubbed provider.' );
			$this->assertCount( 1, $GLOBALS['wpvdb_test_settings_errors'] );

			$message = $GLOBALS['wpvdb_test_settings_errors'][0]['message'];
			$this->assertStringNotContainsString( '<img', $message );
			$this->assertStringContainsString( '&lt;img', $message );
		}

		public function test_meta_box_renders_stored_meta_as_text() {
			$GLOBALS['wpvdb_test_post_meta'][42] = array(
				'_wpvdb_embedded'       => '1',
				'_wpvdb_chunks_count'   => '3' . self::PAYLOAD,
				'_wpvdb_embedded_date'  => '2026-11-20 10:00:00' . self::PAYLOAD,
				'_wpvdb_embedded_model' => 'text-embedding-3-small' . self::PAYLOAD,
			);

			$post     = new \WP_Post( (object) array( 'ID' => 42 ) );
			$admin    = new Admin();
			ob_start();
			$admin->render_embedding_meta_box( $post );
			$html = ob_get_clean();

			$this->assertStringNotContainsString( '<img', $html );
			$this->assertStringContainsString( 'Embedded (3 chunks)', $html );
			$this->assertStringContainsString( 'Model: text-embedding-3-small', $html );
		}

		public function test_editor_status_is_coerced_to_strict_types() {
			$GLOBALS['wpvdb_test_post_meta'][7] = array(
				'_wpvdb_embedded'       => '1',
				'_wpvdb_chunks_count'   => '12abc',
				'_wpvdb_embedded_date'  => 'not a date',
				'_wpvdb_embedded_model' => self::PAYLOAD . 'model',
			);

			$status = Admin::get_post_embedding_status( 7 );

			$this->assertTrue( $status['isEmbedded'] );
			$this->assertSame( 12, $status['chunksCount'] );
			$this->assertSame( '', $status['embeddedDate'] );
			$this->assertStringNotContainsString( '<', $status['embeddedModel'] );
		}
	}
}
