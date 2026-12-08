<?php
/**
 * Request filters are validated before they reach SQL, and taxonomy filters
 * run as one correlated subquery per clause.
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
		 * Terms are looked up inside the clause's taxonomy, as core does.
		 * $GLOBALS['wpvdb_test_term_ids'] maps taxonomy to slug and ID. Slugs
		 * and names resolve through their taxonomy's map and unknown ones are
		 * dropped. A name can map to several IDs, as terms can share a name. Numeric terms resolve to themselves unless the ID belongs to
		 * another taxonomy. Each lookup is counted in
		 * $GLOBALS['wpvdb_test_term_lookups'].
		 */
		class WP_Tax_Query {
			public function __construct( $queries ) {
			}

			public function transform_query( &$query, $resulting_field ) {
				if ( empty( $query['terms'] ) || $query['field'] === $resulting_field ) {
					return;
				}

				$GLOBALS['wpvdb_test_term_lookups'] = ( isset( $GLOBALS['wpvdb_test_term_lookups'] ) ? $GLOBALS['wpvdb_test_term_lookups'] : 0 ) + 1;

				$by_taxonomy = isset( $GLOBALS['wpvdb_test_term_ids'] ) ? $GLOBALS['wpvdb_test_term_ids'] : array();
				$known       = isset( $by_taxonomy[ $query['taxonomy'] ] ) ? $by_taxonomy[ $query['taxonomy'] ] : array();
				$foreign     = array();
				foreach ( $by_taxonomy as $taxonomy => $ids ) {
					if ( $taxonomy !== $query['taxonomy'] ) {
						$foreign = array_merge( $foreign, array_values( $ids ) );
					}
				}

				$resolved = array();
				foreach ( $query['terms'] as $term ) {
					if ( is_numeric( $term ) ) {
						if ( ! in_array( (int) $term, $foreign, true ) ) {
							$resolved[] = (int) $term;
						}
					} elseif ( isset( $known[ $term ] ) ) {
						$resolved = array_merge( $resolved, (array) $known[ $term ] );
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
				'category' => array(
					'news'  => 5,
					'local' => 6,
				),
				'post_tag' => array(
					'news' => 9,
				),
			);
			$GLOBALS['wpvdb_test_term_children'] = array();
			$GLOBALS['wpvdb_test_term_lookups']  = 0;
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->original_wpdb;
			unset( $GLOBALS['wpvdb_test_term_ids'], $GLOBALS['wpvdb_test_term_children'], $GLOBALS['wpvdb_test_term_lookups'] );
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

		private function first_match_sql( array $ids ) {
			return '( SELECT 1 FROM wp_term_relationships WHERE object_id = e.doc_id AND term_taxonomy_id IN (' . implode( ',', $ids ) . ') LIMIT 1 )';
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
			$this->assertSame( 0, $GLOBALS['wpvdb_test_term_lookups'] );
		}

		public function test_terms_are_not_looked_up_for_a_request_that_fails_a_later_check() {
			$GLOBALS['wpvdb_test_term_children'][5] = array( 50, 51 );

			$this->assert_rejected(
				array(
					'tax_query'  => array( $this->category_clause( 'news' ), $this->category_clause( 'local' ) ),
					'date_query' => array( array( 'after' => '2025-01-01', 'column' => 'e.embedding_date' ) ),
				)
			);
			$this->assertSame( 0, $GLOBALS['wpvdb_test_term_lookups'] );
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
				'term_taxonomy_id without a taxonomy'  => array( array( array( 'field' => 'term_taxonomy_id', 'terms' => array( 9 ) ) ) ),
				'unknown clause key'                   => array( array( array( 'taxonomy' => 'category', 'terms' => array( 1 ), 'alias' => 'e' ) ) ),
			);
		}

		public function test_child_terms_count_toward_the_resolved_term_limit() {
			$GLOBALS['wpvdb_test_term_children'][5] = range( 1000, 1600 );

			$this->assert_rejected( array( 'tax_query' => array( $this->category_clause( 'news' ) ) ) );

			// One lookup turns the slug into an ID. The expanded list is over
			// the limit, so the lookup that would load every child never runs.
			$this->assertSame( 1, $GLOBALS['wpvdb_test_term_lookups'] );
		}

		public function test_terms_sharing_a_name_count_toward_the_resolved_term_limit() {
			$GLOBALS['wpvdb_test_term_ids']['category']['Sports'] = range( 2000, 2500 );
			$GLOBALS['wpvdb_test_term_ids']['post_tag']['Sports'] = range( 3000, 3500 );

			foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
				$this->assert_rejected(
					array(
						'tax_query' => array(
							array(
								'taxonomy'         => $taxonomy,
								'field'            => 'name',
								'terms'            => array( 'Sports' ),
								'include_children' => false,
							),
						),
					)
				);
			}
		}

		public function test_resolved_term_limit_applies_to_plain_term_lists_too() {
			$lower_limit = static function ( $limits ) {
				$limits['max_tax_resolved_terms'] = 1;
				return $limits;
			};
			add_filter( 'wpvdb_search_filter_limits', $lower_limit );

			try {
				$one = Search::validate_request_filters( array( 'tax_query' => array( $this->tag_ids_clause( array( 7 ) ) ) ) );

				$this->assertIsArray( $one );
				$this->assertSame( 0, $GLOBALS['wpvdb_test_term_lookups'], 'A list within the limit needs no lookup.' );
				$this->assert_rejected( array( 'tax_query' => array( $this->tag_ids_clause( array( 7, 8 ) ) ) ) );
			} finally {
				remove_filter( 'wpvdb_search_filter_limits', $lower_limit );
			}
		}

		public function test_child_terms_shared_by_two_requested_terms_count_once() {
			$GLOBALS['wpvdb_test_term_children'][5] = range( 1000, 1300 );
			$GLOBALS['wpvdb_test_term_children'][6] = range( 1000, 1300 );

			$clean = Search::validate_request_filters(
				array(
					'tax_query' => array(
						array(
							'taxonomy' => 'category',
							'field'    => 'slug',
							'terms'    => array( 'news', 'local' ),
						),
					),
				)
			);

			$this->assertIsArray( $clean );
		}

		public function test_child_terms_are_not_resolved_for_clauses_that_ignore_them() {
			$GLOBALS['wpvdb_test_term_children'][5] = range( 1000, 1600 );

			$clean = Search::validate_request_filters(
				array(
					'tax_query' => array(
						array_merge( $this->category_clause( 'news' ), array( 'operator' => 'EXISTS' ) ),
						array_merge( $this->category_clause( 'news' ), array( 'include_children' => false ) ),
					),
				)
			);

			$this->assertIsArray( $clean );
			$this->assertSame( 0, $GLOBALS['wpvdb_test_term_lookups'] );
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

		public function test_date_parts_accept_a_list_of_values() {
			$clean = Search::validate_request_filters(
				array(
					'date_query' => array(
						array(
							'year'    => array( 2024, '2025' ),
							'compare' => 'IN',
						),
						array(
							'hour'    => array( 9, 17 ),
							'compare' => 'between',
						),
					),
				)
			);

			$this->assertSame(
				array(
					'date_query' => array(
						'relation' => 'AND',
						array(
							'year'    => array( 2024, '2025' ),
							'compare' => 'IN',
						),
						array(
							'hour'    => array( 9, 17 ),
							'compare' => 'between',
						),
					),
				),
				$clean
			);
		}

		/**
		 * @dataProvider malformed_date_part_lists
		 */
		public function test_date_part_list_that_is_not_a_bounded_list_of_scalars_is_rejected( array $clause ) {
			$this->assert_rejected( array( 'date_query' => array( $clause ) ) );
		}

		public function malformed_date_part_lists() {
			return array(
				'array inside the list'         => array( array( 'year' => array( 2024, array( 2025 ) ), 'compare' => 'IN' ) ),
				'keyed list'                    => array( array( 'year' => array( 'first' => 2024 ), 'compare' => 'IN' ) ),
				'empty list'                    => array( array( 'year' => array(), 'compare' => 'IN' ) ),
				'too many values'               => array( array( 'dayofyear' => range( 1, 101 ), 'compare' => 'IN' ) ),
				'three values for BETWEEN'      => array( array( 'hour' => array( 9, 12, 17 ), 'compare' => 'BETWEEN' ) ),
				'one value for NOT BETWEEN'     => array( array( 'hour' => array( 9 ), 'compare' => 'not between' ) ),
				'list for inclusive'            => array( array( 'after' => '2025-01-01', 'inclusive' => array( 1 ) ) ),
				'unknown part in a date bound'  => array( array( 'after' => array( 'year' => 2025, 'column' => 'x' ) ) ),
				'array inside a date bound'     => array( array( 'after' => array( 'year' => array( 2025 ) ) ) ),
			);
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
						'relation' => 'AND',
						array(
							'after'  => '2025-01-01',
							'before' => array( 'year' => 2025, 'month' => 12 ),
						),
					),
				),
				$clean
			);
		}

		public function test_equivalent_requests_rebuild_to_the_same_filters() {
			$spelled_out = Search::validate_request_filters(
				array(
					'tax_query'  => array(
						'relation' => 'AND',
						array(
							'taxonomy' => 'post_tag',
							'field'    => 'term_id',
							'terms'    => array( 7, 8 ),
							'operator' => 'IN',
						),
						array(
							'relation' => 'and',
							$this->category_clause( 'news' ),
						),
					),
					'date_query' => array(
						'relation' => 'AND',
						array( 'year' => 2025 ),
					),
				)
			);
			$shorthand   = Search::validate_request_filters(
				array(
					'tax_query'  => array(
						array(
							'taxonomy' => 'post_tag',
							'terms'    => array( '7', 8, '7' ),
						),
						array(
							array(
								'taxonomy' => 'category',
								'field'    => 'slug',
								'terms'    => 'news',
							),
						),
					),
					'date_query' => array(
						array( 'year' => 2025 ),
					),
				)
			);

			$this->assertSame( $spelled_out, $shorthand );
			$this->assertSame( Search::filters_cache_seed( $spelled_out ), Search::filters_cache_seed( $shorthand ) );
		}

		public function test_each_clause_compiles_to_its_own_correlated_subquery_with_no_joins() {
			$compiled = $this->compile(
				array(
					$this->tag_ids_clause( array( 1, 2 ) ),
					$this->tag_ids_clause( array( 3 ) ),
					$this->tag_ids_clause( array( 4 ) ),
				)
			);

			$this->assertSame(
				'( ' . $this->first_match_sql( array( 1, 2 ) ) . ' IS NOT NULL AND ' . $this->first_match_sql( array( 3 ) ) . ' IS NOT NULL AND ' . $this->first_match_sql( array( 4 ) ) . ' IS NOT NULL )',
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

			$exists = "( SELECT 1 FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'post_tag' AND tr.object_id = e.doc_id LIMIT 1 ) IS NOT NULL";

			$this->assertSame(
				'( ' . $this->first_match_sql( array( 1 ) ) . ' IS NULL OR ( ' . $this->count_sql( array( 2, 3 ) ) . ' = 2 AND ' . $exists . ' ) )',
				$compiled['tax']
			);
		}

		public function test_not_exists_compiles_to_a_subquery_with_no_first_row() {
			$compiled = $this->compile( array( array( 'taxonomy' => 'post_tag', 'operator' => 'NOT EXISTS' ) ) );

			$this->assertSame(
				"( ( SELECT 1 FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'post_tag' AND tr.object_id = e.doc_id LIMIT 1 ) IS NULL )",
				$compiled['tax']
			);
		}

		public function test_terms_are_looked_up_in_the_taxonomy_of_their_clause() {
			$category_slug = $this->compile( array( array_merge( $this->category_clause( 'news' ), array( 'include_children' => false ) ) ) );
			$tag_slug      = $this->compile( array( array( 'taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => array( 'news' ) ) ) );
			$foreign_id    = $this->compile( array( $this->tag_ids_clause( array( 5 ) ) ) );

			$this->assertSame( '( ' . $this->first_match_sql( array( 5 ) ) . ' IS NOT NULL )', $category_slug['tax'] );
			$this->assertSame( '( ' . $this->first_match_sql( array( 9 ) ) . ' IS NOT NULL )', $tag_slug['tax'] );
			$this->assertSame( '( 0 = 1 )', $foreign_id['tax'] );
		}

		public function test_child_terms_are_included_for_hierarchical_taxonomies() {
			$GLOBALS['wpvdb_test_term_children'][5] = array( 50, 51 );

			$with_children    = $this->compile( array( $this->category_clause( 'news' ) ) );
			$without_children = $this->compile( array( array_merge( $this->category_clause( 'news' ), array( 'include_children' => false ) ) ) );

			$this->assertSame( '( ' . $this->first_match_sql( array( 50, 51, 5 ) ) . ' IS NOT NULL )', $with_children['tax'] );
			$this->assertSame( '( ' . $this->first_match_sql( array( 5 ) ) . ' IS NOT NULL )', $without_children['tax'] );
		}

		public function test_clause_that_cannot_match_compiles_to_no_results() {
			$unknown_taxonomy = $this->compile( array( array( 'taxonomy' => 'missing_taxonomy', 'terms' => array( 1 ) ) ) );
			$unknown_term     = $this->compile( array( $this->category_clause( 'not-a-term' ) ) );

			$this->assertSame( '( 0 = 1 )', $unknown_taxonomy['tax'] );
			$this->assertSame( '( 0 = 1 )', $unknown_term['tax'] );
		}

		/**
		 * These shapes can't come from a request, which is validated first.
		 * They cover filters built in PHP.
		 */
		public function test_empty_clause_from_php_callers_compiles_to_no_results() {
			$only_empty   = $this->compile( array( array() ) );
			$with_sibling = $this->compile( array( $this->tag_ids_clause( array( 1 ) ), array() ) );

			$this->assertSame( '( 0 = 1 )', $only_empty['tax'] );
			$this->assertSame( '( ' . $this->first_match_sql( array( 1 ) ) . ' IS NOT NULL AND 0 = 1 )', $with_sibling['tax'] );
		}

		public function test_runaway_nesting_from_php_callers_compiles_to_no_results() {
			$nested = array( $this->tag_ids_clause( array( 1 ) ) );
			for ( $i = 0; $i < 12; $i++ ) {
				$nested = array( $nested );
			}

			$compiled = $this->compile( $nested );

			$this->assertStringContainsString( '0 = 1', $compiled['tax'] );
			$this->assertStringNotContainsString( 'SELECT', $compiled['tax'] );
		}

		public function test_term_taxonomy_ids_without_a_taxonomy_from_php_callers_are_applied() {
			$compiled = $this->compile( array( array( 'field' => 'term_taxonomy_id', 'terms' => array( 9, '12', 0, 'x' ) ) ) );
			$slugs    = $this->compile( array( array( 'field' => 'slug', 'terms' => array( 'news' ) ) ) );

			$this->assertSame( '( ' . $this->first_match_sql( array( 9, 12 ) ) . ' IS NOT NULL )', $compiled['tax'], 'Core takes these IDs as given, since they already identify the taxonomy.' );
			$this->assertSame( '( 0 = 1 )', $slugs['tax'], 'Any other field needs a taxonomy to look the terms up in.' );
		}

		public function test_single_clause_passed_without_a_list_by_php_callers_is_applied() {
			$compiled = $this->compile( $this->tag_ids_clause( array( 9 ) ) );

			$this->assertSame( '( ' . $this->first_match_sql( array( 9 ) ) . ' IS NOT NULL )', $compiled['tax'] );
		}
	}
}
