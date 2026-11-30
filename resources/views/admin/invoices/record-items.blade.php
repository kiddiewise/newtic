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
          <div class="invoice-action-grid"><form method="POST" action="{{ route('admin.invoices.reconcile',['attempt'=>$row->attempt_id]) }}" data-order-progress="EDM durumu sorgulanıyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}"><button type="submit" class="admin-secondary">EDM durumunu güncelle</button></form>
          </div>
          @if($row->last_load_result==='draft_acknowledged' && ($row->state==='provider_record_found' || ($row->profile==='EARSIVFATURA' && $row->state==='outcome_unknown')) && $row->observed_invoice_number)
            <div class="invoice-action-grid"><form method="POST" action="{{ route('admin.invoices.documents.refresh',['attempt'=>$row->attempt_id]) }}" data-order-progress="PDF ve XML belgeleri sorgulanıyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}"><button type="submit" class="admin-secondary">PDF / XML belgelerini getir</button></form>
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
                <form method="POST" action="{{ route('admin.invoices.send',['attempt'=>$row->attempt_id]) }}" class="admin-form" data-order-progress="EDM gönderim isteği gönderiliyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}">
                  <label class="admin-check"><input type="checkbox" name="confirm_send" value="1" required> Bu sentetik e-Arşiv taslağının nihai test gönderimini onaylıyorum. EDM test adresine yönlendirilir.</label>
                  <button class="admin-primary" type="submit">EDM e-Arşiv test gönderimini başlat</button>
                </form>
              @else
                <p>e-Arşiv nihai gönderim doğrulaması bekleniyor. Bu kayıt yalnızca test taslağıdır.</p>
              @endif
              @if(in_array($row->last_lookup_state,['matched','matched_via_xml'],true) && ((!isset($sendRequests[$row->attempt_id]) && $row->last_portal_state==='draft') || (isset($sendRequests[$row->attempt_id]) && $row->last_portal_state==='send_succeeded')))
                <form method="POST" action="{{ route('admin.invoices.test-documents.share',['attempt'=>$row->attempt_id]) }}" class="admin-form">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}">
                  <label class="admin-check"><input type="checkbox" name="confirm_test_share" value="1" required> Doğrulanmış PDF/XML test belgelerini sadece bu siparişin hesabına açmayı onaylıyorum.</label>
                  <button class="admin-secondary" type="submit">Test belgelerini paylaş</button>
                </form>
              @endif
              <form method="POST" action="{{ route('admin.invoices.test-documents.revoke',['attempt'=>$row->attempt_id]) }}">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}">
                <button class="admin-secondary" type="submit">Test belge erişimini kaldır</button>
              </form>
            @elseif(isset($sendRequests[$row->attempt_id]))
              <p>Gönderim: {{ ['accepted_for_processing'=>'EDM işleme aldı','unconfirmed'=>'Sonuç belirsiz','outcome_unknown'=>'İşlem ayrıldı','transport_started'=>'Gönderim başladı'][$sendRequests[$row->attempt_id]->state] ?? 'Bilinmiyor' }}. Nihai durum için sorgulayın.</p>
            @elseif($row->last_lookup_state==='matched' && $row->last_portal_state==='draft' && !$row->last_gib_code)
              <form method="POST" action="{{ route('admin.invoices.send',['attempt'=>$row->attempt_id]) }}" class="admin-form" data-order-progress="EDM gönderim isteği gönderiliyor">@csrf<input type="hidden" name="return_view" value="{{ !empty($embeddedInvoice) ? 'order' : 'records' }}">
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
