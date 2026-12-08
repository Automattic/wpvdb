<?php
/**
 * Requests must not create recurring Action Scheduler queue-runner jobs, and
 * the ones older versions created must be cleaned up.
 *
 * @package WPVDB
 */

namespace {
	/**
	 * Declare Action Scheduler function stubs backed by an in-memory action list.
	 *
	 * Called only inside separate-process tests: other code probes these
	 * functions with function_exists(), so declaring them at file load would
	 * change the behavior of unrelated tests.
	 */
	function wpvdb_test_load_action_scheduler_stubs() {
		if ( ! function_exists( 'as_unschedule_action' ) ) {
			function as_unschedule_action( $hook, $args = array(), $group = '' ) {
				foreach ( $GLOBALS['wpvdb_test_as_actions'] as $id => $action ) {
					if ( 'pending' === $action['status'] && $hook === $action['hook'] && $args === $action['args'] && $group === $action['group'] ) {
						$GLOBALS['wpvdb_test_as_actions'][ $id ]['status'] = 'canceled';
						return $id;
					}
				}
				return null;
			}
		}

		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
				// Lets a test change the action list between checks, the way
				// another process would.
				if ( isset( $GLOBALS['wpvdb_test_as_on_check'] ) ) {
					call_user_func( $GLOBALS['wpvdb_test_as_on_check'] );
				}

				foreach ( $GLOBALS['wpvdb_test_as_actions'] as $action ) {
					if ( in_array( $action['status'], array( 'pending', 'in-progress' ), true ) && $hook === $action['hook'] && $group === $action['group'] ) {
						return true;
					}
				}
				return false;
			}
		}

		if ( ! function_exists( 'wp_doing_cron' ) ) {
			function wp_doing_cron() {
				return true;
			}
		}
	}
}

namespace WPVDB\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPVDB\Plugin;

	class QueueRunnerSchedulingTest extends TestCase {

		/**
		 * Load the Plugin class inside a separate-process test only: once it is
		 * defined, the integration harness skips loading wpvdb.php in a shared run.
		 */
		private function load_plugin_classes() {
			foreach ( array( 'admin', 'maintenance', 'activation', 'query', 'plugin' ) as $class_file ) {
				require_once dirname( __DIR__, 2 ) . "/includes/class-wpvdb-{$class_file}.php";
			}
		}

		/**
		 * Seed pending legacy runner actions plus one unrelated action.
		 *
		 * @param int    $count  Number of legacy actions.
		 * @param string $status Status of the legacy actions.
		 */
		private function seed_actions( $count, $status = 'pending' ) {
			$GLOBALS['wpvdb_test_as_actions'] = array(
				1 => array(
					'hook'   => 'action_scheduler_run_queue',
					'args'   => array(),
					'group'  => 'another-plugin',
					'status' => 'pending',
				),
			);

			for ( $i = 0; $i < $count; $i++ ) {
				$GLOBALS['wpvdb_test_as_actions'][] = array(
					'hook'   => 'action_scheduler_run_queue',
					'args'   => array(),
					'group'  => 'action-scheduler',
					'status' => $status,
				);
			}
		}

		private function count_actions( $group, $status ) {
			return count(
				array_filter(
					$GLOBALS['wpvdb_test_as_actions'],
					static function ( $action ) use ( $group, $status ) {
						return $group === $action['group'] && $status === $action['status'];
					}
				)
			);
		}

		public function test_no_plugin_code_schedules_the_action_scheduler_queue_hook() {
			$root  = dirname( __DIR__, 2 );
			$files = array_merge( glob( $root . '/includes/*.php' ), glob( $root . '/includes/cli/*.php' ), array( $root . '/wpvdb.php' ) );

			foreach ( $files as $file ) {
				$source = (string) file_get_contents( $file );
				$this->assertDoesNotMatchRegularExpression(
					'/as_(schedule_cron_action|schedule_recurring_action|schedule_single_action|enqueue_async_action)\s*\([^;]*action_scheduler_run_queue/s',
					$source,
					basename( $file ) . ' must not schedule action_scheduler_run_queue.'
				);
			}
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_cleanup_cancels_only_the_plugins_leftover_runner_actions() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 3 );

			Plugin::get_instance()->deactivate();

			$this->assertSame( 0, $this->count_actions( 'action-scheduler', 'pending' ) );
			$this->assertSame( 1, $this->count_actions( 'another-plugin', 'pending' ), 'Actions in other groups are not ours to cancel.' );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_deactivation_cancels_more_actions_than_one_pass_handles() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 1200 );

			Plugin::get_instance()->deactivate();

			$this->assertSame( 0, $this->count_actions( 'action-scheduler', 'pending' ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_deactivation_waits_for_a_running_instance_and_cancels_its_successor() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 1, 'in-progress' );

			$checks                            = 0;
			$GLOBALS['wpvdb_test_as_on_check'] = static function () use ( &$checks ) {
				if ( 2 !== ++$checks ) {
					return;
				}

				// The running instance finishes and schedules its next occurrence.
				foreach ( $GLOBALS['wpvdb_test_as_actions'] as $id => $action ) {
					if ( 'in-progress' === $action['status'] ) {
						$GLOBALS['wpvdb_test_as_actions'][ $id ]['status'] = 'complete';
					}
				}
				$GLOBALS['wpvdb_test_as_actions'][] = array(
					'hook'   => 'action_scheduler_run_queue',
					'args'   => array(),
					'group'  => 'action-scheduler',
					'status' => 'pending',
				);
			};

			Plugin::get_instance()->deactivate();

			$this->assertSame( 0, $this->count_actions( 'action-scheduler', 'in-progress' ) );
			$this->assertSame( 0, $this->count_actions( 'action-scheduler', 'pending' ), 'The occurrence scheduled by the running instance is cancelled too.' );
			$this->assertSame( 1, $this->count_actions( 'action-scheduler', 'canceled' ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_cleanup_is_only_marked_done_after_a_second_clean_check_later() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 0 );
			$plugin = Plugin::get_instance();

			$plugin->maybe_unschedule_legacy_queue_runner();
			$first_clean = get_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION );
			$this->assertIsInt( $first_clean, 'One clean check only starts the confirmation.' );

			$plugin->maybe_unschedule_legacy_queue_runner();
			$this->assertSame( $first_clean, get_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION ), 'A second check right away is too early to confirm.' );

			update_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION, time() - Plugin::LEGACY_RUNNER_CONFIRM_DELAY - 1 );
			$plugin->maybe_unschedule_legacy_queue_runner();
			$this->assertSame( 'done', get_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_action_that_reappears_restarts_the_confirmation() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 1 );
			update_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION, time() - Plugin::LEGACY_RUNNER_CONFIRM_DELAY - 1 );

			Plugin::get_instance()->maybe_unschedule_legacy_queue_runner();

			$this->assertSame( 0, $this->count_actions( 'action-scheduler', 'pending' ) );
			$this->assertSame( 0, get_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION ), 'Cancelling something means the site was not clean yet.' );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_running_instance_keeps_the_cleanup_going() {
			$this->load_plugin_classes();
			\wpvdb_test_load_action_scheduler_stubs();
			$this->seed_actions( 1, 'in-progress' );

			Plugin::get_instance()->maybe_unschedule_legacy_queue_runner();

			$this->assertFalse( get_option( Plugin::LEGACY_RUNNER_CLEANED_OPTION ), 'A running instance schedules its next occurrence when it finishes.' );
		}
	}
}
