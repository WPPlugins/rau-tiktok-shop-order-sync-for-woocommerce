<?php
/**
 * Pushes WooCommerce stock levels up to TikTok Shop.
 *
 * TikTok addresses inventory by product ID + SKU ID, so the seller SKU is
 * mapped once from the product catalogue and cached.
 *
 * Every matched SKU is pushed. Large catalogues are worked through in
 * time-boxed batches: the position is saved and a follow-up batch is queued
 * in the background until the whole catalogue has been sent.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Stock synchronisation (Woo → TikTok).
 */
class StockSync {

	const MAP_OPTION    = 'rau_tos_sku_map';
	const CURSOR_OPTION = 'rau_tos_stock_cursor';
	const LOCK          = 'rau_tos_stock_running';

	/**
	 * Most SKUs listed per category in one log entry (keeps log rows small).
	 */
	const LIST_LIMIT = 500;

	/**
	 * API client.
	 *
	 * @var ApiClient
	 */
	protected $client;

	/**
	 * Products collected without a WooCommerce SKU ("Name (#ID)").
	 *
	 * @var string[]
	 */
	protected $no_sku = array();

	/**
	 * Constructor.
	 *
	 * @param ApiClient|null $client Client.
	 */
	public function __construct( ?ApiClient $client = null ) {
		$this->client = $client ? $client : new ApiClient();
	}

	/**
	 * Run a stock push.
	 *
	 * @param string $mode 'manual' (Push stock now — starts from the top),
	 *                     'batch' (queued follow-up batch) or 'scheduled' (hourly job).
	 * @return array Summary: pushed, failed, skipped, no_sku, remaining, message, level.
	 */
	public function run( $mode = 'scheduled' ) {
		$summary = array(
			'pushed'    => 0,
			'failed'    => 0,
			'skipped'   => 0,
			'no_sku'    => 0,
			'remaining' => 0,
			'message'   => '',
			'level'     => Logger::LEVEL_SUCCESS,
		);

		if ( ! Settings::is_ready() ) {
			$summary['level']   = Logger::LEVEL_WARNING;
			$summary['message'] = __( 'Connect your TikTok Shop first.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			if ( 'scheduled' !== $mode ) {
				Logger::warning( 'stock', $summary['message'] );
			}
			return $summary;
		}

		// The settings toggles control the hourly job only, never a manual push.
		if ( 'scheduled' === $mode && ( ! Settings::is_enabled() || 'yes' !== Settings::get( 'stock_enabled' ) ) ) {
			$summary['level']   = Logger::LEVEL_WARNING;
			$summary['message'] = __( 'Scheduled stock sync is turned off.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}

		if ( get_transient( self::LOCK ) ) {
			$summary['level']   = Logger::LEVEL_WARNING;
			$summary['message'] = __( 'A stock push is already running. Check the Sync log in a minute.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}

		$budget = max( 5, (int) apply_filters( 'rau_tos_stock_time_budget', 25 ) );
		set_transient( self::LOCK, 1, $budget + 120 );

		try {
			if ( 'manual' === $mode ) {
				// A manual push always covers the whole catalogue from the top.
				delete_option( self::CURSOR_OPTION );
				Scheduler::clear_stock_batch();
			}
			return $this->push( $summary, $budget );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Push one time-boxed batch, continuing from the saved position.
	 *
	 * @param array $summary Summary skeleton.
	 * @param int   $budget  Seconds this batch may spend on API calls.
	 * @return array
	 */
	protected function push( array $summary, $budget ) {
		$this->client->maybe_refresh_token();

		$map = $this->sku_map();
		if ( is_wp_error( $map ) ) {
			$summary['level']   = Logger::LEVEL_ERROR;
			$summary['message'] = sprintf(
				/* translators: %s: error message */
				__( 'Could not load your TikTok products: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$map->get_error_message()
			);
			Logger::error( 'stock', $summary['message'] );
			return $summary;
		}
		if ( empty( $map ) ) {
			$summary['level']   = Logger::LEVEL_WARNING;
			$summary['message'] = __( 'No active TikTok products were found to match against. Only listings with the Live/Active status are synced.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			Logger::warning( 'stock', $summary['message'] );
			return $summary;
		}

		$rows      = $this->collect();
		$warehouse = (string) Settings::get( 'warehouse_id' );
		$grouped   = array();
		$skipped   = array();

		// Group SKUs by TikTok product so each product needs a single call.
		foreach ( $rows as $row ) {
			$sku = (string) $row['sku'];
			if ( ! isset( $map[ $sku ] ) ) {
				$skipped[] = $sku;
				continue;
			}
			$grouped[ (string) $map[ $sku ]['product_id'] ][] = array(
				'id'           => $map[ $sku ]['sku_id'],
				'quantity'     => $row['quantity'],
				'warehouse_id' => $warehouse,
				'sku'          => $sku,
			);
		}

		$product_ids = array_keys( $grouped );
		$total       = count( $product_ids );
		$cursor      = (int) get_option( self::CURSOR_OPTION, 0 );
		if ( $cursor < 0 || $cursor >= $total ) {
			$cursor = 0;
		}
		$first_batch = ( 0 === $cursor );

		$pushed  = array();
		$failed  = array();
		$started = microtime( true );
		$i       = $cursor;

		for ( ; $i < $total; $i++ ) {
			// Always do at least one product, then respect the time budget.
			if ( $i > $cursor && ( microtime( true ) - $started ) >= $budget ) {
				break;
			}

			$skus   = $grouped[ $product_ids[ $i ] ];
			$result = $this->client->update_inventory( (string) $product_ids[ $i ], $skus );

			if ( is_wp_error( $result ) ) {
				foreach ( $skus as $sku ) {
					$failed[] = $sku['sku'] . ' — ' . $result->get_error_message();
				}
				continue;
			}

			$errors = $this->sku_errors( $result );
			foreach ( $skus as $sku ) {
				$id = (string) $sku['id'];
				if ( isset( $errors[ $id ] ) || isset( $errors['*'] ) ) {
					$failed[] = $sku['sku'] . ' — ' . ( isset( $errors[ $id ] ) ? $errors[ $id ] : $errors['*'] );
				} else {
					$pushed[] = $sku['sku'] . ' → ' . (int) $sku['quantity'];
				}
			}
		}

		$remaining_skus = 0;
		for ( $j = $i; $j < $total; $j++ ) {
			$remaining_skus += count( $grouped[ $product_ids[ $j ] ] );
		}

		if ( $i < $total ) {
			update_option( self::CURSOR_OPTION, $i, false );
			Scheduler::queue_stock_batch();
		} else {
			delete_option( self::CURSOR_OPTION );
		}
		Settings::update( array( 'last_stock_sync' => time() ) );

		$summary['pushed']    = count( $pushed );
		$summary['failed']    = count( $failed );
		$summary['remaining'] = $remaining_skus;
		if ( $first_batch ) {
			$summary['skipped'] = count( $skipped );
			$summary['no_sku']  = count( $this->no_sku );
		}

		if ( $summary['failed'] || ( 0 === $summary['pushed'] && 0 === $remaining_skus ) ) {
			$summary['level'] = $summary['pushed'] ? Logger::LEVEL_WARNING : Logger::LEVEL_ERROR;
		}
		if ( 0 === $summary['failed'] && 0 === $summary['pushed'] && 0 === $total ) {
			$summary['level'] = Logger::LEVEL_WARNING;
		}

		if ( $first_batch ) {
			/* translators: 1: SKUs pushed, 2: SKUs failed */
			$format = __( 'Stock push: %1$d SKUs pushed, %2$d failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
		} else {
			/* translators: 1: SKUs pushed, 2: SKUs failed */
			$format = __( 'Stock push (continued): %1$d SKUs pushed, %2$d failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
		}
		$message = sprintf( $format, $summary['pushed'], $summary['failed'] );
		if ( $first_batch ) {
			$message .= ' ' . sprintf(
				/* translators: 1: SKUs without a TikTok match, 2: products without a WooCommerce SKU */
				__( '%1$d skipped (no matching TikTok seller SKU), %2$d products have no WooCommerce SKU.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$summary['skipped'],
				$summary['no_sku']
			);
		}
		if ( $remaining_skus ) {
			$message .= ' ' . sprintf(
				/* translators: %d: SKUs still to push */
				__( '%d SKUs remaining — continuing in the background.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$remaining_skus
			);
		} elseif ( ! $first_batch ) {
			$message .= ' ' . __( 'All SKUs have now been pushed.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
		}
		$summary['message'] = $message;

		$detail = array(
			'pushed (SKU → quantity)' => $this->limit( $pushed ),
			'failed'                  => $this->limit( $failed ),
		);
		if ( $first_batch ) {
			$detail['skipped — no matching TikTok seller SKU'] = $this->limit( $skipped );
			$detail['products without a WooCommerce SKU']     = $this->limit( $this->no_sku );
		}
		$detail['remaining SKUs'] = $remaining_skus;

		Logger::log( $summary['level'], 'stock', $message, array( 'detail' => $detail ) );

		return $summary;
	}

	/**
	 * Per-SKU errors TikTok may report inside a successful response.
	 *
	 * @param mixed $result Response data.
	 * @return array SKU ID => message ('*' = whole product).
	 */
	protected function sku_errors( $result ) {
		$errors = array();
		if ( ! is_array( $result ) || empty( $result['errors'] ) || ! is_array( $result['errors'] ) ) {
			return $errors;
		}
		foreach ( $result['errors'] as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$message = ! empty( $error['message'] ) ? (string) $error['message'] : __( 'Rejected by TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			if ( isset( $error['code'] ) ) {
				$message = sprintf( '%s (TikTok code %s)', $message, (string) $error['code'] );
			}
			$sku_id = '';
			if ( isset( $error['detail']['sku_id'] ) ) {
				$sku_id = (string) $error['detail']['sku_id'];
			} elseif ( isset( $error['sku_id'] ) ) {
				$sku_id = (string) $error['sku_id'];
			}
			$errors[ '' !== $sku_id ? $sku_id : '*' ] = $message;
		}
		return $errors;
	}

	/**
	 * Cap a list for the log.
	 *
	 * @param array $list Items.
	 * @return array
	 */
	protected function limit( array $list ) {
		if ( count( $list ) <= self::LIST_LIMIT ) {
			return array_values( $list );
		}
		$more   = count( $list ) - self::LIST_LIMIT;
		$list   = array_slice( array_values( $list ), 0, self::LIST_LIMIT );
		$list[] = sprintf(
			/* translators: %d: number of further items */
			__( '… and %d more', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			$more
		);
		return $list;
	}

	/**
	 * Build (and cache) the seller SKU → TikTok product/SKU ID map.
	 *
	 * @param bool $force Rebuild even when cached.
	 * @return array|\WP_Error
	 */
	public function sku_map( $force = false ) {
		$cached = get_option( self::MAP_OPTION, array() );
		if ( ! $force && is_array( $cached ) && ! empty( $cached['map'] ) && isset( $cached['built_at'] )
			&& ( time() - (int) $cached['built_at'] ) < DAY_IN_SECONDS ) {
			return $cached['map'];
		}

		$map        = array();
		$page_token = '';
		$pages      = 0;

		do {
			$result = $this->client->search_products(
				array(
					'page_size'  => 50,
					'page_token' => $page_token,
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			foreach ( $result['products'] as $product ) {
				$product_id = isset( $product['id'] ) ? (string) $product['id'] : '';
				$skus       = isset( $product['skus'] ) && is_array( $product['skus'] ) ? $product['skus'] : array();
				foreach ( $skus as $sku ) {
					$seller_sku = isset( $sku['seller_sku'] ) ? (string) $sku['seller_sku'] : '';
					$sku_id     = isset( $sku['id'] ) ? (string) $sku['id'] : '';
					if ( '' !== $seller_sku && '' !== $sku_id && '' !== $product_id ) {
						$map[ $seller_sku ] = array(
							'product_id' => $product_id,
							'sku_id'     => $sku_id,
						);
					}
				}
			}

			$page_token = $result['next'];
			++$pages;
		} while ( $page_token && $pages < 20 );

		update_option(
			self::MAP_OPTION,
			array(
				'map'      => $map,
				'built_at' => time(),
			),
			false
		);

		return $map;
	}

	/**
	 * Collect SKU/quantity rows.
	 *
	 * @return array
	 */
	protected function collect() {
		$rows  = array();
		$paged = 1;

		do {
			$products = wc_get_products(
				array(
					'status'  => 'publish',
					'limit'   => 200,
					'page'    => $paged,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				)
			);

			if ( empty( $products ) ) {
				break;
			}

			foreach ( $products as $product ) {
				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $child_id ) {
						$child = wc_get_product( $child_id );
						if ( $child ) {
							$row = $this->row_for( $child );
							if ( $row ) {
								$rows[] = $row;
							}
						}
					}
					continue;
				}

				$row = $this->row_for( $product );
				if ( $row ) {
					$rows[] = $row;
				}
			}

			++$paged;
		} while ( count( $products ) === 200 );

		/**
		 * Filter the stock rows pushed to TikTok Shop.
		 *
		 * @param array $rows Rows.
		 */
		return apply_filters( 'rau_tos_stock_rows', $rows );
	}

	/**
	 * Build one row.
	 *
	 * @param \WC_Product $product Product.
	 * @return array|null
	 */
	protected function row_for( $product ) {
		$sku = $product->get_sku();
		if ( ! $sku ) {
			$this->no_sku[] = sprintf( '%s (#%d)', $product->get_name(), $product->get_id() );
			return null;
		}

		if ( ! $product->is_in_stock() ) {
			$qty = 0;
		} elseif ( $product->managing_stock() ) {
			$qty = max( 0, (int) $product->get_stock_quantity() );
		} else {
			$qty = (int) apply_filters( 'rau_tos_unmanaged_stock_value', 999, $product );
		}

		$buffer = (int) apply_filters( 'rau_tos_stock_buffer', 0, $product );
		if ( $buffer > 0 && $qty > 0 ) {
			$qty = max( 0, $qty - $buffer );
		}

		return array(
			'sku'      => (string) $sku,
			'quantity' => $qty,
		);
	}

	/**
	 * Forget the cached map.
	 *
	 * @return void
	 */
	public static function clear_map() {
		delete_option( self::MAP_OPTION );
		delete_option( self::CURSOR_OPTION );
	}
}
