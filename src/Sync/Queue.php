<?php
namespace Kitgenix\MultiStore\Sync;

use Kitgenix\MultiStore\Http\Client;
use Kitgenix\MultiStore\Pricing\PriceCalculator;
use Kitgenix\MultiStore\Repository\EventRepository;
use Kitgenix\MultiStore\Repository\ConflictRepository;
use Kitgenix\MultiStore\Repository\MappingRepository;
use Kitgenix\MultiStore\Repository\StoreRepository;
use Kitgenix\MultiStore\Support\ErrorCatalog;
use Kitgenix\MultiStore\Support\JobLock;
use Kitgenix\MultiStore\Support\Logger;
use Kitgenix\MultiStore\Support\Settings;

final class Queue {
    private const GROUP='kitgenix-multistore-sync-for-woocommerce';
    public function __construct(private EventRepository $events,private ConflictRepository $conflicts,private StoreRepository $stores,private Client $client,private MappingRepository $mappings,private Logger $logger,private Settings $settings,private StorePolicy $policy){}
    public function hooks():void{
        add_action('kitgenix_multistore_sync_for_woocommerce_process_delivery',array($this,'process'),10,2);
        add_action('kitgenix_multistore_sync_for_woocommerce_health_check',array($this,'health_check'));
        add_action('kitgenix_multistore_sync_for_woocommerce_fallback_health_check',array($this,'health_check'));add_action('kitgenix_multistore_sync_for_woocommerce_cleanup',array($this,'cleanup'));add_action('kitgenix_multistore_sync_for_woocommerce_fallback_cleanup',array($this,'cleanup'));add_action('kitgenix_multistore_sync_for_woocommerce_prune_events',array($this,'prune_events'));add_action(self::MAINTENANCE_HOOK,array($this,'run_maintenance_step'));add_filter('cron_schedules',array($this,'cron_schedules'));
        add_action('init',array($this,'ensure_schedules'),30);
    }
    public function ensure_schedules():void{
        if(function_exists('as_has_scheduled_action')&&function_exists('as_schedule_recurring_action')){
            if(!as_has_scheduled_action('kitgenix_multistore_sync_for_woocommerce_health_check',array(),self::GROUP)){as_schedule_recurring_action(time()+300,300,'kitgenix_multistore_sync_for_woocommerce_health_check',array(),self::GROUP,true);}
            // Hourly, not daily: log/event retention can now be set as low as a few hours
            // (see Settings::log_retention_hours()), so cleanup needs to run often enough
            // that a short retention window is actually honoured rather than letting the
            // tables grow for up to a day between passes.
            if(!as_has_scheduled_action('kitgenix_multistore_sync_for_woocommerce_cleanup',array(),self::GROUP)){as_schedule_recurring_action(time()+HOUR_IN_SECONDS,HOUR_IN_SECONDS,'kitgenix_multistore_sync_for_woocommerce_cleanup',array(),self::GROUP,true);}
        }else{if(!wp_next_scheduled('kitgenix_multistore_sync_for_woocommerce_fallback_health_check'))wp_schedule_event(time()+300,'kitgenix_multistore_sync_for_woocommerce_five_minutes','kitgenix_multistore_sync_for_woocommerce_fallback_health_check');if(!wp_next_scheduled('kitgenix_multistore_sync_for_woocommerce_fallback_cleanup'))wp_schedule_event(time()+HOUR_IN_SECONDS,'hourly','kitgenix_multistore_sync_for_woocommerce_fallback_cleanup');}
    }
    public function enqueue(string $event_uuid,string $store_uuid,int $delay=0):void{
        $this->events->add_delivery($event_uuid,$store_uuid);$ts=time()+max(0,$delay);
        $hook='kitgenix_multistore_sync_for_woocommerce_process_delivery';$args=array($event_uuid,$store_uuid);
        // unique=true (Action Scheduler) / wp_next_scheduled() guard (cron fallback): a retry or a
        // near-simultaneous second dispatch for the same event+store must not queue a second job.
        if(function_exists('as_schedule_single_action')){as_schedule_single_action($ts,$hook,$args,self::GROUP,true);}
        elseif(!wp_next_scheduled($hook,$args)){wp_schedule_single_event($ts,$hook,$args);}
    }
    public function retry(string $event_uuid,string $store_uuid):void{$this->events->reset_delivery($event_uuid,$store_uuid);$this->enqueue($event_uuid,$store_uuid,0);}
    public function resume_store(string $store_uuid):int{$rows=$this->events->paused_for_store($store_uuid);$count=0;foreach($rows as$row){$event=(string)($row['event_uuid']??'');if(!$event)continue;$this->events->reset_delivery($event,$store_uuid);$this->enqueue($event,$store_uuid,0);$count++;}return$count;}
    public function process(string $event_uuid,string $store_uuid):void{
        $event=$this->events->get($event_uuid);
        if(!$event)return;
        $store=$this->stores->get($store_uuid);
        if(!$store){
            // The store row is gone (disconnected) but a delivery for it was still
            // pending/retrying - normally resolve_deliveries_for_deleted_store() already
            // closes these out the moment a store is disconnected, so reaching this is
            // itself a sign something else deleted the store without going through that
            // path. Either way, silently returning here (the old behaviour) left the
            // delivery - and its parent event, and that event's full payload - stuck
            // forever: nothing ever marks it terminal, so it can never be pruned. Fail it
            // explicitly instead, the same way an unrecoverable delivery always does.
            $this->events->mark_delivery($event_uuid,$store_uuid,'failed','Store no longer exists (disconnected).');
            $this->maybe_complete_event($event_uuid);
            return;
        }
        if('disabled'===(string)($store['status']??'')){ $this->events->mark_delivery($event_uuid,$store_uuid,'paused','Store is paused.'); return; }
        // The conditional claim is the lock: if another worker (a retry firing at the same moment
        // as a stale WP-Cron fallback, say) already claimed this exact delivery, or it has already
        // reached a terminal/cancelled state, this returns false and nothing is sent - the same
        // delivery can never be dispatched to the destination store twice concurrently.
        if(!$this->events->claim_for_processing($event_uuid,$store_uuid))return;
        $payload=$event['payload'];
        if(in_array((string)$event['event_type'],array('review_upsert','review_delete'),true)){
            $policy=$this->settings->policy($store_uuid);
            if('yes'!==(string)($policy['fields']['reviews']['update']??'yes')){
                $this->events->mark_delivery($event_uuid,$store_uuid,'completed','Skipped by store review policy.');
                $this->maybe_complete_event($event_uuid);
                return;
            }
        }
        if('product_upsert'===$event['event_type']){
            $all_overrides=(array)($payload['store_overrides']??array());
            $all_rules=(array)($payload['store_pricing_rules']??array());
            $override=isset($all_overrides[$store_uuid])&&is_array($all_overrides[$store_uuid])?$all_overrides[$store_uuid]:array();
            $rule=isset($all_rules[$store_uuid])&&is_array($all_rules[$store_uuid])?$all_rules[$store_uuid]:array();
            $payload=PriceCalculator::apply_for_store($payload,$rule,$override,$store_uuid);
            $payload=$this->policy->prepare($payload,$store_uuid,(string)$event['network_id'],(string)$event['entity_type']);
            if(!empty($payload['_pricing']['rule_enabled'])){
                $this->logger->info('Store pricing rule applied to product delivery.',array(
                    'event'=>$event_uuid,
                    'store'=>$store_uuid,
                    'percentage'=>$payload['_pricing']['percentage'],
                    'source_regular_price'=>$payload['_pricing']['source_regular_price'],
                    'final_regular_price'=>$payload['_pricing']['final_regular_price'],
                ));
            }
        }
        $packet=array('event_uuid'=>$event['event_uuid'],'parent_event_uuid'=>$event['parent_event_uuid'],'entity_type'=>$event['entity_type'],'network_id'=>$event['network_id'],'event_type'=>$event['event_type'],'source_store_uuid'=>$event['source_store_uuid'],'revision'=>(int)$event['revision'],'payload'=>$payload);
        $response=$this->client->request($store_uuid,'POST','/events',$packet);
        if(is_wp_error($response)){
            $row=$this->events->delivery($event_uuid,$store_uuid);$attempts=(int)($row['attempts']??1);$max=(int)$this->settings->get('max_retries',8);
            if($attempts>=$max){
                $error_code=$response->get_error_code();
                // Retries are exhausted either way, but a still-recoverable code (network
                // blip, remote conflict) shouldn't read the same as a genuine rejection –
                // see ErrorCatalog::is_recoverable() and NetworkDoctor's queue health check.
                $recoverable=ErrorCatalog::is_recoverable($error_code);
                // Carries name/sku/code identifying fields from the outbound payload, not
                // just event_type/attempts, so this conflict is identifiable in the admin
                // Sync Centre the same way a receiving-side failure now is.
                $conflict_context=array('event_type'=>$event['event_type'],'attempts'=>$attempts,'name'=>$payload['name']??null,'sku'=>$payload['sku']??null,'code'=>$payload['code']??null,'author'=>$payload['author']??null);
                $this->events->mark_delivery($event_uuid,$store_uuid,'failed',$response->get_error_message());$this->conflicts->record($event_uuid,(string)$event['entity_type'],(string)$event['network_id'],$store_uuid,$error_code,$response->get_error_message(),$conflict_context);$this->logger->log($recoverable?'warning':'error','Network delivery failed permanently.',array('event'=>$event_uuid,'store'=>$store_uuid,'code'=>$error_code,'error'=>$response->get_error_message()));$this->maybe_complete_event($event_uuid);return;
            }
            $delay=min(3600,60*(2**max(0,$attempts-1)));$this->events->mark_delivery($event_uuid,$store_uuid,'retrying',$response->get_error_message(),time()+$delay);$this->enqueue($event_uuid,$store_uuid,$delay);return;
        }
        if(!empty($response['local_id'])){$this->mappings->upsert($event['network_id'],$event['entity_type'],$store_uuid,(int)$response['local_id'],(string)($response['object_key']??''),(int)$event['revision']);}
        $this->events->mark_delivery($event_uuid,$store_uuid,'completed');$this->conflicts->resolve_for_event($event_uuid,$store_uuid);
        $this->maybe_complete_event($event_uuid);
    }
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed, developer-controlled table name built from $wpdb->prefix, not user input; this is a plugin-owned custom table with no WordPress core object-cache group, so a direct $wpdb call is the only way to interact with it.
    private function maybe_complete_event(string $event_uuid):void{global$wpdb;$table=$wpdb->prefix.'kitgenix_multistore_sync_for_woocommerce_deliveries';$open=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE event_uuid=%s AND status NOT IN ('completed','failed')",$event_uuid));if(0!==$open)return;$failed=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE event_uuid=%s AND status='failed'",$event_uuid));$this->events->mark_event($event_uuid,$failed?'failed':'completed');}
    // phpcs:enable
    public function cron_schedules(array$schedules):array{$schedules['kitgenix_multistore_sync_for_woocommerce_five_minutes']=array('interval'=>300,'display'=>'Every five minutes (Kitgenix MultiStore)');return$schedules;}

    /* ─────────────────────────────────────────────────────────────────────
     * Maintenance: log/event retention and (optional) table optimisation.
     *
     * A single resumable job, driven by state persisted in one wp_option (no
     * schema change needed), that an admin starts once - whether by the hourly
     * schedule or the "Prune & optimize now" button - and which then runs to
     * completion across as many bounded background passes as it needs:
     *   pruning_logs -> pruning_events -> (optimizing, only if requested) -> completed
     * Each phase does one bounded batch (a few seconds) and either moves to the
     * next phase or reschedules itself; it never runs an unbounded operation
     * (an OPTIMIZE TABLE on a multi-gigabyte table can take minutes) inside a
     * request a CDN/WAF is holding open, which is what caused Cloudflare to
     * return a 524 before "Prune & optimize now" could finish.
     *
     * Reliability guarantees:
     *  - Single worker: every pass runs under a JobLock lease, acquired by one
     *    atomic statement. Starting a job and advancing it are both decided
     *    while holding it, so a click, the hourly schedule, an Action Scheduler
     *    continuation and a WP-Cron fallback can never run passes concurrently.
     *  - Bounded passes: queries carry server-side statement/lock-wait limits
     *    (DbSession) and the prune loop checks its budget before each batch and
     *    heartbeats the lock and progress after each one.
     *  - Verified continuations: scheduling the next pass is checked and its
     *    action ID, scheduler and due time recorded; failing to schedule fails
     *    the job immediately. A continuation that is overdue is diagnosed
     *    (missing, failed, or never picked up by the queue runner) and either
     *    re-queued or reported with that specific cause, well before the
     *    generic no-progress watchdog.
     *  - Transient database errors (lock waits, deadlocks, statement-time
     *    limits) retry with a smaller batch and backoff instead of failing.
     * ───────────────────────────────────────────────────────────────────── */
    private const MAINTENANCE_OPTION='kitgenix_multistore_sync_for_woocommerce_maintenance_state';
    private const MAINTENANCE_HOOK='kitgenix_multistore_sync_for_woocommerce_maintenance_run';
    private const MAINTENANCE_ACTIVE_STATUSES=array('pruning_logs','pruning_events','optimizing');
    // How long a job can go without a progress update before it's treated as abandoned rather
    // than "still running". A single OPTIMIZE TABLE on a large table is one unbounded, un-chunkable
    // statement - if the PHP process running it is killed by a host/webserver execution limit
    // mid-query, nothing else ever runs to mark the job failed, and it would otherwise sit
    // reporting "running" forever while also potentially starving the same tables every live
    // delivery needs, which is exactly what happened in production: pruning_events finished,
    // optimize started, and the single OPTIMIZE TABLE call never returned.
    private const MAINTENANCE_STALE_AFTER_MINUTES=30;
    // Lock lease lengths. A pruning pass is bounded to well under a minute and refreshes its lease
    // after every batch, so 5 minutes only matters if the worker dies. OPTIMIZE TABLE cannot
    // heartbeat mid-statement, so it holds a lease just past the stale watchdog.
    private const MAINTENANCE_LOCK_TTL_STEP=300;
    private const MAINTENANCE_LOCK_TTL_OPTIMIZE=2100;
    private const MAINTENANCE_PASS_SECONDS=20;
    // A continuation this far past its due time is diagnosed; one never picked up for the longer
    // window is reported failed with that specific cause rather than waiting on the 30-minute watchdog.
    private const MAINTENANCE_OVERDUE_GRACE=300;
    private const MAINTENANCE_OVERDUE_FAIL=900;
    private const MAINTENANCE_MAX_REQUEUES=3;
    private const MAINTENANCE_MAX_TRANSIENT=6;

    private function maintenance_defaults():array{
        return array('status'=>'idle','started_at'=>'','updated_at'=>'','logs_deleted'=>0,'events_deleted'=>0,'deliveries_deleted'=>0,'payloads_compacted'=>0,'optimize_requested'=>false,'optimize_result'=>null,'last_completed_at'=>'','error'=>'',
            // Progress / resumption.
            'steps'=>0,'batch'=>500,'compact_after_id'=>0,'transient_errors'=>0,'last_transient_error'=>'',
            // Continuation diagnostics.
            'scheduler'=>'','action_id'=>0,'next_run_at'=>'','requeues'=>0,'diagnostic'=>'');
    }
    private function maintenance_lock():JobLock{return new JobLock('maintenance');}
    /** Reads the state straight from the database: a step running in another process may have changed it since this request's object cache was filled. */
    private function read_maintenance_state():array{
        wp_cache_delete(self::MAINTENANCE_OPTION,'options');
        return wp_parse_args((array)get_option(self::MAINTENANCE_OPTION,array()),$this->maintenance_defaults());
    }
    private function is_maintenance_active(array$state):bool{return in_array($state['status'],self::MAINTENANCE_ACTIVE_STATUSES,true);}

    /**
     * Current maintenance job state, for the admin screen and for start_maintenance()'s own
     * re-entrancy guard. While no worker holds the lock, it also checks the job is actually
     * going to continue: an overdue continuation is diagnosed and re-queued or failed with its
     * real cause, and a job with no progress at all for MAINTENANCE_STALE_AFTER_MINUTES is
     * failed - so simply loading the admin screen recovers it; no separate cron tick is relied
     * on to notice the job never came back.
     */
    public function maintenance_state():array{
        $state=$this->read_maintenance_state();
        if(!$this->is_maintenance_active($state))return$state;
        // A live worker is mid-pass and heartbeating its lease - nothing to diagnose.
        if($this->maintenance_lock()->is_held())return$state;

        $state=$this->check_maintenance_continuation($state);
        if(!$this->is_maintenance_active($state))return$state;

        $reference=$state['updated_at']?:$state['started_at'];
        if($reference&&(time()-strtotime($reference.' UTC'))>self::MAINTENANCE_STALE_AFTER_MINUTES*MINUTE_IN_SECONDS){
            $stale_phase=$state['status'];
            $this->fail_maintenance($state,sprintf('No progress for over %d minutes while %s - the background process likely hit a hosting execution limit and was killed without reporting back (most often during a long OPTIMIZE TABLE on a very large table). If you suspect that database operation may still be running on the server, check your host\'s process list before starting a new maintenance job.',self::MAINTENANCE_STALE_AFTER_MINUTES,str_replace('_',' ',$stale_phase)));
            $this->logger->error('Maintenance job marked failed after no progress for too long.',array('stale_phase'=>$stale_phase,'last_update'=>$reference));
            return $this->read_maintenance_state();
        }
        return $state;
    }

    /**
     * Called only while the job is active and no worker holds the lock. If the recorded
     * continuation is overdue, works out why and acts on it:
     *  - it no longer exists, failed or was cancelled -> re-queue (up to MAINTENANCE_MAX_REQUEUES)
     *  - it exists but the queue runner has not picked it up -> report that specifically, and
     *    fail the job with that cause once it is MAINTENANCE_OVERDUE_FAIL late.
     */
    private function check_maintenance_continuation(array$state):array{
        if(!$state['next_run_at'])return$state;
        $overdue=time()-(int)strtotime($state['next_run_at'].' UTC');
        if($overdue<self::MAINTENANCE_OVERDUE_GRACE)return$state;
        $lock=$this->maintenance_lock();$token=$lock->acquire(60);
        if(null===$token)return$state; // a worker just started - it will reschedule as needed
        try{
            $state=$this->read_maintenance_state();
            if(!$this->is_maintenance_active($state)||!$state['next_run_at'])return$state;
            $diag=$this->describe_maintenance_continuation($state);
            $minutes=(int)floor($overdue/60);
            if('pending'===$diag['state']||'running'===$diag['state']){
                if($overdue>=self::MAINTENANCE_OVERDUE_FAIL){
                    $this->fail_maintenance($state,sprintf('The next maintenance step was due %d minutes ago but never ran. %s',$minutes,$diag['message']));
                    return$this->read_maintenance_state();
                }
                $state['diagnostic']=sprintf('Next step is %d minutes overdue. %s',$minutes,$diag['message']);
                $this->save_maintenance_state($state);
                return$state;
            }
            // missing / failed / cancelled: the continuation itself was lost - queue a new one.
            if($state['requeues']>=self::MAINTENANCE_MAX_REQUEUES){
                $this->fail_maintenance($state,sprintf('The next maintenance step was lost %d times in a row and could not be recovered. %s',$state['requeues']+1,$diag['message']));
                return$this->read_maintenance_state();
            }
            $state['requeues']++;
            $state['diagnostic']=sprintf('%s Re-queued it automatically (attempt %d of %d).',$diag['message'],$state['requeues'],self::MAINTENANCE_MAX_REQUEUES);
            $this->logger->warning('Maintenance continuation was lost; re-queued.',array('phase'=>$state['status'],'diagnostic'=>$diag['message'],'attempt'=>$state['requeues']));
            $this->continue_maintenance($state,5);
            return$this->read_maintenance_state();
        }finally{$lock->release($token);}
    }

    /** @return array{state:string,message:string} state: pending|running|missing|failed */
    private function describe_maintenance_continuation(array$state):array{
        $hook=self::MAINTENANCE_HOOK;
        $cron_note=(defined('DISABLE_WP_CRON')&&DISABLE_WP_CRON)?' DISABLE_WP_CRON is set, so background tasks only run if a real server cron job calls wp-cron.php - check that it is configured and running.':' WP-Cron only runs when the site receives traffic, unless a real server cron job calls wp-cron.php.';
        if('action_scheduler'===$state['scheduler']&&class_exists('\ActionScheduler')){
            $id=(int)$state['action_id'];
            try{$status=$id?(string)\ActionScheduler::store()->get_status((string)$id):'';}catch(\Throwable$e){$status='';}
            $ref=$id?sprintf('Action Scheduler action #%d',$id):'The Action Scheduler action';
            switch($status){
                case 'pending':return array('state'=>'pending','message'=>$ref.' is still pending - the Action Scheduler queue runner is not processing past-due actions (see WooCommerce → Status → Scheduled Actions).'.$cron_note);
                case 'in-progress':return array('state'=>'running','message'=>$ref.' is marked in progress but holds no lock, so the PHP process running it was most likely killed by a hosting execution or memory limit.');
                case 'failed':
                    $last='';
                    try{if(class_exists('\ActionScheduler_Logger')){$logs=\ActionScheduler_Logger::instance()->get_logs((string)$id);$entry=$logs?end($logs):null;if($entry&&method_exists($entry,'get_message'))$last=(string)$entry->get_message();}}catch(\Throwable$e){}
                    return array('state'=>'failed','message'=>$ref.' failed'.($last?': '.$last:'').'.');
                case 'canceled':return array('state'=>'failed','message'=>$ref.' was cancelled.');
                case 'complete':return array('state'=>'missing','message'=>$ref.' completed without advancing the job (it most likely found another worker holding the lock).');
                default:return array('state'=>'missing','message'=>$ref.' no longer exists (it may have been deleted or cleaned up).');
            }
        }
        if(wp_next_scheduled($hook))return array('state'=>'pending','message'=>'The WP-Cron event is still waiting to run.'.$cron_note);
        return array('state'=>'missing','message'=>'The WP-Cron event for the next step is no longer scheduled.');
    }

    private function save_maintenance_state(array$state):void{update_option(self::MAINTENANCE_OPTION,$state,false);}
    /**
     * Manual escape valve for exactly the scenario above: forces the job back to idle regardless
     * of its current status, WITHOUT touching any retained data - it only clears the status flag
     * and the worker lock. Does not and cannot kill a still-running database query; if the admin
     * suspects the previous OPTIMIZE TABLE is genuinely still executing, that has to be
     * checked/stopped at the database level (e.g. `SHOW PROCESSLIST` / `KILL`) separately.
     */
    public function reset_maintenance():void{
        $last=$this->read_maintenance_state()['last_completed_at'];
        $this->maintenance_lock()->force_release();
        $this->save_maintenance_state(array_merge($this->maintenance_defaults(),array('last_completed_at'=>$last)));
    }

    /**
     * Starts the maintenance job if one is not already running (returns the existing state
     * untouched if it is - clicking the button twice, or the hourly schedule firing while a
     * manual run is still in progress, must not start a second, overlapping job). The check and
     * the transition to running both happen while holding the job lock, so two requests racing
     * to start it cannot both succeed. Runs the first bounded pass immediately so the admin sees
     * real progress right away instead of a blank "queued" state, then lets the background hook
     * carry it the rest of the way.
     */
    public function start_maintenance(bool$optimize_after):array{
        $state=$this->maintenance_state(); // applies stale/overdue recovery first
        if($this->is_maintenance_active($state))return$state;
        $lock=$this->maintenance_lock();$token=$lock->acquire(self::MAINTENANCE_LOCK_TTL_STEP);
        if(null===$token)return$this->read_maintenance_state();
        try{
            $state=$this->read_maintenance_state();
            if($this->is_maintenance_active($state))return$state;
            $now=current_time('mysql',true);
            $state=array_merge($this->maintenance_defaults(),array('status'=>'pruning_logs','started_at'=>$now,'updated_at'=>$now,'optimize_requested'=>$optimize_after,'last_completed_at'=>$state['last_completed_at']));
            $this->save_maintenance_state($state);
            $this->run_maintenance_pass($lock,$token);
        }finally{$lock->release($token);}
        return $this->read_maintenance_state();
    }

    /**
     * Background hook: runs one bounded pass of whichever phase the job is currently in, if this
     * worker can take the job lock. If another worker holds it, this one does nothing - the
     * holder schedules the next continuation itself.
     */
    public function run_maintenance_step():void{
        $lock=$this->maintenance_lock();$token=$lock->acquire(self::MAINTENANCE_LOCK_TTL_STEP);
        if(null===$token){
            // Another worker holds the lock. Leave a (deduplicated) continuation behind anyway, so
            // the job can never be stranded if that holder was not one that reschedules it.
            if($this->is_maintenance_active($this->read_maintenance_state()))$this->schedule_once(self::MAINTENANCE_HOOK,30);
            return;
        }
        try{$this->run_maintenance_pass($lock,$token);}finally{$lock->release($token);}
    }

    private function run_maintenance_pass(JobLock$lock,string$token):void{
        $state=$this->read_maintenance_state();
        if(!$this->is_maintenance_active($state))return;
        $ttl='optimizing'===$state['status']?self::MAINTENANCE_LOCK_TTL_OPTIMIZE:self::MAINTENANCE_LOCK_TTL_STEP;
        if(!$lock->refresh($token,$ttl))return;
        // This pass is the continuation that was scheduled - clear its diagnostics.
        $state['steps']++;$state['next_run_at']='';$state['requeues']=0;$state['diagnostic']='';
        $state['updated_at']=current_time('mysql',true);
        $this->save_maintenance_state($state);

        if('pruning_logs'===$state['status']){
            $result=$this->logger->cleanup($this->settings->log_retention_hours(),self::MAINTENANCE_PASS_SECONDS);
            if(!$lock->refresh($token,self::MAINTENANCE_LOCK_TTL_STEP))return;
            $state['logs_deleted']+=$result['deleted'];$state['updated_at']=current_time('mysql',true);
            if($result['error']){$this->fail_maintenance($state,$result['error']);return;}
            if(!empty($result['transient_error'])){$this->retry_maintenance_after_transient($state,$result['transient_error']);return;}
            $state['transient_errors']=0;
            if(!$result['more'])$state['status']='pruning_events';
            $this->continue_maintenance($state);return;
        }
        if('pruning_events'===$state['status']){
            // Heartbeat after every batch: extend the lease (stopping early if it was lost) and,
            // every few seconds, persist progress so the admin screen and the watchdog see a live job.
            $last_saved=microtime(true);
            $checkpoint=function(array$progress)use($lock,$token,$state,&$last_saved):bool{
                if(!$lock->refresh($token,self::MAINTENANCE_LOCK_TTL_STEP))return false;
                if(microtime(true)-$last_saved>=5){
                    $snapshot=$state;
                    $snapshot['events_deleted']+=$progress['events_deleted'];$snapshot['deliveries_deleted']+=$progress['deliveries_deleted'];$snapshot['payloads_compacted']+=$progress['payloads_compacted'];
                    $snapshot['updated_at']=current_time('mysql',true);
                    $this->save_maintenance_state($snapshot);$last_saved=microtime(true);
                }
                return true;
            };
            $result=$this->events->prune($this->settings->log_retention_hours(),self::MAINTENANCE_PASS_SECONDS,array('batch'=>(int)$state['batch'],'compact_after_id'=>(int)$state['compact_after_id'],'checkpoint'=>$checkpoint));
            if(!$lock->refresh($token,self::MAINTENANCE_LOCK_TTL_STEP))return; // lease lost: another worker owns the job now
            $state['events_deleted']+=$result['events_deleted'];$state['deliveries_deleted']+=$result['deliveries_deleted'];$state['payloads_compacted']+=$result['payloads_compacted'];
            $state['batch']=$result['batch'];$state['compact_after_id']=$result['compact_after_id'];$state['updated_at']=current_time('mysql',true);
            if($result['error']){$this->fail_maintenance($state,$result['error']);return;}
            if($result['transient_error']){$this->retry_maintenance_after_transient($state,$result['transient_error']);return;}
            $state['transient_errors']=0;
            if($result['more']){$this->continue_maintenance($state);return;}
            if($state['optimize_requested']){$state['status']='optimizing';$this->continue_maintenance($state);return;}
            $this->complete_maintenance($state);return;
        }
        if('optimizing'===$state['status']){
            // Table optimisation does not delete any retained event/log row - it only rebuilds
            // the table so InnoDB returns the space pruning already freed to the filesystem.
            // Whether that space is actually reclaimed on disk still depends on the database's
            // own storage configuration (e.g. innodb_file_per_table) - this reports what MySQL
            // itself returned, not a guess. Deliberately NOT run under DbSession::bounded(): a
            // statement-time limit would kill a legitimate rebuild partway through.
            $result=$this->events->optimize();
            $state['optimize_result']=$result;$state['updated_at']=current_time('mysql',true);
            if(!$result['ok']){$this->fail_maintenance($state,$result['error']);return;}
            $this->complete_maintenance($state);return;
        }
    }

    /** Lock wait / deadlock / statement limit: back off and retry with the smaller batch prune() suggested, up to MAINTENANCE_MAX_TRANSIENT times in a row. */
    private function retry_maintenance_after_transient(array$state,string$error):void{
        $state['transient_errors']++;$state['last_transient_error']=$error;
        if($state['transient_errors']>=self::MAINTENANCE_MAX_TRANSIENT){
            $this->fail_maintenance($state,sprintf('Gave up after %d consecutive database timeouts/lock waits (the tables are likely under heavy load from live sync traffic). Last error: %s',$state['transient_errors'],$error));
            return;
        }
        $this->logger->warning('Maintenance pass hit a transient database error; retrying with a smaller batch.',array('phase'=>$state['status'],'error'=>$error,'attempt'=>$state['transient_errors'],'batch'=>$state['batch']));
        $this->continue_maintenance($state,min(300,15*(2**($state['transient_errors']-1))));
    }

    /** Saves the state together with a verified continuation, or fails the job right away if none could be scheduled. */
    private function continue_maintenance(array$state,int$delay=5):void{
        $scheduled=$this->schedule_once(self::MAINTENANCE_HOOK,$delay);
        if(!$scheduled['ok']){
            $this->fail_maintenance($state,'Could not schedule the next maintenance step: '.$scheduled['error']);
            return;
        }
        $state['scheduler']=$scheduled['scheduler'];$state['action_id']=$scheduled['action_id'];$state['next_run_at']=gmdate('Y-m-d H:i:s',$scheduled['run_at']);
        $this->save_maintenance_state($state);
    }
    private function fail_maintenance(array$state,string$error):void{$state['status']='failed';$state['error']=$error;$state['next_run_at']='';$this->save_maintenance_state($state);$this->logger->error('Maintenance job failed.',array('error'=>$error));}
    private function complete_maintenance(array$state):void{$state['status']='completed';$state['next_run_at']='';$state['diagnostic']='';$state['last_completed_at']=current_time('mysql',true);$this->save_maintenance_state($state);}

    /**
     * Schedules a single run of $hook (no args) unless one is already pending, and reports
     * whether that actually worked.
     *
     * Deliberately NOT Action Scheduler's unique=true: AS treats an *in-progress* action with
     * the same hook as a duplicate, so a continuation scheduled from inside the step that is
     * currently running was silently rejected (as_schedule_single_action() returns 0) and the
     * job then sat in its current phase until the stale-job watchdog failed it. Duplicates are
     * checked against pending actions only; a stray extra run is harmless anyway, because every
     * pass takes the job lock and re-reads the state.
     *
     * @return array{ok:bool,scheduler:string,action_id:int,run_at:int,error:string}
     */
    private function schedule_once(string$hook,int$delay):array{
        $ts=time()+max(0,$delay);
        if(function_exists('as_schedule_single_action')){
            try{
                $pending=function_exists('as_get_scheduled_actions')?as_get_scheduled_actions(array('hook'=>$hook,'group'=>self::GROUP,'status'=>'pending','per_page'=>1,'orderby'=>'date','order'=>'ASC'),'ids'):array();
                if($pending){
                    $next=function_exists('as_next_scheduled_action')?as_next_scheduled_action($hook,array(),self::GROUP):false;
                    return array('ok'=>true,'scheduler'=>'action_scheduler','action_id'=>(int)reset($pending),'run_at'=>is_int($next)?$next:$ts,'error'=>'');
                }
                $id=(int)as_schedule_single_action($ts,$hook,array(),self::GROUP,false);
                if($id>0)return array('ok'=>true,'scheduler'=>'action_scheduler','action_id'=>$id,'run_at'=>$ts,'error'=>'');
                return array('ok'=>false,'scheduler'=>'action_scheduler','action_id'=>0,'run_at'=>0,'error'=>'Action Scheduler did not return an action ID.');
            }catch(\Throwable$e){
                return array('ok'=>false,'scheduler'=>'action_scheduler','action_id'=>0,'run_at'=>0,'error'=>'Action Scheduler error: '.$e->getMessage());
            }
        }
        $next=wp_next_scheduled($hook);
        if($next)return array('ok'=>true,'scheduler'=>'wp_cron','action_id'=>0,'run_at'=>(int)$next,'error'=>'');
        $scheduled=wp_schedule_single_event($ts,$hook,array(),true);
        if(is_wp_error($scheduled))return array('ok'=>false,'scheduler'=>'wp_cron','action_id'=>0,'run_at'=>0,'error'=>'WP-Cron error: '.$scheduled->get_error_message());
        if(true!==$scheduled)return array('ok'=>false,'scheduler'=>'wp_cron','action_id'=>0,'run_at'=>0,'error'=>'WP-Cron refused to schedule the event.');
        return array('ok'=>true,'scheduler'=>'wp_cron','action_id'=>0,'run_at'=>$ts,'error'=>'');
    }

    /** The hourly scheduled cleanup - now just starts (or no-ops into) the same maintenance job the manual button uses, so there is only ever one code path and one job can ever be running at a time. */
    public function cleanup():void{$this->start_maintenance(false);}
    /** Backward-compatible handler for a `prune_events` action that may still be scheduled from an older version of this plugin; the current retention job no longer schedules this itself. Shares the maintenance lock so it can never run alongside a maintenance pass. */
    public function prune_events():void{
        $lock=$this->maintenance_lock();$token=$lock->acquire(self::MAINTENANCE_LOCK_TTL_STEP);
        if(null===$token)return; // the maintenance job is running and covers the same work
        try{$result=$this->events->prune($this->settings->log_retention_hours(),self::MAINTENANCE_PASS_SECONDS,array('checkpoint'=>static fn():bool=>$lock->refresh($token,self::MAINTENANCE_LOCK_TTL_STEP)));}
        finally{$lock->release($token);}
        if($result['error']){$this->logger->error('Scheduled event pruning failed.',array('error'=>$result['error']));return;}
        if(!$result['more'])return;
        $scheduled=$this->schedule_once('kitgenix_multistore_sync_for_woocommerce_prune_events',60);
        if(!$scheduled['ok'])$this->logger->error('Could not schedule the next event-pruning pass.',array('error'=>$scheduled['error']));
    }

    /**
     * Resolves every non-terminal delivery targeting a store that no longer exists, so none of
     * them linger in 'retrying'/'pending' forever: process() would otherwise only discover the
     * store is gone the next time a scheduled retry happens to fire (and, before this fix,
     * silently did nothing when it did) - this closes them out immediately when the store is
     * disconnected instead of waiting on that. Call this before/when deleting a store.
     *
     * @return int Number of deliveries resolved.
     */
    public function resolve_deliveries_for_deleted_store(string$store_uuid):int{
        $event_uuids=$this->events->non_terminal_delivery_events_for_store($store_uuid);
        foreach($event_uuids as$event_uuid){
            $this->events->mark_delivery($event_uuid,$store_uuid,'failed','Store was disconnected before this delivery completed.');
            $this->maybe_complete_event($event_uuid);
        }
        return count($event_uuids);
    }

    /**
     * Administrator-initiated resolution for a delivery that is stuck but whose store still
     * exists (e.g. a persistent, not-yet-exhausted authentication failure, or a stock movement
     * the admin has decided is too old to still apply). Marks the single delivery failed with an
     * auditable reason, unschedules any pending retry so a stale scheduled action can't revive it,
     * and lets the parent event reach a terminal state if this was its last open delivery.
     *
     * Deliberately does not touch WooCommerce stock in any way - cancelling a delivery only stops
     * THIS store from receiving that one event; it never replays, reverses or otherwise applies an
     * inventory movement anywhere.
     */
    public function cancel_delivery(string$event_uuid,string$store_uuid,string$reason=''):void{
        $reason=$reason?:'Cancelled by administrator.';
        $hook='kitgenix_multistore_sync_for_woocommerce_process_delivery';$args=array($event_uuid,$store_uuid);
        if(function_exists('as_unschedule_action')){as_unschedule_action($hook,$args,self::GROUP);}
        wp_clear_scheduled_hook($hook,$args);
        $this->events->mark_delivery($event_uuid,$store_uuid,'failed',$reason);
        $this->logger->warning('Delivery cancelled by administrator.',array('event'=>$event_uuid,'store'=>$store_uuid,'reason'=>$reason));
        $this->maybe_complete_event($event_uuid);
    }
    public function health_check():void{
        foreach($this->stores->active() as $store){
            $r=$this->client->request($store['uuid'],'POST','/health',array(),true);
            if(is_wp_error($r)){
                $error_data=(array)$r->get_error_data();
                $status=in_array((int)($error_data['status']??0),array(401,403),true)?'auth_failed':'offline';
                $this->stores->set_status($store['uuid'],$status);
                continue;
            }
            $capabilities=(array)($r['capabilities']??array());
            $capabilities['kitgenix']=(string)($r['store']['version']??'');
            $this->stores->touch($store['uuid'],$this->health_status_for($r,$capabilities),$capabilities);
        }
    }

    /**
     * Distinguish "reachable but something needs attention" (Warning /
     * Version Incompatible) from a clean Connected state, so the admin Stores
     * view can show the right one rather than a blanket "active" for anything
     * that merely responded.
     *
     * @param array<string,mixed> $response
     * @param array<string,mixed> $capabilities
     */
    private function health_status_for(array $response,array $capabilities):string{
        $peer_version=(string)($response['store']['version']??'');
        if($peer_version){
            $our_major=(int)strtok(KITGENIX_MULTISTORE_SYNC_FOR_WOOCOMMERCE_VERSION,'.');
            $peer_major=(int)strtok($peer_version,'.');
            if($peer_major!==$our_major)return'version_incompatible';
        }

        $peer_wp=(string)($capabilities['wordpress']??'');
        $peer_wc=(string)($capabilities['woocommerce']??'');
        if(($peer_wp&&version_compare($peer_wp,'6.8','<'))||($peer_wc&&version_compare($peer_wc,'10.0','<'))){
            return'warning';
        }
        if(empty($capabilities['action_scheduler'])){
            return'warning';
        }

        return'active';
    }
}
