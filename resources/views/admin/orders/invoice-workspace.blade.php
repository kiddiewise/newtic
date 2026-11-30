{{-- Same forms as invoice center, only the selected order is supplied. --}}
<div class="invoice-workspace newtic-inline-invoice" data-inline-invoice>
  @if($order->is_test)
    <p class="invoice-environment">Test ortamı · Belgeler resmî fatura değildir.</p>
    @if($dispatches->isNotEmpty())
      @foreach($dispatches as $dispatch)
        <div class="invoice-status-line"><span>İşlem kuyruğu</span><strong>{{ ['queued'=>'Sırada','processing'=>'İşleniyor','acknowledged'=>'EDM taslak onayı','blocked'=>'İşlem engellendi','uncertain'=>'Sonuç doğrulanamadı'][$dispatch->state] ?? 'Bilinmiyor' }}</strong>@if($dispatch->diagnostic)<small>{{ $dispatch->diagnostic }}</small>@endif</div>
      @endforeach
    @endif
    @if($rows->isNotEmpty())
      @include('admin.invoices.record-items',['embeddedInvoice'=>true])
    @endif
    @if($pending->isNotEmpty())
      @include('admin.invoices.pending-items',['embeddedInvoice'=>true])
    @elseif($rows->isEmpty() && $dispatches->isEmpty())
      <p class="invoice-muted">Fatura işlemi için ödeme ve sipariş koşulları karşılanmalıdır.</p>
    @endif
    @if($rows->hasMorePages() || $dispatches->hasMorePages())<a class="admin-secondary" href="{{ $quickInvoiceUrl }}">Tüm fatura kayıtlarını aç</a>@endif
  @else
    <p class="invoice-environment">{{ $active && !$checkoutTest ? 'Canlı ortam · Gerçek mali belge' : 'Canlı gönderim kapalı' }}</p>
    @if($invoices->isNotEmpty())
      @include('admin.invoices.live-record-items',['embeddedInvoice'=>true])
    @elseif($orders->isNotEmpty())
      @include('admin.invoices.live-pending-items',['embeddedInvoice'=>true])
    @else
      <p class="invoice-muted">Fatura işlemi için ödeme ve sipariş koşulları karşılanmalıdır.</p>
    @endif
    @if($invoices->hasMorePages())<a class="admin-secondary" href="{{ $quickInvoiceUrl }}">Tüm fatura kayıtlarını aç</a>@endif
  @endif
  <a class="admin-text-link" href="{{ $quickInvoiceUrl }}">Fatura merkezini aç <x-admin-icon name="arrow-right"/></a>
</div>
