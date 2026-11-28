<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EdmSetting;
use App\Services\Invoices\EdmTestClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class EdmSettingsController extends Controller
{
    public function edit(): Response
    {
        return $this->renderSettings();
    }

    private function renderSettings(?array $lookup = null, ?string $kind = null): Response
    {
        $settings = EdmSetting::query()->find(1);
        $trials=[]; $documents=[]; $faultDetails=[];
        $archiveScope=\App\Services\Invoices\EdmStoreScope::sandboxOrders()
            && \App\Services\Invoices\EdmStoreScope::website()===\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL;
        $archiveUuid=$archiveScope ? \App\Services\Invoices\EdmArchiveSmokeFixture::UUID : null;
        $archiveTrial=null;$archiveFinal=null;
        if (rtrim((string)config('app.url'),'/')===\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL && $settings?->revision) {
            $trials=DB::table('edm_sandbox_trials')->where('account_revision',$settings->revision)
                ->select('uuid','issue_date','load_status','diagnostic','fault_hints','allocated_invoice_id','status_query','xml_query','pdf_query')
                ->orderBy('created_at')->get();
            if ($archiveScope) {
                $archiveTrial=$trials->firstWhere('uuid',$archiveUuid);
                $archiveFinal=DB::table('edm_archive_final_trials')->where('uuid',$archiveUuid)->where('account_revision',$settings->revision)
                    ->select('invoice_id','send_state','diagnostic','portal_state','archive_flag_conflict','status_diagnostic','xml_diagnostic','pdf_diagnostic','signature_present','final_xml_sha256','final_pdf_sha256','checked_at')->first();
            }
            foreach ($trials as $trial) {
                $details=\App\Services\Invoices\EdmStoredFault::read($trial->uuid,$settings);
                if ($details) $faultDetails[$trial->uuid]=$details;
            }
            $documents=DB::table('edm_sandbox_documents')->where('account_revision',$settings->revision)
                ->select('uuid','format','byte_count')->get()->groupBy('uuid');
        }
        return response()->view('admin.edm-settings', [
            'merchantProfile'=>\App\Services\Invoices\EdmMerchantProfile::current($settings),
            'installationReadiness'=>(new \App\Services\Invoices\EdmInstallationReadiness)->inspect(),
            'archiveUuid'=>$archiveUuid,'archiveTrial'=>$archiveTrial,'archiveFinal'=>$archiveFinal,
            'sandboxTrials'=>$trials,'sandboxDocuments'=>$documents,'sandboxFaultDetails'=>$faultDetails,
            'lookup'=>$lookup,'lookupKind'=>$kind,
            'configured'=>$settings?->configured() ?? false,
            'status'=>$settings?->probe_status,
            'counter'=>$settings?->counter_left,
            'checkedAt'=>$settings?->checked_at,
            'endpoint'=>EdmTestClient::ENDPOINT,
        ])->header('Cache-Control','private, no-store, max-age=0');
    }

    public function configureMerchant(Request $request,\App\Services\Invoices\EdmMerchantProfile $profiles,EdmTestClient $client): RedirectResponse
    {
        $d=$request->validate(['seller_id'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'address'=>['required','string','max:1000'],'district'=>['required','string','max:255'],'city'=>['required','string','max:255'],
            'tax_office'=>['required','string','max:255'],'first_name'=>['nullable','string','max:255'],'last_name'=>['nullable','string','max:255'],
            'einvoice_series'=>['nullable','regex:/^[A-Z0-9]{3}$/D'],'archive_series'=>['nullable','regex:/^[A-Z0-9]{3}$/D'],
            'template'=>['nullable','file','max:512'],'confirm_synthetic'=>['required','accepted']]);
        try {
            $a=EdmSetting::query()->findOrFail(1);
            $template=$request->file('template')?->get();
            $profiles->configure($a,$client,$request->user()->id,$d,$template);
        } catch(Throwable) {return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Mağaza profili doğrulanamadı. EDM firma bilgisi, aktif yıl serileri, onaylı şablon veya mevcut hesap kayıtlarını kontrol edin.']);}
        return redirect()->route('admin.edm.edit')->with('success','Mağazanın EDM test gönderici profili doğrulandı. İlk sentetik sipariş testi manuel yapılmalıdır.');
    }

    public function refreshArchiveSmoke(EdmTestClient $client): RedirectResponse
    {
        try {$result=$client->refreshArchiveSmokeDocuments();}
        catch(Throwable){return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'e-Arşiv test belgeleri doğrulanamadı; yeniden fatura yüklenmedi.']);}
        if (($result['status_query']??null)!=='matched'||($result['xml_query']??null)!=='matched'||($result['pdf_query']??null)!=='matched') {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'e-Arşiv durum veya belge eşleşmesi henüz tamamlanmadı. Yalnızca belge sorgusunu tekrarlayın; yeniden yükleme yapmayın.']);
        }
        return redirect()->route('admin.edm.edit')->with('success','e-Arşiv durumu, XML ve PDF eşleşti. Bu sonuç nihai mali gönderim onayı değildir.');
    }

    public function refreshArchiveFinal(EdmTestClient $client): RedirectResponse
    {
        try {$r=$client->refreshArchiveSmokeFinalStatus();}
        catch(Throwable){return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Nihai test sonucu doğrulanamadı. Tekrar gönderim yapılmadı.']);}
        return redirect()->route('admin.edm.edit')->with('success','Nihai test sonucu sorgulandı. Güncel durum ve belge bilgileri aşağıda gösteriliyor.');
    }

    public function downloadArchiveFinal(string $format): Response
    {
        abort_unless(in_array($format,['xml','pdf'],true)&&\App\Services\Invoices\EdmStoreScope::sandboxOrders()
            &&\App\Services\Invoices\EdmStoreScope::website()===\App\Services\Invoices\EdmSandboxSmokeFixture::STAGING_URL,404);
        $account=EdmSetting::query()->find(1);
        abort_unless($account?->configured()&&$account->revision&&$account->probe_status==='ok',404);
        $row=DB::table('edm_archive_final_trials')->where('uuid',\App\Services\Invoices\EdmArchiveSmokeFixture::UUID)
            ->where('account_revision',$account->revision)->where('portal_state','send_succeeded')->where('signature_present',true)->first();
        abort_unless($row&&$row->final_xml_sha256&&$row->final_pdf_sha256&&preg_match('/^[A-Z0-9]{3}[0-9]{13}$/D',$row->invoice_id),404);
        try {$bytes=base64_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->{'final_'.$format.'_ciphertext'}),true);}
        catch(Throwable){abort(404);}
        abort_unless(is_string($bytes)&&hash_equals($row->{'final_'.$format.'_sha256'},hash('sha256',$bytes)),404);
        return response($bytes,200,[
            'Content-Type'=>$format==='pdf'?'application/pdf':'application/xml',
            'Content-Disposition'=>'attachment; filename="NEWTIC-NIHAI-TEST-'.$row->invoice_id.'.'.$format.'"',
            'Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'",
        ]);
    }

    public function downloadSandboxDocument(string $uuid,string $format): Response
    {
        $document=\App\Services\Invoices\EdmSandboxDocuments::download($uuid,$format);
        return response($document['bytes'],200,[
            'Content-Type'=>$format==='pdf'?'application/pdf':'application/xml',
            'Content-Disposition'=>'attachment; filename="'.$document['number'].'.'.$format.'"',
            'Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'",
        ]);
    }

    public function lookup(Request $request, EdmTestClient $client): Response|RedirectResponse
    {
        if ($request->input('kind') === 'routing_preview') return $this->routingPreview($request);
        if ($request->input('kind') === 'invoice_evidence') return $this->invoiceEvidence($request,$client);
        if ($request->input('kind') === 'invoice_status') return $this->invoiceStatus($request,$client);
        $validator = Validator::make($request->only('edm_identifier','kind'), [
            'edm_identifier'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'kind'=>['required','in:company,taxpayer'],
        ]);
        if ($validator->fails()) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Geçerli bir 10 veya 11 haneli vergi/kimlik numarası girin.']);
        $data = $validator->validated();
        $settings = EdmSetting::query()->find(1);
        if (!$settings?->configured() || !$settings->revision || $settings->probe_status !== 'ok') return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Önce test bağlantısını doğrulayın.']);
        try {
            $result = $data['kind'] === 'company'
                ? $client->company($settings->username,$settings->password,$data['edm_identifier'])
                : $client->taxpayer($settings->username,$settings->password,$data['edm_identifier']);
        } catch (Throwable) {
            $result = ['status'=>'failed','data'=>null];
        }
        if (!EdmSetting::query()->whereKey(1)->where('revision',$settings->revision)->exists()) {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Hesap değişti. Sorgulamayı yeniden yapın.']);
        }
        // Return a private, non-cacheable result directly. No session flash,
        // database persistence or query-string recipient identifier.
        return $this->renderSettings($result,$data['kind']);
    }

    private function invoiceStatus(Request $request, EdmTestClient $client): Response|RedirectResponse
    {
        $validator=Validator::make($request->only('edm_uuid','edm_profile'),[
            'edm_uuid'=>['required','string','regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD'],
            'edm_profile'=>['required','in:TEMELFATURA,TICARIFATURA,EARSIVFATURA'],
        ]);
        if ($validator->fails()) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Geçerli ETTN ve belge senaryosu girin.']);
        $settings=EdmSetting::query()->find(1);
        if (!$settings?->configured() || !$settings->revision || $settings->probe_status!=='ok') {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Önce test bağlantısını doğrulayın.']);
        }
        $data=$validator->validated();
        try {
            $result=$client->invoiceStatus($settings->username,$settings->password,strtolower($data['edm_uuid']),$data['edm_profile']);
        } catch (Throwable) {
            $result=['status'=>'failed','data'=>null];
        }
        if (!EdmSetting::query()->whereKey(1)->where('revision',$settings->revision)->exists()) {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Hesap değişti. Sorgulamayı yeniden yapın.']);
        }
        return $this->renderSettings($result,'invoice_status');
    }

    private function routingPreview(Request $request): Response|RedirectResponse
    {
        $validator=Validator::make($request->only('seller_id','buyer_id','sender_alias','receiver_alias','series','year'),[
            'seller_id'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'buyer_id'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'sender_alias'=>['required','string','regex:/^urn:mail:[^\s<>]{1,250}$/Di'],
            'receiver_alias'=>['required','string','regex:/^urn:mail:[^\s<>]{1,250}$/Di'],
            'series'=>['required','string','regex:/^[A-Z0-9]{3}$/D','not_in:ABC,GIB'],
            'year'=>['required','integer','between:2000,2099'],
        ]);
        if ($validator->fails()) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Geçerli taraf kimlikleri, etiketler ve üç karakterli e-Fatura serisi girin.']);
        $settings=EdmSetting::query()->find(1);
        if (!$settings?->configured() || !$settings->revision || $settings->probe_status!=='ok') {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Önce test bağlantısını doğrulayın.']);
        }
        $d=$validator->validated();
        try {
            $data=app(\App\Services\Invoices\EdmRoutingPreview::class)->inspect($settings,$d['seller_id'],$d['buyer_id'],
                $d['sender_alias'],$d['receiver_alias'],$d['series'],(int)$d['year']);
            $result=['status'=>'ok','data'=>$data];
        } catch (Throwable) {
            $result=['status'=>'failed','data'=>null];
        }
        if (!EdmSetting::query()->whereKey(1)->where('revision',$settings->revision)->where('probe_status','ok')->exists()) {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Hesap değişti. Sorgulamayı yeniden yapın.']);
        }
        return $this->renderSettings($result,'routing_preview');
    }

    private function invoiceEvidence(Request $request,EdmTestClient $client): Response|RedirectResponse
    {
        $validator=Validator::make($request->only('edm_uuid','edm_profile','seller_id','buyer_id'),[
            'edm_uuid'=>['required','string','regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD'],
            'edm_profile'=>['required','in:TEMELFATURA,TICARIFATURA,EARSIVFATURA'],
            'seller_id'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'buyer_id'=>['required','string','regex:/^[0-9]{10,11}$/D'],
        ]);
        if ($validator->fails()) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Geçerli ETTN, taraf kimlikleri ve belge senaryosu girin.']);
        $settings=EdmSetting::query()->find(1);
        if (!$settings?->configured() || !$settings->revision || $settings->probe_status!=='ok') {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Önce test bağlantısını doğrulayın.']);
        }
        $d=$validator->validated();
        try {
            $result=$client->invoiceXmlEvidence($settings->username,$settings->password,strtolower($d['edm_uuid']),$d['edm_profile'],$d['seller_id'],$d['buyer_id']);
        } catch (Throwable) {
            $result=['status'=>'failed','data'=>null];
        }
        if (!EdmSetting::query()->whereKey(1)->where('revision',$settings->revision)->where('probe_status','ok')->exists()) {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Hesap değişti. Sorgulamayı yeniden yapın.']);
        }
        return $this->renderSettings($result,'invoice_evidence');
    }

    public function update(Request $request): RedirectResponse
    {
        // Always rotate both fields together; no credentials in old input.
        $validator = Validator::make($request->only('edm_username','edm_password'), [
            'edm_username'=>['required','string','max:255'],
            'edm_password'=>['required','string','max:1024'],
        ]);
        if ($validator->fails()) return redirect()->route('admin.edm.edit')->withErrors($validator);
        $data = $validator->validated();
        try {
            DB::transaction(function () use ($data): void {
                EdmSetting::query()->firstOrCreate(['id'=>1]);
                EdmSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail()->forceFill([
                    'username'=>$data['edm_username'],
                    'password'=>$data['edm_password'],
                    'revision'=>(string)Str::uuid(),
                    'probe_status'=>null,'counter_left'=>null,'checked_at'=>null,'auto_invoice'=>false,'auto_invoice_since'=>null,
                ])->save();
            }, 3);
        } catch (Throwable) {
            return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Bağlantı bilgileri güvenli şekilde kaydedilemedi.']);
        }
        return redirect()->route('admin.edm.edit')->with('success','Test hesabı kaydedildi. Bağlantıyı test edebilirsiniz.');
    }

    public function probe(EdmTestClient $client): RedirectResponse
    {
        $settings = EdmSetting::query()->find(1);
        if (!$settings?->configured() || !$settings->revision) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Önce test hesabınızı kaydedin.']);
        try {
            $result = $client->probe($settings->username,$settings->password);
        } catch (Throwable) {
            $result = ['status'=>'failed','counter'=>null];
        }
        // Do not publish a stale probe for credentials rotated during the call.
        $updated = EdmSetting::query()->whereKey(1)->where('revision',$settings->revision)->update([
            'probe_status'=>$result['status'],
            'counter_left'=>$result['counter'],
            'checked_at'=>now(),
        ]);
        if (!$updated) return redirect()->route('admin.edm.edit')->withErrors(['edm'=>'Hesap değişti. Bağlantıyı yeniden test edin.']);
        return redirect()->route('admin.edm.edit')->with('success','Bağlantı kontrolü tamamlandı. Sonucu aşağıda görebilirsiniz.');
    }
}
