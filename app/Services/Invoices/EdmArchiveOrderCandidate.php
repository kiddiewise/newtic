<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\InvoicePreparation;
use App\Models\Order;
use App\Support\InvoiceBuyerIdentifier;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Local-only unsigned technical document. Never reserves a fiscal ID or calls EDM. */
final class EdmArchiveOrderCandidate
{
    public function build(int $orderId, array $sellerDetails): array
    {
        return $this->generate($orderId,$sellerDetails,null);
    }

    /** Internal reservation. Fresh provider evidence must match the locked local record. */
    public function reserve(int $orderId,array $sellerDetails,array $evidence): array
    {
        return $this->generate($orderId,$sellerDetails,$evidence);
    }

    private function generate(int $orderId,array $sellerDetails,?array $evidence): array
    {
        return DB::transaction(function () use ($orderId,$sellerDetails,$evidence) {
            $account=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            $order=Order::query()->lockForUpdate()->findOrFail($orderId);
            $row=DB::table('edm_archive_order_metadata')->where('order_id',$orderId)->lockForUpdate()->first();
            if (!$account||!$account->configured()||!$row||!EdmArchiveOrderMetadata::verified($order,$account)
                ||!InvoiceDispatch::eligible()->whereKey($orderId)->exists()
                ||DB::table('invoice_preparations')->where('order_id',$orderId)->exists()
                ||DB::table('invoice_dispatch_requests')->where('order_id',$orderId)->exists())
                throw new DomainException('ARCHIVE_CANDIDATE_UNVERIFIED');
            $metadata=json_decode(Crypt::decryptString($row->metadata_ciphertext),true,512,JSON_THROW_ON_ERROR);
            if (!is_array($metadata)||!in_array($row->buyer_classification,['archive_candidate','archive_test_anonymous'],true)
                ||($metadata['synthetic_anonymous']??null)!==($row->buyer_classification==='archive_test_anonymous'))
                throw new DomainException('ARCHIVE_CANDIDATE_METADATA');
            $provider=$evidence!==null;
            $merchant=EdmMerchantProfile::current($account);
            if ($provider && (!EdmArchiveOrderLoad::ready($account)
                ||$evidence['revision']!==$account->revision
                ||!hash_equals($evidence['metadata_digest'],hash('sha256',$row->metadata_ciphertext))
                ||$evidence['series']!==$row->series
                ||!\App\Models\User::query()->whereKey($evidence['actor'])->where('is_admin',true)->exists()
                ||$metadata['seller_id']!==($merchant['seller']['identifier']??EdmSandboxSmokeFixture::IDENTIFIER)
                ||($merchant&&$row->series!==$merchant['archive_series'])
                ))
                throw new DomainException('ARCHIVE_ORDER_EVIDENCE_CHANGED');
            if ($provider&&($evidence['automation_revision']??null)!==null)
                EdmArchiveAutomation::assertClaim($order,$account,$evidence['automation_revision'],$evidence['metadata_digest']);
            $anonymous=$metadata['synthetic_anonymous'];
            $buyerId=InvoiceBuyerIdentifier::resolve($order,$anonymous);
            if (($buyerId==='11111111111')!==$anonymous) throw new DomainException('ARCHIVE_CANDIDATE_BUYER');
            $seller=$provider&&$merchant?$merchant['seller']:['identifier'=>$metadata['seller_id']]+$sellerDetails;
            $buyer=['identifier'=>$buyerId,'address'=>$order->street_address,'city'=>$order->city,
                'district'=>$order->district,'email'=>$provider?EdmArchiveSmokeFixture::EMAIL:$order->customer_email];
            if (strlen($buyerId)===10) {
                $buyer['name']=$order->company_title;
                $buyer['tax_office']=$order->tax_office;
            } else {
                $names=preg_split('/\s+/u',trim((string)$order->customer_name),-1,PREG_SPLIT_NO_EMPTY);
                if (!is_array($names)||count($names)<2) throw new DomainException('ARCHIVE_CANDIDATE_BUYER_NAME');
                $buyer['last_name']=array_pop($names);
                $buyer['first_name']=implode(' ',$names);
            }
            $rate=$account->shipping_vat_rate===null?null:(int)$account->shipping_vat_rate;
            $snapshot=(new InvoiceAmounts)->preview($order,$rate);
            InvoiceSnapshotRules::validate($snapshot);
            $draft=new InvoicePreparation(['uuid'=>(string)Str::uuid(),'gross_cents'=>$snapshot['gross_cents'],
                'shipping_rate'=>$order->shipping_cents>0?$rate:null,'amounts'=>$snapshot,
                'snapshot_hash'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]);
            $tz=new \DateTimeZone('Europe/Istanbul');
            $date=now('Europe/Istanbul')->toDateString();
            $paid=new \DateTimeImmutable($metadata['payment_date'].'T00:00:00',$tz);
            $dispatch=new \DateTimeImmutable($metadata['dispatch_date'].'T00:00:00',$tz);
            $method=$order->payment_method==='paytr'?'ODEMEARACISI':'EFT/HAVALE';
            $candidate=(new UblSaleCandidate(new InvoicePreparationXml))->archive($draft,$seller,$buyer,$date,
                $order->order_number,$order->placed_at->copy()->timezone($tz)->toDateString(),$row->website,
                $method,$method==='ODEMEARACISI'?'PAYTR':null,$paid,$dispatch,$metadata['carrier_vkn'],
                $metadata['carrier_title'],$row->series,$anonymous,$provider);
            if ($provider) {
                $fields=EdmArchiveOrderLoad::fields($draft->uuid,$candidate['xml'],$candidate['header'],$row->series,$buyerId,$merchant);
                $json=json_encode($fields,JSON_THROW_ON_ERROR);
                if (strlen($json)>2*1024*1024) throw new DomainException('ARCHIVE_ORDER_PAYLOAD_SIZE');
                $draft->order_id=$order->id;
                $draft->save();
                $attempt=new \App\Models\EdmSubmissionAttempt();
                $attempt->forceFill(['invoice_preparation_id'=>$draft->id,'uuid'=>$draft->uuid,
                    'account_revision'=>$account->revision,'profile'=>'EARSIVFATURA',
                    'payload_sha256'=>hash('sha256',$json),'state'=>'outcome_unknown'])->save();
                DB::table('edm_archive_order_loads')->insert([
                    'order_id'=>$order->id,'attempt_id'=>$attempt->id,'requested_by'=>$evidence['actor'],
                    'account_revision'=>$account->revision,'series'=>$row->series,'issue_date'=>$date,
                    'metadata_digest'=>$evidence['metadata_digest'],'automation_revision'=>$evidence['automation_revision']??null,'payload_ciphertext'=>Crypt::encryptString($json),
                    'state'=>'reserved_unknown','created_at'=>now(),'updated_at'=>now(),
                ]);
                return ['attempt_id'=>$attempt->id,'uuid'=>$draft->uuid,'submission_allowed'=>false];
            }
            return ['xml'=>$candidate['xml'],'uuid'=>$draft->uuid,'gross_cents'=>$snapshot['gross_cents'],
                'sha256'=>hash('sha256',$candidate['xml']),'submission_allowed'=>false];
        },3);
    }
}
