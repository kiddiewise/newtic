<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\Order;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opt-in sandbox draft automation, never a final-send worker. */
final class EdmArchiveAutomation
{
    public function configure(int $actor,bool $enabled,array $seller,bool $finalEnabled=false,bool $identifiedEnabled=false): void
    {
        DB::transaction(function()use($actor,$enabled,$seller,$finalEnabled,$identifiedEnabled){
            $a=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            if (!EdmMerchantProfile::scope($a)
                ||!$a?->configured()||!$a->revision||$a->probe_status!=='ok'
                ||!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('ARCHIVE_AUTO_SCOPE');
            $current=DB::table('edm_archive_automation_settings')->where('id',1)->lockForUpdate()->first();
            if (!$enabled) {
                if ($current) DB::table('edm_archive_automation_settings')->where('id',1)->update([
                    'enabled'=>false,'final_enabled'=>false,'identified_enabled'=>false,'configuration_revision'=>(string)Str::uuid(),'enabled_at'=>null,'updated_at'=>now()]);
                return;
            }
            if (EdmMerchantProfile::current($a)!==null&&!EdmMerchantProfile::proven($a,'EARSIVFATURA')) throw new DomainException('MERCHANT_AUTO_REQUIRES_ACCEPTANCE');
            if ($finalEnabled&&!EdmOrderSend::archiveReady($a)) throw new DomainException('ARCHIVE_AUTO_FINAL_NOT_READY');
            $safe=[];
            foreach (['address'=>1000,'district'=>255,'city'=>255,'tax_office'=>255] as $field=>$max) {
                $value=trim((string)($seller[$field]??''));
                if ($value===''||mb_strlen($value)>$max) throw new DomainException('ARCHIVE_AUTO_SELLER_DETAILS');
                $safe[$field]=$value;
            }
            DB::table('edm_archive_automation_settings')->updateOrInsert(['id'=>1],[
                'account_revision'=>$a->revision,'configuration_revision'=>(string)Str::uuid(),
                'enabled'=>true,'final_enabled'=>$finalEnabled,'identified_enabled'=>$identifiedEnabled,'enabled_at'=>now(),'configured_by'=>$actor,
                'seller_ciphertext'=>Crypt::encryptString(json_encode($safe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),
                'created_at'=>$current?->created_at??now(),'updated_at'=>now(),
            ]);
        },3);
    }

    public static function configuration(?EdmSetting $a): ?object
    {
        if (!EdmArchiveOrderLoad::ready($a)) return null;
        if (EdmMerchantProfile::current($a)!==null&&!EdmMerchantProfile::proven($a,'EARSIVFATURA')) return null;
        $config=DB::table('edm_archive_automation_settings')->where('id',1)->where('account_revision',$a->revision)->where('enabled',true)->first();
        return $config&&$config->enabled_at&&User::query()->whereKey($config->configured_by)->where('is_admin',true)->exists()?$config:null;
    }

    /** Only the job owning the durable one-shot request can reserve transport. */
    public static function assertClaim(Order $order,EdmSetting $account,string $revision,string $digest): void
    {
        $config=self::configuration($account);
        $claim=DB::table('edm_archive_automation_requests')->where('order_id',$order->id)->first();
        $meta=DB::table('edm_archive_order_metadata')->where('order_id',$order->id)->first();
        if (!$config||!$meta||!self::allows($config,$meta->buyer_classification)||!$claim||$config->configuration_revision!==$revision||$claim->configuration_revision!==$revision
            ||$claim->account_revision!==$account->revision||$claim->state!=='processing'
            ||!hash_equals($claim->metadata_digest,$digest)||!$order->is_test||$order->status!=='completed'
            ||!$order->statusChanges()->where('to_status','completed')->where('created_at','>=',$config->enabled_at)->exists())
            throw new DomainException('ARCHIVE_AUTO_CONTEXT_CHANGED');
    }

    public static function allows(object $config,string $classification): bool
    {
        return $classification==='archive_test_anonymous'||($classification==='archive_candidate'&&(bool)$config->identified_enabled);
    }

    public function process(EdmTestClient $client,int $limit=2): array
    {
        $out=['processed'=>0,'acknowledged'=>0,'blocked'=>0];
        $a=EdmSetting::query()->find(1);
        $config=self::configuration($a);
        if (!$config) return $out;
        DB::table('edm_archive_automation_requests')->where('account_revision',$a->revision)
            ->where('state','processing')->where('updated_at','<',now()->subMinutes(15))
            ->update(['state'=>'uncertain','diagnostic'=>'ARCHIVE_AUTO_INTERRUPTED','updated_at'=>now()]);
        $ids=InvoiceDispatch::pending()->where('orders.is_test',true)->where('orders.status','completed')
            ->whereHas('statusChanges',fn($q)=>$q->where('to_status','completed')->where('created_at','>=',$config->enabled_at))
            ->whereExists(fn($q)=>$q->selectRaw('1')->from('edm_archive_order_metadata as m')->whereColumn('m.order_id','orders.id')
                ->where('m.account_revision',$a->revision)->whereIn('m.buyer_classification',$config->identified_enabled?['archive_test_anonymous','archive_candidate']:['archive_test_anonymous'])
                ->where('m.confirmed_at','>=',$config->enabled_at))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('edm_archive_automation_requests as ar')->whereColumn('ar.order_id','orders.id'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('invoice_preparations as p')->whereColumn('p.order_id','orders.id'))
            ->orderBy('orders.id')->limit(max(1,min(3,$limit)))->pluck('orders.id');
        foreach ($ids as $id) {
            $claim=DB::transaction(function()use($id,$a,$config){
                $account=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
                $current=self::configuration($account);
                $order=Order::query()->lockForUpdate()->findOrFail($id);
                $meta=DB::table('edm_archive_order_metadata')->where('order_id',$id)->lockForUpdate()->first();
                if (!$current||$current->configuration_revision!==$config->configuration_revision||$account->revision!==$a->revision
                    ||!$meta||!self::allows($current,$meta->buyer_classification)||!EdmArchiveOrderMetadata::verified($order,$account)
                    ||$order->status!=='completed'||!InvoiceDispatch::eligible()->whereKey($id)->exists()
                    ||!$order->statusChanges()->where('to_status','completed')->where('created_at','>=',$current->enabled_at)->exists()
                    ||DB::table('invoice_preparations')->where('order_id',$id)->exists()
                    ||DB::table('invoice_dispatch_requests')->where('order_id',$id)->exists()
                    ||DB::table('edm_archive_automation_requests')->where('order_id',$id)->exists()) return null;
                $digest=hash('sha256',$meta->metadata_ciphertext);
                DB::table('edm_archive_automation_requests')->insert([
                    'order_id'=>$id,'account_revision'=>$a->revision,'configuration_revision'=>$current->configuration_revision,
                    'metadata_digest'=>$digest,'state'=>'processing','created_at'=>now(),'updated_at'=>now(),
                ]);
                return ['actor'=>(int)$current->configured_by,'ciphertext'=>$current->seller_ciphertext,
                    'revision'=>$current->configuration_revision,'digest'=>$digest];
            },3);
            if (!$claim) continue;
            $out['processed']++;
            $state='uncertain';$diagnostic='ARCHIVE_AUTO_UNCONFIRMED';
            try {
                $seller=json_decode(Crypt::decryptString($claim['ciphertext']),true,512,JSON_THROW_ON_ERROR);
                $r=(new EdmArchiveOrderLoad)->submit((int)$id,$claim['actor'],$seller,$client,$claim['revision'],$claim['digest']);
                $state=$r['load_status']==='draft_acknowledged'?'acknowledged':'uncertain';
                $diagnostic=$r['diagnostic']??null;
            } catch (DomainException $e) {
                // A committed preparation may already exist; never requeue.
                $state=DB::table('invoice_preparations')->where('order_id',$id)->exists()?'uncertain':'blocked';
                $diagnostic=preg_match('/^[A-Z0-9_]{1,80}$/D',$e->getMessage())?$e->getMessage():'ARCHIVE_AUTO_VALIDATION';
            } catch (\Throwable) {}
            DB::table('edm_archive_automation_requests')->where('order_id',$id)->where('state','processing')
                ->update(['state'=>$state,'diagnostic'=>$diagnostic,'updated_at'=>now()]);
            if ($state==='acknowledged') $out['acknowledged']++;else $out['blocked']++;
        }
        return $out;
    }
}
