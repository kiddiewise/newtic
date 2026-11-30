  @forelse($pending as $order)
    <article class="invoice-item">
      <div class="invoice-item-head">
        <div class="invoice-order-identity">@empty($embeddedInvoice)<label class="invoice-select-box"><input type="checkbox" name="orders[]" value="{{ $order->id }}" form="invoice-bulk" data-invoice-select aria-label="{{ $order->order_number }} toplu işlem için seç" @disabled(isset($archiveMetadata[$order->id]))></label>@endempty<div><a class="invoice-number" href="{{ route('admin.orders.show',$order) }}">{{ $order->order_number }}</a><span class="invoice-muted">{{ $order->statusLabel() }}</span></div></div>
        <strong class="invoice-amount">{{ number_format($order->total_cents/100,2,',','.') }} TL</strong>
      </div>
      <div class="invoice-item-meta">@if($order->missing_vat_count>0)<span class="invoice-chip is-warning">KDV kontrolü gerekli</span>@endif @if(isset($archiveMetadata[$order->id]))<span class="invoice-chip">e-Arşiv hazırlığı</span>@else<span class="invoice-chip">Fatura bekliyor</span>@endif</div>
      @if(isset($typeDecisions[$order->id]))
        <p role="status">Otomatik belge türü: {{ ['einvoice'=>'e-Fatura','archive_candidate'=>'e-Arşiv adayı','unknown'=>'Doğrulanamadı'][$typeDecisions[$order->id]->document_type] ?? 'Bilinmiyor' }} · {{ ['einvoice_test_ready'=>'Test rotası doğrulandı','einvoice_route_unverified'=>'Bu alıcının test rotası henüz doğrulanmadı','archive_identity_review'=>'Kimlikli e-Arşiv rotası inceleme bekliyor','archive_metadata_required'=>'e-Arşiv ödeme/sevk onayı gerekiyor','identity_required'=>'Kimlik bilgisi eksik veya geçersiz','taxpayer_unverified'=>'Mükellefiyet doğrulanamadı'][$typeDecisions[$order->id]->route_state] ?? 'Kontrol gerekli' }}</p>
      @endif
      <details class="invoice-item-action" @if(!empty($embeddedInvoice) || request()->integer('order')===$order->id) open @endif><summary>{{ isset($archiveMetadata[$order->id]) ? 'e-Arşiv işlemlerini aç' : ($canQueue ? 'Fatura oluştur / Ön kontrol' : 'Fatura ayrıntılarını aç') }}</summary>
      <form method="POST" action="{{ route('admin.invoices.create') }}" data-order-progress="Fatura oluşturma isteği gönderiliyor" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
          <form method="POST" action="{{ route('admin.invoices.einvoice-route',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
            <form method="POST" action="{{ route('admin.invoices.archive-candidate',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
              <form method="POST" action="{{ route('admin.invoices.archive-load',['order'=>$order->id]) }}" data-order-progress="Fatura taslağı oluşturuluyor" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
          <form method="POST" action="{{ route('admin.invoices.order-preflight',['order'=>$order->id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
