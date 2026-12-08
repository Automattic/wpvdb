<?php
/**
 * Request filters are validated before they reach SQL, and taxonomy filters
 * run as a subquery.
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

	if ( ! class_exists( 'WP_Tax_Query' ) ) {
		/**
		 * Stand-in for core's WP_Tax_Query that emits the shape core emits for an IN clause.
		 */
		class WP_Tax_Query {
			public function __construct( $queries ) {
			}

			public function get_sql( $primary_table, $primary_id_column ) {
				return array(
					'join'  => " LEFT JOIN wp_term_relationships ON ({$primary_table}.{$primary_id_column} = wp_term_relationships.object_id)",
					'where' => ' AND ( wp_term_relationships.term_taxonomy_id IN (5) )',
				);
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return $thing instanceof \WP_Error;
		}
	}

	if ( ! function_exists( 'wp_validate_boolean' ) ) {
		function wp_validate_boolean( $value ) {
			return is_bool( $value ) ? $value : ( is_string( $value ) && 'false' === strtolower( $value ) ? false : (bool) $value );
		}
	}

	if ( ! function_exists( 'sanitize_textarea_field' ) ) {
		function sanitize_textarea_field( $str ) {
			return is_string( $str ) ? trim( strip_tags( $str ) ) : '';
		}
	}

	if ( ! function_exists( 'taxonomy_exists' ) ) {
		function taxonomy_exists( $taxonomy ) {
			return in_array( $taxonomy, array( 'category', 'post_tag', 'internal_flag' ), true );
		}
	}

	if ( ! function_exists( 'is_taxonomy_viewable' ) ) {
		function is_taxonomy_viewable( $taxonomy ) {
			return in_array( $taxonomy, array( 'category', 'post_tag' ), true );
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\REST;
	use WPVDB\Search;

	/**
	 * wpdb spy that counts every query issued.
	 */
	class Filter_Spy_Wpdb extends \wpdb {
		/** @var int */
		public $query_count = 0;

		public function get_var( $query = null, $x = 0, $y = 0 ) {
			++$this->query_count;
			return parent::get_var( $query, $x, $y );
		}

		public function get_results( $query = null, $output = OBJECT ) {
			++$this->query_count;
			return array();
		}

		public function get_col( $query = null, $x = 0 ) {
			++$this->query_count;
			return array();
		}

		public function query( $query ) {
			++$this->query_count;
			return 0;
		}
	}

	class SearchFilterLimitsTest extends TestCase {

		/** @var \wpdb|null */
		private $original_wpdb;

		protected function setUp(): void {
			parent::setUp();
			$this->original_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
			$GLOBALS['wpdb']     = new Filter_Spy_Wpdb();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->original_wpdb;
			parent::tearDown();
		}

		private function category_clause( $term ) {
			return array(
				'taxonomy' => 'category',
				'field'    => 'slug',
				'terms'    => array( $term ),
			);
		}

		private function assert_rejected( $filters ) {
			$result = Search::validate_request_filters( $filters );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'wpvdb_invalid_filters', $result->get_error_code() );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}

		public function test_query_with_many_tax_clauses_is_rejected_before_any_sql_runs() {
			$tax_query = array( 'relation' => 'AND' );
			for ( $i = 0; $i < 30; $i++ ) {
				$tax_query[] = $this->category_clause( 'term-' . $i );
			}

			$result = REST::handle_query(
				new \WP_REST_Request(
					array(
						'query'   => 'example search',
						'filters' => array( 'tax_query' => $tax_query ),
					)
				)
			);

			$this->assertSame( 'wpvdb_invalid_filters', $result->get_error_code() );
			$this->assertSame( 0, $GLOBALS['wpdb']->query_count );
		}

		public function test_caller_chosen_date_column_is_rejected() {
			$this->assert_rejected(
				array(
					'date_query' => array(
						array(
							'after'  => '2025-01-01',
							'column' => 'e.embedding_date',
						),
					),
				)
			);
		}

		public function test_non_viewable_taxonomy_is_rejected() {
			$this->assert_rejected(
				array(
					'tax_query' => array(
						array(
							'taxonomy' => 'internal_flag',
							'terms'    => array( 'secret' ),
						),
					),
				)
			);
		}

		public function test_nesting_past_the_depth_limit_is_rejected() {
			$this->assert_rejected(
				array(
					'tax_query' => array(
						array(
							array( $this->category_clause( 'news' ) ),
						),
					),
				)
			);
		}

		public function test_comma_separated_term_string_counts_every_term() {
			$this->assert_rejected(
				array(
					'tax_query' => array(
						array(
							'taxonomy' => 'category',
							'terms'    => implode( ',', range( 1, 50 ) ),
						),
					),
				)
			);
		}

		public function test_term_taxonomy_id_field_is_rejected() {
			$this->assert_rejected(
				array(
					'tax_query' => array(
						array(
							'taxonomy' => 'post_tag',
							'field'    => 'term_taxonomy_id',
							'terms'    => array( 77 ),
						),
					),
				)
			);
		}

		public function test_oversized_list_filter_is_rejected() {
			$this->assert_rejected( array( 'post__in' => range( 1, 101 ) ) );
		}

		public function test_unknown_filter_key_is_rejected() {
			$this->assert_rejected( array( 'meta_query' => array( array( 'key' => 'x' ) ) ) );
		}

		public function test_admin_screen_facet_filters_are_accepted() {
			$filters = array(
				'post_type'  => array( 'post', 'page' ),
				'author'     => 3,
				'tax_query'  => array( $this->category_clause( 'news' ), array( 'taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => array( 'local' ) ) ),
				'date_query' => array(
					array(
						'after'  => '2025-01-01',
						'before' => '2025-12-31',
					),
				),
			);

			$this->assertSame( $filters, Search::validate_request_filters( $filters ) );
		}

		public function test_tax_filter_is_a_semi_join_that_adds_no_join_to_the_embeddings_query() {
			$clauses = Search::build_clauses(
				array(
					'model'              => 'text-embedding-3-small',
					'respect_visibility' => true,
					'filters'            => array( 'tax_query' => array( $this->category_clause( 'news' ) ) ),
				)
			);

			$this->assertStringNotContainsString( 'term_relationships', $clauses['join'] );
			$this->assertContains(
				'e.doc_id IN ( SELECT wp_posts.ID FROM wp_posts LEFT JOIN wp_term_relationships ON (wp_posts.ID = wp_term_relationships.object_id) WHERE ( wp_term_relationships.term_taxonomy_id IN (5) ) )',
				$clauses['where']
			);
		}
	}
}
