<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use DomainException;

final class EdmArchiveFinalAutomation
{
    public static function assertClaim(Order $order,EdmSetting $account,int $attemptId,string $revision): void
    {
        $config=EdmArchiveAutomation::configuration($account);
        $claim=DB::table('edm_archive_automation_requests')->where('order_id',$order->id)->first();
        $load=DB::table('edm_archive_order_loads')->where('attempt_id',$attemptId)->where('order_id',$order->id)->first();
        $meta=DB::table('edm_archive_order_metadata')->where('order_id',$order->id)->first();
        if (!$config||!$config->final_enabled||$config->configuration_revision!==$revision
            ||!$claim||$claim->account_revision!==$account->revision||$claim->configuration_revision!==$revision
            ||$claim->state!=='acknowledged'||$claim->final_state!=='processing'
            ||!$load||$load->automation_revision!==$revision||$load->account_revision!==$account->revision
            ||$load->state!=='draft_acknowledged'||!$meta||!EdmArchiveAutomation::allows($config,$meta->buyer_classification)
            ||!hash_equals($claim->metadata_digest,hash('sha256',$meta->metadata_ciphertext))
            ||!hash_equals($claim->metadata_digest,$load->metadata_digest)
            ||!$order->is_test||$order->status!=='completed'||!EdmArchiveOrderMetadata::verified($order,$account)
            ||!$order->statusChanges()->where('to_status','completed')->where('created_at','>=',$config->enabled_at)->exists())
            throw new DomainException('ARCHIVE_AUTO_FINAL_CONTEXT');
    }

    public function process(EdmTestClient $client,int $limit=1): array
    {
        $out=['processed'=>0,'accepted'=>0,'blocked'=>0];
        $a=EdmSetting::query()->find(1);
        $config=EdmArchiveAutomation::configuration($a);
        if (!$config||!$config->final_enabled||!EdmOrderSend::archiveReady($a)) return $out;
        DB::table('edm_archive_automation_requests')->where('account_revision',$a->revision)
            ->where('final_state','processing')->where('updated_at','<',now()->subMinutes(20))
            ->update(['final_state'=>'uncertain','final_diagnostic'=>'ARCHIVE_AUTO_FINAL_INTERRUPTED','updated_at'=>now()]);
        $ids=DB::table('edm_archive_automation_requests as r')
            ->join('edm_archive_order_loads as l','l.order_id','=','r.order_id')
            ->join('orders as o','o.id','=','r.order_id')
            ->join('edm_submission_attempts as a','a.id','=','l.attempt_id')
            ->where('r.account_revision',$a->revision)->where('r.configuration_revision',$config->configuration_revision)
            ->where('r.state','acknowledged')->whereNull('r.final_state')->where('l.state','draft_acknowledged')
            ->where('l.automation_revision',$config->configuration_revision)->where('o.is_test',true)->where('o.status','completed')
            ->where('a.profile','EARSIVFATURA')->where('a.last_load_result','draft_acknowledged')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('edm_order_send_requests as s')->whereColumn('s.attempt_id','l.attempt_id'))
            ->orderBy('r.id')->limit(max(1,min(2,$limit)))->pluck('l.attempt_id');
        foreach ($ids as $id) {
            $claim=DB::transaction(function()use($a,$config,$id){
                $account=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
                if (!$account||$account->revision!==$a->revision) return null;
                $load=DB::table('edm_archive_order_loads')->where('attempt_id',$id)->first();
                if (!$load) return null;
                $order=Order::query()->lockForUpdate()->findOrFail($load->order_id);
                $attempt=EdmSubmissionAttempt::query()->lockForUpdate()->findOrFail($id);
                if ($attempt->profile!=='EARSIVFATURA'||$attempt->account_revision!==$a->revision
                    ||DB::table('edm_order_send_requests')->where('attempt_id',$id)->exists()) return null;
                $current=EdmArchiveAutomation::configuration($account);
                if (!$current||!$current->final_enabled||$current->configuration_revision!==$config->configuration_revision) return null;
                $changed=DB::table('edm_archive_automation_requests')->where('order_id',$order->id)
                    ->where('configuration_revision',$config->configuration_revision)->where('state','acknowledged')->whereNull('final_state')
                    ->update(['final_state'=>'processing','updated_at'=>now()]);
                if ($changed!==1) return null;
                try {self::assertClaim($order,$account,(int)$id,$config->configuration_revision);}
                catch(DomainException) {
                    DB::table('edm_archive_automation_requests')->where('order_id',$order->id)->update([
                        'final_state'=>'blocked','final_diagnostic'=>'ARCHIVE_AUTO_FINAL_CONTEXT','updated_at'=>now()]);
                    return null;
                }
                return ['order_id'=>$order->id,'actor'=>(int)$current->configured_by];
            },3);
            if (!$claim) continue;
            $out['processed']++;
            $state='uncertain';$diagnostic='ARCHIVE_AUTO_FINAL_UNCONFIRMED';
            try {
                $result=(new EdmOrderSend)->submit((int)$id,$claim['actor'],$client,$config->configuration_revision);
                $state=$result==='accepted_for_processing'?'accepted_for_processing':'uncertain';
                $diagnostic=null;
            } catch(DomainException $e) {
                $state=DB::table('edm_order_send_requests')->where('attempt_id',$id)->exists()?'uncertain':'blocked';
                $diagnostic=preg_match('/^[A-Z0-9_]{1,80}$/D',$e->getMessage())?$e->getMessage():'ARCHIVE_AUTO_FINAL_VALIDATION';
            } catch(\Throwable) {}
            DB::table('edm_archive_automation_requests')->where('order_id',$claim['order_id'])->where('final_state','processing')
                ->update(['final_state'=>$state,'final_diagnostic'=>$diagnostic,'updated_at'=>now()]);
            if ($state==='accepted_for_processing') $out['accepted']++;else $out['blocked']++;
        }
        return $out;
    }
}
