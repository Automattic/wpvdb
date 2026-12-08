<?php
/**
 * Vector similarity search service for WPVDB.
 *
 * @package WPVDB
 */

namespace WPVDB;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point for similarity search over the embeddings table.
 *
 * Callers (REST, WP_Query integration, admin screens, CLI) describe what they
 * want and this class owns the SQL, the native/PHP-fallback split, and the
 * result shape.
 */
class Search {

	/**
	 * Columns returned for every result row.
	 *
	 * `embedding` is excluded deliberately: it is a per-row float blob that no
	 * consumer renders, and returning it inflates API payloads by orders of
	 * magnitude.
	 *
	 * @var string[]
	 */
	const RESULT_COLUMNS = array(
		'id',
		'doc_id',
		'doc_type',
		'chunk_id',
		'chunk_index',
		'chunk_content',
		'summary',
		'model',
		'embedding_date',
	);

	/**
	 * Rows read per batch when scoring in PHP.
	 */
	const FALLBACK_PAGE_SIZE = 1000;

	/**
	 * Ceiling on rows the PHP fallback will score for a single search.
	 */
	const FALLBACK_MAX_ROWS = 50000;

	/**
	 * Strategies accepted by the `strategy` argument.
	 */
	const STRATEGIES = array( 'auto', 'prefilter', 'postfilter' );

	/**
	 * Database handler.
	 *
	 * @var Database|null
	 */
	private static $database = null;

	/**
	 * Lazily resolve the shared Database instance.
	 *
	 * @return Database
	 */
	private static function db() {
		if ( null === self::$database ) {
			self::$database = new Database();
		}

		return self::$database;
	}

	/**
	 * Default arguments accepted by query().
	 *
	 * @return array
	 */
	public static function default_args() {
		return array(
			'text'               => '',
			'vector'             => null,
			'model'              => '',
			'limit'              => 10,
			'over_fetch'         => 1,
			'distance_threshold' => null,
			'respect_visibility' => true,
			'filters'            => array(),
			'strategy'           => 'prefilter',
			'provider'           => '',
			'api_base'           => '',
			'api_key'            => '',
			'output'             => ARRAY_A,
			'explain'            => false,
		);
	}

	/**
	 * Run a similarity search.
	 *
	 * @param array $args {
	 *     Search arguments.
	 *
	 *     @type string     $text               Text to embed and search with. Ignored when `vector` is set.
	 *     @type float[]    $vector             Pre-computed query vector.
	 *     @type string     $model              Embedding model to scope results to. Defaults to the configured model.
	 *     @type int        $limit              Number of rows to return.
	 *     @type int        $over_fetch         Multiplier applied to `limit` when reading candidates.
	 *     @type float|null $distance_threshold Discard rows at or above this distance.
	 *     @type bool       $respect_visibility Exclude non-public and password-protected posts.
	 *     @type string     $provider           Provider override used to resolve credentials.
	 *     @type string     $api_base           API base override.
	 *     @type string     $api_key            API key override.
	 *     @type string     $output             ARRAY_A or OBJECT.
	 *     @type bool       $explain            Include corpus size in the returned plan.
	 * }
	 * @return array|\WP_Error {
	 *     @type array $results Result rows ordered by ascending distance.
	 *     @type array $plan    How the search was executed.
	 * }
	 */
	public static function query( array $args ) {
		$args = wp_parse_args( $args, self::default_args() );

		$args['model']      = $args['model'] ? $args['model'] : Settings::get_default_model();
		$args['limit']      = max( 1, (int) $args['limit'] );
		$args['over_fetch'] = max( 1, (int) $args['over_fetch'] );
		$args['filters']    = self::canonical_filters( (array) $args['filters'] );
		$args['strategy']   = self::resolve_strategy( $args['strategy'] );

		$plan = array(
			'strategy'           => '',
			'model'              => $args['model'],
			'db_type'            => self::db()->get_db_type(),
			'has_vector_support' => null,
			'filter_strategy'    => 'unfiltered',
			'strategy_source'    => 'default',
			'candidates'         => null,
			'rows_scanned'       => null,
			'rounds'             => 0,
			'total_rows'         => null,
			'timings_ms'         => array(
				'embed'        => 0,
				'vector_probe' => 0,
				'db'           => 0,
			),
		);

		$has_filters             = ! empty( $args['filters'] );
		$plan['strategy_source'] = ( 'auto' === $args['strategy'] ) ? 'auto' : 'forced';

		if ( $has_filters ) {
			$candidates         = self::count_candidates( $args );
			$plan['candidates'] = $candidates;

			if ( 0 === $candidates ) {
				// No row can match, so skip the paid embedding round trip.
				$plan['filter_strategy'] = 'short_circuit';

				return array(
					'results' => array(),
					'plan'    => $plan,
				);
			}
		}

		$embedding = $args['vector'];
		if ( ! is_array( $embedding ) ) {
			if ( '' === trim( (string) $args['text'] ) ) {
				return new \WP_Error(
					'wpvdb_search_no_input',
					__( 'A query text or a query vector is required.', 'wpvdb' ),
					array( 'status' => 400 )
				);
			}

			$started   = microtime( true );
			$embedding = self::resolve_embedding( $args );

			$plan['timings_ms']['embed'] = (int) round( ( microtime( true ) - $started ) * 1000 );

			if ( is_wp_error( $embedding ) ) {
				return $embedding;
			}
		}

		$started                            = microtime( true );
		$has_vector                         = self::db()->has_native_vector_support();
		$plan['timings_ms']['vector_probe'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		$plan['has_vector_support']         = $has_vector;
		$plan['strategy']                   = $has_vector ? 'native' : 'php_fallback';

		$fetch = $args['limit'] * $args['over_fetch'];

		if ( $has_filters ) {
			$plan['filter_strategy'] = self::choose_filter_strategy( $args, $candidates, $has_vector, $plan );
		}

		$started = microtime( true );

		if ( 'postfilter' === $plan['filter_strategy'] ) {
			$rows = self::run_postfilter( $embedding, $fetch, $args, $plan );
		} else {
			$plan['rounds'] = 1;
			$rows           = $has_vector
				? self::run_native( $embedding, $fetch, $args )
				: self::run_php_fallback( $embedding, $fetch, $args, $plan );
		}

		$plan['timings_ms']['db'] = (int) round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$rows = array_slice( $rows, 0, $args['limit'] );

		if ( $args['explain'] && null === $plan['total_rows'] ) {
			$plan['total_rows'] = self::count_total( $args['model'] );
		}

		if ( OBJECT === $args['output'] ) {
			$rows = array_map(
				function ( $row ) {
					return (object) $row;
				},
				$rows
			);
		}

		return array(
			'results' => $rows,
			'plan'    => $plan,
		);
	}

	/**
	 * Normalize the requested strategy, honouring the global override filter.
	 *
	 * @param string $strategy Requested strategy.
	 * @return string
	 */
	public static function resolve_strategy( $strategy ) {
		$override = (string) apply_filters( 'wpvdb_search_strategy', '' );

		if ( '' !== $override ) {
			$strategy = $override;
		}

		$strategy = strtolower( trim( (string) $strategy ) );

		return in_array( $strategy, self::STRATEGIES, true ) ? $strategy : 'prefilter';
	}

	/**
	 * Pick between pre-filtering and post-filtering for a filtered search.
	 *
	 * @param array $args       Normalized search arguments.
	 * @param int   $candidates Rows matching the filter.
	 * @param bool  $has_vector Whether the database scores vectors natively.
	 * @param array $plan       Plan array, updated by reference.
	 * @return string
	 */
	private static function choose_filter_strategy( array $args, $candidates, $has_vector, array &$plan ) {
		if ( ! $has_vector ) {
			// The fallback scans in PHP, so filtering in SQL is always cheaper.
			return 'prefilter';
		}

		if ( 'auto' !== $args['strategy'] ) {
			return $args['strategy'];
		}

		$exact_scan_threshold = (int) apply_filters( 'wpvdb_search_exact_scan_threshold', 5000 );

		if ( $candidates <= $exact_scan_threshold ) {
			return 'prefilter';
		}

		$total              = self::count_total( $args['model'] );
		$plan['total_rows'] = $total;

		if ( $total < 1 ) {
			return 'prefilter';
		}

		$broad_ratio = (float) apply_filters( 'wpvdb_search_broad_ratio', 0.5 );

		return ( ( $candidates / $total ) >= $broad_ratio ) ? 'postfilter' : 'prefilter';
	}

	/**
	 * Score against the whole table, then drop rows the filter rejects.
	 *
	 * Widens the over-fetch and retries while the result set is short, because
	 * the filter removes an unknown fraction of each batch.
	 *
	 * @param array $embedding Query vector.
	 * @param int   $fetch     Rows wanted after filtering.
	 * @param array $args      Normalized search arguments.
	 * @param array $plan      Plan array, updated by reference.
	 * @return array|\WP_Error
	 */
	private static function run_postfilter( array $embedding, $fetch, array $args, array &$plan ) {
		$multiplier = max( 2, (int) apply_filters( 'wpvdb_search_overfetch_multiplier', 4 ) );
		$max_rounds = max( 1, (int) apply_filters( 'wpvdb_search_max_topup_rounds', 3 ) );

		$unfiltered            = $args;
		$unfiltered['filters'] = array();

		$window = $fetch * $multiplier;
		$kept   = array();

		for ( $round = 1; $round <= $max_rounds; $round++ ) {
			$plan['rounds'] = $round;

			$rows = self::run_native( $embedding, $window, $unfiltered );

			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			$kept = self::reject_filtered_rows( $rows, $args );

			if ( count( $kept ) >= $fetch || count( $rows ) < $window ) {
				// Either enough survivors, or the table is exhausted.
				break;
			}

			$window *= $multiplier;
		}

		return $kept;
	}

	/**
	 * Keep only the rows whose ids satisfy the filter clauses.
	 *
	 * @param array $rows Candidate rows ordered by distance.
	 * @param array $args Normalized search arguments.
	 * @return array
	 */
	private static function reject_filtered_rows( array $rows, array $args ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return array();
		}

		$ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		$clauses            = self::build_clauses( $args );
		$clauses['where'][] = 'e.id IN (' . self::placeholders( $ids, '%d' ) . ')';
		$params             = array_merge( $clauses['params'], $ids );

		$table = self::table();
		$where = implode( ' AND ', $clauses['where'] );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$sql = $wpdb->prepare(
			"SELECT e.id FROM {$table} e{$clauses['join']} WHERE {$where}",
			$params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$allowed = $wpdb->get_col( $sql );

		if ( empty( $allowed ) ) {
			return array();
		}

		$allowed = array_flip( array_map( 'intval', $allowed ) );

		return array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $allowed ) {
					return isset( $allowed[ (int) $row['id'] ] );
				}
			)
		);
	}

	/**
	 * Count embedding rows matching the current filter set.
	 *
	 * @param array $args Normalized search arguments.
	 * @return int
	 */
	private static function count_candidates( array $args ) {
		global $wpdb;

		$cache_key = 'candidates_' . $args['model'] . '_' . self::filters_cache_seed( $args['filters'] )
			. '_' . ( empty( $args['respect_visibility'] ) ? '0' : '1' );
		$cached    = wp_cache_get( $cache_key, Cache::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$clauses = self::build_clauses( $args );
		$table   = self::table();
		$where   = implode( ' AND ', $clauses['where'] );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$sql = $wpdb->prepare(
			"SELECT COUNT(DISTINCT e.id) FROM {$table} e{$clauses['join']} WHERE {$where}",
			$clauses['params']
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$count = (int) $wpdb->get_var( $sql );

		wp_cache_set( $cache_key, $count, Cache::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

		return $count;
	}

	/**
	 * Count every embedding row stored for a model.
	 *
	 * @param string $model Model name.
	 * @return int
	 */
	private static function count_total( $model ) {
		$cache_key = 'total_rows_' . $model;
		$cached    = wp_cache_get( $cache_key, Cache::CACHE_GROUP );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = self::count_rows( $model );

		wp_cache_set( $cache_key, $count, Cache::CACHE_GROUP, HOUR_IN_SECONDS );

		return $count;
	}

	/**
	 * Build the JOIN and WHERE fragments applied to a search.
	 *
	 * Extension point for callers that need to constrain the candidate set.
	 * Filters must return the same array shape; `params` values are bound in
	 * the order the corresponding placeholders appear in `where`.
	 *
	 * @param array $args Normalized search arguments.
	 * @return array {
	 *     @type string   $join   SQL fragment appended after the table alias `e`.
	 *     @type string[] $where  Conditions combined with AND.
	 *     @type array    $params Values bound to placeholders in `where`.
	 * }
	 */
	public static function build_clauses( array $args ) {
		global $wpdb;

		$clauses = array(
			'join'   => '',
			'where'  => array( 'e.model = %s' ),
			'params' => array( $args['model'] ),
		);

		$filters = self::canonical_filters( isset( $args['filters'] ) ? (array) $args['filters'] : array() );

		if ( ! empty( $filters['doc_type'] ) ) {
			$clauses['where'][] = 'e.doc_type IN (' . self::placeholders( $filters['doc_type'], '%s' ) . ')';
			$clauses['params']  = array_merge( $clauses['params'], $filters['doc_type'] );
		}

		$post_filters = $filters;
		unset( $post_filters['doc_type'] );
		$needs_posts = ! empty( $post_filters );

		if ( ! empty( $args['respect_visibility'] ) || $needs_posts ) {
			$clauses['join'] .= " LEFT JOIN {$wpdb->posts} p ON p.ID = e.doc_id";
		}

		if ( ! empty( $args['respect_visibility'] ) ) {
			$clauses['where'][] = "( p.ID IS NULL OR ( p.post_status = 'publish' AND p.post_password = '' ) )";
		}

		if ( $needs_posts ) {
			// A post-derived filter cannot describe a row that has no post, so
			// the visibility LEFT JOIN becomes an effective INNER JOIN here.
			$clauses['where'][] = 'p.ID IS NOT NULL';
		}

		$in_columns = array(
			'post_type'   => array( 'p.post_type', '%s' ),
			'post_status' => array( 'p.post_status', '%s' ),
			'author__in'  => array( 'p.post_author', '%d' ),
			'post__in'    => array( 'p.ID', '%d' ),
		);

		foreach ( $in_columns as $key => $spec ) {
			if ( empty( $filters[ $key ] ) ) {
				continue;
			}

			$clauses['where'][] = $spec[0] . ' IN (' . self::placeholders( $filters[ $key ], $spec[1] ) . ')';
			$clauses['params']  = array_merge( $clauses['params'], $filters[ $key ] );
		}

		$not_in_columns = array(
			'author__not_in' => array( 'p.post_author', '%d' ),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Filter key name, not a get_posts() argument.
			'post__not_in'   => array( 'p.ID', '%d' ),
		);

		foreach ( $not_in_columns as $key => $spec ) {
			if ( empty( $filters[ $key ] ) ) {
				continue;
			}

			$clauses['where'][] = $spec[0] . ' NOT IN (' . self::placeholders( $filters[ $key ], $spec[1] ) . ')';
			$clauses['params']  = array_merge( $clauses['params'], $filters[ $key ] );
		}

		if ( ! empty( $filters['date_query'] ) && class_exists( '\WP_Date_Query' ) ) {
			$date_query = new \WP_Date_Query( $filters['date_query'], 'p.post_date' );
			$fragment   = self::sql_fragment( $date_query->get_sql() );

			if ( '' !== $fragment ) {
				$clauses['where'][] = $fragment;
			}
		}

		if ( ! empty( $filters['tax_query'] ) && class_exists( '\WP_Tax_Query' ) ) {
			// Run the taxonomy filter as a semi-join on the post ID, so its cost
			// follows matching posts rather than chunk rows.
			$tax_query = new \WP_Tax_Query( $filters['tax_query'] );
			$tax_sql   = $tax_query->get_sql( $wpdb->posts, 'ID' );
			$fragment  = self::sql_fragment( $tax_sql['where'] );

			if ( '' !== $fragment ) {
				$clauses['where'][] = "e.doc_id IN ( SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} " . self::sql_fragment( $tax_sql['join'] ) . " WHERE {$fragment} )";
			}
		}

		return apply_filters( 'wpvdb_search_clauses', $clauses, $args );
	}

	/**
	 * Validate filters that come from an untrusted caller, such as a REST request.
	 *
	 * Filters become SQL, so request input is held to a fixed schema with small
	 * limits before any query runs: known keys only, bounded lists, a bounded
	 * number and nesting of taxonomy and date clauses, a fixed set of keys per
	 * clause (no caller-chosen `column`), and only taxonomies that are publicly
	 * viewable. Limits can be changed with the `wpvdb_search_filter_limits`
	 * filter.
	 *
	 * @param mixed $filters Raw filters from the request.
	 * @return array|\WP_Error The filters when valid, or a 400 error.
	 */
	public static function validate_request_filters( $filters ) {
		if ( empty( $filters ) ) {
			return array();
		}

		if ( ! is_array( $filters ) ) {
			return self::invalid_filters( __( 'Filters must be an object.', 'wpvdb' ) );
		}

		$limits = wp_parse_args(
			(array) apply_filters( 'wpvdb_search_filter_limits', array() ),
			array(
				'max_list_items'   => 100,
				'max_tax_clauses'  => 5,
				'max_tax_terms'    => 20,
				'max_date_clauses' => 4,
				'max_depth'        => 2,
			)
		);

		$list_keys = array( 'post_type', 'post_status', 'doc_type', 'author', 'author__in', 'author__not_in', 'post__in', 'post__not_in' );

		foreach ( $filters as $key => $value ) {
			if ( in_array( $key, $list_keys, true ) ) {
				$values = is_array( $value ) ? $value : array( $value );

				if ( count( $values ) > (int) $limits['max_list_items'] ) {
					/* translators: 1: filter name, 2: maximum number of values. */
					return self::invalid_filters( sprintf( __( 'The %1$s filter accepts at most %2$d values.', 'wpvdb' ), $key, (int) $limits['max_list_items'] ) );
				}

				foreach ( $values as $item ) {
					if ( ! is_scalar( $item ) && null !== $item ) {
						/* translators: %s: filter name. */
						return self::invalid_filters( sprintf( __( 'The %s filter accepts only scalar values.', 'wpvdb' ), $key ) );
					}
				}
				continue;
			}

			if ( 'tax_query' === $key || 'date_query' === $key ) {
				if ( ! is_array( $value ) ) {
					/* translators: %s: filter name. */
					return self::invalid_filters( sprintf( __( 'The %s filter must be an array.', 'wpvdb' ), $key ) );
				}

				$clause_count = 0;
				$error        = 'tax_query' === $key
					? self::validate_tax_node( $value, 1, $clause_count, $limits )
					: self::validate_date_node( $value, 1, $clause_count, $limits );

				if ( is_wp_error( $error ) ) {
					return $error;
				}
				continue;
			}

			/* translators: %s: filter name. */
			return self::invalid_filters( sprintf( __( 'Unknown filter: %s.', 'wpvdb' ), sanitize_key( (string) $key ) ) );
		}

		return $filters;
	}

	/**
	 * Validate one level of a tax_query (a clause or a group of clauses).
	 *
	 * @param array $node         Clause or group.
	 * @param int   $depth        Nesting depth of this node, 1 for the top level.
	 * @param int   $clause_count Running count of clauses, updated in place.
	 * @param array $limits       Limits from validate_request_filters().
	 * @return true|\WP_Error
	 */
	private static function validate_tax_node( array $node, $depth, &$clause_count, array $limits ) {
		if ( array_key_exists( 'taxonomy', $node ) ) {
			++$clause_count;

			if ( $clause_count > (int) $limits['max_tax_clauses'] ) {
				/* translators: %d: maximum number of clauses. */
				return self::invalid_filters( sprintf( __( 'tax_query accepts at most %d clauses.', 'wpvdb' ), (int) $limits['max_tax_clauses'] ) );
			}

			$allowed_keys = array( 'taxonomy', 'terms', 'field', 'operator', 'include_children' );
			if ( array_diff( array_keys( $node ), $allowed_keys ) ) {
				return self::invalid_filters( __( 'tax_query clauses accept only taxonomy, terms, field, operator and include_children.', 'wpvdb' ) );
			}

			$taxonomy = is_string( $node['taxonomy'] ) ? $node['taxonomy'] : '';
			$viewable = '' !== $taxonomy && taxonomy_exists( $taxonomy ) && is_taxonomy_viewable( $taxonomy );

			/**
			 * Filters whether a taxonomy may be used in search filters from a request.
			 *
			 * @param bool   $viewable Whether the taxonomy exists and is publicly viewable.
			 * @param string $taxonomy Taxonomy name.
			 */
			if ( ! apply_filters( 'wpvdb_search_filter_taxonomy_allowed', $viewable, $taxonomy ) ) {
				return self::invalid_filters( __( 'tax_query uses a taxonomy that is not available.', 'wpvdb' ) );
			}

			// Core splits a string of IDs on commas and spaces, so count it the same way.
			$terms = array();
			if ( isset( $node['terms'] ) ) {
				$terms = is_array( $node['terms'] ) ? $node['terms'] : preg_split( '/[\s,]+/', (string) $node['terms'], -1, PREG_SPLIT_NO_EMPTY );
			}
			if ( count( $terms ) > (int) $limits['max_tax_terms'] ) {
				/* translators: %d: maximum number of terms. */
				return self::invalid_filters( sprintf( __( 'tax_query clauses accept at most %d terms.', 'wpvdb' ), (int) $limits['max_tax_terms'] ) );
			}

			foreach ( $terms as $term ) {
				if ( ! is_scalar( $term ) ) {
					return self::invalid_filters( __( 'tax_query terms must be scalar values.', 'wpvdb' ) );
				}
			}

			// term_taxonomy_id is not accepted: core uses those IDs without
			// checking which taxonomy they belong to, which would get around the
			// viewable-taxonomy check above.
			if ( isset( $node['field'] ) && ! in_array( $node['field'], array( 'term_id', 'name', 'slug' ), true ) ) {
				return self::invalid_filters( __( 'tax_query field must be term_id, name or slug.', 'wpvdb' ) );
			}

			if ( isset( $node['operator'] ) && ! in_array( strtoupper( (string) $node['operator'] ), array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' ), true ) ) {
				return self::invalid_filters( __( 'tax_query operator must be IN, NOT IN, AND, EXISTS or NOT EXISTS.', 'wpvdb' ) );
			}

			return true;
		}

		return self::validate_group( $node, $depth, $clause_count, $limits, 'validate_tax_node', 'tax_query' );
	}

	/**
	 * Validate one level of a date_query (a clause or a group of clauses).
	 *
	 * @param array $node         Clause or group.
	 * @param int   $depth        Nesting depth of this node, 1 for the top level.
	 * @param int   $clause_count Running count of clauses, updated in place.
	 * @param array $limits       Limits from validate_request_filters().
	 * @return true|\WP_Error
	 */
	private static function validate_date_node( array $node, $depth, &$clause_count, array $limits ) {
		$clause_keys = array( 'after', 'before', 'year', 'month', 'monthnum', 'week', 'w', 'day', 'dayofyear', 'dayofweek', 'dayofweek_iso', 'hour', 'minute', 'second', 'compare', 'inclusive' );

		if ( array_intersect( array_keys( $node ), array_merge( $clause_keys, array( 'column' ) ) ) ) {
			++$clause_count;

			if ( $clause_count > (int) $limits['max_date_clauses'] ) {
				/* translators: %d: maximum number of clauses. */
				return self::invalid_filters( sprintf( __( 'date_query accepts at most %d clauses.', 'wpvdb' ), (int) $limits['max_date_clauses'] ) );
			}

			if ( array_diff( array_keys( $node ), $clause_keys ) ) {
				return self::invalid_filters( __( 'date_query clauses accept only date parts, after, before, compare and inclusive.', 'wpvdb' ) );
			}

			foreach ( $node as $part => $value ) {
				$is_bound = in_array( $part, array( 'after', 'before' ), true );
				$valid    = is_scalar( $value ) || ( $is_bound && is_array( $value ) && count( $value ) <= 6 && count( array_filter( $value, 'is_scalar' ) ) === count( $value ) );

				if ( ! $valid ) {
					return self::invalid_filters( __( 'date_query values must be scalars, or date parts for after and before.', 'wpvdb' ) );
				}
			}

			return true;
		}

		return self::validate_group( $node, $depth, $clause_count, $limits, 'validate_date_node', 'date_query' );
	}

	/**
	 * Validate a group of clauses: a relation plus numerically indexed children.
	 *
	 * @param array  $node         Group.
	 * @param int    $depth        Nesting depth of this group.
	 * @param int    $clause_count Running count of clauses, updated in place.
	 * @param array  $limits       Limits from validate_request_filters().
	 * @param string $validator    Method that validates each child.
	 * @param string $name         Filter name for messages.
	 * @return true|\WP_Error
	 */
	private static function validate_group( array $node, $depth, &$clause_count, array $limits, $validator, $name ) {
		if ( $depth > (int) $limits['max_depth'] ) {
			/* translators: 1: filter name, 2: maximum nesting depth. */
			return self::invalid_filters( sprintf( __( '%1$s accepts at most %2$d levels of nesting.', 'wpvdb' ), $name, (int) $limits['max_depth'] ) );
		}

		foreach ( $node as $key => $child ) {
			if ( 'relation' === $key ) {
				if ( ! in_array( strtoupper( (string) $child ), array( 'AND', 'OR' ), true ) ) {
					/* translators: %s: filter name. */
					return self::invalid_filters( sprintf( __( '%s relation must be AND or OR.', 'wpvdb' ), $name ) );
				}
				continue;
			}

			if ( ! is_int( $key ) || ! is_array( $child ) ) {
				/* translators: %s: filter name. */
				return self::invalid_filters( sprintf( __( '%s must be a list of clauses.', 'wpvdb' ), $name ) );
			}

			$result = self::$validator( $child, $depth + 1, $clause_count, $limits );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Build the error returned for filters that fail validation.
	 *
	 * @param string $message Reason, written by the plugin.
	 * @return \WP_Error
	 */
	private static function invalid_filters( $message ) {
		return new \WP_Error( 'wpvdb_invalid_filters', $message, array( 'status' => 400 ) );
	}

	/**
	 * Normalize a filter array into a stable shape used for SQL and cache keys.
	 *
	 * Scalars become lists, empty values are dropped, list values are sorted,
	 * and keys are sorted so equivalent filters produce an identical array.
	 *
	 * @param array $filters Raw filters.
	 * @return array
	 */
	public static function canonical_filters( array $filters ) {
		$lists = array(
			'post_type',
			'post_status',
			'doc_type',
			'author__in',
			'author__not_in',
			'post__in',
			'post__not_in',
		);

		if ( isset( $filters['author'] ) && ! isset( $filters['author__in'] ) ) {
			$filters['author__in'] = $filters['author'];
		}
		unset( $filters['author'] );

		$out = array();

		foreach ( $lists as $key ) {
			if ( ! isset( $filters[ $key ] ) ) {
				continue;
			}

			$values = array_values( array_unique( array_filter( (array) $filters[ $key ], array( __CLASS__, 'is_filled' ) ) ) );

			if ( empty( $values ) ) {
				continue;
			}

			if ( in_array( $key, array( 'author__in', 'author__not_in', 'post__in', 'post__not_in' ), true ) ) {
				$values = array_map( 'intval', $values );
			} else {
				$values = array_map( 'strval', $values );
			}

			sort( $values );
			$out[ $key ] = $values;
		}

		foreach ( array( 'date_query', 'tax_query' ) as $key ) {
			if ( empty( $filters[ $key ] ) || ! is_array( $filters[ $key ] ) ) {
				continue;
			}

			$out[ $key ] = self::sort_recursive( $filters[ $key ] );
		}

		ksort( $out );

		return $out;
	}

	/**
	 * Stable cache seed for a filter set. Returns '' when no filter applies.
	 *
	 * @param array $filters Raw or canonical filters.
	 * @return string
	 */
	public static function filters_cache_seed( array $filters ) {
		$canonical = self::canonical_filters( $filters );

		if ( empty( $canonical ) ) {
			return '';
		}

		$encoded = wp_json_encode( $canonical );

		return hash( 'sha256', false !== $encoded ? $encoded : http_build_query( $canonical ) );
	}

	/**
	 * Whether a filter value is worth keeping.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	private static function is_filled( $value ) {
		return null !== $value && '' !== $value;
	}

	/**
	 * Recursively sort keys so equivalent nested filters compare equal.
	 *
	 * @param array $value Nested filter array.
	 * @return array
	 */
	private static function sort_recursive( array $value ) {
		$is_scalar_list = true;

		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ]    = self::sort_recursive( $v );
				$is_scalar_list = false;
				continue;
			}

			if ( ! is_int( $k ) ) {
				$is_scalar_list = false;
			}
		}

		if ( $is_scalar_list && ! empty( $value ) ) {
			// A list of scalars (notably tax_query `terms`) means the same set
			// whatever the order, so sort it to keep the cache seed stable.
			sort( $value );

			return $value;
		}

		ksort( $value );

		return $value;
	}

	/**
	 * Build a placeholder list for an IN clause.
	 *
	 * @param array  $values Bound values.
	 * @param string $type   Placeholder token.
	 * @return string
	 */
	private static function placeholders( array $values, $type ) {
		return implode( ', ', array_fill( 0, count( $values ), $type ) );
	}

	/**
	 * Prepare a core-generated SQL fragment for use inside prepare().
	 *
	 * Core returns fragments already prefixed with AND and already escaped, so
	 * literal percent signs must survive the surrounding prepare() call.
	 *
	 * @param string $sql Fragment from WP_Tax_Query or WP_Date_Query.
	 * @return string
	 */
	private static function sql_fragment( $sql ) {
		$sql = trim( (string) $sql );
		$sql = preg_replace( '/^AND\s+/i', '', $sql );
		$sql = trim( (string) $sql );

		if ( '' === $sql ) {
			return '';
		}

		return str_replace( '%', '%%', $sql );
	}

	/**
	 * Run the search using native vector SQL.
	 *
	 * @param array $embedding Query vector.
	 * @param int   $fetch     Rows to read.
	 * @param array $args      Normalized search arguments.
	 * @return array|\WP_Error
	 */
	private static function run_native( array $embedding, $fetch, array $args ) {
		global $wpdb;

		$embedding_json = wp_json_encode( $embedding );
		if ( false === $embedding_json ) {
			return new \WP_Error(
				'wpvdb_search_encoding_error',
				__( 'Failed to encode the query vector.', 'wpvdb' ),
				array( 'status' => 500 )
			);
		}

		$vector_sql = self::db()->get_vector_from_string_function( $embedding_json );
		$distance   = self::db()->get_vector_distance_function( 'e.embedding', $vector_sql, 'cosine' );

		// The distance fragment is interpolated into a prepare() format string,
		// so any literal percent inside the serialized vector must be escaped.
		$distance_format = str_replace( '%', '%%', $distance );

		$clauses = self::build_clauses( $args );
		$params  = $clauses['params'];

		if ( null !== $args['distance_threshold'] ) {
			$clauses['where'][] = $distance_format . ' < %f';
			$params[]           = (float) $args['distance_threshold'];
		}

		$columns  = self::column_list( 'e.' );
		$table    = self::table();
		$where    = implode( ' AND ', $clauses['where'] );
		$params[] = (int) $fetch;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT {$columns}, {$distance_format} AS distance
			FROM {$table} e{$clauses['join']}
			WHERE {$where}
			GROUP BY e.id
			ORDER BY distance
			LIMIT %d",
			$params
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		Logger::debug( 'Running native vector search', array( 'fetch' => $fetch ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( $wpdb->last_error ) {
			Logger::error(
				'Vector search database error',
				array(
					'error' => $wpdb->last_error,
					'sql'   => substr( $sql, 0, 200 ),
				)
			);

			return new \WP_Error( 'wpvdb_search_db_error', $wpdb->last_error, array( 'status' => 500 ) );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Score candidates in PHP for databases without native vector support.
	 *
	 * Reads in batches and trims the working set so a large corpus does not
	 * have to be held in memory at once.
	 *
	 * @param array $embedding Query vector.
	 * @param int   $fetch     Rows to return.
	 * @param array $args      Normalized search arguments.
	 * @param array $plan      Plan array, updated by reference with scan counters.
	 * @return array|\WP_Error
	 */
	private static function run_php_fallback( array $embedding, $fetch, array $args, array &$plan ) {
		global $wpdb;

		Logger::warning( 'Using PHP fallback for similarity search - performance may be slower' );

		$fallback_start = microtime( true );
		$clauses        = self::build_clauses( $args );
		$columns        = self::column_list( 'e.' );
		$table          = self::table();
		$where          = implode( ' AND ', $clauses['where'] );
		$distances      = array();
		$scanned        = 0;
		$offset         = 0;

		while ( true ) {
			$params   = $clauses['params'];
			$params[] = self::FALLBACK_PAGE_SIZE;
			$params[] = $offset;

			// Placeholder count is dynamic because build_clauses() is filterable.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$sql = $wpdb->prepare(
				"SELECT {$columns}, e.embedding
				FROM {$table} e{$clauses['join']}
				WHERE {$where}
				GROUP BY e.id
				LIMIT %d OFFSET %d",
				$params
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$batch = $wpdb->get_results( $sql, ARRAY_A );

			if ( $wpdb->last_error ) {
				Logger::error(
					'PHP fallback database error',
					array(
						'error'  => $wpdb->last_error,
						'offset' => $offset,
					)
				);

				return new \WP_Error( 'wpvdb_search_db_error', $wpdb->last_error, array( 'status' => 500 ) );
			}

			if ( empty( $batch ) ) {
				break;
			}

			foreach ( $batch as $row ) {
				$stored = json_decode( $row['embedding'], true );
				if ( ! is_array( $stored ) ) {
					continue;
				}

				unset( $row['embedding'] );
				$row['distance'] = REST::cosine_distance( $embedding, $stored );
				++$scanned;

				if ( null !== $args['distance_threshold'] && $row['distance'] >= (float) $args['distance_threshold'] ) {
					continue;
				}

				$distances[] = $row;

				if ( count( $distances ) > ( $fetch * 10 ) ) {
					$distances = self::sort_by_distance( $distances );
					$distances = array_slice( $distances, 0, $fetch * 2 );
				}
			}

			$offset += self::FALLBACK_PAGE_SIZE;

			if ( $scanned > self::FALLBACK_MAX_ROWS ) {
				Logger::warning( 'Fallback processing limit reached', array( 'processed' => $scanned ) );
				break;
			}
		}

		$plan['rows_scanned'] = $scanned;
		$results              = array_slice( self::sort_by_distance( $distances ), 0, $fetch );

		Logger::log_performance(
			'php_fallback_similarity_search',
			microtime( true ) - $fallback_start,
			array(
				'total_processed'  => $scanned,
				'results_returned' => count( $results ),
			)
		);

		return $results;
	}

	/**
	 * Turn the query text into a vector using the resolved provider credentials.
	 *
	 * @param array $args Normalized search arguments.
	 * @return array|\WP_Error
	 */
	private static function resolve_embedding( array $args ) {
		$provider = $args['provider'] ? $args['provider'] : Settings::get_active_provider();
		$api_base = $args['api_base'] ? $args['api_base'] : Settings::get_api_base_for_provider( $provider );
		$api_key  = $args['api_key'] ? $args['api_key'] : Settings::get_api_key_for_provider( $provider );

		if ( empty( $api_key ) ) {
			return new \WP_Error(
				'wpvdb_search_missing_api_key',
				__( 'API key not configured for the selected provider.', 'wpvdb' ),
				array( 'status' => 400 )
			);
		}

		if ( empty( $api_base ) ) {
			return new \WP_Error(
				'wpvdb_search_missing_api_base',
				__( 'API base URL not configured for the selected provider.', 'wpvdb' ),
				array( 'status' => 400 )
			);
		}

		return Core::get_embedding( $args['text'], $args['model'], $api_base, $api_key );
	}

	/**
	 * Count stored rows for a model.
	 *
	 * @param string $model Model name.
	 * @return int
	 */
	private static function count_rows( $model ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE model = %s", $model ) );
	}

	/**
	 * Sort rows by ascending distance.
	 *
	 * @param array $rows Rows carrying a `distance` key.
	 * @return array
	 */
	private static function sort_by_distance( array $rows ) {
		usort(
			$rows,
			function ( $a, $b ) {
				return $a['distance'] <=> $b['distance'];
			}
		);

		return $rows;
	}

	/**
	 * Comma-separated result column list.
	 *
	 * @param string $prefix Column prefix, e.g. "e.".
	 * @return string
	 */
	private static function column_list( $prefix = '' ) {
		return $prefix . implode( ', ' . $prefix, self::RESULT_COLUMNS );
	}

	/**
	 * Fully qualified embeddings table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;

		return $wpdb->prefix . 'wpvdb_embeddings';
	}
}
