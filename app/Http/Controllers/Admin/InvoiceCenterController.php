<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EdmSetting;
use App\Models\EdmSubmissionAttempt;
use App\Services\Invoices\EdmSubmissionJournal;
use App\Services\Invoices\EdmTestClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Local preparations and observed sandbox evidence, not a fiscal archive. */
final class InvoiceCenterController extends Controller
{
    public function index(Request $request): Response
    {
        return response()->view('admin.invoices.index',$this->workspaceData($request))->header('Cache-Control','private, no-store, max-age=0');
    }

    /** Read-only, order-scoped data for the shared invoice panels. */
    public function workspaceData(Request $request, ?int $scopeOrderId=null): array
    {
        $orderId=$scopeOrderId??$request->integer('order');
        $search=$scopeOrderId!==null?'':$request->query('q','');
        $search=is_string($search)?trim($search):'';
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$search)) $search='';
        $filter=$scopeOrderId!==null?'all':$request->query('state','all');
        if (!is_string($filter) || !in_array($filter,['all','local','uncertain','observed'],true)) $filter='all';
        $query=DB::table('invoice_preparations as p')
            ->join('orders as o','o.id','=','p.order_id')
            ->leftJoin('edm_submission_attempts as a','a.invoice_preparation_id','=','p.id')
            ->when($orderId>0,fn($q)=>$q->where('p.order_id',$orderId))
            ->when($search!=='',fn($q)=>$q->where('o.order_number','like','%'.$search.'%'));
        $counts=[
            'all'=>(clone $query)->count(),
            'local'=>(clone $query)->whereNull('a.id')->count(),
            'uncertain'=>(clone $query)->where('a.state','outcome_unknown')->count(),
            'observed'=>(clone $query)->where('a.state','provider_record_found')->count(),
        ];
        if ($filter==='local') $query->whereNull('a.id');
        elseif ($filter==='uncertain') $query->where('a.state','outcome_unknown');
        elseif ($filter==='observed') $query->where('a.state','provider_record_found');
        $account=EdmSetting::query()->find(1);
        $revision=$account?->configured() && $account->probe_status==='ok' ? $account->revision : null;
        // Select only allowlisted metadata; never decrypt snapshot or select
        // credentials, raw XML, payload hashes or customer contact fields.
        $rows=$query->select('p.id','p.order_id','p.uuid','p.gross_cents','p.created_at',
            'o.order_number','o.is_test','o.currency','a.id as attempt_id','a.state',
            'a.profile','a.last_load_result','a.last_lookup_state','a.last_portal_state','a.last_portal_token',
            'a.last_gib_code','a.observed_invoice_number','a.last_lookup_at')
            ->selectRaw('CASE WHEN a.account_revision = ? AND o.is_test = ? THEN 1 ELSE 0 END AS can_reconcile',[$revision,true])
            ->orderByDesc('p.id')->paginate(20,['*'],'page',$scopeOrderId!==null?1:null)->withQueryString();
        $pending=\App\Services\Invoices\InvoiceDispatch::pending()->when($orderId>0,fn($q)=>$q->where('orders.id',$orderId))->when($search!=='',fn($q)=>$q->where('orders.order_number','like','%'.$search.'%'))->select('id','order_number','status','total_cents','shipping_cents','currency')
            ->withCount(['items as missing_vat_count'=>fn($q)=>$q->whereNull('vat_rate')])
            ->with(['items'=>fn($q)=>$q->whereNull('vat_rate')->select('id','order_id','product_id','product_name','vat_rate'),'items.product:id,vat_rate'])
            ->latest('id')->paginate(20,['*'],'waiting_page',$scopeOrderId!==null?1:null)->withQueryString();
        $dispatches=DB::table('invoice_dispatch_requests as q')->join('orders as o','o.id','=','q.order_id')
            ->when($orderId>0,fn($q)=>$q->where('q.order_id',$orderId))->when($search!=='',fn($q)=>$q->where('o.order_number','like','%'.$search.'%'))->select('q.id','q.order_id','q.state','q.diagnostic','o.order_number')->latest('q.id')->paginate(20,['*'],'queue_page',$scopeOrderId!==null?1:null)->withQueryString();
        $activeView=$request->query('view');
        if (!is_string($activeView)||!in_array($activeView,['waiting','queue','records','settings'],true)) {
            $activeView=$request->has('state')||$request->has('page')?'records':($request->has('queue_page')?'queue':($orderId>0&&$pending->total()===0?($counts['all']>0?'records':($dispatches->total()>0?'queue':'waiting')):'waiting'));
        }
        $auto=(bool)$account?->auto_invoice; $shippingVat=$account?->shipping_vat_rate;
        $archiveMetadata=DB::table('edm_archive_order_metadata')->whereIn('order_id',$pending->getCollection()->pluck('id'))->select('order_id','series','confirmed_at','buyer_classification')->get()->keyBy('order_id');
        $typeDecisions=[];
        if ($account&&$revision!==null) {
            foreach (\App\Models\Order::query()->whereIn('id',$pending->getCollection()->pluck('id'))->get() as $candidate) {
                $decision=\App\Services\Invoices\EdmOrderTypeRouter::current($candidate,$account);
                if ($decision) $typeDecisions[$candidate->id]=$decision;
            }
        }
        $archiveCurrent=[];
        if ($account && $archiveMetadata->isNotEmpty()) {
            foreach (\App\Models\Order::query()->whereIn('id',$archiveMetadata->keys())->get() as $reserved) {
                $archiveCurrent[$reserved->id]=\App\Services\Invoices\EdmArchiveOrderMetadata::verified($reserved,$account);
            }
        }
        $dispatchReady=\App\Services\Invoices\InvoiceDispatch::ready($account);
        $archiveLoadReady=\App\Services\Invoices\EdmArchiveOrderLoad::ready($account);
        $archiveFinalReady=\App\Services\Invoices\EdmOrderSend::archiveReady($account);
        $archiveAuto=DB::table('edm_archive_automation_settings')->where('id',1)->where('account_revision',$revision)->value('enabled');
        $archiveAutoFinal=DB::table('edm_archive_automation_settings')->where('id',1)->where('account_revision',$revision)->value('final_enabled');
        $archiveAutoIdentified=DB::table('edm_archive_automation_settings')->where('id',1)->where('account_revision',$revision)->value('identified_enabled');
        $archiveAutoRequests=DB::table('edm_archive_automation_requests as r')->join('orders as o','o.id','=','r.order_id')
            ->where('r.account_revision',$revision)->when($orderId>0,fn($q)=>$q->where('r.order_id',$orderId))->select('o.order_number','r.state','r.diagnostic','r.final_state','r.final_diagnostic')->latest('r.id')->limit(20)->get();
        $merchantProfile=\App\Services\Invoices\EdmMerchantProfile::current($account);
        $merchantScope=\App\Services\Invoices\EdmMerchantProfile::scope($account);
        $canQueue=$merchantScope&&$revision!==null;
        $attemptIds=$rows->getCollection()->pluck('attempt_id')->filter()->all();
        $documents=DB::table('edm_order_documents')->whereIn('attempt_id',$attemptIds)->where('account_revision',$revision)->select('attempt_id','format','byte_count','signature_present')->get()->groupBy('attempt_id');
        $documentChecks=DB::table('edm_order_document_checks')->whereIn('attempt_id',$attemptIds)->where('account_revision',$revision)->get()->groupBy('attempt_id');
        $sendRequests=DB::table('edm_order_send_requests')->whereIn('attempt_id',$attemptIds)->where('account_revision',$revision)->select('attempt_id','state','diagnostic')->get()->keyBy('attempt_id');
        return compact('activeView','search','documents','documentChecks','sendRequests','rows','counts','filter','pending','dispatches','auto','shippingVat','dispatchReady','canQueue','archiveMetadata','archiveCurrent','archiveLoadReady','archiveFinalReady','archiveAuto','archiveAutoFinal','archiveAutoIdentified','archiveAutoRequests','typeDecisions','merchantProfile','merchantScope');
    }

    private function workspaceBack(?int $singleOrder=null): RedirectResponse
    {
        if ($back=\App\Support\OrderInvoiceReturn::redirect($singleOrder)) return $back;
        $view=request()->input('return_view');
        return redirect()->route('admin.invoices.index',is_string($view)&&in_array($view,['waiting','queue','records','settings'],true)?['view'=>$view]:[]);
    }

    public function createInvoices(Request $request,\App\Services\Invoices\InvoiceDispatch $dispatch): RedirectResponse
    {
        $data=$request->validate(['orders'=>['required','array','min:1','max:20'],'orders.*'=>['required','integer','distinct','exists:orders,id'],
            'shipping_rate'=>['nullable','integer','in:1,10,20'], 'missing_product_rate'=>['nullable','integer','in:1,10,20']]);
        $count=0; $failed=[];
        foreach ($data['orders'] as $id) {
            try {$dispatch->enqueue((int)$id,$request->user()->id,isset($data['shipping_rate'])?(int)$data['shipping_rate']:null,'manual',isset($data['missing_product_rate'])?(int)$data['missing_product_rate']:null);$count++;}
            catch (\DomainException $e) {$failed[]='#'.$id.': '.$e->getMessage();}
        }
        $back=$count>0 && !$failed && $request->input('return_view')==='waiting'
            ? redirect()->route('admin.invoices.index',['view'=>'queue']) : $this->workspaceBack(count($data['orders'])===1?(int)$data['orders'][0]:null);
        if ($count>0) $back->with('success',$count.' fatura oluşturma isteği kaydedildi. EDM sonucu işlem merkezinde gösterilecek.');
        if ($failed) $back->withErrors(['invoice'=>implode(' | ',$failed)]);
        return $back;
    }

    public function settings(Request $request): RedirectResponse
    {
        $d=$request->validate(['auto_invoice'=>['required','boolean'],'shipping_vat_rate'=>['nullable','integer','in:1,10,20']]);
        DB::transaction(function()use($d){
            $a=EdmSetting::query()->firstOrCreate(['id'=>1]);
            $a=EdmSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $enabled=(bool)$d['auto_invoice'];
            $a->forceFill(['auto_invoice'=>$enabled,'auto_invoice_since'=>$enabled?($a->auto_invoice_since??now()):null,
                'shipping_vat_rate'=>$d['shipping_vat_rate']??null])->save();
        },3);
        return $this->workspaceBack()->with('success','Faturalandırma tercihleri kaydedildi.');
    }

    public function confirmEinvoiceRoute(Request $request,\App\Models\Order $order,\App\Services\Invoices\EdmEinvoiceOrderRoute $routes,EdmTestClient $client): RedirectResponse
    {
        $d=$request->validate(['confirm_test_recipient'=>['required','accepted'],'alias'=>['nullable','string','max:259']]);
        try {$a=EdmSetting::query()->findOrFail(1);$routes->confirm($order,$a,$client,$request->user()->id,$d['alias']??null);}
        catch(Throwable){return $this->workspaceBack()->withErrors(['invoice'=>'e-Fatura test alıcı rotası doğrulanamadı. Kimlik, yetki ve posta kutusu etiketini kontrol edin.']);}
        return $this->workspaceBack()->with('success','e-Fatura test alıcı rotası doğrulandı. Sipariş fatura oluşturma işlemine alınabilir.');
    }

    public function archiveAutomationSettings(Request $request,\App\Services\Invoices\EdmArchiveAutomation $automation): RedirectResponse
    {
        $enabled=$request->boolean('enabled');
        $d=$request->validate(['enabled'=>['required','boolean'],'address'=>[$enabled?'required':'nullable','string','max:1000'],
            'district'=>[$enabled?'required':'nullable','string','max:255'],'city'=>[$enabled?'required':'nullable','string','max:255'],
            'tax_office'=>[$enabled?'required':'nullable','string','max:255'],'confirm_test'=>[$enabled?'accepted':'nullable'],'identified_enabled'=>['sometimes','boolean'],'confirm_identified'=>[$enabled&&$request->boolean('identified_enabled')?'accepted':'nullable'],'final_enabled'=>['sometimes','boolean'],'confirm_final'=>[$enabled&&$request->boolean('final_enabled')?'accepted':'nullable']]);
        try {$automation->configure($request->user()->id,$enabled,$d,$enabled&&$request->boolean('final_enabled'),$enabled&&$request->boolean('identified_enabled'));}
        catch(Throwable){return $this->workspaceBack()->withErrors(['invoice'=>'Otomatik e-Arşiv test ayarı doğrulanamadı.']);}
        return $this->workspaceBack()->with('success',$enabled?'Otomatik e-Arşiv test taslakları etkinleştirildi.':'Otomatik e-Arşiv test taslakları kapatıldı.');
    }

    public function refreshDocuments(EdmSubmissionAttempt $attempt,\App\Services\Invoices\EdmOrderDocuments $documents,EdmTestClient $client): RedirectResponse
    {
        try {$r=$documents->refresh($attempt->id,$client);}catch(Throwable) {
            return $this->workspaceBack()->withErrors(['invoice'=>'Belge sorgusu doğrulanamadı.']);
        }
        return $this->workspaceBack()->with('success','EDM belge sorgusu tamamlandı. XML/PDF durumları listede gösteriliyor.');
    }
    public function shareTestDocuments(Request $request,EdmSubmissionAttempt $attempt,\App\Services\Invoices\EdmCustomerTestDocuments $service): RedirectResponse
    {
        $request->validate(['confirm_test_share'=>['required','accepted']]);
        try {$service->share($attempt->id,$request->user()->id);}
        catch(Throwable) {return $this->workspaceBack()->withErrors(['invoice'=>'Test belgeleri paylaşılamadı. Sipariş hesabı, güncel taslak durumu ve doğrulanmış PDF/XML kayıtlarını kontrol edin.']);}
        return $this->workspaceBack()->with('success','Test taslağı belgeleri yalnızca sipariş sahibine açıldı. Resmî fatura değildir.');
    }

    public function revokeTestDocuments(Request $request,EdmSubmissionAttempt $attempt,\App\Services\Invoices\EdmCustomerTestDocuments $service): RedirectResponse
    {
        $service->revoke($attempt->id,$request->user()->id);
        return $this->workspaceBack()->with('success','Test belge erişimi kaldırıldı.');
    }

    public function downloadDocument(EdmSubmissionAttempt $attempt,string $format): Response
    {
        $d=\App\Services\Invoices\EdmOrderDocuments::download($attempt->id,$format);
        return response($d['bytes'],200,[
            'Content-Type'=>$format==='pdf'?'application/pdf':'application/xml',
            'Content-Disposition'=>'attachment; filename="'.$d['number'].'.'.$format.'"',
            'Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'",
        ]);
    }
    public function sendDraft(Request $request,EdmSubmissionAttempt $attempt,\App\Services\Invoices\EdmOrderSend $service,EdmTestClient $client): RedirectResponse
    {
        $request->validate(['confirm_send'=>['required','accepted']]);
        try {$state=$service->submit($attempt->id,$request->user()->id,$client);}
        catch(Throwable) {return $this->workspaceBack()->withErrors(['invoice'=>'Gönderim koşulları doğrulanamadı veya önceki gönderim kaydı var. Yeniden yükleme yapmayın.']);}
        return $this->workspaceBack()->with('success',$state==='accepted_for_processing'?'EDM gönderim isteğini kabul etti; nihai durum ayrıca sorgulanmalıdır.':'Gönderim sonucu belirsiz. Tekrar gönderilmez; durumu sorgulayın.');
    }
    public function orderPreflight(Request $request,\App\Models\Order $order,\App\Services\Invoices\EdmOrderArchivePreflight $service,EdmTestClient $client): Response|RedirectResponse
    {
        abort_unless(\App\Services\Invoices\EdmStoreScope::sandboxOrders()&&$order->is_test,404);
        $v=\Illuminate\Support\Facades\Validator::make($request->only('seller_id','synthetic_confirm','anonymous_test','confirm_metadata','payment_date','dispatch_date','carrier_vkn','carrier_title','save_metadata','archive_series','replace_metadata'),[
            'seller_id'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'synthetic_confirm'=>['required','accepted'],'anonymous_test'=>['nullable','boolean'],
            'confirm_metadata'=>['sometimes','accepted'],
            'save_metadata'=>['sometimes','accepted'],
            'replace_metadata'=>['sometimes','accepted'],
            'archive_series'=>['nullable','required_with:save_metadata','regex:/^[A-Z0-9]{3}$/D'],
            'payment_date'=>['nullable','required_with:confirm_metadata','date_format:Y-m-d'],
            'dispatch_date'=>['nullable','required_with:confirm_metadata','date_format:Y-m-d'],
            'carrier_vkn'=>['nullable','required_with:confirm_metadata','string','regex:/^[0-9]{10}$/D'],
            'carrier_title'=>['nullable','required_with:confirm_metadata','string','max:255'],
        ]);
        if ($v->fails()) return $this->workspaceBack()->withErrors(['invoice'=>'Test firma kimliğini, onayları ve varsa ödeme/sevk bilgilerini kontrol edin.']);
        $a=EdmSetting::query()->find(1);
        abort_unless($a?->configured()&&$a->probe_status==='ok',409);
        try {
            $data=$v->validated();
            $metadata=array_intersect_key($data,array_flip(['confirm_metadata','payment_date','dispatch_date','carrier_vkn','carrier_title']));
            if ($request->boolean('replace_metadata')&&!$request->boolean('save_metadata')) {
                throw new \DomainException('ARCHIVE_METADATA_CONFIRMATION');
            }
            if ($request->boolean('save_metadata')) {
                $r=app(\App\Services\Invoices\EdmArchiveOrderMetadata::class)->confirm($order,$a,$client,$request->user()->id,$data['seller_id'],$data['archive_series'],$request->boolean('anonymous_test'),$metadata,$request->boolean('replace_metadata'));
                $r['metadata_saved']=true;
            } else $r=$service->inspect($order,$a,$client,$data['seller_id'],$request->boolean('anonymous_test'),$metadata);
        }
        catch(\DomainException $e) {
            $message=match($e->getMessage()) {
                'ARCHIVE_METADATA_CONFIRMATION','ARCHIVE_METADATA_ALREADY_CONFIRMED'=>'Hazırlık kayıt onayı eksik veya önceki kayıt mevcut.',
                'ARCHIVE_METADATA_CHANGED'=>'Sipariş veya hazırlık bilgileri değişti. Yeniden kontrol edin.',
                'ARCHIVE_METADATA_ACCOUNT_CHANGED'=>'EDM hesabı veya mağaza alan adı değişmiş; önceki hazırlık bu hesaba taşınamaz.',
                'ARCHIVE_EXISTING_INVOICE'=>'Bu sipariş için bir fatura işlemi mevcut. Yeni hazırlık kaydedilmedi.',
                'ARCHIVE_AMOUNTS_UNVERIFIED'=>'Sipariş tutarları veya KDV bilgileri doğrulanamadı.',
                'ARCHIVE_METADATA_UNVERIFIED'=>'Alıcı, seri, ödeme veya sevk bilgileri doğrulanamadı.',
                default=>'Sipariş ön kontrolü doğrulanamadı.',
            };
            return $this->workspaceBack()->withErrors(['invoice'=>$message.' Fatura gönderilmedi.']);
        }
        catch(Throwable) {return $this->workspaceBack()->withErrors(['invoice'=>'Sipariş ön kontrolü doğrulanamadı. Fatura gönderilmedi.']);}
        return response()->view('admin.invoices.order-preflight',['result'=>$r,'orderNumber'=>$order->order_number,'returnOrder'=>request()->input('return_view')==='order'?$order->id:null])
            ->header('Cache-Control','private, no-store, max-age=0');
    }

    public function archiveCandidate(Request $request,\App\Models\Order $order,\App\Services\Invoices\EdmArchiveOrderCandidate $service): Response|RedirectResponse
    {
        abort_unless(\App\Services\Invoices\EdmStoreScope::sandboxOrders()&&$order->is_test,404);
        $data=$request->validate([
            'name'=>['nullable','string','max:255'],'first_name'=>['nullable','string','max:255'],
            'last_name'=>['nullable','string','max:255'],'address'=>['required','string','max:1000'],
            'district'=>['required','string','max:255'],'city'=>['required','string','max:255'],
            'tax_office'=>['nullable','string','max:255'],'confirm_local'=>['required','accepted'],
        ]);
        unset($data['confirm_local']);
        $data=array_filter($data,static fn($value)=>$value!==null);
        try {$candidate=$service->build($order->id,$data);}
        catch(Throwable) {return $this->workspaceBack()->withErrors(['invoice'=>'e-Arşiv teknik XML hazırlanamadı. Güncel hazırlık, taraf kimlik/adres ve KDV bilgilerini kontrol edin. EDM gönderimi yapılmadı.']);}
        return response($candidate['xml'],200,[
            'Content-Type'=>'application/xml; charset=UTF-8',
            'Content-Disposition'=>'attachment; filename="newtic-arsiv-teknik-'.$candidate['uuid'].'.xml"',
            'Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'",
        ]);
    }

    public function archiveLoad(Request $request,\App\Models\Order $order,\App\Services\Invoices\EdmArchiveOrderLoad $service,EdmTestClient $client): RedirectResponse
    {
        abort_unless(\App\Services\Invoices\EdmStoreScope::sandboxOrders()&&$order->is_test,404);
        $data=$request->validate([
            'address'=>['required','string','max:1000'],'district'=>['required','string','max:255'],
            'city'=>['required','string','max:255'],'tax_office'=>['required','string','max:255'],
            'confirm_archive_load'=>['required','accepted'],
        ]);
        unset($data['confirm_archive_load']);
        try {$r=$service->submit($order->id,$request->user()->id,$data,$client);}
        catch(Throwable) {return $this->workspaceBack()->withErrors(['invoice'=>'e-Arşiv test yükleme koşulları sağlanmadı veya sonuç belirsiz. İşlem kaydını kontrol edin; tekrar yükleme yapmayın.']);}
        $back=$this->workspaceBack();
        return $r['load_status']==='draft_acknowledged'
            ?$back->with('success','EDM e-Arşiv test taslağını kabul etti. Belge durumunu ve PDF/XML kayıtlarını sorgulayın.')
            :$back->withErrors(['invoice'=>'EDM e-Arşiv taslağı doğrulanamadı. Tekrar yüklenmez; durumunu sorgulayın. '.($r['diagnostic']??'')]);
    }

    public function classifyBuyer(Request $request,EdmTestClient $client): Response
    {
        abort_unless(\App\Services\Invoices\InvoiceDispatch::staging(),404);
        $d=$request->validate(['identifier'=>['required','string','regex:/^[0-9]{10,11}$/D','not_in:11111111111']]);
        $a=EdmSetting::query()->find(1);
        abort_unless($a?->configured()&&$a->probe_status==='ok',409);
        $r=$client->taxpayer($a->username,$a->password,$d['identifier']);
        $valid=EdmSetting::query()->whereKey(1)->where('revision',$a->revision)->where('probe_status','ok')->exists();
        $kind=$valid?\App\Services\Invoices\EdmOrderArchivePreflight::documentType($r):'unknown';
        $type=['einvoice'=>'e-Fatura','archive_candidate'=>'e-Arşiv adayı — satış ve sevk bilgileri doğrulanmalı','unknown'=>'Belge türü doğrulanamadı'][$kind];
        return response()->view('admin.invoices.buyer-check',compact('type'))->header('Cache-Control','private, no-store');
    }

    public function reconcile(EdmSubmissionAttempt $attempt,EdmSubmissionJournal $journal,EdmTestClient $client): RedirectResponse
    {
        // Existing persisted reservation only; no new claim or upload.
        $eligible=DB::table('invoice_preparations as p')->join('orders as o','o.id','=','p.order_id')
            ->where('p.id',$attempt->invoice_preparation_id)->where('o.is_test',true)
            ->where('p.uuid',$attempt->uuid)->exists();
        abort_unless($eligible,404);
        try {
            $journal->reconcile($attempt->id,$client);
        } catch (Throwable) {
            return $this->workspaceBack()->withErrors(['invoice'=>'EDM sorgusu doğrulanamadı. Hesap değişmiş olabilir. Yeniden yükleme yapmayın.']);
        }
        return $this->workspaceBack()->with('success','EDM durum sorgusu kaydedildi. Bu işlem fatura göndermez.');
    }
}
