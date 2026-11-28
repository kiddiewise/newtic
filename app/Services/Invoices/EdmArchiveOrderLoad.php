<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Models\InvoicePreparation;
use App\Models\Order;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Manual sandbox draft load only, initially for explicitly synthetic anonymous orders. */
final class EdmArchiveOrderLoad
{
    public static function ready(?EdmSetting $account): bool
    {
        if (!EdmStoreScope::sandboxOrders()||EdmStoreScope::website()!==EdmSandboxSmokeFixture::STAGING_URL
            ||!$account?->configured()||!$account->revision||$account->probe_status!=='ok') return false;
        $trial=DB::table('edm_sandbox_trials')->where('uuid',EdmArchiveSmokeFixture::UUID)
            ->where('account_revision',$account->revision)->where('load_status','draft_acknowledged')
            ->whereIn('status_query',['matched','matched_via_xml'])->where('xml_query','matched')->where('pdf_query','matched')->first();
        return $trial && preg_match('/^[A-Z0-9]{3}[0-9]{13}$/D',$trial->allocated_invoice_id??'')
            && DB::table('edm_sandbox_documents')->where('uuid',$trial->uuid)
                ->where('account_revision',$account->revision)->where('invoice_id',$trial->allocated_invoice_id)
                ->whereIn('format',['xml','pdf'])->distinct()->count('format')===2;
    }

    public static function fields(string $uuid,string $xml,array $header,string $series): array
    {
        $details=$header['INTERNETSALESDETAILS'];
        unset($details['odemeTarihiSpecified']);
        $details['odemeTarihi']=substr($details['odemeTarihi'],0,10);
        $details['gonderiBilgileri']['gonderimTarihi']=substr($details['gonderiBilgileri']['gonderimTarihi'],0,10);
        $carrier=$details['gonderiBilgileri']['gonderiTasiyan']['tuzelKisi'];
        $details['gonderiBilgileri']['gonderiTasiyan']['tuzelKisi']=['vkn'=>$carrier['VKN'],'unvan'=>$carrier['unvan']];
        $f=EdmSandboxSmokeFixture::class;
        $email=EdmArchiveSmokeFixture::EMAIL;
        return ['INVOICE'=>['UUID'=>$uuid,'ID'=>UblSaleCandidate::EDM_SERIAL_SENTINEL,'HEADER'=>[
            'SENDER'=>$f::IDENTIFIER,'RECEIVER'=>'11111111111','FROM'=>$f::GB,'TO'=>$email,
            'INTERNETSALES'=>'true','EARCHIVE'=>'true','INTERNETSALESDETAILS'=>$details,
            'INVOICESERIAL_REQUESTED'=>$series,'EARCHIVE_REPORT_SENDDATE'=>'0001-01-01','CANCEL_EARCHIVE_REPORT_SENDDATE'=>'0001-01-01',
        ],'CONTENT'=>base64_encode($xml)],
            'SENDER'=>['vkn'=>$f::IDENTIFIER,'alias'=>$f::GB],
            'RECEIVER'=>['vkn'=>'11111111111','alias'=>$email],'GENERATEINVOICEIDONLOAD'=>'true'];
    }

    public function submit(int $orderId,int $actor,array $sellerDetails,EdmTestClient $client,?string $autoRevision=null,?string $autoDigest=null): array
    {
        if (DB::transactionLevel()!==0) throw new DomainException('ARCHIVE_ORDER_TRANSACTION');
        $a=EdmSetting::query()->find(1);
        if (!self::ready($a)||!\App\Models\User::query()->whereKey($actor)->where('is_admin',true)->exists())
            throw new DomainException('ARCHIVE_ORDER_NOT_READY');
        $order=Order::query()->findOrFail($orderId);
        $row=DB::table('edm_archive_order_metadata')->where('order_id',$orderId)->first();
        if (!$row||!EdmArchiveOrderMetadata::verified($order,$a)||$row->buyer_classification!=='archive_test_anonymous'
            ||DB::table('invoice_preparations')->where('order_id',$orderId)->exists()
            ||DB::table('invoice_dispatch_requests')->where('order_id',$orderId)->exists())
            throw new DomainException('ARCHIVE_ORDER_METADATA_UNVERIFIED');
        if ($autoRevision!==null) EdmArchiveAutomation::assertClaim($order,$a,$autoRevision,$autoDigest??'');
        $meta=json_decode(Crypt::decryptString($row->metadata_ciphertext),true,512,JSON_THROW_ON_ERROR);
        if (($meta['seller_id']??null)!==EdmSandboxSmokeFixture::IDENTIFIER||($meta['synthetic_anonymous']??null)!==true)
            throw new DomainException('ARCHIVE_ORDER_TEST_IDENTITY');
        $p=(new EdmOrderArchivePreflight)->inspect($order,$a,$client,$meta['seller_id'],true,$meta+['confirm_metadata'=>true]);
        if ($p['type']!=='archive_test_anonymous'||!$p['internet_details_prepared']||$p['checks']['amounts']!=='ok'
            ||$p['checks']['recipient_details']!=='ok'||$p['checks']['payment_evidence']!=='ok'||!in_array($row->series,$p['series'],true))
            throw new DomainException('ARCHIVE_ORDER_PREFLIGHT');
        $company=$client->company($a->username,$a->password,$meta['seller_id']);
        $s=EdmArchiveSeriesReadiness::inspect($company,(int)now('Europe/Istanbul')->format('Y'));
        if (!in_array($row->series,$s['series'],true)||($company['data']['gb']??null)!==EdmSandboxSmokeFixture::GB
            ||($company['data']['unreadable_series']??99)>1||!is_string($company['data']['title']??null))
            throw new DomainException('ARCHIVE_ORDER_ROUTE');
        $sellerDetails['name']=$company['data']['title'];
        $r=(new EdmArchiveOrderCandidate)->reserve($orderId,$sellerDetails,[
            'revision'=>$a->revision,'metadata_digest'=>hash('sha256',$row->metadata_ciphertext),'series'=>$row->series,'actor'=>$actor,'automation_revision'=>$autoRevision,
        ]);
        return $client->loadReservedArchiveOrder($r['attempt_id']);
    }

    /** Verify immutable context before claiming the only transport attempt. */
    public static function transport(int $attemptId): array
    {
        if (DB::transactionLevel()!==0) throw new DomainException('ARCHIVE_ORDER_TRANSACTION');
        return DB::transaction(function()use($attemptId){
            $a=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            $row=DB::table('edm_archive_order_loads')->where('attempt_id',$attemptId)->first();
            if (!$row||!self::ready($a)||$row->account_revision!==$a->revision||$row->state!=='reserved_unknown'
                ||$row->issue_date!==now('Europe/Istanbul')->toDateString()) throw new DomainException('ARCHIVE_ORDER_TRANSPORT_SCOPE');
            $order=Order::query()->lockForUpdate()->findOrFail($row->order_id);
            $meta=DB::table('edm_archive_order_metadata')->where('order_id',$order->id)->lockForUpdate()->first();
            $attempt=EdmSubmissionAttempt::query()->lockForUpdate()->findOrFail($attemptId);
            $draft=InvoicePreparation::query()->lockForUpdate()->findOrFail($attempt->invoice_preparation_id);
            if (!$meta||!EdmArchiveOrderMetadata::verified($order,$a)||!hash_equals($row->metadata_digest,hash('sha256',$meta->metadata_ciphertext))
                ||$attempt->profile!=='EARSIVFATURA'||$attempt->account_revision!==$a->revision
                ||$attempt->uuid!==$draft->uuid||$draft->order_id!==$order->id||$attempt->last_load_result!==null)
                throw new DomainException('ARCHIVE_ORDER_TRANSPORT_CHANGED');
            if ($row->automation_revision!==null) EdmArchiveAutomation::assertClaim($order,$a,$row->automation_revision,$row->metadata_digest);
            $json=Crypt::decryptString($row->payload_ciphertext);
            if (!hash_equals($attempt->payload_sha256,hash('sha256',$json))) throw new DomainException('ARCHIVE_ORDER_PAYLOAD_DIGEST');
            $fields=json_decode($json,true,512,JSON_THROW_ON_ERROR);
            if (($fields['INVOICE']['UUID']??null)!==$attempt->uuid||($fields['INVOICE']['HEADER']['INVOICESERIAL_REQUESTED']??null)!==$row->series)
                throw new DomainException('ARCHIVE_ORDER_PAYLOAD_ID');
            $count=DB::table('edm_archive_order_loads')->where('id',$row->id)->where('state','reserved_unknown')
                ->update(['state'=>'transport_started','updated_at'=>now()]);
            if ($count!==1) throw new DomainException('ARCHIVE_ORDER_ALREADY_STARTED');
            return [$a,$attempt,$row,$fields];
        },3);
    }
}
