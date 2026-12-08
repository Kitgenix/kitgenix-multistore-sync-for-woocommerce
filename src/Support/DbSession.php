<?php
namespace Kitgenix\MultiStore\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// -- Only reads and sets this connection's own SESSION-scoped timeout variables; there is nothing
// to cache and no WordPress API for it.

/**
 * Server-side limits for background maintenance queries.
 *
 * PHP cannot interrupt a query that is blocked inside the database server: a time budget
 * checked in PHP only takes effect once the query has returned. The only reliable way to stop a
 * runaway or lock-blocked statement is to have the server itself enforce a limit, so this
 * sets, for the current connection only and only for the duration of one bounded pass:
 *
 *  - innodb_lock_wait_timeout - how long a DELETE/UPDATE may wait for a row lock held by a live
 *    delivery write before giving up with "Lock wait timeout exceeded" (MySQL and MariaDB).
 *  - max_execution_time (MySQL 5.7.8+, milliseconds, SELECT statements only) or
 *    max_statement_time (MariaDB 10.1+, seconds, every statement) - a hard per-statement cap.
 *
 * Every value is restored afterwards so nothing else in the request inherits it. Any variable
 * the server does not support is skipped silently; the guard is best-effort hardening, never a
 * reason for the maintenance pass to fail.
 */
final class DbSession {
    /**
     * @return callable(): void Restores the previous session values. Always call it (use finally).
     */
    public static function bounded( int $statement_seconds, int $lock_wait_seconds = 10 ): callable {
        global $wpdb;
        $statement_seconds = max( 1, $statement_seconds );
        $lock_wait_seconds = max( 1, $lock_wait_seconds );
        $restore           = array();
        $suppress          = $wpdb->suppress_errors( true );
        $saved_error       = $wpdb->last_error;

        $previous = $wpdb->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
        if ( is_numeric( $previous ) && false !== $wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', $lock_wait_seconds ) ) ) {
            $restore[] = $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', (int) $previous );
        }

        if ( self::is_mariadb() ) {
            $previous = $wpdb->get_var( 'SELECT @@SESSION.max_statement_time' );
            if ( is_numeric( $previous ) && false !== $wpdb->query( $wpdb->prepare( 'SET SESSION max_statement_time = %d', $statement_seconds ) ) ) {
                $restore[] = $wpdb->prepare( 'SET SESSION max_statement_time = %f', (float) $previous );
            }
        } else {
            $previous = $wpdb->get_var( 'SELECT @@SESSION.max_execution_time' );
            if ( is_numeric( $previous ) && false !== $wpdb->query( $wpdb->prepare( 'SET SESSION max_execution_time = %d', $statement_seconds * 1000 ) ) ) {
                $restore[] = $wpdb->prepare( 'SET SESSION max_execution_time = %d', (int) $previous );
            }
        }

        $wpdb->last_error = $saved_error;
        $wpdb->suppress_errors( $suppress );

        return static function () use ( $restore ): void {
            global $wpdb;
            if ( ! $restore ) return;
            $suppress    = $wpdb->suppress_errors( true );
            $saved_error = $wpdb->last_error;
            foreach ( $restore as $sql ) {
                $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- each entry was built with $wpdb->prepare() above.
            }
            $wpdb->last_error = $saved_error;
            $wpdb->suppress_errors( $suppress );
        };
    }

    /**
     * True for errors that mean "this attempt was cut short, try again later with less work" -
     * a lock wait or deadlock against live traffic, or the server's own statement-time limit set
     * by bounded() - rather than a genuine fault (missing table, disk full, permissions) that
     * repeating will not fix.
     */
    public static function is_transient( string $error ): bool {
        if ( '' === $error ) return false;
        return (bool) preg_match( '/lock wait timeout|deadlock found|maximum statement execution time|max_statement_time|query execution was interrupted|server has gone away|lost connection to (mysql|mariadb)? ?server/i', $error );
    }

    private static function is_mariadb(): bool {
        global $wpdb;
        $info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
        if ( '' === $info ) $info = (string) $wpdb->get_var( 'SELECT VERSION()' );
        return false !== stripos( $info, 'mariadb' );
    }
}
