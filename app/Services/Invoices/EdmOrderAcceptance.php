<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use DomainException;

/** Real EDM sandbox only; no checkout, inventory, gateway charge or real customer. */
final class EdmOrderAcceptance
{
    private const KEY='archive-order-acceptance-v1';
    private const NUMBER='NEWTIC-EDM-ACCEPTANCE-01';
    private const CONFIRM='RUN-ONE-ISOLATED-ARCHIVE-ORDER';
    private const SELLER=['address'=>'NEWTIC sentetik kabul test adresi','district'=>'Esenler','city'=>'İstanbul','tax_office'=>'Esenler'];

    private static function account(): EdmSetting
    {
        $a=EdmSetting::query()->find(1);
        if (!EdmOrderSend::archiveReady($a)||EdmStoreScope::website()!==EdmSandboxSmokeFixture::STAGING_URL)
            throw new DomainException('ACCEPTANCE_SCOPE');
        return $a;
    }

    public function run(string $confirmation,EdmTestClient $client): array
    {
        if (PHP_SAPI!=='cli'||$confirmation!==self::CONFIRM||DB::transactionLevel()!==0)
            throw new DomainException('ACCEPTANCE_CONFIRMATION');
        $a=self::account();
        // Existing trial never resumes a mutation, including after a crash.
        if (DB::table('edm_order_acceptance_trials')->where('trial_key',self::KEY)->exists()) return $this->observe($client);
        $trial=DB::transaction(function()use($a){
            $current=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            if (!$current||$current->revision!==$a->revision||!EdmOrderSend::archiveReady($current))
                throw new DomainException('ACCEPTANCE_ACCOUNT_CHANGED');
            if (DB::table('edm_order_acceptance_trials')->where('trial_key',self::KEY)->exists()
                ||Order::query()->where('order_number',self::NUMBER)->exists()) throw new DomainException('ACCEPTANCE_ALREADY_RESERVED');
            // Use the existing sole administrator as the authorization anchor,
            // not as evidence that a person clicked an admin screen.
            $actors=User::query()->where('is_admin',true)->limit(2)->pluck('id');
            if ($actors->count()!==1) throw new DomainException('ACCEPTANCE_ADMIN_AMBIGUOUS');
            $number=DB::table('edm_sandbox_trials')->where('uuid',EdmArchiveSmokeFixture::UUID)->where('account_revision',$a->revision)->value('allocated_invoice_id');
            if (!is_string($number)||substr($number,3,4)!==now('Europe/Istanbul')->format('Y')) throw new DomainException('ACCEPTANCE_SERIES_YEAR');
            $series=substr($number,0,3);
            $order=Order::create(['order_number'=>self::NUMBER,'checkout_token'=>(string)Str::uuid(),
                'customer_name'=>'Sentetik Alıcı','customer_email'=>EdmArchiveSmokeFixture::EMAIL,'phone'=>'00000000000',
                'address_label'=>'Test','city'=>'İstanbul','district'=>'Esenler','street_address'=>'NEWTIC sentetik kabul test adresi',
                'invoice_type'=>'individual','payment_method'=>'paytr','status'=>'completed','subtotal_cents'=>120,
                'shipping_cents'=>0,'total_cents'=>120,'currency'=>'TRY','is_test'=>true,'placed_at'=>now(),
                'order_note'=>'EDM sentetik kabul provası; gerçek ödeme, stok veya kargo işlemi yapılmadı.']);
            $order->items()->create(['product_name'=>'NEWTIC sentetik kabul testi','sku'=>'NEWTIC-EDM-TEST','quantity'=>1,
                'unit_price_cents'=>120,'line_total_cents'=>120,'vat_rate'=>20]);
            // Local synthetic evidence only: no PayTR connection or callback.
            $order->paytrAttempts()->create(['merchant_oid'=>'NEWTICEDMACCEPTANCE01','amount_cents'=>120,'paid_total_cents'=>120,
                'currency'=>'TRY','status'=>'success','is_test'=>true,'reconciliation_result'=>'callback_success','processed_at'=>now()]);
            DB::table('edm_order_acceptance_trials')->insert(['trial_key'=>self::KEY,'account_revision'=>$a->revision,
                'order_id'=>$order->id,'actor_id'=>$actors->first(),'series'=>$series,'state'=>'reserved',
                'created_at'=>now(),'updated_at'=>now()]);
            return DB::table('edm_order_acceptance_trials')->where('trial_key',self::KEY)->first();
        },3);
        $state='blocked';$diagnostic=null;
        try {
            $order=Order::findOrFail($trial->order_id);
            $date=now('Europe/Istanbul')->toDateString();
            (new EdmArchiveOrderMetadata)->confirm($order,$a,$client,(int)$trial->actor_id,EdmSandboxSmokeFixture::IDENTIFIER,$trial->series,true,[
                'confirm_metadata'=>true,'payment_date'=>$date,'dispatch_date'=>$date,
                'carrier_vkn'=>EdmSandboxSmokeFixture::IDENTIFIER,'carrier_title'=>'NEWTIC sentetik taşıyıcı (gerçek sevk yok)',
            ]);
            $this->record($a,'load_started');
            $load=(new EdmArchiveOrderLoad)->submit($order->id,(int)$trial->actor_id,self::SELLER,$client);
            if ($load['load_status']!=='draft_acknowledged') {
                $this->record($a,'load_unconfirmed',$load['diagnostic']??null);
                return $this->observe($client);
            }
            $this->record($a,'draft_acknowledged');
            $this->record($a,'send_started');
            $result=(new EdmOrderSend)->submit($load['attempt_id'],(int)$trial->actor_id,$client);
            $state=$result==='accepted_for_processing'?'send_accepted':'send_unconfirmed';
        } catch(\Throwable $e) {
            $state=DB::table('edm_order_send_requests as s')->join('edm_archive_order_loads as l','l.attempt_id','=','s.attempt_id')->where('l.order_id',$trial->order_id)->exists()?'send_unconfirmed':
                (DB::table('edm_archive_order_loads')->where('order_id',$trial->order_id)->exists()?'load_unconfirmed':'blocked');
            $diagnostic=$e instanceof DomainException?$e->getMessage():'ACCEPTANCE_UNCONFIRMED';
        }
        $this->record($a,$state,$diagnostic);
        return $this->observe($client);
    }

    private function record(EdmSetting $a,string $state,?string $diagnostic=null): void
    {
        DB::table('edm_order_acceptance_trials')->where('trial_key',self::KEY)->where('account_revision',$a->revision)->update([
            'state'=>$state,'diagnostic'=>is_string($diagnostic)&&preg_match('/^(?:(?:Lookup|Login|Logout): )?[A-Z0-9_]{1,80}$/D',$diagnostic)?$diagnostic:null,'updated_at'=>now()]);
    }

    public function observe(EdmTestClient $client): array
    {
        $a=self::account();
        $trial=DB::table('edm_order_acceptance_trials')->where('trial_key',self::KEY)->where('account_revision',$a->revision)->first();
        if (!$trial) return ['state'=>'no_trial','automatic_retry'=>false];
        $order=Order::query()->whereKey($trial->order_id)->where('order_number',self::NUMBER)->where('is_test',true)->first();
        if (!$order) throw new DomainException('ACCEPTANCE_ORDER_SCOPE');
        $load=DB::table('edm_archive_order_loads')->where('order_id',$order->id)->where('account_revision',$a->revision)->first();
        $attempt=$load?EdmSubmissionAttempt::query()->find($load->attempt_id):null;
        if ($attempt&&$attempt->last_load_result==='draft_acknowledged') {
            try {(new EdmOrderDocuments)->refresh($attempt->id,$client);}catch(\Throwable){}
            $attempt->refresh();
        }
        $checks=$attempt?DB::table('edm_order_document_checks')->where('attempt_id',$attempt->id)->where('account_revision',$a->revision)->pluck('state','format'):collect();
        $signed=$attempt&&DB::table('edm_order_documents')->where('attempt_id',$attempt->id)->where('account_revision',$a->revision)->where('format','xml')->where('signature_present',true)->exists();
        $send=$attempt?DB::table('edm_order_send_requests')->where('attempt_id',$attempt->id)->where('account_revision',$a->revision)->first():null;
        $verification=['state'=>'unsigned','signature_verified'=>false];
        if ($signed&&($checks['xml']??null)==='matched') {
            try {$verification=(new EdmSignatureVerifier)->verify(EdmOrderDocuments::download($attempt->id,'xml')['bytes']);}catch(\Throwable){$verification=['state'=>'unconfirmed','signature_verified'=>false];}
        }
        return ['state'=>$trial->state,'diagnostic'=>$trial->diagnostic,'load'=>$attempt?->last_load_result??'not_started',
            'send'=>$send?->state??'not_started','portal'=>$attempt?->last_portal_state??'unknown',
            'xml'=>$checks['xml']??'unconfirmed','pdf'=>$checks['pdf']??'unconfirmed','signature_present'=>(bool)$signed,
            'signature_verified'=>$verification['signature_verified'],'signature_check_state'=>$verification['state'],'fiscal_success_confirmed'=>false,'automatic_retry'=>false];
    }
}
