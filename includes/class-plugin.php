<?php
/**
 * Plugin bootstrap.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 */
class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	protected static $instance = null;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	public $scheduler;

	/**
	 * Fulfilment.
	 *
	 * @var Fulfillment
	 */
	public $fulfillment;

	/**
	 * Admin.
	 *
	 * @var Admin
	 */
	public $admin;

	/**
	 * Instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot.
	 *
	 * @return void
	 */
	public function init() {
		// Create/upgrade the log table lazily — never during activation.
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );

		$this->scheduler = new Scheduler();
		$this->scheduler->hooks();

		$this->fulfillment = new Fulfillment();
		$this->fulfillment->hooks();

		if ( is_admin() ) {
			$this->admin = new Admin();
			$this->admin->hooks();
		}

		/**
		 * Fires once the plugin has booted.
		 *
		 * @param Plugin $plugin Plugin.
		 */
		do_action( 'rau_tos_loaded', $this );
	}

	/**
	 * Install/upgrade the log table.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		if ( RAU_TOS_VERSION !== get_option( 'rau_tos_db_version' ) ) {
			Logger::install_table();
		}
	}
}
