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
		 * Stand-in for core's WP_Tax_Query term resolution.
		 *
		 * Numeric terms resolve to themselves; slugs and names resolve through
		 * $GLOBALS['wpvdb_test_term_ids'] and unknown ones are dropped.
		 */
		class WP_Tax_Query {
			public function __construct( $queries ) {
			}

			public function transform_query( &$query, $resulting_field ) {
				if ( empty( $query['terms'] ) || $query['field'] === $resulting_field ) {
					return;
				}

				$known    = isset( $GLOBALS['wpvdb_test_term_ids'] ) ? $GLOBALS['wpvdb_test_term_ids'] : array();
				$resolved = array();
				foreach ( $query['terms'] as $term ) {
					if ( is_numeric( $term ) ) {
						$resolved[] = (int) $term;
					} elseif ( isset( $known[ $term ] ) ) {
						$resolved[] = $known[ $term ];
					}
				}

				if ( 'AND' === $query['operator'] && count( $resolved ) < count( $query['terms'] ) ) {
					$query = new \WP_Error( 'inexistent_terms', 'Inexistent terms.' );
					return;
				}

				$query['terms'] = $resolved;
				$query['field'] = $resulting_field;
			}
		}
	}

	if ( ! function_exists( 'is_taxonomy_hierarchical' ) ) {
		function is_taxonomy_hierarchical( $taxonomy ) {
			return 'category' === $taxonomy;
		}
	}

	if ( ! function_exists( 'get_term_children' ) ) {
		function get_term_children( $term_id, $taxonomy ) {
			return isset( $GLOBALS['wpvdb_test_term_children'][ $term_id ] ) ? $GLOBALS['wpvdb_test_term_children'][ $term_id ] : array();
		}
	}

	if ( ! function_exists( 'wp_parse_id_list' ) ) {
		function wp_parse_id_list( $input_list ) {
			return array_values( array_unique( array_map( 'absint', (array) $input_list ) ) );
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

		/** @var string */
		public $term_relationships = 'wp_term_relationships';

		/** @var string */
		public $term_taxonomy = 'wp_term_taxonomy';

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
			$this->original_wpdb                 = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
			$GLOBALS['wpdb']                     = new Filter_Spy_Wpdb();
			$GLOBALS['wpvdb_test_term_ids']      = array(
				'news'  => 5,
				'local' => 6,
			);
			$GLOBALS['wpvdb_test_term_children'] = array();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->original_wpdb;
			unset( $GLOBALS['wpvdb_test_term_ids'], $GLOBALS['wpvdb_test_term_children'] );
			parent::tearDown();
		}

		private function category_clause( $term ) {
			return array(
				'taxonomy' => 'category',
				'field'    => 'slug',
				'terms'    => array( $term ),
			);
		}

		private function tag_ids_clause( array $ids, $operator = 'IN' ) {
			return array(
				'taxonomy' => 'post_tag',
				'terms'    => $ids,
				'operator' => $operator,
			);
		}

		private function assert_rejected( $filters ) {
			$result = Search::validate_request_filters( $filters );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'wpvdb_invalid_filters', $result->get_error_code() );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}

		/**
		 * Compile a tax_query the way a search does and return the WHERE fragment it adds.
		 *
		 * @param array $tax_query Taxonomy filter.
		 * @return array{join: string, tax: string}
		 */
		private function compile( array $tax_query ) {
			$clauses = Search::build_clauses(
				array(
					'model'              => 'text-embedding-3-small',
					'respect_visibility' => true,
					'filters'            => array( 'tax_query' => $tax_query ),
				)
			);

			return array(
				'join' => $clauses['join'],
				'tax'  => (string) end( $clauses['where'] ),
			);
		}

		private function count_sql( array $ids ) {
			return '( SELECT COUNT(1) FROM wp_term_relationships WHERE object_id = e.doc_id AND term_taxonomy_id IN (' . implode( ',', $ids ) . ') )';
		}

		public function test_query_over_the_clause_limit_is_rejected_before_any_sql_runs() {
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

		/**
		 * @dataProvider malformed_tax_queries
		 */
		public function test_tax_query_that_is_not_a_plain_list_of_clauses_is_rejected( $tax_query ) {
			$this->assert_rejected( array( 'tax_query' => $tax_query ) );
		}

		public function malformed_tax_queries() {
			$clause = array(
				'taxonomy' => 'category',
				'terms'    => array( 1 ),
			);

			return array(
				'clause keys at the top level'         => array( $clause ),
				'clauses nested in include_children'   => array( array( 'taxonomy' => 'category', 'include_children' => array( $clause, $clause ) ) ),
				'clause nested in terms'               => array( array( array( 'taxonomy' => 'category', 'terms' => array( 'taxonomy' => 'post_tag', 'terms' => 7 ) ) ) ),
				'array as include_children'            => array( array( array( 'taxonomy' => 'category', 'terms' => array( 1 ), 'include_children' => array( 1 ) ) ) ),
				'empty clause'                         => array( array( array() ) ),
				'clause without a taxonomy'            => array( array( array( 'terms' => array( 1 ), 'field' => 'term_id' ) ) ),
				'non-list keys in a group'             => array( array( 'first' => $clause ) ),
				'unknown relation'                     => array( array( 'relation' => 'XOR', $clause ) ),
				'non-viewable taxonomy'                => array( array( array( 'taxonomy' => 'internal_flag', 'terms' => array( 'secret' ) ) ) ),
				'term_taxonomy_id field'               => array( array( array( 'taxonomy' => 'post_tag', 'field' => 'term_taxonomy_id', 'terms' => array( 77 ) ) ) ),
				'too many terms'                       => array( array( array( 'taxonomy' => 'post_tag', 'terms' => range( 1, 21 ) ) ) ),
				'nesting past the depth limit'         => array( array( array( array( $clause ) ) ) ),
				'unknown clause key'                   => array( array( array( 'taxonomy' => 'category', 'terms' => array( 1 ), 'alias' => 'e' ) ) ),
			);
		}

		public function test_child_terms_count_toward_the_resolved_term_limit() {
			$GLOBALS['wpvdb_test_term_children'][5] = range( 1000, 1600 );

			$this->assert_rejected( array( 'tax_query' => array( $this->category_clause( 'news' ) ) ) );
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

		public function test_nested_array_in_a_date_clause_is_rejected() {
			$this->assert_rejected( array( 'date_query' => array( array( 'after' => '2025-01-01', 'compare' => array( array( 'year' => 2020 ) ) ) ) ) );
		}

		public function test_oversized_list_filter_is_rejected() {
			$this->assert_rejected( array( 'post__in' => range( 1, 101 ) ) );
		}

		public function test_unknown_filter_key_is_rejected() {
			$this->assert_rejected( array( 'meta_query' => array( array( 'key' => 'x' ) ) ) );
		}

		public function test_accepted_filters_are_rebuilt_with_every_clause_key_set() {
			$clean = Search::validate_request_filters(
				array(
					'post_type'  => 'post',
					'author'     => 3,
					'tax_query'  => array(
						'relation' => 'or',
						$this->category_clause( 'news' ),
						array(
							'taxonomy'         => 'post_tag',
							'terms'            => 7,
							'operator'         => 'not in',
							'include_children' => 'false',
						),
					),
					'date_query' => array(
						array(
							'after'  => '2025-01-01',
							'before' => array( 'year' => 2025, 'month' => 12 ),
						),
					),
				)
			);

			$this->assertSame(
				array(
					'post_type'  => array( 'post' ),
					'author'     => array( 3 ),
					'tax_query'  => array(
						'relation' => 'OR',
						array(
							'taxonomy'         => 'category',
							'field'            => 'slug',
							'terms'            => array( 'news' ),
							'operator'         => 'IN',
							'include_children' => true,
						),
						array(
							'taxonomy'         => 'post_tag',
							'field'            => 'term_id',
							'terms'            => array( 7 ),
							'operator'         => 'NOT IN',
							'include_children' => false,
						),
					),
					'date_query' => array(
						array(
							'after'  => '2025-01-01',
							'before' => array( 'year' => 2025, 'month' => 12 ),
						),
					),
				),
				$clean
			);
		}

		public function test_each_clause_compiles_to_its_own_correlated_count_with_no_joins() {
			$compiled = $this->compile(
				array(
					$this->tag_ids_clause( array( 1, 2 ) ),
					$this->tag_ids_clause( array( 3 ) ),
					$this->tag_ids_clause( array( 4 ) ),
				)
			);

			$this->assertSame(
				'( ' . $this->count_sql( array( 1, 2 ) ) . ' > 0 AND ' . $this->count_sql( array( 3 ) ) . ' > 0 AND ' . $this->count_sql( array( 4 ) ) . ' > 0 )',
				$compiled['tax']
			);
			$this->assertStringNotContainsString( 'term_relationships', $compiled['join'] );
			$this->assertStringNotContainsString( 'JOIN', $compiled['tax'] );
		}

		public function test_operators_relations_and_nested_groups_compile_like_core() {
			$compiled = $this->compile(
				array(
					'relation' => 'OR',
					$this->tag_ids_clause( array( 1 ), 'NOT IN' ),
					array(
						$this->tag_ids_clause( array( 2, 3 ), 'AND' ),
						array(
							'taxonomy' => 'post_tag',
							'operator' => 'EXISTS',
						),
					),
				)
			);

			$exists = "( SELECT COUNT(1) FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'post_tag' AND tr.object_id = e.doc_id ) > 0";

			$this->assertSame(
				'( ' . $this->count_sql( array( 1 ) ) . ' = 0 OR ( ' . $this->count_sql( array( 2, 3 ) ) . ' = 2 AND ' . $exists . ' ) )',
				$compiled['tax']
			);
		}

		public function test_child_terms_are_included_for_hierarchical_taxonomies() {
			$GLOBALS['wpvdb_test_term_children'][5] = array( 50, 51 );

			$with_children    = $this->compile( array( $this->category_clause( 'news' ) ) );
			$without_children = $this->compile( array( array_merge( $this->category_clause( 'news' ), array( 'include_children' => false ) ) ) );

			$this->assertSame( '( ' . $this->count_sql( array( 50, 51, 5 ) ) . ' > 0 )', $with_children['tax'] );
			$this->assertSame( '( ' . $this->count_sql( array( 5 ) ) . ' > 0 )', $without_children['tax'] );
		}

		public function test_clause_that_cannot_match_compiles_to_no_results() {
			$unknown_taxonomy = $this->compile( array( array( 'taxonomy' => 'missing_taxonomy', 'terms' => array( 1 ) ) ) );
			$unknown_term     = $this->compile( array( $this->category_clause( 'not-a-term' ) ) );

			$this->assertSame( '( 0 = 1 )', $unknown_taxonomy['tax'] );
			$this->assertSame( '( 0 = 1 )', $unknown_term['tax'] );
		}
	}
}
