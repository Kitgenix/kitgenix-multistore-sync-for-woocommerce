<?php
namespace Kitgenix\MultiStore\Diagnostics;

use Kitgenix\MultiStore\Http\Client;
use Kitgenix\MultiStore\Repository\ConflictRepository;
use Kitgenix\MultiStore\Repository\EventRepository;
use Kitgenix\MultiStore\Repository\InventoryRepository;
use Kitgenix\MultiStore\Repository\StoreRepository;
use Kitgenix\MultiStore\Support\Environment;
use Kitgenix\MultiStore\Support\Logger;
use Kitgenix\MultiStore\Support\Settings;

final class NetworkDoctor {
    public function __construct(private StoreRepository$stores,private Client$client,private EventRepository$events,private InventoryRepository$inventory,private Logger$logger,private ConflictRepository$conflicts,private ?Settings$settings=null){}
    public function hooks():void{add_filter('site_status_tests',array($this,'register_site_health_test'));}
    public function register_site_health_test(array$tests):array{
        $tests['direct']['kitgenix_multistore_inventory_engine']=array('label'=>__('Kitgenix MultiStore: inventory engine','kitgenix-multistore-sync-for-woocommerce'),'test'=>array($this,'site_health_test'));
        return$tests;
    }
    public function site_health_test():array{
        $conflict=$this->has_inventory_engine_conflict();
        $result=array(
            'label'=>$conflict?__('Two Kitgenix inventory engines are active at the same time','kitgenix-multistore-sync-for-woocommerce'):__('Only one Kitgenix inventory engine is active','kitgenix-multistore-sync-for-woocommerce'),
            'status'=>$conflict?'critical':'good',
            'badge'=>array('label'=>__('Kitgenix MultiStore Sync','kitgenix-multistore-sync-for-woocommerce'),'color'=>$conflict?'red':'green'),
            'description'=>sprintf('<p>%s</p>',$conflict?esc_html__('Kitgenix Stock Sync for WooCommerce is active and this plugin\'s own inventory sync (Sync Inventory) is also enabled. Both plugins write stock independently with different protocols, secrets and identity schemes, which can oversell stock or make the two feed changes back into each other. Disable inventory sync in one of the two plugins.','kitgenix-multistore-sync-for-woocommerce'):esc_html__('No conflicting inventory sync engine was detected.','kitgenix-multistore-sync-for-woocommerce')),
            'test'=>'kitgenix_multistore_inventory_engine',
        );
        return$result;
    }
    /**
     * True when Kitgenix Stock Sync for WooCommerce is active alongside this plugin's
     * own inventory sync. Both plugins write stock independently with different
     * protocols and identity schemes, which can oversell or feed back into each other.
     */
    public function has_inventory_engine_conflict():bool{
        if(!defined('KITGENIX_STOCK_SYNC_FOR_WOOCOMMERCE_VERSION'))return false;
        $settings=$this->settings??new Settings();
        return 'yes'===$settings->get('sync_inventory','yes');
    }
    public function local_checks():array{
        // Recoverable failures (network blips, remote races) are excluded here –
        // a queue that is only retrying transient errors should still read "ok".
        global$wpdb;$failed=$this->conflicts->genuine_open_count();$conflict=$this->has_inventory_engine_conflict();$checks=array(
            'inventory_engine'=>array('ok'=>!$conflict,'value'=>$conflict?'conflict: Stock Sync + MultiStore inventory both active':'single engine'),
            'wordpress'=>array('ok'=>version_compare(get_bloginfo('version'),'6.8','>='),'value'=>get_bloginfo('version')),
            'woocommerce'=>array('ok'=>defined('WC_VERSION')&&version_compare(WC_VERSION,'10.0','>='),'value'=>defined('WC_VERSION')?WC_VERSION:'missing'),
            'php'=>array('ok'=>version_compare(PHP_VERSION,'8.2','>='),'value'=>PHP_VERSION),
            'https'=>array('ok'=>'https'===wp_parse_url(home_url(),PHP_URL_SCHEME),'value'=>home_url()),
            'rest'=>array('ok'=>!empty(get_option('permalink_structure')),'value'=>rest_url()),
            'openssl'=>array('ok'=>function_exists('openssl_encrypt'),'value'=>function_exists('openssl_encrypt')?'available':'missing'),
            'action_scheduler'=>array('ok'=>function_exists('as_enqueue_async_action'),'value'=>function_exists('as_enqueue_async_action')?'available':'cron fallback'),
            'hpos'=>array('ok'=>true,'value'=>class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')?(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'enabled':'disabled'):'unknown'),
            'queue'=>array('ok'=>0===$failed,'value'=>$failed.' failed deliveries'),
            'environment'=>array('ok'=>true,'value'=>Environment::is_non_production()?'non-production':'production'),
            'db'=>array('ok'=>(bool)$wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}kitgenix_multistore_sync_for_woocommerce_events'"),'value'=>'schema'), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed, developer-controlled table name; a schema-existence check has no WP API alternative and no cache group.
        );return$checks;
    }
    public function network_checks():array{$out=array('local'=>$this->local_checks(),'stores'=>array());foreach($this->stores->active()as$s){$r=$this->client->request($s['uuid'],'POST','/diagnostics',array(),true);$out['stores'][$s['uuid']]=is_wp_error($r)?array('error'=>$r->get_error_message()):(array)($r['checks']??array());}return$out;}
    public function score(array$checks):int{$ok=0;$total=0;foreach($checks as$c){if(is_array($c)&&array_key_exists('ok',$c)){$total++;if($c['ok'])$ok++;}}return$total?(int)round($ok/$total*100):0;}
}
