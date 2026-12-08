<?php
/**
 * Plugin Name: Kitgenix MultiStore Sync for WooCommerce
 * Plugin URI: https://kitgenix.com/
 * Description: Secure, queue-backed multi-store product, inventory, order, customer and coupon synchronisation for WooCommerce.
 * Version: 2.3.0
 * Author: Kitgenix
 * Author URI: https://kitgenix.com/
 * Text Domain: kitgenix-multistore-sync-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.4
 * Network: true
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_VERSION', '2.3.0' );
define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_DB_VERSION', '1.0.0' );
define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_FILE', __FILE__ );
define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_DIR', plugin_dir_path( __FILE__ ) );
define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_URL', plugin_dir_url( __FILE__ ) );
define( 'KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_BASENAME', plugin_basename( __FILE__ ) );

// Shared Kitgenix admin: the Kitgenix menu, the hub page and the shared admin UI
// strings. The newest copy among active Kitgenix plugins is the one that loads.
require_once __DIR__ . '/includes/kitgenix-hub.php';

if ( ! function_exists( 'kitgenix_multistore_register_admin_ui_style' ) ) {
    function kitgenix_multistore_register_admin_ui_style(): void {
        if ( ! is_admin() ) {
            return;
        }

        if ( function_exists( 'wp_style_is' ) && wp_style_is( 'kitgenix-multistore-sync-for-woocommerce-admin-ui', 'registered' ) ) {
            return;
        }

        $ver      = KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_VERSION;
        $css_file = plugin_dir_path( __FILE__ ) . 'assets/css/kitgenix-admin-ui.css';
        $css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : $ver;

        wp_register_style( 'kitgenix-multistore-sync-for-woocommerce-admin-ui', plugins_url( 'assets/css/kitgenix-admin-ui.css', __FILE__ ), [], $css_ver );
    }
}
add_action( 'admin_enqueue_scripts', 'kitgenix_multistore_register_admin_ui_style', 5 );

add_action(
    'before_woocommerce_init',
    static function (): void {
        if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
        }
    }
);

spl_autoload_register(
    static function ( string $class ): void {
        $prefix = 'Kitgenix\\MultiStore\\';
        if ( 0 !== strpos( $class, $prefix ) ) {
            return;
        }
        $relative = substr( $class, strlen( $prefix ) );
        $file     = KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
        if ( is_readable( $file ) ) {
            require_once $file;
        }
    }
);

register_activation_hook( __FILE__, array( 'Kitgenix\\MultiStore\\Database\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Kitgenix\\MultiStore\\Database\\Schema', 'deactivate' ) );

add_action(
    'plugins_loaded',
    static function (): void {
        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action(
                'admin_notices',
                static function (): void {
                    if ( current_user_can( 'activate_plugins' ) ) {
                        echo '<div class="notice notice-error"><p><strong>Kitgenix MultiStore:</strong> WooCommerce must be active.</p></div>';
                    }
                }
            );
            return;
        }

        if ( version_compare( PHP_VERSION, '8.2', '<' ) ) {
            return;
        }

        // boot() runs on plugins_loaded, before WordPress finishes bootstrapping -
        // an uncaught error here (a missing/broken class file from a partial
        // upload or deploy, for example) would otherwise be a fatal that takes
        // down the entire site, including wp-admin, not just this plugin. Fail
        // safe instead: log it, show an actionable admin notice, and let the
        // rest of the site keep running.
        try {
            Kitgenix\MultiStore\Plugin::instance()->boot();
        } catch ( \Throwable $e ) {
            error_log( sprintf( 'Kitgenix MultiStore for WooCommerce failed to start: %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: this is the only viable channel this early, before the plugin's own DB-backed Logger has booted.
            add_action(
                'admin_notices',
                static function () use ( $e ): void {
                    if ( current_user_can( 'activate_plugins' ) ) {
                        echo '<div class="notice notice-error"><p><strong>Kitgenix MultiStore for WooCommerce</strong> failed to start and has been disabled for this request: '
                            . esc_html( $e->getMessage() )
                            . '. This usually means the plugin files are incomplete on this server - try reinstalling the full plugin, or contact support if it persists.</p></div>';
                    }
                }
            );
        }
    },
    20
);
