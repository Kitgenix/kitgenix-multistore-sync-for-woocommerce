=== Kitgenix MultiStore Sync for WooCommerce ===
Contributors: kitgenix
Donate link: https://www.paypal.com/donate/?hosted_button_id=KALF36K6JJ9B2
Tags: woocommerce, multistore sync, inventory sync, product sync, order sync
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Synchronize WooCommerce products, inventory, orders, coupons and optional customer/review data across connected stores.

== Description ==

**Kitgenix MultiStore Sync for WooCommerce** connects multiple WooCommerce stores so product, inventory and selected commerce data can be coordinated from a Control Store without sending the sync workload through a hosted Kitgenix service.

It supports independently hosted WooCommerce installations as well as WordPress Multisite. Stores communicate directly with one another over authenticated REST requests, while Action Scheduler is used for asynchronous delivery where available and WP-Cron provides fallback scheduling.

The plugin is aimed at merchants operating regional storefronts, wholesale/retail sites, brand-specific stores, several domains sharing one catalogue, or a WordPress Multisite network that needs stronger cross-store coordination than manually exporting products and stock.

Learn more about Kitgenix at [Kitgenix](https://kitgenix.com/).

= Multi-Store WooCommerce Features =

* Control Store and Connected Store architecture for independent WordPress installations.
* Native WordPress Multisite discovery mode.
* Product and variation synchronization.
* Authoritative network inventory synchronization.
* Central order indexing on the Control Store.
* Optional import of remote order snapshots as WooCommerce orders.
* Remote order status, note and refund actions supported by authenticated routes/workflows.
* Coupon synchronization.
* Optional customer synchronization.
* Optional product-review synchronization.
* Per-store price rules.
* Per-store field policies for initial publish versus later updates.
* Store groups and per-product target/exclusion controls.
* Resumable bulk product sync and inventory reconciliation.
* Dry-run, pause, resume and stop controls for supported bulk jobs.
* Automatic inventory actions based on stock thresholds.
* Delivery retry/backoff and conflict recording.
* Network Doctor and health checks.
* Searchable logs and delivery diagnostics.
* CSV/XLSX order export.
* WP-CLI commands for status, reconciliation, product sync, doctor, order indexing and bulk jobs.
* Migration bridge for supported WooMultistore data/configuration paths present in the codebase.
* Integration hooks for product meta/payload customization and selected Kitgenix cross-plugin data.
* WooCommerce HPOS compatibility handling.

= Control Store and Connected Stores =

One site acts as the Control Store. Other WooCommerce sites are paired as Connected Stores. The Control Store keeps the network registry, policies and central operational views, while connected stores exchange signed events directly with it.

For separate WordPress installations, a pairing workflow creates the trusted relationship. For WordPress Multisite, Native Multisite mode can discover network sites and determine the control site without requiring the same manual pairing flow for every subsite.

The plugin does not impose a small fixed store-count constant in the application logic; practical scale is instead determined by catalogue size, event volume, hosting resources, network latency and Action Scheduler/cron throughput.

= Product and Variation Synchronization =

Products and variations can be created/updated on target stores according to the configured policies. The product payload layer handles core product information and has specific code paths for attributes, taxonomy terms, images, downloadable files, linked products, variations and whitelisted/custom metadata.

Per-store policies allow the fields synchronized on the first publish to differ from the fields synchronized on later updates. That makes it possible, for example, to centralize product creation while allowing a connected store to retain selected local merchandising fields after the initial copy.

Products can be excluded entirely or limited to selected stores/store groups. Both normal delivery and reconciliation respect targeting so an intentionally excluded product is not repeatedly recreated as "drift."

= Authoritative Inventory Synchronization =

Inventory changes are captured from WooCommerce stock hooks and represented as network events. The inventory layer is designed around an authoritative value so stores converge on one stock state rather than continually overwriting each other with unrelated local counters.

The plugin watches stock quantity/status changes, order-driven stock changes and restoration flows. Periodic reconciliation runs in the background to identify/correct drift that may have resulted from a missed event, temporary outage or other operational interruption.

Cart/checkout validation logic can also compare requested quantities with the authoritative inventory reference where enabled, reducing the chance of a connected storefront accepting stock that the network no longer has available.

= Orders Across Stores =

Orders from connected stores can be indexed centrally on the Control Store. The remote-order repository stores network order snapshots so administrators can search and report across the network without pretending that every remote order was originally created in the Control Store database.

The code also includes optional order import and authenticated actions for remote status changes, order notes and refunds. Network order numbers can be coordinated where that feature is enabled.

Central order views support export workflows, including CSV and XLSX generation implemented by the plugin.

= Coupons, Customers and Reviews =

Coupon synchronization is available for distributing coupon definitions according to the configured direction/policy.

Customer synchronization and product-review synchronization are separate features and are not forced on every installation. They can be enabled deliberately when a merchant wants those data sets shared between connected stores.

Because customer/order records can contain personal information, sites should review the plugin's sync choices as part of their own privacy/data-governance process rather than enabling every data type automatically.

= Per-Store Pricing =

Each connected store can have a pricing rule that adjusts source prices using a percentage, fixed amount or exchange-rate style multiplier. Optional rounding/charm-pricing behaviour and sale-price handling can be configured.

The adjustment is calculated from the source value for each sync rather than continually stacking a new adjustment on top of the previously adjusted remote price.

Manual per-product/per-store behaviour and field policies allow a network to keep central catalogue ownership while still supporting regional or channel-specific prices.

= Bulk Operations =

Large full-catalogue work is handled as persisted bulk jobs rather than a single long browser request. Product sync and inventory reconciliation jobs can be started in batches, monitored and, where supported by the operation, paused, resumed or stopped.

Dry-run mode lets an administrator inspect what a bulk process would do before applying the changes. Persisted progress makes the operation resilient to the administrator closing the browser tab.

= Queueing, Retries and Conflict Handling =

The dispatcher records delivery state and processes asynchronous work through Action Scheduler when it is available. WP-Cron fallbacks exist for key background operations.

Failed deliveries can be retried with backoff. When an issue cannot be resolved automatically, the plugin can keep a conflict record/log entry that identifies the store, event and diagnostic category instead of silently discarding the failure.

The admin log and Network Doctor provide visibility into connectivity, authentication and queue health.

= Store Health and Network Doctor =

Connected-store health checks run on a schedule. The Control Store can display whether a peer is connected, warning, offline, authentication-failed or incompatible according to the health data available.

Network Doctor performs local and remote checks such as HTTPS/REST reachability, plugin versions, WooCommerce environment, queue/scheduler health and other prerequisites relevant to reliable synchronization.

= Security Between Stores =

Requests between paired stores are signed with an HMAC-SHA256 scheme covering request components such as method, route, timestamp, nonce and body hash. The receiving site rejects requests that fail authentication, fall outside the permitted time window or replay a nonce.

Production pairings require HTTPS. The code only permits unencrypted HTTP for environments it recognizes as local/development, not for a live-to-live production connection.

Shared secrets are encrypted at rest with AES-256-GCM using key material derived from the WordPress installation's security salts. Secrets are therefore not stored as ordinary plaintext options.

= Native WordPress Multisite =

On Multisite, the plugin can discover network sites and operate without treating every subsite as an unrelated remote SaaS tenant. Network initialization/removal hooks keep the local site registry aligned when sites are created or removed.

This mode is useful where several WooCommerce stores share one WordPress network but still require separate products/orders/storefront behaviour.

= WP-CLI =

The command base is:

`wp kitgenix-multistore-sync-for-woocommerce`

Implemented commands include `status`, `reconcile`, `sync-product`, `doctor`, `index-orders`, `bulk-sync` and `bulk-reconcile`.

These commands provide operational visibility and make catalogue/network maintenance scriptable in managed hosting and deployment workflows.

= Direct Store-to-Store Data Flow =

The sync feature does not use a Kitgenix cloud relay. Network data is exchanged only with stores the administrator explicitly pairs/connects (or sites discovered inside the same configured Multisite network). Media or selected synced document assets can be downloaded directly from the sending store when a target store needs a local copy.

The separate shared Kitgenix Hub may request public plugin metadata from WordPress.org, and the admin UI imports Google Fonts as documented under **External Services**. Those requests are unrelated to commerce synchronization.

= Common Multi-Store Scenarios =

* UK/Ireland or other regional WooCommerce storefronts sharing one catalogue.
* Retail and wholesale stores sharing inventory but using different prices.
* Multiple brand/domain stores supplied from the same physical stock pool.
* WordPress Multisite networks with several WooCommerce shops.
* Central order visibility across separately hosted stores.
* Central product creation with per-store update policies.
* Store-specific pricing while preserving a common source product.

== Installation ==

1. Install and activate WooCommerce, then install and activate Kitgenix MultiStore Sync for WooCommerce on every store you want to connect.
2. **Separate WordPress installations:** on the store that should hold the master catalogue, generate a one-time pairing code (MultiStore → Stores). On each other store, enter that store's URL and the pairing code to connect it as a Connected Store. HTTPS is required for production pairings.
3. **WordPress Multisite:** enable Native WordPress Multisite mode under MultiStore → Settings and choose the Control Site; the other sites on the network are discovered and paired automatically.
4. Review synchronisation settings under MultiStore → Settings – what syncs, in which direction, and any per-store price rules or field policies.
5. Run Network Doctor (MultiStore → Doctor) to confirm connectivity, HTTPS, Action Scheduler and HPOS status before relying on the connection in production.
6. Use Bulk Operations (or the WP-CLI `bulk-sync`/`bulk-reconcile` commands) to run an initial full sync once your stores are paired.

== External Services ==

This plugin's core purpose is to keep two or more of **your own** WooCommerce stores in sync. To do that, once you deliberately pair or connect a store, it communicates directly – and only – with the WooCommerce store(s) you specify. There is no Kitgenix-hosted or other third-party sync service in between, and nothing is sent anywhere until at least one store is paired.

= Requests made between your paired stores =

* **Pairing** (one-time, admin-initiated): when you enter a store's URL and pairing code, this site sends an HTTPS POST containing a randomly generated 32-byte shared secret and this site's identity (site UUID, name, URL) to `https://<other-store>/wp-json/kitgenix-multistore-sync-for-woocommerce/v1/pair`. The receiving store only accepts this if it currently has a matching, unexpired, one-time pairing code.
* **Event delivery** (automatic, whenever synced data changes): a signed POST is sent to `https://<paired-store>/wp-json/kitgenix-multistore-sync-for-woocommerce/v1/events`, carrying the product, inventory, order, coupon, customer or review payload for that change – only for the data types you have enabled in Settings.
* **Health checks** (automatic, every 5 minutes): a signed POST to `/v1/health` confirms a paired store is reachable and compares WordPress/WooCommerce/PHP versions and Action Scheduler availability.
* **Inventory reconciliation** (automatic, hourly): a signed POST to `/v1/inventory/snapshot` retrieves a connected store's current stock so it can be compared against the authoritative ledger; any drift found is corrected with a further signed delivery.
* **Checkout-time stock validation** (on a Connected Store, only if enabled): a signed POST to `/v1/inventory/availability` on the Control Store confirms live stock before checkout completes.
* **Remote order actions** (admin-initiated, from wherever the order is being managed): signed POSTs to `/v1/orders/status`, `/v1/orders/note` and `/v1/orders/refund` update a remote order's status, add a note, or – only if "Allow remote gateway refunds" is explicitly enabled – issue a refund on the store where the order actually lives.
* **Network order numbering / My Account history** (only if those optional features are enabled): signed POSTs to `/v1/orders/next-number` and `/v1/orders/customer-history`.
* **Network Doctor** (admin-initiated, read-only): a signed POST to `/v1/diagnostics` reads the same local environment checks from each paired store, without changing any commerce data.
* **Media and document files**: when image sync (or, if enabled, Kitgenix Custom Tabs/Document Manager sync) brings in a file, the receiving store downloads it directly from the sending store's own media/attachment URL.

= What data can be exchanged =

Depending on which sync options you enable in Settings, the data exchanged between your own paired stores can include: product/variation content (names, descriptions, SKUs, prices, stock, images, taxonomy terms, and any custom meta keys you explicitly list); order snapshots (line items, billing/shipping address fields, totals, coupon codes, refunds); coupon definitions; customer records (off by default); and product reviews (off by default). No data is exchanged with any server other than the WooCommerce store(s) you have explicitly paired or connected yourself.

= Authentication and data protection =

Every request between paired stores carries an HMAC-SHA256 signature (covering the HTTP method, route, a timestamp, a single-use nonce, and a hash of the request body); the receiving store rejects anything unsigned, expired (more than 5 minutes old), replayed, or signed with the wrong secret. HTTPS is required for any production-to-production pairing – unencrypted HTTP is only ever accepted between two sites this plugin recognises as local/development environments, never for a connection involving a live production site. The shared connection secret itself is never stored in plaintext: it is encrypted at rest with AES-256-GCM, keyed from your own WordPress installation's `AUTH_KEY`/`SECURE_AUTH_KEY` security salts.

= WordPress.org plugin directory (unrelated to store sync) =

The "Kitgenix" hub screen bundled with this and other Kitgenix plugins calls the public WordPress.org Plugins API (`api.wordpress.org`) to display current active-install counts, star ratings, and banner/icon artwork for Kitgenix's own plugin listings. This request sends only the relevant plugin slugs, is cached for 24 hours, and has no connection to the multi-store synchronisation feature or to any of your store or commerce data. See the [WordPress.org API Manual](https://developer.wordpress.org/reference/functions/plugins_api/) and [WordPress.org Privacy Policy](https://wordpress.org/about/privacy/) for details of that endpoint.

== Frequently Asked Questions ==

= Does this plugin connect to any external/third-party service? =

No third-party or Kitgenix-operated sync service is ever contacted. The only outbound connections used for synchronisation are to the WooCommerce store(s) *you* explicitly pair or connect – sites you own or administer, identified by the URL you enter yourself. Nothing is sent anywhere until you pair at least one store, and HTTPS is required for any production (non-staging/local) connection. See "External Services" above for the full breakdown of every request the plugin makes.

= Can I sync stock between two WooCommerce stores? =

Yes – that's the core feature. Once two stores are paired, stock is kept as a single authoritative quantity/status that every store converges on, captured immediately from WooCommerce's own stock-change hooks and reconciled automatically once an hour in the background to correct any drift.

= Is synchronisation one-way or two-way? =

It depends on the data type. Products default to one-way, Control Store → Connected Stores (a bidirectional option is available). Stock is always kept as a single authoritative network value that every store converges on. Orders are indexed centrally on the Control Store from every connected store, with optional importing back as full WooCommerce orders. Coupons flow Control Store → Connected Stores. Customer sync (off by default) flows Connected Store → Control Store. Reviews (off by default) are shared network-wide.

= Does this sync in real time? =

Changes are captured immediately from the relevant WordPress/WooCommerce action (saving a product, a stock change, an order status update, and so on) and queued straight away. Delivery to each connected store then happens asynchronously through Action Scheduler (or WP-Cron as a fallback), typically within seconds, rather than as a synchronous call that blocks the page you're on.

= How do I connect two WooCommerce sites? =

Generate a one-time pairing code on the store that should be the Control Store (MultiStore → Stores), then enter that store's URL and the pairing code on the other store to connect it as a Connected Store. On a WordPress Multisite network, enable Native Multisite mode instead and every site is discovered and paired automatically – no manual pairing code needed.

= Is this secure? =

Every request between paired stores is signed with an HMAC-SHA256 signature and a short-lived timestamp/nonce (replay protection), HTTPS is required in production, and the shared connection secret is stored encrypted at rest (AES-256-GCM) using your own WordPress site's security keys – never in plaintext.

= Can I exclude specific products from syncing to specific stores? =

Yes. Each product can be limited to explicit target stores and/or store groups, and a product can be excluded from sync entirely. Both automatic hourly reconciliation and Bulk Operations respect these exclusions, so an excluded product is never "repaired" back onto a store it was deliberately kept off.

= What happens when a sync fails? =

A failed delivery is retried automatically with exponential backoff, up to a configurable number of attempts (default 8). If every attempt fails, the event is logged and recorded as an open conflict on the Conflicts screen, and the failure reason (invalid credentials, mapping missing, timeout, and so on) is shown in the Log with a plain-English explanation of whether it needs your attention.

= Are logs available? =

Yes. Every sync event, delivery attempt, retry, and authentication rejection is recorded in a searchable, paginated Log, and Network Doctor gives a one-screen view of local and remote connectivity health.

= How many stores can be connected? =

There's no fixed limit in the plugin itself – one Control Store can have any number of Connected Stores, whether paired individually or discovered automatically across a WordPress Multisite network.

= Is WooCommerce required on both stores? =

Yes. WooCommerce must be installed and active on every store you pair, including the Control Store and every Connected Store.

= Does this plugin talk to WooCommerce Square or Square's own servers? =

No. It reads the stock quantity that WooCommerce Square has already written into your WooCommerce product (via WordPress's normal product-save hooks) and distributes that number to your other connected stores. It never calls Square's API directly and never stores Square API credentials.

= Is this plugin compatible with WooCommerce HPOS (High-Performance Order Storage)? =

Yes, Kitgenix MultiStore Sync for WooCommerce declares HPOS compatibility and includes dedicated handling for order-driven stock restoration under HPOS.

= Does this plugin work with WordPress Multisite? =

Yes. Native WordPress Multisite mode discovers network sites and their Control Site automatically. Outside Multisite, it pairs independent, separately hosted WooCommerce installations as a Control Store and one or more Connected Stores instead.

= Can I set different prices for each connected store? =

Yes. Each connected store can have its own price rule – a percentage adjustment, a fixed amount, or an exchange-rate multiplier – with optional rounding or charm pricing, and configurable sale-price handling. Prices are always recalculated fresh from the source product on every sync, so a rule is never applied on top of a previous adjustment.

= What happens to my data when I uninstall or delete this plugin? =

By default, nothing is removed: the plugin's settings and roles are left in place, and all synced data (stores, mappings, events, inventory ledger, remote order snapshots, customers, conflicts, logs) is kept, so reinstalling picks back up where you left off. Your actual WooCommerce products and orders are never touched by this plugin, on uninstall or otherwise. To remove everything on uninstall, enable "Remove all MultiStore data on uninstall" under Settings → Permissions & Safety before deleting the plugin.

== Screenshots ==

1. The Stores screen, showing each connected store's live status alongside its Kitgenix MultiStore, WordPress and WooCommerce versions and last contact time.
2. Pairing a new store, generating a pairing code and encrypted shared secret to connect a Control Store to a Connected Store.
3. The Sync Centre's Bulk Operations overview.
4. Per-store pricing rules, configuring a percentage, fixed-amount or exchange-rate price adjustment with rounding and sale-price handling for a connected store.
5. The Settings screen's synchronisation options, toggling which data types sync (products, stock, orders, coupons, customers, reviews) and in which direction.
6. Network Doctor, reporting local and remote environment checks such as HTTPS, REST availability, Action Scheduler, HPOS status and queue health.

== Credits ==
Built with ❤︎ by @kitgenix - https://kitgenix.com

== Upgrade Notice ==

= 2.3.0 =
Fixes background maintenance stalling at "Pruning events…", makes pruning safe under live sync traffic, and syncs the new WooCommerce 11.4 MPN field. Tested up to WordPress 7.2 and WooCommerce 11.4.

= 2.2.2 =
Fixes a Store API category fatal error and duplicate media copies of shared product images on connected stores. Adds an opt-in setting to rewrite internal links in synced content to each store's own domain. Recommended for all sites.

= 2.2.1 =
Fixes variable product stock status, review sync to the control store, pruning timeouts behind Cloudflare and events tables growing unbounded. Adds a resumable database maintenance job and a Stuck Deliveries screen. Recommended for all sites.

== Changelog ==

= 2.3.0 (8 December 2026) =

* New: Syncs the manufacturer part number (MPN) that WooCommerce 11.4 adds to products and variations, like SKU and GTIN. It has its own "MPN (manufacturer part number)" row in each store's sync policy, on by default, and can be overridden per product. MPN is only sent by stores whose WooCommerce supports it, so a store still on WooCommerce 11.3 or earlier never blanks the MPN on stores that have one.
* Improved: WooCommerce 11.4 registers a newly created global attribute straight away, so a product delivery that needs a new attribute now completes in one go instead of being retried. On earlier WooCommerce versions the delivery is retried as before. When two deliveries create the same attribute at the same moment, WooCommerce 11.4's "slug already exists" error is no longer logged as a sync failure.
* Improved: Tested up to WordPress 7.2 and WooCommerce 11.4. The readme previously claimed WordPress 7.4, a version that does not exist yet, which the WordPress.org Plugin Check rejects. The "Tested up to" line is also removed from the main plugin file header, as Plugin Check now requires it to be declared only in `readme.txt`.
* Fix (root cause of maintenance stalling in "Pruning events…"): Each background maintenance step scheduled the next one with Action Scheduler's `unique` flag. Action Scheduler counts an *in-progress* action with the same hook as a duplicate, so a continuation scheduled from inside the step currently running was silently rejected, and the job then sat in its current phase until the 30-minute no-progress watchdog marked it failed. Continuations now deduplicate against pending actions only, and the result is checked. If the next step cannot be scheduled, the job fails straight away with the reason.
* Fix: A database error while selecting events to prune could be reported as "nothing left to prune" and finish the job as successful. `$wpdb->get_col()` returns an empty array on error, never `false`, so the existing failure check could never trigger. Every pruning query now checks `$wpdb->last_error` explicitly.
* Improved: Pruning can no longer hang on a blocked query. PHP cannot interrupt a query that is waiting inside the database, so each pruning and log-cleanup pass now sets server-side limits for its own connection: a per-statement time limit (`max_execution_time` on MySQL, `max_statement_time` on MariaDB) and a 10-second row-lock wait (`innodb_lock_wait_timeout`). Both are restored afterwards. The time budget is now also checked *before* each batch, using the slowest batch so far, so a pass does not start work it cannot finish. Batch size adapts to how long batches actually take on the server, and payload compaction walks the primary key with a resumable cursor instead of re-scanning the table every batch.
* Improved: A lock wait, deadlock or statement time-out during pruning (usually live sync traffic on the same tables) is now retried with a smaller batch and backoff, instead of failing the whole job. The job only fails after 6 consecutive occurrences.
* Improved: Maintenance is now guaranteed to run on a single worker. The old "is a job already running?" check was not atomic, so two requests could both start or advance the job. Every pass now holds a lease lock taken by a single atomic database statement. The lease is renewed after every batch and expires on its own if the worker is killed. The manual button, the hourly schedule, Action Scheduler/WP-Cron continuations, the legacy `prune_events` hook and `wp … prune-events` all share it.
* Improved: Scheduled-step diagnostics. The maintenance card now shows how many passes have run, when the next one is due and which action will run it, plus any retry in progress. If a step is overdue, the job works out why. A step that was lost, failed or cancelled is re-queued automatically (up to 3 times). A step that is still pending because the queue runner is not processing actions is reported with that specific cause (including a hint if `DISABLE_WP_CRON` is set), and fails after 15 minutes rather than 30.
* Dev: Reviewed with the official WordPress.org Plugin Check tool. Flagged lines are fixed, or annotated where the code is already safe. Log pruning names its table with a prepared `%i` placeholder.
* Dev: Release packages leave out development notes (`ROADMAP.md`, `DOCUMENTATION.md`, `YOUTUBE-SCRIPT.md`) through new `.distignore` and `.gitattributes` files (also `docs/`).
* Documentation: Shortened the 2.2.2 and 2.2.1 upgrade notices to WordPress.org's 300-character limit.

= 2.2.2 (12 November 2026) =

* New: Added "Rewrite internal links to this store's domain" (off by default, under Settings → Product & catalog behaviour). When on, any link inside a synced description, short description, purchase note, term description, product review, custom tab or custom field that points at another connected store's own domain (for example a product-to-product link authored on the control store) is rewritten to point at this store's own domain instead - so a shopper is never bounced to the wrong country's site after following a link from a synced product. The equivalent local page is resolved by slug so it survives different permalink structures between stores (e.g. `store.co.uk/product/product-1` becomes `store.ie/product-1`, not `store.ie/product/product-1`); if no matching local page exists yet, only the domain is swapped and the original path is kept.
* Fix: Products sharing the same image (a common banner, logo or placeholder reused across several products, for example) could each end up with their own duplicate copy of it on a connected store instead of reusing the one already imported - a large catalog with many shared images could accumulate several duplicate copies of the same file. Each incoming product sync is handled independently, so when two or more arrived close together for products that shared an image, both could check whether that image had already been imported before either had finished saving that it had, and each would import its own copy. Image imports are now serialized per source URL, so only one copy is ever created no matter how many products reference it or how closely together their syncs arrive.
* Fix: The image de-duplication lock above could never actually be acquired: its MySQL lock name was longer than MySQL's 64-character limit, so every image import logged a "User-level lock name ... should not exceed 64 characters" database error and then carried on without the lock. The lock name is now short enough, and is scoped per site so sites sharing one database server never block each other.
* Fix: A fatal error ("NetworkMedia::attachment_src(): Argument #2 ($attachment_id) must be of type string|int, WP_Error given") could break WooCommerce Store API requests, such as the block-based product category listing, when a product category's thumbnail couldn't be resolved. The plugin's image URL filters now pass any value that isn't a valid attachment ID straight through instead of fataling.
* Dev: Removed `StoreRepository::mark_offline()`, a redundant, unreferenced duplicate of `set_status()`, which is what every call site already uses.
* Fix: A previous version-bump pass had accidentally replaced every literal em dash ("—") in `DOCUMENTATION.md` with the version/date string. Restored.
* Dev: Removed stray macOS `.DS_Store` files and an unused duplicate brand icon file (`assets/images/logos/kitgenix-white-favixon.svg`, a typo'd duplicate of `kitgenix-white-favicon.svg`).

= 2.2.1 (2 November 2026) =

* Fix: A variable product's parent could still show the wrong stock status on a connected store ("Out of stock" when the control store showed normal, or vice versa) after an unrelated product update synced. 2.2.0 fixed this for a stock change sent through the dedicated inventory ledger; a routine full product sync still left the parent's (and each variation's) own stock status untouched whenever that item doesn't manage its own quantity, which is the normal setup for a variable product. The correct status is now applied from every product sync, not only a dedicated stock change.
* Fix: A review written on a connected store could be silently removed again shortly after it synced to the control store. A product sync carries a snapshot of the control store's own reviews and used it to delete any local review not present in that snapshot - including a connected store's own brand-new review that had not yet made its round trip back. Review deletion is now handled only by the dedicated review-sync event, so a newly submitted review on a connected store is no longer wiped out by the next ordinary product update.
* Fix: A review from a connected store could still fail to reach the control store with a "Review product mapping is missing" conflict, even on a product that genuinely exists on both stores, if the two sides had never linked that exact product by network ID. Reviews now carry the product's SKU and fall back to SKU-assisted linking (the same toggle already used for products/coupons) to find and adopt the matching local product, instead of refusing the review outright.
* Improved: The "Review direction" setting's description now makes clear this is set independently on each store, not shared from the control store - for a connected store's own reviews to reach the control store, "Network reviews" needs to be selected on that connected store's own Settings page, which is easy to miss.
* Fix: The Coupons screen showed no coupons at all, even with coupon sync working correctly - it only linked out to the WooCommerce coupon list. It now lists every network-synced coupon with its status, discount and a direct edit link.
* New: Added "Coupon-assisted linking" (on by default, under Settings → Product & catalog behaviour), matching the existing SKU-assisted product linking. A synced coupon whose code already exists locally, unlinked, is now joined into the network mapping instead of being rejected outright as a conflict. The existing `kitgenix_multistore/coupon/adopt_existing_code` filter still overrides this either way.
* New: The Inventory screen, the Sync Centre's events/deliveries/conflicts, and the Log now show the product or coupon name with a direct edit link wherever only an opaque network ID was shown before, so an entry like "Inventory mapping is missing" no longer needs a manual database lookup to know what it's about.
* Fix: An open conflict caused by a missing mapping - by definition one with no local product/coupon to resolve - still showed nothing more than the conflict type and a truncated network ID, with no way to tell which product, coupon or review it was actually about. Conflicts (and the matching Log entries) now also fall back to the product name, coupon code, SKU or review author carried in the failed event itself, so a "mapping missing" conflict is now something you can actually act on without a database lookup.
* New: The Products, Inventory, Coupons and Sync Centre screens are now paginated instead of silently stopping after the first 50-100 rows; every record is reachable through page links.
* Fix: A duplicate or retried request from a connected store could flood the Activity Log with the same "Request nonce has already been used" (or clock-skew) entry, one row per attempt. The first occurrence is still logged immediately; further repeats of the same rejection from the same store within a few minutes are now collapsed into one periodic summary instead of a row each.
* Fix: The Log screen's events/deliveries/log table sizes always showed 0 B, regardless of how large the tables actually were. The size lookup used an information_schema query that some hosts restrict (or that a security plugin/WAF blocks outright as a SQL-injection-pattern false positive); it now reads the same information via `SHOW TABLE STATUS`, which doesn't hit either problem.
* Fix (root cause of unbounded event table growth): A delivery whose destination store had been disconnected could stay stuck in "retrying"/"pending" forever - the queue worker only discovered the store was gone the next time a scheduled retry happened to fire, and, until now, silently did nothing when it did. Neither the delivery nor its parent event ever reached a terminal state, so neither was ever eligible for pruning and the event kept its full payload indefinitely - on a long-lived installation this is the main way an events table reaches multiple gigabytes even with retention correctly configured. Disconnecting a store now immediately resolves any of its outstanding deliveries; if a store is ever removed by some other means, the next delivery attempt for it now fails cleanly instead of stalling.
* New: A "Stuck deliveries" list on the Sync Centre surfaces any delivery that cannot plausibly still succeed on its own (its store no longer exists, or it has sat non-terminal for over a week) with a "Cancel" action, so a merchant can resolve one without database access. Cancelling only stops that one store receiving that one event - it never touches WooCommerce stock, never replays or reverses an inventory movement, and unschedules any pending retry so it can't be revived later.
* Fix: Clicking "Prune & optimize now" on a large events table could return a 524 Gateway Timeout from Cloudflare (or any CDN/proxy in front of the site - the default edge timeout on Cloudflare's free plan is about 100 seconds) before the request finished, because rebuilding a multi-gigabyte table with `OPTIMIZE TABLE` can take well over a minute. Pruning and log cleanup still run immediately; table optimisation is now a separate, optional step (its own checkbox) that only starts after pruning has actually finished, and always runs as its own background job - the click itself returns in well under a second regardless of table size.
* Improved: Maintenance (log cleanup, event pruning, and the optional table rebuild) is now one resumable background job instead of a single bounded pass per click: starting it continues automatically across as many passes as needed, a second click or the hourly schedule firing mid-run is reported as "already running" rather than starting an overlapping job, and a genuine database error during any phase is reported as failed rather than silently treated as finished. The Log screen's "Database maintenance" card shows exact (not InnoDB-estimated) row counts per event status, how many events are currently eligible for pruning, live progress while a job runs, and the real result MySQL returned for the last table optimisation rather than a generic success message.
* Improved: Log retention is no longer limited to 7/14/30 days - choose anywhere from 6 hours up to a year under Settings → Reliability, and the background cleanup now runs hourly instead of once a day so a short retention window is actually kept to.
* Hardening: Two near-simultaneous attempts to process the same delivery (an Action Scheduler retry and a stale WP-Cron fallback firing together, for example) can no longer both send it to the destination store - claiming a delivery for processing is now a single conditional database update that only one caller can win.
* Fix: A maintenance job could get stuck showing "Optimising tables…" indefinitely - with new events/deliveries also stalled behind it - if the single `OPTIMIZE TABLE` call on a very large table was killed by a hosting execution limit partway through, since nothing was left to report it failed. A job that hasn't made progress for 30 minutes is now automatically detected and marked failed the next time its status is checked, and a "Reset maintenance status" button is available any time a job is running or failed, for when it needs to be cleared sooner. The "Also optimise tables" option now also warns up front once the events table is already large enough (300MB+) that this is a real risk, and recommends pruning on its own (fast, no such risk) or WP-CLI (no time limit at all) instead.
* Tweak: `wp kitgenix-multistore-sync-for-woocommerce prune-events` now accepts `--hours=<n>` alongside the existing `--days=<n>`, matching the new hourly retention setting, and its `--optimize` flag now reports MySQL's actual per-table result instead of assuming success.
* Dev: Bumped the version to 2.2.1 across the plugin.

Full release history is available in the plugin's `CHANGELOG.md` file.
