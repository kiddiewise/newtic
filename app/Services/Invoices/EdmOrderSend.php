<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Explicit test-only final-send request. A committed claim is never retried. */
final class EdmOrderSend
{
    /** The fixed synthetic rehearsal must have completed before order final send. */
    public static function archiveReady(?EdmSetting $account): bool
    {
        if (!EdmArchiveOrderLoad::ready($account)) return false;
        if (EdmMerchantProfile::current($account)!==null) return true; // explicit per-order verified test send only
        $row=DB::table('edm_archive_final_trials')->where('uuid',EdmArchiveSmokeFixture::UUID)
            ->where('account_revision',$account->revision)->where('send_state','accepted_for_processing')
            ->where('portal_state','send_succeeded')->first();
        if (!$row) return false;
        $observation=DB::table('edm_archive_final_observations')->where('uuid',$row->uuid)->where('account_revision',$account->revision)
            ->where('invoice_id',$row->invoice_id)->latest('id')->first();
        // A matched unsigned return permits a synthetic transport test only.
        // Customer final document sharing still requires signature presence.
        if (!$observation&&!$row->signature_present) return false;
        try {
            foreach (['xml','pdf'] as $format) {
                $ciphertext=$observation?$observation->{$format.'_ciphertext'}:$row->{'final_'.$format.'_ciphertext'};
                $digest=$observation?$observation->{$format.'_sha256'}:$row->{'final_'.$format.'_sha256'};
                $bytes=base64_decode(\Illuminate\Support\Facades\Crypt::decryptString($ciphertext),true);
                if (!is_string($bytes)||!is_string($digest)||$bytes===''||strlen($bytes)>2*1024*1024||!hash_equals($digest,hash('sha256',$bytes))) return false;
            }
        } catch (\Throwable) {return false;}
        return true;
    }

    public static function assertArchiveRecipient(string $xml): void
    {
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($xml,LIBXML_NONET)||$doc->doctype) throw new DomainException('ARCHIVE_SEND_XML');
        $xp=new \DOMXPath($doc);
        $xp->registerNamespace('i','urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $xp->registerNamespace('cac',EdmUblNamespace::NS['cac']);
        $xp->registerNamespace('cbc',EdmUblNamespace::NS['cbc']);
        $emails=$xp->query('/i:Invoice/cac:AccountingCustomerParty/cac:Party/cac:Contact/cbc:ElectronicMail');
        if ($emails->length!==1||trim($emails->item(0)->textContent)!==EdmArchiveSmokeFixture::EMAIL)
            throw new DomainException('ARCHIVE_SEND_RECIPIENT');
    }

    public function submit(int $id,int $actor,EdmTestClient $client,?string $autoRevision=null): string
    {
        if (DB::transactionLevel()!==0) throw new DomainException('SEND_TRANSACTION');
        [$a,$attempt,$draft,$order]=EdmOrderDocuments::context($id);
        $archive=$attempt->profile==='EARSIVFATURA';
        if ($archive&&(!self::archiveReady($a)||!EdmArchiveOrderMetadata::verified($order,$a)))
            throw new DomainException('ARCHIVE_FINAL_SEND_NOT_VERIFIED');
        if (!\App\Models\User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('SEND_ADMIN_REQUIRED');
        if (!InvoiceDispatch::eligible()->whereKey($order->id)->exists()) throw new DomainException('SEND_ORDER_INELIGIBLE');
        if ($autoRevision!==null) EdmArchiveFinalAutomation::assertClaim($order,$a,$id,$autoRevision);
        self::assertCurrentAmounts($order,$draft);
        if (DB::table('edm_order_send_requests')->where('attempt_id',$id)->exists()) throw new DomainException('SEND_ALREADY_RESERVED');
        $route=$archive?null:EdmEinvoiceOrderRoute::reserved($attempt,$a);
        if ($route!==null) EdmEinvoiceOrderRoute::assertFresh($order,$a,$route,$client);
        if ($archive) {
            if ($merchant=EdmMerchantProfile::current($a)) EdmMerchantProfile::assertCompany($client->company($a->username,$a->password,$merchant['seller']['identifier']),$merchant,'archive');
            $buyer=EdmArchiveOrderLoad::buyer($attempt,$a);
            if ($buyer!=='11111111111'&&EdmOrderArchivePreflight::documentType($client->taxpayer($a->username,$a->password,$buyer))!=='archive_candidate')
                throw new DomainException('ARCHIVE_SEND_BUYER_CHANGED');
            $checks=(new EdmOrderDocuments)->refresh($id,$client);
            if (($checks['xml']??null)!=='matched'||($checks['pdf']??null)!=='matched') throw new DomainException('ARCHIVE_SEND_DOCUMENTS');
            $status=$client->corroborateArchiveOrderStatus($id);
        } else $status=$client->invoiceStatus($a->username,$a->password,$attempt->uuid,$attempt->profile);
        if ($status['status']!=='ok'||($status['data']['invoice_number']??null)!==$attempt->observed_invoice_number||
            ($status['data']['portal_state']??null)!=='draft'||($status['data']['gib']['code']??null)!==null) throw new DomainException('SEND_DRAFT_STATUS_UNVERIFIED');
        $doc=$client->readOrderDocument($attempt,$a,'xml');
        if ($doc['status']!=='ok'||($doc['data']['signature_present']??false)) throw new DomainException('SEND_XML_NOT_VERIFIED');
        EdmOrderDocuments::assertAmounts($doc['data']['bytes'],$draft);
        if ($archive) self::assertArchiveRecipient($doc['data']['bytes']);
        DB::transaction(function()use($id,$actor,$a,$attempt,$order,$draft,$archive,$autoRevision,$route){
            $account=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            $locked=\App\Models\Order::query()->lockForUpdate()->findOrFail($order->id);
            self::assertCurrentAmounts($locked,$draft);
            $row=EdmSubmissionAttempt::query()->lockForUpdate()->findOrFail($id);
            if (!$account||$account->revision!==$a->revision||$account->probe_status!=='ok'||
                $row->account_revision!==$a->revision||$row->observed_invoice_number!==$attempt->observed_invoice_number||
                !InvoiceDispatch::eligible()->whereKey($order->id)->exists()||DB::table('edm_order_send_requests')->where('attempt_id',$id)->exists()) throw new DomainException('SEND_RESERVATION_CONFLICT');
            if ($archive&&(!self::archiveReady($account)||!EdmArchiveOrderMetadata::verified($locked,$account)))
                throw new DomainException('ARCHIVE_SEND_CONTEXT_CHANGED');
            if ($route!==null&&EdmEinvoiceOrderRoute::current($locked,$account)!==$route) throw new DomainException('EINVOICE_ROUTE_CHANGED');
            if ($autoRevision!==null) EdmArchiveFinalAutomation::assertClaim($locked,$account,$id,$autoRevision);
            // Revoke draft sharing before any final transport.
            if ($archive) DB::table('edm_test_document_shares')->where('attempt_id',$id)->whereNull('revoked_at')->update(['revoked_at'=>now()]);
            DB::table('edm_order_send_requests')->insert(['attempt_id'=>$id,'requested_by'=>$actor,'account_revision'=>$a->revision,
                'invoice_id'=>$row->observed_invoice_number,'automation_revision'=>$autoRevision,'state'=>'outcome_unknown','created_at'=>now(),'updated_at'=>now()]);
        },3);
        $result=$client->sendReservedOrderDraft($attempt,$a);
        $state=$result['status']==='ok'?'accepted_for_processing':'unconfirmed';
        DB::table('edm_order_send_requests')->where('attempt_id',$id)->where('account_revision',$a->revision)->update([
            'state'=>$state,'diagnostic'=>$result['diagnostic']??null,'updated_at'=>now()]);
        try {if ($archive) (new EdmOrderDocuments)->refresh($id,$client); else (new EdmSubmissionJournal)->reconcile($id,$client);}catch(\Throwable){}
        return $state;
    }

    private static function assertCurrentAmounts(\App\Models\Order $order,\App\Models\InvoicePreparation $draft): void
    {
        $fresh=(new InvoiceAmounts)->preview($order,$draft->shipping_rate);
        if (!$fresh['complete']||!hash_equals($draft->snapshot_hash,hash('sha256',json_encode($fresh,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))) {
            throw new DomainException('SEND_ORDER_SNAPSHOT_CHANGED');
        }
    }
}
