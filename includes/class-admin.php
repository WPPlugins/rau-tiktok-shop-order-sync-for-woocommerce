<?php
/**
 * Admin UI: connect flow, settings, logs, status, order screens.
 *
 * @package RAUTOS\TikTokOrderSync
 */

namespace RAUTOS\TikTokOrderSync;

defined( 'ABSPATH' ) || exit;

/**
 * Admin controller.
 */
class Admin {

	const PAGE       = 'rau-tos';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_rau_tos_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_rau_tos_action', array( $this, 'handle_action' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . RAU_TOS_BASENAME, array( $this, 'action_links' ) );
		add_action( 'admin_notices', array( $this, 'token_notice' ) );

		add_filter( 'manage_edit-shop_order_columns', array( $this, 'order_column' ), 20 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'order_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'order_column_content' ), 20, 2 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'order_column_content_hpos' ), 20, 2 );

		add_action( 'add_meta_boxes', array( $this, 'metabox' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_metabox' ), 20, 1 );

		add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );
	}

	/**
	 * Menu.
	 *
	 * @return void
	 */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'TikTok Shop Sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			__( 'TikTok Shop Sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Settings link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles.
	 *
	 * @param string $hook Hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'rau-tos-admin', RAU_TOS_URL . 'assets/css/admin.css', array(), RAU_TOS_VERSION );
	}

	/**
	 * Warn before the authorisation lapses.
	 *
	 * @return void
	 */
	public function token_notice() {
		if ( ! current_user_can( self::CAPABILITY ) || ! Settings::is_connected() ) {
			return;
		}
		$refresh_expires = (int) Settings::get( 'refresh_expires_at' );
		if ( $refresh_expires && $refresh_expires - WEEK_IN_SECONDS < time() ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'TikTok Shop Sync:', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				esc_html__( 'your TikTok Shop authorisation expires soon.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ),
				esc_html__( 'Reconnect now', 'rau-tiktok-shop-order-sync-for-woocommerce' )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Form handling
	 * ------------------------------------------------------------------ */

	/**
	 * Save settings.
	 *
	 * @return void
	 */
	public function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}
		check_admin_referer( 'rau_tos_save' );

		$in  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$out = array(
			'app_key'                => isset( $in['app_key'] ) ? sanitize_text_field( $in['app_key'] ) : '',
			'service_id'             => isset( $in['service_id'] ) ? sanitize_text_field( $in['service_id'] ) : '',
			'warehouse_id'           => isset( $in['warehouse_id'] ) ? sanitize_text_field( $in['warehouse_id'] ) : '',
			'enabled'                => isset( $in['enabled'] ) ? 'yes' : 'no',
			'import_enabled'         => isset( $in['import_enabled'] ) ? 'yes' : 'no',
			'shipment_enabled'       => isset( $in['shipment_enabled'] ) ? 'yes' : 'no',
			'stock_enabled'          => isset( $in['stock_enabled'] ) ? 'yes' : 'no',
			'order_status_new'       => isset( $in['order_status_new'] ) ? sanitize_key( $in['order_status_new'] ) : 'processing',
			'order_status_shipped'   => isset( $in['order_status_shipped'] ) ? sanitize_key( $in['order_status_shipped'] ) : 'completed',
			'order_status_delivered' => isset( $in['order_status_delivered'] ) ? sanitize_key( $in['order_status_delivered'] ) : 'completed',
			'order_status_cancelled' => isset( $in['order_status_cancelled'] ) ? sanitize_key( $in['order_status_cancelled'] ) : 'cancelled',
			'import_status_filter'   => isset( $in['import_status_filter'] ) ? sanitize_text_field( $in['import_status_filter'] ) : 'AWAITING_SHIPMENT',
			'backfill_days'          => isset( $in['backfill_days'] ) ? max( 1, (int) $in['backfill_days'] ) : 7,
		);

		if ( ! empty( $in['app_secret'] ) && false === strpos( (string) $in['app_secret'], '•' ) ) {
			$out['app_secret'] = sanitize_text_field( $in['app_secret'] );
		}

		Settings::update( $out );
		Logger::info( 'system', __( 'Settings saved.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		$this->redirect( 'saved' );
	}

	/**
	 * Actions and the OAuth callback.
	 *
	 * @return void
	 */
	public function handle_action() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$action = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'callback' === $action ) {
			$this->handle_callback();
			return;
		}

		check_admin_referer( 'rau_tos_action' );
		$client = new ApiClient();

		switch ( $action ) {
			case 'connect':
				$url = $client->authorization_url( wp_create_nonce( 'rau_tos_oauth' ) );
				wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				exit;

			case 'disconnect':
				Settings::update(
					array(
						'access_token'       => '',
						'refresh_token'      => '',
						'token_expires_at'   => 0,
						'refresh_expires_at' => 0,
						'shop_cipher'        => '',
						'shop_id'            => '',
						'shop_name'          => '',
						'enabled'            => 'no',
					)
				);
				StockSync::clear_map();
				Logger::info( 'auth', __( 'TikTok Shop disconnected.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->redirect( 'disconnected' );
				break;

			case 'shops':
				$shops = $client->get_authorized_shops();
				if ( is_wp_error( $shops ) ) {
					$this->redirect( 'test_failed', $shops->get_error_message() );
				}
				if ( empty( $shops ) ) {
					$this->redirect( 'test_failed', __( 'No authorised shops were returned.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				}
				$shop = $shops[0];
				Settings::update(
					array(
						'shop_cipher' => isset( $shop['cipher'] ) ? sanitize_text_field( $shop['cipher'] ) : '',
						'shop_id'     => isset( $shop['id'] ) ? sanitize_text_field( $shop['id'] ) : '',
						'shop_name'   => isset( $shop['name'] ) ? sanitize_text_field( $shop['name'] ) : '',
					)
				);
				Logger::success(
					'auth',
					sprintf(
						/* translators: %s: shop name */
						__( 'Shop selected: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
						isset( $shop['name'] ) ? $shop['name'] : '—'
					)
				);
				$this->redirect( 'shop_ok' );
				break;

			case 'test':
				$result = $client->get_authorized_shops();
				if ( is_wp_error( $result ) ) {
					$this->redirect( 'test_failed', $result->get_error_message() );
				}
				if ( empty( $result ) ) {
					Logger::error( 'api', __( 'Authorised, but TikTok returned no shops for this account.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
					$this->redirect( 'test_failed', __( 'Authorised, but no shops were returned.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				}
				Logger::success( 'api', __( 'Connection test succeeded.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->redirect( 'test_ok' );
				break;

			case 'refresh':
				$result = $client->refresh_token();
				if ( is_wp_error( $result ) ) {
					$this->redirect( 'test_failed', $result->get_error_message() );
				}
				$this->redirect( 'refreshed' );
				break;

			case 'sync_orders':
				$importer = new OrderImporter();
				$summary  = $importer->run( array( 'time_budget' => 20 ) );
				$this->redirect(
					'synced',
					sprintf(
						/* translators: 1: imported, 2: updated, 3: failed */
						__( '%1$d imported, %2$d updated, %3$d failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
						$summary['imported'],
						$summary['updated'],
						$summary['failed']
					) . ( $summary['message'] ? ' ' . $summary['message'] : '' )
				);
				break;

			case 'sync_stock':
				$stock   = new StockSync();
				$summary = $stock->run( 'manual' );
				$levels  = array(
					Logger::LEVEL_SUCCESS => 'stock',
					Logger::LEVEL_WARNING => 'stock_warn',
					Logger::LEVEL_ERROR   => 'stock_error',
				);
				$this->redirect(
					isset( $levels[ $summary['level'] ] ) ? $levels[ $summary['level'] ] : 'stock',
					$summary['message'] . ' ' . __( 'The Sync log lists every SKU.', 'rau-tiktok-shop-order-sync-for-woocommerce' )
				);
				break;

			case 'clear_map':
				StockSync::clear_map();
				$this->redirect( 'map_cleared' );
				break;

			case 'ship':
			case 'label':
				$order_id = isset( $_REQUEST['order_id'] ) ? (int) $_REQUEST['order_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
				$this->handle_order_action( $action, $order_id );
				break;

			case 'clear_logs':
				Logger::clear();
				$this->redirect( 'logs_cleared' );
				break;
		}

		$this->redirect( '' );
	}

	/**
	 * Per-order fulfilment actions.
	 *
	 * @param string $action   ship|label.
	 * @param int    $order_id Order ID.
	 * @return void
	 */
	protected function handle_order_action( $action, $order_id ) {
		$fulfilment = new Fulfillment();
		$back       = $order_id ? admin_url( 'post.php?post=' . $order_id . '&action=edit' ) : admin_url( 'admin.php?page=' . self::PAGE );

		$result = 'ship' === $action ? $fulfilment->ship( $order_id ) : $fulfilment->label( $order_id );

		if ( is_wp_error( $result ) ) {
			$back = add_query_arg(
				array(
					'rau_status' => 'order_failed',
					'rau_msg'    => rawurlencode( $result->get_error_message() ),
				),
				$back
			);
		} elseif ( is_string( $result ) && $result ) {
			// A hosted label URL — send the user straight to it.
			wp_redirect( $result ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		} else {
			$back = add_query_arg( 'rau_status', 'order_ok', $back );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * OAuth callback.
	 *
	 * @return void
	 */
	protected function handle_callback() {
		// phpcs:disable WordPress.Security.NonceVerification
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		/**
		 * Short-circuit the OAuth callback.
		 *
		 * TikTok allows one redirect URL per app, so an extension that
		 * authorises additional seller accounts receives its callback here.
		 * Return true when the callback was handled (the extension redirects).
		 *
		 * @since 1.0.3
		 *
		 * @param bool   $handled Handled already?
		 * @param string $code    Authorisation code.
		 * @param string $state   State value.
		 */
		if ( true === apply_filters( 'rau_tos_pre_oauth_callback', false, $code, $state ) ) {
			exit;
		}

		if ( ! $state || ! wp_verify_nonce( $state, 'rau_tos_oauth' ) ) {
			$this->redirect( 'oauth_failed', __( 'The authorisation response could not be verified. Please try again.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}
		if ( ! $code ) {
			$this->redirect( 'oauth_failed', __( 'TikTok Shop did not return an authorisation code.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$client = new ApiClient();
		$result = $client->create_token( $code );

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'oauth_failed', $result->get_error_message() );
		}

		// Immediately resolve the shop_cipher — most endpoints need it.
		$client->reload();
		$shops = $client->get_authorized_shops();

		if ( is_wp_error( $shops ) ) {
			Logger::error(
				'auth',
				sprintf(
					/* translators: %s: error message */
					__( 'Authorised, but the shop lookup failed: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					$shops->get_error_message()
				)
			);
			$this->redirect( 'oauth_failed', $shops->get_error_message() );
		}
		if ( empty( $shops[0] ) ) {
			Logger::error( 'auth', __( 'Authorised, but TikTok returned no shops for this account.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
			$this->redirect( 'oauth_failed', __( 'No shops are linked to the account that approved the app. Authorise with the shop\'s seller account.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
		}

		$shop = $shops[0];
		Settings::update(
			array(
				'shop_cipher' => isset( $shop['cipher'] ) ? sanitize_text_field( $shop['cipher'] ) : '',
				'shop_id'     => isset( $shop['id'] ) ? sanitize_text_field( $shop['id'] ) : '',
				'shop_name'   => isset( $shop['name'] ) ? sanitize_text_field( $shop['name'] ) : '',
			)
		);

		Logger::success(
			'auth',
			sprintf(
				/* translators: %s: shop name */
				__( 'TikTok Shop connected: %s', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				isset( $shop['name'] ) ? $shop['name'] : '—'
			)
		);
		$this->redirect( 'connected' );
	}

	/**
	 * Redirect helper.
	 *
	 * @param string $status  Status.
	 * @param string $message Message.
	 * @return void
	 */
	protected function redirect( $status, $message = '' ) {
		$args = array( 'page' => self::PAGE );
		if ( $status ) {
			$args['rau_status'] = $status;
		}
		if ( $message ) {
			$args['rau_msg'] = rawurlencode( $message );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Screens
	 * ------------------------------------------------------------------ */

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render_page() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification
		$s   = Settings::all();

		echo '<div class="wrap rau-tos-wrap">';
		echo '<h1>' . esc_html__( 'TikTok Shop Order Sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</h1>';
		$this->notices();

		$core_tabs = array(
			'settings' => __( 'Settings', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'logs'     => __( 'Sync log', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			'status'   => __( 'Status', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
		);

		/**
		 * Filter the tabs on the TikTok Shop Sync screen.
		 *
		 * Extra tabs are rendered through the `rau_tos_render_tab_{$slug}` action.
		 *
		 * @since 1.0.3
		 *
		 * @param array $tabs Slug => label.
		 */
		$tabs = apply_filters( 'rau_tos_admin_tabs', $core_tabs );
		if ( ! is_array( $tabs ) || ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ( (array) $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $slug ), admin_url( 'admin.php' ) ) ),
				esc_attr( $tab === $slug ? 'nav-tab-active' : '' ),
				esc_html( $label )
			);
		}
		echo '</h2>';

		if ( 'logs' === $tab ) {
			$this->render_logs();
		} elseif ( 'status' === $tab ) {
			$this->render_status( $s );
		} elseif ( 'settings' === $tab || isset( $core_tabs[ $tab ] ) ) {
			$this->render_settings( $s );
		} else {
			/**
			 * Render an extension tab.
			 *
			 * @since 1.0.3
			 *
			 * @param array $s Settings.
			 */
			do_action( 'rau_tos_render_tab_' . $tab, $s );
		}
		echo '</div>';
	}

	/**
	 * Notices.
	 *
	 * @return void
	 */
	protected function notices() {
		// phpcs:disable WordPress.Security.NonceVerification
		$status = isset( $_GET['rau_status'] ) ? sanitize_key( wp_unslash( $_GET['rau_status'] ) ) : '';
		$msg    = isset( $_GET['rau_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['rau_msg'] ) ) : '';
		$msg    = '' !== $msg ? sanitize_text_field( rawurldecode( $msg ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		if ( ! $status ) {
			return;
		}

		$map = array(
			'saved'        => array( 'success', __( 'Settings saved.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'connected'    => array( 'success', __( 'TikTok Shop connected.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'disconnected' => array( 'success', __( 'TikTok Shop disconnected.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'shop_ok'      => array( 'success', __( 'Shop details refreshed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'refreshed'    => array( 'success', __( 'Access token refreshed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'test_ok'      => array( 'success', __( 'Connected to TikTok Shop successfully.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'test_failed'  => array( 'error', __( 'Connection failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'oauth_failed' => array( 'error', __( 'Authorisation failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'synced'       => array( 'success', __( 'Order sync finished.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'stock'        => array( 'success', __( 'Stock sync finished.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'stock_warn'   => array( 'warning', __( 'Stock sync needs attention.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'stock_error'  => array( 'error', __( 'Stock sync failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'map_cleared'  => array( 'success', __( 'Cached SKU map cleared.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'logs_cleared' => array( 'success', __( 'Log cleared.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'order_failed' => array( 'error', __( 'Action failed.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
			'order_ok'     => array( 'success', __( 'Done.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ),
		);

		if ( ! isset( $map[ $status ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s%s</p></div>',
			esc_attr( $map[ $status ][0] ),
			esc_html( $map[ $status ][1] ),
			$msg ? ' ' . esc_html( $msg ) : ''
		);
	}

	/**
	 * Settings form.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	protected function render_settings( array $s ) {
		$wc_statuses = Settings::wc_statuses();
		$tt_statuses = Settings::tiktok_statuses();
		$callback    = add_query_arg(
			array(
				'action' => 'rau_tos_action',
				'do'     => 'callback',
			),
			admin_url( 'admin-post.php' )
		);
		?>
		<?php if ( ! Settings::is_ready() ) : ?>
			<div class="rau-tos-steps">
				<h2><?php esc_html_e( 'Getting connected', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></h2>
				<ol>
					<li><?php esc_html_e( 'Create an app in the TikTok Shop Partner Center (partner.tiktokshop.com).', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></li>
					<li>
						<?php esc_html_e( 'Set the app callback URL to:', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?>
						<code><?php echo esc_html( $callback ); ?></code>
					</li>
					<li><?php esc_html_e( 'Copy the App Key, App Secret and Service ID into the fields below and save.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Click "Connect TikTok Shop" and approve the authorisation.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></li>
				</ol>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rau_tos_save">
			<?php wp_nonce_field( 'rau_tos_save' ); ?>

			<h2 class="title"><?php esc_html_e( 'Connection', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="app_key"><?php esc_html_e( 'App Key', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td><input type="text" class="regular-text" name="app_key" id="app_key" autocomplete="off" value="<?php echo esc_attr( $s['app_key'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="app_secret"><?php esc_html_e( 'App Secret', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" name="app_secret" id="app_secret" autocomplete="off"
							value="<?php echo esc_attr( $s['app_secret'] ? Settings::mask( $s['app_secret'] ) : '' ); ?>">
						<p class="description"><?php esc_html_e( 'Leave the masked value untouched to keep the saved secret.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="service_id"><?php esc_html_e( 'Service ID', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" name="service_id" id="service_id" value="<?php echo esc_attr( $s['service_id'] ); ?>">
						<p class="description"><?php esc_html_e( 'Shown on your app page — used to build the seller authorisation link.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connected shop', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
					<td>
						<?php if ( $s['shop_name'] ) : ?>
							<strong><?php echo esc_html( $s['shop_name'] ); ?></strong>
							<?php if ( $s['shop_id'] ) : ?>
								<code><?php echo esc_html( $s['shop_id'] ); ?></code>
							<?php endif; ?>
						<?php else : ?>
							<em><?php esc_html_e( 'Not connected yet.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></em>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable syncing', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="enabled" value="1" <?php checked( 'yes', $s['enabled'] ); ?>>
						<?php esc_html_e( 'Run scheduled synchronisation', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Orders', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Import', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="import_enabled" value="1" <?php checked( 'yes', $s['import_enabled'] ); ?>>
						<?php esc_html_e( 'Import TikTok Shop orders every 15 minutes', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="import_status_filter"><?php esc_html_e( 'Import orders with status', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td><select name="import_status_filter" id="import_status_filter">
						<?php foreach ( $tt_statuses as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $s['import_status_filter'] ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></td>
				</tr>
				<?php
				$rows = array(
					'order_status_new'       => __( 'New / awaiting shipment', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					'order_status_shipped'   => __( 'In transit', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					'order_status_delivered' => __( 'Delivered / completed', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
					'order_status_cancelled' => __( 'Cancelled', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				);
				foreach ( $rows as $key => $label ) :
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td><select name="<?php echo esc_attr( $key ); ?>" id="<?php echo esc_attr( $key ); ?>">
							<?php foreach ( $wc_statuses as $sk => $sl ) : ?>
								<option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $sk, $s[ $key ] ); ?>><?php echo esc_html( $sl ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Shipping', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="shipment_enabled" value="1" <?php checked( 'yes', $s['shipment_enabled'] ); ?>>
						<?php esc_html_e( 'Mark TikTok packages shipped when the order reaches the "In transit" status above', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="backfill_days"><?php esc_html_e( 'Look back (days)', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td><input type="number" min="1" class="small-text" name="backfill_days" id="backfill_days" value="<?php echo esc_attr( $s['backfill_days'] ); ?>"></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Stock', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Stock sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="stock_enabled" value="1" <?php checked( 'yes', $s['stock_enabled'] ); ?>>
						<?php esc_html_e( 'Push WooCommerce stock to TikTok Shop every hour (matched by seller SKU)', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="warehouse_id"><?php esc_html_e( 'Warehouse ID (optional)', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label></th>
					<td><input type="text" class="regular-text" name="warehouse_id" id="warehouse_id" value="<?php echo esc_attr( $s['warehouse_id'] ); ?>"></td>
				</tr>
			</table>

			<?php submit_button( __( 'Save settings', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ); ?>
		</form>

		<hr>
		<h2><?php esc_html_e( 'Actions', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></h2>
		<p class="rau-tos-actions">
			<?php
			if ( Settings::is_connected() ) {
				$this->action_button( 'test', __( 'Test connection', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->action_button( 'shops', __( 'Refresh shop', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->action_button( 'sync_orders', __( 'Sync orders now', 'rau-tiktok-shop-order-sync-for-woocommerce' ), 'primary' );
				$this->action_button( 'sync_stock', __( 'Push stock now', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->action_button( 'clear_map', __( 'Clear cached SKU map', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->action_button( 'refresh', __( 'Refresh token', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
				$this->action_button( 'disconnect', __( 'Disconnect', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
			} elseif ( Settings::has_app() && $s['service_id'] ) {
				$this->action_button( 'connect', __( 'Connect TikTok Shop', 'rau-tiktok-shop-order-sync-for-woocommerce' ), 'primary' );
			} else {
				echo '<em>' . esc_html__( 'Save your App Key, App Secret and Service ID first.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</em>';
			}
			?>
		</p>
		<?php
	}

	/**
	 * Action button.
	 *
	 * @param string $do    Action.
	 * @param string $label Label.
	 * @param string $type  Type.
	 * @param array  $extra Extra args.
	 * @return void
	 */
	protected function action_button( $do, $label, $type = 'secondary', array $extra = array() ) {
		$url = wp_nonce_url(
			add_query_arg(
				array_merge( array( 'action' => 'rau_tos_action', 'do' => $do ), $extra ),
				admin_url( 'admin-post.php' )
			),
			'rau_tos_action'
		);
		printf( '<a href="%s" class="button button-%s">%s</a> ', esc_url( $url ), esc_attr( $type ), esc_html( $label ) );
	}

	/**
	 * Log viewer.
	 *
	 * @return void
	 */
	protected function render_logs() {
		// phpcs:disable WordPress.Security.NonceVerification
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification

		$per_page = 40;
		$rows     = Logger::query(
			array(
				'level'  => $level,
				'limit'  => $per_page,
				'offset' => ( $paged - 1 ) * $per_page,
			)
		);
		?>
		<p class="rau-tos-actions">
			<?php
			foreach ( array(
				''        => __( 'All', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				'success' => __( 'Success', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				'info'    => __( 'Info', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				'warning' => __( 'Warnings', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				'error'   => __( 'Errors', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			) as $slug => $label ) {
				printf(
					'<a class="button %s" href="%s">%s</a> ',
					esc_attr( $level === $slug ? 'button-primary' : '' ),
					esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'logs', 'level' => $slug ), admin_url( 'admin.php' ) ) ),
					esc_html( $label )
				);
			}
			$this->action_button( 'clear_logs', __( 'Clear log', 'rau-tiktok-shop-order-sync-for-woocommerce' ) );
			?>
		</p>

		<table class="widefat striped rau-tos-log">
			<thead><tr>
				<th style="width:150px"><?php esc_html_e( 'Time', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
				<th style="width:90px"><?php esc_html_e( 'Level', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
				<th style="width:110px"><?php esc_html_e( 'Context', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Message', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
				<th style="width:130px"><?php esc_html_e( 'Reference', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'Nothing logged yet.', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td><span class="rau-tos-pill rau-tos-pill--<?php echo esc_attr( $row->level ); ?>"><?php echo esc_html( $row->level ); ?></span></td>
						<td><?php echo esc_html( $row->context ); ?></td>
						<td>
							<?php echo esc_html( $row->message ); ?>
							<?php if ( $row->order_id ) : ?>
								— <a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $row->order_id . '&action=edit' ) ); ?>"><?php esc_html_e( 'view order', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></a>
							<?php endif; ?>
							<?php if ( ! empty( $row->detail ) ) : ?>
								<details><summary><?php esc_html_e( 'detail', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></summary><pre><?php echo esc_html( $row->detail ); ?></pre></details>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $row->reference ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Status tab.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	protected function render_status( array $s ) {
		$scheduler = rau_tos()->scheduler;

		$rows = array(
			__( 'App configured', 'rau-tiktok-shop-order-sync-for-woocommerce' ) => Settings::has_app()
				? '<span class="rau-tos-ok">' . esc_html__( 'Yes', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</span>'
				: '<span class="rau-tos-bad">' . esc_html__( 'No', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</span>',
			__( 'Shop authorised', 'rau-tiktok-shop-order-sync-for-woocommerce' ) => Settings::is_ready()
				? '<span class="rau-tos-ok">' . esc_html__( 'Yes', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</span>'
				: '<span class="rau-tos-bad">' . esc_html__( 'No', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</span>',
			__( 'Shop', 'rau-tiktok-shop-order-sync-for-woocommerce' )           => esc_html( $s['shop_name'] ? $s['shop_name'] : '—' ),
			__( 'Seller', 'rau-tiktok-shop-order-sync-for-woocommerce' )         => esc_html( $s['seller_name'] ? $s['seller_name'] : '—' ),
			__( 'API endpoint', 'rau-tiktok-shop-order-sync-for-woocommerce' )   => esc_html( RAU_TOS_API_BASE ),
			__( 'Token expires', 'rau-tiktok-shop-order-sync-for-woocommerce' )  => $s['token_expires_at']
				? esc_html( human_time_diff( time(), (int) $s['token_expires_at'] ) )
				: esc_html__( 'Unknown', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			__( 'Refresh token expires', 'rau-tiktok-shop-order-sync-for-woocommerce' ) => $s['refresh_expires_at']
				? esc_html( human_time_diff( time(), (int) $s['refresh_expires_at'] ) )
				: esc_html__( 'Unknown', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			__( 'Last order sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ) => $s['last_order_sync']
				? esc_html( human_time_diff( (int) $s['last_order_sync'] ) . ' ' . __( 'ago', 'rau-tiktok-shop-order-sync-for-woocommerce' ) )
				: esc_html__( 'Never', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			__( 'Next order sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ) => $scheduler && $scheduler->next_run( Scheduler::HOOK_ORDERS )
				? esc_html( human_time_diff( time(), $scheduler->next_run( Scheduler::HOOK_ORDERS ) ) )
				: esc_html__( 'Not scheduled', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			__( 'Errors (24h)', 'rau-tiktok-shop-order-sync-for-woocommerce' )   => esc_html( Logger::count_recent( Logger::LEVEL_ERROR, 1 ) ),
			__( 'Scheduler', 'rau-tiktok-shop-order-sync-for-woocommerce' )      => function_exists( 'as_schedule_recurring_action' )
				? esc_html__( 'Action Scheduler', 'rau-tiktok-shop-order-sync-for-woocommerce' )
				: esc_html__( 'WP-Cron (fallback)', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
		);

		echo '<table class="widefat striped" style="max-width:760px;margin-top:1rem">';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th style="width:230px">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $value ) . '</td></tr>';
		}
		echo '</table>';

		if ( ! empty( $s['last_error'] ) ) {
			echo '<p><strong>' . esc_html__( 'Last error:', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</strong> ' . esc_html( $s['last_error'] ) . '</p>';
		}
	}

	/* ---------------------------------------------------------------------
	 * Orders list + edit screen
	 * ------------------------------------------------------------------ */

	/**
	 * Add the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function order_column( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['rau_tos_channel'] = __( 'TikTok', 'rau-tiktok-shop-order-sync-for-woocommerce' );
			}
		}
		if ( ! isset( $new['rau_tos_channel'] ) ) {
			$new['rau_tos_channel'] = __( 'TikTok', 'rau-tiktok-shop-order-sync-for-woocommerce' );
		}
		return $new;
	}

	/**
	 * Legacy column.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Order ID.
	 * @return void
	 */
	public function order_column_content( $column, $post_id ) {
		if ( 'rau_tos_channel' === $column ) {
			$this->print_badge( wc_get_order( $post_id ) );
		}
	}

	/**
	 * HPOS column.
	 *
	 * @param string    $column Column.
	 * @param \WC_Order $order  Order.
	 * @return void
	 */
	public function order_column_content_hpos( $column, $order ) {
		if ( 'rau_tos_channel' === $column ) {
			$this->print_badge( $order );
		}
	}

	/**
	 * Badge.
	 *
	 * @param \WC_Order|false $order Order.
	 * @return void
	 */
	protected function print_badge( $order ) {
		if ( ! $order || ! $order->get_meta( OrderImporter::META_ORDER_ID ) ) {
			echo '—';
			return;
		}
		$status = $order->get_meta( OrderImporter::META_STATUS );
		echo '<span class="rau-tos-badge">' . esc_html( $status ? $status : 'TikTok' ) . '</span>';
	}

	/**
	 * Meta box.
	 *
	 * @return void
	 */
	public function metabox() {
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_meta_box(
				'rau_tos_order',
				__( 'TikTok Shop', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
				array( $this, 'render_metabox' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Meta box body.
	 *
	 * @param mixed $post_or_order Post or order.
	 * @return void
	 */
	public function render_metabox( $post_or_order ) {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( is_object( $post_or_order ) ? $post_or_order->ID : $post_or_order );
		if ( ! $order ) {
			return;
		}

		$tt_id = $order->get_meta( OrderImporter::META_ORDER_ID );
		if ( ! $tt_id ) {
			echo '<p>' . esc_html__( 'This order did not come from TikTok Shop.', 'rau-tiktok-shop-order-sync-for-woocommerce' ) . '</p>';
			return;
		}

		wp_nonce_field( 'rau_tos_order_meta', 'rau_tos_order_nonce' );
		$status   = $order->get_meta( OrderImporter::META_STATUS );
		$shipped  = $order->get_meta( OrderImporter::META_SHIPPED );
		$tracking = $order->get_meta( Fulfillment::META_TRACKING );
		$provider = $order->get_meta( Fulfillment::META_PROVIDER );
		$label    = $order->get_meta( Fulfillment::META_LABEL );
		?>
		<p>
			<strong><?php esc_html_e( 'TikTok order ID:', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></strong> <?php echo esc_html( $tt_id ); ?><br>
			<strong><?php esc_html_e( 'TikTok status:', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></strong> <?php echo esc_html( $status ? $status : '—' ); ?><br>
			<strong><?php esc_html_e( 'Marked shipped:', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></strong>
			<?php echo $shipped ? esc_html__( 'yes', 'rau-tiktok-shop-order-sync-for-woocommerce' ) : esc_html__( 'no', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?>
		</p>
		<p>
			<label for="rau_tos_tracking"><?php esc_html_e( 'Tracking number', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label>
			<input type="text" style="width:100%" id="rau_tos_tracking" name="rau_tos_tracking" value="<?php echo esc_attr( $tracking ); ?>">
		</p>
		<p>
			<label for="rau_tos_provider"><?php esc_html_e( 'Shipping provider ID', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></label>
			<input type="text" style="width:100%" id="rau_tos_provider" name="rau_tos_provider" value="<?php echo esc_attr( $provider ); ?>">
		</p>
		<p class="rau-tos-actions">
			<?php
			$extra = array( 'order_id' => $order->get_id() );
			if ( ! $shipped ) {
				$this->action_button( 'ship', __( 'Mark shipped', 'rau-tiktok-shop-order-sync-for-woocommerce' ), 'primary', $extra );
			}
			$this->action_button( 'label', __( 'Shipping label', 'rau-tiktok-shop-order-sync-for-woocommerce' ), 'secondary', $extra );
			?>
		</p>
		<?php if ( $label ) : ?>
			<p><a href="<?php echo esc_url( $label ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open last label', 'rau-tiktok-shop-order-sync-for-woocommerce' ); ?></a></p>
		<?php endif; ?>
		<?php
		/**
		 * Fires at the end of the TikTok Shop order box.
		 *
		 * @since 1.0.3
		 *
		 * @param \WC_Order $order Order.
		 */
		do_action( 'rau_tos_order_metabox_after', $order );
	}

	/**
	 * Save meta box fields.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function save_metabox( $order_id ) {
		if ( ! isset( $_POST['rau_tos_order_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rau_tos_order_nonce'] ) ), 'rau_tos_order_meta' ) ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$order->update_meta_data( Fulfillment::META_TRACKING, isset( $_POST['rau_tos_tracking'] ) ? sanitize_text_field( wp_unslash( $_POST['rau_tos_tracking'] ) ) : '' );
		$order->update_meta_data( Fulfillment::META_PROVIDER, isset( $_POST['rau_tos_provider'] ) ? sanitize_text_field( wp_unslash( $_POST['rau_tos_provider'] ) ) : '' );
		$order->save();
	}

	/* ---------------------------------------------------------------------
	 * Dashboard widget
	 * ------------------------------------------------------------------ */

	/**
	 * Register the widget.
	 *
	 * @return void
	 */
	public function dashboard_widget() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		wp_add_dashboard_widget( 'rau_tos_health', __( 'TikTok Shop Sync', 'rau-tiktok-shop-order-sync-for-woocommerce' ), array( $this, 'render_dashboard_widget' ) );
	}

	/**
	 * Widget body.
	 *
	 * @return void
	 */
	public function render_dashboard_widget() {
		$s = Settings::all();
		echo '<ul style="margin:0">';
		printf(
			'<li><strong>%s</strong> %s</li>',
			esc_html__( 'Status:', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			Settings::is_enabled() ? esc_html__( 'Syncing', 'rau-tiktok-shop-order-sync-for-woocommerce' ) : esc_html__( 'Paused', 'rau-tiktok-shop-order-sync-for-woocommerce' )
		);
		printf(
			'<li><strong>%s</strong> %s</li>',
			esc_html__( 'Shop:', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			esc_html( $s['shop_name'] ? $s['shop_name'] : '—' )
		);
		printf(
			'<li><strong>%s</strong> %s</li>',
			esc_html__( 'Last order sync:', 'rau-tiktok-shop-order-sync-for-woocommerce' ),
			$s['last_order_sync'] ? esc_html( human_time_diff( (int) $s['last_order_sync'] ) . ' ' . __( 'ago', 'rau-tiktok-shop-order-sync-for-woocommerce' ) ) : esc_html__( 'never', 'rau-tiktok-shop-order-sync-for-woocommerce' )
		);
		echo '</ul>';
		printf(
			'<p><a class="button button-small" href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ),
			esc_html__( 'Open settings', 'rau-tiktok-shop-order-sync-for-woocommerce' )
		);
	}
}
