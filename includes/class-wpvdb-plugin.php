<?php
/**
 * Main plugin class
 *
 * @package WPVDB
 */

namespace WPVDB;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class that handles initialization and serves as the entry point
 */
class Plugin {
	/**
	 * Hook of the recurring queue-runner actions older versions scheduled.
	 */
	const LEGACY_RUNNER_HOOK = 'action_scheduler_run_queue';

	/**
	 * Action Scheduler group those actions were scheduled in.
	 */
	const LEGACY_RUNNER_GROUP = 'action-scheduler';

	/**
	 * Option that tracks the legacy queue-runner cleanup: the time of the
	 * first clean check, then 'done' once a later check confirms it.
	 */
	const LEGACY_RUNNER_CLEANED_OPTION = 'wpvdb_legacy_queue_runner_cleaned';

	/**
	 * Seconds a clean result has to hold before the cleanup stops for good.
	 *
	 * A runner that is finishing an action can schedule its next occurrence
	 * just after a check found nothing, so a single clean check isn't proof.
	 */
	const LEGACY_RUNNER_CONFIRM_DELAY = 600;

	/**
	 * Microseconds between checks while deactivation waits for a running
	 * legacy action to finish.
	 */
	const LEGACY_RUNNER_POLL_INTERVAL = 250000;

	/**
	 * Plugin instance
	 *
	 * @var Plugin
	 */
	private static $instance = null;

	/**
	 * Database handler
	 *
	 * @var Database
	 */
	private $database;

	/**
	 * Core functionality handler
	 *
	 * @var Core
	 */
	private $core;

	/**
	 * REST API handler
	 *
	 * @var REST
	 */
	private $rest;

	/**
	 * Queue handler
	 *
	 * @var WPVDB_Queue
	 */
	private $queue;

	/**
	 * Settings handler
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Admin interface handler
	 *
	 * @var Admin
	 */
	private $admin;

	/**
	 * Get plugin instance
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor to prevent direct instantiation
	 */
	private function __construct() {
		$this->database = new Database();
		$this->core     = new Core();
		$this->rest     = new REST();
		$this->queue    = new WPVDB_Queue();
		$this->settings = new Settings();
		$this->admin    = new Admin();

		// Initialize maintenance system.
		if ( ! \wpvdb_is_playground_runtime() ) {
			Maintenance::init();
		}
	}

	/**
	 * Initialize the plugin
	 */
	public function init() {
		// Initialize settings.
		$this->settings->init();

		// Check for incompatible database at plugin init time.
		if ( is_admin() && ! wp_doing_ajax() ) {
			$this->check_database_compatibility();
		}

		// Initialize core logic.
		$this->core->init();

		// Initialize database hooks for cleanup operations.
		$this->database->init();

		// Register REST routes.
		add_action( 'rest_api_init', array( $this->rest, 'register_routes' ) );

		// Extend WP_Query.
		Query::init();

		// Initialize admin interface.
		if ( is_admin() ) {
			$this->admin->init();

			// Show admin notice if Action Scheduler is missing.
			if ( ! $this->has_action_scheduler() && ! \wpvdb_is_playground_runtime() ) {
				add_action( 'admin_notices', array( $this, 'action_scheduler_missing_notice' ) );
			}
		}

		// Hook into post saving for auto-embedding.
		if ( ! \wpvdb_is_playground_runtime() ) {
			add_action( 'wp_insert_post', array( $this->core, 'auto_embed_post' ), 10, 3 );
		}

		// Enhanced chunking filter (override default chunking).
		add_filter( 'wpvdb_chunk_text', array( $this->core, 'enhanced_chunking' ), 10, 2 );

		// Register Action Scheduler handler (if available).
		if ( $this->has_action_scheduler() && ! \wpvdb_is_playground_runtime() ) {
			add_action( 'wpvdb_process_embedding', array( WPVDB_Queue::class, 'process_item' ), 10, 1 );
			add_action( 'wpvdb_process_embedding_batch', array( WPVDB_Queue::class, 'process_batch' ), 10, 1 );
			add_action( 'wpvdb_run_queue_now', array( $this, 'run_queue_immediately' ) );
			add_action( Embedding_Enqueuer::AS_HOOK, array( Embedding_Enqueuer::class, 'process_page' ), 10, 1 );

			// Action Scheduler is initialized by then.
			add_action( 'init', array( $this, 'maybe_unschedule_legacy_queue_runner' ), 20 );
		}
	}

	/**
	 * Drain the embedding queue immediately (batch first, then singles).
	 *
	 * Registered as the 'wpvdb_run_queue_now' callback so callers that enqueue
	 * an async run_queue_now action actually get their jobs processed.
	 *
	 * @param int $limit Maximum number of items to process (0 for unlimited).
	 * @return int Number of items processed.
	 */
	public function run_queue_immediately( $limit = 0 ) {
		$processed = 0;

		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return $processed;
		}

		$batch_actions = as_get_scheduled_actions(
			array(
				'hook'     => 'wpvdb_process_embedding_batch',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			)
		);

		if ( ! empty( $batch_actions ) ) {
			$action = reset( $batch_actions );
			$args   = $action->get_args();
			as_unschedule_action( 'wpvdb_process_embedding_batch', $args, 'wpvdb' );

			$batch_results = WPVDB_Queue::process_batch( $args[0] );
			$processed    += count( array_filter( $batch_results ) );

			if ( 0 === $limit || $processed < $limit ) {
				WPVDB_Queue::maybe_process_next_batch();
			}
			return $processed;
		}

		$batch_size = WPVDB_Queue::get_batch_size();
		if ( $limit > 0 && $batch_size > $limit ) {
			$batch_size = $limit;
		}

		$actions = as_get_scheduled_actions(
			array(
				'hook'     => 'wpvdb_process_embedding',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => $batch_size,
				'orderby'  => 'date',
				'order'    => 'ASC',
			)
		);

		if ( empty( $actions ) ) {
			return $processed;
		}

		$batch_items = array();
		foreach ( $actions as $action ) {
			$args = $action->get_args();
			if ( ! empty( $args[0] ) ) {
				$batch_items[] = $args[0];
			}
			as_unschedule_action( 'wpvdb_process_embedding', $args, 'wpvdb' );
			if ( $limit > 0 && count( $batch_items ) >= $limit ) {
				break;
			}
		}

		if ( ! empty( $batch_items ) ) {
			$batch_results = WPVDB_Queue::process_batch( $batch_items );
			$processed    += count( array_filter( $batch_results ) );
		}

		return $processed;
	}

	/**
	 * Check if Action Scheduler is available
	 *
	 * @return bool Whether Action Scheduler is available
	 */
	public function has_action_scheduler() {
		return class_exists( 'ActionScheduler' ) && function_exists( 'as_schedule_single_action' );
	}

	/**
	 * Check for database compatibility and handle accordingly
	 */
	public function check_database_compatibility() {
		// Get the current screen to avoid notices on plugin activation.
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();

			// Skip this check on the plugins page to avoid redirect loops.
			if ( $screen && in_array( $screen->id, array( 'plugins', 'plugins-network' ) ) ) {
				return;
			}
		}

		// Check if we have an incompatible database notice pending.
		if ( get_transient( 'wpvdb_incompatible_db_notice' ) ) {
			delete_transient( 'wpvdb_incompatible_db_notice' );

			// Get the database info.
			$db_type     = $this->database->get_db_type();
			$min_version = 'mysql' === $db_type ? '8.0.32' : '11.7';

			// Add admin notice for automatic deactivation.
			add_action(
				'admin_notices',
				function () use ( $db_type, $min_version ) {
					include WPVDB_PLUGIN_DIR . 'admin/views/incompatible-db-notice.php';
				}
			);

			// Schedule deactivation if the user hasn't taken action after 24 hours.
			if ( ! wp_next_scheduled( 'wpvdb_maybe_deactivate_plugin' ) ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, 'wpvdb_maybe_deactivate_plugin' );
			}
		}
	}

	/**
	 * Auto deactivate plugin if the database is incompatible and the user hasn't enabled fallbacks
	 */
	public function maybe_deactivate_plugin() {
		// Only run if incompatible flag is still set.
		if ( get_option( 'wpvdb_incompatible_db', false ) ) {
			// Double check compatibility.
			if ( ! $this->database->has_native_vector_support() && ! $this->database->are_fallbacks_enabled() ) {
				// Deactivate plugin using global constant (outside namespace).
				deactivate_plugins( plugin_basename( \WPVDB_PLUGIN_FILE ) );

				// Clear the flag.
				delete_option( 'wpvdb_incompatible_db' );

				// Set a transient to show a notice after deactivation.
				set_transient( 'wpvdb_was_deactivated', true, 60 * 60 );

				Logger::warning( 'Plugin deactivated due to incompatible database.' );

				// If this is running in a CRON or admin context without a screen, we're done.
				if ( ! function_exists( 'get_current_screen' ) || ! get_current_screen() ) {
					return;
				}

				// Redirect to plugins page if we're in the admin.
				if ( is_admin() && ! wp_doing_ajax() ) {
					wp_redirect( admin_url( 'plugins.php?deactivate=true' ) );
					exit;
				}
			} else {
				// Database now compatible or fallbacks enabled, clear the flag.
				delete_option( 'wpvdb_incompatible_db' );
			}
		}
	}

	/**
	 * Display notice after plugin deactivation
	 */
	public function deactivated_notice() {
		if ( get_transient( 'wpvdb_was_deactivated' ) ) {
			delete_transient( 'wpvdb_was_deactivated' );
			include WPVDB_PLUGIN_DIR . 'admin/views/deactivated-notice.php';
		}
	}

	/**
	 * Cancel the recurring queue-runner actions older versions scheduled.
	 *
	 * Earlier releases scheduled an every-minute `action_scheduler_run_queue`
	 * action in the `action-scheduler` group. Action Scheduler already
	 * dispatches its own queue runner on admin requests and through WP-Cron,
	 * so nothing replaces them.
	 *
	 * Action Scheduler runs its queue from a WP-Cron event of the same name,
	 * not from an Action Scheduler action, so cancelling the actions leaves its
	 * runner untouched.
	 *
	 * @param int $max_actions Upper bound on actions cancelled in this call.
	 * @param int $cancelled   Set to the number of actions this call cancelled.
	 * @return bool True when none are left, pending or running.
	 */
	public function unschedule_legacy_queue_runner( $max_actions = 500, &$cancelled = 0 ) {
		$cancelled = 0;

		if ( ! function_exists( 'as_unschedule_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return true;
		}

		while ( $cancelled < $max_actions && as_unschedule_action( self::LEGACY_RUNNER_HOOK, array(), self::LEGACY_RUNNER_GROUP ) ) {
			++$cancelled;
		}

		// A running instance schedules its next occurrence when it finishes,
		// so keep checking until nothing is pending or running.
		return ! as_has_scheduled_action( self::LEGACY_RUNNER_HOOK, null, self::LEGACY_RUNNER_GROUP );
	}

	/**
	 * Clean up legacy queue-runner actions until none are left.
	 *
	 * Runs on admin and cron requests (front-end visitors never pay for it),
	 * whatever the stored plugin version. It stops for good once two checks at
	 * least LEGACY_RUNNER_CONFIRM_DELAY apart both cancelled nothing and found
	 * nothing pending or running.
	 *
	 * @return void
	 */
	public function maybe_unschedule_legacy_queue_runner() {
		$state = get_option( self::LEGACY_RUNNER_CLEANED_OPTION );

		if ( 'done' === $state ) {
			return;
		}

		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		$cancelled = 0;
		$is_clean  = $this->unschedule_legacy_queue_runner( 500, $cancelled );

		if ( ! $is_clean || $cancelled > 0 ) {
			// Start the confirmation over.
			if ( $state ) {
				update_option( self::LEGACY_RUNNER_CLEANED_OPTION, 0 );
			}
			return;
		}

		$first_clean = is_numeric( $state ) ? (int) $state : 0;

		if ( $first_clean <= 0 ) {
			update_option( self::LEGACY_RUNNER_CLEANED_OPTION, time() );
		} elseif ( time() - $first_clean >= self::LEGACY_RUNNER_CONFIRM_DELAY ) {
			update_option( self::LEGACY_RUNNER_CLEANED_OPTION, 'done' );
		}
	}

	/**
	 * Display admin notice when Action Scheduler is missing
	 */
	public function action_scheduler_missing_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		include WPVDB_PLUGIN_DIR . 'admin/views/action-scheduler-missing-notice.php';
	}

	/**
	 * Process items in the fallback queue via WP Cron
	 */
	public function process_fallback_queue() {
		$this->queue->process_fallback_queue( 10 ); // Process 10 items at a time.
	}

	/**
	 * Plugin activation routine
	 */
	public function activate() {
		Activation::activate();
	}

	/**
	 * Plugin deactivation routine
	 */
	public function deactivate() {
		// Nothing cleans up after deactivation, so keep going until none are
		// left or the time budget runs out.
		$deadline = time() + 20;

		do {
			$cancelled = 0;
			$is_clean  = $this->unschedule_legacy_queue_runner( 1000, $cancelled );

			if ( ! $is_clean && 0 === $cancelled ) {
				// One is running, and it schedules its next occurrence when it
				// finishes. Wait for that so the new one gets cancelled too.
				usleep( self::LEGACY_RUNNER_POLL_INTERVAL );
			}
		} while ( ! $is_clean && time() < $deadline );
	}

	/**
	 * Get the database instance
	 *
	 * @return Database
	 */
	public function get_database() {
		return $this->database;
	}
}
