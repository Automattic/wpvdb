<?php
/**
 * Core embedding and content processing routines.
 *
 * @package WPVDB
 */

namespace WPVDB;

use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use Http\Discovery\Psr18ClientDiscovery;
use WordPress\AiClient\Providers\Http\Contracts\ClientWithOptionsInterface;
use WordPress\AiClient\Providers\Http\HttpTransporter;

defined( 'ABSPATH' ) || exit;

/**
 * Handles core hooks, embedding requests, and default text processing.
 */
class Core {

	/**
	 * Initialize core hooks or filters.
	 */
	public function init() {
		// Show an admin notice if DB vector support is missing.
		add_action( 'admin_notices', array( $this, 'maybe_show_db_warning_notice' ) );

		// (Optional) Provide a filter for chunking text.
		add_filter( 'wpvdb_chunk_text', array( $this, 'default_chunking' ), 10, 2 );

		// Provide a filter to process or summarize chunks.
		add_filter( 'wpvdb_ai_summarize_chunk', array( $this, 'default_summary' ), 10, 2 );
	}

	/**
	 * If the DB doesn't support native vectors, show a warning (if user is admin).
	 */
	public function maybe_show_db_warning_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$warning = get_option( 'wpvdb_db_vector_support_warning', 0 );
		if ( $warning ) {
			echo '<div class="notice notice-warning"><p>';
			esc_html_e( 'WPVDB: Your database does not support native vector columns (MariaDB 11.7+ or MySQL 9+). Fallback storage is used, which may reduce performance.', 'wpvdb' );
			echo '</p></div>';
		}
	}

	/**
	 * Simple default chunking approach: split text into word-based chunks.
	 * Developers can override this via the 'wpvdb_chunk_text' filter.
	 *
	 * @since 1.0.13
	 * @param array  $chunks Existing array of chunks if any (often empty).
	 * @param string $text   The text to chunk.
	 * @return array Array of chunk strings.
	 */
	public function default_chunking( $chunks, $text ) {
		if ( ! empty( $chunks ) ) {
			// If some other filter added chunks, just return them.
			return $chunks;
		}

		// Check for null or empty text.
		if ( null === $text || '' === $text ) {
			return array();
		}

		// Ensure text is a string.
		if ( ! is_string( $text ) ) {
			if ( is_array( $text ) || is_object( $text ) ) {
				$text = wp_json_encode( $text );
			} else {
				$text = strval( $text );
			}
		}

		// Basic approach: split on whitespace, group by word count.
		$words   = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$current = array();
		$limit   = apply_filters( 'wpvdb_default_chunk_words', 200 );
		$out     = array();

		foreach ( $words as $word ) {
			$current[] = $word;
			if ( count( $current ) >= $limit ) {
				$out[]   = implode( ' ', $current );
				$current = array();
			}
		}
		if ( ! empty( $current ) ) {
			$out[] = implode( ' ', $current );
		}
		return $out;
	}

	/**
	 * Default summarization approach using OpenAI or does nothing if no API configured.
	 * Called via filter 'wpvdb_ai_summarize_chunk'.
	 *
	 * @param string $summary existing summary if any.
	 * @param string $text    chunk text.
	 * @return string summarization
	 */
	public function default_summary( $summary, $text ) {
		if ( ! empty( $summary ) ) {
			return $summary;
		}

		// Check for null or empty text.
		if ( null === $text || '' === $text ) {
			return '';
		}

		// Ensure text is a string.
		if ( ! is_string( $text ) ) {
			if ( is_array( $text ) || is_object( $text ) ) {
				$text = wp_json_encode( $text );
			} else {
				$text = strval( $text );
			}
		}

		// In a real environment, you might call the OpenAI Chat or Completions API to summarize.
		// For demonstration, we do a placeholder. If you want a real summary, implement it here.
		// Or remove if you don't want auto-summaries.
		return '[AI Summary placeholder]';
	}

	/**
	 * Utility function: calls the external embedding API (e.g. OpenAI) for a single chunk of text.
	 * Returns array of floats, or WP_Error on failure.
	 *
	 * @since 1.0.0
	 * @param string $text     The text to embed.
	 * @param string $model    The embedding model name (e.g. 'text-embedding-3-small').
	 * @param string $api_base OpenAI-compatible endpoint base URL.
	 * @param string $api_key  Your embedding provider API key.
	 * @return array|\WP_Error Array of float values representing the embedding, or WP_Error on failure.
	 */
	public static function get_embedding( $text, $model, $api_base, $api_key ) {
		// Check for null or empty text.
		if ( null === $text || '' === $text ) {
			return new \WP_Error( 'embedding_error', 'Empty or null text cannot be embedded.' );
		}

		$custom_options = self::get_embedding_custom_options( $model, $api_base );

		// Check cache first. A poisoned cache entry falls through to the fresh path,
		// which will overwrite it on success via Cache::set_embedding().
		$cached_embedding = Cache::get_embedding( $text, $model );
		if ( false !== $cached_embedding && is_array( $cached_embedding ) && self::is_valid_embedding( $cached_embedding ) ) {
			Logger::debug(
				'Using cached embedding',
				array(
					'text_length' => strlen( $text ),
					'model'       => $model,
				)
			);
			return $cached_embedding;
		}

		// Allow plugins to provide custom embedding generation.
		$custom_embedding = apply_filters( 'wpvdb_generate_embedding', null, $text, $model, $api_base, $api_key );
		if ( null !== $custom_embedding ) {
			if ( ! is_array( $custom_embedding ) || ! self::is_valid_embedding( $custom_embedding ) ) {
				return new \WP_Error( 'embedding_error', 'wpvdb_generate_embedding filter returned an invalid embedding.' );
			}
			Cache::set_embedding( $text, $model, $custom_embedding );
			return $custom_embedding;
		}

		// Remove newlines (as recommended in many embedding docs).
		$text = str_replace( array( "\r\n", "\r", "\n" ), ' ', $text );

		$request_format  = Models::get_request_format( $model, $api_base );
		$response_format = Models::get_response_format( $model, $api_base );
		$endpoint        = Models::get_endpoint( $model, $api_base );
		$query_args      = Models::get_request_query_args( $model, $api_base );
		$url             = trailingslashit( $api_base ) . ltrim( $endpoint, '/' );
		if ( ! empty( $query_args ) ) {
			$url = add_query_arg( $query_args, $url );
		}

		if ( 'a8c_nomic_native' === $request_format ) {
			// Bare list at body root; model routing is described by Models metadata.
			$body = array( $text );
		} else {
			$body = array(
				'model' => $model,
				'input' => $text,
			);
			$body = self::merge_custom_options( $body, $custom_options );
		}

		// Validate required parameters.
		if ( empty( $api_key ) || ! is_string( $api_key ) ) {
			return new \WP_Error( 'embedding_error', __( 'API key is required for embedding.', 'wpvdb' ) );
		}

		if ( empty( $model ) || ! is_string( $model ) ) {
			return new \WP_Error( 'embedding_error', __( 'Model name is required for embedding.', 'wpvdb' ) );
		}

		if ( empty( $api_base ) || ! is_string( $api_base ) ) {
			return new \WP_Error( 'embedding_error', __( 'API base URL is required for embedding.', 'wpvdb' ) );
		}

		// The key travels in the Authorization header, so refuse plain HTTP
		// (unless the operator opted in) and any endpoint a wp-config key is
		// not approved for, before anything is sent.
		if ( ! Settings::is_api_base_scheme_allowed( $api_base ) ) {
			return new \WP_Error( 'wpvdb_insecure_api_base', __( 'The provider endpoint must use HTTPS.', 'wpvdb' ) );
		}

		if ( ! Settings::is_api_base_allowed_for_key( $api_key, $api_base ) ) {
			Logger::warning( 'Refused to send a wp-config API key to an unapproved endpoint.', array( 'model' => $model ) );
			return new \WP_Error( 'wpvdb_api_base_not_allowed', __( 'This API key may not be sent to the configured provider endpoint.', 'wpvdb' ) );
		}

		// The transporter below comes from the bundled pre-release php-ai-client.
		// When WordPress provides its own copy, send the HTTP request directly
		// instead of mixing library versions.
		$skip_sdk = \wpvdb_is_playground_runtime() || ( defined( 'WPVDB_BUNDLED_AI_CLIENT' ) && ! WPVDB_BUNDLED_AI_CLIENT );

		$extra_headers = array();
		if ( Providers::is_automattic_ai_proxy_url( $url ) ) {
			$extra_headers['X-WPCOM-AI-Feature'] = apply_filters( 'wpvdb_a8c_ai_feature', 'wpcloud-vector-search', $model, $api_base );
		}

		$used_transporter = false;

		if ( ! $skip_sdk ) {
			try {
				$transporter = self::create_redirect_safe_transporter();
				$request     = new Request(
					HttpMethodEnum::POST(),
					$url,
					array_merge( array( 'Content-Type' => 'application/json' ), $extra_headers ),
					wp_json_encode( $body )
				);

				$auth    = new ApiKeyRequestAuthentication( $api_key );
				$request = $auth->authenticate( $request );

				// Never follow a redirect: it would re-send the key to another origin.
				$options = new RequestOptions();
				$options->setMaxRedirects( 0 );

				$response         = $transporter->send( $request, $options );
				$code             = $response->getStatusCode();
				$data             = $response->getData();
				$used_transporter = true;
			} catch ( \Throwable $e ) {
				Logger::debug(
					'AI Client transporter failed, falling back to HTTP request.',
					array(
						'error' => $e->getMessage(),
						'model' => $model,
					)
				);
				$used_transporter = false;
			}
		}

		if ( ! $used_transporter ) {
			// Fallback to wp_remote_post if transporter or SDK pieces are unavailable.
			$args = array(
				'headers'     => array_merge(
					array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $api_key,
					),
					$extra_headers
				),
				'body'        => wp_json_encode( $body ),
				'timeout'     => 30,
				// Never follow a redirect: it would re-send the key to another origin.
				'redirection' => 0,
			);

			$response = wp_remote_post( $url, $args );
			if ( is_wp_error( $response ) ) {
				return self::provider_error( $response->get_error_code(), __( 'Failed to get embedding: the provider could not be reached.', 'wpvdb' ), $response->get_error_message(), 0, $api_key );
			}
			$code = wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
		}

		if ( (int) $code >= 300 && (int) $code < 400 ) {
			return new \WP_Error( 'embedding_redirect_refused', sprintf( 'Failed to get embedding: the provider endpoint answered with a %d redirect, which is not followed.', (int) $code ) );
		}

		if ( 200 !== $code ) {
			$status_code = (int) $code;
			$error_code  = 'embedding_error';
			if ( 401 === $status_code ) {
				$error_code = 'embedding_auth_error';
			} elseif ( 403 === $status_code ) {
				$error_code = 'embedding_forbidden';
			} elseif ( 404 === $status_code ) {
				$error_code = 'embedding_model_not_found';
			} elseif ( 429 === $status_code ) {
				$error_code = 'embedding_rate_limited';
			} elseif ( $status_code >= 500 && $status_code < 600 ) {
				$error_code = 'embedding_provider_error';
			}
			return self::provider_error(
				$error_code,
				/* translators: %d: HTTP status code returned by the embedding provider. */
				sprintf( __( 'Failed to get embedding: the provider returned HTTP %d.', 'wpvdb' ), $status_code ),
				$code . ' ' . ( is_string( $data ) ? $data : wp_json_encode( $data ) ),
				$status_code,
				$api_key
			);
		}

		if ( 'a8c_nomic_native' === $response_format ) {
			// Native Nomic. Treat any non-"ok" status (or missing status) as a soft
			// signal but still try the embeddings array first since Ray Serve has
			// returned successful payloads without a status field in the past.
			if ( isset( $data['status'] ) && 'ok' !== $data['status'] ) {
				return self::provider_error( 'embedding_error', __( 'Failed to get embedding: the provider reported an error.', 'wpvdb' ), 'Nomic upstream returned status: ' . wp_json_encode( $data['status'] ), 0, $api_key );
			}
			if ( ! isset( $data['embeddings'][0] ) || ! is_array( $data['embeddings'][0] ) ) {
				return new \WP_Error( 'embedding_error', 'Invalid native Nomic embedding response structure.' );
			}
			$embedding = $data['embeddings'][0];
		} else {
			if ( ! isset( $data['data'][0]['embedding'] ) || ! is_array( $data['data'][0]['embedding'] ) ) {
				return new \WP_Error( 'embedding_error', 'Invalid OpenAI embedding response structure.' );
			}
			$embedding = $data['data'][0]['embedding'];
		}

		if ( ! self::is_valid_embedding( $embedding ) ) {
			return new \WP_Error( 'embedding_error', 'Provider returned an empty or zero-magnitude embedding.' );
		}

		// Cache the successful embedding.
		Cache::set_embedding( $text, $model, $embedding );

		return $embedding;
	}

	/**
	 * Build a PHP AI Client transporter whose HTTP client honors request options.
	 *
	 * The transporter only passes RequestOptions (including maxRedirects = 0)
	 * to clients that implement ClientWithOptionsInterface or look like Guzzle.
	 * Any other discovered PSR-18 client would silently drop the option and
	 * might follow a redirect with the key attached, so it is not used and the
	 * caller falls back to wp_remote_post() with redirection disabled.
	 *
	 * @return HttpTransporter
	 * @throws \RuntimeException When no suitable client is available.
	 */
	private static function create_redirect_safe_transporter() {
		$client = Psr18ClientDiscovery::find();

		if ( ! $client instanceof ClientWithOptionsInterface ) {
			throw new \RuntimeException( 'The discovered HTTP client does not accept request options.' );
		}

		return new HttpTransporter( $client );
	}

	/**
	 * True when $embedding is a non-empty zero-indexed list of finite int|float values
	 * whose L2 norm is comfortably non-zero.
	 *
	 * Numeric strings and associative arrays are rejected so the value JSON-encodes
	 * as a number array, not a string or object (VEC_FromText rejects both).
	 * The 1e-30 squared-norm floor is a semantic near-zero guard, well above float32's
	 * smallest normal (~1.18e-38).
	 *
	 * @param mixed $embedding Candidate embedding. Expected to be array<int, int|float>.
	 * @return bool True if the candidate is a usable embedding; false otherwise.
	 */
	public static function is_valid_embedding( $embedding ) {
		if ( ! is_array( $embedding ) || count( $embedding ) === 0 ) {
			return false;
		}
		$expected_key = 0;
		$sum_sq       = 0.0;
		foreach ( $embedding as $k => $v ) {
			if ( $k !== $expected_key ) {
				return false;
			}
			++$expected_key;
			if ( ! is_int( $v ) && ! is_float( $v ) ) {
				return false;
			}
			$f = (float) $v;
			if ( ! is_finite( $f ) ) {
				return false;
			}
			$sum_sq += $f * $f;
		}
		return $sum_sq > 1e-30;
	}

	/**
	 * Get embedding using registered model and provider details
	 *
	 * @param string $text          The text to embed.
	 * @param string $model_name    The model name.
	 * @param string $provider_name The provider name.
	 * @return array|\WP_Error Embedding vector or error
	 */
	public static function get_embedding_for_model( $text, $model_name, $provider_name ) {
		// Get provider and model details.
		$provider = Providers::get_provider( $provider_name );
		$model    = Models::get_model( $provider_name, $model_name );

		if ( ! $provider || ! $model ) {
			return new \WP_Error( 'invalid_model', 'Invalid provider or model specified' );
		}

		// Get API key.
		$api_key = Settings::get_api_key_for_provider( $provider_name );

		// Same endpoint the queue and search use, including an approved
		// WPVDB_*_API_BASE for a wp-config key.
		$api_base = Settings::get_api_base_for_provider( $provider_name );

		// Call the embedding function.
		return self::get_embedding( $text, $model_name, $api_base, $api_key );
	}

	/**
	 * Normalize and validate custom embedding options.
	 *
	 * @param string $model    The model identifier.
	 * @param string $api_base The API base URL.
	 * @return array<string, mixed>
	 */
	private static function get_embedding_custom_options( $model, $api_base ) {
		$options = apply_filters( 'wpvdb_embedding_custom_options', array(), $model, $api_base );
		if ( ! is_array( $options ) ) {
			return array();
		}

		// Only send dimensions to models that explicitly support it, under the
		// parameter name the provider expects (OpenAI: dimensions, Voyage: output_dimension).
		$dimension_param = Models::get_dimension_param( $model, $api_base );
		if (
			! isset( $options[ $dimension_param ] ) &&
			defined( 'WPVDB_DEFAULT_EMBED_DIM' ) &&
			Models::supports_dimensions( $model, $api_base )
		) {
			$options[ $dimension_param ] = (int) WPVDB_DEFAULT_EMBED_DIM;
		}

		return array_filter(
			$options,
			static function ( $value ) {
				return null !== $value;
			}
		);
	}

	/**
	 * Merge custom options into the request body without overwriting required keys.
	 *
	 * @param array $body           Base request payload.
	 * @param array $custom_options Custom options from filters.
	 * @return array
	 */
	private static function merge_custom_options( array $body, array $custom_options ) {
		foreach ( $custom_options as $key => $value ) {
			if ( isset( $body[ $key ] ) ) {
				continue;
			}
			$body[ $key ] = $value;
		}
		return $body;
	}

	/**
	 * Log an error through the Logger class.
	 *
	 * @param string $message Error message.
	 * @param array  $context Additional context.
	 * @return void
	 */
	public static function log_error( $message, $context = array() ) {
		Logger::error( $message, $context );
	}

	/**
	 * The most recent provider error and what the provider said about it.
	 *
	 * @var array{error: \WP_Error|null, detail: string}
	 */
	private static $last_provider_error = array(
		'error'  => null,
		'detail' => '',
	);

	/**
	 * Build an embedding error whose message is safe to return to any caller.
	 *
	 * What the provider or the HTTP layer said (response body, hosts, account
	 * details) is logged and kept for get_error_detail(). It is not put in the
	 * error message or the error data, because other plugins pass this error
	 * straight into REST responses.
	 *
	 * @param string|int $code    Error code.
	 * @param string     $message Message written by the plugin.
	 * @param string     $detail  Provider or transport detail.
	 * @param int        $status  HTTP status from the provider, 0 when there is none.
	 * @param string     $api_key Key the request was sent with, removed from the detail.
	 * @return \WP_Error
	 */
	private static function provider_error( $code, $message, $detail, $status = 0, $api_key = '' ) {
		$detail = is_string( $detail ) ? $detail : '';

		// A provider can repeat the key it was sent in its answer. Keep it out
		// of the log and the admin notice.
		$key = is_string( $api_key ) ? trim( $api_key ) : '';

		if ( '' !== $key ) {
			$forms = array_unique( array( $key, trim( (string) wp_json_encode( $key ), '"' ) ) );

			if ( strlen( $key ) >= 8 ) {
				$detail = str_replace( $forms, '[redacted]', $detail );
			} else {
				// A short key is removed as a whole word only, so a placeholder
				// key such as "x" on a local endpoint doesn't shred the text.
				foreach ( $forms as $form ) {
					$detail = (string) preg_replace( '/(?<![A-Za-z0-9])' . preg_quote( $form, '/' ) . '(?![A-Za-z0-9])/', '[redacted]', $detail );
				}
			}
		}

		$detail = function_exists( 'mb_substr' ) ? mb_substr( $detail, 0, 1000 ) : substr( $detail, 0, 1000 );
		$error  = new \WP_Error( $code, $message );

		// Error level: lower levels are dropped unless the log level is raised,
		// and this is the only place the provider's detail gets logged.
		Logger::error(
			'Embedding provider error',
			array(
				'code'   => $code,
				'status' => (int) $status,
				'detail' => $detail,
			)
		);

		self::$last_provider_error = array(
			'error'  => $error,
			'detail' => $detail,
		);

		return $error;
	}

	/**
	 * Error message with the provider's own detail appended.
	 *
	 * Only for output that administrators see (admin tools, admin notices,
	 * logs). The detail is available for the error most recently returned by
	 * get_embedding() in this request.
	 *
	 * @param mixed $error Error returned by get_embedding().
	 * @return string
	 */
	public static function get_error_detail( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}

		$message = (string) $error->get_error_message();

		if ( self::$last_provider_error['error'] === $error && '' !== self::$last_provider_error['detail'] ) {
			return $message . ' ' . self::$last_provider_error['detail'];
		}

		return $message;
	}

	/**
	 * Enhanced chunking that respects semantic boundaries
	 *
	 * @param array  $chunks     Existing chunks.
	 * @param string $text       Text to chunk.
	 * @param int    $chunk_size Optional chunk size override.
	 * @return array
	 */
	public static function enhanced_chunking( $chunks, $text, $chunk_size = null ) {
		if ( ! empty( $chunks ) ) {
			// If some other filter added chunks, just return them.
			return $chunks;
		}

		// Check for null or empty text.
		if ( null === $text || '' === $text ) {
			return array();
		}

		// Ensure text is a string.
		if ( ! is_string( $text ) ) {
			if ( is_array( $text ) || is_object( $text ) ) {
				$text = wp_json_encode( $text );
			} else {
				$text = strval( $text );
			}
		}

		// Get chunk size from settings or use default.
		if ( null === $chunk_size ) {
			$chunk_size = Settings::get_chunk_size();
		}

		// Split into paragraphs first.
		$paragraphs    = preg_split( '/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$current_chunk = '';
		$current_words = 0;
		$chunks        = array();

		foreach ( $paragraphs as $paragraph ) {
			// Clean whitespace.
			$paragraph = trim( $paragraph );
			if ( empty( $paragraph ) ) {
				continue;
			}

			// Count words in this paragraph.
			$paragraph_words = str_word_count( $paragraph );

			// If adding this paragraph would exceed chunk size and we already have content,
			// save current chunk and start a new one.
			if ( $current_words > 0 && ( $current_words + $paragraph_words ) > $chunk_size ) {
				$chunks[]      = $current_chunk;
				$current_chunk = $paragraph;
				$current_words = $paragraph_words;
			} elseif ( $paragraph_words > $chunk_size ) {
				// If this single paragraph exceeds chunk size, we need to split it.
				// If we have a current chunk, save it first.
				if ( $current_words > 0 ) {
					$chunks[]      = $current_chunk;
					$current_chunk = '';
					$current_words = 0;
				}

				// Split paragraph into sentences.
				$sentences      = preg_split( '/(?<=[.!?])\s+/', $paragraph, -1, PREG_SPLIT_NO_EMPTY );
				$sentence_chunk = '';
				$sentence_words = 0;

				foreach ( $sentences as $sentence ) {
					$sentence_word_count = str_word_count( $sentence );

					// If adding this sentence would exceed chunk size and we have content,
					// save current sentence chunk and start a new one.
					if ( $sentence_words > 0 && ( $sentence_words + $sentence_word_count ) > $chunk_size ) {
						$chunks[]       = $sentence_chunk;
						$sentence_chunk = $sentence;
						$sentence_words = $sentence_word_count;
					} else {
						// Add to current sentence chunk.
						if ( ! empty( $sentence_chunk ) ) {
							$sentence_chunk .= ' ';
						}
						$sentence_chunk .= $sentence;
						$sentence_words += $sentence_word_count;
					}
				}

				// Add any remaining sentence chunk.
				if ( ! empty( $sentence_chunk ) ) {
					$chunks[] = $sentence_chunk;
				}
			} else {
				// Otherwise, add to current chunk.
				if ( ! empty( $current_chunk ) ) {
					$current_chunk .= "\n\n";
				}
				$current_chunk .= $paragraph;
				$current_words += $paragraph_words;
			}
		}

		// Add any remaining content.
		if ( ! empty( $current_chunk ) ) {
			$chunks[] = $current_chunk;
		}

		return $chunks;
	}

	/**
	 * Auto-embed a post when it's published or updated.
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post    Post object.
	 * @param bool   $update  Whether the post is being updated.
	 */
	public static function auto_embed_post( $post_id, $post, $update ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Validate inputs.
		if ( empty( $post_id ) || ! is_numeric( $post_id ) || ! is_object( $post ) ) {
			return;
		}

		// Skip revisions, auto-drafts, etc.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// Check post type property exists.
		if ( ! isset( $post->post_type ) || empty( $post->post_type ) ) {
			return;
		}

		// Visibility gate before the post-type filter: purge if this save made the
		// post non-indexable. Runs for any type, since rows can exist for
		// non-managed types (REST/bulk). No-op when there are no rows.
		if ( ! Indexability::is_indexable( $post_id ) ) {
			Database::get_instance()->delete_post_embeddings( $post_id );
			return;
		}

		// Only auto-enqueue indexable content whose type is in the auto-embed set.
		$auto_embed_types = Settings::get_auto_embed_post_types();
		if ( ! is_array( $auto_embed_types ) || ! in_array( $post->post_type, $auto_embed_types, true ) ) {
			return;
		}

		// Queue for background processing with validation.
		$queue = new WPVDB_Queue();
		$queue->push_to_queue( WPVDB_Queue::build_item( $post_id ) );

		// Try to run the queue immediately if we're in the admin.
		if ( is_admin() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'wpvdb_run_queue_now', array(), 'wpvdb' );
		}
	}

	/**
	 * Get the active provider from settings
	 *
	 * @return string The active provider (openai or automattic)
	 */
	private static function get_active_provider() {
		return Settings::get_active_provider();
	}
}
