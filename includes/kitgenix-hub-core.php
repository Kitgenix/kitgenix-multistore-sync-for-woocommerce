<?php
/**
 * Kitgenix shared admin: the Kitgenix top-level menu, the hub page, and the
 * shared admin UI strings.
 *
 * Source of truth: _kitgenix-shared/includes/kitgenix-hub-core.php. Every
 * Kitgenix plugin ships a copy made by _kitgenix-shared/sync.sh – edit the
 * shared copy, never a plugin's copy, then run the sync script. The sync
 * script swaps kitgenix-text-domain for each plugin's own text domain.
 *
 * Loaded once per request by kitgenix_hub_boot() (see kitgenix-hub.php) from
 * whichever active Kitgenix plugin ships the newest copy.
 *
 * Function names here are deliberately new (kitgenix_hub_*): plugins built
 * before this file existed define kitgenix_render_admin_page() and friends
 * at load time, and on a site that mixes old and new Kitgenix plugins this
 * code must not be shadowed by those older copies. The menu is registered
 * at priority 4, one step ahead of the old kitgenix_ensure_admin_menu() at
 * priority 5, so the newest hub always owns the page.
 *
 * @package Kitgenix
 */

defined( 'ABSPATH' ) || exit;

// A constant, not function_exists(): PHP declares this file's functions before
// any of its code runs, so a function_exists() guard here would always be true.
if ( defined( 'KITGENIX_HUB_VERSION' ) ) {
	return;
}

define( 'KITGENIX_HUB_VERSION', '2.3.0' );
define( 'KITGENIX_HUB_PLUGIN_ROOT', dirname( __DIR__ ) . '/' );

/**
 * URL of an asset inside the plugin that supplied this hub copy.
 */
function kitgenix_hub_asset_url( string $path ): string {
	return plugins_url( $path, KITGENIX_HUB_PLUGIN_ROOT . 'kitgenix-hub-root.php' );
}

/**
 * Base64 SVG for the Kitgenix top-level menu icon.
 */
function kitgenix_hub_menu_icon(): string {
	foreach ( [ 'kitgenix-wordpress-admin-menu-favicon.svg', 'kitgenix-black-favicon.svg' ] as $file ) {
		$icon_path = KITGENIX_HUB_PLUGIN_ROOT . 'assets/images/logos/' . $file;
		if ( ! is_readable( $icon_path ) ) {
			continue;
		}
		$svg = file_get_contents( $icon_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local bundled file.
		if ( false !== $svg && '' !== trim( $svg ) ) {
			return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- data URI for the menu icon.
		}
	}

	return 'dashicons-admin-generic';
}

/**
 * Capability needed to see the Kitgenix menu and hub.
 */
function kitgenix_hub_capability(): string {
	$capability = class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	if ( ! current_user_can( $capability ) && current_user_can( 'manage_options' ) ) {
		$capability = 'manage_options';
	}
	return $capability;
}

/**
 * Register the shared Kitgenix top-level menu (once).
 */
function kitgenix_hub_register_menu(): void {
	global $admin_page_hooks;

	if ( ! is_admin() || isset( $admin_page_hooks['kitgenix'] ) ) {
		return;
	}

	add_menu_page(
		__( 'Kitgenix', 'kitgenix-multistore-sync-for-woocommerce' ),
		__( 'Kitgenix', 'kitgenix-multistore-sync-for-woocommerce' ),
		kitgenix_hub_capability(),
		'kitgenix',
		'kitgenix_hub_render_page',
		kitgenix_hub_menu_icon(),
		58
	);

	// Rename WordPress's automatic first submenu entry ("Kitgenix") so the
	// hub reads as its own page alongside each plugin's entry.
	add_submenu_page(
		'kitgenix',
		__( 'Kitgenix Plugins', 'kitgenix-multistore-sync-for-woocommerce' ),
		__( 'All Plugins', 'kitgenix-multistore-sync-for-woocommerce' ),
		kitgenix_hub_capability(),
		'kitgenix',
		'kitgenix_hub_render_page'
	);
}
add_action( 'admin_menu', 'kitgenix_hub_register_menu', 4 );

if ( ! function_exists( 'kitgenix_ensure_admin_menu' ) ) {
	/**
	 * Back-compat entry point: plugin settings screens call this before adding
	 * their submenu under "kitgenix".
	 */
	function kitgenix_ensure_admin_menu(): void {
		kitgenix_hub_register_menu();
	}
}

/**
 * Every Kitgenix plugin shown on the hub.
 *
 * @return array<int,array<string,string>>
 */
function kitgenix_hub_plugins(): array {
	return [
		[
			'id'   => 'turnstile',
			'name' => __( 'CAPTCHA for Cloudflare Turnstile', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-captcha-for-cloudflare-turnstile',
			'page' => 'kitgenix-captcha-for-cloudflare-turnstile',
			'desc' => __( 'Add Cloudflare Turnstile CAPTCHA to WordPress, WooCommerce, Elementor, and popular form plugins.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'pdf',
			'name' => __( 'PDF Invoicing for WooCommerce', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-pdf-invoicing-for-woocommerce',
			'page' => 'kitgenix-pdf-invoicing-settings',
			'desc' => __( 'Generate WooCommerce PDF invoices, receipts, packing slips, and credit notes with secure downloads and configurable email attachments.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'tracking',
			'name' => __( 'Order Tracking for WooCommerce', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-order-tracking-for-woocommerce',
			'page' => 'kitgenix-order-tracking-for-woocommerce-analytics',
			'desc' => __( 'Add WooCommerce order tracking, multi-shipment support, email tracking links, and a public customer tracking page.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'custom_tabs',
			'name' => __( 'Custom Tabs for WooCommerce', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-custom-tabs-for-woocommerce',
			'page' => 'kitgenix-custom-tabs-for-woocommerce',
			'desc' => __( 'Add custom WooCommerce product tabs with per-product content, global tabs, and lightweight controls.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'stock',
			'name' => __( 'Stock Sync for WooCommerce', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-stock-sync-for-woocommerce',
			'page' => 'kitgenix-stock-sync-for-woocommerce',
			'desc' => __( 'Sync WooCommerce stock between stores with secure master-child inventory updates and signed REST requests.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'multistore',
			'name' => __( 'MultiStore for WooCommerce', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-multistore-sync-for-woocommerce',
			'page' => 'kitgenix-multistore-sync-for-woocommerce',
			'desc' => __( 'Sync WooCommerce products, prices, media, and metadata between multiple stores with a secure master-child architecture.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'documents',
			'name' => __( 'Document Manager', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-document-manager',
			'page' => 'kitgenix-document-manager',
			'desc' => __( 'Manage document downloads with stable links, version history, and private file access.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'image_optimizer',
			'name' => __( 'Image Optimizer', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-image-optimizer',
			'page' => 'kitgenix-image-optimizer',
			'desc' => __( 'Optimize, compress, and resize images in your WordPress media library with automatic on-upload processing and bulk optimization tools.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'affiliate',
			'name' => __( 'Affiliate Link Manager', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-affiliate-link-manager',
			'page' => 'kitgenix-affiliate-link-manager',
			'desc' => __( 'Manage affiliate short links, branded redirects, and click tracking from one WordPress dashboard.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
		[
			'id'   => 'database_cleaner',
			'name' => __( 'Database Cleaner', 'kitgenix-multistore-sync-for-woocommerce' ),
			'slug' => 'kitgenix-database-cleaner',
			'page' => 'kitgenix-database-cleaner',
			'desc' => __( 'Scan and clean your WordPress database safely, with plugin/theme attribution for every item found and a built-in recycle bin so nothing is ever deleted without a way back.', 'kitgenix-multistore-sync-for-woocommerce' ),
		],
	];
}

/* -------------------------------------------------------------------------
 * WordPress.org stats (installs, rating, artwork)
 *
 * One plugins_api() call per slug fetches everything the hub shows. Results,
 * including failures (e.g. a plugin not yet on WordPress.org), are cached so
 * a failed lookup is not retried on every visit. A cold cache never blocks
 * the hub: the page renders straight away without stats and a one-off cron
 * event fills the cache in the background.
 * ---------------------------------------------------------------------- */

const KITGENIX_HUB_WPORG_CACHE = 'kitgenix_hub_wporg_v3';

/**
 * Cached WordPress.org info for every hub plugin (possibly incomplete).
 *
 * @return array<string,array<string,mixed>>
 */
function kitgenix_hub_wporg_cached(): array {
	$cached = get_transient( KITGENIX_HUB_WPORG_CACHE );
	return is_array( $cached ) ? $cached : [];
}

/**
 * Fetch any slugs missing from the cache. Runs from cron, never on page view.
 */
function kitgenix_hub_wporg_refresh(): void {
	$cached  = kitgenix_hub_wporg_cached();
	$changed = false;

	if ( ! function_exists( 'plugins_api' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	}

	foreach ( kitgenix_hub_plugins() as $plugin ) {
		$slug = sanitize_key( $plugin['slug'] );
		if ( isset( $cached[ $slug ] ) && ( empty( $cached[ $slug ]['failed'] ) || (int) $cached[ $slug ]['retry_at'] > time() ) ) {
			continue;
		}

		$info = plugins_api(
			'plugin_information',
			[
				'slug'   => $slug,
				'fields' => [
					'active_installs'   => true,
					'rating'            => true,
					'icons'             => true,
					'banners'           => true,
					'short_description' => false,
					'description'       => false,
					'sections'          => false,
					'versions'          => false,
					'ratings'           => false,
					'downloaded'        => false,
					'last_updated'      => false,
					'added'             => false,
					'tags'              => false,
					'requires'          => false,
					'requires_php'      => false,
					'tested'            => false,
					'homepage'          => false,
					'donate_link'       => false,
					'contributors'      => false,
					'screenshots'       => false,
				],
			]
		);

		$changed = true;

		if ( is_wp_error( $info ) || ! is_object( $info ) ) {
			$cached[ $slug ] = [
				'failed'   => true,
				'retry_at' => time() + 6 * HOUR_IN_SECONDS,
			];
			continue;
		}

		$media = [];
		$banners = isset( $info->banners ) ? (array) $info->banners : [];
		foreach ( [ 'high', 'low' ] as $key ) {
			if ( ! empty( $banners[ $key ] ) && is_string( $banners[ $key ] ) ) {
				$media = [ 'url' => $banners[ $key ], 'type' => 'banner' ];
				break;
			}
		}
		if ( ! $media ) {
			$icons = isset( $info->icons ) ? (array) $info->icons : [];
			foreach ( [ 'svg', '2x', '1x', 'default' ] as $key ) {
				if ( ! empty( $icons[ $key ] ) && is_string( $icons[ $key ] ) ) {
					$media = [ 'url' => $icons[ $key ], 'type' => 'icon' ];
					break;
				}
			}
		}

		$cached[ $slug ] = [
			'installs' => isset( $info->active_installs ) ? (int) $info->active_installs : 0,
			'rating'   => isset( $info->rating ) ? (int) $info->rating : 0,
			'media'    => $media,
		];
	}

	if ( $changed ) {
		set_transient( KITGENIX_HUB_WPORG_CACHE, $cached, DAY_IN_SECONDS );
	}
}
add_action( 'kitgenix_hub_wporg_refresh', 'kitgenix_hub_wporg_refresh' );

/**
 * Cached stats for the hub; schedules a background refresh if anything is missing.
 *
 * @return array<string,array<string,mixed>>
 */
function kitgenix_hub_wporg_info(): array {
	$cached  = kitgenix_hub_wporg_cached();
	$missing = false;
	foreach ( kitgenix_hub_plugins() as $plugin ) {
		$slug = sanitize_key( $plugin['slug'] );
		if ( ! isset( $cached[ $slug ] ) || ( ! empty( $cached[ $slug ]['failed'] ) && (int) $cached[ $slug ]['retry_at'] <= time() ) ) {
			$missing = true;
			break;
		}
	}

	if ( $missing && ! wp_next_scheduled( 'kitgenix_hub_wporg_refresh' ) ) {
		wp_schedule_single_event( time(), 'kitgenix_hub_wporg_refresh' );
	}

	return $cached;
}

/* -------------------------------------------------------------------------
 * Hub page
 * ---------------------------------------------------------------------- */

/**
 * Render one plugin card.
 *
 * @param array<string,string> $p      Plugin entry.
 * @param array<string,mixed>  $state  installed/active/version.
 * @param array<string,mixed>  $wporg  Cached WordPress.org info for the slug.
 */
function kitgenix_hub_render_card( array $p, array $state, array $wporg ): void {
	$slug      = (string) $p['slug'];
	$file      = $slug . '/' . $slug . '.php';
	$installed = ! empty( $state['installed'] );
	$active    = ! empty( $state['active'] );

	$badges = [];
	if ( ! $installed ) {
		$badges[] = '<span class="kitgenix-badge muted">' . esc_html__( 'Not installed', 'kitgenix-multistore-sync-for-woocommerce' ) . '</span>';
	} elseif ( $active ) {
		$badges[] = '<span class="kitgenix-badge ok">' . esc_html__( 'Active', 'kitgenix-multistore-sync-for-woocommerce' ) . '</span>';
	} else {
		$badges[] = '<span class="kitgenix-badge warn">' . esc_html__( 'Inactive', 'kitgenix-multistore-sync-for-woocommerce' ) . '</span>';
	}
	if ( $installed && ! empty( $state['version'] ) ) {
		$badges[] = '<span class="kitgenix-badge muted">v' . esc_html( (string) $state['version'] ) . '</span>';
	}
	if ( ! empty( $wporg['rating'] ) ) {
		/* translators: %s: average rating out of 5 with one decimal place, e.g. "4.5". */
		$badges[] = '<span class="kitgenix-badge muted">' . esc_html( sprintf( __( '★ %s/5', 'kitgenix-multistore-sync-for-woocommerce' ), number_format_i18n( ( (int) $wporg['rating'] / 100 ) * 5, 1 ) ) ) . '</span>';
	}
	if ( ! empty( $wporg['installs'] ) ) {
		/* translators: %s: number of active installs, e.g. "1,000". */
		$badges[] = '<span class="kitgenix-badge muted">' . esc_html( sprintf( __( '%s+ installs', 'kitgenix-multistore-sync-for-woocommerce' ), number_format_i18n( (int) $wporg['installs'] ) ) ) . '</span>';
	}

	$primary = '';
	if ( ! $installed ) {
		if ( current_user_can( 'install_plugins' ) ) {
			$url     = wp_nonce_url( admin_url( 'update.php?action=install-plugin&plugin=' . rawurlencode( $slug ) ), 'install-plugin_' . $slug );
			$primary = '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Install', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>';
		}
	} elseif ( ! $active ) {
		if ( current_user_can( 'activate_plugins' ) ) {
			$url     = wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $file ) . '&plugin_status=all&paged=1&s=' ), 'activate-plugin_' . $file );
			$primary = '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Activate', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>';
		} else {
			$primary = '<span class="description">' . esc_html__( 'You do not have permission to activate plugins.', 'kitgenix-multistore-sync-for-woocommerce' ) . '</span>';
		}
	} elseif ( ! empty( $p['page'] ) ) {
		$primary = '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . rawurlencode( (string) $p['page'] ) ) ) . '">' . esc_html__( 'Open', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>';
	}

	$details_url = admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $slug ) . '&TB_iframe=true&width=600&height=550' );
	$secondary   = '<a class="button button-secondary thickbox open-plugin-details-modal" href="' . esc_url( $details_url ) . '">' . esc_html__( 'Details', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>';

	$links = '<a href="' . esc_url( 'https://wordpress.org/support/plugin/' . rawurlencode( $slug ) . '/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support forum', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>'
		. '<a href="' . esc_url( 'https://wordpress.org/support/plugin/' . rawurlencode( $slug ) . '/reviews/#new-post' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a>';

	$media = '';
	if ( ! empty( $wporg['media']['url'] ) ) {
		$type  = 'banner' === ( $wporg['media']['type'] ?? '' ) ? 'banner' : 'icon';
		$media = '<div class="kitgenix-card-media kitgenix-card-media-' . esc_attr( $type ) . '"><img class="kitgenix-card-media-image" src="' . esc_url( (string) $wporg['media']['url'] ) . '" alt="" loading="lazy" /></div>';
	}

	$allowed = [
		'a'    => [ 'class' => true, 'href' => true, 'target' => true, 'rel' => true ],
		'span' => [ 'class' => true ],
		'p'    => [ 'class' => true ],
		'div'  => [ 'class' => true ],
		'img'  => [ 'class' => true, 'src' => true, 'alt' => true, 'loading' => true ],
	];

	echo wp_kses(
		'<div class="kitgenix-card" data-kitgenix-plugin="' . esc_attr( sanitize_key( (string) $p['id'] ) ) . '">'
		. $media
		. '<div class="kitgenix-card-body">'
		. '<div class="kitgenix-card-badges">' . implode( ' ', $badges ) . '</div>'
		. '<p class="kitgenix-card-title">' . esc_html( (string) $p['name'] ) . '</p>'
		. '<p class="kitgenix-card-desc">' . esc_html( (string) $p['desc'] ) . '</p>'
		. '</div>'
		. '<div class="kitgenix-card-actions">' . $primary . ' ' . $secondary . '<span class="kitgenix-card-links">' . $links . '</span></div>'
		. '</div>',
		$allowed
	);
}

/**
 * Render the Kitgenix hub page.
 */
function kitgenix_hub_render_page(): void {
	$allowed = current_user_can( 'manage_options' ) || ( class_exists( 'WooCommerce' ) && current_user_can( 'manage_woocommerce' ) );
	if ( ! $allowed ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'kitgenix-multistore-sync-for-woocommerce' ) );
	}

	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$plugins_data = get_plugins();
	$wporg        = kitgenix_hub_wporg_info();
	$mine         = [];
	$more         = [];

	foreach ( kitgenix_hub_plugins() as $p ) {
		$file      = $p['slug'] . '/' . $p['slug'] . '.php';
		$installed = isset( $plugins_data[ $file ] );
		$active    = $installed && ( is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) );
		$state     = [
			'installed' => $installed,
			'active'    => $active,
			'version'   => $installed ? (string) ( $plugins_data[ $file ]['Version'] ?? '' ) : '',
		];
		$entry = [ $p, $state, (array) ( $wporg[ sanitize_key( $p['slug'] ) ] ?? [] ) ];
		if ( $installed ) {
			$mine[] = $entry;
		} else {
			$more[] = $entry;
		}
	}

	// Active plugins first, then installed-but-inactive.
	usort(
		$mine,
		static function ( array $a, array $b ): int {
			return (int) $b[1]['active'] <=> (int) $a[1]['active'];
		}
	);

	$social = [
		'https://kitgenix.com'                     => [ 'globe-solid.svg', __( 'Website', 'kitgenix-multistore-sync-for-woocommerce' ) ],
		'https://www.facebook.com/groups/kitgenix'  => [ 'facebook-solid.svg', __( 'Facebook Community', 'kitgenix-multistore-sync-for-woocommerce' ) ],
		'https://www.facebook.com/kitgenix'         => [ 'facebook-solid.svg', 'Facebook' ],
		'https://www.instagram.com/kitgenix/'       => [ 'instagram-solid.svg', 'Instagram' ],
		'https://www.youtube.com/@Kitgenix'         => [ 'youtube-solid.svg', 'YouTube' ],
		'https://www.reddit.com/r/Kitgenix/'        => [ 'reddit-solid.svg', 'Reddit' ],
		'https://www.linkedin.com/company/kitgenix' => [ 'linkedin-solid.svg', 'LinkedIn' ],
		'https://x.com/kitgenix'                    => [ 'x-solid.svg', 'X' ],
		'https://www.tiktok.com/@kitgenix'          => [ 'tiktok-solid.svg', 'TikTok' ],
		'https://github.com/kitgenix'               => [ 'github-solid.svg', 'GitHub' ],
	];

	echo '<div class="wrap kitgenix-admin-app plugin-install-php" id="kitgenix-hub-app">';

	// Apply the theme chosen on any Kitgenix settings page (persisted in
	// localStorage by kitgenix-admin-tabs.js) before first paint.
	echo '<script>(function(){try{var t=window.localStorage.getItem("kitgenixAdminTheme");if(t!=="dark"&&t!=="light"){t=(window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches)?"dark":"light";}document.getElementById("kitgenix-hub-app").setAttribute("data-kitgenix-theme",t);}catch(e){}})();</script>';

	echo '<div class="kitgenix-hub-header"><div class="kitgenix-hub-brand">'
		. '<span class="kitgenix-topbar-brand"><img class="kitgenix-hub-logo" src="' . esc_url( kitgenix_hub_asset_url( 'assets/images/logos/kitgenix-primary-favicon.svg' ) ) . '" alt="' . esc_attr__( 'Kitgenix', 'kitgenix-multistore-sync-for-woocommerce' ) . '" width="30" height="30" /></span>'
		. '<span class="kitgenix-topbar-divider" aria-hidden="true"></span>'
		. '<div class="kitgenix-hub-brand-copy">'
		. '<h1 class="kitgenix-hub-title">' . esc_html__( 'Kitgenix', 'kitgenix-multistore-sync-for-woocommerce' ) . '</h1>'
		. '<p class="kitgenix-hub-description">' . esc_html__( 'Open, activate and discover Kitgenix plugins.', 'kitgenix-multistore-sync-for-woocommerce' ) . '</p>'
		. '</div></div><div class="kitgenix-hub-social-links">';
	foreach ( $social as $url => $item ) {
		echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $item[1] ) . '" title="' . esc_attr( $item[1] ) . '"><img src="' . esc_url( kitgenix_hub_asset_url( 'assets/images/social-media/' . $item[0] ) ) . '" alt="" width="13" height="13" aria-hidden="true" /><span class="screen-reader-text">' . esc_html( $item[1] ) . '</span></a>';
	}
	echo '</div></div>';

	// WordPress moves admin notices to just after .wp-header-end, so they sit
	// below the header instead of inside it.
	echo '<div class="kitgenix-admin-notices"><hr class="wp-header-end" /></div>';

	echo '<div class="kitgenix-hub-wrap"><div class="kitgenix-hub">';

	if ( $mine ) {
		echo '<h2 class="kitgenix-hub-section-title">' . esc_html__( 'Your plugins', 'kitgenix-multistore-sync-for-woocommerce' ) . '</h2><div class="kitgenix-hub-grid">';
		foreach ( $mine as $entry ) {
			kitgenix_hub_render_card( $entry[0], $entry[1], $entry[2] );
		}
		echo '</div>';
	}

	if ( $more ) {
		echo '<h2 class="kitgenix-hub-section-title">' . esc_html__( 'More from Kitgenix', 'kitgenix-multistore-sync-for-woocommerce' ) . '</h2><div class="kitgenix-hub-grid">';
		foreach ( $more as $entry ) {
			kitgenix_hub_render_card( $entry[0], $entry[1], $entry[2] );
		}
		echo '</div>';
	}

	echo '<div class="kitgenix-hub-feature-banner"><div class="kitgenix-hub-feature-banner-copy">'
		. '<h2>' . esc_html__( 'Have an idea for a new feature?', 'kitgenix-multistore-sync-for-woocommerce' ) . '</h2>'
		. '<p>' . esc_html__( 'Browse the roadmap, vote on ideas, and submit feature requests for any Kitgenix plugin.', 'kitgenix-multistore-sync-for-woocommerce' ) . '</p>'
		. '</div><a class="button button-primary" href="' . esc_url( 'https://roadmap.kitgenix.com' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Request a Feature', 'kitgenix-multistore-sync-for-woocommerce' ) . '</a></div>';

	echo '</div></div></div>';
}

/**
 * Hub page assets. Priority 1 so these handles are registered before any
 * older Kitgenix plugin's own hub enqueue runs (those skip registering when
 * the handle already exists).
 */
function kitgenix_hub_enqueue_assets( string $hook_suffix ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'kitgenix' !== $page && 'toplevel_page_kitgenix' !== $hook_suffix ) {
		return;
	}

	add_thickbox();
	wp_enqueue_style( 'plugin-install' );

	$ui_file  = KITGENIX_HUB_PLUGIN_ROOT . 'assets/css/kitgenix-admin-ui.css';
	$hub_file = KITGENIX_HUB_PLUGIN_ROOT . 'assets/css/kitgenix-hub.css';
	wp_register_style( 'kitgenix-hub-admin-ui', kitgenix_hub_asset_url( 'assets/css/kitgenix-admin-ui.css' ), [], file_exists( $ui_file ) ? (string) filemtime( $ui_file ) : KITGENIX_HUB_VERSION );
	wp_register_style( 'kitgenix-hub', kitgenix_hub_asset_url( 'assets/css/kitgenix-hub.css' ), [ 'kitgenix-hub-admin-ui' ], file_exists( $hub_file ) ? (string) filemtime( $hub_file ) : KITGENIX_HUB_VERSION );
	wp_enqueue_style( 'kitgenix-hub' );
}
add_action( 'admin_enqueue_scripts', 'kitgenix_hub_enqueue_assets', 1 );

/**
 * Translated strings for the shared admin UI script (kitgenix-admin-tabs.js),
 * printed before it on every screen that loads it, whichever plugin
 * enqueued it.
 */
function kitgenix_hub_admin_ui_l10n(): void {
	$scripts = wp_scripts();
	$strings = [
		'onThisPage' => __( 'On this page', 'kitgenix-multistore-sync-for-woocommerce' ),
		'save'       => __( 'Save changes', 'kitgenix-multistore-sync-for-woocommerce' ),
		'discard'    => __( 'Discard changes', 'kitgenix-multistore-sync-for-woocommerce' ),
		'unsaved'    => __( 'You have unsaved changes', 'kitgenix-multistore-sync-for-woocommerce' ),
		/* translators: %s: the text typed into the settings search box. */
		'noMatches'  => __( 'No settings match "%s" in this section.', 'kitgenix-multistore-sync-for-woocommerce' ),
	];
	$inline = 'window.KitgenixAdminUIL10n=' . wp_json_encode( $strings ) . ';';

	foreach ( $scripts->queue as $handle ) {
		$registered = $scripts->registered[ $handle ] ?? null;
		if ( $registered && is_string( $registered->src ) && str_ends_with( strtok( $registered->src, '?' ), 'kitgenix-admin-tabs.js' ) ) {
			wp_add_inline_script( $handle, $inline, 'before' );
			return;
		}
		// The tabs script is often a dependency of a plugin's own admin script.
		foreach ( (array) ( $registered->deps ?? [] ) as $dep ) {
			$dep_obj = $scripts->registered[ $dep ] ?? null;
			if ( $dep_obj && is_string( $dep_obj->src ) && str_ends_with( strtok( $dep_obj->src, '?' ), 'kitgenix-admin-tabs.js' ) ) {
				wp_add_inline_script( $dep, $inline, 'before' );
				return;
			}
		}
	}
}
add_action( 'admin_enqueue_scripts', 'kitgenix_hub_admin_ui_l10n', 999 );
