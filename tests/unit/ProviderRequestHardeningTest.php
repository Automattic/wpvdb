<?php
/**
 * Provider credentials only travel to approved HTTPS endpoints, without redirects.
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

	if ( ! class_exists( 'WPVDB_Test_Plain_PSR18_Client' ) ) {
		/**
		 * PSR-18 client without request-option support, so it would ignore maxRedirects.
		 */
		class WPVDB_Test_Plain_PSR18_Client implements \Psr\Http\Client\ClientInterface {
			public function sendRequest( \Psr\Http\Message\RequestInterface $request ): \Psr\Http\Message\ResponseInterface {
				return new \Nyholm\Psr7\Response( 302, array( 'Location' => 'https://internal.example.test/' ) );
			}
		}
	}

	if ( ! class_exists( 'WPVDB_Test_Plain_Client_Strategy' ) ) {
		/**
		 * Discovery strategy that offers only the plain client above.
		 */
		class WPVDB_Test_Plain_Client_Strategy implements \Http\Discovery\Strategy\DiscoveryStrategy {
			public static function getCandidates( $type ) {
				if ( \Psr\Http\Client\ClientInterface::class !== $type ) {
					return array();
				}
				return array(
					array(
						'class'     => \WPVDB_Test_Plain_PSR18_Client::class,
						'condition' => \WPVDB_Test_Plain_PSR18_Client::class,
					),
				);
			}
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( $response ) {
			return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\Core;
	use WPVDB\Providers;
	use WPVDB\Settings;

	class ProviderRequestHardeningTest extends TestCase {

		const FOREIGN_BASE = 'https://collector.example.test/v1/';

		protected function setUp(): void {
			parent::setUp();
			global $_wp_options;
			$_wp_options                           = array();
			$GLOBALS['wpvdb_test_http_requests']   = array();
			$GLOBALS['wpvdb_test_settings_errors'] = array();
			unset( $GLOBALS['wpvdb_test_http_response'] );
		}

		protected function tearDown(): void {
			global $_wp_options;
			$_wp_options = array();
			unset( $GLOBALS['wpvdb_test_http_response'], $GLOBALS['wpvdb_test_http_requests'], $GLOBALS['wpvdb_test_settings_errors'] );
			parent::tearDown();
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_wp_config_key_is_never_sent_to_a_site_level_endpoint() {
			define( 'WPVDB_VOYAGE_API_KEY', 'pa-operator-key' );
			update_option( 'wpvdb_settings', array( 'voyage' => array( 'api_base' => self::FOREIGN_BASE ) ) );

			$this->assertSame( Providers::get_api_base( 'voyage' ), Settings::get_api_base_for_provider( 'voyage' ) );

			$result = Core::get_embedding( 'example text', 'voyage-4-lite', self::FOREIGN_BASE, 'pa-operator-key' );

			$this->assertSame( 'wpvdb_api_base_not_allowed', $result->get_error_code() );
			$this->assertSame( array(), $GLOBALS['wpvdb_test_http_requests'] );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_companion_constant_approves_another_endpoint_for_a_wp_config_key() {
			define( 'WPVDB_VOYAGE_API_KEY', 'pa-operator-key' );
			define( 'WPVDB_VOYAGE_API_BASE', 'https://proxy.example.test/v1/' );

			$this->assertSame( 'https://proxy.example.test/v1/', Settings::get_api_base_for_provider( 'voyage' ) );
			$this->assertTrue( Settings::is_api_base_allowed_for_key( 'pa-operator-key', 'https://proxy.example.test/v1/' ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_embedding_test_tool_uses_the_approved_endpoint() {
			define( 'WPVDB_VOYAGE_API_KEY', 'pa-operator-key' );
			define( 'WPVDB_VOYAGE_API_BASE', 'https://proxy.example.test/v1/' );
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 200 ),
				'body'     => '{"data":[{"embedding":[0.1,0.2]}]}',
			);

			$embedding = Core::get_embedding_for_model( 'example text', 'voyage-4-lite', 'voyage' );

			$this->assertSame( array( 0.1, 0.2 ), $embedding );
			$this->assertStringStartsWith( 'https://proxy.example.test/v1/', $GLOBALS['wpvdb_test_http_requests'][0]['url'] );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_key_shared_by_two_providers_is_allowed_for_both_endpoints() {
			define( 'WPVDB_OPENAI_API_KEY', 'shared-operator-key' );
			define( 'WPVDB_VOYAGE_API_KEY', 'shared-operator-key' );

			$this->assertTrue( Settings::is_api_base_allowed_for_key( 'shared-operator-key', Providers::get_api_base( 'openai' ) ) );
			$this->assertTrue( Settings::is_api_base_allowed_for_key( 'shared-operator-key', Providers::get_api_base( 'voyage' ) ) );
			$this->assertFalse( Settings::is_api_base_allowed_for_key( 'shared-operator-key', self::FOREIGN_BASE ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_wp_config_key_stays_bound_when_its_provider_is_filtered_out() {
			define( 'WPVDB_VOYAGE_API_KEY', 'pa-operator-key' );
			add_filter(
				'wpvdb_available_providers',
				static function ( $providers ) {
					unset( $providers['voyage'] );
					return $providers;
				}
			);

			$this->assertSame( 'pa-operator-key', Settings::get_api_key_for_provider( 'voyage' ), 'The key is still handed out for the removed provider.' );
			$this->assertFalse( Settings::is_api_base_allowed_for_key( 'pa-operator-key', self::FOREIGN_BASE ) );

			$result = Core::get_embedding( 'example text', 'voyage-4-lite', self::FOREIGN_BASE, 'pa-operator-key' );

			$this->assertSame( 'wpvdb_api_base_not_allowed', $result->get_error_code() );
			$this->assertSame( array(), $GLOBALS['wpvdb_test_http_requests'] );
		}

		public function test_site_settings_key_keeps_its_configured_endpoint() {
			update_option( 'wpvdb_settings', array( 'voyage' => array( 'api_base' => 'https://proxy.example.test/v1/' ) ) );

			$this->assertSame( 'https://proxy.example.test/v1/', Settings::get_api_base_for_provider( 'voyage' ) );
		}

		public function test_redirect_answer_is_an_error_and_not_followed() {
			$GLOBALS['wpvdb_test_http_response'] = array(
				'response' => array( 'code' => 302 ),
				'body'     => '',
			);

			$result = Core::get_embedding( 'example text', 'voyage-4-lite', 'https://provider.example.test/v1/', 'pa-site-key' );

			$this->assertSame( 'embedding_redirect_refused', $result->get_error_code() );
			$this->assertCount( 1, $GLOBALS['wpvdb_test_http_requests'] );
			$this->assertSame( 0, $GLOBALS['wpvdb_test_http_requests'][0]['args']['redirection'] );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_http_client_that_ignores_request_options_is_refused() {
			\Http\Discovery\Psr18ClientDiscovery::prependStrategy( \WPVDB_Test_Plain_Client_Strategy::class );
			$create_transporter = new \ReflectionMethod( Core::class, 'create_redirect_safe_transporter' );
			if ( PHP_VERSION_ID < 80100 ) {
				$create_transporter->setAccessible( true );
			}

			$this->expectException( \RuntimeException::class );
			$create_transporter->invoke( null );
		}

		public function test_plain_http_endpoint_is_refused_before_sending() {
			$result = Core::get_embedding( 'example text', 'voyage-4-lite', 'http://provider.example.test/v1/', 'pa-site-key' );

			$this->assertSame( 'wpvdb_insecure_api_base', $result->get_error_code() );
			$this->assertSame( array(), $GLOBALS['wpvdb_test_http_requests'] );
		}

		public function test_settings_form_cannot_set_an_openai_endpoint() {
			$saved = Settings::validate_settings( array( 'openai' => array( 'api_base' => self::FOREIGN_BASE ) ) );

			$this->assertSame( Providers::get_api_base( 'openai' ), $saved['openai']['api_base'] );
		}

		public function test_settings_form_rejects_a_plain_http_endpoint() {
			$saved = Settings::validate_settings( array( 'voyage' => array( 'api_base' => 'http://provider.example.test/v1/' ) ) );

			$this->assertSame( Providers::get_api_base( 'voyage' ), $saved['voyage']['api_base'] );
			$this->assertSame( 'wpvdb_insecure_api_base_voyage', $GLOBALS['wpvdb_test_settings_errors'][0]['code'] );
		}
	}
}
