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

import './admin-operation-feedback.js';

import './admin-invoice-workspace.js';
import './admin-order-workspace.js';
import './admin-support-workspaces.js';
import './admin-footer-editor.js';
