<?php
namespace Kitgenix\MultiStore\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// -- The lock must be decided by a single atomic statement in the database itself. Going through
// get_option()/update_option() would read a possibly stale object-cache copy and turn the lock
// back into a non-atomic check-then-set, which is exactly what this class exists to avoid.

/**
 * A single-worker lease lock stored as one row in the options table.
 *
 * Acquiring is one atomic statement - an INSERT IGNORE against the unique option_name key, or a
 * conditional UPDATE that only succeeds when the current lease has already expired - so two
 * workers (a manual click, the hourly schedule, an Action Scheduler continuation and a WP-Cron
 * fallback, say) can never both believe they own the job.
 *
 * A lease rather than a MySQL GET_LOCK(): GET_LOCK is tied to one connection and is not reliably
 * shared across nodes on Galera/ProxySQL-style clustered databases that many managed hosts use,
 * whereas a row in the options table is. The lease expiry is what recovers the lock if the PHP
 * process holding it is killed without reaching release(); refresh() extends it at every
 * checkpoint while a worker is genuinely making progress.
 */
final class JobLock {
    private const PREFIX = 'kitgenix_multistore_sync_for_woocommerce_lock_';

    private string $option;

    public function __construct( string $name ) {
        $this->option = self::PREFIX . sanitize_key( $name );
    }

    /** @return string|null The owner token on success, null if another live worker holds the lock. */
    public function acquire( int $ttl ): ?string {
        global $wpdb;
        $token = wp_generate_password( 20, false, false );
        $value = $token . '|' . ( time() + max( 1, $ttl ) );

        $inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $this->option, $value ) );
        if ( 1 === (int) $inserted ) return $token;

        // Take over only a lease that has already expired - the previous holder died or hung.
        $taken = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', -1) AS UNSIGNED) < %d",
            $value, $this->option, time()
        ) );
        return 1 === (int) $taken ? $token : null;
    }

    /** Extends the lease. Returns false if this worker no longer holds it (it expired and was taken over). */
    public function refresh( string $token, int $ttl ): bool {
        global $wpdb;
        $value   = $token . '|' . ( time() + max( 1, $ttl ) );
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s",
            $value, $this->option, $wpdb->esc_like( $token . '|' ) . '%'
        ) );
        if ( 1 === (int) $updated ) return true;
        // 0 affected rows also happens when the new value equals the old one (same second) - check ownership directly.
        return $token === ( $this->holder()['token'] ?? null );
    }

    public function release( string $token ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $this->option, $wpdb->esc_like( $token . '|' ) . '%' ) );
    }

    /** Emergency release regardless of owner - only for an explicit administrator reset. */
    public function force_release(): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $this->option ) );
    }

    /** @return array{token:string,expires:int}|null The current unexpired lease, if any. */
    public function holder(): ?array {
        global $wpdb;
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->option ) );
        if ( ! is_string( $value ) || ! str_contains( $value, '|' ) ) return null;
        [ $token, $expires ] = explode( '|', $value, 2 );
        if ( (int) $expires < time() ) return null;
        return array( 'token' => $token, 'expires' => (int) $expires );
    }

    public function is_held(): bool { return null !== $this->holder(); }
}
