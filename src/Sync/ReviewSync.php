<?php
namespace Kitgenix\MultiStore\Sync;

use Kitgenix\MultiStore\Repository\MappingRepository;
use Kitgenix\MultiStore\Support\Context;
use Kitgenix\MultiStore\Support\Logger;
use Kitgenix\MultiStore\Support\Settings;
use Kitgenix\MultiStore\Support\Uuid;

final class ReviewSync {
    private array $pending = array();

    public function __construct( private MappingRepository $mappings, private Dispatcher $dispatcher, private Settings $settings, private Logger $logger ) {}

    public function hooks(): void {
        // wp_insert_comment, not comment_post: comment_post only fires for the core comment form (wp_new_comment), so reviews
        // created directly with wp_insert_comment() - e.g. Customer Reviews for WooCommerce reminder forms and imports - were never sent.
        add_action( 'wp_insert_comment', array( $this, 'comment_created' ), 30, 1 );
        add_action( 'edit_comment', array( $this, 'comment_changed' ), 30, 1 );
        add_action( 'transition_comment_status', array( $this, 'status_changed' ), 30, 3 );
        // delete_comment, not deleted_comment: core removes comment meta (and with it the review network ID) before deleted_comment fires.
        add_action( 'delete_comment', array( $this, 'comment_deleted' ), 30, 2 );
        add_action( 'shutdown', array( $this, 'flush' ), 30 );
    }

    public function comment_created( int $comment_id ): void { $this->comment_changed( $comment_id ); }
    public function status_changed( string $new, string $old, \WP_Comment $comment ): void { if ( $new !== $old ) $this->comment_changed( (int) $comment->comment_ID ); }

    // Sending is deferred to shutdown because the rating (and other review meta) is often saved after the comment row is inserted.
    // The remote-context check must happen now: received reviews are inserted inside Context::remote(), which has ended by shutdown.
    public function comment_changed( int $comment_id ): void {
        if ( Context::is_remote() || 'yes' !== $this->settings->get( 'sync_reviews', 'no' ) ) return;
        $this->pending[ $comment_id ] = true;
    }

    public function flush(): void {
        foreach ( array_keys( $this->pending ) as $comment_id ) $this->send( (int) $comment_id );
        $this->pending = array();
    }

    private function send( int $comment_id ): void {
        $comment = get_comment( $comment_id ); if ( ! $comment || 'review' !== $comment->comment_type || 'product' !== get_post_type( $comment->comment_post_ID ) ) return;
        if ( $this->settings->is_connected() && 'network' !== $this->settings->get( 'review_direction', 'network' ) ) {
            // Explicit log line, not a silent return: a connected store with "Control →
            // connected only" selected (whether intentionally or because the two stores'
            // Review direction settings were never matched up - it is set per store, not
            // shared) will otherwise look identical to a review that failed to send, with
            // nothing in the Log to tell the two apart.
            $this->logger->info( 'Local review not sent to the network: this store\'s Review direction is set to Control → connected only.', array( 'comment_id' => $comment_id, 'product_id' => $comment->comment_post_ID ) );
            return;
        }
        $product = wc_get_product( $comment->comment_post_ID );
        $product_network = (string) get_post_meta( $comment->comment_post_ID, '_kitgenix_multistore_sync_for_woocommerce_network_id', true );
        if ( ! wp_is_uuid( $product_network ) ) $product_network = $this->mappings->network_id( 'product', (int) $comment->comment_post_ID, (string) ( $product?->get_sku() ?? '' ) );
        $review_network = (string) get_comment_meta( $comment_id, '_kitgenix_multistore_sync_for_woocommerce_review_network_id', true );
        if ( ! wp_is_uuid( $review_network ) ) { $review_network = Uuid::make(); update_comment_meta( $comment_id, '_kitgenix_multistore_sync_for_woocommerce_review_network_id', $review_network ); }
        $payload = array(
            'network_id' => $review_network, 'product_network_id' => $product_network, 'product_sku' => (string) ( $product?->get_sku() ?? '' ),
            'author' => $comment->comment_author, 'content' => $comment->comment_content, 'date_gmt' => $comment->comment_date_gmt,
            'approved' => $comment->comment_approved, 'rating' => (int) get_comment_meta( $comment_id, 'rating', true ), 'verified' => (int) get_comment_meta( $comment_id, 'verified', true ),
        );
        $event = $this->dispatcher->dispatch( 'review_upsert', 'review', $review_network, $payload );
        if ( ! is_wp_error( $event ) ) $this->logger->info( 'Review queued for network sync.', array( 'comment_id' => $comment_id, 'product_id' => $comment->comment_post_ID, 'network_id' => $review_network ) );
    }

    public function comment_deleted( int $comment_id, \WP_Comment $comment ): void {
        unset( $this->pending[ (int) $comment_id ] );
        if ( Context::is_remote() || 'yes' !== $this->settings->get( 'sync_reviews', 'no' ) || 'review' !== $comment->comment_type ) return;
        if ( $this->settings->is_connected() && 'network' !== $this->settings->get( 'review_direction', 'network' ) ) return;
        $review_network = (string) get_comment_meta( $comment_id, '_kitgenix_multistore_sync_for_woocommerce_review_network_id', true );
        $product_network = (string) get_post_meta( $comment->comment_post_ID, '_kitgenix_multistore_sync_for_woocommerce_network_id', true );
        if ( wp_is_uuid( $review_network ) && wp_is_uuid( $product_network ) ) $this->dispatcher->dispatch( 'review_delete', 'review', $review_network, array( 'network_id' => $review_network, 'product_network_id' => $product_network ) );
    }

    public function receive_upsert( array $payload, string $source ): array|\WP_Error {
        if ( 'yes' !== $this->settings->get( 'sync_reviews', 'no' ) ) return array( 'skipped' => true );
        $review_network = sanitize_text_field( (string) ( $payload['network_id'] ?? '' ) ); $product_network = sanitize_text_field( (string) ( $payload['product_network_id'] ?? '' ) );
        if ( ! wp_is_uuid( $review_network ) || ! wp_is_uuid( $product_network ) ) return new \WP_Error( 'kitgenix_multistore_sync_for_woocommerce_review_payload', 'Invalid review payload.' );
        $product_id = $this->mappings->local_id( $product_network, 'product' );
        if ( ! $product_id && 'yes' === $this->settings->get( 'sku_assisted_linking', 'yes' ) && ! empty( $payload['product_sku'] ) ) {
            // The sending store may have minted a network ID for this product itself (if
            // it originated there, or was never seen in a sync by this store) rather than
            // the one this store already knows the product by. Matching on SKU - the same
            // assisted-linking already used for products/coupons - adopts that local
            // product into the mapping instead of refusing a review for a product that
            // genuinely exists here, just not yet under this exact network ID.
            $matched_id = (int) wc_get_product_id_by_sku( wc_clean( (string) $payload['product_sku'] ) );
            if ( $matched_id ) { $product_id = $matched_id; $this->mappings->upsert( $product_network, 'product', Uuid::site(), $product_id, (string) $payload['product_sku'], 0 ); }
        }
        if ( ! $product_id ) return new \WP_Error( 'kitgenix_multistore_sync_for_woocommerce_review_product', 'Review product mapping is missing.', array( 'status' => 404 ) );
        $comments = get_comments( array( 'post_id' => $product_id, 'meta_key' => '_kitgenix_multistore_sync_for_woocommerce_review_network_id', 'meta_value' => $review_network, 'number' => 1, 'status' => 'all' ) );  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- get_comments() has no other way to look up a review by this plugin's own network-UUID comment meta; scope is already bounded to a single product (post_id) and number=>1.
        $data = array( 'comment_post_ID' => $product_id, 'comment_author' => sanitize_text_field( (string) ( $payload['author'] ?? 'Customer' ) ), 'comment_content' => wp_kses_post( (string) ( $payload['content'] ?? '' ) ), 'comment_type' => 'review', 'comment_approved' => sanitize_text_field( (string) ( $payload['approved'] ?? '1' ) ), 'comment_date_gmt' => sanitize_text_field( (string) ( $payload['date_gmt'] ?? current_time( 'mysql', true ) ) ), 'comment_date' => get_date_from_gmt( sanitize_text_field( (string) ( $payload['date_gmt'] ?? current_time( 'mysql', true ) ) ) ) );
        $cid = Context::remote( function() use ( $comments, $data, $review_network, $payload ) {
            if ( $comments ) { $row = $data; $row['comment_ID'] = $comments[0]->comment_ID; wp_update_comment( wp_slash( $row ) ); $id = (int) $comments[0]->comment_ID; }
            else { $id = (int) wp_insert_comment( wp_slash( $data ) ); if ( $id ) update_comment_meta( $id, '_kitgenix_multistore_sync_for_woocommerce_review_network_id', $review_network ); }
            if ( $id ) { update_comment_meta( $id, 'rating', max( 0, min( 5, (int) ( $payload['rating'] ?? 0 ) ) ) ); update_comment_meta( $id, 'verified', ! empty( $payload['verified'] ) ? 1 : 0 ); }
            return $id;
        } );
        \WC_Comments::clear_transients( $product_id );
        if ( $this->settings->is_control() && $source !== Uuid::site() ) $this->dispatcher->dispatch( 'review_upsert', 'review', $review_network, $payload, $this->dispatcher->targets_for( $source ), $source );
        return array( 'local_id' => $cid, 'object_key' => $review_network );
    }

    public function receive_delete( array $payload, string $source ): array|\WP_Error {
        $review_network = sanitize_text_field( (string) ( $payload['network_id'] ?? '' ) ); $product_network = sanitize_text_field( (string) ( $payload['product_network_id'] ?? '' ) );
        if ( ! wp_is_uuid( $review_network ) ) return new \WP_Error( 'kitgenix_multistore_sync_for_woocommerce_review_payload', 'Invalid review payload.' );
        $product_id = $this->mappings->local_id( $product_network, 'product' );
        if ( $product_id ) {
            $comments = get_comments( array( 'post_id' => $product_id, 'meta_key' => '_kitgenix_multistore_sync_for_woocommerce_review_network_id', 'meta_value' => $review_network, 'number' => 1, 'status' => 'all' ) );  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- get_comments() has no other way to look up a review by this plugin's own network-UUID comment meta; scope is already bounded to a single product (post_id) and number=>1.
            if ( $comments ) Context::remote( fn() => wp_delete_comment( $comments[0]->comment_ID, true ) );
            \WC_Comments::clear_transients( $product_id );
        }
        if ( $this->settings->is_control() && $source !== Uuid::site() ) $this->dispatcher->dispatch( 'review_delete', 'review', $review_network, $payload, $this->dispatcher->targets_for( $source ), $source );
        return array( 'local_id' => 0, 'object_key' => $review_network );
    }
}
