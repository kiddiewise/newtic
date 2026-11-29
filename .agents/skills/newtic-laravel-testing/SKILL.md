---
name: newtic-laravel-testing
description: Verify Laravel Blade, PHP, checkout, PayTR, EDM, shipping, merchant isolation, PDF and installation regressions in an isolated environment.
---

# newtic-laravel-testing

Use composer.lock and package lock; inspect existing CI and relevant feature tests. Never use production .env or customer data. Keep server-side prices, integer cents, stock, payment callbacks, signature checks, CSRF, authentication, authorization and merchant scope authoritative. Use fakes/sandbox fixtures for provider calls; verify idempotency, duplicate callbacks, unknown invoice outcomes, read-only reconciliation, and failure paths. Preserve separate gram-weight SKUs, quantities, product URL, real vs test documents and tax/discount totals. Run relevant php artisan test --filter, full php artisan test, php artisan view:cache, npm run build and node --test tests/js/*.test.mjs as applicable. Do not run migrations or fiscal writes against live databases. Follow existing installer and release checks. Record every skipped/failed test and do not claim success from static inspection.
