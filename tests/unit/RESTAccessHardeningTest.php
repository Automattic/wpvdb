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

	if ( ! function_exists( 'register_rest_route' ) ) {
		function register_rest_route( $route_namespace, $route, $args = array(), $override = false ) {
			return true;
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
			unset( $GLOBALS['wpvdb_test_user_caps'], $GLOBALS['wpvdb_test_transients'], $GLOBALS['wpvdb_test_transient_ttls'], $GLOBALS['wpvdb_test_http_response'], $GLOBALS['wpvdb_test_http_requests'] );
			$_SERVER = $this->original_server;
			parent::tearDown();
		}

		private function rate_limit_identifier() {
			$method = new \ReflectionMethod( Security::class, 'get_rate_limit_identifier' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			return $method->invoke( null );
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

		public function test_ipv6_addresses_in_one_64_share_a_rate_limit_bucket() {
			$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd';
			$first                  = $this->rate_limit_identifier();
			$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::1';
			$same_network           = $this->rate_limit_identifier();
			$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
			$other_network          = $this->rate_limit_identifier();

			$this->assertSame( $first, $same_network );
			$this->assertNotSame( $first, $other_network );
		}

		public function test_ipv4_mapped_address_shares_the_ipv4_bucket() {
			$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.10';
			$mapped                 = $this->rate_limit_identifier();
			$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

			$this->assertSame( $this->rate_limit_identifier(), $mapped );
		}

		public function test_rate_limit_window_is_not_extended_by_later_requests() {
			$_SERVER['REMOTE_ADDR']           = '203.0.113.10';
			$key                              = Security::RATE_LIMIT_PREFIX . 'query_' . $this->rate_limit_identifier();
			$started                          = time() - 40;
			$GLOBALS['wpvdb_test_transients'] = array(
				$key => array(
					'count' => 5,
					'start' => $started,
				),
			);

			$this->assertTrue( Security::check_rate_limit( 'query' ) );

			$this->assertSame( 6, $GLOBALS['wpvdb_test_transients'][ $key ]['count'] );
			$this->assertSame( $started, $GLOBALS['wpvdb_test_transients'][ $key ]['start'] );
			$this->assertLessThanOrEqual( 20, $GLOBALS['wpvdb_test_transient_ttls'][ $key ], 'The counter must expire when the original minute ends.' );
		}

		public function test_rate_limit_window_restarts_after_a_minute() {
			$_SERVER['REMOTE_ADDR']           = '203.0.113.10';
			$key                              = Security::RATE_LIMIT_PREFIX . 'query_' . $this->rate_limit_identifier();
			$GLOBALS['wpvdb_test_transients'] = array(
				$key => array(
					'count' => 120,
					'start' => time() - 61,
				),
			);

			$this->assertTrue( Security::check_rate_limit( 'query' ) );
			$this->assertSame( 1, $GLOBALS['wpvdb_test_transients'][ $key ]['count'] );
		}

		public function test_route_registration_attaches_the_error_redaction() {
			REST::register_routes();

			$this->assertNotFalse( has_filter( 'rest_request_after_callbacks', array( REST::class, 'redact_error_response' ) ) );
		}

		public function test_provider_response_body_stays_out_of_the_embedding_error() {
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => 'Incorrect key for org-example-test' ) ),
			);

			$error = \WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', 'pa-site-key' );

			$this->assertSame( 'embedding_auth_error', $error->get_error_code() );
			$this->assertStringNotContainsString( 'org-example-test', $error->get_error_message() );
			$this->assertStringNotContainsString( 'org-example-test', (string) wp_json_encode( $error->get_error_data() ), 'Error data is serialized into REST responses too.' );
			$this->assertStringContainsString( 'org-example-test', \WPVDB\Core::get_error_detail( $error ), 'Admin tools still get the provider detail.' );
		}

		public function test_provider_detail_is_logged_at_the_default_log_level() {
			$pending = new \ReflectionProperty( \WPVDB\Logger::class, 'pending_entries' );
			if ( PHP_VERSION_ID < 80100 ) {
				$pending->setAccessible( true );
			}
			$pending->setValue( null, array() );
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => 'Incorrect key for org-example-test' ) ),
			);

			\WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', 'pa-site-key' );

			$logged = wp_json_encode( $pending->getValue() );
			$pending->setValue( null, array() );

			$this->assertStringContainsString( 'org-example-test', (string) $logged, 'With the detail out of the error message, this entry is the only record of what the provider said.' );
		}

		public function test_key_repeated_by_the_provider_is_removed_from_the_detail() {
			$pending = new \ReflectionProperty( \WPVDB\Logger::class, 'pending_entries' );
			if ( PHP_VERSION_ID < 80100 ) {
				$pending->setAccessible( true );
			}
			$pending->setValue( null, array() );
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => 'Incorrect API key provided: pa-site/key+123. Check org-example-test.' ) ),
			);

			$error  = \WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', 'pa-site/key+123' );
			$detail = \WPVDB\Core::get_error_detail( $error );
			$logged = (string) wp_json_encode( $pending->getValue() );
			$pending->setValue( null, array() );

			$this->assertStringContainsString( 'org-example-test', $detail, 'The rest of the detail is kept.' );
			foreach ( array( $detail, $logged ) as $output ) {
				$this->assertStringNotContainsString( 'key+123', $output );
			}
		}

		public function test_short_key_repeated_by_the_provider_is_removed_as_a_whole_word() {
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => 'Unknown key "x". Context length exceeded: max 8192 tokens.' ) ),
			);

			$error  = \WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', 'x' );
			$detail = \WPVDB\Core::get_error_detail( $error );

			$this->assertStringNotContainsString( '"x\\"', $detail );
			$this->assertStringContainsString( '[redacted]', $detail );
			$this->assertStringContainsString( 'Context length exceeded: max 8192 tokens', $detail, 'A one-letter key must not shred the rest of the detail.' );
		}

		public function test_key_saved_with_surrounding_whitespace_is_removed() {
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 401 ),
				'body'     => wp_json_encode( array( 'error' => 'Incorrect API key provided: pa-site-key-123.' ) ),
			);

			$error = \WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', " pa-site-key-123\n" );

			$this->assertStringNotContainsString( 'pa-site-key-123', \WPVDB\Core::get_error_detail( $error ) );
		}

		public function test_transport_error_does_not_name_the_endpoint_host() {
			$GLOBALS['wpvdb_test_http_response'] = new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: internal.example.test' );

			$error = \WPVDB\Core::get_embedding( 'example text', 'voyage-4-lite', 'https://internal.example.test/v1/', 'pa-site-key' );

			$this->assertSame( 'http_request_failed', $error->get_error_code() );
			$this->assertStringNotContainsString( 'internal.example.test', $error->get_error_message() );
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
