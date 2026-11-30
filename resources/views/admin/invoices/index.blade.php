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
  @forelse($pending as $order)
    <article class="invoice-item">
      <div class="invoice-item-head">
        <div class="invoice-order-identity"><label class="invoice-select-box"><input type="checkbox" name="orders[]" value="{{ $order->id }}" form="invoice-bulk" data-invoice-select aria-label="{{ $order->order_number }} toplu işlem için seç" @disabled(isset($archiveMetadata[$order->id]))></label><div><a class="invoice-number" href="{{ route('admin.orders.show',$order) }}">{{ $order->order_number }}</a><span class="invoice-muted">{{ $order->statusLabel() }}</span></div></div>
        <strong class="invoice-amount">{{ number_format($order->total_cents/100,2,',','.') }} TL</strong>
      </div>
      <div class="invoice-item-meta">@if($order->missing_vat_count>0)<span class="invoice-chip is-warning">KDV kontrolü gerekli</span>@endif @if(isset($archiveMetadata[$order->id]))<span class="invoice-chip">e-Arşiv hazırlığı</span>@else<span class="invoice-chip">Fatura bekliyor</span>@endif</div>
      @if(isset($typeDecisions[$order->id]))
        <p role="status">Otomatik belge türü: {{ ['einvoice'=>'e-Fatura','archive_candidate'=>'e-Arşiv adayı','unknown'=>'Doğrulanamadı'][$typeDecisions[$order->id]->document_type] ?? 'Bilinmiyor' }} · {{ ['einvoice_test_ready'=>'Test rotası doğrulandı','einvoice_route_unverified'=>'Bu alıcının test rotası henüz doğrulanmadı','archive_identity_review'=>'Kimlikli e-Arşiv rotası inceleme bekliyor','archive_metadata_required'=>'e-Arşiv ödeme/sevk onayı gerekiyor','identity_required'=>'Kimlik bilgisi eksik veya geçersiz','taxpayer_unverified'=>'Mükellefiyet doğrulanamadı'][$typeDecisions[$order->id]->route_state] ?? 'Kontrol gerekli' }}</p>
      @endif
      <details class="invoice-item-action" @if(request()->integer('order')===$order->id) open @endif><summary>{{ isset($archiveMetadata[$order->id]) ? 'e-Arşiv işlemlerini aç' : ($canQueue ? 'Fatura oluştur / Ön kontrol' : 'Fatura ayrıntılarını aç') }}</summary>
      <form method="POST" action="{{ route('admin.invoices.create') }}" data-order-progress="Fatura oluşturma isteği gönderiliyor" class="admin-form">@csrf<input type="hidden" name="return_view" value="waiting">
        <input type="hidden" name="orders[]" value="{{ $order->id }}">
        @if($order->shipping_cents>0)
          <label>Kargo KDV<select name="shipping_rate" @required($shippingVat===null)><option value="">Oran seçin</option>@foreach([1,10,20] as $rate)<option value="{{ $rate }}" @selected((int)$shippingVat===$rate)>%{{ $rate }}</option>@endforeach</select></label>
        @endif
        @if($order->missing_vat_count>0)
          <p role="status">{{ $order->missing_vat_count }} ürün satırında geçmiş KDV kaydı eksik.</p>
          @foreach($order->items as $item)
            <small>{{ $item->product_name }} — Güncel ürün KDV: {{ $item->product?->vat_rate!==null ? '%'.$item->product->vat_rate : 'Bilinmiyor' }}</small>
          @endforeach
          <label>Eksik ürün KDV oranını onayla<select name="missing_product_rate" required><option value="">Oran seçin</option>@foreach([1,10,20] as $rate)<option value="{{ $rate }}">%{{ $rate }}</option>@endforeach</select></label>
          <small>Seçilen oran sadece yukarıdaki eksik satırlara uygulanır. Mevcut oranlar korunur.</small>
        @endif
        <button type="submit" class="admin-primary" @disabled(!$canQueue||isset($archiveMetadata[$order->id]))>Fatura oluştur</button>
      </form>
      @if($dispatchReady && !isset($archiveMetadata[$order->id]) && $merchantScope)
        <details><summary>e-Fatura test alıcı rotasını doğrula</summary>
          <form method="POST" action="{{ route('admin.invoices.einvoice-route',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="waiting">
            <p>Yalnızca yetkili sentetik alıcı. Kimlik siparişten alınır; EDM birden çok posta kutusu döndürürse doğru etiketi girin. Gerçek müşteri bilgisi kullanmayın.</p>
            <label>Posta kutusu etiketi (tek etiket varsa boş bırakılabilir)<input name="alias" maxlength="259" autocomplete="off"></label>
            <label class="admin-check"><input type="checkbox" name="confirm_test_recipient" value="1" required> Alıcı kimliği ve posta kutusunun test için yetkili olduğunu onaylıyorum.</label>
            <button type="submit" class="admin-secondary">Test alıcı rotasını doğrula</button>
          </form>
        </details>
      @endif
      @if(isset($archiveMetadata[$order->id]))
        <p role="status">e-Arşiv hazırlığı kaydedildi · Seri {{ $archiveMetadata[$order->id]->series }}. e-Fatura yüklemesi kapalı.</p>
        @if($archiveCurrent[$order->id] ?? false)
          <p>Yerel sipariş bilgileri son doğrulanmış kayıtla eşleşiyor.</p>
          <details><summary>e-Arşiv teknik XML indir</summary>
            <form method="POST" action="{{ route('admin.invoices.archive-candidate',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="waiting">
              <p>Gönderici kimliği kayıtlı ön kontrolden alınır. Aşağıdaki bilgileri yalnızca test firmasının doğrulanmış bilgileriyle doldurun. İndirilen imzasız XML resmî fatura değildir ve EDM'ye gönderilmez.</p>
              <label>Firma unvanı (VKN için)<input name="name" maxlength="255" autocomplete="off"></label>
              <label>Ad (TCKN için)<input name="first_name" maxlength="255" autocomplete="off"></label>
              <label>Soyad (TCKN için)<input name="last_name" maxlength="255" autocomplete="off"></label>
              <label>Gönderici adresi<input name="address" maxlength="1000" required autocomplete="off"></label>
              <label>İlçe<input name="district" maxlength="255" required autocomplete="off"></label>
              <label>İl<input name="city" maxlength="255" required autocomplete="off"></label>
              <label>Vergi dairesi<input name="tax_office" maxlength="255" autocomplete="off"></label>
              <label class="admin-check"><input type="checkbox" name="confirm_local" value="1" required> Yalnızca yerel teknik test XML'i hazırlamayı onaylıyorum.</label>
              <button class="admin-secondary" type="submit">Teknik XML indir</button>
            </form>
          </details>
          @if($archiveLoadReady && in_array($archiveMetadata[$order->id]->buyer_classification,['archive_test_anonymous','archive_candidate'],true))
            <details><summary>EDM e-Arşiv test taslağı oluştur</summary>
              <form method="POST" action="{{ route('admin.invoices.archive-load',['order'=>$order->id]) }}" data-order-progress="Fatura taslağı oluşturuluyor" class="admin-form">@csrf<input type="hidden" name="return_view" value="waiting">
                <p>Sadece doğrulanmış sentetik sipariş için tek seferlik test taslağı. Kimlikli alıcıda kayıtlı test VKN/TCKN kullanılır. Gönderici kimliği EDM test hesabından, alıcı e-postası teslim edilemeyen test adresinden alınır. Nihai gönderim yapılmaz.</p>
                <label>Test göndericisi adresi<input name="address" maxlength="1000" required></label>
                <label>İlçe<input name="district" maxlength="255" required></label>
                <label>İl<input name="city" maxlength="255" required></label>
                <label>Vergi dairesi<input name="tax_office" maxlength="255" required></label>
                <label class="admin-check"><input type="checkbox" name="confirm_archive_load" value="1" required> Bu sentetik sipariş için tek EDM test taslağı yüklemesini onaylıyorum.</label>
                <button type="submit" class="admin-primary">EDM e-Arşiv test taslağı oluştur</button>
              </form>
            </details>
          @else
            <p>e-Arşiv test yüklemesi için EDM kabulü, PDF/XML ve doğrulanmış test siparişi koşulları aranır.</p>
          @endif
        @else
          <p role="alert">Hazırlık artık güncel değil veya doğrulanamadı. Yeniden kontrol gerekli.</p>
        @endif
      @endif
      @if($canQueue)
        <details class="invoice-option"><summary>{{ isset($archiveMetadata[$order->id]) ? 'e-Arşiv bilgilerini yeniden doğrula' : 'Belge türü ve e-Arşiv ön kontrolü' }}</summary>
          <form method="POST" action="{{ route('admin.invoices.order-preflight',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="waiting">
            <label>EDM test gönderici VKN/TCKN<input name="seller_id" inputmode="numeric" pattern="[0-9]{10,11}" maxlength="11" required autocomplete="off" value="{{ $merchantProfile['seller']['identifier'] ?? ($merchantScope ? \App\Services\Invoices\EdmSandboxSmokeFixture::IDENTIFIER : '') }}"></label>
            <label class="admin-check"><input type="checkbox" name="synthetic_confirm" value="1" required> Bu sipariş yalnızca sentetik test verisi içeriyor; mükellef sorgusunu onaylıyorum.</label>
            <label class="admin-check"><input type="checkbox" name="anonymous_test" value="1"> Kimliği olmayan sentetik bireysel alıcı için e-Arşiv teknik prova adayı</label>
            <details><summary>Doğrulanmış ödeme ve sevk bilgileri (isteğe bağlı)</summary>
              <p>Gerçek işlem tarihi ve taşıyıcının yasal bilgileri kayıtlı değilse yalnızca doğrulanmış kaynaklardan girin. Ön kontrol varsayılan olarak kayıt yapmaz.</p>
              <label>Ödeme tarihi<input type="date" name="payment_date"></label>
              <label>Sevk tarihi<input type="date" name="dispatch_date"></label>
              <label>Taşıyıcı VKN<input name="carrier_vkn" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="off"></label>
              <label>Taşıyıcı yasal unvanı<input name="carrier_title" maxlength="255"></label>
              <label class="admin-check"><input type="checkbox" name="confirm_metadata" value="1"> Bu test ödeme ve sevk bilgilerini doğruladım.</label>
            </details>
            <label>Doğrulanmış e-Arşiv seri adayı (kayıt için)<input name="archive_series" pattern="[A-Z0-9]{3}" maxlength="3" autocomplete="off"></label>
            <label class="admin-check"><input type="checkbox" name="save_metadata" value="1"> Doğrulanan e-Arşiv bilgilerini bu sipariş için kaydet; e-Fatura gönderimini kapat.</label>
            @if(isset($archiveMetadata[$order->id]))
              <label class="admin-check"><input type="checkbox" name="replace_metadata" value="1"> Önceki yerel hazırlığı geçmişte koruyarak yeni bilgileri kaydet.</label>
            @endif
            <button class="admin-secondary" type="submit">Sipariş bilgilerini kontrol et</button>
            <small>Yerel ön kontrol veya açık onayla hazırlık kaydı; fatura numarası ayrılmaz ve belge gönderilmez.</small>
          </form>
        </details>
      @endif
      </details>
    </article>
  @empty <div class="invoice-empty"><x-admin-icon name="file-text"/><strong>Fatura bekleyen uygun sipariş yok.</strong><p>Ödeme ve sipariş koşulları karşılandığında burada listelenir.</p></div>@endforelse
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
  @forelse($rows as $row)
    <article class="invoice-item">
      <div class="invoice-item-head"><div><a class="invoice-number" href="{{ route('admin.orders.invoice-preview',['order'=>$row->order_id]) }}">{{ $row->order_number }}</a><span class="invoice-muted">{{ $row->observed_invoice_number ?? 'Fatura numarası doğrulanmadı' }}</span></div><strong class="invoice-amount">{{ number_format($row->gross_cents/100,2,',','.') }} {{ $row->currency }}</strong></div>
      <div class="invoice-item-meta"><span @class(['invoice-chip','is-warning'=>$row->state==='outcome_unknown'])>{{ $row->attempt_id === null ? 'Yerel teknik hazırlık' : (['outcome_unknown'=>'Sonuç belirsiz — tekrar gönderilmez','provider_record_found'=>'EDM kaydı gözlemlendi'][$row->state] ?? 'Bilinmiyor') }}</span>@if($row->profile)<span class="invoice-chip">{{ $row->profile==='EARSIVFATURA' ? 'e-Arşiv' : $row->profile }}</span>@endif</div>
      @if($row->attempt_id!==null && $row->can_reconcile)
        <div class="invoice-status-line"><span>EDM belge durumu</span><strong>{{ !in_array($row->last_lookup_state,['matched','matched_via_xml'],true) ? 'Güncel durum doğrulanmadı' : (['draft'=>'Taslak','packaging'=>'Paketleniyor','package_failed'=>'Paketleme başarısız','sending'=>'Gönderiliyor','waiting_gib'=>'GİB yanıtı bekleniyor','waiting_system'=>'Sistem yanıtı bekleniyor','send_failed'=>'Gönderim başarısız','send_succeeded'=>'Gönderim başarılı (EDM)','waiting_application'=>'Uygulama yanıtı bekleniyor','accepted_succeeded'=>'Kabul edildi','rejected_succeeded'=>'Reddedildi','cancelled_succeeded'=>'İptal edildi','unknown'=>'Tanınmayan durum'][$row->last_portal_state ?? ''] ?? 'Henüz sorgulanmadı') }}</strong><small>Son sorgu: {{ $row->last_lookup_at ?? 'Henüz yapılmadı' }}</small></div>
      @endif
      <details class="invoice-option"><summary>Teknik kayıt ve durum ayrıntıları</summary><div class="admin-detail-line"><span>ETTN</span><strong>{{ $row->uuid }}</strong></div>
      @if($row->attempt_id !== null)
        <div class="admin-detail-line"><span>Senaryo</span><strong>{{ $row->profile }}</strong></div>
        <div class="admin-detail-line"><span>Yükleme yanıtı</span><strong>{{ ['draft_acknowledged'=>'Taslak yanıtı alındı','unconfirmed'=>'Doğrulanamadı'][$row->last_load_result ?? ''] ?? 'Henüz doğrulanmadı' }}</strong></div>
        <div class="admin-detail-line"><span>Fatura numarası</span><strong>{{ $row->observed_invoice_number ?? 'Doğrulanmadı' }}</strong></div>
        <div class="admin-detail-line"><span>Son sorgu</span><strong>{{ ['matched'=>'Eşleşti','matched_via_xml'=>'XML ile eşleşti — EDM tür işareti çelişkili','unconfirmed'=>'Doğrulanamadı','identity_conflict'=>'Kimlik çelişkisi'][$row->last_lookup_state ?? ''] ?? 'Henüz yapılmadı' }}</strong></div>
        @if($row->can_reconcile)
          @if($row->last_lookup_state==='matched' && $row->last_portal_token)
            <div class="admin-detail-line"><span>EDM teknik durum kodu</span><strong>{{ $row->last_portal_token }}</strong></div>
          @endif
        @endif
        <div class="admin-detail-line"><span>GİB zarf kodu</span><strong>{{ $row->last_gib_code ?? 'Bildirilmedi' }}</strong></div>
        <div class="admin-detail-line"><span>Son sorgu zamanı</span><strong>{{ $row->last_lookup_at ?? '—' }}</strong></div>
      @endif
      </details>
      @if($row->attempt_id !== null)
        @if($row->can_reconcile)
          <div class="invoice-action-grid"><form method="POST" action="{{ route('admin.invoices.reconcile',['attempt'=>$row->attempt_id]) }}" data-order-progress="EDM durumu sorgulanıyor">@csrf<input type="hidden" name="return_view" value="records"><button type="submit" class="admin-secondary">EDM durumunu güncelle</button></form>
          </div>
          @if($row->last_load_result==='draft_acknowledged' && ($row->state==='provider_record_found' || ($row->profile==='EARSIVFATURA' && $row->state==='outcome_unknown')) && $row->observed_invoice_number)
            <div class="invoice-action-grid"><form method="POST" action="{{ route('admin.invoices.documents.refresh',['attempt'=>$row->attempt_id]) }}" data-order-progress="PDF ve XML belgeleri sorgulanıyor">@csrf<input type="hidden" name="return_view" value="records"><button type="submit" class="admin-secondary">PDF / XML belgelerini getir</button></form>
            </div>
            @foreach($documentChecks[$row->attempt_id] ?? [] as $check)
              <div class="admin-detail-line"><span>{{ strtoupper($check->format) }}</span><strong>{{ $check->state==='matched'?'Alındı':($check->diagnostic??'Doğrulanamadı') }}</strong></div>
            @endforeach
            <div class="invoice-action-grid">@foreach($documents[$row->attempt_id] ?? [] as $doc)
              <a class="admin-secondary" href="{{ route('admin.invoices.documents.download',['attempt'=>$row->attempt_id,'format'=>$doc->format]) }}" @if($doc->format==='pdf') data-order-pdf="Fatura hazırlanıyor" data-order-preview @endif>{{ strtoupper($doc->format) }} indir</a>
            @endforeach</div>
            <details class="invoice-option"><summary>Gönderim ve paylaşım işlemleri</summary>
            @if($row->profile==='EARSIVFATURA')
              @if(isset($sendRequests[$row->attempt_id]))
                <p>e-Arşiv gönderimi: {{ ['accepted_for_processing'=>'EDM işleme aldı','unconfirmed'=>'Sonuç belirsiz','outcome_unknown'=>'İşlem ayrıldı','transport_started'=>'Gönderim başladı'][$sendRequests[$row->attempt_id]->state] ?? 'Bilinmiyor' }}. Tekrar gönderilmez.</p>
              @elseif($archiveFinalReady && in_array($row->last_lookup_state,['matched','matched_via_xml'],true) && $row->last_portal_state==='draft')
                <form method="POST" action="{{ route('admin.invoices.send',['attempt'=>$row->attempt_id]) }}" class="admin-form" data-order-progress="EDM gönderim isteği gönderiliyor">@csrf<input type="hidden" name="return_view" value="records">
                  <label class="admin-check"><input type="checkbox" name="confirm_send" value="1" required> Bu sentetik e-Arşiv taslağının nihai test gönderimini onaylıyorum. EDM test adresine yönlendirilir.</label>
                  <button class="admin-primary" type="submit">EDM e-Arşiv test gönderimini başlat</button>
                </form>
              @else
                <p>e-Arşiv nihai gönderim doğrulaması bekleniyor. Bu kayıt yalnızca test taslağıdır.</p>
              @endif
              @if(in_array($row->last_lookup_state,['matched','matched_via_xml'],true) && ((!isset($sendRequests[$row->attempt_id]) && $row->last_portal_state==='draft') || (isset($sendRequests[$row->attempt_id]) && $row->last_portal_state==='send_succeeded')))
                <form method="POST" action="{{ route('admin.invoices.test-documents.share',['attempt'=>$row->attempt_id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="records">
                  <label class="admin-check"><input type="checkbox" name="confirm_test_share" value="1" required> Doğrulanmış PDF/XML test belgelerini sadece bu siparişin hesabına açmayı onaylıyorum.</label>
                  <button class="admin-secondary" type="submit">Test belgelerini paylaş</button>
                </form>
              @endif
              <form method="POST" action="{{ route('admin.invoices.test-documents.revoke',['attempt'=>$row->attempt_id]) }}">@csrf<input type="hidden" name="return_view" value="records">
                <button class="admin-secondary" type="submit">Test belge erişimini kaldır</button>
              </form>
            @elseif(isset($sendRequests[$row->attempt_id]))
              <p>Gönderim: {{ ['accepted_for_processing'=>'EDM işleme aldı','unconfirmed'=>'Sonuç belirsiz','outcome_unknown'=>'İşlem ayrıldı','transport_started'=>'Gönderim başladı'][$sendRequests[$row->attempt_id]->state] ?? 'Bilinmiyor' }}. Nihai durum için sorgulayın.</p>
            @elseif($row->last_lookup_state==='matched' && $row->last_portal_state==='draft' && !$row->last_gib_code)
              <form method="POST" action="{{ route('admin.invoices.send',['attempt'=>$row->attempt_id]) }}" class="admin-form" data-order-progress="EDM gönderim isteği gönderiliyor">@csrf<input type="hidden" name="return_view" value="records">
                <label class="admin-check"><input type="checkbox" name="confirm_send" value="1" required> Bu taslağın EDM deneme ortamında nihai gönderimini onaylıyorum.</label>
                <button type="submit" class="admin-primary">EDM gönderimini başlat</button>
                <small>Tek seferlik işlem. XML ve taslak durumunun doğrulanması gerekir.</small>
              </form>
            @else
              <p role="status">Nihai gönderim şu anda kapalı:
                @if($row->last_lookup_state!=='matched') güncel EDM sorgusu eşleşmedi.
                @elseif($row->last_gib_code) GİB zarf kodu bildirildi; tekrar gönderilmez.
                @else EDM taslak durumu doğrulanmadı. Teknik durum kodunu kontrol edin.
                @endif
              </p>
            @endif
            </details>
          @endif
        @else <p>Bu kayıt için mevcut EDM hesabıyla sorgulama yapılamıyor.</p> @endif
      @endif
    </article>
  @empty
    <p>Henüz bu filtreye uygun fatura hazırlığı yok. Sipariş detayındaki fatura önizleme ekranından yerel hazırlık oluşturabilirsiniz.</p>
  @endforelse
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
