@extends('layouts.store')
@section('title', 'Hesabım | {{ \App\Support\StoreIdentity::name() }}')
@section('content')
<main class="checkout-shell account-overview" id="content">
  <div class="checkout-top"><a href="{{ route('home') }}" aria-label="Geri dön">‹</a><strong>Hesabım</strong><span></span></div>
  <div class="checkout-card"><h1>Merhaba, {{ $user->name }}</h1><p>{{ $user->email }}</p>
    <form method="POST" action="{{ route('account.logout') }}">@csrf<button type="submit" class="checkout-outline-action">Güvenli çıkış yap</button></form>
  </div>
  @if(!$user->email_verified_at)
  <div class="checkout-card">
    <h2>E-posta adresini doğrula</h2>
    <p class="checkout-muted">Sipariş ve güvenlik bildirimlerini alabilmen için e-posta adresini doğrulayabilirsin.</p>
    <form method="POST" action="{{ route('account.email.resend') }}">@csrf
      <button type="submit" class="checkout-outline-action">Doğrulama bağlantısı gönder</button>
    </form>
  </div>
  @endif
  <div class="checkout-card">
    <div class="checkout-card-heading"><h2>Adres defterim</h2><a href="{{ route('account.addresses.create') }}">+ Adres ekle</a></div>
    @forelse($addresses as $address)
      <div class="account-address-row"><div><strong>{{ $address->label }} @if($address->is_default) · Varsayılan @endif</strong><p>{{ $address->full_name }} · {{ $address->district }}/{{ $address->city }}</p></div><a href="{{ route('account.addresses.edit', $address) }}">Düzenle</a></div>
    @empty
      <p class="checkout-muted">Henüz kayıtlı adresin yok.</p>
    @endforelse
    <a href="{{ route('account.addresses.index') }}" class="checkout-outline-action">Tüm adreslerim</a>
  </div>
  <div class="checkout-card">
    <h2>Kampanya e-posta tercihim</h2>
    <p class="checkout-muted">Sipariş ve kargo mesajlarından ayrıdır. Reklam iletilerine katılmak zorunda değilsin.</p>
    <p>{{ $marketingContact?->eligibleToSend() ? 'İYS doğrulanmış kampanya aboneliği açık.' :
        ($marketingContact?->status === 'pending' ? 'İzniniz kaydedildi; İYS doğrulaması bekleniyor.' :
        'Kampanya e-postası gönderimi kapalı.') }}</p>
    <form method="POST" action="{{ route('account.marketing.preference') }}">
      @csrf <input type="hidden" name="subscribe" value="{{ $marketingContact && !$marketingContact->unsubscribed_at && $marketingContact->status !== 'suppressed' ? '0' : '1' }}">
      <button type="submit" class="checkout-outline-action">
        {{ $marketingContact && !$marketingContact->unsubscribed_at && $marketingContact->status !== 'suppressed' ? 'Kampanya e-postalarını durdur' : 'Kampanya e-postalarına izin ver' }}
      </button>
    </form>
  </div>
  <div class="checkout-card"><h2>Siparişlerim</h2>
    @forelse($orders as $order)
      <a href="{{ route('checkout.success', $order) }}" class="account-order-row">
        <span><strong>{{ $order->order_number }}</strong><small>{{ $order->created_at->format('d.m.Y') }} · {{ $order->statusLabel() }}</small>
          @if($order->shippingShipment?->remote_status)
            <small class="account-shipping-state">Kargo: {{ \App\Support\ShippingStatus::label($order->shippingShipment->remote_status) }}</small>
          @endif
        </span>
        <strong>{{ number_format($order->total_cents / 100, 2, ',', '.') }} ₺</strong>
      </a>
      @if(app(\App\Services\Invoices\EdmLiveInvoiceService::class)->customerInvoiceId($order->id,$user->id))
        <div class="checkout-card"><strong>Faturanız</strong>
          <a class="checkout-outline-action" href="{{ route('account.orders.live-invoice',['order'=>$order,'format'=>'pdf']) }}">PDF indir</a>
          <a class="checkout-outline-action" href="{{ route('account.orders.live-invoice',['order'=>$order,'format'=>'xml']) }}">XML indir</a>
        </div>
      @endif
      @if(\App\Services\Invoices\EdmCustomerTestDocuments::visible($order->id,$user->id))
        <div class="checkout-card">
          <strong>{{ \App\Services\Invoices\EdmCustomerTestDocuments::finalVisible($order->id,$user->id) ? 'EDM nihai test belgeleri' : 'EDM test taslağı belgeleri' }}</strong>
          <p class="checkout-muted">Yalnızca test amaçlıdır; resmî fatura değildir.</p>
          <a class="checkout-outline-action" href="{{ route('account.orders.test-invoice',['order'=>$order,'format'=>'pdf']) }}">Test PDF indir</a>
          <a class="checkout-outline-action" href="{{ route('account.orders.test-invoice',['order'=>$order,'format'=>'xml']) }}">Test XML indir</a>
        </div>
      @endif
    @empty
      <p class="checkout-muted">Henüz siparişin bulunmuyor.</p>
    @endforelse
  </div>
</main>
@endsection
