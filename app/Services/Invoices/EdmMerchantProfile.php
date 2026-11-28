<?php
namespace App\Services\Invoices;

use App\Models\EdmSetting;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Per-installation synthetic transport only; never production credentials or real recipient email. */
final class EdmMerchantProfile
{
    public static function legacy(): bool {
        return EdmStoreScope::website()===EdmSandboxSmokeFixture::STAGING_URL;
    }

    public static function current(?EdmSetting $a): ?array {
        if (!EdmStoreScope::sandboxOrders()||!$a?->configured()||!$a->revision||$a->probe_status!=='ok') return null;
        $row=DB::table('edm_merchant_profiles')->where('account_revision',$a->revision)->first();
        if (!$row||$row->website!==EdmStoreScope::website()||(int)$row->series_year!==(int)now('Europe/Istanbul')->format('Y')) return null;
        try {
            $json=Crypt::decryptString($row->profile_ciphertext);
            if (!hash_equals($row->profile_digest,hash('sha256',$json))) return null;
            $p=json_decode($json,true,512,JSON_THROW_ON_ERROR);
            if (!is_array($p)||($p['website']??null)!==$row->website||($p['year']??null)!==(int)$row->series_year
                ||!preg_match('/^[0-9]{10,11}$/D',$p['seller']['identifier']??'')||($p['seller']['identifier']??null)==='11111111111'
                ||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$p['gb']??'')) return null;
            return $p;
        } catch(\Throwable) {return null;}
    }

    public static function legacyFor(?EdmSetting $a): bool {
        return self::legacy()&&(!$a?->revision||!DB::table('edm_merchant_profiles')->where('account_revision',$a->revision)->exists());
    }
    public static function scope(?EdmSetting $a): bool {
        return EdmStoreScope::sandboxOrders()&&(self::legacyFor($a)||self::current($a)!==null);
    }
    public static function template(EdmSetting $a): ?string {
        $p=self::current($a);
        if (!$p||!$p['template_sha256']) return null;
        try {
            $row=DB::table('edm_merchant_profiles')->where('account_revision',$a->revision)->first();
            $bytes=Crypt::decryptString($row->template_ciphertext);
            if (!hash_equals($p['template_sha256'],hash('sha256',$bytes))) return null;
            EdmSecondSandboxFixture::templateKind($bytes);
            return $bytes;
        } catch(\Throwable){return null;}
    }
    public static function assertCompany(array $company,array $p,string $kind): void {
        $d=$company['data']??[];
        $series=$p[$kind.'_series']??null;
        if (($company['status']??null)!=='ok'||($d['gb']??null)!==$p['gb']||($d['title']??null)!==$p['title']
            ||!is_int($d['unreadable_series']??null)||$d['unreadable_series']>1||!is_string($series))
            throw new DomainException('MERCHANT_COMPANY_UNVERIFIED');
        $matches=array_values(array_filter($d['series']??[],fn($r)=>($r['code']??null)===$series&&($r['year']??null)===$p['year']));
        $archive=$kind==='archive';
        if (count($matches)!==1||$matches[0]['active']!==true||$matches[0]['archive']!==$archive||$matches[0]['internet']!==$archive)
            throw new DomainException('MERCHANT_SERIES_UNVERIFIED');
    }

    public function configure(EdmSetting $a,EdmTestClient $client,int $actor,array $input,?string $template): void {
        $site=EdmStoreScope::website();
        if (!$site||!EdmStoreScope::sandboxOrders()||!$a->configured()||!$a->revision||$a->probe_status!=='ok'
            ||!User::query()->whereKey($actor)->where('is_admin',true)->exists()) throw new DomainException('MERCHANT_SCOPE');
        $id=$input['seller_id']??'';
        if (!preg_match('/^[0-9]{10,11}$/D',$id)||$id==='11111111111') throw new DomainException('MERCHANT_ID');
        if (strlen($id)===11) {
            $invalid=false;(new \App\Rules\TurkishIdentityNumber)->validate('identifier',$id,function()use(&$invalid){$invalid=true;});
            if ($invalid) throw new DomainException('MERCHANT_ID');
        }
        $company=$client->company($a->username,$a->password,$id);
        $data=$company['data']??[];
        $gb=$data['gb']??null;$title=$data['title']??null;
        if (($company['status']??null)!=='ok'||!is_string($gb)||!preg_match('/^urn:mail:[^\s<>]{1,250}$/Di',$gb)
            ||!is_string($title)||trim($title)===''||mb_strlen($title)>255) throw new DomainException('MERCHANT_COMPANY_UNVERIFIED');
        $seller=['identifier'=>$id,'name'=>$title];
        foreach (['address'=>1000,'district'=>255,'city'=>255,'tax_office'=>255] as $k=>$limit) {
            $v=trim((string)($input[$k]??''));
            if ($v===''||mb_strlen($v)>$limit) throw new DomainException('MERCHANT_ADDRESS');
            $seller[$k]=$v;
        }
        if (strlen($id)===11) foreach (['first_name','last_name'] as $k) {
            $v=trim((string)($input[$k]??''));
            if ($v===''||mb_strlen($v)>255) throw new DomainException('MERCHANT_NAME');
            $seller[$k]=$v;
        }
        $p=['website'=>$site,'year'=>(int)now('Europe/Istanbul')->format('Y'),'seller'=>$seller,'title'=>$title,'gb'=>$gb,
            'einvoice_series'=>$input['einvoice_series']??null,'archive_series'=>$input['archive_series']??null,'template_sha256'=>null];
        if (!$p['einvoice_series']&&!$p['archive_series']) throw new DomainException('MERCHANT_SERIES_REQUIRED');
        if ($p['einvoice_series']) {
            if (!is_string($template)) throw new DomainException('MERCHANT_TEMPLATE_REQUIRED');
            EdmSecondSandboxFixture::templateKind($template);
            $p['template_sha256']=hash('sha256',$template);
            self::assertCompany($company,$p,'einvoice');
        }
        if ($p['archive_series']) self::assertCompany($company,$p,'archive');
        $json=json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        DB::transaction(function()use($a,$actor,$site,$p,$json,$template){
            $current=EdmSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($current->revision!==$a->revision||$current->probe_status!=='ok'||EdmStoreScope::website()!==$site)
                throw new DomainException('MERCHANT_ACCOUNT_CHANGED');
            $prior=DB::table('edm_merchant_profiles')->where('account_revision',$a->revision)->lockForUpdate()->first();
            if ($prior) {
                if (!hash_equals($prior->profile_digest,hash('sha256',$json))) throw new DomainException('MERCHANT_PROFILE_IMMUTABLE');
                return;
            }
            if (DB::table('edm_submission_attempts')->where('account_revision',$a->revision)->exists()
                ||DB::table('edm_archive_order_metadata')->where('account_revision',$a->revision)->exists()
                ||DB::table('edm_einvoice_order_routes')->where('account_revision',$a->revision)->exists()
                ||DB::table('invoice_dispatch_requests')->where('account_revision',$a->revision)->exists())
                throw new DomainException('MERCHANT_EXISTING_EVIDENCE');
            DB::table('edm_merchant_profiles')->insert(['account_revision'=>$a->revision,'website'=>$site,'series_year'=>$p['year'],
                'profile_digest'=>hash('sha256',$json),'profile_ciphertext'=>Crypt::encryptString($json),
                'template_ciphertext'=>$p['template_sha256']?Crypt::encryptString($template):null,'confirmed_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        },3);
    }

    /** Automatic processing needs a completed same-account actual test order, not a setting alone. */
    public static function proven(EdmSetting $a,string $profile): bool {
        if (!self::current($a)) return false;
        $attempts=DB::table('edm_submission_attempts as a')->join('edm_order_send_requests as s','s.attempt_id','=','a.id')
            ->where('a.account_revision',$a->revision)->where('s.account_revision',$a->revision)->where('a.profile',$profile)
            ->where('s.state','accepted_for_processing')->where('a.last_portal_state','send_succeeded')
            ->whereIn('a.last_lookup_state',['matched','matched_via_xml'])->where('a.last_load_result','draft_acknowledged')
            ->limit(10)->pluck('a.id');
        foreach($attempts as $id) {
            try {
                $xml=EdmOrderDocuments::download((int)$id,'xml');EdmOrderDocuments::download((int)$id,'pdf');
                if ($xml['signature_present']??false) return true;
                $signed=DB::table('edm_order_documents')->where('attempt_id',$id)->where('account_revision',$a->revision)->where('format','xml')->where('signature_present',true)->exists();
                if ($signed) return true;
            } catch(\Throwable){}
        }
        return false;
    }
}
