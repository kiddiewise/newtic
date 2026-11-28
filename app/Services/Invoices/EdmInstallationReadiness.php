<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use Illuminate\Support\Facades\Schema;

final class EdmInstallationReadiness
{
    public function inspect(): array
    {
        $a=EdmSetting::query()->find(1);
        $site=EdmStoreScope::website();
        $test=EdmStoreScope::sandboxOrders();
        $connected=(bool)($a?->configured()&&$a->revision&&$a->probe_status==='ok');
        $binary=(string)config('edm.signature_binary');
        $pem=(string)config('edm.signature_trust_pem');
        $pin=strtolower((string)config('edm.signature_trust_sha256'));
        $trust=str_starts_with($pem,'/')&&is_file($pem)&&is_readable($pem)&&preg_match('/^[a-f0-9]{64}$/D',$pin)&&hash_equals($pin,hash_file('sha256',$pem));
        return [
            'canonical_https_url'=>$site!==null,
            'sandbox_checkout'=>$test,
            'account_verified'=>$connected,
            'invoice_tables'=>Schema::hasTable('edm_einvoice_attempt_routes')&&Schema::hasTable('edm_order_acceptance_trials'),
            'einvoice_fixture_ready'=>$connected&&InvoiceDispatch::ready($a),
            'archive_draft_ready'=>$connected&&EdmArchiveOrderLoad::ready($a),
            'archive_final_ready'=>$connected&&EdmOrderSend::archiveReady($a),
            'merchant_profile_verified'=>EdmMerchantProfile::current($a)!==null,
            'identified_recipient_scope'=>EdmMerchantProfile::scope($a),
            'merchant_einvoice_acceptance'=>$connected&&EdmMerchantProfile::proven($a,'TEMELFATURA'),
            'merchant_archive_acceptance'=>$connected&&EdmMerchantProfile::proven($a,'EARSIVFATURA'),
            'signature_verifier_available'=>str_starts_with($binary,'/')&&is_file($binary)&&is_executable($binary)&&function_exists('proc_open'),
            'signature_trust_configured'=>(bool)$trust,
            'live_transport_enabled'=>EdmLiveConfiguration::active()&&!config('newtic.checkout_test_mode',true),
        ];
    }
}
