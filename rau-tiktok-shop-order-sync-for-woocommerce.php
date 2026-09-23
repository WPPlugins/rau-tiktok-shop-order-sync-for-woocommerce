<?php
/**
 * Plugin Name:       RAU TikTok Shop Order Sync for WooCommerce
 * Plugin URI:        https://rajaamanullah.com/product/tiktok-orders-sync/
 * Description:       Import TikTok Shop orders into WooCommerce as native orders, ship packages with tracking, download TikTok shipping labels, and push stock back.
 * Version:           1.0.0
 * Author:            Raja Aman Ullah
 * Author URI:        https://rajaamanullah.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rau-tiktok-shop-order-sync-for-woocommerce
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.9
 *
 * @package RAUTOS\TikTokOrderSync
 */

defined( 'ABSPATH' ) || exit;

/* -----------------------------------------------------------------------------
 * Constants
 * -------------------------------------------------------------------------- */
define( 'RAU_TOS_VERSION', '1.0.0' );
define( 'RAU_TOS_FILE', __FILE__ );
define( 'RAU_TOS_DIR', plugin_dir_path( __FILE__ ) );
define( 'RAU_TOS_URL', plugin_dir_url( __FILE__ ) );
define( 'RAU_TOS_BASENAME', plugin_basename( __FILE__ ) );

// TikTok Shop Partner API.
define( 'RAU_TOS_API_BASE', 'https://open-api.tiktokglobalshop.com' );
define( 'RAU_TOS_AUTH_BASE', 'https://auth.tiktok-shops.com' );
define( 'RAU_TOS_API_VERSION', '202309' );

// Free-tier limits (Pro lifts these).
/**
 * How many days of sync log to keep. Filterable, not a restriction.
 */
define( 'RAU_TOS_LOG_RETENTION_DAYS', 30 );
define( 'RAU_TOS_ORDER_INTERVAL', 15 * MINUTE_IN_SECONDS );
define( 'RAU_TOS_STOCK_INTERVAL', HOUR_IN_SECONDS );
define( 'RAU_TOS_TOKEN_INTERVAL', 6 * HOUR_IN_SECONDS );

/* -----------------------------------------------------------------------------
 * Autoloader
 * -------------------------------------------------------------------------- */
spl_autoload_register(
	function ( $class ) {
		$prefix = 'RAUTOS\\TikTokOrderSync\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = substr( $class, strlen( $prefix ) );
		$name = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1-$2', $name ) );
		$path = RAU_TOS_DIR . 'includes/class-' . $name . '.php';
		if ( file_exists( $path ) ) {
			require_once $path;
		}
	}
);

/* -----------------------------------------------------------------------------
 * HPOS compatibility
 * -------------------------------------------------------------------------- */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/* -----------------------------------------------------------------------------
 * Bootstrap
 * -------------------------------------------------------------------------- */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error"><p><strong>TikTok Shop Order Sync</strong> '
						. esc_html__( 'requires WooCommerce to be installed and active.', 'rau-tiktok-shop-order-sync-for-woocommerce' )
						. '</p></div>';
				}
			);
			return;
		}


		\RAUTOS\TikTokOrderSync\Plugin::instance()->init();
	},
	20
);

/* -----------------------------------------------------------------------------
 * Activation / deactivation
 * -------------------------------------------------------------------------- */
register_activation_hook(
	__FILE__,
	function () {
		require_once RAU_TOS_DIR . 'includes/class-logger.php';
		\RAUTOS\TikTokOrderSync\Logger::install_table();
		add_option( 'rau_tos_activated_at', time(), '', false );
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		foreach ( array( 'rau_tos_import_orders', 'rau_tos_push_stock', 'rau_tos_refresh_token', 'rau_tos_prune_logs' ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook );
			}
			wp_clear_scheduled_hook( $hook );
		}
	}
);

/**
 * Convenience accessor.
 *
 * @return \RAUTOS\TikTokOrderSync\Plugin
 */
function rau_tos() {
	return \RAUTOS\TikTokOrderSync\Plugin::instance();
}
