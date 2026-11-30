import {freshPending, isPdfResponse, ordinaryClick, postOutcome} from './admin-operation-state.js';

// Keep native POST, CSRF, confirmation and server-side eligibility unchanged.
// This is feedback, not an idempotency mechanism or proof of fiscal issuance.
if (document.querySelector('.admin-body')) {
    const operationKey = 'newtic-admin-operation-pending';
    let running = null, dismiss = null, postForm = null;
    const panel = document.createElement('div');
    panel.className = 'newtic-operation-progress';
    panel.hidden = true;
    panel.innerHTML = '<div class="newtic-operation-content" role="status" aria-live="polite" aria-atomic="true"><div class="newtic-operation-progress-head"><span class="newtic-operation-symbol" aria-hidden="true"></span><span class="newtic-operation-title"></span></div><small></small></div><div class="newtic-operation-meter" aria-hidden="true"><span></span></div><button type="button" class="newtic-operation-close" aria-label="İşlem bildirimini kapat" hidden>×</button>';
    document.body.append(panel);
    const title = panel.querySelector('.newtic-operation-title');
    const symbol = panel.querySelector('.newtic-operation-symbol');
    const expressions = Object.freeze({pending:'🤔', confirmed:'🎉', acknowledged:'🙂', unknown:'🧐', review:'😕'});
    const updateVisibility = () => panel.classList.toggle('is-motion-paused', document.hidden);
    document.addEventListener('visibilitychange', updateVisibility);
    updateVisibility();
    const note = panel.querySelector('small');
    const close = panel.querySelector('button');
    const storage = {
        set(value) { try { sessionStorage.setItem(operationKey, JSON.stringify(value)); } catch {} },
        take() { try { const value = JSON.parse(sessionStorage.getItem(operationKey) || 'null'); sessionStorage.removeItem(operationKey); return value; } catch { return null; } }
    };
    const hide = () => { clearTimeout(dismiss); panel.hidden = true; };
    const show = (state, heading, message, duration = 0) => {
        clearTimeout(dismiss);
        panel.dataset.state = state;
        symbol.textContent = expressions[state] || '🙂';
        panel.hidden = false;
        title.textContent = heading;
        note.textContent = message;
        close.hidden = state === 'pending';
        if (duration) dismiss = setTimeout(hide, duration);
    };
    close.addEventListener('click', hide);
    const start = (kind, label) => {
        running = kind;
        show('pending', label, 'Sunucu yanıtı bekleniyor.');
    };
    const finish = (state, heading, message, duration) => {
        running = null;
        show(state, heading, message, duration);
    };
    const unknown = () => finish('unknown', 'İşlem durumu belirsiz', 'Tekrar göndermeden önce sipariş veya belge durumunu kontrol edin.', 0);
    const pending = storage.take();
    if (freshPending(pending)) {
        const result = postOutcome({
            failure: !!document.querySelector('.admin-alert-error'),
            success: !!document.querySelector('.admin-alert-success')
        });
        if (result === 'review') finish('review', 'İşlem kontrolü gerekli', 'Sayfadaki uyarıyı inceleyin. Sonucu kontrol etmeden tekrar göndermeyin.', 0);
        else if (result === 'acknowledged') finish('acknowledged', 'Sunucu yanıtı alındı', 'İşlemin kesin sonucunu belge veya sipariş durumundan kontrol edin.', 6000);
        else unknown();
    }
    // A back/forward-cached native POST form may show stale eligibility.
    // Keep its submit locked until the user opens a fresh page.
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        if (postForm) {
            storage.take();
            running = null;
            show('unknown', 'Sipariş bilgileri yenilenmeli', 'Bu sayfa eski bir işlemden geri açıldı. Yeniden işlem yapmadan önce sayfayı yenileyin.');
        } else if (!running) hide();
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.orderProgress || event.defaultPrevented) return;
        if (running || postForm) { event.preventDefault(); return; }
        postForm = form;
        form.setAttribute('aria-busy', 'true');
        // aria-disabled plus submit guard retains native successful controls.
        for (const button of form.querySelectorAll('button[type=submit],input[type=submit]')) button.setAttribute('aria-disabled','true');
        start('post', form.dataset.orderProgress);
        storage.set({kind:'post',at:Date.now()});
    });
    document.addEventListener('click', async event => {
        const link = event.target.closest('a[data-order-pdf]');
        if (!link || !ordinaryClick(event)) return;
        event.preventDefault();
        if (running) return;
        start('pdf', link.dataset.orderPdf);
        const preview = link.hasAttribute('data-order-preview');
        let tab = null, url = null;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 45000);
        if (preview) {
            try {
                tab = window.open('about:blank', '_blank');
                if (tab) {
                    tab.opener = null;
                    tab.document.title = 'NEWTIC · Belge hazırlanıyor';
                    tab.document.body.textContent = 'Belge hazırlanıyor. Lütfen bu sekmeyi kapatmayın.';
                }
            } catch { /* Browser may block the preview; download is the fallback. */ }
        }
        try {
            const response = await fetch(link.href, {credentials:'same-origin',headers:{Accept:'application/pdf'},cache:'no-store',signal:controller.signal});
            if (!response.ok) throw Error('PDF response');
            const blob = await response.blob();
            if (!isPdfResponse(response.ok, response.headers.get('content-type'), await blob.slice(0,5).text(), blob.size)) throw Error('PDF signature');
            url = URL.createObjectURL(blob);
            if (tab && !tab.closed) {
                tab.location.replace(url);
            } else {
                const anchor = document.createElement('a');
                anchor.href = url;
                const disposition = response.headers.get('content-disposition') || '';
                anchor.download = disposition.match(/filename="([^"]+)"/i)?.[1] || 'NEWTIC-belge.pdf';
                document.body.append(anchor); anchor.click(); anchor.remove();
            }
            const completedUrl = url;
            setTimeout(() => URL.revokeObjectURL(completedUrl), 120000);
            url = null;
            finish('confirmed', 'PDF hazır', 'Belge görüntüleme veya indirme için hazırlandı.', 2200);
        } catch {
            if (url) URL.revokeObjectURL(url);
            if (tab && !tab.closed) tab.close();
            finish('review', 'PDF alınamadı', 'Bağlantıyı ve belge durumunu kontrol edip yeniden deneyebilirsiniz.', 0);
        } finally { clearTimeout(timeout); }
    });
}
