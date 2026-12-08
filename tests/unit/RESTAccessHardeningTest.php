<?php
/**
 * REST access controls: who may call, how anonymous callers are counted, and
 * what error detail reaches them.
 *
 * @package WPVDB
 */

namespace {
	// Test-only global stubs, guarded so bootstrap.php stays untouched.
	if ( ! class_exists( 'WP_REST_Request' ) ) {
		/**
		 * Minimal WP_REST_Request stand-in exposing only what the REST callbacks read.
		 */
		class WP_REST_Request {
			/** @var array<string,mixed> */
			private $params;

			public function __construct( array $params = array() ) {
				$this->params = $params;
			}

			public function get_param( $key ) {
				return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
			}

			public function set_param( $key, $value ) {
				$this->params[ $key ] = $value;
			}

			public function get_json_params() {
				return $this->params;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return $thing instanceof \WP_Error;
		}
	}

	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return is_string( $value ) ? stripslashes( $value ) : $value;
		}
	}

	if ( ! function_exists( 'wp_validate_boolean' ) ) {
		function wp_validate_boolean( $value ) {
			return is_bool( $value ) ? $value : ( is_string( $value ) && 'false' === strtolower( $value ) ? false : (bool) $value );
		}
	}

	if ( ! function_exists( 'rest_authorization_required_code' ) ) {
		function rest_authorization_required_code() {
			return is_user_logged_in() ? 403 : 401;
		}
	}

	if ( ! function_exists( 'is_user_logged_in' ) ) {
		function is_user_logged_in() {
			return get_current_user_id() > 0;
		}
	}

	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $str ) {
			return is_string( $str ) ? trim( strip_tags( $str ) ) : '';
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\REST;
	use WPVDB\Security;
	use WPVDB\Settings;

	class RESTAccessHardeningTest extends TestCase {

		/** @var array */
		private $original_server;

		protected function setUp(): void {
			parent::setUp();
			global $_wp_options;
			$_wp_options                     = array();
			$GLOBALS['wpvdb_test_user_caps'] = array();
			$this->original_server           = $_SERVER;
		}

		protected function tearDown(): void {
			global $_wp_options;
			$_wp_options = array();
			unset( $GLOBALS['wpvdb_test_user_caps'] );
			$_SERVER = $this->original_server;
			parent::tearDown();
		}

		private function client_ip() {
			$method = new \ReflectionMethod( Security::class, 'get_client_ip' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			return $method->invoke( null );
		}

		/**
		 * Redact an error as if it came back from a wpvdb route callback.
		 *
		 * @param \WP_Error $error   Callback response.
		 * @param array     $handler Route handler; defaults to a wpvdb callback.
		 * @return mixed
		 */
		private function redact( $error, $handler = null ) {
			$handler = $handler ? $handler : array( 'callback' => array( REST::class, 'handle_query' ) );
			return REST::redact_error_response( $error, $handler, new \WP_REST_Request() );
		}

		public function test_partial_settings_save_keeps_authentication_required() {
			update_option( 'wpvdb_settings', array( 'require_auth' => 1 ) );

			$saved = Settings::validate_settings(
				array(
					'active_provider' => 'automattic',
					'active_model'    => 'nomic-embed-text-v2-moe',
				)
			);

			$this->assertSame( 1, $saved['require_auth'] );
		}

		public function test_explicit_open_access_choice_is_still_saved() {
			update_option( 'wpvdb_settings', array( 'require_auth' => 1 ) );

			$saved = Settings::validate_settings( array( 'require_auth' => '0' ) );

			$this->assertSame( 0, $saved['require_auth'] );
		}

		public function test_legacy_open_access_option_no_longer_opens_the_api() {
			update_option( 'wpvdb_require_auth', 0 );
			update_option( 'wpvdb_settings', array( 'active_provider' => 'openai' ) );

			$this->assertInstanceOf( \WP_Error::class, REST::default_permission_check() );
		}

		public function test_forwarding_headers_are_ignored_without_trusted_proxies() {
			$_SERVER['REMOTE_ADDR']          = '203.0.113.10';
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
			$_SERVER['HTTP_X_REAL_IP']       = '198.51.100.8';
			$_SERVER['HTTP_CLIENT_IP']       = '198.51.100.9';

			$this->assertSame( '203.0.113.10', $this->client_ip() );
		}

		public function test_private_peer_address_is_its_own_bucket() {
			$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

			$this->assertSame( '10.0.0.5', $this->client_ip() );
		}

		public function test_trusted_proxy_uses_the_right_most_untrusted_hop() {
			add_filter(
				'wpvdb_trusted_proxies',
				static function () {
					return array( '10.0.0.0/8', '2001:db8::/32' );
				}
			);
			$_SERVER['REMOTE_ADDR']          = '10.1.2.3';
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 203.0.113.44, 10.9.9.9';

			$this->assertSame( '203.0.113.44', $this->client_ip(), 'The left-most entry is client-written and must not be the key.' );
		}

		public function test_provider_error_detail_is_redacted_for_non_admins() {
			$provider_error = new \WP_Error( 'embedding_auth_error', 'Failed to get embedding: 401 {"error":"org-example-test key sk-...abcd"}' );

			$redacted = $this->redact( $provider_error );

			$this->assertSame( 'wpvdb_request_failed', $redacted->get_error_code() );
			$this->assertStringNotContainsString( 'org-example-test', $redacted->get_error_message() );
		}

		public function test_admins_still_receive_provider_error_detail() {
			$GLOBALS['wpvdb_test_user_caps'] = array( 'manage_options' );
			$provider_error                  = new \WP_Error( 'embedding_auth_error', 'Failed to get embedding: 401 org-example-test' );

			$this->assertSame( $provider_error, $this->redact( $provider_error ) );
		}

		public function test_plugin_validation_errors_pass_through() {
			$validation_error = new \WP_Error( 'missing_query', 'Query text is required', array( 'status' => 400 ) );

			$this->assertSame( $validation_error, $this->redact( $validation_error ) );
		}

		public function test_other_plugins_route_errors_are_left_alone() {
			$other_error = new \WP_Error( 'other_plugin_error', 'Upstream detail' );

			$this->assertSame( $other_error, $this->redact( $other_error, array( 'callback' => array( 'Other_Plugin_REST', 'handle' ) ) ) );
		}

		public function test_caller_without_edit_rights_cannot_reembed_a_post() {
			$GLOBALS['wpvdb_test_posts'][31]  = new \WP_Post( (object) array( 'ID' => 31 ) );
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts' );

			$result = REST::handle_reembed( new \WP_REST_Request( array( 'post_id' => 31 ) ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'rest_forbidden', $result->get_error_code() );
			unset( $GLOBALS['wpvdb_test_posts'][31] );
		}

		public function test_non_admin_cannot_route_a_query_to_another_provider() {
			update_option( 'wpvdb_settings', array( 'active_provider' => 'openai' ) );
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts' );

			$result = REST::handle_query(
				new \WP_REST_Request(
					array(
						'query'    => 'example search',
						'provider' => 'voyage',
					)
				)
			);

			$this->assertSame( 'wpvdb_invalid_provider', $result->get_error_code() );
		}

		public function test_non_admin_cannot_request_an_unregistered_model() {
			update_option( 'wpvdb_settings', array( 'active_provider' => 'openai' ) );
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts' );

			$result = REST::handle_query(
				new \WP_REST_Request(
					array(
						'query' => 'example search',
						'model' => 'model-that-does-not-exist',
					)
				)
			);

			$this->assertSame( 'wpvdb_invalid_model', $result->get_error_code() );
		}
	}
}
