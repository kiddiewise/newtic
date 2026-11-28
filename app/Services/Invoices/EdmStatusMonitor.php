<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A read-only, bounded reconciliation worker. Never loads or sends an invoice. */
final class EdmStatusMonitor
{
    public function run(EdmTestClient $client,int $limit=3): array
    {
        $out=['checked'=>0,'failed'=>0,'final_checked'=>false];
        $a=EdmSetting::query()->find(1);
        if (!EdmStoreScope::sandboxOrders()||!$a?->configured()||!$a->revision||$a->probe_status!=='ok') return $out;
        $ids=EdmSubmissionAttempt::query()->from('edm_submission_attempts as a')
            ->join('invoice_preparations as p','p.id','=','a.invoice_preparation_id')
            ->join('orders as o','o.id','=','p.order_id')
            ->where('a.account_revision',$a->revision)->where('o.is_test',true)
            ->where('a.created_at','>=',now()->subDays(7))
            ->whereIn('a.state',['outcome_unknown','provider_record_found'])
            ->where(function($q){
                $q->where('a.state','outcome_unknown')
                    ->orWhereNull('a.last_lookup_state')
                    ->orWhereIn('a.last_lookup_state',['unconfirmed','identity_conflict'])
                    ->orWhereIn('a.last_portal_state',['packaging','sending','waiting_gib','waiting_system','waiting_application'])
                    ->orWhere(fn($p)=>$p->where('a.profile','EARSIVFATURA')->where('a.last_portal_state','send_succeeded')->where(fn($d)=>$d->whereNotExists(fn($x)=>$x->selectRaw('1')->from('edm_order_documents as x')->whereColumn('x.attempt_id','a.id')->whereColumn('x.account_revision','a.account_revision')->where('x.format','xml')->where('x.signature_present',true))
                        ->orWhereNotExists(fn($x)=>$x->selectRaw('1')->from('edm_order_document_checks as x')->whereColumn('x.attempt_id','a.id')->whereColumn('x.account_revision','a.account_revision')->where('x.format','xml')->where('x.state','matched'))
                        ->orWhereNotExists(fn($x)=>$x->selectRaw('1')->from('edm_order_document_checks as x')->whereColumn('x.attempt_id','a.id')->whereColumn('x.account_revision','a.account_revision')->where('x.format','pdf')->where('x.state','matched'))))
                    ->orWhereExists(fn($s)=>$s->selectRaw('1')->from('edm_order_send_requests as r')
                        ->whereColumn('r.attempt_id','a.id')->whereIn('r.state',['transport_started','accepted_for_processing','unconfirmed'])
                        ->where(fn($p)=>$p->whereNull('a.last_portal_state')->orWhereIn('a.last_portal_state',['draft','unknown'])));
            })
            ->where(fn($q)=>$q->whereNull('a.last_lookup_at')->orWhere('a.last_lookup_at','<=',now()->subMinutes(15)))
            ->orderByRaw('CASE WHEN a.last_lookup_at IS NULL THEN 0 ELSE 1 END')->orderBy('a.last_lookup_at')->orderBy('a.id')
            ->limit(max(1,min(5,$limit)))->pluck('a.id');
        foreach ($ids as $id) {
            if (!EdmStoreScope::sandboxOrders()||!EdmSetting::query()->whereKey(1)->where('revision',$a->revision)->where('probe_status','ok')->exists()) break;
            try {
                $row=EdmSubmissionAttempt::query()->findOrFail($id);
                if ($row->profile==='EARSIVFATURA'&&$row->last_load_result==='draft_acknowledged'
                    && DB::table('edm_order_send_requests')->where('attempt_id',$id)->where('account_revision',$a->revision)->exists()) {
                    (new EdmOrderDocuments)->refresh((int)$id,$client);
                } else (new EdmSubmissionJournal)->reconcile((int)$id,$client);
                $out['checked']++;
            }
            catch(Throwable){$out['failed']++;}
        }
        // Fixed final experiment is checked independently, with no resend,
        // only while recent and not yet fully observed.
        if (EdmStoreScope::website()===EdmSandboxSmokeFixture::STAGING_URL
            && DB::table('edm_archive_final_trials')->where('uuid',EdmArchiveSmokeFixture::UUID)
                ->where('account_revision',$a->revision)->where('created_at','>=',now()->subDays(7))
                ->where(fn($q)=>$q->whereNull('checked_at')->orWhere('checked_at','<=',now()->subMinutes(30)))
                ->where(fn($q)=>$q->whereNull('final_xml_sha256')->orWhereNull('final_pdf_sha256'))->exists()) {
            try {$client->refreshArchiveSmokeFinalStatus();$out['final_checked']=true;}
            catch(Throwable){$out['failed']++;}
        }
        return $out;
    }
}
