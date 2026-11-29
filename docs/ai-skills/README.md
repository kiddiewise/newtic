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
