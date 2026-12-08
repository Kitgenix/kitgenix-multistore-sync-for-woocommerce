<?php
namespace Kitgenix\MultiStore\Support;

final class Settings {
    private const KEY = 'kitgenix_multistore_sync_for_woocommerce_settings';

    public function all(): array {
        $defaults = array(
            'role' => 'control',
            'network_mode' => 'paired',
            'native_control_blog_id' => 0,
            'product_direction' => 'control_only',
            'sync_products' => 'yes',
            'sync_inventory' => 'yes',
            'sync_orders' => 'yes',
            'sync_coupons' => 'yes',
            'sync_customers' => 'no',
            'sync_images' => 'yes',
            'media_mode' => 'local_copy',
            'sync_reviews' => 'no',
            'review_direction' => 'network',
            'sync_custom_tabs' => 'no',
            'sync_rest_products' => 'yes',
            'sku_assisted_linking' => 'yes',
            'coupon_assisted_linking' => 'yes',
            'checkout_inventory_validation' => 'yes',
            'inventory_fail_closed' => 'no',
            'auto_publish_new_products' => 'yes',
            'rewrite_internal_links' => 'no',
            'allow_non_production_outbound' => 'no',
            'max_retries' => 8,
            'request_timeout' => 20,
            'log_retention_days' => 30,
            'log_retention_hours' => null,
            'allow_remote_gateway_refunds' => 'no',
            'remove_data_on_uninstall' => 'no',
            'store_groups' => array(),
            'store_pricing_rules' => array(),
            'store_policies' => array(),
            'custom_meta_keys' => array(),
            'custom_taxonomies' => array(),
            'term_meta_keys' => array( 'display_type' ),
            'network_my_account_orders' => 'no',
            'sequential_order_numbers' => 'no',
            'order_number_prefix' => '',
            'order_number_start' => 1000,
            'order_import_mode' => 'snapshot',
            'clone_products_on_order_import' => 'no',
            'allowed_roles' => array( 'administrator', 'shop_manager' ),
        );
        return wp_parse_args( (array) get_option( self::KEY, array() ), $defaults );
    }

    public function get( string $key, mixed $default = null ): mixed {
        $all = $this->all();
        return $all[ $key ] ?? $default;
    }

    public function set( array $values ): void {
        update_option( self::KEY, array_merge( $this->all(), $values ), false );
    }

    public function groups(): array {
        $groups = (array) $this->get( 'store_groups', array() );
        $out = array();
        foreach ( $groups as $id => $group ) {
            if ( ! is_array( $group ) ) continue;
            $id = sanitize_key( (string) $id );
            if ( ! $id ) continue;
            $out[ $id ] = array(
                'name' => sanitize_text_field( (string) ( $group['name'] ?? $id ) ),
                'stores' => array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) ( $group['stores'] ?? array() ) ) ) ) ),
            );
        }
        return $out;
    }

    public function save_groups( array $groups ): void { $this->set( array( 'store_groups' => $groups ) ); }

    public function pricing_rules(): array {
        $rules = (array) $this->get( 'store_pricing_rules', array() );
        $out = array();
        foreach ( $rules as $uuid => $rule ) {
            $uuid = sanitize_text_field( (string) $uuid );
            if ( ! wp_is_uuid( $uuid ) || ! is_array( $rule ) ) continue;
            $out[ $uuid ] = $this->sanitize_pricing_rule( $rule );
        }
        return $out;
    }

    /** @param array<string,mixed> $rule */
    private function sanitize_pricing_rule( array $rule ): array {
        $percentage   = is_numeric( $rule['percentage'] ?? null ) ? (float) $rule['percentage'] : 0.0;
        $fixed_amount = is_numeric( $rule['fixed_amount'] ?? null ) ? (float) $rule['fixed_amount'] : 0.0;
        $multiplier   = is_numeric( $rule['multiplier'] ?? null ) ? (float) $rule['multiplier'] : 1.0;
        $mode         = \Kitgenix\MultiStore\Pricing\PriceCalculator::mode( $rule );
        $rounding     = \Kitgenix\MultiStore\Pricing\PriceCalculator::rounding( $rule );
        $sale_mode    = \Kitgenix\MultiStore\Pricing\PriceCalculator::sale_mode( $rule );
        return array(
            'enabled'      => 'yes' === (string) ( $rule['enabled'] ?? 'no' ) ? 'yes' : 'no',
            'mode'         => $mode,
            'percentage'   => max( -100.0, min( 1000.0, $percentage ) ),
            'fixed_amount' => max( -1000000.0, min( 1000000.0, $fixed_amount ) ),
            'multiplier'   => max( 0.0, min( 100.0, $multiplier ) ),
            'rounding'     => $rounding,
            'sale_mode'    => $sale_mode,
        );
    }

    public function pricing_rule( string $uuid ): array {
        return $this->pricing_rules()[ $uuid ] ?? $this->sanitize_pricing_rule( array() );
    }

    public function save_pricing_rules( array $rules ): void {
        $clean = array();
        foreach ( $rules as $uuid => $rule ) {
            $uuid = sanitize_text_field( (string) $uuid );
            if ( ! wp_is_uuid( $uuid ) || ! is_array( $rule ) ) continue;
            $clean[ $uuid ] = $this->sanitize_pricing_rule( $rule );
        }
        $this->set( array( 'store_pricing_rules' => $clean ) );
    }

    public function policies(): array {
        $stored = (array) $this->get( 'store_policies', array() );
        $out = array();
        foreach ( $stored as $uuid => $policy ) {
            if ( ! wp_is_uuid( (string) $uuid ) || ! is_array( $policy ) ) continue;
            $out[ $uuid ] = $this->sanitize_policy( $policy );
        }
        return $out;
    }

    public function policy( string $uuid ): array {
        $policies = $this->policies();
        return $policies[ $uuid ] ?? $this->default_policy();
    }

    public function save_policies( array $policies ): void { $this->set( array( 'store_policies' => $policies ) ); }

    public function default_policy(): array {
        $fields = array();
        foreach ( self::policy_fields() as $key => $_label ) {
            $fields[ $key ] = array( 'publish' => 'yes', 'update' => 'yes' );
        }
        return array( 'fields' => $fields );
    }

    public static function policy_fields(): array {
        return array(
            'name' => 'Product name', 'slug' => 'Slug', 'status' => 'Status', 'featured' => 'Featured',
            'catalog_visibility' => 'Catalog visibility', 'description' => 'Description', 'short_description' => 'Short description',
            'sku' => 'SKU', 'global_unique_id' => 'GTIN / unique ID', 'mpn' => 'MPN (manufacturer part number)', 'price' => 'Regular & sale prices', 'tax' => 'Tax',
            'inventory' => 'Inventory', 'backorders' => 'Backorders', 'low_stock' => 'Low-stock threshold', 'sold_individually' => 'Sold individually',
            'shipping' => 'Weight, dimensions & shipping class', 'reviews_allowed' => 'Reviews enabled', 'reviews' => 'Product reviews',
            'purchase_note' => 'Purchase note', 'downloads' => 'Downloads', 'categories' => 'Categories', 'tags' => 'Tags', 'brands' => 'Brands',
            'custom_taxonomies' => 'Custom taxonomies', 'attributes' => 'Attributes & terms', 'images' => 'Images & image metadata',
            'linked_products' => 'Upsells, cross-sells & grouped children', 'variations' => 'Variations', 'seo' => 'SEO metadata',
            'custom_meta' => 'Custom metadata', 'language' => 'WPML / Polylang language', 'integration_data' => 'Integration-specific data',
            'custom_tabs' => 'Custom tabs (Kitgenix Custom Tabs)', 'custom_tab_documents' => 'Custom tab documents (Kitgenix Document Manager)',
        );
    }

    private function sanitize_policy( array $policy ): array {
        $defaults = $this->default_policy();
        foreach ( self::policy_fields() as $key => $_label ) {
            $row = (array) ( $policy['fields'][ $key ] ?? array() );
            $defaults['fields'][ $key ] = array(
                'publish' => 'yes' === (string) ( $row['publish'] ?? 'yes' ) ? 'yes' : 'no',
                'update' => 'yes' === (string) ( $row['update'] ?? 'yes' ) ? 'yes' : 'no',
            );
        }
        return $defaults;
    }

    public function custom_meta_keys(): array {
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $this->get( 'custom_meta_keys', array() ) ) ) ) );
    }

    public function custom_taxonomies(): array {
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $this->get( 'custom_taxonomies', array() ) ) ) ) );
    }

    public function term_meta_keys(): array {
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $this->get( 'term_meta_keys', array() ) ) ) ) );
    }

    public function allowed_roles(): array {
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $this->get( 'allowed_roles', array( 'administrator', 'shop_manager' ) ) ) ) ) );
    }

    /**
     * How long to keep technical logs and finished sync event history, in hours.
     * `log_retention_hours` is the canonical setting (set by the current Settings UI,
     * with hour/day/month presets); a site whose stored option predates it only has
     * the older whole-days `log_retention_days`, so that is converted to hours instead
     * of being ignored.
     */
    public function log_retention_hours(): int {
        $hours = $this->get( 'log_retention_hours', null );
        if ( null !== $hours && '' !== $hours ) {
            return max( 1, (int) $hours );
        }
        return max( 1, (int) $this->get( 'log_retention_days', 30 ) * 24 );
    }

    public function role(): string { return (string) $this->get( 'role', 'control' ); }
    public function is_control(): bool { return 'control' === $this->role(); }
    public function is_connected(): bool { return 'connected' === $this->role(); }
}
