# NEWTIC AI Skills pilot

Baseline commit: 5b346624d9d2d0f8c655b3c46e2647d7218de9fd. Scope: isolated development standards, static audit and a local motion-state prototype. No production application, routes, database, provider or dependencies changed. Use a local checkout: open prototype/index.html through a local static server (for example python3 -m http.server from this directory). Do not deploy this directory; the customer release builder strips docs and tests.

## Source audit (not a browser test)
| Surface | Source evidence | Next acceptance check |
| --- | --- | --- |
| Typography | resources/css/polaris-typography.css defines heading/body tokens | Verify computed styles and long text in merchant themes |
| Admin nav | resources/css/admin-mobile-navigation.css contains safe-area spacing and fixed navigation; resources/js/admin-mobile-navigation.js uses dialog and reduced-motion handling | Test safe-area, keyboard, focus, orientation and quickbar overlap |
| Order detail | resources/views/admin/orders/show.blade.php derives Fatura görüntüle/Fatura durumu/Fatura oluştur from records; preparation slip uses existing route | Test actual pending, confirmed, unknown, unavailable and double-click states; verify quickbar on 320–390px |
| Documents | tests/Feature/AdminOrderDocumentTest.php covers A4, admin access, packing/preview, mobile labels | Run regression, open PDFs with synthetic Turkish/long data |
| Merchant logo | docs/BRANDING.md and admin/layout.blade.php use multiple brand asset locations | Verify asset precedence and correct admin vs merchant logos; do not consolidate blindly |

No rendered screenshots, real devices, performance measurements, or end-to-end provider calls were performed in this audit. No UI score assigned. Existing tests were identified, not assumed to pass.

## Rollout gates
1. Skill metadata and reference checks; inspect diff for development-only scope.
2. Existing CI, frontend build and tests on feature branch; do not merge before green.
3. Real browser review of admin order detail and nav with synthetic data.
4. Apply isolated prototype patterns to one low-risk surface, then test all states. Existing provider records remain source of truth.
5. Approved mascot master and state sheet; add asset only after visual review.
6. Authorized runtime staging release and exact revision smoke checks. No production WordPress changes.

## First runtime pilot (separate verification required)
The existing admin operation feedback is now a dedicated JS module, retaining native POSTs and existing PDF endpoints. The moving progress segment denotes an unknown duration. Only a valid PDF response fills the bar; a success flash is a request acknowledgement, not fiscal confirmation. Uncertain returns require checking status. PDF reads time out after 45 seconds. Browser back/forward cache restores a stale POST form in a locked state until a fresh page is opened. The mobile quickbar keeps existing document routes and eligibility; its safe-area padding, focus targets and small-screen label layout are refined. No provider, payment, fiscal or database code changes.

Required evidence: Node unit tests, Laravel document regressions, Vite/Blade build, Modern Web Guidance, and actual narrow-screen/keyboard/reduced-motion verification. Do not claim visual acceptance from these source changes alone.

## Emoji pilot
Native emoji replace the placeholder status symbols at the user's request. Waiting is 🤔, acknowledgment is 🙂, validated PDF ready is 🎉, uncertain is 🧐, review required is 😕. Text and server evidence remain authoritative. Emoji are hidden from assistive technology; motion is reduced or paused when appropriate. No custom mascot or external image dependency is introduced. Browser regression checks each state and reduced motion.
