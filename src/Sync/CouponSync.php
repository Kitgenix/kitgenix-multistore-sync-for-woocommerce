<?php
namespace Kitgenix\MultiStore\Sync;

use Kitgenix\MultiStore\Repository\MappingRepository;
use Kitgenix\MultiStore\Support\Context;
use Kitgenix\MultiStore\Support\Logger;
use Kitgenix\MultiStore\Support\Settings;
use Kitgenix\MultiStore\Support\Uuid;

final class CouponSync {
    /** Statuses a received coupon may take; anything else (e.g. future) lands as draft until Control publishes it. */
    private const RECEIVABLE_STATUSES = array( 'publish', 'draft', 'pending', 'private' );
    private array $pending = array();

    public function __construct(private MappingRepository$mappings,private Dispatcher$dispatcher,private Settings$settings,private Logger$logger){}
    public function hooks():void{add_action('woocommerce_new_coupon',array($this,'changed'),20,2);add_action('woocommerce_update_coupon',array($this,'changed'),20,2);add_action('transition_post_status',array($this,'status_changed'),20,3);add_action('trashed_post',array($this,'trashed'),20,1);add_action('before_delete_post',array($this,'deleted'),20,1);add_action('shutdown',array($this,'flush'),30);}

    // Dispatch is deferred to shutdown so a single admin save (post status transition first,
    // coupon meta save after) sends one event carrying the final state rather than a stale one.
    public function changed(int$id,?\WC_Coupon$coupon=null):void{if($this->sends())$this->pending[$id]=true;}

    /** Status-only changes (scheduled publish, untrash, quick edit) do not fire WooCommerce's coupon hooks. */
    public function status_changed(string $new,string $old,\WP_Post $post):void{
        if(!$this->sends()||'shop_coupon'!==$post->post_type||$new===$old||in_array($new,array('trash','auto-draft','inherit'),true))return;
        $this->pending[$post->ID]=true;
    }

    public function flush():void{
        foreach(array_keys($this->pending)as$id){
            $coupon=new \WC_Coupon((int)$id);
            if(!$coupon->get_id()||!$coupon->get_code()||'trash'===$coupon->get_status())continue;
            $network=$this->mappings->network_id('coupon',$coupon->get_id(),$coupon->get_code());
            $payload=$this->payload($coupon,$network);
            if(count($payload['product_skus'])<$payload['product_restriction_count']||count($payload['excluded_product_skus'])<$payload['excluded_product_restriction_count']){
                $this->logger->warning('Coupon restricts products without SKUs; those products cannot be matched on connected stores.',array('coupon'=>$coupon->get_code(),'network_id'=>$network));
            }
            $this->dispatcher->dispatch('coupon_upsert','coupon',$network,$payload);
        }
        $this->pending=array();
    }

    public function trashed(int $id):void{
        if(!$this->sends()||'shop_coupon'!==get_post_type($id))return;
        $this->send_trash($id);
    }

    /** A permanent delete that bypasses the trash would otherwise leave the coupon live on every connected store. */
    public function deleted(int $id):void{
        if(!$this->sends()||'shop_coupon'!==get_post_type($id)||'trash'===get_post_status($id))return;
        $this->send_trash($id);
    }

    public function trash(string $network):array|\WP_Error{return Context::remote(function()use($network){$id=$this->mappings->local_id($network,'coupon');if(!$id)return new \WP_Error('kitgenix_multistore_sync_for_woocommerce_coupon_mapping','Coupon mapping is missing.',array('status'=>404));wp_trash_post($id);return array('local_id'=>$id);});}

    public function receive(array$p,int$revision):array|\WP_Error{return Context::remote(function()use($p,$revision){
        $network=sanitize_text_field((string)($p['network_id']??''));$code=wc_format_coupon_code((string)($p['code']??''));if(!$network||!$code)return new \WP_Error('kitgenix_multistore_sync_for_woocommerce_coupon_payload','Invalid coupon payload.');
        $id=$this->mappings->local_id($network,'coupon');$existing=(int)wc_get_coupon_id_by_code($code);
        if($existing&&$existing!==$id){
            // Coupon-assisted linking (on by default, mirrors SKU-assisted product linking):
            // a pre-existing local coupon with the same code is adopted into the network
            // mapping instead of being treated as a hard conflict, so the two are joined
            // rather than the sync being rejected outright.
            $owner=(string)get_post_meta($existing,'_kitgenix_multistore_sync_for_woocommerce_network_id',true);
            $adopt_by_default='yes'===$this->settings->get('coupon_assisted_linking','yes');
            if($owner!==$network&&!apply_filters('kitgenix_multistore/coupon/adopt_existing_code',$adopt_by_default,$existing,$p)){
                return new \WP_Error('kitgenix_multistore_sync_for_woocommerce_coupon_code_conflict',sprintf('A local coupon with the code "%s" already exists on this store and is not linked to the network coupon. Rename or delete the local coupon, then re-save the coupon on the control store.',$code),array('status'=>422));
            }
            if(!$id)$id=$existing;
        }

        $products=$this->ids_by_sku((array)($p['product_skus']??array()));$excluded_products=$this->ids_by_sku((array)($p['excluded_product_skus']??array()));
        $categories=$this->category_ids((array)($p['product_categories']??array()));$excluded_categories=$this->category_ids((array)($p['excluded_product_categories']??array()));
        // An empty include list means "every product" in WooCommerce, so a restriction that resolves to nothing here would widen the discount.
        foreach(array('products'=>array($products,'product_skus','product_restriction_count'),'categories'=>array($categories,'product_categories','category_restriction_count'))as$label=>[$resolved,$key,$count_key]){
            $wanted=(int)($p[$count_key]??count((array)($p[$key]??array())));
            if($wanted>0&&!$resolved){
                return new \WP_Error('kitgenix_multistore_sync_for_woocommerce_coupon_restriction',sprintf('Coupon "%1$s" is restricted to %2$s that do not exist on this store, so applying it would make it valid for every product. Sync the restricted %2$s (with SKUs/slugs) first, then re-save the coupon on the control store.',$code,$label),array('status'=>422));
            }
        }
        $unresolved=array_filter(array(
            'product_skus'=>max(0,(int)($p['product_restriction_count']??count((array)($p['product_skus']??array())))-count($products)),
            'excluded_product_skus'=>max(0,(int)($p['excluded_product_restriction_count']??count((array)($p['excluded_product_skus']??array())))-count($excluded_products)),
            'product_categories'=>max(0,count((array)($p['product_categories']??array()))-count($categories)),
            'excluded_product_categories'=>max(0,count((array)($p['excluded_product_categories']??array()))-count($excluded_categories)),
        ));
        if($unresolved)$this->logger->warning('Coupon synced with restrictions that could not all be matched on this store.',array('coupon'=>$code,'network_id'=>$network,'unresolved'=>$unresolved));

        $c=$id?new \WC_Coupon($id):new \WC_Coupon();$c->set_code($code);
        // Payloads from stores predating status sync carry no status; leave the local one untouched.
        if(isset($p['status']))$c->set_status(in_array((string)$p['status'],self::RECEIVABLE_STATUSES,true)?(string)$p['status']:'draft');
        $c->set_discount_type((string)($p['discount_type']??'fixed_cart'));$c->set_amount(wc_format_decimal($p['amount']??0));$c->set_date_expires(!empty($p['date_expires'])?$p['date_expires']:null);$c->set_individual_use(!empty($p['individual_use']));$c->set_usage_limit((int)($p['usage_limit']??0));$c->set_usage_limit_per_user((int)($p['usage_limit_per_user']??0));$c->set_limit_usage_to_x_items((int)($p['limit_usage_to_x_items']??0));$c->set_free_shipping(!empty($p['free_shipping']));$c->set_exclude_sale_items(!empty($p['exclude_sale_items']));$c->set_minimum_amount(wc_format_decimal($p['minimum_amount']??''));$c->set_maximum_amount(wc_format_decimal($p['maximum_amount']??''));$c->set_email_restrictions(array_map('sanitize_email',(array)($p['email_restrictions']??array())));
        $c->set_product_ids($products);$c->set_excluded_product_ids($excluded_products);$c->set_product_categories($categories);$c->set_excluded_product_categories($excluded_categories);$c->set_description(wp_kses_post((string)($p['description']??'')));$c->save();
        update_post_meta($c->get_id(),'_kitgenix_multistore_sync_for_woocommerce_network_id',$network);$this->mappings->upsert($network,'coupon',Uuid::site(),$c->get_id(),$code,$revision);return array('local_id'=>$c->get_id(),'object_key'=>$code);
    });}

    private function sends():bool{return !Context::is_remote()&&'yes'===$this->settings->get('sync_coupons','yes')&&$this->settings->is_control();}
    private function send_trash(int $id):void{
        unset($this->pending[$id]);
        // A coupon that never synced has nothing to remove remotely; minting an ID here would only produce a mapping-missing conflict.
        if(!get_post_meta($id,'_kitgenix_multistore_sync_for_woocommerce_network_id',true))return;
        $coupon=new \WC_Coupon($id);$network=$this->mappings->network_id('coupon',$id,$coupon->get_code());
        $this->dispatcher->dispatch('coupon_trash','coupon',$network,array('network_id'=>$network,'code'=>$coupon->get_code()));
    }
    // The *_restriction_count fields carry the source's real restriction sizes, so receivers can tell when SKU-less products were dropped.
    private function payload(\WC_Coupon$c,string$n):array{return apply_filters('kitgenix_multistore/coupon/payload',array('network_id'=>$n,'code'=>$c->get_code(),'status'=>$c->get_status(),'discount_type'=>$c->get_discount_type(),'amount'=>$c->get_amount(),'date_expires'=>$c->get_date_expires()?$c->get_date_expires()->date('c'):null,'individual_use'=>$c->get_individual_use(),'usage_limit'=>$c->get_usage_limit(),'usage_limit_per_user'=>$c->get_usage_limit_per_user(),'limit_usage_to_x_items'=>$c->get_limit_usage_to_x_items(),'free_shipping'=>$c->get_free_shipping(),'exclude_sale_items'=>$c->get_exclude_sale_items(),'minimum_amount'=>$c->get_minimum_amount(),'maximum_amount'=>$c->get_maximum_amount(),'email_restrictions'=>$c->get_email_restrictions(),'product_skus'=>$this->skus($c->get_product_ids()),'excluded_product_skus'=>$this->skus($c->get_excluded_product_ids()),'product_restriction_count'=>count($c->get_product_ids()),'excluded_product_restriction_count'=>count($c->get_excluded_product_ids()),'product_categories'=>$this->category_slugs($c->get_product_categories()),'excluded_product_categories'=>$this->category_slugs($c->get_excluded_product_categories()),'category_restriction_count'=>count($c->get_product_categories()),'description'=>$c->get_description()),$c);}

    private function skus(array$ids):array{$out=array();foreach($ids as$id){$product=wc_get_product((int)$id);if($product&&$product->get_sku())$out[]=$product->get_sku();}return$out;}
    private function ids_by_sku(array$skus):array{$out=array();foreach($skus as$sku){$id=(int)wc_get_product_id_by_sku(wc_clean((string)$sku));if($id)$out[]=$id;}return$out;}
    private function category_slugs(array$ids):array{$out=array();foreach($ids as$id){$term=get_term((int)$id,'product_cat');if($term&&!is_wp_error($term))$out[]=$term->slug;}return$out;}
    private function category_ids(array$slugs):array{$out=array();foreach($slugs as$slug){$slug=sanitize_title((string)$slug);if(!$slug)continue;$term=get_term_by('slug',$slug,'product_cat');if($term&&!is_wp_error($term))$out[]=(int)$term->term_id;}return$out;}
}
