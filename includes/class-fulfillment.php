<?php
/**
 * TikTok Shop fulfilment: packages, ship, shipping labels.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Fulfilment actions.
 */
class Fulfillment {

	const META_TRACKING = '_rau_tos_tracking';
	const META_PROVIDER = '_rau_tos_provider_id';
	const META_LABEL    = '_rau_tos_label_url';

	/**
	 * API client.
	 *
	 * @var ApiClient
	 */
	protected $client;

	/**
	 * Constructor.
	 *
	 * @param ApiClient|null $client Client.
	 */
	public function __construct( ?ApiClient $client = null ) {
		$this->client = $client ? $client : new ApiClient();
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		$shipped = Settings::get( 'order_status_shipped', 'completed' );
		add_action( 'woocommerce_order_status_' . $shipped, array( $this, 'maybe_ship' ), 20, 1 );
	}

	/**
	 * Ship when the mapped status is reached.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function maybe_ship( $order_id ) {
		if ( 'yes' !== Settings::get( 'shipment_enabled' ) || ! Settings::is_enabled() ) {
			return;
		}
		$this->ship( $order_id );
	}

	/**
	 * API client to use for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return ApiClient
	 */
	protected function client_for( $order ) {
		/**
		 * Filter the API client used for an order's fulfilment calls.
		 *
		 * Lets an extension route an order to the shop it was imported from.
		 *
		 * @since 1.0.3
		 *
		 * @param ApiClient $client Default client.
		 * @param \WC_Order $order  Order.
		 */
		$client = apply_filters( 'rau_tos_client_for_order', $this->client, $order );
		return $client instanceof ApiClient ? $client : $this->client;
	}

	/**
	 * Fetch and cache the packages belonging to an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $force Re-fetch even when cached.
	 * @return array|\WP_Error
	 */
	public function packages( $order, $force = false ) {
		$cached = json_decode( (string) $order->get_meta( OrderImporter::META_PACKAGES ), true );
		if ( ! $force && is_array( $cached ) && $cached ) {
			return $cached;
		}

		$tt_id = (string) $order->get_meta( OrderImporter::META_ORDER_ID );
		if ( '' === $tt_id ) {
			return new \WP_Error( 'rau_tos_not_tiktok', __( 'This is not a TikTok Shop order.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$packages = $this->client_for( $order )->get_order_packages( $tt_id );
		if ( is_wp_error( $packages ) ) {
			return $packages;
		}

		$ids = array();
		foreach ( $packages as $package ) {
			if ( ! empty( $package['id'] ) ) {
				$ids[] = (string) $package['id'];
			}
		}

		$order->update_meta_data( OrderImporter::META_PACKAGES, wp_json_encode( $ids ) );
		$order->save();

		return $ids;
	}

	/**
	 * Mark the order's packages shipped.
	 *
	 * @param int $order_id Order ID.
	 * @return true|\WP_Error
	 */
	public function ship( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'rau_tos_no_order', __( 'Order not found.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$tt_id = (string) $order->get_meta( OrderImporter::META_ORDER_ID );
		if ( '' === $tt_id ) {
			return new \WP_Error( 'rau_tos_not_tiktok', __( 'This is not a TikTok Shop order.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}
		if ( $order->get_meta( OrderImporter::META_SHIPPED ) ) {
			return new \WP_Error( 'rau_tos_already', __( 'This order was already marked shipped on TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$packages = $this->packages( $order, true );
		if ( is_wp_error( $packages ) ) {
			return $packages;
		}
		if ( empty( $packages ) ) {
			return new \WP_Error( 'rau_tos_no_packages', __( 'TikTok Shop has not created a package for this order yet.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$tracking = (string) $order->get_meta( self::META_TRACKING );
		$provider = (string) $order->get_meta( self::META_PROVIDER );

		if ( '' === $tracking ) {
			$tracking = $this->sniff_tracking( $order );
		}

		$client = $this->client_for( $order );
		$errors = array();
		foreach ( $packages as $package_id ) {
			$result = $client->ship_package( $package_id, $tracking, $provider );
			if ( is_wp_error( $result ) ) {
				$errors[] = $result->get_error_message();
			}
		}

		if ( $errors ) {
			$message = implode( '; ', array_unique( $errors ) );
			$order->add_order_note(
				sprintf( /* translators: %s: error */ __( 'TikTok Shop shipment failed: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $message )
			);
			Logger::error(
				'fulfilment',
				sprintf(
					/* translators: 1: order number, 2: error */
					__( 'Shipment failed for order #%1$s: %2$s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$order->get_order_number(),
					$message
				),
				array(
					'order_id'  => $order->get_id(),
					'reference' => $tt_id,
				)
			);
			return new \WP_Error( 'rau_tos_ship_failed', $message );
		}

		$order->update_meta_data( OrderImporter::META_SHIPPED, gmdate( 'c' ) );
		$order->add_order_note(
			$tracking
				? sprintf( /* translators: %s: tracking number */ __( 'Marked shipped on TikTok Shop (tracking %s).', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $tracking )
				: __( 'Marked shipped on TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' )
		);
		$order->save();

		Logger::success(
			'fulfilment',
			sprintf( /* translators: %s: order number */ __( 'Order #%s marked shipped on TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $order->get_order_number() ),
			array(
				'order_id'  => $order->get_id(),
				'reference' => $tt_id,
			)
		);

		/**
		 * Fires after an order's packages are marked shipped on TikTok Shop.
		 *
		 * @since 1.0.3
		 *
		 * @param \WC_Order $order    Order.
		 * @param string    $tracking Tracking number ('' when none).
		 * @param array     $packages TikTok package IDs.
		 */
		do_action( 'rau_tos_order_shipped', $order, $tracking, $packages );

		return true;
	}

	/**
	 * Fetch the shipping label URL for the first package.
	 *
	 * TikTok returns a hosted document URL rather than raw bytes, so the URL
	 * is stored on the order and opened directly.
	 *
	 * @param int $order_id Order ID.
	 * @return string|\WP_Error Document URL.
	 */
	public function label( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'rau_tos_no_order', __( 'Order not found.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$packages = $this->packages( $order );
		if ( is_wp_error( $packages ) ) {
			return $packages;
		}
		if ( empty( $packages ) ) {
			return new \WP_Error( 'rau_tos_no_packages', __( 'TikTok Shop has not created a package for this order yet.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$doc = $this->client_for( $order )->get_shipping_document( $packages[0], 'SHIPPING_LABEL' );
		if ( is_wp_error( $doc ) ) {
			Logger::error(
				'documents',
				sprintf(
					/* translators: 1: order number, 2: error */
					__( 'Could not fetch the TikTok label for order #%1$s: %2$s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$order->get_order_number(),
					$doc->get_error_message()
				),
				array( 'order_id' => $order->get_id() )
			);
			return $doc;
		}

		$url = isset( $doc['doc_url'] ) ? esc_url_raw( $doc['doc_url'] ) : '';
		if ( '' === $url ) {
			return new \WP_Error( 'rau_tos_no_label', __( 'TikTok Shop returned no label for this package.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$order->update_meta_data( self::META_LABEL, $url );
		$order->add_order_note( __( 'TikTok Shop shipping label retrieved.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		$order->save();

		Logger::success(
			'documents',
			sprintf( /* translators: %s: order number */ __( 'Shipping label retrieved for order #%s.', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $order->get_order_number() ),
			array( 'order_id' => $order->get_id() )
		);

		return $url;
	}

	/**
	 * Read tracking left by common shipment-tracking plugins.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	protected function sniff_tracking( $order ) {
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( is_array( $items ) && ! empty( $items ) ) {
			$first = reset( $items );
			if ( ! empty( $first['tracking_number'] ) ) {
				return (string) $first['tracking_number'];
			}
		}
		foreach ( array( '_tracking_number', 'tracking_number', '_aftership_tracking_number' ) as $key ) {
			$value = $order->get_meta( $key );
			if ( $value ) {
				return (string) $value;
			}
		}
		return '';
	}
}
