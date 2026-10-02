<?php
/**
 * TikTok Shop Partner API client (API version 202309).
 *
 * Base: https://open-api.tiktokglobalshop.com
 *
 * Signature algorithm (verified against TikTok's published worked example):
 *   1. Take all query parameters except `sign` and `access_token`.
 *   2. Sort the keys alphabetically.
 *   3. Concatenate them as {key}{value} with no separators.
 *   4. Prefix the request path.
 *   5. Append the *exact* request body bytes (unless multipart/form-data).
 *   6. Wrap the whole string with the app secret on both sides.
 *   7. HMAC-SHA256 keyed with the app secret, lower-case hex.
 *
 * The access token travels in the `x-tts-access-token` header and is never
 * part of the signature.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Signed HTTP client for TikTok Shop.
 */
class ApiClient {

	/**
	 * Settings snapshot.
	 *
	 * @var array
	 */
	protected $s;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->s = Settings::all();
	}

	/**
	 * Refresh the settings snapshot.
	 *
	 * @return void
	 */
	public function reload() {
		$this->s = Settings::all();
	}

	/**
	 * Build the request signature.
	 *
	 * @param string $path       Request path, e.g. '/order/202309/orders/search'.
	 * @param array  $params     Query parameters (sign/access_token are ignored).
	 * @param string $body       Exact JSON body string ('' when there is none).
	 * @param string $app_secret App secret.
	 * @return string Lower-case hex HMAC-SHA256.
	 */
	public static function sign( $path, array $params, $body, $app_secret ) {
		unset( $params['sign'], $params['access_token'] );
		ksort( $params, SORT_STRING );

		$input = $path;
		foreach ( $params as $key => $value ) {
			$input .= $key . $value;
		}

		if ( '' !== (string) $body ) {
			$input .= $body;
		}

		$input = $app_secret . $input . $app_secret;

		return hash_hmac( 'sha256', $input, $app_secret );
	}

	/**
	 * Perform a signed request.
	 *
	 * @param string $method     GET|POST|PUT.
	 * @param string $path       Path beginning with a slash.
	 * @param array  $params     Extra query parameters.
	 * @param array  $body       Body payload (encoded to JSON).
	 * @param bool   $with_shop  Append the shop_cipher parameter.
	 * @param bool   $retry_auth Refresh the token once and retry when TikTok rejects it.
	 * @return array|\WP_Error Decoded response `data`, or WP_Error.
	 */
	public function request( $method, $path, array $params = array(), ?array $body = null, $with_shop = true, $retry_auth = true ) {
		if ( empty( $this->s['app_key'] ) || empty( $this->s['app_secret'] ) ) {
			return new \WP_Error( 'rau_tos_no_app', __( 'TikTok Shop App Key or App Secret is missing.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}
		if ( empty( $this->s['access_token'] ) ) {
			return new \WP_Error( 'rau_tos_no_token', __( 'Not authorised yet — connect your TikTok Shop first.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$query = array_merge(
			$params,
			array(
				'app_key'   => $this->s['app_key'],
				'timestamp' => (string) time(), // 10-digit Unix timestamp.
			)
		);

		if ( $with_shop && ! empty( $this->s['shop_cipher'] ) ) {
			$query['shop_cipher'] = $this->s['shop_cipher'];
		}

		// The body must be signed and sent byte-for-byte identically.
		$body_json = null === $body ? '' : wp_json_encode( $body );
		if ( false === $body_json ) {
			$body_json = '';
		}

		$query['sign'] = self::sign( $path, $query, $body_json, $this->s['app_secret'] );

		$url  = RAU_TOS_API_BASE . $path . '?' . http_build_query( $query );
		$args = array(
			'method'  => strtoupper( $method ),
			'timeout' => 45,
			'headers' => array(
				'x-tts-access-token' => $this->s['access_token'],
				'content-type'       => 'application/json',
				'Accept'             => 'application/json',
				'User-Agent'         => 'RAU-TikTok-Orders-Sync/' . RAU_TOS_VERSION . '; ' . home_url( '/' ),
			),
		);

		if ( '' !== $body_json ) {
			$args['body'] = $body_json;
		}

		$attempts = 0;
		$max      = 3;

		do {
			++$attempts;
			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				if ( $attempts < $max ) {
					sleep( min( 5, $attempts * 2 ) );
					continue;
				}
				Logger::error(
					'api',
					sprintf( /* translators: %s: error */ __( 'HTTP request failed: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ), $response->get_error_message() ),
					array( 'reference' => $path )
				);
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ( 429 === $code || $code >= 500 ) && $attempts < $max ) {
				sleep( min( 10, $attempts * 3 ) );
				continue;
			}
			break;
		} while ( $attempts <= $max );

		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		$http_status = (int) wp_remote_retrieve_response_code( $response );

		if ( ! is_array( $data ) ) {
			$message = sprintf(
				/* translators: %d: HTTP status code */
				__( 'TikTok Shop returned a response that could not be read (HTTP %d).', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$http_status
			);
			Logger::error(
				'api',
				$message,
				array(
					'reference' => $path,
					'detail'    => array(
						'http_status' => $http_status,
						'body'        => substr( (string) $raw, 0, 500 ),
					),
				)
			);
			return new \WP_Error( 'rau_tos_bad_json', $message );
		}

		// TikTok reports failures in the payload: code 0 means success.
		$api_code = isset( $data['code'] ) ? (int) $data['code'] : 0;
		if ( 0 !== $api_code ) {
			$raw_message = ! empty( $data['message'] ) ? (string) $data['message'] : '';
			$request_id  = ! empty( $data['request_id'] ) ? (string) $data['request_id'] : '';
			$is_token    = in_array( $api_code, array( 105000, 105001, 105002, 36004003 ), true );

			// A rejected token: refresh once and retry before giving up.
			if ( $is_token && $retry_auth && ! empty( $this->s['refresh_token'] ) ) {
				$refreshed = $this->refresh_token();
				if ( ! is_wp_error( $refreshed ) ) {
					return $this->request( $method, $path, $params, $body, $with_shop, false );
				}
			}

			if ( $is_token ) {
				$hint = __( 'TikTok Shop rejected the access token. Check that your app has the required API scopes and that the shop\'s seller account approved it, then reconnect.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			} elseif ( false !== stripos( $raw_message, 'sign' ) ) {
				$hint = __( 'TikTok Shop rejected the request signature — check the App Key and App Secret.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			} else {
				$hint = __( 'TikTok Shop returned an error.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			}

			$message = sprintf(
				/* translators: 1: friendly hint, 2: TikTok error code, 3: TikTok error message */
				__( '%1$s (TikTok code %2$d: %3$s)', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				$hint,
				$api_code,
				$raw_message
			);

			Logger::error(
				'api',
				$message,
				array(
					'reference' => $path,
					'detail'    => array(
						'code'        => $api_code,
						'message'     => $raw_message,
						'request_id'  => $request_id,
						'http_status' => $http_status,
					),
				)
			);

			return new \WP_Error(
				'rau_tos_api_' . $api_code,
				$message,
				array(
					'code'       => $api_code,
					'path'       => $path,
					'request_id' => $request_id,
				)
			);
		}

		return isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
	}

	/* ---------------------------------------------------------------------
	 * Authorisation (these endpoints are NOT signed)
	 * ------------------------------------------------------------------ */

	/**
	 * URL the seller visits to authorise the app.
	 *
	 * @param string $state Opaque state value.
	 * @return string
	 */
	public function authorization_url( $state = '' ) {
		return add_query_arg(
			array(
				'service_id' => $this->s['service_id'],
				'state'      => $state,
			),
			'https://services.tiktokshop.com/open/authorize'
		);
	}

	/**
	 * Exchange an auth code for tokens.
	 *
	 * @param string $auth_code Authorisation code.
	 * @return array|\WP_Error
	 */
	public function create_token( $auth_code ) {
		return $this->token_request(
			'/api/v2/token/get',
			array(
				'app_key'    => $this->s['app_key'],
				'app_secret' => $this->s['app_secret'],
				'auth_code'  => $auth_code,
				'grant_type' => 'authorized_code',
			)
		);
	}

	/**
	 * Refresh the access token.
	 *
	 * @return array|\WP_Error
	 */
	public function refresh_token() {
		if ( empty( $this->s['refresh_token'] ) ) {
			return new \WP_Error( 'rau_tos_no_refresh', __( 'No refresh token stored — reconnect your TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$result = $this->token_request(
			'/api/v2/token/refresh',
			array(
				'app_key'       => $this->s['app_key'],
				'app_secret'    => $this->s['app_secret'],
				'refresh_token' => $this->s['refresh_token'],
				'grant_type'    => 'refresh_token',
			)
		);

		if ( ! is_wp_error( $result ) ) {
			Settings::update( array( 'last_token_refresh' => time() ) );
			Logger::success( 'auth', __( 'Access token refreshed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		return $result;
	}

	/**
	 * Call an auth endpoint and store the resulting tokens.
	 *
	 * @param string $path  Auth path.
	 * @param array  $query Query args.
	 * @return array|\WP_Error
	 */
	protected function token_request( $path, array $query ) {
		$response = wp_remote_get(
			RAU_TOS_AUTH_BASE . $path . '?' . http_build_query( $query ),
			array(
				'timeout' => 30,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::error( 'auth', $response->get_error_message() );
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'rau_tos_bad_json', __( 'The authorisation response could not be read.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		if ( ! empty( $data['code'] ) ) {
			$message = ! empty( $data['message'] ) ? $data['message'] : __( 'TikTok Shop rejected the authorisation request.', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			Logger::error( 'auth', $message );
			return new \WP_Error( 'rau_tos_auth', $message );
		}

		$payload = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$this->store_token( $payload );

		return $payload;
	}

	/**
	 * Persist a token payload.
	 *
	 * @param array $data Payload.
	 * @return void
	 */
	protected function store_token( array $data ) {
		$update = array();

		if ( ! empty( $data['access_token'] ) ) {
			$update['access_token'] = $data['access_token'];
		}
		if ( ! empty( $data['refresh_token'] ) ) {
			$update['refresh_token'] = $data['refresh_token'];
		}
		// TikTok returns absolute expiry timestamps.
		if ( ! empty( $data['access_token_expire_in'] ) ) {
			$update['token_expires_at'] = (int) $data['access_token_expire_in'];
		}
		if ( ! empty( $data['refresh_token_expire_in'] ) ) {
			$update['refresh_expires_at'] = (int) $data['refresh_token_expire_in'];
		}
		if ( ! empty( $data['seller_name'] ) ) {
			$update['seller_name'] = sanitize_text_field( $data['seller_name'] );
		}

		if ( $update ) {
			Settings::update( $update );
			$this->reload();
		}
	}

	/**
	 * Refresh the token when it is close to expiry.
	 *
	 * @return void
	 */
	public function maybe_refresh_token() {
		if ( Settings::has_app() && ! empty( $this->s['refresh_token'] ) && Settings::token_expiring() ) {
			$this->refresh_token();
		}
	}

	/* ---------------------------------------------------------------------
	 * Shops
	 * ------------------------------------------------------------------ */

	/**
	 * List authorised shops (also used as the connection test).
	 *
	 * The shop_cipher is required by most other endpoints, so this is called
	 * right after authorising.
	 *
	 * @return array|\WP_Error
	 */
	public function get_authorized_shops() {
		$result = $this->request( 'GET', '/authorization/' . RAU_TOS_API_VERSION . '/shops', array(), null, false );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['shops'] ) && is_array( $result['shops'] ) ? $result['shops'] : array();
	}

	/* ---------------------------------------------------------------------
	 * Orders
	 * ------------------------------------------------------------------ */

	/**
	 * Search orders.
	 *
	 * @param array $args create_time_ge, order_status, page_size, page_token.
	 * @return array|\WP_Error ['orders' => array, 'next' => string]
	 */
	public function search_orders( array $args = array() ) {
		$params = array(
			'page_size' => isset( $args['page_size'] ) ? min( 100, (int) $args['page_size'] ) : 50,
			'sort_field' => 'create_time',
			'sort_order' => 'DESC',
		);
		if ( ! empty( $args['page_token'] ) ) {
			$params['page_token'] = $args['page_token'];
		}

		$body = array();
		if ( ! empty( $args['create_time_ge'] ) ) {
			$body['create_time_ge'] = (int) $args['create_time_ge'];
		}
		if ( ! empty( $args['order_status'] ) ) {
			$body['order_status'] = $args['order_status'];
		}

		$result = $this->request( 'POST', '/order/' . RAU_TOS_API_VERSION . '/orders/search', $params, $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'orders' => isset( $result['orders'] ) && is_array( $result['orders'] ) ? $result['orders'] : array(),
			'next'   => isset( $result['next_page_token'] ) ? $result['next_page_token'] : '',
		);
	}

	/**
	 * Fetch full order detail for up to 50 IDs.
	 *
	 * @param array $ids Order IDs.
	 * @return array|\WP_Error
	 */
	public function get_orders( array $ids ) {
		if ( empty( $ids ) ) {
			return array();
		}
		$result = $this->request(
			'GET',
			'/order/' . RAU_TOS_API_VERSION . '/orders',
			array( 'ids' => implode( ',', array_map( 'strval', array_slice( $ids, 0, 50 ) ) ) )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['orders'] ) && is_array( $result['orders'] ) ? $result['orders'] : array();
	}

	/* ---------------------------------------------------------------------
	 * Fulfilment
	 * ------------------------------------------------------------------ */

	/**
	 * Packages belonging to an order.
	 *
	 * @param string $order_id Order ID.
	 * @return array|\WP_Error
	 */
	public function get_order_packages( $order_id ) {
		$result = $this->request(
			'GET',
			'/fulfillment/' . RAU_TOS_API_VERSION . '/orders/' . rawurlencode( $order_id ) . '/packages'
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['packages'] ) && is_array( $result['packages'] ) ? $result['packages'] : array();
	}

	/**
	 * Mark a package shipped.
	 *
	 * @param string $package_id      Package ID.
	 * @param string $tracking_number Tracking number.
	 * @param string $provider_id     Shipping provider ID.
	 * @return array|\WP_Error
	 */
	public function ship_package( $package_id, $tracking_number = '', $provider_id = '' ) {
		$body = array();
		if ( '' !== $tracking_number ) {
			$body['tracking_number'] = $tracking_number;
		}
		if ( '' !== $provider_id ) {
			$body['shipping_provider_id'] = $provider_id;
		}

		return $this->request(
			'POST',
			'/fulfillment/' . RAU_TOS_API_VERSION . '/packages/' . rawurlencode( $package_id ) . '/ship',
			array(),
			$body
		);
	}

	/**
	 * Retrieve the shipping document (label) for a package.
	 *
	 * @param string $package_id Package ID.
	 * @param string $type       SHIPPING_LABEL|PACKING_SLIP|SHIPPING_LABEL_AND_PACKING_SLIP.
	 * @return array|\WP_Error   Contains doc_url.
	 */
	public function get_shipping_document( $package_id, $type = 'SHIPPING_LABEL' ) {
		return $this->request(
			'GET',
			'/fulfillment/' . RAU_TOS_API_VERSION . '/packages/' . rawurlencode( $package_id ) . '/shipping_documents',
			array(
				'document_type' => $type,
				'document_size' => 'A6',
			)
		);
	}

	/**
	 * Shipping providers available for a package.
	 *
	 * @param string $package_id Package ID.
	 * @return array|\WP_Error
	 */
	public function get_shipping_providers( $package_id ) {
		$result = $this->request(
			'GET',
			'/fulfillment/' . RAU_TOS_API_VERSION . '/packages/' . rawurlencode( $package_id ) . '/shipping_providers'
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['shipping_providers'] ) ? $result['shipping_providers'] : array();
	}

	/* ---------------------------------------------------------------------
	 * Inventory
	 * ------------------------------------------------------------------ */

	/**
	 * Update inventory for a product's SKUs.
	 *
	 * @param string $product_id TikTok product ID.
	 * @param array  $skus       Each: ['id' => sku_id, 'quantity' => int, 'warehouse_id' => string].
	 * @return array|\WP_Error
	 */
	public function update_inventory( $product_id, array $skus ) {
		$payload = array( 'skus' => array() );

		foreach ( $skus as $sku ) {
			$row = array(
				'id'                 => (string) $sku['id'],
				'inventory'          => array(
					array( 'quantity' => max( 0, (int) $sku['quantity'] ) ),
				),
			);
			if ( ! empty( $sku['warehouse_id'] ) ) {
				$row['inventory'][0]['warehouse_id'] = (string) $sku['warehouse_id'];
			}
			$payload['skus'][] = $row;
		}

		return $this->request(
			'POST',
			'/product/' . RAU_TOS_API_VERSION . '/products/' . rawurlencode( $product_id ) . '/inventory/update',
			array(),
			$payload
		);
	}

	/**
	 * Search products (used to map SKUs to TikTok product/SKU IDs).
	 *
	 * @param array $args page_size, page_token, status.
	 * @return array|\WP_Error
	 */
	public function search_products( array $args = array() ) {
		$params = array(
			'page_size' => isset( $args['page_size'] ) ? min( 100, (int) $args['page_size'] ) : 50,
		);
		if ( ! empty( $args['page_token'] ) ) {
			$params['page_token'] = $args['page_token'];
		}

		$body = array( 'status' => isset( $args['status'] ) ? $args['status'] : 'ACTIVATE' );

		$result = $this->request( 'POST', '/product/' . RAU_TOS_API_VERSION . '/products/search', $params, $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'products' => isset( $result['products'] ) && is_array( $result['products'] ) ? $result['products'] : array(),
			'next'     => isset( $result['next_page_token'] ) ? $result['next_page_token'] : '',
		);
	}
}
