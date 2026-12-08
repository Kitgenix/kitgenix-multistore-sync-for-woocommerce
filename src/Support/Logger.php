<?php
namespace Kitgenix\MultiStore\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// -- Every query here targets this plugin's own fixed log table name built from
// $wpdb->prefix, never user input, via $wpdb->insert() or $wpdb->prepare(); this
// is a plugin-owned custom table with no WordPress core object-cache group, so a
// direct $wpdb call is the only way to interact with it.
final class Logger {
    public function log( string $level, string $message, array $context = array() ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'kitgenix_multistore_sync_for_woocommerce_logs';
        $wpdb->insert(
            $table,
            array(
                'level'      => sanitize_key( $level ),
                'message'    => wp_strip_all_tags( $message ),
                'context'    => wp_json_encode( $context, JSON_UNESCAPED_SLASHES ),
                'created_at' => current_time( 'mysql', true ),
            ),
            array( '%s', '%s', '%s', '%s' )
        );
        if ( function_exists( 'wc_get_logger' ) && in_array( $level, array( 'error', 'critical' ), true ) ) {
            wc_get_logger()->log( $level, $message, array_merge( array( 'source' => 'kitgenix-multistore-sync-for-woocommerce' ), $context ) );
        }
    }

    /**
     * Deletes log rows older than the retention window in bounded batches instead of one
     * unbounded DELETE, so a logs table that was never cleaned up before (or one inflated by a
     * burst of repeated entries) can't hold a long-running lock on its own first pass. Returns a
     * structured result - exact rows deleted, whether the time budget ran out with more still
     * eligible, and any database error - rather than silently succeeding either way.
     *
     * A lock wait / deadlock / statement-time-limit failure is returned as 'transient_error' with
     * 'more' set (retry on the next pass), not as a fatal 'error'.
     *
     * @return array{deleted:int,more:bool,error:string,transient_error:string}
     */
    public function cleanup( int $hours = 720, int $time_limit = 10 ): array {
        global $wpdb;
        $hours    = max( 1, $hours );
        $cutoff   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS * $hours );
        $table    = $wpdb->prefix . 'kitgenix_multistore_sync_for_woocommerce_logs';
        $batch    = 1000;
        $deadline = microtime( true ) + max( 1, $time_limit );
        $deleted  = 0;
        $slowest  = 0.0;
        // Server-side statement/lock-wait limits: PHP cannot interrupt a DELETE blocked inside
        // the database, so the deadline below would otherwise only apply once it returned.
        $restore  = DbSession::bounded( min( max( 1, $time_limit ), 60 ), 10 );
        try {
            do {
                $remaining = $deadline - microtime( true );
                if ( $slowest > 0 && $remaining < $slowest * 1.5 ) {
                    return array( 'deleted' => $deleted, 'more' => true, 'error' => '', 'transient_error' => '' );
                }
                $started  = microtime( true );
                $affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT %d', $table, $cutoff, $batch ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched delete from the plugin's own log table.
                if ( false === $affected ) {
                    $error = (string) $wpdb->last_error ?: 'Unknown database error deleting log rows.';
                    // A lock wait / statement-time limit just means "try again on the next pass".
                    if ( DbSession::is_transient( $error ) ) return array( 'deleted' => $deleted, 'more' => true, 'error' => '', 'transient_error' => $error );
                    return array( 'deleted' => $deleted, 'more' => false, 'error' => $error, 'transient_error' => '' );
                }
                $deleted += (int) $affected;
                $slowest  = max( $slowest, microtime( true ) - $started );
            } while ( (int) $affected === $batch );
        } finally {
            $restore();
        }
        return array( 'deleted' => $deleted, 'more' => false, 'error' => '', 'transient_error' => '' );
    }

    public function clear(): void { global $wpdb; $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}kitgenix_multistore_sync_for_woocommerce_logs" ); }

    public function info( string $message, array $context = array() ): void { $this->log( 'info', $message, $context ); }
    public function warning( string $message, array $context = array() ): void { $this->log( 'warning', $message, $context ); }
    public function error( string $message, array $context = array() ): void { $this->log( 'error', $message, $context ); }
}
