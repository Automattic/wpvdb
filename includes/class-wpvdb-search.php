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

		if ( ! empty( $filters['tax_query'] ) ) {
			// One correlated subquery per clause. Clauses are never joined to
			// each other or onto the embeddings table, so the cost grows with
			// the number of clauses instead of multiplying across them.
			$fragment = self::tax_filter_sql( $filters['tax_query'] );

			if ( '' !== $fragment ) {
				$clauses['where'][] = $fragment;
			}
		}

		return apply_filters( 'wpvdb_search_clauses', $clauses, $args );
	}

	/**
	 * Operators accepted in taxonomy filter clauses.
	 */
	const TAX_OPERATORS = array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' );

	/**
	 * Keys that mark an array as a taxonomy clause rather than a group of clauses.
	 */
	const TAX_CLAUSE_KEYS = array( 'taxonomy', 'terms', 'field', 'operator', 'include_children' );

	/**
	 * Keys accepted in a date filter clause.
	 */
	const DATE_CLAUSE_KEYS = array( 'after', 'before', 'year', 'month', 'monthnum', 'week', 'w', 'day', 'dayofyear', 'dayofweek', 'dayofweek_iso', 'hour', 'minute', 'second', 'compare', 'inclusive' );

	/**
	 * Validate filters that come from an untrusted caller, such as a REST request.
	 *
	 * Filters become SQL, so request input is held to a fixed schema with small
	 * limits before any query runs: known keys only, bounded lists, a bounded
	 * number and nesting of taxonomy and date clauses, a fixed set of keys and
	 * value types per clause, and only taxonomies that are publicly viewable.
	 * The returned filters are rebuilt from the accepted keys and values, so
	 * what gets compiled to SQL is exactly what was validated. Limits can be
	 * changed with the `wpvdb_search_filter_limits` filter.
	 *
	 * @param mixed $filters Raw filters from the request.
	 * @return array|\WP_Error Clean filters, or a 400 error.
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
				'max_list_items'         => 100,
				'max_tax_clauses'        => 5,
				'max_tax_terms'          => 20,
				'max_tax_resolved_terms' => 500,
				'max_date_clauses'       => 4,
				'max_depth'              => 2,
			)
		);

		$list_keys = array( 'post_type', 'post_status', 'doc_type', 'author', 'author__in', 'author__not_in', 'post__in', 'post__not_in' );
		$clean     = array();

		foreach ( $filters as $key => $value ) {
			if ( in_array( $key, $list_keys, true ) ) {
				$values = is_array( $value ) ? array_values( $value ) : array( $value );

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

				$clean[ $key ] = $values;
				continue;
			}

			if ( 'tax_query' === $key || 'date_query' === $key ) {
				if ( array() === $value ) {
					continue;
				}

				$clause_count = 0;
				$node         = 'tax_query' === $key
					? self::clean_tax_group( $value, 1, $clause_count, $limits )
					: self::clean_date_node( $value, 1, $clause_count, $limits );

				if ( is_wp_error( $node ) ) {
					return $node;
				}

				$clean[ $key ] = $node;
				continue;
			}

			/* translators: %s: filter name. */
			return self::invalid_filters( sprintf( __( 'Unknown filter: %s.', 'wpvdb' ), sanitize_key( (string) $key ) ) );
		}

		// Child terms are added when a clause is compiled, so the expanded lists
		// are bounded too. This needs term lookups, so it runs last, once the
		// whole request has passed the checks above.
		if ( isset( $clean['tax_query'] ) ) {
			$checked = self::check_tax_resolved_terms( $clean['tax_query'], (int) $limits['max_tax_resolved_terms'] );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		return $clean;
	}

	/**
	 * Validate and rebuild a group of taxonomy clauses.
	 *
	 * A group is a list of clauses and nested groups plus an optional
	 * `relation`. Anything else, including clause keys on the group itself, is
	 * rejected, so a payload can't be read as one thing here and another when
	 * it is compiled.
	 *
	 * @param mixed $group        Raw group.
	 * @param int   $depth        Nesting depth of this group, 1 for the top level.
	 * @param int   $clause_count Running count of clauses, updated in place.
	 * @param array $limits       Limits from validate_request_filters().
	 * @return array|\WP_Error Clean group.
	 */
	private static function clean_tax_group( $group, $depth, &$clause_count, array $limits ) {
		if ( ! is_array( $group ) ) {
			return self::invalid_filters( __( 'tax_query must be a list of clauses.', 'wpvdb' ) );
		}

		if ( $depth > (int) $limits['max_depth'] ) {
			/* translators: %d: maximum nesting depth. */
			return self::invalid_filters( sprintf( __( 'tax_query accepts at most %d levels of nesting.', 'wpvdb' ), (int) $limits['max_depth'] ) );
		}

		// The relation is always set, so a request that spells out the default
		// and one that leaves it out rebuild to the same filters.
		$clean    = array( 'relation' => 'AND' );
		$children = 0;

		foreach ( $group as $key => $child ) {
			if ( 'relation' === $key ) {
				if ( ! is_string( $child ) || ! in_array( strtoupper( $child ), array( 'AND', 'OR' ), true ) ) {
					return self::invalid_filters( __( 'tax_query relation must be AND or OR.', 'wpvdb' ) );
				}

				$clean['relation'] = strtoupper( $child );
				continue;
			}

			if ( ! is_int( $key ) || ! is_array( $child ) ) {
				return self::invalid_filters( __( 'tax_query must be a list of clauses.', 'wpvdb' ) );
			}

			$node = array_key_exists( 'taxonomy', $child )
				? self::clean_tax_clause( $child, $clause_count, $limits )
				: self::clean_tax_group( $child, $depth + 1, $clause_count, $limits );

			if ( is_wp_error( $node ) ) {
				return $node;
			}

			$clean[] = $node;
			++$children;
		}

		if ( 0 === $children ) {
			return self::invalid_filters( __( 'tax_query groups must contain at least one clause.', 'wpvdb' ) );
		}

		return $clean;
	}

	/**
	 * Validate and rebuild one taxonomy clause.
	 *
	 * @param array $clause       Raw clause.
	 * @param int   $clause_count Running count of clauses, updated in place.
	 * @param array $limits       Limits from validate_request_filters().
	 * @return array|\WP_Error Clean clause with every key set.
	 */
	private static function clean_tax_clause( array $clause, &$clause_count, array $limits ) {
		++$clause_count;

		if ( $clause_count > (int) $limits['max_tax_clauses'] ) {
			/* translators: %d: maximum number of clauses. */
			return self::invalid_filters( sprintf( __( 'tax_query accepts at most %d clauses.', 'wpvdb' ), (int) $limits['max_tax_clauses'] ) );
		}

		if ( array_diff( array_keys( $clause ), self::TAX_CLAUSE_KEYS ) ) {
			return self::invalid_filters( __( 'tax_query clauses accept only taxonomy, terms, field, operator and include_children.', 'wpvdb' ) );
		}

		$taxonomy = is_string( $clause['taxonomy'] ) ? $clause['taxonomy'] : '';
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

		$operator = isset( $clause['operator'] ) ? $clause['operator'] : 'IN';
		if ( ! is_string( $operator ) || ! in_array( strtoupper( $operator ), self::TAX_OPERATORS, true ) ) {
			return self::invalid_filters( __( 'tax_query operator must be IN, NOT IN, AND, EXISTS or NOT EXISTS.', 'wpvdb' ) );
		}

		// term_taxonomy_id is not accepted: those IDs are used without checking
		// which taxonomy they belong to.
		$field = isset( $clause['field'] ) ? $clause['field'] : 'term_id';
		if ( ! in_array( $field, array( 'term_id', 'name', 'slug' ), true ) ) {
			return self::invalid_filters( __( 'tax_query field must be term_id, name or slug.', 'wpvdb' ) );
		}

		$terms = array();
		if ( isset( $clause['terms'] ) ) {
			$terms = is_array( $clause['terms'] ) ? $clause['terms'] : array( $clause['terms'] );

			foreach ( $terms as $key => $term ) {
				if ( ! is_int( $key ) || ! is_scalar( $term ) ) {
					return self::invalid_filters( __( 'tax_query terms must be a scalar or a list of scalars.', 'wpvdb' ) );
				}
			}

			if ( count( $terms ) > (int) $limits['max_tax_terms'] ) {
				/* translators: %d: maximum number of terms. */
				return self::invalid_filters( sprintf( __( 'tax_query clauses accept at most %d terms.', 'wpvdb' ), (int) $limits['max_tax_terms'] ) );
			}
		}

		$include_children = true;
		if ( array_key_exists( 'include_children', $clause ) ) {
			if ( ! is_scalar( $clause['include_children'] ) ) {
				return self::invalid_filters( __( 'tax_query include_children must be true or false.', 'wpvdb' ) );
			}

			$include_children = ! in_array( $clause['include_children'], array( false, 0, '0', '', 'false' ), true );
		}

		// Terms are stored the way they are compiled (IDs as integers, names and
		// slugs as strings, no repeats), so equivalent requests rebuild to the
		// same filters and share a cache entry.
		$terms = 'term_id' === $field ? wp_parse_id_list( $terms ) : array_unique( array_map( 'strval', $terms ) );

		return array(
			'taxonomy'         => $taxonomy,
			'field'            => $field,
			'terms'            => array_values( $terms ),
			'operator'         => strtoupper( $operator ),
			'include_children' => $include_children,
		);
	}

	/**
	 * Check how many terms the clauses of a validated group expand to.
	 *
	 * Only clauses that pull in child terms, or look terms up by name (several
	 * terms can share one), can grow past what the request listed. Other
	 * clauses are resolved only when the list itself is over the limit.
	 *
	 * @param array $group Clean group from clean_tax_group().
	 * @param int   $limit Most terms a clause may expand to.
	 * @return true|\WP_Error
	 */
	private static function check_tax_resolved_terms( array $group, $limit ) {
		foreach ( $group as $key => $child ) {
			if ( ! is_int( $key ) ) {
				continue;
			}

			if ( ! array_key_exists( 'taxonomy', $child ) ) {
				$checked = self::check_tax_resolved_terms( $child, $limit );

				if ( is_wp_error( $checked ) ) {
					return $checked;
				}

				continue;
			}

			$uses_terms = ! in_array( $child['operator'], array( 'EXISTS', 'NOT EXISTS' ), true ) && ! empty( $child['terms'] );
			$can_grow   = 'name' === $child['field'] || ( $child['include_children'] && is_taxonomy_hierarchical( $child['taxonomy'] ) );

			if ( ! $uses_terms || ( ! $can_grow && count( $child['terms'] ) <= $limit ) ) {
				continue;
			}

			$resolved = self::resolve_tax_term_ids( $child, $limit );
			$too_many = is_wp_error( $resolved )
				? 'wpvdb_too_many_terms' === $resolved->get_error_code()
				: count( $resolved ) > $limit;

			if ( $too_many ) {
				return self::invalid_filters( __( 'tax_query matches too many terms. Use fewer terms or set include_children to false.', 'wpvdb' ) );
			}
		}

		return true;
	}

	/**
	 * Validate and rebuild one level of a date_query (a clause or a group of clauses).
	 *
	 * @param mixed $node         Clause or group.
	 * @param int   $depth        Nesting depth of this node, 1 for the top level.
	 * @param int   $clause_count Running count of clauses, updated in place.
	 * @param array $limits       Limits from validate_request_filters().
	 * @return array|\WP_Error Clean node.
	 */
	private static function clean_date_node( $node, $depth, &$clause_count, array $limits ) {
		if ( ! is_array( $node ) ) {
			return self::invalid_filters( __( 'date_query must be a list of clauses.', 'wpvdb' ) );
		}

		if ( array_intersect( array_keys( $node ), array_merge( self::DATE_CLAUSE_KEYS, array( 'column' ) ) ) ) {
			++$clause_count;

			if ( $clause_count > (int) $limits['max_date_clauses'] ) {
				/* translators: %d: maximum number of clauses. */
				return self::invalid_filters( sprintf( __( 'date_query accepts at most %d clauses.', 'wpvdb' ), (int) $limits['max_date_clauses'] ) );
			}

			if ( array_diff( array_keys( $node ), self::DATE_CLAUSE_KEYS ) ) {
				return self::invalid_filters( __( 'date_query clauses accept only date parts, after, before, compare and inclusive.', 'wpvdb' ) );
			}

			$clean = array();
			$lists = array();

			foreach ( $node as $part => $value ) {
				if ( is_scalar( $value ) ) {
					$clean[ $part ] = $value;
					continue;
				}

				if ( ! is_array( $value ) || in_array( $part, array( 'compare', 'inclusive' ), true ) || count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) {
					return self::invalid_filters( __( 'date_query values must be scalars, lists of scalars for date parts, or date parts for after and before.', 'wpvdb' ) );
				}

				if ( in_array( $part, array( 'after', 'before' ), true ) ) {
					$parts = array_intersect_key( $value, array_flip( array( 'year', 'month', 'day', 'hour', 'minute', 'second' ) ) );

					if ( count( $parts ) !== count( $value ) ) {
						return self::invalid_filters( __( 'date_query values must be scalars, lists of scalars for date parts, or date parts for after and before.', 'wpvdb' ) );
					}

					$clean[ $part ] = $parts;
					continue;
				}

				// A date part takes a list of values for the IN and BETWEEN comparisons.
				if ( array() === $value || count( array_filter( array_keys( $value ), 'is_int' ) ) !== count( $value ) ) {
					return self::invalid_filters( __( 'date_query values must be scalars, lists of scalars for date parts, or date parts for after and before.', 'wpvdb' ) );
				}

				if ( count( $value ) > (int) $limits['max_list_items'] ) {
					/* translators: %d: maximum number of values. */
					return self::invalid_filters( sprintf( __( 'date_query date parts accept at most %d values.', 'wpvdb' ), (int) $limits['max_list_items'] ) );
				}

				$clean[ $part ] = array_values( $value );
				$lists[]        = $part;
			}

			$compare = isset( $clean['compare'] ) && is_string( $clean['compare'] ) ? strtoupper( $clean['compare'] ) : '';

			if ( in_array( $compare, array( 'BETWEEN', 'NOT BETWEEN' ), true ) ) {
				foreach ( $lists as $part ) {
					if ( 2 !== count( $clean[ $part ] ) ) {
						return self::invalid_filters( __( 'date_query BETWEEN comparisons take exactly two values.', 'wpvdb' ) );
					}
				}
			}

			return $clean;
		}

		if ( $depth > (int) $limits['max_depth'] ) {
			/* translators: %d: maximum nesting depth. */
			return self::invalid_filters( sprintf( __( 'date_query accepts at most %d levels of nesting.', 'wpvdb' ), (int) $limits['max_depth'] ) );
		}

		$clean    = array( 'relation' => 'AND' );
		$children = 0;

		foreach ( $node as $key => $child ) {
			if ( 'relation' === $key ) {
				if ( ! is_string( $child ) || ! in_array( strtoupper( $child ), array( 'AND', 'OR' ), true ) ) {
					return self::invalid_filters( __( 'date_query relation must be AND or OR.', 'wpvdb' ) );
				}

				$clean['relation'] = strtoupper( $child );
				continue;
			}

			if ( ! is_int( $key ) || ! is_array( $child ) ) {
				return self::invalid_filters( __( 'date_query must be a list of clauses.', 'wpvdb' ) );
			}

			$child_node = self::clean_date_node( $child, $depth + 1, $clause_count, $limits );
			if ( is_wp_error( $child_node ) ) {
				return $child_node;
			}

			$clean[] = $child_node;
			++$children;
		}

		if ( 0 === $children ) {
			return self::invalid_filters( __( 'date_query groups must contain at least one clause.', 'wpvdb' ) );
		}

		return $clean;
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
	 * Compile a taxonomy filter into a WHERE fragment on the embeddings alias `e`.
	 *
	 * Core's WP_Tax_Query joins term_relationships once per clause, which
	 * multiplies rows across AND-ed clauses even inside a subquery. Each clause
	 * is compiled here to its own correlated subquery on `e.doc_id` instead.
	 *
	 * @param array $tax_query Group of clauses, or a single clause.
	 * @return string SQL fragment safe to pass through prepare(), or '' when nothing applies.
	 */
	private static function tax_filter_sql( array $tax_query ) {
		if ( self::is_tax_clause( $tax_query ) ) {
			$tax_query = array( $tax_query );
		}

		return self::tax_group_sql( $tax_query, 1 );
	}

	/**
	 * Whether an array is a taxonomy clause rather than a group of clauses.
	 *
	 * @param mixed $node Candidate node.
	 * @return bool
	 */
	private static function is_tax_clause( $node ) {
		return is_array( $node ) && (bool) array_intersect_key( $node, array_flip( self::TAX_CLAUSE_KEYS ) );
	}

	/**
	 * Compile a group of taxonomy clauses.
	 *
	 * @param array $group Group of clauses and nested groups.
	 * @param int   $depth Nesting depth, to stop runaway recursion from code callers.
	 * @return string
	 */
	private static function tax_group_sql( array $group, $depth ) {
		if ( $depth > 10 ) {
			// Match nothing instead of silently dropping the condition.
			return '0 = 1';
		}

		$relation = ( isset( $group['relation'] ) && is_string( $group['relation'] ) && 'OR' === strtoupper( $group['relation'] ) ) ? 'OR' : 'AND';
		$parts    = array();

		foreach ( $group as $key => $child ) {
			if ( 'relation' === $key || ! is_array( $child ) ) {
				continue;
			}

			if ( array() === $child ) {
				// Core reads an empty clause as one that matches nothing.
				$sql = '0 = 1';
			} else {
				$sql = self::is_tax_clause( $child ) ? self::tax_clause_sql( $child ) : self::tax_group_sql( $child, $depth + 1 );
			}

			if ( '' !== $sql ) {
				$parts[] = $sql;
			}
		}

		return empty( $parts ) ? '' : '( ' . implode( " {$relation} ", $parts ) . ' )';
	}

	/**
	 * Compile one taxonomy clause to a correlated subquery on `e.doc_id`.
	 *
	 * The subquery is a scalar one that stops at the first matching row, or a
	 * count for operator AND. MariaDB runs those once per row. It rewrites
	 * EXISTS and IN subqueries into joins, which brings the row multiplication
	 * back.
	 *
	 * Mirrors the outcomes of WP_Tax_Query: an unknown taxonomy or missing
	 * terms for IN match nothing, and NOT IN or AND without terms add no
	 * condition.
	 *
	 * @param array $clause Taxonomy clause.
	 * @return string
	 */
	private static function tax_clause_sql( array $clause ) {
		global $wpdb;

		$operator = isset( $clause['operator'] ) && is_string( $clause['operator'] ) ? strtoupper( $clause['operator'] ) : 'IN';
		$operator = in_array( $operator, self::TAX_OPERATORS, true ) ? $operator : 'IN';
		$taxonomy = isset( $clause['taxonomy'] ) && is_string( $clause['taxonomy'] ) ? $clause['taxonomy'] : '';

		if ( 'EXISTS' === $operator || 'NOT EXISTS' === $operator ) {
			if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
				return '0 = 1';
			}

			$first = $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names cannot be placeholders.
				"( SELECT 1 FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tr.object_id = e.doc_id LIMIT 1 )",
				$taxonomy
			);

			return self::sql_fragment( $first ) . ( 'EXISTS' === $operator ? ' IS NOT NULL' : ' IS NULL' );
		}

		$term_ids = self::resolve_tax_term_ids( $clause );

		if ( is_wp_error( $term_ids ) ) {
			return '0 = 1';
		}

		if ( empty( $term_ids ) ) {
			return 'IN' === $operator ? '0 = 1' : '';
		}

		$matches = "FROM {$wpdb->term_relationships} WHERE object_id = e.doc_id AND term_taxonomy_id IN (" . implode( ',', $term_ids ) . ')';

		if ( 'AND' === $operator ) {
			return "( SELECT COUNT(1) {$matches} ) = " . count( $term_ids );
		}

		return "( SELECT 1 {$matches} LIMIT 1 )" . ( 'NOT IN' === $operator ? ' IS NULL' : ' IS NOT NULL' );
	}

	/**
	 * Resolve a taxonomy clause to term_taxonomy_ids, including child terms.
	 *
	 * Follows WP_Tax_Query: terms are looked up within the clause's taxonomy,
	 * and hierarchical taxonomies include descendants unless the clause says
	 * otherwise.
	 *
	 * @param array $clause Taxonomy clause.
	 * @param int   $limit  Optional. Stop with a `wpvdb_too_many_terms` error once child terms take the list past this many. 0 for no limit.
	 * @return int[]|\WP_Error Term taxonomy IDs, or an error when the clause can't match anything.
	 */
	private static function resolve_tax_term_ids( array $clause, $limit = 0 ) {
		$taxonomy = isset( $clause['taxonomy'] ) && is_string( $clause['taxonomy'] ) ? $clause['taxonomy'] : '';

		// Like core, take term_taxonomy_ids without a taxonomy: those IDs
		// already say which taxonomy they belong to. Only filters built in PHP
		// can look like this, because request validation requires a taxonomy
		// and refuses this field.
		if ( '' === $taxonomy && isset( $clause['field'] ) && 'term_taxonomy_id' === $clause['field'] ) {
			$terms = array_filter( isset( $clause['terms'] ) ? (array) $clause['terms'] : array(), 'is_scalar' );

			return array_values( array_filter( wp_parse_id_list( $terms ) ) );
		}

		if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) || ! class_exists( '\WP_Tax_Query' ) ) {
			return new \WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
		}

		$field    = isset( $clause['field'] ) && in_array( $clause['field'], array( 'term_id', 'name', 'slug', 'term_taxonomy_id' ), true ) ? $clause['field'] : 'term_id';
		$operator = isset( $clause['operator'] ) && is_string( $clause['operator'] ) ? strtoupper( $clause['operator'] ) : 'IN';
		$terms    = array_filter( isset( $clause['terms'] ) ? (array) $clause['terms'] : array(), 'is_scalar' );
		$terms    = ( 'slug' === $field || 'name' === $field ) ? array_values( array_unique( array_map( 'strval', $terms ) ) ) : wp_parse_id_list( $terms );

		if ( empty( $terms ) ) {
			return array();
		}

		$query = array(
			'taxonomy' => $taxonomy,
			'terms'    => $terms,
			'field'    => $field,
			'operator' => $operator,
		);

		$tax_query        = new \WP_Tax_Query( array() );
		$include_children = ! array_key_exists( 'include_children', $clause ) || $clause['include_children'];

		if ( $include_children && is_taxonomy_hierarchical( $taxonomy ) ) {
			$tax_query->transform_query( $query, 'term_id' );

			if ( is_wp_error( $query ) ) {
				return $query;
			}

			$with_children = array();
			foreach ( (array) $query['terms'] as $term ) {
				$with_children   = array_merge( $with_children, (array) get_term_children( $term, $taxonomy ) );
				$with_children[] = $term;

				// Checked before the lookup below loads every one of these terms.
				if ( $limit > 0 && count( array_unique( $with_children ) ) > $limit ) {
					return new \WP_Error( 'wpvdb_too_many_terms', 'Too many terms.' );
				}
			}
			$query['terms'] = $with_children;
		}

		$tax_query->transform_query( $query, 'term_taxonomy_id' );

		if ( is_wp_error( $query ) ) {
			return $query;
		}

		return array_values( array_unique( array_map( 'intval', (array) $query['terms'] ) ) );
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
