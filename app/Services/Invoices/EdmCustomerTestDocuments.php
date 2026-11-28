<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Models\InvoicePreparation;
use App\Models\Order;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Only sandbox order artifacts, not a fiscal invoice delivery mechanism. */
final class EdmCustomerTestDocuments
{
    private static function evidence(int $attemptId): array
    {
        [$account,$attempt,$draft,$order]=EdmOrderDocuments::context($attemptId);
        if ($attempt->profile!=='EARSIVFATURA'||!$order->user_id||$order->status==='cancelled'
            ||!in_array($attempt->last_lookup_state,['matched','matched_via_xml'],true)||!in_array($attempt->last_portal_state,['draft','send_succeeded'],true)
            ||!EdmArchiveOrderMetadata::verified($order,$account))
            throw new DomainException('CUSTOMER_TEST_DOCUMENT_SCOPE');
        $docs=DB::table('edm_order_documents')->where('attempt_id',$attemptId)
            ->where('account_revision',$account->revision)->where('invoice_id',$attempt->observed_invoice_number)
            ->whereIn('format',['xml','pdf'])->get()->keyBy('format');
        $checks=DB::table('edm_order_document_checks')->where('attempt_id',$attemptId)
            ->where('account_revision',$account->revision)->where('state','matched')->whereIn('format',['xml','pdf'])
            ->get()->keyBy('format');
        if ($docs->count()!==2||$checks->count()!==2) throw new DomainException('CUSTOMER_TEST_DOCUMENT_UNVERIFIED');
        $send=DB::table('edm_order_send_requests')->where('attempt_id',$attemptId)->where('account_revision',$account->revision)->first();
        if ($send) {
            if ($send->state!=='accepted_for_processing'||$attempt->last_portal_state!=='send_succeeded'||!$docs['xml']->signature_present)
                throw new DomainException('CUSTOMER_FINAL_TEST_DOCUMENT_UNVERIFIED');
        } elseif ($attempt->last_portal_state!=='draft'||$docs['xml']->signature_present)
            throw new DomainException('CUSTOMER_DRAFT_TEST_DOCUMENT_UNVERIFIED');
        return [$account,$attempt,$order,$docs];
    }

    public function share(int $attemptId,int $actor): void
    {
        DB::transaction(function()use($attemptId,$actor){
            EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            $attempt=EdmSubmissionAttempt::query()->findOrFail($attemptId);
            $draft=InvoicePreparation::query()->findOrFail($attempt->invoice_preparation_id);
            Order::query()->lockForUpdate()->findOrFail($draft->order_id);
            EdmSubmissionAttempt::query()->lockForUpdate()->findOrFail($attemptId);
            if (!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('CUSTOMER_TEST_DOCUMENT_ADMIN');
            [$account,$row,$order,$docs]=self::evidence($attemptId);
            // Verify both encrypted files and their digests before granting access.
            foreach (['xml','pdf'] as $format) EdmOrderDocuments::download($attemptId,$format);
            DB::table('edm_test_document_shares')->updateOrInsert(['attempt_id'=>$attemptId],[
                'order_id'=>$order->id,'customer_id'=>$order->user_id,'shared_by'=>$actor,
                'account_revision'=>$account->revision,'invoice_id'=>$row->observed_invoice_number,
                'xml_sha256'=>$docs['xml']->sha256,'pdf_sha256'=>$docs['pdf']->sha256,
                'shared_at'=>now(),'revoked_at'=>null,
            ]);
        },3);
    }

    public function revoke(int $attemptId,int $actor): void
    {
        if (!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('CUSTOMER_TEST_DOCUMENT_ADMIN');
        DB::table('edm_test_document_shares')->where('attempt_id',$attemptId)->whereNull('revoked_at')->update(['revoked_at'=>now()]);
    }

    private static function authorized(int $orderId,int $customerId): ?object
    {
        if (!EdmStoreScope::sandboxOrders()||EdmStoreScope::website()!==EdmSandboxSmokeFixture::STAGING_URL) return null;
        $share=DB::table('edm_test_document_shares')->where('order_id',$orderId)->where('customer_id',$customerId)->whereNull('revoked_at')->first();
        if (!$share) return null;
        try {
            [$account,$attempt,$order,$docs]=self::evidence($share->attempt_id);
            if ((int)$order->id!==$orderId||(int)$order->user_id!==$customerId||$share->account_revision!==$account->revision
                ||$share->invoice_id!==$attempt->observed_invoice_number
                ||!hash_equals($share->xml_sha256,$docs['xml']->sha256)
                ||!hash_equals($share->pdf_sha256,$docs['pdf']->sha256)) return null;
            return $share;
        } catch (\Throwable) {return null;}
    }

    public static function visible(int $orderId,int $customerId): bool
    {
        return self::authorized($orderId,$customerId)!==null;
    }

    public static function finalVisible(int $orderId,int $customerId): bool
    {
        $share=self::authorized($orderId,$customerId);
        return $share!==null&&EdmSubmissionAttempt::query()->whereKey($share->attempt_id)->where('last_portal_state','send_succeeded')->exists();
    }

    public static function download(int $orderId,int $customerId,string $format): array
    {
        abort_unless(in_array($format,['xml','pdf'],true),404);
        $share=self::authorized($orderId,$customerId);
        abort_unless($share,404);
        $file=EdmOrderDocuments::download($share->attempt_id,$format);
        abort_unless(hash_equals($format==='xml'?$share->xml_sha256:$share->pdf_sha256,hash('sha256',$file['bytes'])),404);
        $file['final']=EdmSubmissionAttempt::query()->whereKey($share->attempt_id)->where('last_portal_state','send_succeeded')->exists();
        return $file;
    }
}
