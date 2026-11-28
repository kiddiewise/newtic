<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\Order;
use App\Support\InvoiceBuyerIdentifier;
use Illuminate\Support\Facades\DB;
use DomainException;

/** Read-only classification. A taxpayer result is not transport authorization. */
final class EdmOrderTypeRouter
{
    private static function source(Order $order,EdmSetting $account): string
    {
        return hash_hmac('sha256',json_encode([
            $order->id,$order->invoice_type,$order->billing_tckn,$order->tax_number,
            $order->is_test,$account->revision,EdmStoreScope::website(),
        ],JSON_THROW_ON_ERROR),(string)config('app.key'));
    }

    private static function scope(Order $order,EdmSetting $account): bool
    {
        return EdmMerchantProfile::scope($account)
            &&$order->is_test&&$account->configured()&&$account->revision&&$account->probe_status==='ok';
    }

    public static function current(Order $order,EdmSetting $account): ?object
    {
        if (!self::scope($order,$account)) return null;
        $row=DB::table('edm_order_type_decisions')->where('order_id',$order->id)->where('account_revision',$account->revision)->first();
        return $row&&hash_equals($row->source_hash,self::source($order,$account))?$row:null;
    }

    public function inspect(Order $order,EdmSetting $account,EdmTestClient $client): object
    {
        if (!self::scope($order,$account)||!InvoiceDispatch::eligible()->whereKey($order->id)->exists())
            throw new DomainException('ORDER_TYPE_SCOPE');
        $source=self::source($order,$account);
        $type='unknown';$route='identity_required';
        try {
            $id=InvoiceBuyerIdentifier::resolve($order,false);
            if (!preg_match('/^[0-9]{10,11}$/D',$id)||$id==='11111111111') throw new DomainException('ORDER_TYPE_IDENTITY');
            if (strlen($id)===11) {
                $invalid=false;
                (new \App\Rules\TurkishIdentityNumber)->validate('identifier',$id,function()use(&$invalid){$invalid=true;});
                if ($invalid) throw new DomainException('ORDER_TYPE_IDENTITY');
            }
            $result=$client->taxpayer($account->username,$account->password,$id);
            $type=EdmOrderArchivePreflight::documentType($result);
            $route=match($type) {
                'einvoice'=>(EdmMerchantProfile::legacy()&&EdmMerchantProfile::current($account)===null&&$id===EdmSandboxSmokeFixture::IDENTIFIER
                    &&in_array(EdmSandboxSmokeFixture::PK,$result['data']['aliases'],true))
                    ||(($route=EdmEinvoiceOrderRoute::current($order,$account))!==null&&$route['buyer']['identifier']===$id&&in_array($route['alias'],$result['data']['aliases'],true))
                    ?'einvoice_test_ready':'einvoice_route_unverified',
                'archive_candidate'=>'archive_identity_review',
                default=>'taxpayer_unverified',
            };
        } catch (DomainException) {
            if ($order->invoice_type==='individual'&&!filled($order->billing_tckn)) {
                $type='archive_candidate';
                $route='archive_metadata_required';
            }
        }
        return DB::transaction(function()use($order,$account,$source,$type,$route){
            $current=EdmSetting::query()->whereKey(1)->lockForUpdate()->first();
            $locked=Order::query()->lockForUpdate()->findOrFail($order->id);
            if (!$current||!self::scope($locked,$current)||$current->revision!==$account->revision
                ||!hash_equals($source,self::source($locked,$current))) throw new DomainException('ORDER_TYPE_CHANGED');
            DB::table('edm_order_type_decisions')->updateOrInsert(['order_id'=>$order->id],[
                'account_revision'=>$account->revision,'source_hash'=>$source,'document_type'=>$type,
                'route_state'=>$route,'checked_at'=>now(),
            ]);
            return (object)['document_type'=>$type,'route_state'=>$route];
        },3);
    }

    public static function assertAutoEinvoice(Order $order,EdmSetting $account): void
    {
        $row=self::current($order,$account);
        if (!$row||$row->document_type!=='einvoice'||$row->route_state!=='einvoice_test_ready'
            ||\Illuminate\Support\Carbon::parse($row->checked_at)->lt(now()->subMinutes(15)))
            throw new DomainException('ORDER_TYPE_UNVERIFIED');
    }
}
