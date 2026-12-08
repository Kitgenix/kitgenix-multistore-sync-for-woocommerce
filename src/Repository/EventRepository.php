<?php
namespace Kitgenix\MultiStore\Repository;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
// -- Every query here interpolates only this class's own fixed, developer-controlled table-name
// property (set once in the constructor from $wpdb->prefix, never from user input); every actual
// value is passed through $wpdb->prepare() with %s/%d/%f placeholders. This is a plugin-owned
// custom table with no WordPress core object-cache group; a direct $wpdb call is the only way
// to interact with it.

use Kitgenix\MultiStore\Support\DbSession;
use Kitgenix\MultiStore\Support\Revision;
use Kitgenix\MultiStore\Support\Uuid;

final class EventRepository {
    private string $events;
    private string $deliveries;
    public function __construct() { global $wpdb; $this->events=$wpdb->prefix.'kitgenix_multistore_sync_for_woocommerce_events'; $this->deliveries=$wpdb->prefix.'kitgenix_multistore_sync_for_woocommerce_deliveries'; }

    public function create( string $event_type, string $entity_type, string $network_id, array $payload, ?string $source_uuid = null, ?string $parent = null, ?int $revision = null ): array {
        global $wpdb;
        $event_uuid = Uuid::make();
        $revision ??= Revision::next();
        $wpdb->insert( $this->events, array(
            'event_uuid'=>$event_uuid, 'parent_event_uuid'=>$parent, 'entity_type'=>$entity_type, 'network_id'=>$network_id,
            'event_type'=>$event_type, 'source_store_uuid'=>$source_uuid ?: Uuid::site(), 'revision'=>$revision,
            'payload'=>wp_json_encode($payload, JSON_UNESCAPED_SLASHES), 'status'=>'pending', 'created_at'=>current_time('mysql',true)
        ) );
        return $this->get( $event_uuid ) ?? array();
    }

    public function record_received( array $event ): bool {
        global $wpdb;
        if ( $this->exists( (string) $event['event_uuid'] ) ) { return false; }
        $ok = $wpdb->insert( $this->events, array(
            'event_uuid'=>sanitize_text_field($event['event_uuid']), 'parent_event_uuid'=>sanitize_text_field($event['parent_event_uuid'] ?? '' ) ?: null,
            'entity_type'=>sanitize_key($event['entity_type']), 'network_id'=>sanitize_text_field($event['network_id']), 'event_type'=>sanitize_key($event['event_type']),
            'source_store_uuid'=>sanitize_text_field($event['source_store_uuid']), 'revision'=>(int)($event['revision']??0),
            'payload'=>wp_json_encode($event['payload']??array(), JSON_UNESCAPED_SLASHES), 'status'=>'received', 'created_at'=>current_time('mysql',true)
        ) );
        return false !== $ok;
    }

    public function exists( string $uuid ): bool { global $wpdb; return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->events} WHERE event_uuid=%s LIMIT 1",$uuid)); }
    /**
     * Batch-fetches entity_type/network_id/event_type for a set of event UUIDs - the
     * deliveries table itself carries neither, so the admin Sync Centre's deliveries
     * list uses this to resolve each row back to the product/variation/coupon it
     * belongs to without a query per row.
     *
     * @return array<string,array{entity_type:string,network_id:string,event_type:string}>
     */
    public function get_many( array $uuids ): array {
        global $wpdb;
        $uuids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $uuids ) ) ) );
        if ( ! $uuids ) return array();
        $in = implode( ',', array_fill( 0, count( $uuids ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a run-time-built string of %s placeholders (one per $uuids entry), matching the array passed as prepare()'s replacement values; the sniff cannot statically count a dynamic placeholder list.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT event_uuid, entity_type, network_id, event_type FROM {$this->events} WHERE event_uuid IN ({$in})", $uuids ), ARRAY_A ) ?: array();
        $out = array();
        foreach ( $rows as $row ) { $out[ (string) $row['event_uuid'] ] = $row; }
        return $out;
    }
    public function get( string $uuid ): ?array { global $wpdb; $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->events} WHERE event_uuid=%s LIMIT 1",$uuid),ARRAY_A); if($r){$r['payload']=json_decode((string)$r['payload'],true)?:array();} return $r?:null; }
    // A completed event's payload is never read again (only pending/retrying/paused/failed deliveries
    // re-send it, and the receiving side only checks status for idempotency), so it is emptied on
    // completion rather than keeping a full product snapshot per save for the whole retention window.
    public function mark_event( string $uuid, string $status ): void { global $wpdb; $d=array('status'=>$status); if('completed'===$status){$d['completed_at']=current_time('mysql',true);$d['payload']='{}';} $wpdb->update($this->events,$d,array('event_uuid'=>$uuid)); }

    /**
     * Deletes finished (completed/failed) events older than $hours together with their delivery rows,
     * then empties any completed payloads left over from before mark_event() did so. Works in small
     * batches so a very large table never holds a long lock.
     *
     * Returns a structured result instead of a bare bool: exact counts of what was actually deleted/
     * compacted, 'more' when the time budget ran out with eligible work remaining (so the caller can
     * schedule a continuation), and 'error' when a query itself failed - which must NOT be treated the
     * same as "nothing left to prune", or a genuine database error (lock timeout, disk full, a killed
     * connection) would silently look like a successful, finished pass.
     *
     * Time is enforced in two layers, because PHP cannot interrupt a query that is blocked
     * inside the database server - a PHP-side deadline only takes effect once a query returns:
     *  - Server side, DbSession::bounded() caps each statement and each row-lock wait for this
     *    connection, so a single blocked query fails fast instead of hanging the worker.
     *  - PHP side, a checkpoint runs *before* each batch, not only after it: a batch is only
     *    started if the remaining budget covers the slowest batch seen so far, and the batch size
     *    adapts to how long batches actually take on this server.
     * A lock wait / deadlock / statement-time-limit failure is reported as 'transient_error' with
     * 'more' set and a smaller suggested 'batch' (retry later with less work); anything else is a
     * real failure in 'error'.
     *
     * Options (all optional): 'batch' - starting batch size (from a previous pass's result);
     * 'compact_after_id' - payload-compaction cursor (from a previous pass's result);
     * 'checkpoint' - callable(array $progress): bool, called after every batch (e.g. to heartbeat
     * a job lock); returning false stops the pass early with 'more' set.
     *
     * @param array{batch?:int,compact_after_id?:int,checkpoint?:callable} $options
     * @return array{events_deleted:int,deliveries_deleted:int,payloads_compacted:int,more:bool,error:string,transient_error:string,batch:int,compact_after_id:int}
     */
    public function prune( int $hours, int $time_limit = 20, array $options = array() ): array {
        global $wpdb;
        $time_limit = max( 1, $time_limit );
        $deadline   = microtime( true ) + $time_limit;
        $batch      = max( self::PRUNE_MIN_BATCH, min( self::PRUNE_MAX_BATCH, (int) ( $options['batch'] ?? 500 ) ) );
        $cursor     = max( 0, (int) ( $options['compact_after_id'] ?? 0 ) );
        $checkpoint = isset( $options['checkpoint'] ) && is_callable( $options['checkpoint'] ) ? $options['checkpoint'] : null;
        $cutoff     = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS * max( 1, $hours ) );
        $result     = array( 'events_deleted' => 0, 'deliveries_deleted' => 0, 'payloads_compacted' => 0, 'more' => false, 'error' => '', 'transient_error' => '', 'batch' => $batch, 'compact_after_id' => $cursor );
        $slowest    = 0.0;
        $restore    = DbSession::bounded( min( $time_limit, 60 ), 10 );
        try {
            // Phase 1: delete finished events (and their delivery rows) past retention.
            while ( true ) {
                if ( ! $this->prune_has_budget( $deadline, $slowest ) ) { $result['more'] = true; return $result; }
                $started = microtime( true );
                $size    = $batch;
                $uuids   = $this->checked_col( $wpdb->prepare( "SELECT e.event_uuid FROM {$this->events} e WHERE e.created_at < %s AND e.status IN ('completed','failed') AND NOT EXISTS (SELECT 1 FROM {$this->deliveries} d WHERE d.event_uuid=e.event_uuid AND d.status NOT IN ('completed','failed')) LIMIT %d", $cutoff, $size ) );
                if ( is_string( $uuids ) ) return $this->prune_failed( $result, $uuids, 'selecting events to prune' );
                if ( ! $uuids ) break;
                $in = implode( ',', array_fill( 0, count( $uuids ), '%s' ) );
                // Deliveries first: if the events DELETE then fails, those events are simply still
                // eligible (no open deliveries) on the next pass - nothing is orphaned either way.
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a run-time-built string of %s placeholders (one per $uuids entry), matching the array passed as prepare()'s replacement values; the sniff cannot statically count a dynamic placeholder list.
                $deleted_deliveries = $this->checked_query( $wpdb->prepare( "DELETE FROM {$this->deliveries} WHERE event_uuid IN ({$in})", $uuids ) );
                if ( is_string( $deleted_deliveries ) ) return $this->prune_failed( $result, $deleted_deliveries, 'deleting deliveries' );
                $result['deliveries_deleted'] += $deleted_deliveries;
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- see note above.
                $deleted_events = $this->checked_query( $wpdb->prepare( "DELETE FROM {$this->events} WHERE event_uuid IN ({$in})", $uuids ) );
                if ( is_string( $deleted_events ) ) return $this->prune_failed( $result, $deleted_events, 'deleting events' );
                $result['events_deleted'] += $deleted_events;

                $elapsed = microtime( true ) - $started;
                $slowest = max( $slowest, $elapsed );
                $batch   = $result['batch'] = $this->tune_prune_batch( $batch, $elapsed, $time_limit );
                if ( $checkpoint && false === $checkpoint( $result ) ) { $result['more'] = true; return $result; }
                if ( count( $uuids ) < $size ) break;
            }
            // Phase 2: empty payloads left on completed events from before mark_event() did so.
            // Walks the primary key with a cursor (persisted between passes) and updates by id, so
            // each statement is a bounded SELECT plus a primary-key UPDATE rather than a repeated
            // UPDATE ... LIMIT that re-scans the whole table every batch.
            while ( true ) {
                if ( ! $this->prune_has_budget( $deadline, $slowest ) ) { $result['more'] = true; return $result; }
                $started = microtime( true );
                $size    = $batch;
                $ids     = $this->checked_col( $wpdb->prepare( "SELECT id FROM {$this->events} WHERE id > %d AND status='completed' AND payload<>'{}' ORDER BY id ASC LIMIT %d", $cursor, $size ) );
                if ( is_string( $ids ) ) return $this->prune_failed( $result, $ids, 'selecting payloads to compact' );
                if ( ! $ids ) break;
                $ids = array_map( 'intval', $ids );
                $in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic %d placeholder list, one per $ids entry.
                $updated = $this->checked_query( $wpdb->prepare( "UPDATE {$this->events} SET payload='{}' WHERE status='completed' AND id IN ({$in})", $ids ) );
                if ( is_string( $updated ) ) return $this->prune_failed( $result, $updated, 'compacting payloads' );
                $result['payloads_compacted'] += $updated;
                $cursor = $result['compact_after_id'] = max( $ids );

                $elapsed = microtime( true ) - $started;
                $slowest = max( $slowest, $elapsed );
                $batch   = $result['batch'] = $this->tune_prune_batch( $batch, $elapsed, $time_limit );
                if ( $checkpoint && false === $checkpoint( $result ) ) { $result['more'] = true; return $result; }
                if ( count( $ids ) < $size ) break;
            }
            $result['compact_after_id'] = 0;
            return $result;
        } finally {
            $restore();
        }
    }

    private const PRUNE_MIN_BATCH = 50;
    private const PRUNE_MAX_BATCH = 2000;

    /** Start another batch only if what's left of the budget covers the slowest batch so far (with margin). The first batch always runs, so every pass makes progress. */
    private function prune_has_budget( float $deadline, float $slowest ): bool {
        $remaining = $deadline - microtime( true );
        return $remaining > 0 && ( 0.0 === $slowest || $remaining >= $slowest * 1.5 );
    }

    /** Shrinks the batch when one took a large share of the budget, grows it when batches are cheap. */
    private function tune_prune_batch( int $batch, float $elapsed, int $time_limit ): int {
        if ( $elapsed > $time_limit * 0.25 ) $batch = intdiv( $batch, 2 );
        elseif ( $elapsed < $time_limit * 0.05 ) $batch = (int) ( $batch * 1.5 );
        return max( self::PRUNE_MIN_BATCH, min( self::PRUNE_MAX_BATCH, $batch ) );
    }

    /** Classifies a failed prune query: transient (retry with a smaller batch) vs a real error. */
    private function prune_failed( array $result, string $error, string $context ): array {
        $message = sprintf( 'Database error %s: %s', $context, $error );
        if ( DbSession::is_transient( $error ) ) {
            $result['transient_error'] = $message;
            $result['more']            = true;
            $result['batch']           = max( self::PRUNE_MIN_BATCH, intdiv( (int) $result['batch'], 2 ) );
        } else {
            $result['error'] = $message;
        }
        return $result;
    }

    /**
     * get_col() never returns false: on a failed query it returns an empty array, which is
     * indistinguishable from "no rows". The only reliable failure signal is $wpdb->last_error,
     * which wpdb does not clear between queries, so it is reset first and checked after.
     *
     * @return array<int,string>|string Rows, or the error message.
     */
    private function checked_col( string $sql ): array|string {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built with $wpdb->prepare() by the caller.
        if ( '' !== (string) $wpdb->last_error ) return (string) $wpdb->last_error;
        return is_array( $rows ) ? $rows : array();
    }

    /** @return int|string Affected rows, or the error message. */
    private function checked_query( string $sql ): int|string {
        global $wpdb;
        $wpdb->last_error = '';
        $affected = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built with $wpdb->prepare() by the caller.
        if ( false === $affected || '' !== (string) $wpdb->last_error ) return (string) $wpdb->last_error ?: 'Unknown database error.';
        return (int) $affected;
    }

    /**
     * How many finished events are currently eligible to be pruned under the given retention
     * window - an exact COUNT query, not an estimate, so the admin screen can show a real number
     * instead of leaning on InnoDB's own (sometimes significantly off) row-count estimate.
     */
    public function eligible_prune_count( int $hours ): int {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS * max( 1, $hours ) );
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->events} e WHERE e.created_at < %s AND e.status IN ('completed','failed') AND NOT EXISTS (SELECT 1 FROM {$this->deliveries} d WHERE d.event_uuid=e.event_uuid AND d.status NOT IN ('completed','failed'))", $cutoff ) );
    }

    /** @return array<string,int> Event count per status (pending/received/completed/failed/...). */
    public function event_status_counts(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT status, COUNT(*) c FROM {$this->events} GROUP BY status", ARRAY_A ) ?: array();
        $out = array();
        foreach ( $rows as $row ) { $out[ (string) $row['status'] ] = (int) $row['c']; }
        return $out;
    }

    /** Non-terminal (not completed/failed) delivery event UUIDs targeting a given store. */
    public function non_terminal_delivery_events_for_store( string $store_uuid ): array {
        global $wpdb;
        return $wpdb->get_col( $wpdb->prepare( "SELECT event_uuid FROM {$this->deliveries} WHERE store_uuid=%s AND status NOT IN ('completed','failed')", $store_uuid ) ) ?: array();
    }

    /**
     * Deliveries worth an administrator's attention because they cannot plausibly still succeed on
     * their own: targeting a store that no longer exists at all (covers anything left over from
     * before a store was disconnected through a path that resolves its deliveries, or a store
     * removed by some other means), or sitting in a non-terminal status without having been
     * touched for a week or more. This does not delete or change anything by itself.
     *
     * @return array<int,array<string,mixed>>
     */
    public function stuck_deliveries( int $limit = 50 ): array {
        global $wpdb;
        $stores_table = $wpdb->prefix . 'kitgenix_multistore_sync_for_woocommerce_stores';
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $stores_table is this class's own fixed, developer-controlled table-name string built from $wpdb->prefix, never user input.
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT d.*, e.event_type, e.entity_type, e.network_id, e.created_at AS event_created_at
             FROM {$this->deliveries} d
             LEFT JOIN {$stores_table} s ON s.uuid = d.store_uuid
             LEFT JOIN {$this->events} e ON e.event_uuid = d.event_uuid
             WHERE d.status NOT IN ('completed','failed') AND ( s.uuid IS NULL OR d.updated_at < %s )
             ORDER BY d.updated_at ASC LIMIT %d",
            $cutoff, $limit
        ), ARRAY_A ) ?: array();
    }

    /**
     * Rebuilds both tables so InnoDB returns the space freed by prune() to the filesystem.
     * Interprets MySQL's own per-table result (Msg_type/Msg_text) rather than assuming success
     * merely because the query didn't throw - a genuine failure (insufficient privileges, a lock
     * wait timeout, the disk filling up) surfaces in that result, not as a thrown error, so it must
     * be read and reported rather than treated as "optimised" just because nothing exploded.
     *
     * @return array{ok:bool,error:string,details:array<int,array{table:string,status:string,message:string}>}
     */
    public function optimize(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "OPTIMIZE TABLE {$this->events}, {$this->deliveries}", ARRAY_A );
        if ( false === $rows ) {
            return array( 'ok' => false, 'error' => (string) $wpdb->last_error ?: 'OPTIMIZE TABLE failed.', 'details' => array() );
        }
        $details = array();
        $ok = true;
        foreach ( (array) $rows as $row ) {
            $status = (string) ( $row['Msg_type'] ?? '' );
            $details[] = array( 'table' => (string) ( $row['Table'] ?? '' ), 'status' => $status, 'message' => (string) ( $row['Msg_text'] ?? '' ) );
            if ( 'error' === strtolower( $status ) ) $ok = false;
        }
        return array( 'ok' => $ok, 'error' => $ok ? '' : 'One or more tables reported an error - see details.', 'details' => $details );
    }

    public function add_delivery( string $event_uuid, string $store_uuid ): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare("INSERT INTO {$this->deliveries} (event_uuid,store_uuid,status,attempts,updated_at) VALUES (%s,%s,'pending',0,%s) ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)",$event_uuid,$store_uuid,current_time('mysql',true)));
    }
    public function delivery( string $event_uuid, string $store_uuid ): ?array { global $wpdb; $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->deliveries} WHERE event_uuid=%s AND store_uuid=%s LIMIT 1",$event_uuid,$store_uuid),ARRAY_A); return $r?:null; }
    /**
     * Atomically claims a delivery for processing: the conditional UPDATE itself is the lock, so
     * two concurrent workers racing for the same delivery (an Action Scheduler retry firing at the
     * same moment a stale WP-Cron fallback also fires, say) cannot both win it and send the same
     * delivery twice. Returns false - without changing anything - if the row doesn't exist, is
     * already being processed, or has already reached a terminal state.
     */
    public function claim_for_processing( string $event_uuid, string $store_uuid ): bool {
        global $wpdb;
        $row = $this->delivery( $event_uuid, $store_uuid );
        if ( ! $row ) return false;
        $attempts = (int) ( $row['attempts'] ?? 0 ) + 1;
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->deliveries} SET status='processing', attempts=%d, updated_at=%s WHERE event_uuid=%s AND store_uuid=%s AND status NOT IN ('processing','completed','failed')",
            $attempts, current_time( 'mysql', true ), $event_uuid, $store_uuid
        ) );
        return 1 === (int) $updated;
    }
    public function mark_delivery( string $event_uuid, string $store_uuid, string $status, string $error = '', ?int $next_timestamp = null ): void {
        global $wpdb; $row=$this->delivery($event_uuid,$store_uuid); $attempts=(int)($row['attempts']??0); if('processing'===$status){$attempts++;}
        $wpdb->update($this->deliveries,array('status'=>$status,'attempts'=>$attempts,'last_error'=>$error,'next_attempt'=>$next_timestamp?gmdate('Y-m-d H:i:s',$next_timestamp):null,'updated_at'=>current_time('mysql',true)),array('event_uuid'=>$event_uuid,'store_uuid'=>$store_uuid));
    }
    public function reset_delivery( string $event_uuid, string $store_uuid ): void { global $wpdb; $wpdb->update($this->deliveries,array('status'=>'pending','attempts'=>0,'last_error'=>'','next_attempt'=>null,'updated_at'=>current_time('mysql',true)),array('event_uuid'=>sanitize_text_field($event_uuid),'store_uuid'=>sanitize_text_field($store_uuid))); $wpdb->update($this->events,array('status'=>'pending','completed_at'=>null),array('event_uuid'=>sanitize_text_field($event_uuid))); }
    public function recent( int $limit = 50, int $offset = 0 ): array { global $wpdb; return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->events} ORDER BY id DESC LIMIT %d OFFSET %d",$limit,$offset),ARRAY_A)?:array(); }
    public function recent_deliveries( int $limit=100, int $offset=0 ): array { global $wpdb; return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->deliveries} ORDER BY id DESC LIMIT %d OFFSET %d",$limit,$offset),ARRAY_A)?:array(); }
    public function count_events(): int { global $wpdb; return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->events}" ); }
    public function count_deliveries(): int { global $wpdb; return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->deliveries}" ); }
    public function paused_for_store( string $store_uuid, int $limit = 5000 ): array { global $wpdb; $limit=max(1,min(10000,$limit)); return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->deliveries} WHERE store_uuid=%s AND status='paused' ORDER BY id ASC LIMIT %d",sanitize_text_field($store_uuid),$limit),ARRAY_A)?:array(); }
    public function counts(): array { global $wpdb; $rows=$wpdb->get_results("SELECT status,COUNT(*) c FROM {$this->deliveries} GROUP BY status",ARRAY_A)?:array(); $out=array(); foreach($rows as $r){$out[$r['status']]=(int)$r['c'];} return $out; }
}
