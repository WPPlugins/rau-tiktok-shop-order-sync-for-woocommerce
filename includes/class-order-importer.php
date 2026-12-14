<?php
/**
 * Imports TikTok Shop orders as native WooCommerce orders.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Order importer.
 */
class OrderImporter {

	/** Meta keys. */
	const META_ORDER_ID = '_rau_tos_order_id';
	const META_STATUS   = '_rau_tos_status';
	const META_PACKAGES = '_rau_tos_packages';
	const META_SHIPPED  = '_rau_tos_shipped_at';
	const META_PAYMENT  = '_rau_tos_payment_method';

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
	 * Run an import pass.
	 *
	 * @param array $args Optional. 'time_budget' (seconds) and 'max_pages' (0 = every page).
	 * @return array
	 */
	public function run( array $args = array() ) {
		$summary = array(
			'imported' => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'message'  => '',
		);

		if ( ! Settings::is_ready() ) {
			$summary['message'] = __( 'Not connected to a TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}
		if ( 'yes' !== Settings::get( 'import_enabled' ) ) {
			$summary['message'] = __( 'Order import is disabled in settings.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}

		$this->client->maybe_refresh_token();

		$backfill = max( 1, (int) Settings::get( 'backfill_days', 7 ) );
		$since    = time() - ( $backfill * DAY_IN_SECONDS );

		$status     = Settings::get( 'import_status_filter', 'AWAITING_SHIPMENT' );
		$page_token = '';
		$page       = 0;
		$more       = false;
		$seen       = array();
		$started    = microtime( true );

		// Every page of the look-back window is read. A run is time-boxed instead of capped at
		// a number of pages: orders that are already in WooCommerce take almost no time, so a
		// run that stops early is carried on by the next one. This is a safeguard for PHP
		// execution time and TikTok's rate limits, not a restriction on what is imported.
		$max_pages = isset( $args['max_pages'] ) ? max( 0, (int) $args['max_pages'] ) : 0;

		/**
		 * Seconds one order sync may run before it leaves the rest to the next sync.
		 *
		 * @since 1.0.4
		 * @param int $seconds Default 40.
		 */
		$budget = isset( $args['time_budget'] ) ? (int) $args['time_budget'] : (int) apply_filters( 'rau_tos_order_time_budget', 40 );
		$budget = max( 5, $budget );

		do {
			$search = $this->client->search_orders(
				array(
					'create_time_ge' => $since,
					'order_status'   => $status ? $status : null,
					'page_size'      => 50,
					'page_token'     => $page_token,
				)
			);

			if ( is_wp_error( $search ) ) {
				$summary['failed']++;
				$summary['message'] = $search->get_error_message();
				Logger::error( 'orders', $search->get_error_message(), array( 'detail' => $search->get_error_data() ) );
				break;
			}

			$stubs = $search['orders'];
			if ( empty( $stubs ) ) {
				break;
			}

			// The search response is already detailed for 202309, but fall back
			// to a detail call when line items are absent.
			$needs_detail = array();
			foreach ( $stubs as $stub ) {
				if ( empty( $stub['line_items'] ) && ! empty( $stub['id'] ) ) {
					$needs_detail[] = $stub['id'];
				}
			}

			if ( $needs_detail ) {
				$detailed = $this->client->get_orders( $needs_detail );
				if ( ! is_wp_error( $detailed ) && $detailed ) {
					$by_id = array();
					foreach ( $detailed as $d ) {
						if ( ! empty( $d['id'] ) ) {
							$by_id[ (string) $d['id'] ] = $d;
						}
					}
					foreach ( $stubs as $i => $stub ) {
						$id = isset( $stub['id'] ) ? (string) $stub['id'] : '';
						if ( $id && isset( $by_id[ $id ] ) ) {
							$stubs[ $i ] = array_merge( $stub, $by_id[ $id ] );
						}
					}
				}
			}

			foreach ( $stubs as $tt_order ) {
				$outcome = $this->import_order( $tt_order );
				if ( isset( $summary[ $outcome ] ) ) {
					$summary[ $outcome ]++;
				}
			}

			$page_token = isset( $search['next'] ) ? (string) $search['next'] : '';
			++$page;

			// No further page, or a token TikTok has already handed out: everything is read.
			if ( '' === $page_token || isset( $seen[ $page_token ] ) ) {
				break;
			}
			$seen[ $page_token ] = true;

			if ( ( $max_pages > 0 && $page >= $max_pages ) || ( microtime( true ) - $started ) >= $budget ) {
				$more = true;
				break;
			}
		} while ( true );

		if ( $more && '' === $summary['message'] ) {
			$summary['message'] = __( 'More orders are waiting on TikTok Shop; the next sync carries on with them.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
		}

		Settings::update( array( 'last_order_sync' => time() ) );

		if ( $summary['imported'] || $summary['failed'] || $summary['updated'] ) {
			Logger::info(
				'orders',
				sprintf(
					/* translators: 1: imported, 2: updated, 3: skipped, 4: failed */
					__( 'Order sync finished — %1$d imported, %2$d updated, %3$d skipped, %4$d failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$summary['imported'],
					$summary['updated'],
					$summary['skipped'],
					$summary['failed']
				)
			);
		}

		return $summary;
	}

	/**
	 * Import one TikTok order.
	 *
	 * @param array $t TikTok order payload.
	 * @return string imported|updated|skipped|failed
	 */
	public function import_order( array $t ) {
		$tt_id = isset( $t['id'] ) ? (string) $t['id'] : '';
		if ( '' === $tt_id ) {
			return 'failed';
		}

		$existing = self::find_order( $tt_id );
		if ( $existing ) {
			return $this->sync_status( $existing, $t ) ? 'updated' : 'skipped';
		}

		$lines = isset( $t['line_items'] ) && is_array( $t['line_items'] ) ? $t['line_items'] : array();
		if ( empty( $lines ) ) {
			Logger::warning(
				'orders',
				sprintf( /* translators: %s: order id */ __( 'TikTok order %s has no line items — skipped.', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $tt_id ),
				array( 'reference' => $tt_id )
			);
			return 'failed';
		}

		try {
			$order = wc_create_order(
				array(
					'status'      => 'pending',
					'created_via' => 'tiktok-shop',
				)
			);
			if ( is_wp_error( $order ) ) {
				throw new \Exception( $order->get_error_message() );
			}

			$payment = isset( $t['payment'] ) && is_array( $t['payment'] ) ? $t['payment'] : array();
			if ( ! empty( $payment['currency'] ) ) {
				$order->set_currency( sanitize_text_field( $payment['currency'] ) );
			}

			$unmatched = array();

			// TikTok returns one line_item per unit.
			foreach ( $lines as $line ) {
				$sku   = isset( $line['seller_sku'] ) ? (string) $line['seller_sku'] : '';
				$name  = isset( $line['product_name'] ) ? $line['product_name'] : $sku;
				$price = isset( $line['sale_price'] ) ? (float) $line['sale_price'] : 0.0;

				$product_id = $sku ? wc_get_product_id_by_sku( $sku ) : 0;

				/**
				 * Filter the WooCommerce product matched to a TikTok line item.
				 *
				 * @since 1.0.3
				 *
				 * @param int   $product_id Matched product/variation ID (0 = none).
				 * @param array $line       TikTok line item.
				 * @param array $t          TikTok order payload.
				 */
				$product_id = (int) apply_filters( 'rau_tos_match_product', $product_id, $line, $t );
				$product    = $product_id ? wc_get_product( $product_id ) : null;

				$item = new \WC_Order_Item_Product();
				if ( $product ) {
					$item->set_product( $product );
				} else {
					$item->set_name( self::clean_text( $name ? $name : __( 'Unknown product', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ) );
					if ( $sku ) {
						$unmatched[] = $sku;
					}
				}

				$item->set_quantity( 1 );
				$item->set_subtotal( $price );
				$item->set_total( $price );
				$item->add_meta_data( __( 'TikTok SKU', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $sku, true );
				if ( ! empty( $line['id'] ) ) {
					$item->add_meta_data( __( 'TikTok line item ID', 'rau-tiktok-shop-order-sync-for-woocommerce' ), sanitize_text_field( $line['id'] ), true );
				}
				if ( ! empty( $line['sku_name'] ) ) {
					$item->add_meta_data( __( 'Variation', 'rau-tiktok-shop-order-sync-for-woocommerce' ), sanitize_text_field( $line['sku_name'] ), true );
				}

				$order->add_item( $item );
			}

			// Buyer-paid shipping.
			$shipping_fee = isset( $payment['shipping_fee'] ) ? (float) $payment['shipping_fee'] : 0.0;
			if ( $shipping_fee > 0 ) {
				$ship = new \WC_Order_Item_Shipping();
				$ship->set_method_title( __( 'TikTok Shop delivery', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$ship->set_total( $shipping_fee );
				$order->add_item( $ship );
			}

			// Seller-funded discounts.
			$seller_discount = isset( $payment['seller_discount'] ) ? (float) $payment['seller_discount'] : 0.0;
			if ( $seller_discount > 0 ) {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_name( __( 'TikTok seller discount', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$fee->set_total( -1 * $seller_discount );
				$order->add_item( $fee );
			}

			$this->apply_addresses( $order, $t );

			$method = isset( $t['payment_method_name'] ) ? sanitize_text_field( $t['payment_method_name'] ) : '';
			$order->set_payment_method( 'tiktok-shop' );
			$order->set_payment_method_title(
				$method
					? sprintf( /* translators: %s: payment method */ __( 'TikTok Shop — %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $method )
					: __( 'TikTok Shop', 'rau-tiktok-shop-order-sync-for-woocommerce' )
			);

			$status = isset( $t['status'] ) ? sanitize_text_field( $t['status'] ) : '';

			$order->update_meta_data( self::META_ORDER_ID, $tt_id );
			$order->update_meta_data( self::META_STATUS, $status );
			$order->update_meta_data( self::META_PAYMENT, $method );
			$order->update_meta_data( '_rau_tos_imported_at', gmdate( 'c' ) );

			$order->calculate_totals( false );

			$order->add_order_note(
				sprintf(
					/* translators: 1: TikTok order id, 2: status */
					__( 'Imported from TikTok Shop. Order ID: %1$s. Status: %2$s.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$tt_id,
					$status ? $status : '—'
				)
			);

			if ( $unmatched ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: SKU list */
						__( 'Warning: these TikTok SKUs did not match a WooCommerce product: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
						implode( ', ', array_unique( array_filter( $unmatched ) ) )
					)
				);
			}

			$order->set_status( $this->status_for( $status ), '', true );
			$order->save();


			Logger::success(
				'orders',
				sprintf(
					/* translators: 1: Woo order number, 2: TikTok order id */
					__( 'Imported order #%1$s from TikTok Shop (%2$s).', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$order->get_order_number(),
					$tt_id
				),
				array(
					'reference' => $tt_id,
					'order_id'  => $order->get_id(),
				)
			);

			/**
			 * Fires after a TikTok order is imported.
			 *
			 * @param \WC_Order $order Order.
			 * @param array     $t     TikTok payload.
			 */
			do_action( 'rau_tos_order_imported', $order, $t );

			return 'imported';

		} catch ( \Exception $e ) {
			Logger::error(
				'orders',
				sprintf(
					/* translators: 1: order id, 2: error */
					__( 'Failed to import TikTok order %1$s: %2$s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$tt_id,
					$e->getMessage()
				),
				array( 'reference' => $tt_id )
			);
			return 'failed';
		}
	}

	/**
	 * Reflect a TikTok status change on an existing order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $t     Payload.
	 * @return bool Changed?
	 */
	protected function sync_status( $order, array $t ) {
		$status = isset( $t['status'] ) ? sanitize_text_field( $t['status'] ) : '';
		if ( '' === $status || $status === $order->get_meta( self::META_STATUS ) ) {
			return false;
		}

		$target = $this->status_for( $status );
		$order->update_meta_data( self::META_STATUS, $status );

		if ( $target && ! $order->has_status( $target ) ) {
			$order->set_status(
				$target,
				sprintf( /* translators: %s: TikTok status */ __( 'TikTok Shop status: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $status ),
				true
			);
		}
		$order->save();

		Logger::info(
			'orders',
			sprintf(
				/* translators: 1: order number, 2: status */
				__( 'Order #%1$s updated to TikTok status %2$s.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$order->get_order_number(),
				$status
			),
			array( 'order_id' => $order->get_id() )
		);

		return true;
	}

	/**
	 * Map a TikTok status to a WooCommerce status.
	 *
	 * @param string $status TikTok status.
	 * @return string
	 */
	protected function status_for( $status ) {
		switch ( strtoupper( (string) $status ) ) {
			case 'CANCELLED':
				$target = Settings::get( 'order_status_cancelled', 'cancelled' );
				break;
			case 'DELIVERED':
			case 'COMPLETED':
				$target = Settings::get( 'order_status_delivered', 'completed' );
				break;
			case 'IN_TRANSIT':
			case 'AWAITING_COLLECTION':
				$target = Settings::get( 'order_status_shipped', 'completed' );
				break;
			default:
				$target = Settings::get( 'order_status_new', 'processing' );
		}

		/**
		 * Filter the WooCommerce status used for a TikTok order status.
		 *
		 * @since 1.0.3
		 *
		 * @param string $target WooCommerce status (without the wc- prefix).
		 * @param string $status TikTok order status.
		 */
		return (string) apply_filters( 'rau_tos_status_for', $target, (string) $status );
	}

	/**
	 * Map the TikTok recipient address onto the order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $t     Payload.
	 * @return void
	 */
	protected function apply_addresses( $order, array $t ) {
		$r = isset( $t['recipient_address'] ) && is_array( $t['recipient_address'] ) ? $t['recipient_address'] : array();

		$full = isset( $r['name'] ) ? trim( (string) $r['name'] ) : '';
		$first = $full;
		$last  = '';
		if ( false !== strpos( $full, ' ' ) ) {
			$parts = explode( ' ', $full );
			$last  = array_pop( $parts );
			$first = implode( ' ', $parts );
		}

		// TikTok supplies district_info levels (country → state → city → district).
		$state = '';
		$city  = '';
		if ( ! empty( $r['district_info'] ) && is_array( $r['district_info'] ) ) {
			foreach ( $r['district_info'] as $level ) {
				$type = isset( $level['address_level_name'] ) ? strtolower( $level['address_level_name'] ) : '';
				$name = isset( $level['address_name'] ) ? sanitize_text_field( $level['address_name'] ) : '';
				if ( 'state' === $type || 'province' === $type ) {
					$state = $name;
				} elseif ( 'city' === $type ) {
					$city = $name;
				}
			}
		}

		$address = array(
			'first_name' => sanitize_text_field( $first ),
			'last_name'  => sanitize_text_field( $last ),
			'address_1'  => isset( $r['address_line1'] ) ? sanitize_text_field( $r['address_line1'] ) : '',
			'address_2'  => isset( $r['address_line2'] ) ? sanitize_text_field( $r['address_line2'] ) : '',
			'city'       => $city ? $city : ( isset( $r['city'] ) ? sanitize_text_field( $r['city'] ) : '' ),
			'state'      => $state,
			'postcode'   => isset( $r['postal_code'] ) ? sanitize_text_field( $r['postal_code'] ) : '',
			'country'    => isset( $r['region_code'] ) ? strtoupper( substr( sanitize_text_field( $r['region_code'] ), 0, 2 ) ) : '',
		);

		$billing          = $address;
		$billing['phone'] = isset( $r['phone_number'] ) ? sanitize_text_field( $r['phone_number'] ) : '';
		$billing['email'] = isset( $t['buyer_email'] ) ? sanitize_email( $t['buyer_email'] ) : '';

		$order->set_address( $billing, 'billing' );
		$order->set_address( $address, 'shipping' );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Clean marketplace text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean_text( $text ) {
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return sanitize_text_field( $text );
	}

	/**
	 * Find an imported order.
	 *
	 * Works with both order storage types: HPOS reads `meta_query`, while
	 * the legacy posts storage ignores `meta_query` in wc_get_orders() and
	 * only honours the `meta_key` / `meta_value` shorthand. Both are passed,
	 * and the match is double-checked so an unrelated order is never returned.
	 *
	 * @param string $tiktok_order_id TikTok order ID.
	 * @return \WC_Order|null
	 */
	public static function find_order( $tiktok_order_id ) {
		$tiktok_order_id = (string) $tiktok_order_id;
		if ( '' === $tiktok_order_id ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'status'     => 'any',
				'type'       => 'shop_order',
				'return'     => 'objects',
				'meta_key'   => self::META_ORDER_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $tiktok_order_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => self::META_ORDER_ID,
						'value'   => $tiktok_order_id,
						'compare' => '=',
					),
				),
			)
		);

		foreach ( $orders as $order ) {
			if ( $order instanceof \WC_Order && (string) $order->get_meta( self::META_ORDER_ID ) === $tiktok_order_id ) {
				return $order;
			}
		}
		return null;
	}

}
