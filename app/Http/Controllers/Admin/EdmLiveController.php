<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EdmLiveAccount;
use App\Models\Order;
use App\Services\Invoices\EdmLiveConfiguration;
use App\Services\Invoices\EdmLiveInvoiceService;
use App\Services\Invoices\InvoiceDispatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;
use DomainException;

final class EdmLiveController extends Controller
{
    public function index(Request $request)
    {
        return response()->view('admin.edm-live',$this->workspaceData($request))->header('Cache-Control','private, no-store, max-age=0');
    }

    /** Read-only data, explicitly scoped to the selected order when embedded. */
    public function workspaceData(Request $request, ?int $scopeOrderId=null): array
    {
        $a=EdmLiveAccount::query()->find(1);
        $orderId=$scopeOrderId??$request->integer('order');
        $search=$scopeOrderId!==null?'':$request->query('q','');
        $search=is_string($search)?trim($search):'';
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$search)) $search='';
        $orders=InvoiceDispatch::eligible()->where('is_test',false)
            ->when($orderId>0,fn($q)=>$q->where('orders.id',$orderId))
            ->when($search!=='',fn($q)=>$q->where('orders.order_number','like','%'.$search.'%'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('edm_live_invoices as i')->whereColumn('i.order_id','orders.id'))
            ->latest('id')->paginate(20,['id','order_number','status','total_cents','currency','invoice_type'],'orders',$scopeOrderId!==null?1:null)->withQueryString();
        $invoices=DB::table('edm_live_invoices as i')->join('orders as o','o.id','=','i.order_id')
            ->select('i.id','i.profile','i.invoice_number','i.load_state','i.send_state','i.portal_state','i.diagnostic','i.final_xml_sha256','i.final_pdf_sha256','o.order_number')
            ->when($orderId>0,fn($q)=>$q->where('i.order_id',$orderId))
            ->when($search!=='',fn($q)=>$q->where('o.order_number','like','%'.$search.'%'))
            ->latest('i.id')->paginate(20,['*'],'invoices',$scopeOrderId!==null?1:null)->withQueryString();
        $activeView=$request->query('view');
        if (!is_string($activeView)||!in_array($activeView,['waiting','records','settings'],true)) $activeView=$request->has('invoices')||($orderId>0&&$orders->total()===0&&$invoices->total()>0)?'records':'waiting';
        return ['activeView'=>$activeView,'search'=>$search,'configured'=>$a!==null,'active'=>$a?->active??false,'endpoint'=>$a?->endpoint,
            'merchantTitle'=>$a?->profile['title']??null,'orders'=>$orders,'invoices'=>$invoices,
            'checkoutTest'=>(bool)config('newtic.checkout_test_mode',true)];
    }
    private function back(string $message,bool $ok=true)
    {
        $view=request()->input('return_view');
        $back=\App\Support\OrderInvoiceReturn::redirect()??redirect()->route('admin.edm.live',is_string($view)&&in_array($view,['waiting','records','settings'],true)?['view'=>$view]:[]);
        return $ok?$back->with('success',$message):$back->withErrors(['edm'=>$message]);
    }
    private function failure(Throwable $e)
    {
        $code=$e instanceof DomainException&&preg_match('/^LIVE_[A-Z0-9_]{1,75}$/D',$e->getMessage())?$e->getMessage():'EDM_LIVE_VALIDATION_OR_CONNECTION';
        return $this->back('İşlem doğrulanamadı ('.$code.'). Mevcut fatura kaydını kontrol edin; belirsiz gönderimi tekrar etmeyin.',false);
    }
    public function configure(Request $r,EdmLiveConfiguration $config)
    {
        $v=Validator::make($r->all(),['endpoint'=>['required','string','max:512'],'username'=>['required','string','max:255'],
            'password'=>['required','string','max:1024'],'seller_id'=>['required','regex:/^[0-9]{10,11}$/D','not_in:11111111111'],
            'address'=>['required','string','max:1000'],'district'=>['required','string','max:255'],'city'=>['required','string','max:255'],
            'tax_office'=>['required','string','max:255'],'first_name'=>['nullable','string','max:255'],'last_name'=>['nullable','string','max:255'],
            'einvoice_series'=>['nullable','regex:/^[A-Z0-9]{3}$/D'],'archive_series'=>['nullable','regex:/^[A-Z0-9]{3}$/D'],
            'template'=>['nullable','file','max:512'],'confirm_live_account'=>['required','accepted']]);
        if ($v->fails()) return $this->back('Canlı hesap bilgilerini, firma adresini ve serileri kontrol edin.',false);
        try {$config->configure($r->user()->id,$v->validated(),$r->file('template')?->get());}
        catch(Throwable $e){return $this->failure($e);}
        return $this->back('Canlı hesap doğrulandı. Canlı ortamı ayrıca etkinleştirin.');
    }
    public function select(Request $r,EdmLiveConfiguration $config)
    {
        $v=Validator::make($r->all(),['mode'=>['required','in:test,live'],'confirm_live'=>['required_if:mode,live','nullable','accepted']]);
        if ($v->fails()) return $this->back('Ortam seçimini onaylayın.',false);
        try {$config->select($r->user()->id,$r->input('mode')==='live');}
        catch(Throwable $e){return $this->failure($e);}
        return $this->back('EDM ortamı değiştirildi. Hiçbir fatura otomatik gönderilmedi.');
    }
    public function load(Request $r,Order $order,EdmLiveInvoiceService $service)
    {
        $v=Validator::make($r->all(),['confirm_load'=>['required','accepted'],'alias'=>['nullable','string','max:259'],
            'shipping_rate'=>['nullable','integer','in:1,10,20'],'confirm_metadata'=>['nullable','accepted'],'confirm_anonymous_consumer'=>['nullable','accepted'],
            'payment_date'=>['nullable','date_format:Y-m-d'],'dispatch_date'=>['nullable','date_format:Y-m-d'],
            'carrier_vkn'=>['nullable','regex:/^[0-9]{10}$/D'],'carrier_title'=>['nullable','string','max:255']]);
        if ($v->fails()) return $this->back('Fatura bilgilerini kontrol edip taslak yüklemeyi onaylayın.',false);
        try {$result=$service->load($order->id,$r->user()->id,$v->validated());}
        catch(Throwable $e){return $this->failure($e);}
        if ($r->input('return_view')==='waiting') $r->merge(['return_view'=>'records']);
        return $this->back($result['accepted']?'Canlı EDM taslağı kabul edildi. Nihai gönderim ayrıca onaylanmalıdır.':'EDM taslak sonucu belirsiz; tekrar yüklemeyin.',$result['accepted']);
    }
    public function send(Request $r,int $invoice,EdmLiveInvoiceService $service)
    {
        if (!$r->boolean('confirm_send')) return $this->back('Gerçek fatura gönderimini onaylayın.',false);
        try {$ok=$service->send($invoice,$r->user()->id);}
        catch(Throwable $e){return $this->failure($e);}
        return $this->back($ok?'EDM nihai gönderim isteğini kabul etti. Durumunu sorgulayın.':'Gönderim sonucu belirsiz. Tekrar göndermeyin.',$ok);
    }
    public function refresh(int $invoice,EdmLiveInvoiceService $service)
    {
        try {$result=$service->refresh($invoice);}
        catch(Throwable $e){return $this->failure($e);}
        return $this->back('EDM durum ve belge kontrolü tamamlandı: '.$result['portal']);
    }
    public function download(int $invoice,string $format,EdmLiveInvoiceService $service)
    {
        try {$file=$service->download($invoice,$format);}
        catch(Throwable){abort(404);}
        return response($file['bytes'],200,['Content-Type'=>$format==='pdf'?'application/pdf':'application/xml',
            'Content-Disposition'=>'attachment; filename="'.$file['number'].'.'.$format.'"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
