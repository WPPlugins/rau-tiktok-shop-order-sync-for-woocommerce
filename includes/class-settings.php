<?php
/**
 * Settings store.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
class Settings {

	const OPTION = 'rau_tos_settings';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'app_key'                => '',
			'app_secret'             => '',
			'service_id'             => '',
			'access_token'           => '',
			'refresh_token'          => '',
			'token_expires_at'       => 0,
			'refresh_expires_at'     => 0,
			'shop_cipher'            => '',
			'shop_id'                => '',
			'shop_name'              => '',
			'seller_name'            => '',
			'warehouse_id'           => '',
			'enabled'                => 'no',
			'import_enabled'         => 'yes',
			'shipment_enabled'       => 'yes',
			'stock_enabled'          => 'no',
			// Status mapping.
			'order_status_new'       => 'processing',
			'order_status_shipped'   => 'completed',
			'order_status_delivered' => 'completed',
			'order_status_cancelled' => 'cancelled',
			'import_status_filter'   => 'AWAITING_SHIPMENT',
			'backfill_days'          => 7,
			// Bookkeeping.
			'last_order_sync'        => 0,
			'last_stock_sync'        => 0,
			'last_token_refresh'     => 0,
			'last_error'             => '',
		);
	}

	/**
	 * All settings, secrets decrypted.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$settings = wp_parse_args( $saved, self::defaults() );

		foreach ( array( 'app_secret', 'access_token', 'refresh_token' ) as $secret ) {
			if ( ! empty( $settings[ $secret ] ) ) {
				$settings[ $secret ] = self::decrypt( $settings[ $secret ] );
			}
		}
		return $settings;
	}

	/**
	 * Single value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Update values.
	 *
	 * @param array $values Values.
	 * @return void
	 */
	public static function update( array $values ) {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		foreach ( array( 'app_secret', 'access_token', 'refresh_token' ) as $secret ) {
			if ( isset( $values[ $secret ] ) ) {
				$values[ $secret ] = self::encrypt( $values[ $secret ] );
			}
		}
		update_option( self::OPTION, array_merge( $saved, $values ), false );
	}

	/**
	 * App credentials present?
	 *
	 * @return bool
	 */
	public static function has_app() {
		$s = self::all();
		return ! empty( $s['app_key'] ) && ! empty( $s['app_secret'] );
	}

	/**
	 * Shop authorised?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$s = self::all();
		return self::has_app() && ! empty( $s['access_token'] );
	}

	/**
	 * Fully ready (authorised and shop selected)?
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return self::is_connected() && '' !== (string) self::get( 'shop_cipher' );
	}

	/**
	 * Syncing on?
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return self::is_ready() && 'yes' === self::get( 'enabled' );
	}

	/**
	 * Is the access token near expiry?
	 *
	 * @param int $buffer Seconds of headroom.
	 * @return bool
	 */
	public static function token_expiring( $buffer = HOUR_IN_SECONDS ) {
		$expires = (int) self::get( 'token_expires_at' );
		if ( ! $expires ) {
			return false;
		}
		return ( $expires - $buffer ) <= time();
	}

	/**
	 * TikTok order statuses available for filtering.
	 *
	 * @return array
	 */
	public static function tiktok_statuses() {
		return array(
			'AWAITING_SHIPMENT'  => __( 'Awaiting shipment', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'AWAITING_COLLECTION' => __( 'Awaiting collection', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'IN_TRANSIT'         => __( 'In transit', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'DELIVERED'          => __( 'Delivered', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'COMPLETED'          => __( 'Completed', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'CANCELLED'          => __( 'Cancelled', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			''                   => __( 'All statuses', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
		);
	}

	/**
	 * WooCommerce statuses.
	 *
	 * @return array
	 */
	public static function wc_statuses() {
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$clean    = array();
		foreach ( $statuses as $key => $label ) {
			$clean[ str_replace( 'wc-', '', $key ) ] = $label;
		}
		return $clean;
	}

	/* ---------------------------------------------------------------------
	 * Secret storage
	 * ------------------------------------------------------------------ */

	/**
	 * Derived key.
	 *
	 * @return string
	 */
	private static function key() {
		$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'rau-tos';
		return hash( 'sha256', $salt . '|rau_tos', true );
	}

	/**
	 * Encrypt.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function encrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = openssl_random_pseudo_bytes( 16 );
			$enc = openssl_encrypt( $value, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
			if ( false !== $enc ) {
				return 'v1:' . base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		return 'p:' . base64_encode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function decrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		if ( 0 === strpos( $value, 'v1:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $value, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= 16 ) {
				return '';
			}
			$dec = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
			return false === $dec ? '' : $dec;
		}
		if ( 0 === strpos( $value, 'p:' ) ) {
			$dec = base64_decode( substr( $value, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return false === $dec ? '' : $dec;
		}
		return $value;
	}

	/**
	 * Mask a secret.
	 *
	 * @param string $key Secret.
	 * @return string
	 */
	public static function mask( $key ) {
		$key = (string) $key;
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '•', max( 0, $len ) );
		}
		return substr( $key, 0, 4 ) . str_repeat( '•', 12 ) . substr( $key, -4 );
	}
}
