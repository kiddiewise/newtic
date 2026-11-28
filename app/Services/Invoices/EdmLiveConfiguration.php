<?php
namespace App\Services\Invoices;

use App\Models\EdmLiveAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EdmLiveConfiguration
{
    public static function active(): bool {
        return \Illuminate\Support\Facades\Schema::hasTable('edm_live_accounts')&&EdmLiveAccount::query()->whereKey(1)->where('active',true)->exists();
    }
    public static function account(bool $requireActive=true): EdmLiveAccount {
        $a=EdmLiveAccount::query()->find(1);
        if (!$a||($requireActive&&!$a->active)||$a->website!==EdmStoreScope::website()||($requireActive&&$a->profile['year']!==(int)now('Europe/Istanbul')->format('Y'))
            ||($requireActive&&config('newtic.checkout_test_mode',true))) throw new DomainException('LIVE_CONFIGURATION_REQUIRED');
        EdmLiveEndpoint::validate($a->endpoint);
        return $a;
    }
    private static function admin(int $actor): void {
        if (!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('LIVE_ADMIN_REQUIRED');
    }
    public function configure(int $actor,array $input,?string $template): void {
        self::admin($actor);
        $site=EdmStoreScope::website();
        if (!$site) throw new DomainException('LIVE_HTTPS_REQUIRED');
        $endpoint=EdmLiveEndpoint::validate($input['endpoint']);
        $client=EdmTestClient::live($endpoint);
        $probe=$client->probe($input['username'],$input['password']);
        if (($probe['status']??null)!=='ok') throw new DomainException('LIVE_CONNECTION_FAILED');
        $id=$input['seller_id'];
        if (!preg_match('/^[0-9]{10,11}$/D',$id)||$id==='11111111111') throw new DomainException('LIVE_SELLER_ID');
        $company=$client->company($input['username'],$input['password'],$id);
        $data=$company['data']??[];
        $gb=$data['gb']??null;$title=$data['title']??null;
        if (($company['status']??null)!=='ok'||!is_string($gb)||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$gb)||!is_string($title)||trim($title)==='') throw new DomainException('LIVE_COMPANY_UNVERIFIED');
        $seller=['identifier'=>$id,'name'=>$title];
        foreach(['address','district','city','tax_office'] as $k) {$seller[$k]=trim((string)($input[$k]??''));if ($seller[$k]==='') throw new DomainException('LIVE_SELLER_DETAILS');}
        if (strlen($id)===11) {
            $invalid=false;(new \App\Rules\TurkishIdentityNumber)->validate('identifier',$id,function()use(&$invalid){$invalid=true;});
            if ($invalid) throw new DomainException('LIVE_SELLER_ID');
            foreach(['first_name','last_name'] as $k){$seller[$k]=trim((string)($input[$k]??''));if ($seller[$k]==='') throw new DomainException('LIVE_SELLER_DETAILS');}
        }
        $p=['website'=>$site,'year'=>(int)now('Europe/Istanbul')->format('Y'),'seller'=>$seller,'title'=>$title,'gb'=>$gb,
            'einvoice_series'=>$input['einvoice_series']??null,'archive_series'=>$input['archive_series']??null,'template_sha256'=>null];
        if (!$p['einvoice_series']&&!$p['archive_series']) throw new DomainException('LIVE_SERIES_REQUIRED');
        foreach(['einvoice','archive'] as $kind) if ($p[$kind.'_series']) {
            if (!preg_match('/^[A-Z0-9]{3}$/D',$p[$kind.'_series'])||in_array($p[$kind.'_series'],['ABC','GIB'],true)) throw new DomainException('LIVE_SERIES_INVALID');
            EdmMerchantProfile::assertCompany($company,$p,$kind);
        }
        if ($p['einvoice_series']) {
            if (!is_string($template)) throw new DomainException('LIVE_TEMPLATE_REQUIRED');
            EdmSecondSandboxFixture::templateKind($template);
            $p['template_sha256']=hash('sha256',$template);
        }
        DB::transaction(function()use($actor,$input,$site,$endpoint,$p,$template){
            $a=EdmLiveAccount::query()->whereKey(1)->lockForUpdate()->first();
            $history=$a&&DB::table('edm_live_invoices')->exists();
            if ($history&&($a->active||$a->endpoint!==$endpoint||$a->website!==$site||$a->profile['seller']['identifier']!==$p['seller']['identifier']||$a->profile['gb']!==$p['gb'])) throw new DomainException('LIVE_ACCOUNT_HAS_INVOICE_HISTORY');
            $a??=new EdmLiveAccount;
            $a->forceFill(['id'=>1,'revision'=>$history?$a->revision:(string)Str::uuid(),'endpoint'=>$endpoint,'website'=>$site,
                'username'=>$input['username'],'password'=>$input['password'],'profile'=>$p,'template'=>$p['template_sha256']?$template:null,
                'active'=>false,'verified_at'=>now(),'confirmed_by'=>$actor])->save();
        },3);
    }
    public function select(int $actor,bool $live): void {
        self::admin($actor);
        DB::transaction(function()use($live){
            $a=EdmLiveAccount::query()->whereKey(1)->lockForUpdate()->first();
            if (!$a) {if ($live) throw new DomainException('LIVE_CONFIGURATION_REQUIRED');return;}
            if ($live) {
                self::account(false);
                if ($a->profile['year']!==(int)now('Europe/Istanbul')->format('Y')) throw new DomainException('LIVE_SERIES_YEAR');
                if (config('newtic.checkout_test_mode',true)) throw new DomainException('DISABLE_CHECKOUT_TEST_MODE_FIRST');
            }
            $a->forceFill(['active'=>$live])->save();
        },3);
    }
}
