@extends('admin.layout')
@section('title','Canlı Fatura Yönetimi | NEWTIC')
@section('content')
@php($scope=array_filter(['order'=>request()->integer('order') ?: null,'q'=>$search ?: null]))
<div class="invoice-workspace">
<header class="invoice-workspace-heading"><div><p class="admin-eyebrow">FATURA YÖNETİMİ</p><h1>Canlı Fatura Yönetimi</h1><p>Gerçek siparişlerin fatura ve belge işlemleri</p></div><a class="admin-secondary" href="{{ route('admin.invoices.index',$scope) }}">Test fatura yönetimi</a></header>
<div class="invoice-environment"><span @class(['invoice-chip','is-warning'=>$active])>{{ $active ? 'Canlı ortam seçili' : 'Test ortamı seçili' }}</span><span>Canlı gönderim gerçek mali belge oluşturur. @if($checkoutTest) Mağaza test siparişi modunda. @endif</span></div>
<nav class="invoice-workspace-nav invoice-live-nav" aria-label="Canlı fatura yönetimi bölümleri">
  @foreach(['waiting'=>['Bekleyenler',$orders->total(),'file-text'],'records'=>['Fatura kayıtları',$invoices->total(),'clipboard-list'],'settings'=>['Bağlantı ayarları',null,'settings']] as $key=>[$label,$count,$icon])
    <a href="{{ route('admin.edm.live',array_merge($scope,['view'=>$key])) }}" @if($activeView===$key) aria-current="page" @endif><x-admin-icon :name="$icon"/><span>{{ $label }}</span>@if($count!==null)<strong>{{ $count }}</strong>@endif</a>
  @endforeach
</nav>
@if($activeView!=='settings')
<form method="GET" action="{{ route('admin.edm.live') }}" class="invoice-search"><input type="hidden" name="view" value="{{ $activeView }}"><label for="live-invoice-search">Sipariş numarası</label><input id="live-invoice-search" name="q" value="{{ $search }}" maxlength="64" placeholder="Sipariş numarası ara" autocomplete="off"><button class="admin-primary" type="submit">Ara</button>@if($search||request()->integer('order'))<a class="admin-secondary" href="{{ route('admin.edm.live',['view'=>$activeView]) }}">Temizle</a>@endif</form>
@endif
<section class="admin-panel invoice-workspace-panel" id="edm-live-order-actions" style="scroll-margin-top:100px" @if($activeView!=='waiting') hidden @endif>
  <h2>Fatura bekleyen gerçek siparişler</h2>
  <p>Alıcının mükellefiyeti EDM üzerinden sorgulanır. Kimlik vermeyen vergi mükellefi olmayan nihai tüketici için ayrı onay gerekir. Eksik KDV/sevk bilgileri otomatik işlenmez. İlk canlı belgeyi kontrol ederek gönderin.</p>
  @forelse($orders as $order)
    <details class="invoice-item invoice-item-action" @if(request()->integer('order')===$order->id) open @endif><summary>{{ $order->order_number }} · {{ number_format($order->total_cents/100,2,',','.') }} TL</summary>
      <form method="POST" action="{{ route('admin.edm.live.load',['order'=>$order->id]) }}" class="admin-form" data-order-progress="Fatura taslağı oluşturuluyor">@csrf<input type="hidden" name="return_view" value="waiting">
        <label class="admin-check"><input type="checkbox" name="confirm_anonymous_consumer" value="1"> Yalnızca TCKN vermeyen, vergi mükellefi olmayan bireysel nihai tüketici için kimlik istisnası uygulanmasını onaylıyorum.</label>
        <label>e-Fatura posta kutusu (birden çok etiket varsa)<input name="alias" maxlength="259"></label>
        <label>Kargo KDV oranı<select name="shipping_rate"><option value="">Seçiniz (kargo varsa)</option><option value="1">%1</option><option value="10">%10</option><option value="20">%20</option></select></label>
        <p>e-Arşiv internet satışı ise gerçek ödeme ve sevk bilgilerini girin.</p>
        <label>Ödeme tarihi<input type="date" name="payment_date"></label><label>Sevk tarihi<input type="date" name="dispatch_date"></label>
        <label>Taşıyıcı VKN<input name="carrier_vkn" maxlength="10"></label><label>Taşıyıcı unvanı<input name="carrier_title" maxlength="255"></label>
        <label class="admin-check"><input type="checkbox" name="confirm_metadata" value="1"> Ödeme ve sevk bilgilerinin doğruluğunu onaylıyorum.</label>
        <label class="admin-check"><input type="checkbox" name="confirm_load" value="1" required> Gerçek EDM taslağının oluşturulmasını onaylıyorum.</label>
        <button class="admin-primary" type="submit" @disabled(!$active||$checkoutTest)>Canlı fatura oluştur</button>
      </form>
    </details>
  @empty<p>Fatura bekleyen uygun gerçek sipariş bulunamadı.</p>@endforelse
  {{ $orders->appends(['view'=>'waiting'])->links() }}
</section>
<section class="admin-panel invoice-workspace-panel" @if($activeView!=='records') hidden @endif>
  <h2>Canlı fatura kayıtları</h2>
  @forelse($invoices as $invoice)
    <article class="invoice-item">
    <div class="admin-detail-line"><span>{{ $invoice->order_number }} · {{ $invoice->profile }} · {{ $invoice->invoice_number ?? 'Numara doğrulanmadı' }}</span><strong>{{ ['draft_acknowledged'=>'Taslak kabul edildi','transport_started'=>'İşlem başladı','unconfirmed'=>'Belirsiz'][$invoice->load_state] ?? $invoice->load_state }}</strong></div>
    <p class="invoice-status-line">Gönderim: {{ ['accepted_for_processing'=>'EDM kabul etti','confirmed_via_readback'=>'EDM belge sorgusuyla doğrulandı','transport_started'=>'Gönderim başladı','unconfirmed'=>'Belirsiz'][$invoice->send_state] ?? 'Başlatılmadı' }} · Durum: {{ $invoice->portal_state ?? 'Sorgulanmadı' }} {{ $invoice->diagnostic ?? '' }}</p>
    @if($invoice->invoice_number || in_array($invoice->load_state,['unconfirmed','transport_started'],true))
      <form method="POST" action="{{ route('admin.edm.live.refresh',['invoice'=>$invoice->id]) }}" data-order-progress="Fatura durumu sorgulanıyor">@csrf<input type="hidden" name="return_view" value="records"> <button type="submit" class="admin-secondary">Durum ve belgeleri sorgula</button></form>
    @endif
    @if($invoice->load_state==='draft_acknowledged' && $invoice->send_state===null && $active && !$checkoutTest)
      <form method="POST" action="{{ route('admin.edm.live.send',['invoice'=>$invoice->id]) }}" class="admin-form" data-order-progress="Fatura EDM’ye gönderiliyor">@csrf<input type="hidden" name="return_view" value="records">
        <label class="admin-check"><input type="checkbox" name="confirm_send" value="1" required> Gerçek faturanın nihai EDM gönderimini onaylıyorum.</label>
        <button class="admin-primary" type="submit">Nihai faturayı gönder</button>
      </form>
    @endif
    @if($invoice->portal_state==='send_succeeded' && $invoice->final_xml_sha256 && $invoice->final_pdf_sha256)
      <a href="{{ route('admin.edm.live.download',['invoice'=>$invoice->id,'format'=>'pdf']) }}" data-order-pdf="Fatura hazırlanıyor" data-order-preview>PDF görüntüle</a> · <a href="{{ route('admin.edm.live.download',['invoice'=>$invoice->id,'format'=>'xml']) }}">XML indir</a>
    @endif
    </article>
  @empty<p>Henüz canlı fatura yok.</p>@endforelse
  {{ $invoices->appends(['view'=>'records'])->links() }}
</section>
<section class="admin-panel invoice-workspace-panel" @if($activeView!=='settings') hidden @endif>
  <h2>Çalışma ortamı: {{ $active ? 'Canlı' : 'Test' }}</h2>
  <p>Canlı ortam gerçek mali belge oluşturur. Seçim tek başına belge göndermez.</p>
  @if($checkoutTest)<p>Mağaza test siparişi modunda. Canlı fatura gönderimi için gerçek satış ortamı gerekir.</p>@endif
  <form method="POST" action="{{ route('admin.edm.live.select') }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="settings">
    <label>Ortam<select name="mode"><option value="test" @selected(!$active)>Test</option><option value="live" @selected($active)>Canlı</option></select></label>
    <label class="admin-check"><input type="checkbox" name="confirm_live" value="1"> Canlı ortamın gerçek mali belgeler oluşturabileceğini onaylıyorum.</label>
    <button class="admin-primary" type="submit">Ortamı kaydet</button>
  </form>
</section>
<section class="admin-panel invoice-workspace-panel" @if($activeView!=='settings') hidden @endif>
  <h2>Canlı EDM hesabı</h2>
  @if($configured)<p>Doğrulanmış firma: {{ $merchantTitle }} · Servis: {{ $endpoint }}</p>@endif
  <p>EDM'nin firmanıza tahsis ettiği HTTPS EFaturaEDM.svc adresini ve web servis erişim bilgilerini kullanın. Bu form yalnızca bağlantı, firma ve seri doğrular.</p>
  <form method="POST" action="{{ route('admin.edm.live.configure') }}" enctype="multipart/form-data" class="admin-form">@csrf<input type="hidden" name="return_view" value="settings">
    <label>Canlı servis adresi<input type="url" name="endpoint" required maxlength="512" value="{{ $endpoint ?? '' }}" placeholder="https://…edmbilisim.com.tr/EFaturaEDM/EFaturaEDM.svc"></label>
    <label>Canlı kullanıcı adı<input name="username" required maxlength="255" autocomplete="off"></label>
    <label>Canlı şifre<input name="password" required type="password" maxlength="1024" autocomplete="new-password"></label>
    <label>Firma VKN/TCKN<input name="seller_id" inputmode="numeric" required maxlength="11"></label>
    <label>Firma adresi<input name="address" required maxlength="1000"></label>
    <label>İlçe<input name="district" required maxlength="255"></label><label>İl<input name="city" required maxlength="255"></label>
    <label>Vergi dairesi<input name="tax_office" required maxlength="255"></label>
    <label>Şahıs firması adı<input name="first_name" maxlength="255"></label><label>Şahıs firması soyadı<input name="last_name" maxlength="255"></label>
    <label>Aktif e-Fatura serisi<input name="einvoice_series" maxlength="3"></label>
    <label>Aktif internet e-Arşiv serisi<input name="archive_series" maxlength="3"></label>
    <label>Onaylı e-Fatura XSLT şablonu<input name="template" type="file" accept=".xsl,.xslt"></label>
    <label class="admin-check"><input type="checkbox" name="confirm_live_account" value="1" required> Bu canlı hesap ve firma bilgilerini kullanmaya yetkiliyim.</label>
    <button class="admin-primary" type="submit">Canlı hesabı doğrula ve kaydet</button>
  </form>
</section>
</div>
@endsection
