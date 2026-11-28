<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Models\Order;
use App\Models\User;
use App\Support\InvoiceBuyerIdentifier;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;

final class EdmEinvoiceOrderRoute
{
    private static function scope(Order $order,EdmSetting $a): bool {
        return EdmMerchantProfile::scope($a)
            &&InvoiceDispatch::ready($a)&&$order->is_test;
    }
    private static function source(Order $o,EdmSetting $a): string {
        return hash_hmac('sha256',json_encode([$o->id,$o->is_test,$o->invoice_type,$o->billing_tckn,$o->tax_number,
            $o->customer_name,$o->company_title,$o->tax_office,$o->street_address,$o->district,$o->city,
            $a->revision,EdmStoreScope::website()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)config('app.key'));
    }
    private static function decode(object $row): array {
        $json=Crypt::decryptString($row->route_ciphertext);
        if (!hash_equals($row->route_digest,hash('sha256',$json))) throw new DomainException('EINVOICE_ROUTE_DIGEST');
        $r=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($r)||!preg_match('/^[0-9]{10,11}$/D',$r['buyer']['identifier']??'')
            ||($r['buyer']['identifier']??null)==='11111111111'
            ||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$r['alias']??''))
            throw new DomainException('EINVOICE_ROUTE_INVALID');
        return $r;
    }
    public static function current(Order $o,EdmSetting $a): ?array {
        $row=DB::table('edm_einvoice_order_routes')->where('order_id',$o->id)->first();
        if (!$row) return null;
        if (!self::scope($o,$a)||$row->account_revision!==$a->revision||!hash_equals($row->source_hash,self::source($o,$a)))
            throw new DomainException('EINVOICE_ROUTE_CHANGED');
        return self::decode($row);
    }
    public function confirm(Order $o,EdmSetting $a,EdmTestClient $client,int $actor,?string $alias): void {
        if (!self::scope($o,$a)||!InvoiceDispatch::eligible()->whereKey($o->id)->exists()
            ||!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('EINVOICE_ROUTE_SCOPE');
        $source=self::source($o,$a);$id=InvoiceBuyerIdentifier::resolve($o,false);
        if (!preg_match('/^[0-9]{10,11}$/D',$id)||$id==='11111111111') throw new DomainException('EINVOICE_ROUTE_IDENTITY');
        $r=$client->taxpayer($a->username,$a->password,$id);
        if (EdmOrderArchivePreflight::documentType($r)!=='einvoice') throw new DomainException('EINVOICE_ROUTE_TAXPAYER');
        $aliases=array_values(array_unique($r['data']['aliases']??[]));
        if ($alias===null&&count($aliases)===1) $alias=$aliases[0];
        if (!is_string($alias)||!in_array($alias,$aliases,true)||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$alias))
            throw new DomainException('EINVOICE_ROUTE_ALIAS_REQUIRED');
        $buyer=['identifier'=>$id,'address'=>$o->street_address,'district'=>$o->district,'city'=>$o->city];
        if (strlen($id)===10) $buyer+=['name'=>$o->company_title,'tax_office'=>$o->tax_office];
        else {
            $names=preg_split('/\s+/u',trim((string)$o->customer_name),-1,PREG_SPLIT_NO_EMPTY);
            if (count($names)<2) throw new DomainException('EINVOICE_ROUTE_NAME');
            $buyer+=['last_name'=>array_pop($names),'first_name'=>implode(' ',$names)];
        }
        foreach ($buyer as $v) if (!is_string($v)||trim($v)==='') throw new DomainException('EINVOICE_ROUTE_DETAILS');
        $merchant=EdmMerchantProfile::current($a);
        $json=json_encode(['buyer'=>$buyer,'alias'=>$alias]+($merchant?['merchant'=>$merchant]:[]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        DB::transaction(function()use($o,$a,$source,$actor,$json){
            $current=EdmSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked=Order::query()->lockForUpdate()->findOrFail($o->id);
            if (!self::scope($locked,$current)||$a->revision!==$current->revision||!hash_equals($source,self::source($locked,$current))
                ||DB::table('invoice_dispatch_requests')->where('order_id',$o->id)->exists()
                ||DB::table('invoice_preparations')->where('order_id',$o->id)->exists()
                ||DB::table('edm_archive_order_metadata')->where('order_id',$o->id)->exists())
                throw new DomainException('EINVOICE_ROUTE_RESERVATION');
            DB::table('edm_einvoice_order_routes')->updateOrInsert(['order_id'=>$o->id],[
                'account_revision'=>$a->revision,'source_hash'=>$source,'route_ciphertext'=>Crypt::encryptString($json),
                'route_digest'=>hash('sha256',$json),'confirmed_by'=>$actor,'confirmed_at'=>now()]);
        },3);
    }
    public static function bind(EdmSubmissionAttempt $attempt,Order $o,EdmSetting $a,array $route): void {
        $fresh=self::current($o,$a);
        if ($fresh!==$route) throw new DomainException('EINVOICE_ROUTE_CHANGED');
        $row=DB::table('edm_einvoice_order_routes')->where('order_id',$o->id)->first();
        DB::table('edm_einvoice_attempt_routes')->insert(['attempt_id'=>$attempt->id,'account_revision'=>$a->revision,
            'route_digest'=>$row->route_digest,'route_ciphertext'=>$row->route_ciphertext]);
    }
    public static function reserved(EdmSubmissionAttempt $attempt,EdmSetting $a): ?array {
        $row=DB::table('edm_einvoice_attempt_routes')->where('attempt_id',$attempt->id)->first();
        if (!$row) return null;
        if ($row->account_revision!==$a->revision||$attempt->account_revision!==$a->revision
            ||$attempt->profile!==EdmSandboxSmokeFixture::PROFILE) throw new DomainException('EINVOICE_ROUTE_SCOPE');
        return self::decode($row);
    }
    public static function assertFresh(Order $o,EdmSetting $a,array $route,EdmTestClient $client): void {
        if (self::current($o,$a)!==$route||($route['merchant']??null)!==EdmMerchantProfile::current($a)) throw new DomainException('EINVOICE_ROUTE_CHANGED');
        $f=EdmSandboxSmokeFixture::class;
        $p=(new EdmRoutingPreview($client))->inspect($a,$route['merchant']['seller']['identifier']??$f::IDENTIFIER,$route['buyer']['identifier'],$route['merchant']['gb']??$f::GB,$route['alias'],$route['merchant']['einvoice_series']??$f::SERIES,(int)now('Europe/Istanbul')->format('Y'));
        foreach (['company','sender_alias','series','recipient','recipient_alias'] as $key)
            if (($p['checks'][$key]??null)!==true) throw new DomainException('EINVOICE_ROUTE_UNVERIFIED');
        if ($p['unverified_records']!==0||!is_int($p['unreadable_series'])||$p['unreadable_series']>1)
            throw new DomainException('EINVOICE_ROUTE_WARNINGS');
    }
}
