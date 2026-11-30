  @forelse($orders as $order)
    <details class="invoice-item invoice-item-action" @if(!empty($embeddedInvoice) || request()->integer('order')===$order->id) open @endif><summary>{{ $order->order_number }} · {{ number_format($order->total_cents/100,2,',','.') }} TL</summary>
      <form method="POST" action="{{ route('admin.edm.live.load',['order'=>$order->id]) }}" class="admin-form" data-order-progress="Fatura taslağı oluşturuluyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'waiting' }}">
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
