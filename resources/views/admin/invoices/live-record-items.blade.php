  @forelse($invoices as $invoice)
    <article class="invoice-item">
    <div class="admin-detail-line"><span>{{ $invoice->order_number }} · {{ $invoice->profile }} · {{ $invoice->invoice_number ?? 'Numara doğrulanmadı' }}</span><strong>{{ ['draft_acknowledged'=>'Taslak kabul edildi','transport_started'=>'İşlem başladı','unconfirmed'=>'Belirsiz'][$invoice->load_state] ?? $invoice->load_state }}</strong></div>
    <p class="invoice-status-line">Gönderim: {{ ['accepted_for_processing'=>'EDM kabul etti','confirmed_via_readback'=>'EDM belge sorgusuyla doğrulandı','transport_started'=>'Gönderim başladı','unconfirmed'=>'Belirsiz'][$invoice->send_state] ?? 'Başlatılmadı' }} · Durum: {{ $invoice->portal_state ?? 'Sorgulanmadı' }} {{ $invoice->diagnostic ?? '' }}</p>
    @if($invoice->invoice_number || in_array($invoice->load_state,['unconfirmed','transport_started'],true))
      <form method="POST" action="{{ route('admin.edm.live.refresh',['invoice'=>$invoice->id]) }}" data-order-progress="Fatura durumu sorgulanıyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}"> <button type="submit" class="admin-secondary">Durum ve belgeleri sorgula</button></form>
    @endif
    @if($invoice->load_state==='draft_acknowledged' && $invoice->send_state===null && $active && !$checkoutTest)
      <form method="POST" action="{{ route('admin.edm.live.send',['invoice'=>$invoice->id]) }}" class="admin-form" data-order-progress="Fatura EDM’ye gönderiliyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}">
        <label class="admin-check"><input type="checkbox" name="confirm_send" value="1" required> Gerçek faturanın nihai EDM gönderimini onaylıyorum.</label>
        <button class="admin-primary" type="submit">Nihai faturayı gönder</button>
      </form>
    @endif
    @if($invoice->portal_state==='send_succeeded' && $invoice->final_xml_sha256 && $invoice->final_pdf_sha256)
      <a href="{{ route('admin.edm.live.download',['invoice'=>$invoice->id,'format'=>'pdf']) }}" data-order-pdf="Fatura hazırlanıyor" data-order-preview>PDF görüntüle</a> · <a href="{{ route('admin.edm.live.download',['invoice'=>$invoice->id,'format'=>'xml']) }}">XML indir</a>
    @endif
    </article>
  @empty<p>Henüz canlı fatura yok.</p>@endforelse
