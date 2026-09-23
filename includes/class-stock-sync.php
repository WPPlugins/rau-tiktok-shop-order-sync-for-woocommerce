<?php
/**
 * Pushes WooCommerce stock levels up to TikTok Shop.
 *
 * TikTok addresses inventory by product ID + SKU ID, so the seller SKU is
 * mapped once from the product catalogue and cached.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Stock synchronisation (Woo → TikTok).
 */
class StockSync {

	const MAP_OPTION  = 'rau_tos_sku_map';
	const MAX_PER_RUN = 150;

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
	 * Run a stock push.
	 *
	 * @return array
	 */
	public function run() {
		$summary = array(
			'pushed'  => 0,
			'skipped' => 0,
			'failed'  => 0,
			'message' => '',
		);

		if ( ! Settings::is_enabled() || 'yes' !== Settings::get( 'stock_enabled' ) ) {
			$summary['message'] = __( 'Stock sync is disabled.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}

		$this->client->maybe_refresh_token();

		$map = $this->sku_map();
		if ( is_wp_error( $map ) ) {
			$summary['message'] = $map->get_error_message();
			return $summary;
		}
		if ( empty( $map ) ) {
			$summary['message'] = __( 'No TikTok products found to match against.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			return $summary;
		}

		$rows      = $this->collect();
		$warehouse = (string) Settings::get( 'warehouse_id' );
		$grouped   = array();

		// Group SKUs by TikTok product so each product needs a single call.
		foreach ( $rows as $row ) {
			$sku = $row['sku'];
			if ( ! isset( $map[ $sku ] ) ) {
				$summary['skipped']++;
				continue;
			}
			$product_id = $map[ $sku ]['product_id'];
			$grouped[ $product_id ][] = array(
				'id'           => $map[ $sku ]['sku_id'],
				'quantity'     => $row['quantity'],
				'warehouse_id' => $warehouse,
			);
		}

		$done = 0;
		foreach ( $grouped as $product_id => $skus ) {
			if ( $done >= self::MAX_PER_RUN ) {
				break;
			}

			$result = $this->client->update_inventory( (string) $product_id, $skus );
			$done  += count( $skus );

			if ( is_wp_error( $result ) ) {
				$summary['failed'] += count( $skus );
				Logger::error(
					'stock',
					sprintf(
						/* translators: 1: product id, 2: error */
						__( 'Inventory update failed for TikTok product %1$s: %2$s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
						$product_id,
						$result->get_error_message()
					),
					array( 'reference' => (string) $product_id )
				);
				continue;
			}

			$summary['pushed'] += count( $skus );
		}

		Settings::update( array( 'last_stock_sync' => time() ) );

		if ( $summary['pushed'] ) {
			Logger::success(
				'stock',
				sprintf(
					/* translators: 1: pushed, 2: skipped */
					__( 'Pushed inventory for %1$d SKUs (%2$d skipped — no matching TikTok SKU).', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$summary['pushed'],
					$summary['skipped']
				)
			);
		}

		return $summary;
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
	}
}
