=== RAU TikTok Shop Order Sync for WooCommerce ===
Contributors: rajaamanullah
Tags: tiktok shop, tiktok, order sync, inventory sync, marketplace integration
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

TikTok Shop WooCommerce integration: import TikTok Shop orders into WooCommerce, mark packages shipped with tracking, and sync stock to TikTok.

== Description ==

Selling on **TikTok Shop** and running a **WooCommerce** store shouldn't mean working in two dashboards. [RAU TikTok Shop Order Sync for WooCommerce](https://rajaamanullah.com/product/tiktok-shop-orders-sync-for-woocommerce/) is a free TikTok Shop WooCommerce integration: it brings TikTok Shop orders into WooCommerce as native orders and lets you complete fulfilment without leaving wp-admin.

Orders-first and deliberately lightweight — it syncs orders, shipments and stock, and leaves listing and content management to TikTok Seller Center.

The problem it solves is the copying. A TikTok Shop order arrives in Seller Center, and if your fulfilment, stock and reporting live in WooCommerce, somebody has to retype it — the buyer, the address, the line items, the shipping paid. Then once the parcel goes out, the tracking number has to be carried back the other way, into TikTok, or the order never closes and your seller metrics suffer for it. Do that twenty times a day and it stops being admin and starts being a job.

This plugin removes both directions of that copying. TikTok orders land in WooCommerce as ordinary WooCommerce orders — matched to your products by seller SKU, with the recipient address, shipping fee and seller discounts already in place — so every plugin, report and workflow you already run treats them like any other sale. When you mark one shipped, the tracking number and carrier go back to TikTok and the package is marked shipped there too. Stock moves the same way on a schedule, so selling a unit in WooCommerce reduces what TikTok is willing to sell.

It talks to the TikTok Shop Open API directly using your own app credentials, so nothing is proxied through a third-party service and no data passes through anyone else's servers. Your App Secret and tokens are stored encrypted, never written to the log, and customer data only ever travels from TikTok into your store — never back out.

= Import TikTok Shop orders into WooCommerce =

* **Automatic order import every 15 minutes** — each TikTok Shop order becomes a native WooCommerce order with line items, the recipient address, shipping fees and seller discounts. A **Sync orders now** button is there when you don't want to wait.
* **Products matched by seller SKU** — your WooCommerce SKU is matched to the seller SKU on the TikTok listing. Unmatched lines are still imported as placeholder items with a warning note on the order, so an order never fails to arrive because of one wrong SKU.
* **No duplicate orders** — imports are keyed on the TikTok order ID, so a repeat sync updates the order instead of creating a second copy.
* **Follows TikTok statuses** — awaiting shipment, in transit, delivered, completed and cancelled map to the WooCommerce statuses you choose, and existing orders are updated as the status changes.

= Ship from WooCommerce, update TikTok Shop automatically =

* **Marks packages shipped on TikTok** with your tracking number when a WooCommerce order reaches the status you pick.
* **Works with shipment-tracking plugins** — tracking numbers already entered by popular shipment-tracking plugins are picked up, so there is nothing to type twice.
* **TikTok shipping labels from the order screen** — once a package is shipped, a button on the WooCommerce order opens its TikTok shipping label, so you don't go back to Seller Center to print.

= Sync WooCommerce stock to TikTok Shop =

* **Hourly stock push** from WooCommerce to TikTok Shop, matched by seller SKU, so a unit sold in your store reduces what TikTok can sell.
* **Safety buffer** — hold a few units back from TikTok with the `rau_tos_stock_buffer` filter, so you don't oversell your last one while the sync catches up.
* **Every SKU accounted for** — each stock push writes a log entry listing the SKUs pushed, skipped or failed.

= See what happened =

* **Sync log** with raw API detail for troubleshooting.
* **Status screen** and a **dashboard widget**, so problems are visible without opening the settings.

= Built properly =

* **HPOS-native** (High-Performance Order Storage) — WooCommerce CRUD throughout.
* Correct **TikTok Shop request signing**: sorted `{key}{value}` parameters prefixed with the API path, the exact request body appended, wrapped in the app secret and hashed with HMAC-SHA256. The implementation is verified against TikTok's own published example.
* Access token sent in the `x-tts-access-token` header (API version 202309) and **never included in the signature**, which is the most common cause of "signature is invalid" errors.
* **Automatic token refresh** on a schedule, with a warning before your authorisation lapses.
* Rate-limit aware with backoff; Action Scheduler when available, WP-Cron otherwise.
* App Secret and tokens are stored encrypted and never written to the log.
* Translation-ready.

= Who it is for =

* WooCommerce stores that also sell on TikTok Shop and fulfil both from the same stock.
* Sellers who want TikTok Shop orders, shipments and stock in WooCommerce without a multichannel subscription.
* Stores that already run labels, invoices and reports from WooCommerce and want TikTok Shop orders to follow the same workflow.
* Developers and agencies who need a clean TikTok Shop Open API integration to build on.

= Also from the same developer =

* [RAU Mirakl Order Sync for WooCommerce](https://wordpress.org/plugins/rau-mirakl-order-sync-for-woocommerce/) — import orders from marketplaces built on Mirakl, accept them, and send tracking back.
* [RAU Allegro Order Sync for WooCommerce](https://wordpress.org/plugins/rau-allegro-order-sync-for-woocommerce/) — import Allegro orders, send tracking numbers and sync stock to your Allegro offers.
* [RAU Order Sync with bol.com for WooCommerce](https://wordpress.org/plugins/order-sync-with-bol-com-for-woocommerce/) — import bol orders, create shipments with tracking and push stock to your bol offers.

= Documentation and support =

Documentation, setup guides and support are available on the developer's website: [rajaamanullah.com](https://rajaamanullah.com/). For questions about this plugin, visit the [plugin page](https://rajaamanullah.com/product/tiktok-shop-orders-sync-for-woocommerce/) or use the wordpress.org support forum.

= Disclaimer =

This is an independent plugin. It is not affiliated with, endorsed by or sponsored by TikTok, ByteDance or WooCommerce. "TikTok", "TikTok Shop" and "WooCommerce" are used here only to describe the services this plugin works with.

= A note on scope =

This plugin is orders-first by design: it syncs orders, shipments and stock, and leaves listings and content management to TikTok Seller Center. Everything described above is included and fully functional, with no keys, quotas or time limits of any kind.

A separate commercial plugin with a wider feature set is available from the author's website.

== External services ==

This plugin connects to the TikTok Shop Open API to synchronise orders, shipments and stock between your WooCommerce store and your TikTok Shop. The connection is required for the plugin to do anything, and it is only made after you enter your own TikTok Shop app credentials and authorise the plugin against your shop.

It contacts these endpoints:

* `auth.tiktok-shops.com` - to exchange your authorisation code for an access token, and to refresh that token before it expires.
* `open-api.tiktokglobalshop.com` - to read your orders and your product/SKU catalogue, to mark packages as shipped, and to update stock levels.
* `services.tiktokshop.com` - to open the seller authorisation page and to retrieve the shipping label for an order.

**What is sent:** your app key and signed request parameters, the TikTok order and package identifiers being acted on, and - when you ship an order - the tracking number and carrier you entered in WooCommerce. Stock updates send the seller SKU, the quantity and your warehouse ID. No customer names, addresses, emails or payment details are sent to TikTok; customer data flows from TikTok into your store, not back out.

**When:** on the scheduled order sync, on the scheduled stock push, when an access token is refreshed, and when you click a sync, ship or label action in wp-admin.

The service is operated by TikTok, and your use of it is governed by their terms:

* TikTok Developer Terms of Service: https://www.tiktok.com/legal/page/global/tik-tok-developer-terms-of-service/en
* TikTok Privacy Policy: https://www.tiktok.com/legal/page/global/privacy-policy/en

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Create an app in the **TikTok Shop Partner Center** (partner.tiktokshop.com).
3. Set the app's callback URL to the one shown on the plugin settings screen.
4. In WordPress go to **WooCommerce → TikTok Shop Sync**, paste the **App Key**, **App Secret** and **Service ID**, and save.
5. Click **Connect TikTok Shop** and approve the authorisation — the shop is detected automatically.
6. Tick **Enable syncing**, then press **Sync orders now**.

== Frequently Asked Questions ==

= How do I connect TikTok Shop to WooCommerce? =

Create an app in the TikTok Shop Partner Center, set its callback URL to the one shown on the plugin's settings screen, then paste the App Key, App Secret and Service ID into **WooCommerce → TikTok Shop Sync** and click Connect TikTok Shop. You approve the authorisation on TikTok's side and the shop is detected automatically. You need a TikTok Shop seller account with Partner Center access — there is no way around that, because the API is only opened to registered apps.

= How do I import TikTok Shop orders into WooCommerce? =

Once connected, tick **Enable syncing** and the plugin pulls new orders every 15 minutes. There is also a **Sync orders now** button for when you don't want to wait. Orders arrive as native WooCommerce orders, not as a separate list you have to work from.

= Does it sync stock from WooCommerce to TikTok Shop? =

Yes, hourly, matched by seller SKU. There is a filterable safety buffer (`rau_tos_stock_buffer`) so you can hold a few units back from TikTok rather than exposing your last one and risking an oversell while the sync catches up.

= How often does it sync? =

Orders every 15 minutes, stock every hour, and a daily job that keeps your access token refreshed before it lapses. It uses Action Scheduler when WooCommerce provides it and falls back to WP-Cron otherwise — on a low-traffic store, a real server cron makes the timing reliable.

= Can I get TikTok shipping labels from WooCommerce? =

Yes. Once a package is shipped, the order screen has a button that opens the TikTok shipping label for that order directly, so you don't need to go back to Seller Center to print.

= Does it sync products or listings? =

No, deliberately. This is an orders-first plugin — orders, shipments and stock. Creating and editing listings stays in TikTok Seller Center, which is the tool built for it. If you want listing management too, that is a different class of plugin.

= How are products matched between TikTok and WooCommerce? =

By seller SKU. Your WooCommerce SKU must equal the seller SKU on the TikTok listing. Unmatched lines are still imported as placeholder items with a warning note on the order, so an order never fails to arrive just because one SKU is wrong.

= Why do some SKUs get skipped during stock sync? =

TikTok addresses inventory by product ID plus SKU ID, so the plugin builds a seller-SKU map from your TikTok catalogue and caches it for a day. SKUs with no TikTok match are skipped. Each stock push writes a Sync log entry that lists every SKU pushed, skipped or failed, so you can see exactly which ones need fixing. Use **Clear cached SKU map** after adding new listings.

= Will it create duplicate orders? =

No. Imports are keyed on the TikTok order ID; repeat syncs update the status rather than duplicating. Re-running a sync over a period you have already pulled is safe.

= I get "signature is invalid" — what's wrong? =

Almost always a mismatched App Key/App Secret pair. Check they are copied exactly from the same app. The plugin signs requests exactly as TikTok specifies, including excluding the access token from the signature — which is the single most common cause of this error in hand-rolled integrations — so credentials are the usual culprit.

= What is the Service ID for? =

It builds the seller authorisation link. You'll find it on your app's page in Partner Center.

= Can I connect more than one TikTok Shop? =

Not in this version — one shop per WooCommerce site. If you run several shops you would need a site per shop.

= Is any of my data sent to a third party? =

No. The plugin talks to TikTok's own API endpoints using your credentials; there is no middleman service. Customer names, addresses, emails and payment details are never sent to TikTok — that data flows from TikTok into your store, not back out. The full list of endpoints and what is sent is in the External services section above.

= Does it work with High-Performance Order Storage? =

Yes — HPOS compatibility is declared and the WooCommerce order CRUD is used throughout, so it works with both legacy and high-performance order tables.

= What happens if I uninstall it? =

Uninstalling removes the plugin's settings, its cached SKU map and its sync log table. Orders that were already imported stay in WooCommerce — they are ordinary orders and nothing about them depends on the plugin remaining installed.

== Screenshots ==

1. A TikTok Shop order in WooCommerce — the TikTok Shop box shows the TikTok order ID and status, the tracking number and the Shipping label button.
2. Settings — App Key, App Secret and Service ID, with the callback URL to paste into Partner Center, and the order import options.
3. The sync log — imported orders, shipments and stock pushes, filterable by level.

== Changelog ==

= 1.0.4 =
* Fix: stock sync now reads your whole TikTok Shop catalogue. The SKU map used to stop after the first 1,000 TikTok products, so SKUs beyond that were reported as unmatched and never received stock. Large catalogues are read over several background batches, and the push starts once the catalogue has been read.
* Improved: order import now reads every order in your look-back window instead of stopping after the newest 200 (100 for "Sync orders now"). Each sync is time-boxed, and the next one carries on where it stopped.
* Developer: new filters `rau_tos_sku_map_time_budget` and `rau_tos_order_time_budget`.

= 1.0.3 =
* Fix: on stores that use WooCommerce's legacy order storage (HPOS turned off), new TikTok orders were not imported, and the status of the store's most recent order could be changed instead. The TikTok order lookup now works with both order storage types and never returns an unrelated order.
* Developer: new hooks so add-ons can extend the plugin — `rau_tos_admin_tabs`, `rau_tos_render_tab_{$slug}`, `rau_tos_order_metabox_after`, `rau_tos_client_for_order`, `rau_tos_order_shipped`, `rau_tos_match_product`, `rau_tos_status_for` and `rau_tos_pre_oauth_callback`.
* Developer: the stock sync class can now be extended to push stock to more than one shop.

= 1.0.2 =
* Fix: stock push stopped after the first 150 SKUs on every run, so larger catalogues never synced completely. Every matched SKU is now pushed; big catalogues are processed in background batches that continue where the last one stopped.
* New: each stock push writes a detailed Sync log entry listing every SKU pushed (with quantity), skipped (no matching TikTok seller SKU) or failed (with TikTok's error), plus products that have no WooCommerce SKU.
* Fix: "Push stock now" works whenever the shop is connected — the settings checkboxes now only control the hourly schedule.
* Fix: stock pushes that stop early (not connected, no TikTok products found) are now logged and shown as warnings instead of a silent success notice.
* Fix: activation no longer creates the database table; it is created on the next admin page load.

= 1.0.1 =
* Fix: API errors now show TikTok's exact error code and message (and log the request ID) instead of a generic "authorisation has expired" notice.
* Fix: the plugin no longer reports "connected" when the shop lookup right after authorisation fails.
* Fix: "Test connection" now fails clearly when the authorised account has no shops.
* New: a rejected access token is refreshed once automatically before the request fails.

= 1.0.0 =
* Initial release: verified TikTok Shop request signing, OAuth token handling with auto-refresh, order import with status mapping, package shipping with tracking, shipping label retrieval, SKU-mapped stock push, sync log, status screen, dashboard widget, HPOS support.

== Upgrade Notice ==

= 1.0.4 =
Stock sync now covers TikTok Shop catalogues of any size, and order import reads every order in your look-back window.

= 1.0.3 =
Important fix for stores with HPOS turned off: TikTok orders now import correctly. Also adds developer hooks for add-ons.

= 1.0.2 =
Stock sync now pushes every matched SKU (no more 150-SKU stop) and logs each SKU pushed, skipped or failed.

= 1.0.1 =
Clearer connection error messages, with TikTok's exact error code for troubleshooting.

= 1.0.0 =
First release.
