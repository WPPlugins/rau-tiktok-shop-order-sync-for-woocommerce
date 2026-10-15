<?php
/**
 * Background scheduling.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
class Scheduler {

	const HOOK_ORDERS = 'rau_tos_import_orders';
	const HOOK_STOCK  = 'rau_tos_push_stock';
	const HOOK_TOKEN  = 'rau_tos_refresh_token';
	const HOOK_PRUNE  = 'rau_tos_prune_logs';
	const HOOK_STOCK_BATCH = 'rau_tos_push_stock_batch';
	const GROUP       = 'rau-tos';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( self::HOOK_ORDERS, array( $this, 'run_orders' ) );
		add_action( self::HOOK_STOCK, array( $this, 'run_stock' ) );
		add_action( self::HOOK_TOKEN, array( $this, 'run_token' ) );
		add_action( self::HOOK_PRUNE, array( $this, 'run_prune' ) );
		add_action( self::HOOK_STOCK_BATCH, array( $this, 'run_stock_batch' ) );

		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ), 20 );
	}

	/**
	 * Custom intervals.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['rau_tos_15min'] ) ) {
			$schedules['rau_tos_15min'] = array(
				'interval' => RAU_TOS_ORDER_INTERVAL,
				'display'  => __( 'Every 15 minutes (TikTok Sync)', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			);
		}
		if ( ! isset( $schedules['rau_tos_6hours'] ) ) {
			$schedules['rau_tos_6hours'] = array(
				'interval' => RAU_TOS_TOKEN_INTERVAL,
				'display'  => __( 'Every 6 hours (TikTok token)', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			);
		}
		return $schedules;
	}

	/**
	 * Action Scheduler available?
	 *
	 * @return bool
	 */
	protected function has_as() {
		return function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_next_scheduled_action' );
	}

	/**
	 * Keep jobs aligned with settings.
	 *
	 * @return void
	 */
	public function ensure_scheduled() {
		// Token refresh runs while an app + refresh token exist, even when
		// syncing is paused, so the authorisation does not lapse.
		$token_needed = Settings::is_connected();

		if ( ! Settings::is_enabled() && ! $token_needed ) {
			$this->unschedule_all();
			return;
		}

		if ( $this->has_as() ) {
			if ( $token_needed && ! as_next_scheduled_action( self::HOOK_TOKEN, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + 120, RAU_TOS_TOKEN_INTERVAL, self::HOOK_TOKEN, array(), self::GROUP );
			}
			if ( Settings::is_enabled() ) {
				if ( ! as_next_scheduled_action( self::HOOK_ORDERS, array(), self::GROUP ) ) {
					as_schedule_recurring_action( time() + 60, RAU_TOS_ORDER_INTERVAL, self::HOOK_ORDERS, array(), self::GROUP );
				}
				if ( ! as_next_scheduled_action( self::HOOK_STOCK, array(), self::GROUP ) ) {
					as_schedule_recurring_action( time() + 300, RAU_TOS_STOCK_INTERVAL, self::HOOK_STOCK, array(), self::GROUP );
				}
				if ( ! as_next_scheduled_action( self::HOOK_PRUNE, array(), self::GROUP ) ) {
					as_schedule_recurring_action( time() + 900, DAY_IN_SECONDS, self::HOOK_PRUNE, array(), self::GROUP );
				}
			}
			return;
		}

		if ( $token_needed && ! wp_next_scheduled( self::HOOK_TOKEN ) ) {
			wp_schedule_event( time() + 120, 'rau_tos_6hours', self::HOOK_TOKEN );
		}
		if ( Settings::is_enabled() ) {
			if ( ! wp_next_scheduled( self::HOOK_ORDERS ) ) {
				wp_schedule_event( time() + 60, 'rau_tos_15min', self::HOOK_ORDERS );
			}
			if ( ! wp_next_scheduled( self::HOOK_STOCK ) ) {
				wp_schedule_event( time() + 300, 'hourly', self::HOOK_STOCK );
			}
			if ( ! wp_next_scheduled( self::HOOK_PRUNE ) ) {
				wp_schedule_event( time() + 900, 'daily', self::HOOK_PRUNE );
			}
		}
	}

	/**
	 * Clear all jobs.
	 *
	 * @return void
	 */
	public function unschedule_all() {
		foreach ( array( self::HOOK_ORDERS, self::HOOK_STOCK, self::HOOK_TOKEN, self::HOOK_PRUNE, self::HOOK_STOCK_BATCH ) as $hook ) {
			if ( $this->has_as() && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
			$timestamp = wp_next_scheduled( $hook );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
			}
		}
	}

	/**
	 * Next run.
	 *
	 * @param string $hook Hook.
	 * @return int|false
	 */
	public function next_run( $hook ) {
		if ( $this->has_as() ) {
			$next = as_next_scheduled_action( $hook, array(), self::GROUP );
			if ( is_numeric( $next ) ) {
				return (int) $next;
			}
			return true === $next ? time() : false;
		}
		return wp_next_scheduled( $hook );
	}

	/* ---------------------------------------------------------------------
	 * Runners
	 * ------------------------------------------------------------------ */

	/**
	 * Import orders.
	 *
	 * @return void
	 */
	public function run_orders() {
		if ( ! Settings::is_enabled() ) {
			return;
		}
		$importer = new OrderImporter();
		$importer->run();
	}

	/**
	 * Push stock.
	 *
	 * @return void
	 */
	public function run_stock() {
		if ( ! Settings::is_enabled() ) {
			return;
		}
		$stock = new StockSync();
		$stock->run( 'scheduled' );
	}

	/**
	 * Continue a stock push that did not fit in one batch.
	 *
	 * @return void
	 */
	public function run_stock_batch() {
		if ( ! Settings::is_ready() ) {
			return;
		}
		$stock = new StockSync();
		$stock->run( 'batch' );
	}

	/**
	 * Queue the next stock batch (once).
	 *
	 * @return void
	 */
	public static function queue_stock_batch() {
		$delay = (int) apply_filters( 'rau_tos_stock_batch_delay', 30 );

		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler_Store' ) ) {
			// Check pending actions only: the batch calling this is itself still "running".
			$pending = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK_STOCK_BATCH,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);
			if ( empty( $pending ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK_STOCK_BATCH, array(), self::GROUP );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK_STOCK_BATCH ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK_STOCK_BATCH );
		}
	}

	/**
	 * Drop any queued stock batch.
	 *
	 * @return void
	 */
	public static function clear_stock_batch() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_STOCK_BATCH, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK_STOCK_BATCH );
	}

	/**
	 * Refresh the token.
	 *
	 * @return void
	 */
	public function run_token() {
		if ( ! Settings::is_connected() ) {
			return;
		}
		$client = new ApiClient();
		$client->maybe_refresh_token();
	}

	/**
	 * Prune logs.
	 *
	 * @return void
	 */
	public function run_prune() {
		Logger::prune();
	}
}
