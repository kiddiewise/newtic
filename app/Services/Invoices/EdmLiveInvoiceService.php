<?php
namespace App\Services\Invoices;

use App\Models\EdmLiveAccount;
use App\Models\InvoicePreparation;
use App\Models\Order;
use App\Models\User;
use App\Support\InvoiceBuyerIdentifier;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class EdmLiveInvoiceService
{
    private static function admin(int $actor): void {
        if (!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('LIVE_ADMIN_REQUIRED');
    }
    private static function order(int $id): Order {
        $o=InvoiceDispatch::eligible()->where('is_test',false)->find($id);
        if (!$o||!$o->placed_at) throw new DomainException('LIVE_PAID_ORDER_REQUIRED');
        if ($o->payment_method==='paytr') {
            $p=$o->paytrAttempts()->where('is_test',false)->where('status','success')->get();
            if ($p->count()!==1||!in_array($p->first()->reconciliation_result,['callback_success','paid'],true)||!$p->first()->processed_at)
                throw new DomainException('LIVE_PAYMENT_UNVERIFIED');
        } elseif ($o->paymentNotifications()->where('status','verified')->whereNotNull('reviewed_at')->count()!==1) throw new DomainException('LIVE_PAYMENT_UNVERIFIED');
        return $o;
    }
    private static function digest(Order $o,InvoicePreparation $draft): string {
        $fresh=(new InvoiceAmounts)->preview($o,$draft->shipping_rate);
        if (!hash_equals($draft->snapshot_hash,hash('sha256',json_encode($fresh,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))) throw new DomainException('LIVE_AMOUNTS_CHANGED');
        return hash_hmac('sha256',json_encode([$o->id,$o->order_number,$o->placed_at->toIso8601String(),$o->invoice_type,$o->billing_tckn,
            $o->tax_number,$o->company_title,$o->tax_office,$o->customer_name,$o->customer_email,$o->street_address,$o->district,$o->city,
            $o->payment_method,$draft->snapshot_hash],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
    }
    private static function payload(object $row): array {
        $json=Crypt::decryptString($row->payload);
        if (!hash_equals($row->payload_digest,hash('sha256',$json))) throw new DomainException('LIVE_PAYLOAD_CHANGED');
        return json_decode($json,true,512,JSON_THROW_ON_ERROR);
    }
    private static function context(int $id,bool $active=true): array {
        $a=EdmLiveConfiguration::account($active);
        $row=DB::table('edm_live_invoices')->where('id',$id)->where('account_revision',$a->revision)->where('website',$a->website)->first();
        if (!$row) throw new DomainException('LIVE_INVOICE_SCOPE');
        return [$a,$row,InvoicePreparation::query()->findOrFail($row->invoice_preparation_id),self::payload($row)];
    }
    private static function classify(Order $o,EdmLiveAccount $a,EdmTestClient $client,?string $alias,bool $anonymous=false): array {
        // Explicitly confirmed non-taxpayer consumer only; never replace a supplied identity.
        $id=InvoiceBuyerIdentifier::resolve($o,$anonymous);
        $fallback=$id==='11111111111';
        if (!preg_match('/^[0-9]{10,11}$/D',$id)||($fallback&&(!$anonymous||$o->invoice_type!=='individual'||filled($o->billing_tckn)))) throw new DomainException('LIVE_BUYER_ID');
        if (strlen($id)===11&&!$fallback) {
            $invalid=false;(new \App\Rules\TurkishIdentityNumber)->validate('identifier',$id,function()use(&$invalid){$invalid=true;});
            if ($invalid) throw new DomainException('LIVE_BUYER_ID');
        }
        $r=$fallback?null:$client->taxpayer($a->username,$a->password,$id);
        $type=$fallback?'archive_candidate':EdmOrderArchivePreflight::documentType($r);
        $buyer=['identifier'=>$id,'address'=>$o->street_address,'district'=>$o->district,'city'=>$o->city];
        if (strlen($id)===10) $buyer+=['name'=>$o->company_title,'tax_office'=>$o->tax_office];
        else {
            $names=preg_split('/\s+/u',trim((string)$o->customer_name),-1,PREG_SPLIT_NO_EMPTY);
            if (count($names)<2) throw new DomainException('LIVE_BUYER_NAME');
            $buyer+=['last_name'=>array_pop($names),'first_name'=>implode(' ',$names)];
        }
        foreach($buyer as $v) if (!is_string($v)||trim($v)==='') throw new DomainException('LIVE_BUYER_DETAILS');
        if ($type==='einvoice') {
            $aliases=array_values(array_unique($r['data']['aliases']));
            if (!$alias&&count($aliases)===1) $alias=$aliases[0];
            if (!$alias||!in_array($alias,$aliases,true)||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$alias)) throw new DomainException('LIVE_RECIPIENT_ALIAS_REQUIRED');
            return ['profile'=>'TEMELFATURA','buyer'=>$buyer,'alias'=>$alias,'kind'=>'einvoice'];
        }
        if ($type!=='archive_candidate') throw new DomainException('LIVE_TAXPAYER_UNVERIFIED');
        $email=trim((string)$o->customer_email);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)||preg_match('/\.(invalid|test|example|localhost)$/i',$email)) throw new DomainException('LIVE_BUYER_EMAIL');
        return ['profile'=>'EARSIVFATURA','buyer'=>$buyer+['email'=>$email],'alias'=>$email,'kind'=>'archive'];
    }
    public function load(int $id,int $actor,array $input): array {
        self::admin($actor);
        if (DB::transactionLevel()!==0) throw new DomainException('LIVE_TRANSACTION');
        $a=EdmLiveConfiguration::account();
        $o=self::order($id);
        if (DB::table('edm_live_invoices')->where('order_id',$id)->exists()) throw new DomainException('LIVE_INVOICE_EXISTS');
        $client=EdmTestClient::live($a->endpoint);
        $p=$a->profile;
        $route=self::classify($o,$a,$client,$input['alias']??null,(bool)($input['confirm_anonymous_consumer']??false));
        $series=$p[$route['kind'].'_series']??null;
        EdmMerchantProfile::assertCompany($client->company($a->username,$a->password,$p['seller']['identifier']),$p,$route['kind']);
        $rate=$o->shipping_cents>0?(isset($input['shipping_rate'])?(int)$input['shipping_rate']:null):null;
        $date=now('Europe/Istanbul')->toDateString();
        $metadata=[];
        if ($route['kind']==='archive') {
            if (!in_array($o->status,['shipped','out_for_delivery','completed'],true)||!($input['confirm_metadata']??false)) throw new DomainException('LIVE_ARCHIVE_METADATA_REQUIRED');
            $paid=$o->payment_method==='paytr'?$o->paytrAttempts()->where('is_test',false)->where('status','success')->first()->processed_at:$o->paymentNotifications()->where('status','verified')->first()->reviewed_at;
            foreach(['payment_date','dispatch_date'] as $k) {
                $v=$input[$k]??'';
                $d=\Carbon\CarbonImmutable::createFromFormat('!Y-m-d',$v,'Europe/Istanbul');
                if (!$d||$d->toDateString()!==$v||$v<$o->placed_at->copy()->timezone('Europe/Istanbul')->toDateString()||$v>$date) throw new DomainException('LIVE_ARCHIVE_DATE');
                $metadata[$k]=$v;
            }
            if ($metadata['payment_date']>$paid->copy()->timezone('Europe/Istanbul')->toDateString()) throw new DomainException('LIVE_ARCHIVE_PAYMENT_DATE');
            $metadata['anonymous_consumer']=$route['buyer']['identifier']==='11111111111';
            $metadata['carrier_vkn']=$input['carrier_vkn']??'';$metadata['carrier_title']=$input['carrier_title']??'';
        }
        $row=DB::transaction(function()use($a,$o,$actor,$route,$rate,$series,$p,$metadata,$date){
            $current=EdmLiveAccount::query()->whereKey(1)->lockForUpdate()->first();
            if (!$current||!$current->active||$current->revision!==$a->revision||config('newtic.checkout_test_mode',true)||EdmStoreScope::website()!==$a->website) throw new DomainException('LIVE_ACCOUNT_CHANGED');
            $locked=Order::query()->lockForUpdate()->findOrFail($o->id);
            self::order($locked->id);
            if (DB::table('edm_live_invoices')->where('order_id',$o->id)->exists()
                ||DB::table('invoice_dispatch_requests')->where('order_id',$o->id)->exists()
                ||DB::table('edm_archive_order_metadata')->where('order_id',$o->id)->exists()
                ||DB::table('invoice_preparations as p')->join('edm_submission_attempts as s','s.invoice_preparation_id','=','p.id')->where('p.order_id',$o->id)->exists())
                throw new DomainException('LIVE_INVOICE_EXISTS');
            $draft=app(InvoicePreparationService::class)->prepare($locked,$rate);
            if (self::digest($o,$draft)!==self::digest($locked,$draft)) throw new DomainException('LIVE_ORDER_CHANGED');
            if ($route['kind']==='einvoice') {
                if (!is_string($a->template)||!hash_equals($p['template_sha256'],hash('sha256',$a->template))) throw new DomainException('LIVE_TEMPLATE_CHANGED');
                $fields=EdmOrderDraftPayload::fields($draft,$date,$a->template,$locked,['buyer'=>$route['buyer'],'alias'=>$route['alias'],'merchant'=>$p],true);
            } else {
                $tz=new \DateTimeZone('Europe/Istanbul');
                $method=$locked->payment_method==='paytr'?'ODEMEARACISI':'EFT/HAVALE';
                $candidate=(new UblSaleCandidate(new InvoicePreparationXml))->archive($draft,$p['seller'],$route['buyer'],$date,
                    $locked->order_number,$locked->placed_at->copy()->timezone($tz)->toDateString(),$a->website,$method,$method==='ODEMEARACISI'?'PAYTR':null,
                    new \DateTimeImmutable($metadata['payment_date'].'T00:00:00',$tz),new \DateTimeImmutable($metadata['dispatch_date'].'T00:00:00',$tz),
                    $metadata['carrier_vkn'],$metadata['carrier_title'],$series,$metadata['anonymous_consumer'],true,true);
                $fields=EdmArchiveOrderLoad::fields($draft->uuid,$candidate['xml'],$candidate['header'],$series,$route['buyer']['identifier'],$p,$route['alias']);
            }
            $json=json_encode(['fields'=>$fields,'metadata'=>$metadata],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if (strlen($json)>2*1024*1024) throw new DomainException('LIVE_PAYLOAD_SIZE');
            $invoice=DB::table('edm_live_invoices')->insertGetId(['order_id'=>$locked->id,'customer_id'=>$locked->user_id,'invoice_preparation_id'=>$draft->id,
                'uuid'=>$draft->uuid,'account_revision'=>$a->revision,'website'=>$a->website,'profile'=>$route['profile'],'series'=>$series,
                'issue_date'=>$date,'load_state'=>'transport_started','payload_digest'=>hash('sha256',$json),'payload'=>Crypt::encryptString($json),
                'order_digest'=>self::digest($locked,$draft),'requested_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return DB::table('edm_live_invoices')->where('id',$invoice)->first();
        },3);
        $r=$client->liveLoad($a,self::payload($row)['fields'],$row->uuid,$series,(int)substr($date,0,4),fn()=>self::guard($row,'load_state','transport_started'));
        $ok=($r['status']??null)==='ok'&&($r['data']['draft_acknowledged']??false)===true;
        DB::table('edm_live_invoices')->where('id',$row->id)->where('load_state','transport_started')->update([
            'load_state'=>$ok?'draft_acknowledged':'unconfirmed','invoice_number'=>$ok?$r['data']['allocated_invoice_id']:null,
            'diagnostic'=>self::diagnostic($r),'updated_at'=>now()]);
        return ['id'=>$row->id,'accepted'=>$ok];
    }
    private static function guard(object $row,string $column,string $state): void {
        [$a,$fresh,$draft]=self::context($row->id);
        $order=self::order($row->order_id);
        if ($fresh->$column!==$state||$fresh->account_revision!==$row->account_revision||$fresh->payload_digest!==$row->payload_digest
            ||!hash_equals($fresh->order_digest,self::digest($order,$draft))
            ||($column==='load_state'&&$fresh->issue_date!==now('Europe/Istanbul')->toDateString())) throw new DomainException('LIVE_TRANSPORT_CONTEXT_CHANGED');
    }
    private static function diagnostic(array $r): ?string {
        $d=$r['diagnostic']??null;
        return is_string($d)&&preg_match('/^(?:(?:Login|Lookup|Logout): )?[A-Z0-9_]{1,80}$/D',$d)?$d:null;
    }
    public function refresh(int $id): array {
        [$a,$row,$draft,$payload]=self::context($id,false);
        $client=EdmTestClient::live($a->endpoint);
        $status=$client->liveStatus($a,$row);
        if (!$row->invoice_number) {
            $number=$status['data']['invoice_number']??null;
            if (($status['status']??null)!=='ok'||!is_string($number)||!preg_match('/^'.preg_quote($row->series,'/').substr($row->issue_date,0,4).'[0-9]{9}$/D',$number)) throw new DomainException('LIVE_NUMBER_UNCONFIRMED');
            $row->invoice_number=$number; // provisional until exact artifacts corroborate
        }
        $portal=($status['status']??null)==='ok'&&($status['data']['invoice_number']??null)===$row->invoice_number?$status['data']['portal_state']:'unknown';
        $xml=$client->liveDocument($a,$row,$payload,'xml');
        $pdf=$client->liveDocument($a,$row,$payload,'pdf');
        $xmlOk=($xml['status']??null)==='ok';$pdfOk=($pdf['status']??null)==='ok';
        if ($xmlOk) {
            EdmOrderDocuments::assertAmounts($xml['data']['bytes'],$draft);
            if ($row->profile==='EARSIVFATURA') self::assertEmail($xml['data']['bytes'],$payload['fields']['RECEIVER']['alias']);
        }
        if ($row->profile==='EARSIVFATURA'&&$xmlOk&&$pdfOk&&($status['diagnostic']??null)==='Lookup: STATUS_ARCHIVE_MISMATCH') {
            // EDM's documented EARCHIVE=false anomaly is accepted only after
            // independent exact numbered XML, seller, buyer, email, amounts
            // and PDF evidence. Preserve the conflict diagnostic for review.
            $checked=$client->liveStatus($a,$row,true);
            if (($checked['status']??null)==='ok'&&($checked['data']['invoice_number']??null)===$row->invoice_number
                &&($checked['data']['archive_flag_conflict']??false)===true) {
                $portal=$checked['data']['portal_state'];
                $status['diagnostic']='Lookup: STATUS_ARCHIVE_FLAG_CORROBORATED';
            }
        }
        DB::transaction(function()use($a,$row,$portal,$status,$xml,$pdf,$xmlOk,$pdfOk){
            $current=EdmLiveAccount::query()->whereKey(1)->lockForUpdate()->first();
            $locked=DB::table('edm_live_invoices')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current||$current->revision!==$a->revision||!$locked||$locked->payload_digest!==$row->payload_digest) throw new DomainException('LIVE_ACCOUNT_CHANGED');
            foreach(['xml'=>$xml,'pdf'=>$pdf] as $format=>$result) if ($xmlOk&&$pdfOk) {
                $bytes=$result['data']['bytes'];
                if (strlen($bytes)>2*1024*1024||$bytes==='') throw new DomainException('LIVE_DOCUMENT_SIZE');
                DB::table('edm_live_invoice_documents')->insertOrIgnore(['invoice_id'=>$row->id,'format'=>$format,'sha256'=>hash('sha256',$bytes),
                    'byte_count'=>strlen($bytes),'ciphertext'=>Crypt::encryptString(base64_encode($bytes)),
                    'signature_present'=>$format==='xml'&&($result['data']['signature_present']??false),'created_at'=>now()]);
            }
            $final=[];
            if (!$locked->invoice_number&&$xmlOk&&$pdfOk&&$portal==='draft'&& !($xml['data']['signature_present']??false)) $final+=['invoice_number'=>$row->invoice_number,'load_state'=>'draft_acknowledged'];
            if ($portal==='send_succeeded'&&in_array($locked->send_state,['accepted_for_processing','transport_started','unconfirmed','confirmed_via_readback'],true)&&$xmlOk&&$pdfOk&&($xml['data']['signature_present']??false)) {
                if ($locked->send_state!=='accepted_for_processing') $final['send_state']='confirmed_via_readback';
                $final+=['final_xml_sha256'=>hash('sha256',$xml['data']['bytes']),'final_pdf_sha256'=>hash('sha256',$pdf['data']['bytes'])];
                if ($locked->final_xml_sha256!==null&&!hash_equals($locked->final_xml_sha256,$final['final_xml_sha256'])) throw new DomainException('LIVE_FINAL_XML_CHANGED');
                if ($locked->final_pdf_sha256!==null) $final['final_pdf_sha256']=$locked->final_pdf_sha256;
            }
            DB::table('edm_live_invoices')->where('id',$row->id)->update($final+['portal_state'=>$portal,'checked_at'=>now(),
                'diagnostic'=>self::diagnostic($status)??self::diagnostic($xml)??self::diagnostic($pdf),'updated_at'=>now()]);
        },3);
        return ['portal'=>$portal,'xml'=>$xmlOk,'pdf'=>$pdfOk,'signed'=>$xmlOk&&($xml['data']['signature_present']??false)];
    }
    private static function assertEmail(string $xml,string $email): void {
        $d=new \DOMDocument;if (!@$d->loadXML($xml,LIBXML_NONET)||$d->doctype) throw new DomainException('LIVE_XML');
        $x=new \DOMXPath($d);$x->registerNamespace('i','urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $x->registerNamespace('cac',EdmUblNamespace::NS['cac']);$x->registerNamespace('cbc',EdmUblNamespace::NS['cbc']);
        $n=$x->query('/i:Invoice/cac:AccountingCustomerParty/cac:Party/cac:Contact/cbc:ElectronicMail');
        if ($n->length!==1||trim($n->item(0)->textContent)!==$email) throw new DomainException('LIVE_EMAIL_MISMATCH');
    }
    public function send(int $id,int $actor): bool {
        self::admin($actor);
        if (DB::transactionLevel()!==0) throw new DomainException('LIVE_TRANSACTION');
        [$a,$row,$draft,$payload]=self::context($id);
        if ($row->send_state!==null||$row->load_state!=='draft_acknowledged') throw new DomainException('LIVE_SEND_ALREADY_RESERVED');
        $o=self::order($row->order_id);
        if (!hash_equals($row->order_digest,self::digest($o,$draft))) throw new DomainException('LIVE_ORDER_CHANGED');
        $client=EdmTestClient::live($a->endpoint);
        $route=self::classify($o,$a,$client,$payload['fields']['RECEIVER']['alias'],(bool)($payload['metadata']['anonymous_consumer']??false));
        if ($a->profile[$route['kind'].'_series']!==$row->series||$route['profile']!==$row->profile||$route['alias']!==$payload['fields']['RECEIVER']['alias']||$route['buyer']['identifier']!==$payload['fields']['RECEIVER']['vkn']) throw new DomainException('LIVE_ROUTE_CHANGED');
        EdmMerchantProfile::assertCompany($client->company($a->username,$a->password,$a->profile['seller']['identifier']),$a->profile,$route['kind']);
        $e=$this->refresh($id);
        if ($e['portal']!=='draft'||!$e['xml']||!$e['pdf']||$e['signed']) throw new DomainException('LIVE_DRAFT_NOT_VERIFIED');
        DB::transaction(function()use($row,$actor){
            EdmLiveAccount::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            Order::query()->whereKey($row->order_id)->lockForUpdate()->firstOrFail();
            self::guard($row,'load_state','draft_acknowledged');
            $changed=DB::table('edm_live_invoices')->where('id',$row->id)->whereNull('send_state')->where('portal_state','draft')
                ->update(['send_state'=>'transport_started','sent_by'=>$actor,'updated_at'=>now()]);
            if ($changed!==1) throw new DomainException('LIVE_SEND_ALREADY_RESERVED');
        },3);
        $r=$client->liveSend($a,$row,$payload,fn()=>self::guard($row,'send_state','transport_started'));
        $ok=($r['status']??null)==='ok'&&($r['data']['accepted_for_processing']??false)===true;
        DB::table('edm_live_invoices')->where('id',$id)->where('send_state','transport_started')->update([
            'send_state'=>$ok?'accepted_for_processing':'unconfirmed','diagnostic'=>self::diagnostic($r),'updated_at'=>now()]);
        return $ok;
    }
    public function monitor(): int {
        if (!EdmLiveConfiguration::active()) return 0;
        try {$a=EdmLiveConfiguration::account();}catch(\Throwable){return 0;}
        $ids=DB::table('edm_live_invoices')->where('account_revision',$a->revision)->where('website',$a->website)
            ->whereNotNull('send_state')->whereNull('final_xml_sha256')
            ->where(fn($q)=>$q->whereNull('checked_at')->orWhere('checked_at','<=',now()->subMinutes(15)))
            ->orderBy('checked_at')->limit(2)->pluck('id');
        foreach ($ids as $id) {
            // Throttle even a failed lookup; no mutations or retries of Load/Send.
            DB::table('edm_live_invoices')->where('id',$id)->update(['checked_at'=>now()]);
            try {$this->refresh((int)$id);}catch(\Throwable){}
        }
        return $ids->count();
    }
    public function customerInvoiceId(int $orderId,int $customerId): ?int {
        try {$a=EdmLiveConfiguration::account(false);}catch(\Throwable){return null;}
        $row=DB::table('edm_live_invoices as i')->join('orders as o','o.id','=','i.order_id')
            ->where('o.id',$orderId)->where('o.user_id',$customerId)->where('i.customer_id',$customerId)->where('o.is_test',false)
            ->where('i.account_revision',$a->revision)->where('i.website',$a->website)
            ->where('i.portal_state','send_succeeded')->whereIn('i.send_state',['accepted_for_processing','confirmed_via_readback'])
            ->whereNotNull('i.final_xml_sha256')->whereNotNull('i.final_pdf_sha256')->value('i.id');
        return $row?(int)$row:null;
    }
    public function download(int $id,string $format): array {
        [$a,$row]=self::context($id,false);
        if (!in_array($format,['pdf','xml'],true)||$row->portal_state!=='send_succeeded'||!in_array($row->send_state,['accepted_for_processing','confirmed_via_readback'],true)) throw new DomainException('LIVE_FINAL_UNVERIFIED');
        $signed=$row->final_xml_sha256&&$row->final_pdf_sha256&&DB::table('edm_live_invoice_documents')->where('invoice_id',$id)->where('format','xml')->where('sha256',$row->final_xml_sha256)->where('signature_present',true)->exists();
        if (!$signed) throw new DomainException('LIVE_FINAL_UNSIGNED');
        $file=DB::table('edm_live_invoice_documents')->where('invoice_id',$id)->where('format',$format)->where('sha256',$row->{'final_'.$format.'_sha256'})->first();
        if (!$file) throw new DomainException('LIVE_DOCUMENT_MISSING');
        $bytes=base64_decode(Crypt::decryptString($file->ciphertext),true);
        if (!is_string($bytes)||strlen($bytes)!==(int)$file->byte_count||!hash_equals($file->sha256,hash('sha256',$bytes))) throw new DomainException('LIVE_DOCUMENT_DIGEST');
        return ['number'=>$row->invoice_number,'bytes'=>$bytes];
    }
}
