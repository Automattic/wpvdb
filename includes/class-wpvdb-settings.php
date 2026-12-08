<?php
/**
 * Settings helpers for WPVDB.
 *
 * @package WPVDB
 */

namespace WPVDB;

defined( 'ABSPATH' ) || exit;

/**
 * Provides typed access to plugin settings.
 */
class Settings {

	/**
	 * Static default settings values.
	 *
	 * Use get_defaults() when a complete defaults array is needed; model
	 * defaults are derived from the Models registry.
	 */
	const DEFAULTS = array(
		'active_provider'       => 'openai',
		'default_model'         => '',
		'chunk_size'            => 200,
		'batch_size'            => 5,
		'require_auth'          => 1,
		'enable_summarization'  => 0,
		'auto_embed_post_types' => array( 'post', 'page' ),
		'openai'                => array(
			'api_key'  => '',
			'api_base' => '',
		),
		'automattic'            => array(
			'api_key'  => '',
			'api_base' => '',
		),
		'voyage'                => array(
			'api_key'  => '',
			'api_base' => '',
		),
	);

	/**
	 * Providers whose endpoint can be changed from the settings screen.
	 *
	 * Other providers always use their registry endpoint; a submitted
	 * `api_base` for them is ignored.
	 */
	const CUSTOM_API_BASE_PROVIDERS = array( 'automattic', 'voyage' );

	/**
	 * Providers whose key can come from a `WPVDB_{PROVIDER}_API_KEY` constant
	 * whether or not they are in the provider registry.
	 */
	const CONSTANT_KEY_PROVIDERS = array( 'openai', 'automattic', 'voyage' );

	/**
	 * Get default settings values that depend on registries.
	 *
	 * Model defaults live in Models metadata and cannot be expressed in a PHP
	 * class constant without duplicating the model ID here.
	 *
	 * @return array Default settings values
	 */
	public static function get_defaults() {
		$defaults                           = self::DEFAULTS;
		$defaults['default_model']          = Models::get_default_model_for_provider( $defaults['active_provider'] );
		$defaults['openai']['api_base']     = Providers::get_api_base( 'openai' );
		$defaults['automattic']['api_base'] = Providers::get_api_base( 'automattic' );
		$defaults['voyage']['api_base']     = Providers::get_api_base( 'voyage' );
		return $defaults;
	}

	/**
	 * Initialize settings
	 */
	public static function init() {
		// Register settings validation.
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	/**
	 * Register settings with WordPress
	 *
	 * @since 1.0.13
	 */
	public static function register_settings() {
		register_setting(
			'wpvdb_settings',
			'wpvdb_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'validate_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	/**
	 * Validate and sanitize settings
	 *
	 * @since 1.0.13
	 * @param array $input Raw settings input.
	 * @return array Validated settings
	 */
	public static function validate_settings( $input ) {
		if ( ! is_array( $input ) ) {
			return self::get_defaults();
		}

		$validated = self::get_defaults();

		// Validate active provider.
		if ( isset( $input['active_provider'] ) && in_array( $input['active_provider'], array( 'openai', 'automattic', 'voyage' ), true ) ) {
			$validated['active_provider'] = $input['active_provider'];
			$validated['default_model']   = Models::get_default_model_for_provider( $validated['active_provider'] );
		}

		// Validate model name.
		if ( ! empty( $input['default_model'] ) ) {
			$model = Utils::validate_model_name( $input['default_model'] );
			if ( false !== $model ) {
				$validated['default_model'] = $model;
			}
		}

		if ( ! empty( $input['active_model'] ) ) {
			$model = Utils::validate_model_name( $input['active_model'] );
			if ( false !== $model ) {
				$validated['active_model'] = $model;
			}
		}

		// Validate chunk size.
		$validated['chunk_size'] = Utils::validate_positive_int(
			isset( $input['chunk_size'] ) ? $input['chunk_size'] : self::DEFAULTS['chunk_size'],
			50,
			2000,
			self::DEFAULTS['chunk_size']
		);

		// Validate batch size.
		$validated['batch_size'] = Utils::validate_positive_int(
			isset( $input['batch_size'] ) ? $input['batch_size'] : self::DEFAULTS['batch_size'],
			1,
			50,
			self::DEFAULTS['batch_size']
		);

		// Validate boolean settings. Authentication only changes when the
		// submitted settings include the field; otherwise keep the stored value
		// (required by default).
		if ( array_key_exists( 'require_auth', $input ) ) {
			$validated['require_auth'] = ! empty( $input['require_auth'] ) ? 1 : 0;
		} else {
			$stored                    = get_option( 'wpvdb_settings', array() );
			$validated['require_auth'] = ( is_array( $stored ) && array_key_exists( 'require_auth', $stored ) && empty( $stored['require_auth'] ) ) ? 0 : 1;
		}
		$validated['enable_summarization'] = ! empty( $input['enable_summarization'] ) ? 1 : 0;

		// Validate auto embed post types.
		if ( isset( $input['auto_embed_post_types'] ) && is_array( $input['auto_embed_post_types'] ) ) {
			$validated['auto_embed_post_types'] = array_map( 'sanitize_key', $input['auto_embed_post_types'] );
			$validated['auto_embed_post_types'] = array_filter( $validated['auto_embed_post_types'] );
		}

		// Validate provider settings.
		foreach ( array( 'openai', 'automattic', 'voyage' ) as $provider ) {
			if ( ! isset( $input[ $provider ] ) || ! is_array( $input[ $provider ] ) ) {
				continue;
			}

			$provider_settings = $input[ $provider ];

			// Validate the API key. Ignore non-string values (e.g. a malformed array payload).
			$raw_api_key = isset( $provider_settings['api_key'] ) && is_string( $provider_settings['api_key'] )
				? $provider_settings['api_key']
				: '';
			if ( '' !== $raw_api_key ) {
				// A plaintext value (not the stored encrypted blob) means the user entered a new key; verify it.
				$is_new_key = ( 0 !== strpos( $raw_api_key, 'wpvdb_encrypted_' ) );
				$key_error  = $is_new_key ? self::validate_provider_api_key( $provider, $raw_api_key, $provider_settings ) : null;

				if ( is_wp_error( $key_error ) ) {
					// Rejected: keep the previously stored key instead of overwriting a working one with a bad value.
					$existing = get_option( 'wpvdb_settings', array() );
					if ( is_array( $existing ) && isset( $existing[ $provider ]['api_key'] ) && is_string( $existing[ $provider ]['api_key'] ) ) {
						$validated[ $provider ]['api_key'] = $existing[ $provider ]['api_key'];
					}

					$provider_data  = Providers::get_provider( $provider );
					$provider_label = ( is_array( $provider_data ) && ! empty( $provider_data['label'] ) ) ? $provider_data['label'] : $provider;

					// settings_errors() prints messages as raw HTML, so escape every dynamic part.
					add_settings_error(
						'wpvdb_settings',
						'wpvdb_invalid_api_key_' . $provider,
						sprintf(
							/* translators: 1: provider name, 2: error message returned by the provider. */
							esc_html__( 'The %1$s API key was rejected and was not saved: %2$s', 'wpvdb' ),
							esc_html( $provider_label ),
							esc_html( $key_error->get_error_message() )
						),
						'error'
					);
				} else {
					$validated[ $provider ]['api_key'] = self::encrypt_api_key( $raw_api_key );
				}
			}

			// Validate API base URL. Only providers with an endpoint field accept
			// one, and the API key is sent there, so it must use HTTPS.
			if ( ! empty( $provider_settings['api_base'] ) && in_array( $provider, self::CUSTOM_API_BASE_PROVIDERS, true ) ) {
				$url = Utils::validate_url( $provider_settings['api_base'] );
				if ( false !== $url && ! self::is_api_base_scheme_allowed( $url ) ) {
					add_settings_error(
						'wpvdb_settings',
						'wpvdb_insecure_api_base_' . $provider,
						esc_html__( 'The API endpoint was not saved because it does not use HTTPS.', 'wpvdb' ),
						'error'
					);
				} elseif ( false !== $url ) {
					$validated[ $provider ]['api_base'] = self::normalize_api_base_for_provider( $provider, $url );
				}
			}

			if ( ! empty( $provider_settings['default_model'] ) ) {
				$model = Utils::validate_model_name( $provider_settings['default_model'] );
				if ( false !== $model && Models::get_model( $provider, $model ) ) {
					$validated[ $provider ]['default_model'] = $model;
				}
			}
		}

		$validated = self::normalize_settings_for_storage( $validated );

		// Log settings update.
		Logger::info(
			'Settings updated',
			array(
				'provider'   => $validated['active_provider'],
				'model'      => $validated['default_model'],
				'chunk_size' => $validated['chunk_size'],
			)
		);

		// Trigger settings update hook.
		do_action( 'wpvdb_settings_updated', $validated, $input );

		return $validated;
	}

	/**
	 * Verify a provider API key by issuing a minimal embedding request.
	 *
	 * @param string $provider          Provider identifier.
	 * @param string $api_key           Plaintext API key to verify.
	 * @param array  $provider_settings Submitted provider settings (api_base, default_model).
	 * @return \WP_Error|null WP_Error when the provider rejects the credentials, null otherwise.
	 */
	private static function validate_provider_api_key( $provider, $api_key, $provider_settings ) {
		$submitted_base = isset( $provider_settings['api_base'] ) && is_string( $provider_settings['api_base'] ) && in_array( $provider, self::CUSTOM_API_BASE_PROVIDERS, true )
			? $provider_settings['api_base']
			: '';
		$api_base       = '' !== $submitted_base
			? self::normalize_api_base_for_provider( $provider, $submitted_base )
			: self::get_api_base_for_provider( $provider );

		$submitted_model = isset( $provider_settings['default_model'] ) && is_string( $provider_settings['default_model'] )
			? $provider_settings['default_model']
			: '';
		$model           = '' !== $submitted_model
			? $submitted_model
			: Models::get_default_model_for_provider( $provider );

		$result = Core::get_embedding( 'wpvdb api key check', $model, $api_base, $api_key );

		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'embedding_auth_error', 'embedding_forbidden' ), true ) ) {
			return $result;
		}

		return null;
	}

	/**
	 * Get validated settings with defaults
	 *
	 * @since 1.0.13
	 * @return array Complete settings array with defaults
	 */
	public static function get_validated_settings() {
		$settings = get_option( 'wpvdb_settings', array() );
		return wp_parse_args( $settings, self::get_defaults() );
	}

	/**
	 * Normalize settings that are already sanitized enough to store.
	 *
	 * @param array $settings Settings array.
	 * @return array Normalized settings array
	 */
	public static function normalize_settings_for_storage( $settings ) {
		if ( ! is_array( $settings ) ) {
			return self::get_defaults();
		}

		foreach ( array_keys( Providers::get_available_providers() ) as $provider ) {
			if ( isset( $settings[ $provider ] ) && is_array( $settings[ $provider ] ) && ! empty( $settings[ $provider ]['api_base'] ) ) {
				$settings[ $provider ]['api_base'] = self::normalize_api_base_for_provider( $provider, $settings[ $provider ]['api_base'] );
			}
		}

		$active_provider = '';
		if ( ! empty( $settings['active_provider'] ) ) {
			$active_provider = sanitize_key( $settings['active_provider'] );
		} elseif ( ! empty( $settings['provider'] ) ) {
			$active_provider = sanitize_key( $settings['provider'] );
		}

		if ( '' !== $active_provider && Providers::get_provider( $active_provider ) ) {
			$settings['active_provider'] = $active_provider;
			$settings['provider']        = $active_provider;

			$provider_model = self::get_model_from_settings( $settings, $active_provider );
			$active_model   = ! empty( $settings['active_model'] ) ? sanitize_text_field( $settings['active_model'] ) : '';

			if ( '' === $active_model || ! Models::get_model( $active_provider, $active_model ) ) {
				$settings['active_model'] = $provider_model;
			}

			if ( ! empty( $settings['active_model'] ) ) {
				$settings['default_model'] = $settings['active_model'];
				if ( ! isset( $settings[ $active_provider ] ) || ! is_array( $settings[ $active_provider ] ) ) {
					$settings[ $active_provider ] = array();
				}
				if ( empty( $settings[ $active_provider ]['default_model'] ) || ! Models::get_model( $active_provider, $settings[ $active_provider ]['default_model'] ) ) {
					$settings[ $active_provider ]['default_model'] = $settings['active_model'];
				}
			}
		}

		return $settings;
	}

	/**
	 * Normalize saved settings in-place.
	 *
	 * @return bool Whether settings were updated
	 */
	public static function migrate_stored_settings() {
		$settings = get_option( 'wpvdb_settings', array() );
		if ( ! is_array( $settings ) ) {
			return false;
		}

		$normalized = self::normalize_settings_for_storage( $settings );
		if ( $normalized === $settings ) {
			return false;
		}

		update_option( 'wpvdb_settings', $normalized );
		return true;
	}

	/**
	 * Get chunk size setting
	 *
	 * @since 1.0.13
	 * @return int Chunk size in words
	 */
	public static function get_chunk_size() {
		$settings = self::get_validated_settings();
		return $settings['chunk_size'];
	}

	/**
	 * Get batch size setting
	 *
	 * @since 1.0.13
	 * @return int Batch size for processing
	 */
	public static function get_batch_size() {
		$settings = self::get_validated_settings();
		return $settings['batch_size'];
	}

	/**
	 * Check if summarization is enabled
	 *
	 * @since 1.0.13
	 * @return bool Whether summarization is enabled
	 */
	public static function is_summarization_enabled() {
		$settings = self::get_validated_settings();
		return ! empty( $settings['enable_summarization'] );
	}

	/**
	 * Check if authentication is required
	 *
	 * @since 1.0.13
	 * @return bool Whether authentication is required
	 */
	public static function is_auth_required() {
		$settings = self::get_validated_settings();
		return ! empty( $settings['require_auth'] );
	}

	/**
	 * Get auto-embed post types
	 *
	 * @since 1.0.13
	 * @return array Array of post type names
	 */
	public static function get_auto_embed_post_types() {
		$settings = self::get_validated_settings();
		return $settings['auto_embed_post_types'];
	}

	/**
	 * Get active provider name
	 *
	 * @since 1.0.13
	 * @return string Active provider name
	 */
	public static function get_active_provider() {
		$settings = self::get_validated_settings();
		return $settings['active_provider'];
	}

	/**
	 * Check if settings are properly configured
	 *
	 * @since 1.0.13
	 * @return bool|\WP_Error True if valid, WP_Error with details if not
	 */
	public static function validate_configuration() {
		$settings = self::get_validated_settings();

		// Check if API key is configured for active provider.
		$api_key = self::get_api_key();
		if ( empty( $api_key ) ) {
			return new \WP_Error(
				'missing_api_key',
				sprintf(
					__( 'API key is not configured for provider: %s', 'wpvdb' ),
					$settings['active_provider']
				)
			);
		}

		// Check if API base is valid.
		$api_base = self::get_api_base();
		if ( empty( $api_base ) ) {
			return new \WP_Error(
				'missing_api_base',
				sprintf(
					__( 'API base URL is not configured for provider: %s', 'wpvdb' ),
					$settings['active_provider']
				)
			);
		}

		// Validate API base URL format.
		if ( Utils::validate_url( $api_base ) === false ) {
			return new \WP_Error(
				'invalid_api_base',
				__( 'API base URL is not a valid URL', 'wpvdb' )
			);
		}

		return true;
	}

	/**
	 * Reset settings to defaults
	 *
	 * @since 1.0.13
	 * @return bool Success status
	 */
	public static function reset_to_defaults() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$result = update_option( 'wpvdb_settings', self::get_defaults() );

		if ( $result ) {
			Logger::notice( 'Settings reset to defaults' );
			do_action( 'wpvdb_settings_reset' );
		}

		return $result;
	}

	/**
	 * Export settings (without sensitive data)
	 *
	 * @since 1.0.13
	 * @return array Exportable settings
	 */
	public static function export_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		$settings = self::get_validated_settings();

		// Remove sensitive information.
		unset( $settings['openai']['api_key'] );
		unset( $settings['automattic']['api_key'] );
		unset( $settings['voyage']['api_key'] );

		return array(
			'version'     => WPVDB_VERSION,
			'exported_at' => current_time( 'mysql' ),
			'settings'    => $settings,
		);
	}

	/**
	 * Encrypt API key for secure storage
	 * Uses wp_salt() for encryption key and openssl for secure encryption
	 *
	 * @param string $api_key Plain API key.
	 * @return string Encrypted API key.
	 */
	public static function encrypt_api_key( $api_key ) {
		if ( empty( $api_key ) ) {
			return '';
		}

		// Check if already encrypted (starts with encrypted prefix).
		if ( strpos( $api_key, 'wpvdb_encrypted_' ) === 0 ) {
			return $api_key;
		}

		// Use WordPress salts as encryption key.
		$encryption_key = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		$encryption_key = hash( 'sha256', $encryption_key, true );

		// Generate a random IV.
		$iv = openssl_random_pseudo_bytes( 16 );

		// Encrypt the API key.
		$encrypted = openssl_encrypt( $api_key, 'AES-256-CBC', $encryption_key, 0, $iv );

		// Combine IV and encrypted data, then base64 encode.
		$encrypted_data = base64_encode( $iv . $encrypted );

		return 'wpvdb_encrypted_' . $encrypted_data;
	}

	/**
	 * Decrypt API key for use
	 *
	 * @param string $encrypted_key Encrypted API key.
	 * @return string Plain API key.
	 */
	public static function decrypt_api_key( $encrypted_key ) {
		if ( empty( $encrypted_key ) ) {
			return '';
		}

		// Check if it's encrypted (has our prefix).
		if ( strpos( $encrypted_key, 'wpvdb_encrypted_' ) !== 0 ) {
			// Not encrypted, return as-is (for backward compatibility).
			return $encrypted_key;
		}

		// Remove prefix and decode.
		$encrypted_data = base64_decode( substr( $encrypted_key, 16 ) );

		if ( false === $encrypted_data || 16 > strlen( $encrypted_data ) ) {
			return '';
		}

		// Extract IV and encrypted content.
		$iv        = substr( $encrypted_data, 0, 16 );
		$encrypted = substr( $encrypted_data, 16 );

		// Use the same encryption key.
		$encryption_key = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		$encryption_key = hash( 'sha256', $encryption_key, true );

		// Decrypt.
		$decrypted = openssl_decrypt( $encrypted, 'AES-256-CBC', $encryption_key, 0, $iv );

		return false !== $decrypted ? $decrypted : '';
	}

	/**
	 * Get API key with fallback to filter
	 *
	 * @since 1.0.0
	 * @return string API key or empty string if not found
	 */
	public static function get_api_key() {
		$settings = self::get_validated_settings();
		$provider = $settings['active_provider'];

		// Check for constants defined in wp-config.php first.
		if ( 'openai' === $provider && defined( 'WPVDB_OPENAI_API_KEY' ) ) {
			return \constant( 'WPVDB_OPENAI_API_KEY' );
		}

		if ( 'automattic' === $provider && defined( 'WPVDB_AUTOMATTIC_API_KEY' ) ) {
			return \constant( 'WPVDB_AUTOMATTIC_API_KEY' );
		}

		if ( 'voyage' === $provider && defined( 'WPVDB_VOYAGE_API_KEY' ) ) {
			return \constant( 'WPVDB_VOYAGE_API_KEY' );
		}

		$encrypted_key = isset( $settings[ $provider ]['api_key'] ) ? $settings[ $provider ]['api_key'] : '';

		// If no key in options, check filter.
		if ( empty( $encrypted_key ) ) {
			$encrypted_key = apply_filters( 'wpvdb_default_api_key', '' );
		}

		// Decrypt the API key before returning.
		return self::decrypt_api_key( $encrypted_key );
	}

	/**
	 * Get API key for a specific provider
	 *
	 * @param string $provider Provider name (openai, automattic, etc.).
	 * @return string API key or empty string if not found
	 */
	public static function get_api_key_for_provider( $provider ) {
		$provider = sanitize_text_field( $provider );
		$settings = get_option( 'wpvdb_settings', array() );

		if ( ! is_array( $settings ) ) {
			return '';
		}

		// Check for constants first.
		if ( 'openai' === $provider && defined( 'WPVDB_OPENAI_API_KEY' ) ) {
			return \constant( 'WPVDB_OPENAI_API_KEY' );
		}

		if ( 'automattic' === $provider && defined( 'WPVDB_AUTOMATTIC_API_KEY' ) ) {
			return \constant( 'WPVDB_AUTOMATTIC_API_KEY' );
		}

		if ( 'voyage' === $provider && defined( 'WPVDB_VOYAGE_API_KEY' ) ) {
			return \constant( 'WPVDB_VOYAGE_API_KEY' );
		}

		$encrypted_key = '';

		// Check in the provider-specific settings.
		if ( isset( $settings[ $provider ]['api_key'] ) && ! empty( $settings[ $provider ]['api_key'] ) ) {
			$encrypted_key = $settings[ $provider ]['api_key'];
		}

		// Check in the active provider setting.
		if ( empty( $encrypted_key ) && isset( $settings['active_provider'] ) && $settings['active_provider'] === $provider ) {
			$encrypted_key = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
		}

		// Decrypt and return.
		return self::decrypt_api_key( $encrypted_key );
	}

	/**
	 * Get API base URL
	 */
	public static function get_api_base() {
		$settings = get_option( 'wpvdb_settings', array() );
		$provider = isset( $settings['active_provider'] ) ? $settings['active_provider'] : 'openai';

		if ( self::is_api_key_externally_managed( $provider ) ) {
			return self::get_trusted_api_base( $provider );
		}

		// Get the API base from the provider registry.
		$api_base = Providers::get_api_base( $provider );

		// If not found in registry, check settings.
		if ( empty( $api_base ) ) {
			// Fallback for filtered or unknown providers.
			if ( 'automattic' === $provider ) {
				return get_option( 'wpvdb_automattic_endpoint', Providers::get_api_base( 'automattic' ) );
			}
			return isset( $settings['api_base'] ) ? $settings['api_base'] : Providers::get_api_base( 'openai' );
		}

		return $api_base;
	}

	/**
	 * Get API base URL for a specific provider
	 *
	 * @param string $provider Provider name (openai, automattic, etc.).
	 * @return string API base URL or empty string if not found
	 */
	public static function get_api_base_for_provider( $provider ) {
		// A key defined outside this site's settings only goes to the endpoint
		// approved alongside it, never to a per-site override.
		if ( self::is_api_key_externally_managed( $provider ) ) {
			return self::get_trusted_api_base( $provider );
		}

		$settings = get_option( 'wpvdb_settings', array() );

		if ( ! is_array( $settings ) ) {
			return '';
		}

		// Check in the provider-specific settings.
		if ( isset( $settings[ $provider ]['api_base'] ) && ! empty( $settings[ $provider ]['api_base'] ) ) {
			return self::normalize_api_base_for_provider( $provider, $settings[ $provider ]['api_base'] );
		}

		return Providers::get_api_base( $provider );
	}

	/**
	 * Name of the wp-config constant that holds a provider's API key.
	 *
	 * @param string $provider Provider name.
	 * @return string Constant name, e.g. WPVDB_OPENAI_API_KEY.
	 */
	private static function get_api_key_constant_name( $provider ) {
		return 'WPVDB_' . strtoupper( sanitize_key( (string) $provider ) ) . '_API_KEY';
	}

	/**
	 * Whether a provider's API key comes from wp-config rather than this site's settings.
	 *
	 * On multisite or a managed host the constant is set by the operator and is
	 * not meant to be readable by a per-site administrator.
	 *
	 * @param string $provider Provider name.
	 * @return bool
	 */
	public static function is_api_key_externally_managed( $provider ) {
		$constant = self::get_api_key_constant_name( $provider );

		return defined( $constant ) && '' !== (string) \constant( $constant );
	}

	/**
	 * Endpoint an externally managed key may be sent to.
	 *
	 * The operator who defines `WPVDB_{PROVIDER}_API_KEY` can approve another
	 * endpoint with `WPVDB_{PROVIDER}_API_BASE`; otherwise the provider's
	 * registry endpoint is used.
	 *
	 * @param string $provider Provider name.
	 * @return string API base URL, or an empty string when none is known.
	 */
	public static function get_trusted_api_base( $provider ) {
		$constant = 'WPVDB_' . strtoupper( sanitize_key( (string) $provider ) ) . '_API_BASE';

		if ( defined( $constant ) ) {
			$url = Utils::validate_url( (string) \constant( $constant ) );
			if ( false !== $url ) {
				return self::normalize_api_base_for_provider( $provider, $url );
			}
		}

		return Providers::get_api_base( $provider );
	}

	/**
	 * Whether an API key may be sent to a given endpoint.
	 *
	 * Keys from `WPVDB_*_API_KEY` constants are bound to the endpoint returned
	 * by get_trusted_api_base() for their provider (same scheme, host and port).
	 * Keys from this site's own settings are not restricted here.
	 *
	 * @param string $api_key  API key about to be sent.
	 * @param string $api_base Endpoint it would be sent to.
	 * @return bool
	 */
	public static function is_api_base_allowed_for_key( $api_key, $api_base ) {
		if ( ! is_string( $api_key ) || '' === $api_key ) {
			return true;
		}

		$is_constant_key = false;

		// The same key can be defined for more than one provider, so check them
		// all. The built-in providers are checked even when a filter has taken
		// them out of the registry, because get_api_key_for_provider() still
		// returns their constant keys.
		$providers = array_unique( array_merge( self::CONSTANT_KEY_PROVIDERS, array_keys( Providers::get_available_providers() ) ) );

		foreach ( $providers as $provider ) {
			if ( ! self::is_api_key_externally_managed( $provider ) ) {
				continue;
			}

			if ( ! hash_equals( (string) \constant( self::get_api_key_constant_name( $provider ) ), $api_key ) ) {
				continue;
			}

			$is_constant_key = true;
			$trusted         = self::get_trusted_api_base( $provider );

			if ( '' !== $trusted && self::get_url_origin( $trusted ) === self::get_url_origin( $api_base ) ) {
				return true;
			}
		}

		return ! $is_constant_key;
	}

	/**
	 * Whether an endpoint URL uses a scheme the plugin will send keys over.
	 *
	 * HTTPS is required unless the operator opts in to plain HTTP for a local
	 * development endpoint, with the WPVDB_ALLOW_INSECURE_API_BASE constant or
	 * the `wpvdb_allow_insecure_api_base` filter.
	 *
	 * @param string $url Endpoint URL.
	 * @return bool
	 */
	public static function is_api_base_scheme_allowed( $url ) {
		$scheme = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_SCHEME ) );

		if ( 'https' === $scheme ) {
			return true;
		}

		$allow_insecure = defined( 'WPVDB_ALLOW_INSECURE_API_BASE' ) && \constant( 'WPVDB_ALLOW_INSECURE_API_BASE' );

		/**
		 * Filters whether plain-HTTP provider endpoints are allowed.
		 *
		 * @param bool   $allow_insecure Default from WPVDB_ALLOW_INSECURE_API_BASE, false when undefined.
		 * @param string $url            Endpoint URL.
		 */
		return 'http' === $scheme && (bool) apply_filters( 'wpvdb_allow_insecure_api_base', $allow_insecure, $url );
	}

	/**
	 * Scheme, host and port of a URL, for same-origin comparisons.
	 *
	 * @param string $url URL.
	 * @return string Origin such as https://api.openai.com:443, or '' when unparsable.
	 */
	private static function get_url_origin( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Normalize a provider API base to the root URL where paths are appended.
	 *
	 * @param string $provider Provider name.
	 * @param string $url API base URL.
	 * @return string Normalized API base URL
	 */
	public static function normalize_api_base_for_provider( $provider, $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$normalized = trailingslashit( $url );
		foreach ( array( 'embeddings/text', 'embeddings' ) as $suffix ) {
			$suffix_path = '/' . $suffix . '/';
			if ( substr( $normalized, -strlen( $suffix_path ) ) === $suffix_path ) {
				$normalized = substr( $normalized, 0, -strlen( $suffix_path ) );
				$normalized = trailingslashit( $normalized );
				break;
			}
		}

		return $normalized;
	}

	/**
	 * Get default embedding model
	 *
	 * @since 1.0.0
	 * @return string Default embedding model name
	 */
	public static function get_default_model() {
		$settings = self::get_validated_settings();
		$provider = ! empty( $settings['active_provider'] ) ? $settings['active_provider'] : 'openai';

		if ( ! empty( $settings['active_model'] ) ) {
			return $settings['active_model'];
		}

		if ( ! empty( $settings[ $provider ]['default_model'] ) ) {
			return $settings[ $provider ]['default_model'];
		}

		return Models::get_default_model_for_provider( $provider );
	}

	/**
	 * Get default model for a specific provider
	 *
	 * @param string $provider Provider name (openai, automattic, etc.).
	 * @return string Model name or empty string if not found
	 */
	public static function get_model_for_provider( $provider ) {
		$settings = get_option( 'wpvdb_settings', array() );

		if ( ! is_array( $settings ) ) {
			return Models::get_default_model_for_provider( $provider );
		}

		if ( isset( $settings[ $provider ]['default_model'] ) && ! empty( $settings[ $provider ]['default_model'] ) ) {
			return $settings[ $provider ]['default_model'];
		}

		return Models::get_default_model_for_provider( $provider );
	}

	/**
	 * Get a valid provider model from settings or registry defaults.
	 *
	 * @param array  $settings Settings array.
	 * @param string $provider Provider name.
	 * @return string Model name
	 */
	private static function get_model_from_settings( $settings, $provider ) {
		if ( ! empty( $settings[ $provider ]['default_model'] ) ) {
			$model = sanitize_text_field( $settings[ $provider ]['default_model'] );
			if ( Models::get_model( $provider, $model ) ) {
				return $model;
			}
		}

		return Models::get_default_model_for_provider( $provider );
	}


	/**
	 * Get active model from settings
	 *
	 * @return string Active model name
	 */
	public static function get_active_model() {
		$settings = self::get_validated_settings();

		if ( isset( $settings['active_model'] ) && ! empty( $settings['active_model'] ) ) {
			return $settings['active_model'];
		}

		$active_provider = self::get_active_provider();
		return self::get_model_for_provider( $active_provider );
	}

	/**
	 * Check if there is a pending provider/model change
	 *
	 * @return bool Whether there is a pending change
	 */
	public static function has_pending_provider_change() {
		// CRITICAL FIX: Get settings directly from database, bypassing cache.
		$settings = get_option( 'wpvdb_settings', array() );

		if ( ! is_array( $settings ) ) {
			Logger::critical( 'Invalid settings format - not an array' );
			return false;
		}

		$has_pending = ( ! empty( $settings['pending_provider'] ) || ! empty( $settings['pending_model'] ) );
		Logger::debug( 'Has pending provider change: ' . ( $has_pending ? 'YES' : 'NO' ) );

		return $has_pending;
	}

	/**
	 * Get pending change details
	 *
	 * @return array|false Pending change details or false if no pending change
	 */
	public static function get_pending_change_details() {
		$settings = get_option( 'wpvdb_settings', array() );

		if ( ! is_array( $settings ) ) {
			return false;
		}

		if ( empty( $settings['pending_provider'] ) && empty( $settings['pending_model'] ) ) {
			return false;
		}

		return array(
			'active_provider'  => isset( $settings['active_provider'] ) ? $settings['active_provider'] : '',
			'active_model'     => isset( $settings['active_model'] ) ? $settings['active_model'] : '',
			'pending_provider' => isset( $settings['pending_provider'] ) ? $settings['pending_provider'] : '',
			'pending_model'    => isset( $settings['pending_model'] ) ? $settings['pending_model'] : '',
		);
	}
}
