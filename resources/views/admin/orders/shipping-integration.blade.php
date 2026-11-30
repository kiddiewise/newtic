<section class="admin-panel ship-order-panel" aria-label="Entegratör üzerinden gönderi yönetimi">
  <div class="admin-editor-heading">
    <span class="admin-editor-heading-icon is-blue"><x-admin-icon name="truck"/></span>
    <div><h2>Kargo Entegrasyonu</h2><p>Entegratör üzerinden barkod, depo ve takip yönetimi</p></div>
  </div>

  @if($order->shippingShipment)
    @php $shipment = $order->shippingShipment; @endphp
    <div class="newtic-shipment-summary"><strong>{{ $shipment->carrier?->name ?? 'Kargo firması' }}</strong>@if($shipment->tracking_number)<small>Takip: {{ $shipment->tracking_number }}</small>@endif</div>
    <details class="newtic-order-advanced"><summary>Gönderi ve teknik bilgiler</summary>
    <div class="ship-order-facts">
      <div><span>Entegratör</span><strong>Kargo Entegratör</strong></div>
      <div><span>Kargo firması</span><strong>{{ $shipment->carrier->name }}</strong></div>
      <div><span>Depo</span><strong>{{ $shipment->warehouse->name }}</strong></div>
      <div><span>İşlem durumu</span><strong>{{ match($shipment->state){'submitted'=>'Gönderi oluşturuldu','uncertain'=>'Kontrol gerekli','creating'=>'İşleniyor',default=>$shipment->state} }}</strong></div>
      <div><span>Kargo süreci</span><strong>{{ \App\Support\ShippingStatus::label($shipment->remote_status) }}</strong></div>
      @if($shipment->barcode)<div><span>Barkod</span><strong>{{ $shipment->barcode }}</strong></div>@endif
      @if($shipment->tracking_number)<div><span>Takip numarası</span><strong>{{ $shipment->tracking_number }}</strong></div>@endif
      <div><span>Desi</span><strong>{{ $shipment->desi }} desi</strong></div>
      <div><span>Son API sorgusu</span><strong>{{ $shipment->last_synced_at?->format('d.m.Y H:i') ?: 'Henüz sorgulanmadı' }}</strong></div>
      @if($shipment->sync_failure_count)
        <div><span>Bağlantı uyarısı</span><strong>{{ $shipment->sync_failure_count }} başarısız deneme</strong></div>
      @endif
    </div>
    </details>
    @if($shipment->remote_status)
      <div class="ship-status-summary {{ \App\Support\ShippingStatus::isException($shipment->remote_status) ? 'is-problem' : '' }}">
        <strong>{{ \App\Support\ShippingStatus::label($shipment->remote_status) }}</strong>
        <p>{{ \App\Support\ShippingStatus::description($shipment->remote_status) }}</p>
        @if(\App\Support\ShippingStatus::isException($shipment->remote_status))
          <small>İade, iptal veya başarısız kargo işlemi otomatik ödeme iadesi anlamına gelmez; gönderici panelinden kontrol edin.</small>
        @endif
      </div>
    @endif
    @if($shipment->events->isNotEmpty())
      <details class="ship-order-history newtic-order-advanced">
        <summary>Kargo hareket geçmişi</summary>
        <ol>
          @foreach($shipment->events->sortByDesc('id') as $event)
            <li><strong>{{ \App\Support\ShippingStatus::label($event->status) }}</strong>
              <small>{{ $event->created_at?->format('d.m.Y H:i') }} · {{ $event->source === 'callback' ? 'Kargo bildirimi' : ($event->source === 'api_sync' ? 'API kontrolü' : 'İlk kayıt') }}</small></li>
          @endforeach
        </ol>
      </details>
    @endif
    <a class="admin-secondary ship-order-operations-link" href="{{ route('admin.shipping-operations.index', ['q' => $order->order_number, 'filter' => 'all']) }}"><x-admin-icon name="package"/> Kargo operasyon kaydını aç</a>
    @if($shipment->exception_note)
      <div class="ship-ops-review-note"><strong>Yönetici inceleme notu:</strong> {{ $shipment->exception_note }}</div>
    @endif
    @if($shipment->state === 'uncertain')
      <p class="ship-danger">Gönderi sonucu doğrulanamadı. Aynı sipariş için tekrar gönderi oluşturma. Kargo Entegratör panelinde bu sipariş numarasıyla kontrol ederek destek al.</p>
    @elseif($shipment->state === 'submitted' && $shippingTestAllowed && $shipment->carrier->is_dummy)
      <div class="ship-order-actions">
        <form method="POST" action="{{ route('admin.shipping-shipments.refresh', $order) }}" data-order-progress="Kargo durumu sorgulanıyor">
          @csrf
          <button class="admin-secondary" type="submit"><x-admin-icon name="refresh-cw"/> Kargo durumunu yenile</button>
        </form>
        <a class="admin-primary" href="{{ route('admin.shipping-shipments.label', $order) }}" data-order-pdf="Kargo barkodu hazırlanıyor" data-order-preview><x-admin-icon name="package"/> Barkodu görüntüle</a>
      </div>
      <p class="admin-description">Bu, simülasyon taşıyıcısı üzerinden oluşturulmuş bir denetim kaydıdır. Barkod üretildi diye sipariş gerçek kargo firmasına teslim edilmiş sayılmaz.</p>
      <p class="admin-description">Kargo firmasının gönderi durumu NEWTIC sipariş aşamasını yönetir. Yanlış aşamayı düzeltmek için Dummy Kargo panelinden değiştirip durumu yenile. İptal veya hata durumlarında webhook gönderilmeyebilir.</p>
    @endif
  @elseif(!$shippingTestAllowed || !$order->is_test)
    <p class="ship-info">Canlı gönderi entegrasyonu henüz etkin değil. Sağlayıcı doğrulaması tamamlandıktan sonra DHL ve diğer firmalar için kontrollü açılacak.</p>
  @elseif($order->status !== 'preparing')
    <p class="ship-info">Gönderi oluşturmak için önce sipariş ödemesinin doğrulanması ve durumun “Hazırlanıyor” olması gerekir.</p>
  @elseif(!$shippingProvider?->is_enabled)
    <p class="ship-info">Henüz etkin bir Kargo Entegratör bağlantısı yok. Önce API ayarlarını ve Dummy Kargo hesabını kur.</p>
    <a class="admin-secondary" href="{{ route('admin.shipping-integrations.index') }}">Kargo entegrasyonuna git</a>
  @else
    <p class="ship-info">Yalnızca simülasyon taşıyıcısı üzerinden barkod üretilir. DHL ve diğer gerçek kargo firmaları henüz aktif değildir.</p>
    @if($shippingCarriers->where('is_dummy', true)->isNotEmpty() && $shippingWarehouses->isNotEmpty())
      <form class="admin-form ship-order-form" data-order-progress="Kargo barkodu oluşturuluyor" action="{{ route('admin.shipping-shipments.create', $order) }}" method="POST"
        onsubmit="return confirm('Bu tahsilatsız kayıt için simülasyon taşıyıcısı barkodu oluşturulsun mu? İşlem tekrar gönderilemez.')">
        @csrf
        <label>Kargo firması
          <select name="carrier_id" required>
            @foreach($shippingCarriers as $carrier)
              <option value="{{ $carrier->id }}" @disabled(!$carrier->is_dummy)>{{ $carrier->name }}{{ $carrier->is_dummy ? ' · Simülasyon' : ' · Canlı gönderi kapalı' }}</option>
            @endforeach
          </select>
        </label>
        <label>Gönderici depo
          <select name="warehouse_id" required>
            @foreach($shippingWarehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach
          </select>
        </label>
        <label>Paket desisi (zorunlu)
          <input type="number" name="desi" min="0.01" max="99999" step="0.01" required value="{{ old('desi', '1.00') }}">
          <small>Ürün gramajı, paket desisi değildir. Paketledikten sonra kontrol et.</small>
        </label>
        <label>Paket ağırlığı (kg, isteğe bağlı)
          <input type="number" name="kg" min="0.01" max="99999" step="0.01" value="{{ old('kg') }}" placeholder="0.25">
        </label>
        <details class="ship-info newtic-order-advanced">
          <summary>Ödeme ve kargo tahsilatı</summary>
          <p>Bu siparişte ürün toplamı: <strong>{{ number_format($order->subtotal_cents / 100, 2, ',', '.') }} ₺</strong>.</p>
          <p>Müşteriye yansıtılan kargo bedeli:
            @if($order->shipping_cents > 0)
              <strong>{{ number_format($order->shipping_cents / 100, 2, ',', '.') }} ₺</strong> (sipariş toplamına dahil).
            @else
              <strong>0,00 ₺</strong> (ücretsiz kargo kampanyası).
            @endif
          </p>
          <p><strong>Taşıma ücretinin muhatabı mağazadır.</strong> DHL veya diğer kargo firmasına ödeme, mağazanın kendi kargo anlaşmasına göre yapılır. Müşteriden kapıda ücret alınmaz.</p>
        </details>
        <button class="admin-primary" type="submit"><x-admin-icon name="truck"/> Dummy Kargo barkodu oluştur</button>
      </form>
    @else
      <p class="admin-description">En az bir Dummy Kargo hesabı ve depo gerekli. Ayarlardan senkronize edebilirsin.</p>
    @endif
  @endif
</section>
