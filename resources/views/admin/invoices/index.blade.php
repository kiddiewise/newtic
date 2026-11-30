@extends('admin.layout')
@section('title','Fatura Yönetim Merkezi | NEWTIC')
@section('content')
@php
  $scope=array_filter(['order'=>request()->integer('order') ?: null,'q'=>$search ?: null]);
  $labels=['all'=>'Tümü','local'=>'Yerel hazırlık','uncertain'=>'Sonuç belirsiz','observed'=>'EDM kaydı gözlemlendi'];
  $views=['waiting'=>['Bekleyenler',$pending->total(),'file-text'],'queue'=>['İşlem kuyruğu',$dispatches->total(),'clock'],'records'=>['EDM kayıtları',$counts['all'],'clipboard-list'],'settings'=>['Ayarlar',null,'settings']];
@endphp
<div class="invoice-workspace">
  <header class="invoice-workspace-heading"><div><p class="admin-eyebrow">SİPARİŞ YÖNETİMİ</p><h1>Fatura Yönetimi</h1><p>Fatura bekleyen siparişler ve EDM işlem kayıtları</p></div><a class="admin-secondary" href="{{ route('admin.edm.live', $scope) }}">Canlı fatura yönetimi <x-admin-icon name="arrow-right"/></a></header>
  <div class="invoice-environment"><span class="invoice-chip">Test ortamı</span><span>Bu bölümdeki test belgeleri resmî fatura değildir.</span></div>
  <nav class="invoice-workspace-nav" aria-label="Fatura yönetimi bölümleri">
    @foreach($views as $key=>[$label,$count,$icon])
      <a href="{{ route('admin.invoices.index',array_merge($scope,['view'=>$key])) }}" @if($activeView===$key) aria-current="page" @endif><x-admin-icon :name="$icon"/><span>{{ $label }}</span>@if($count!==null)<strong>{{ $count }}</strong>@endif</a>
    @endforeach
  </nav>
  @if($activeView!=='settings')
    <form method="GET" action="{{ route('admin.invoices.index') }}" class="invoice-search"><input type="hidden" name="view" value="{{ $activeView }}">@if($activeView==='records')<input type="hidden" name="state" value="{{ $filter }}">@endif<label for="invoice-search">Sipariş numarası</label><input id="invoice-search" name="q" value="{{ $search }}" maxlength="64" placeholder="Sipariş numarası ara" autocomplete="off"><button class="admin-primary" type="submit">Ara</button>@if($search||request()->integer('order'))<a class="admin-secondary" href="{{ route('admin.invoices.index',['view'=>$activeView]) }}">Temizle</a>@endif</form>
  @endif
  @if($activeView==='waiting' && !$dispatchReady)<p class="invoice-notice" role="status">EDM doğrulaması bekleniyor. Fatura oluşturma ve gönderim koşulları kontrol edilir. <a href="{{ route('admin.invoices.index',array_merge($scope,['view'=>'settings'])) }}">Ayarları aç</a></p>@endif
<section class="admin-panel invoice-workspace-panel" id="invoice-waiting" @if($activeView!=='waiting') hidden @endif>
  <div class="invoice-panel-heading"><div><h2>Fatura kesilmesi bekleyen siparişler</h2><p>{{ $pending->total() }} uygun sipariş · Tekli veya toplu işlem</p></div></div>
  <form method="POST" id="invoice-bulk" action="{{ route('admin.invoices.create') }}" data-order-progress="Fatura oluşturma isteği gönderiliyor">@csrf<input type="hidden" name="return_view" value="waiting"></form>
  <details class="invoice-option invoice-bulk-options" id="invoice-bulk-options"><summary><span>Toplu faturalandırma</span><span class="invoice-selection" data-invoice-selection>Seçim yapın</span></summary><div class="admin-form">
    <label>Kargo KDV oranı (gerekirse)<select name="shipping_rate" form="invoice-bulk"><option value="">Kayıtlı oranı kullan</option>@foreach([1,10,20] as $rate)<option value="{{ $rate }}">%{{ $rate }}</option>@endforeach</select></label>
    <label>Eksik ürün KDV oranı (eski siparişler)<select name="missing_product_rate" form="invoice-bulk"><option value="">Yalnızca kayıtlı ürün oranlarını kullan</option>@foreach([1,10,20] as $rate)<option value="{{ $rate }}">%{{ $rate }}</option>@endforeach</select></label>
    <p>Toplu oluşturma test amaçlıdır: yeni mağazalarda doğrulanmış alıcı rotası zorunludur. Yalnızca eski teknik prova mağazasında EDM örnek kimliği kullanılabilir. Resmî fatura oluşturmaz. e-Arşiv için sipariş ön kontrolünü ve doğrulanmış test yükleme seçeneğini kullanın.</p>
    <p>Seçim yalnızca KDV bilgisi boş ürün satırlarını tamamlar. Mevcut oranları değiştirmez. Farklı oranlı eski ürünler için siparişleri ayrı ayrı kontrol edin.</p>
    <button class="admin-primary" type="submit" form="invoice-bulk" @disabled(!$canQueue||$pending->isEmpty())>Seçilen faturaları oluştur</button>
  </div></details>
  @include('admin.invoices.pending-items')
  {{ $pending->appends(['view'=>'waiting'])->links() }}
</section>
<section class="admin-panel invoice-workspace-panel" id="invoice-queue" @if($activeView!=='queue') hidden @endif>
  <div class="invoice-panel-heading"><div><h2>Fatura işlem kuyruğu</h2><p>İstekler ve EDM taslak yanıtları</p></div></div>
  @forelse($dispatches as $dispatch)
    <article class="invoice-item"><div class="invoice-item-head"><a class="invoice-number" href="{{ route('admin.orders.show',['order'=>$dispatch->order_id]) }}">{{ $dispatch->order_number }}</a><span @class(['invoice-chip','is-warning'=>in_array($dispatch->state,['blocked','uncertain'],true)])>{{ ['queued'=>'Sırada','processing'=>'İşleniyor','acknowledged'=>'EDM taslak onayı','blocked'=>'İşlem engellendi','uncertain'=>'Sonuç doğrulanamadı'][$dispatch->state] ?? 'Bilinmiyor' }}</span></div>
    @if($dispatch->diagnostic)<details class="invoice-option"><summary>İşlem ayrıntısı</summary><p>{{ $dispatch->diagnostic }}</p></details>@endif
    <a class="admin-secondary" href="{{ route('admin.invoices.index',['order'=>$dispatch->order_id,'view'=>'records']) }}">EDM kayıtlarını aç</a></article>
  @empty <p>Henüz fatura oluşturma isteği yok.</p>@endforelse
  {{ $dispatches->appends(['view'=>'queue'])->links() }}
  <p class="invoice-muted">EDM taslak onayı nihai fatura düzenlendi anlamına gelmez. Belirsiz kayıtlar otomatik yeniden gönderilmez.</p>
</section>
<section class="admin-panel invoice-workspace-panel" id="invoice-records" @if($activeView!=='records') hidden @endif>
  <div class="invoice-panel-heading"><div><h2>EDM durum ve belge kayıtları</h2><p>Tekrar gönderim yerine mevcut kaydı sorgulayın.</p></div></div>
  <nav class="invoice-filter-list" aria-label="EDM durum filtresi">
    @foreach($labels as $key=>$label)
      <a href="{{ route('admin.invoices.index',array_merge($scope,['view'=>'records','state'=>$key])) }}" @if($filter===$key) aria-current="page" @endif>{{ $label }} <strong>{{ $counts[$key] }}</strong></a>
    @endforeach
  </nav>
  @include('admin.invoices.record-items')
  {{ $rows->appends(['view'=>'records'])->links() }}
</section>
<section class="admin-panel invoice-workspace-panel" id="invoice-settings" @if($activeView!=='settings') hidden @endif>
  <div class="invoice-panel-heading"><h2>Faturalandırma ayarları</h2><a class="admin-secondary" href="{{ route('admin.edm.edit') }}">EDM bağlantı ayarları</a></div>
  <details class="invoice-option"><summary>Alıcı mükellefiyet sorgusu</summary><form method="POST" action="{{ route('admin.invoices.buyer-check') }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="settings">
    <label>Alıcı mükellefiyet kontrolü<input name="identifier" inputmode="numeric" pattern="[0-9]{10,11}" maxlength="11" required autocomplete="off"></label>
    <button type="submit" class="admin-secondary">Belge türünü belirle</button>
  </form></details>
  <details class="invoice-option" open><summary>Otomatik faturalandırma ve KDV</summary><form method="POST" action="{{ route('admin.invoices.settings') }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="settings">
    <input type="hidden" name="auto_invoice" value="0">
    <label class="admin-check"><input type="checkbox" name="auto_invoice" value="1" @checked($auto)> Sipariş tamamlandığında otomatik belge türü kontrolü ve doğrulanmış e-Fatura test taslağı</label>
    <p>Varsayılan manuel. Otomatik seçim yalnızca etkinleştirmeden sonra tamamlanan sentetik test siparişlerine uygulanır. Belirsiz veya farklı alıcı rotası otomatik gönderilmez. e-Arşiv için ayrı otomasyon ayarı ve doğrulanmış sevk bilgileri gerekir.</p>
    <label>Kargo KDV oranı<select name="shipping_vat_rate"><option value="">Belirlenmedi</option>@foreach([1,10,20] as $rate)<option value="{{ $rate }}" @selected((int)$shippingVat===$rate)>%{{ $rate }}</option>@endforeach</select></label>
    <button type="submit" class="admin-secondary">Ayarları kaydet</button>
  </form></details>
  @if($canQueue && $merchantScope)
    <details class="invoice-option"><summary>Otomatik e-Arşiv test taslakları {{ $archiveAuto ? '(Açık)' : '(Kapalı)' }}</summary>
      <form method="POST" action="{{ route('admin.invoices.archive-automation') }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="settings">
        <input type="hidden" name="enabled" value="1">
        <p>Yalnızca etkinleştirmeden sonra tamamlanan, ödeme ve sevk bilgileri doğrulanmış sentetik siparişler. Eski siparişler işlenmez. Nihai test gönderimi ayrı onayla açılabilir.</p>
        <label>Test gönderici adresi<input name="address" required maxlength="1000" autocomplete="off"></label>
        <label>İlçe<input name="district" required maxlength="255"></label>
        <label>İl<input name="city" required maxlength="255"></label>
        <label>Vergi dairesi<input name="tax_office" required maxlength="255"></label>
        <label class="admin-check"><input type="checkbox" name="confirm_test" value="1" required> Sadece sentetik test taslaklarının otomatik yüklenmesini onaylıyorum.</label>
        <p>Kimlikli test alıcıları: {{ $archiveAutoIdentified ? 'Açık' : 'Kapalı' }}</p>
        <label class="admin-check"><input type="checkbox" name="identified_enabled" value="1"> Doğrulanmış VKN/TCKN sahibi sentetik e-Arşiv alıcılarını da işle</label>
        <label class="admin-check"><input type="checkbox" name="confirm_identified" value="1"> Bu kimliklerin test için yetkili olduğunu onaylıyorum.</label>
        <p>Nihai test gönderimi: {{ $archiveAutoFinal ? 'Açık' : 'Kapalı' }}. Ayarı değiştirmek yeni bir işlem dönemini başlatır.</p>
        <label class="admin-check"><input type="checkbox" name="final_enabled" value="1" @disabled(!$archiveFinalReady)> Nihai test gönderimini de otomatik yap</label>
        <label class="admin-check"><input type="checkbox" name="confirm_final" value="1"> Sadece yeni ve izin verilen sentetik test siparişlerinin nihai EDM gönderimini onaylıyorum.</label>
        <button type="submit" class="admin-secondary" @disabled(!$archiveLoadReady)>Otomatik e-Arşiv test ayarlarını kaydet</button>
      </form>
      @if($archiveAuto)
        <form method="POST" action="{{ route('admin.invoices.archive-automation') }}">@csrf<input type="hidden" name="return_view" value="settings">
          <input type="hidden" name="enabled" value="0"><button class="admin-secondary" type="submit">Otomatik e-Arşiv taslaklarını kapat</button>
        </form>
      @endif
      @foreach($archiveAutoRequests as $record)
        <div class="admin-detail-line"><span>{{ $record->order_number }}</span><strong>{{ ['processing'=>'İşleniyor','acknowledged'=>'Taslak kabul edildi','blocked'=>'Engellendi','uncertain'=>'Sonuç belirsiz'][$record->state] ?? 'Bilinmiyor' }} {{ $record->diagnostic ?? '' }}</strong></div>
        @if($record->final_state)<p>Nihai test: {{ $record->final_state }} {{ $record->final_diagnostic ?? '' }}</p>@endif
      @endforeach
    </details>
  @endif
  @if(!\App\Services\Invoices\EdmStoreScope::sandboxOrders())
    <p role="status">Test siparişleri için EDM gönderimi kapalı. Gerçek siparişler için ayrı canlı fatura yönetimini kullanın.</p>
  @elseif(!$dispatchReady)
    <p role="status">EDM belge yükleme doğrulaması ve onaylı şablon bekleniyor. Oluşturma istekleri saklanır; doğrulama tamamlanmadan gönderilmez.</p>
  @endif
</section>
</div>
@endsection
