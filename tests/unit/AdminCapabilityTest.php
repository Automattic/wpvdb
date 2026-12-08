<?php
/**
 * Capability checks on admin notices and AJAX handlers, and the maintenance
 * purge of embeddings for posts that are no longer indexable.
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

	if ( ! function_exists( '_n' ) ) {
		function _n( $single, $plural, $number, $domain = 'default' ) {
			return 1 === (int) $number ? $single : $plural;
		}
	}

	if ( ! function_exists( '_e' ) ) {
		function _e( $text, $domain = 'default' ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return $thing instanceof \WP_Error;
		}
	}

	if ( ! function_exists( 'delete_transient' ) ) {
		function delete_transient( $transient ) {
			unset( $GLOBALS['wpvdb_test_transients'][ $transient ] );
			return true;
		}
	}

	if ( ! function_exists( 'get_post_types' ) ) {
		function get_post_types( $args = array(), $output = 'names' ) {
			return array( 'post', 'page', 'internal_log' );
		}
	}

	if ( ! function_exists( 'is_post_type_viewable' ) ) {
		function is_post_type_viewable( $post_type ) {
			return in_array( $post_type, array( 'post', 'page' ), true );
		}
	}

	if ( ! function_exists( 'check_ajax_referer' ) ) {
		function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
			return 1;
		}
	}

	if ( ! class_exists( 'WPVDB_Test_JSON_Response' ) ) {
		/**
		 * Thrown by the wp_send_json_* stubs, which end the request in WordPress.
		 */
		class WPVDB_Test_JSON_Response extends \Exception {
			/** @var bool */
			public $success;

			/** @var mixed */
			public $data;

			public function __construct( $success, $data ) {
				parent::__construct( 'json response' );
				$this->success = $success;
				$this->data    = $data;
			}
		}
	}

	if ( ! function_exists( 'wp_send_json_error' ) ) {
		function wp_send_json_error( $data = null, $status_code = null ) {
			throw new \WPVDB_Test_JSON_Response( false, $data );
		}
	}

	if ( ! function_exists( 'wp_send_json_success' ) ) {
		function wp_send_json_success( $data = null, $status_code = null ) {
			throw new \WPVDB_Test_JSON_Response( true, $data );
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\Admin;
	use WPVDB\Maintenance;

	require_once dirname( __DIR__, 2 ) . '/includes/class-wpvdb-admin.php';
	require_once dirname( __DIR__, 2 ) . '/includes/class-wpvdb-maintenance.php';

	/**
	 * wpdb spy that records reads and deletes on the embeddings table.
	 */
	class Capability_Spy_Wpdb extends \wpdb {
		/** @var string[] */
		public $queries = array();

		/** @var int[] */
		public $deleted_doc_ids = array();

		/** @var array<int, int[]> doc_id pages returned by get_col, in order. */
		public $doc_id_pages = array();

		public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
			$this->queries[] = (string) $query;
			return (object) array(
				'chunk_content' => 'secret draft text',
				'doc_id'        => 9,
				'chunk_id'      => 'chunk-0',
			);
		}

		public function get_col( $query = null, $x = 0 ) {
			$this->queries[] = (string) $query;
			return array_shift( $this->doc_id_pages ) ?? array();
		}

		public function get_var( $query = null, $x = 0, $y = 0 ) {
			if ( false !== strpos( (string) $query, 'SHOW TABLES' ) ) {
				return $this->prefix . 'wpvdb_embeddings';
			}
			return parent::get_var( $query, $x, $y );
		}

		public function delete( $table, $where, $where_format = null ) {
			$this->deleted_doc_ids[] = (int) $where['doc_id'];
			return 1;
		}
	}

	class AdminCapabilityTest extends TestCase {

		/** @var \wpdb|null */
		private $original_wpdb;

		protected function setUp(): void {
			parent::setUp();
			$this->original_wpdb                     = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
			$GLOBALS['wpdb']                         = new Capability_Spy_Wpdb();
			$GLOBALS['wpvdb_test_user_caps']         = array();
			$GLOBALS['wpvdb_test_transients']        = array();
			$GLOBALS['wpvdb_test_posts']             = array();
			$GLOBALS['wpvdb_test_viewable_statuses'] = array( 'publish' );
			$_POST                                   = array();
			global $_wp_options;
			$_wp_options = array();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->original_wpdb;
			unset( $GLOBALS['wpvdb_test_user_caps'], $GLOBALS['wpvdb_test_transients'] );
			$GLOBALS['wpvdb_test_posts'] = array();
			$_POST                       = array();
			parent::tearDown();
		}

		private function seed_embedding_failure() {
			$GLOBALS['wpvdb_test_transients']['wpvdb_embedding_failures'] = array(
				array(
					'post_id'  => 1,
					'provider' => 'openai',
					'code'     => 'embedding_auth_error',
					'message'  => 'org-example-test quota exceeded',
				),
			);
		}

		private function render_notices() {
			ob_start();
			( new Admin() )->admin_notices();
			return ob_get_clean();
		}

		/**
		 * Run an AJAX handler and return the JSON response it ends with.
		 *
		 * @param callable $handler Handler to run.
		 * @return \WPVDB_Test_JSON_Response
		 */
		private function run_ajax( callable $handler ) {
			try {
				$handler();
			} catch ( \WPVDB_Test_JSON_Response $response ) {
				return $response;
			}
			$this->fail( 'The AJAX handler did not send a JSON response.' );
		}

		public function test_failure_notice_is_hidden_from_and_kept_for_non_managers() {
			$this->seed_embedding_failure();
			$GLOBALS['wpvdb_test_user_caps'] = array( 'read', 'edit_posts' );

			$this->assertSame( '', $this->render_notices() );
			$this->assertArrayHasKey( 'wpvdb_embedding_failures', $GLOBALS['wpvdb_test_transients'], 'A contributor page load must not consume the notice.' );
		}

		public function test_failure_notice_is_shown_to_managers() {
			$this->seed_embedding_failure();
			$GLOBALS['wpvdb_test_user_caps'] = array( 'manage_options' );

			$this->assertStringContainsString( 'org-example-test quota exceeded', $this->render_notices() );
		}

		public function test_contributor_cannot_read_stored_chunks() {
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts' );
			$_POST['id']                     = 5;

			$response = $this->run_ajax( array( new Admin(), 'ajax_get_embedding_content' ) );

			$this->assertFalse( $response->success );
			$this->assertSame( array(), $GLOBALS['wpdb']->queries, 'The row must not be read for a caller without manage_options.' );
		}

		public function test_reembed_requires_edit_rights_on_that_post() {
			$GLOBALS['wpvdb_test_posts'][9]  = new \WP_Post( (object) array( 'ID' => 9 ) );
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts' );
			$_POST['post_id']                = 9;

			$response = $this->run_ajax( array( new Admin(), 'ajax_reembed_post' ) );

			$this->assertFalse( $response->success );
			$this->assertSame( 'Permission denied', $response->data['message'] );
		}

		public function test_ajax_reembed_is_rate_limited() {
			$GLOBALS['wpvdb_test_posts'][9]  = new \WP_Post( (object) array( 'ID' => 9 ) );
			$GLOBALS['wpvdb_test_user_caps'] = array( 'edit_posts', 'edit_post' );
			$_POST['post_id']                = 9;

			$identifier = new \ReflectionMethod( \WPVDB\Security::class, 'get_rate_limit_identifier' );
			if ( PHP_VERSION_ID < 80100 ) {
				$identifier->setAccessible( true );
			}
			$GLOBALS['wpvdb_test_transients'][ \WPVDB\Security::RATE_LIMIT_PREFIX . 'reembed_' . $identifier->invoke( null ) ] = array(
				'count' => 9999,
				'start' => time(),
			);

			$response = $this->run_ajax( array( new Admin(), 'ajax_reembed_post' ) );

			$this->assertFalse( $response->success );
			$this->assertStringContainsString( 'Rate limit', $response->data['message'] );
		}

		public function test_maintenance_purges_rows_of_non_indexable_posts_only() {
			$GLOBALS['wpvdb_test_posts'][3] = new \WP_Post(
				(object) array(
					'ID'          => 3,
					'post_status' => 'draft',
				)
			);
			$GLOBALS['wpvdb_test_posts'][4] = new \WP_Post(
				(object) array(
					'ID'            => 4,
					'post_password' => 'secret',
				)
			);
			$GLOBALS['wpvdb_test_posts'][6] = new \WP_Post(
				(object) array(
					'ID'          => 6,
					'post_status' => 'private',
				)
			);
			add_filter(
				'wpvdb_is_post_indexable',
				static function ( $indexable, $post, $post_id ) {
					return 6 === $post_id ? true : $indexable;
				},
				10,
				3
			);
			$GLOBALS['wpdb']->doc_id_pages = array( array( '3', '4', '6' ) );

			$removed = Maintenance::cleanup_non_indexable_embeddings();

			$this->assertSame( 2, $removed );
			$this->assertSame( array( 3, 4 ), $GLOBALS['wpdb']->deleted_doc_ids, 'Opted-in post 6 keeps its rows.' );
			$this->assertStringContainsString( "OR p.post_type IN ('internal_log')", $GLOBALS['wpdb']->queries[0], 'Only registered, non-viewable post types are candidates by type.' );
		}

		public function test_maintenance_purge_only_considers_registered_post_types() {
			Maintenance::cleanup_non_indexable_embeddings();

			$this->assertStringContainsString(
				"AND p.post_type IN ('post', 'page', 'internal_log') AND ( p.post_status <> 'publish'",
				$GLOBALS['wpdb']->queries[0],
				'A draft of a post type whose plugin is inactive must not be a candidate.'
			);
		}

		public function test_maintenance_purge_never_reads_more_posts_than_the_run_allows() {
			$GLOBALS['wpvdb_test_posts'][3] = new \WP_Post( (object) array( 'ID' => 3 ) );
			$GLOBALS['wpvdb_test_posts'][4] = new \WP_Post( (object) array( 'ID' => 4 ) );
			$GLOBALS['wpvdb_test_posts'][5] = new \WP_Post( (object) array( 'ID' => 5 ) );
			$GLOBALS['wpdb']->doc_id_pages  = array( array( '3', '4' ), array( '5' ) );

			Maintenance::cleanup_non_indexable_embeddings( 3, 2 );

			$this->assertStringEndsWith( 'LIMIT 2', trim( $GLOBALS['wpdb']->queries[0] ) );
			$this->assertStringEndsWith( 'LIMIT 1', trim( $GLOBALS['wpdb']->queries[1] ), 'One post was left in the allowance, so one is read.' );
			$this->assertCount( 2, $GLOBALS['wpdb']->queries );
			$this->assertSame( 5, get_option( Maintenance::NON_INDEXABLE_PURGE_CURSOR ), 'The next run continues after the last post checked.' );
		}

		public function test_maintenance_purge_resumes_where_the_previous_run_stopped() {
			$GLOBALS['wpvdb_test_posts'][3] = new \WP_Post( (object) array( 'ID' => 3 ) );
			$GLOBALS['wpvdb_test_posts'][4] = new \WP_Post( (object) array( 'ID' => 4 ) );
			$GLOBALS['wpdb']->doc_id_pages  = array( array( '3', '4' ) );

			Maintenance::cleanup_non_indexable_embeddings( 2, 2 );
			Maintenance::cleanup_non_indexable_embeddings( 2, 2 );

			$this->assertStringContainsString( 'e.doc_id > 0 ', $GLOBALS['wpdb']->queries[0] );
			$this->assertStringContainsString( 'e.doc_id > 4 ', $GLOBALS['wpdb']->queries[1], 'The second run must not recheck kept posts 3 and 4.' );
			$this->assertSame( 0, get_option( Maintenance::NON_INDEXABLE_PURGE_CURSOR ), 'A completed pass starts over next time.' );
		}
	}
}
