document.querySelectorAll('[data-slider]').forEach((slider) => {
  const slides = [...slider.querySelectorAll('[data-slide]')];
  const dots = [...slider.querySelectorAll('[data-slide-dot]')];
  const counter = slider.querySelector('[data-slide-current]');
  if (slides.length < 2) return;
  let current = 0, timer = null, startX = null;
  const reduce = matchMedia('(prefers-reduced-motion: reduce)');
  const delay = Math.max(2500, Math.min(15000, Number(slider.dataset.interval) || 5500));
  function show(next) {
    current = (next + slides.length) % slides.length;
    slides.forEach((el, i) => {
      const active = i === current;
      el.classList.toggle('is-active', active);
      el.setAttribute('aria-hidden', String(!active));
      const a = el.querySelector('a'); if (a) a.tabIndex = active ? 0 : -1;
    });
    dots.forEach((el, i) => el.setAttribute('aria-current', String(i === current)));
    if (counter) { counter.textContent = String(current + 1); counter.parentElement?.setAttribute('aria-label', 'Görsel ' + (current + 1) + ' / ' + slides.length); }
  }
  function stop() { if (timer) clearInterval(timer); timer = null; }
  function start() {
    stop();
    if (reduce.matches || document.hidden || slider.matches(':hover') || slider.matches(':focus-within')) return;
    timer = setInterval(() => show(current + 1), delay);
  }
  slider.querySelector('[data-slide-prev]')?.addEventListener('click', () => {show(current - 1); start();});
  slider.querySelector('[data-slide-next]')?.addEventListener('click', () => {show(current + 1); start();});
  dots.forEach((dot, i) => dot.addEventListener('click', () => {show(i); start();}));
  slider.addEventListener('pointerdown', e => {startX = e.clientX; stop();}, {passive:true});
  slider.addEventListener('pointerup', e => {
    if (startX !== null && Math.abs(startX - e.clientX) > 45) show(current + (e.clientX < startX ? 1 : -1));
    startX = null; start();
  }, {passive:true});
  slider.addEventListener('pointercancel', () => {startX = null; start();});
  slider.addEventListener('mouseenter', stop);
  slider.addEventListener('mouseleave', start);
  slider.addEventListener('focusin', stop);
  slider.addEventListener('focusout', () => requestAnimationFrame(start));
  document.addEventListener('visibilitychange', start);
  reduce.addEventListener('change', start);
  show(0); start();
});

const quantityInputs = [...document.querySelectorAll('[data-order-quantity]')];
const summary = document.querySelector('[data-order-summary]');
if (summary) {
  const update = () => {
    const qty = quantityInputs.reduce((s, el) => s + Math.max(0, Number(el.value) || 0), 0);
    const total = quantityInputs.reduce((s, el) => s + Math.max(0, Number(el.value) || 0) * Number(el.dataset.price || 0), 0);
    summary.textContent = qty + ' adet · ' + new Intl.NumberFormat('tr-TR', {style:'currency', currency:'TRY'}).format(total);
  };
  quantityInputs.forEach(el => el.addEventListener('input', update));
  update();
}

// The mobile mega menu manages Escape and focus itself.

import './catalog-extras.js';

import './product-detail.js';

import './cart-mobile.js';

import './category-navigation.js';

import './mega-menu.js';

import './quick-cart.js';

import './tr-phone-input.js';

import './province-district.js';

import './checkout.js';

import './payment-instructions.js';

import './order-celebration.js';

import './admin-2026.js';

import './product-reviews.js';

import './live-search.js';

import './infinite-catalog.js';
import './cookie-preferences.js';

import './catalog-import.js';

import './google-merchant-admin.js';

import './auth-experience.js';

import './homepage-showcase.js';

import './blog-studio.js';
import './customer-photo-upload.js';
import './category-banner-upload.js';
import './subcategory-carousel.js';
import './admin-product-quick-edit.js';
import './sticky-sibling-navigation.js';
import './store-analytics.js';
import './admin-analytics-center.js';

import { installCartFeedback } from './cart-feedback.js';
installCartFeedback();

import './admin-mobile-navigation.js';

import './admin-pwa.js';

import './admin-order-delivery.js';

import './admin-signin.js';


// Native POSTs retain CSRF, confirmation and server-side validation. Progress
// is estimated until a server response; 100% means the request returned
// successfully, not that an external authority issued a fiscal document.
if (document.querySelector('.admin-body')) {
    const operationKey = 'newtic-admin-operation-pending';
    let running = false, ticker = null, dismiss = null, value = 0;
    const panel = document.createElement('div');
    panel.className = 'newtic-operation-progress';
    panel.hidden = true;
    panel.setAttribute('role', 'status');
    panel.setAttribute('aria-live', 'polite');
    panel.innerHTML = '<div class="newtic-operation-progress-head"><span></span><b aria-hidden="true">0%</b></div><progress max="100" value="0" aria-label="İşlem ilerlemesi"></progress><small></small>';
    document.body.append(panel);
    const title = panel.querySelector('span'), percent = panel.querySelector('b');
    const bar = panel.querySelector('progress'), note = panel.querySelector('small');
    const storage = {
        set(v) { try { sessionStorage.setItem(operationKey, JSON.stringify(v)); } catch {} },
        take() { try { const v = JSON.parse(sessionStorage.getItem(operationKey) || 'null'); sessionStorage.removeItem(operationKey); return v; } catch { return null; } }
    };
    function paint(v) { value = v; bar.value = v; percent.textContent = v + '%'; }
    function reset() { clearInterval(ticker); clearTimeout(dismiss); running = false; panel.hidden = true; panel.classList.remove('is-error'); }
    function start(label) {
        clearTimeout(dismiss);
        running = true; panel.hidden = false; panel.classList.remove('is-error'); title.textContent = label;
        note.textContent = 'Tahmini ilerleme · Sunucu yanıtı bekleniyor'; paint(0);
        ticker = setInterval(() => { if (value < 90) paint(Math.min(90, value + Math.max(1, Math.ceil((90-value)/9)))); }, 230);
    }
    function finish(ok, message) {
        clearInterval(ticker); running = false; panel.hidden = false;
        panel.classList.toggle('is-error', !ok);
        title.textContent = ok ? 'İşlem yanıtı alındı' : 'İşlem tamamlanamadı';
        note.textContent = message;
        if (ok) paint(100); else percent.textContent = '';
        dismiss = setTimeout(reset, ok ? 1500 : 6500);
    }
    const pending = storage.take();
    if (pending && Date.now()-pending.at < 180000) {
        const failure = document.querySelector('.admin-alert-error');
        const success = document.querySelector('.admin-alert-success');
        if (failure) finish(false, 'Ayrıntılar sayfadaki uyarıda. İşlemi kontrol etmeden tekrar göndermeyin.');
        else if (success) finish(true, 'Sunucu isteği kabul etti. Belge durumunu kontrol edin.');
    }
    window.addEventListener('pageshow', e => { if (e.persisted) { storage.take(); reset(); } });
    document.addEventListener('submit', e => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.orderProgress || e.defaultPrevented) return;
        if (running) { e.preventDefault(); return; }
        start(form.dataset.orderProgress);
        storage.set({ at: Date.now() });
    });
    document.addEventListener('click', async e => {
        const link = e.target.closest('a[data-order-pdf]');
        if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        if (running) return;
        start(link.dataset.orderPdf);
        const preview = link.hasAttribute('data-order-preview');
        let tab = null;
        if (preview) { try { tab = window.open('about:blank', '_blank'); if (tab) tab.opener = null; } catch {} }
        try {
            const response = await fetch(link.href, { credentials: 'same-origin', headers: { Accept: 'application/pdf' }, cache: 'no-store' });
            if (!response.ok || !(response.headers.get('content-type') || '').toLowerCase().includes('application/pdf')) throw Error('PDF');
            const blob = await response.blob();
            if (blob.size < 5 || await blob.slice(0,5).text() !== '%PDF-') throw Error('PDF');
            const url = URL.createObjectURL(blob);
            if (tab && !tab.closed) tab.location.replace(url);
            else {
                const a = document.createElement('a');
                a.href = url;
                const disposition = response.headers.get('content-disposition') || '';
                a.download = disposition.match(/filename="([^"]+)"/i)?.[1] || 'NEWTIC-belge.pdf';
                document.body.append(a); a.click(); a.remove();
            }
            setTimeout(() => URL.revokeObjectURL(url), 120000);
            finish(true, 'PDF hazır.');
        } catch {
            if (tab && !tab.closed) tab.close();
            finish(false, 'PDF alınamadı. Bağlantıyı ve belge durumunu kontrol edin.');
        }
    });
}
