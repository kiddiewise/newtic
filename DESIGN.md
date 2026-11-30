# NEWTIC design standard

Scope: Laravel Blade storefront and merchant admin, mobile-first; existing merchant appearance and business behavior are authoritative. This document defines development standards, not a theme migration.

## Visual system
- Existing font tokens: Plus Jakarta Sans for headings (600/700), Montserrat for body/UI (400/500); reuse the existing CSS variables and loading strategy. Use tabular figures for money and quantities.
- Storefront: merchant-selected colors/logos take precedence. Polaris baseline includes navy #092037 and orange #F68220; never force Polaris branding onto Sinay or another merchant. Admin uses NEWTIC identity; neutral charcoal is a design direction, not permission to replace current color tokens globally.
- Prefer existing tokens, component spacing and one primary action per section. Suggested spacing scale for new work: 4/8/12/16/24/32 px; compact admin controls retain readable labels. Avoid gratuitous gradients, pills, shadows, oversized headings and decorative cards. Color alone must not communicate state.
- Preserve existing brand asset paths; see docs/BRANDING.md and inspect actual layout before editing. Merchant-uploaded storefront logos must not be replaced.
- Use Turkish labels consistently: "Sipariş Hazırlama Fişi", "Paketleme Fişi", "Kargo barkodu", "Fatura oluştur", "Fatura durumu", "Fatura görüntüle". Do not call a preparation slip a fiscal invoice.
- Design at 320, 360, 390, 768, 1024 and 1440 CSS px; verify real viewport and content, not only device emulation dimensions. Respect safe-area insets and keyboard. Aim for 44×44 px primary touch targets; smaller controls must remain accessible with spacing. No horizontal overflow except intentional, labelled scroll regions.
- Use semantic buttons/links, visible focus, dialog escape/focus return, logical DOM order, meaningful labels, contrast (WCAG AA target), and reduced motion. Avoid duplicate accessible announcements.

## Interaction and states
Idle, pending, confirmed, failed, and unknown are distinct. Pending disables duplicate submission; confirmed only after authoritative result; unknown must offer status refresh rather than replay a financial write. Use indeterminate progress when provider progress is unavailable. Error copy identifies the safe next action without leaking details.
Default motion: 120–200 ms micro-feedback; 180–260 ms selections; 220–320 ms overlays. Prefer transform/opacity and suppress nonessential motion on reduced-motion. No continuous animation offscreen. For the first operation feedback release use native emoji instead of a custom mascot: 🤔 waiting, 🙂 request acknowledged, 🎉 validated PDF ready, 🧐 uncertain outcome, 😕 review required. Emoji are decorative, not evidence of fiscal success; text and accessible status remain authoritative. Do not add external emoji assets or libraries.

## Acceptance
Before changing UI, record surface, user task, current screenshot, existing tokens, and unchanged behaviors. For changed surfaces capture before/after and loading/error states using synthetic data. Verify touch, keyboard, small screen, desktop, reduced motion, and no regression. Design scores are rubric-based observations, not proof of correctness. See newtic-quality-control.

## Admin 2026 foundation — phase 1
Authenticated admin only: warm near-white canvas #f3f5f1, white surfaces, dark ink #192b24, muted ink #52645b, emerald primary #166c50, mint active #e2f5e6, lime spotlight #d9f7a9. Use color sparingly for priority and genuine status; no merchant storefront changes. Maintain semantic focus, 44px targets and reduced motion. Daily operations are permanently visible in the desktop menu; secondary work is grouped and collapsible. Mobile retains its four existing navigation destinations, with shipping and invoices exposed first in More. Reuse the same routes, permission checks and persisted order/financial states. Phase 1 establishes shared surfaces, typography, forms, buttons, navigation and dashboard visual hierarchy. Order detail workflow, invoice/shipping action consolidation and product/editor layouts remain phase 2/3.

## Phase 2: order-first operations
Order detail is a two-column desktop workspace (order and customer on the left, shipment and invoice on the right) with a single-column mobile layout. Three prominent task shortcuts scroll to the same page. Native details keep payment history, corrections, return handling and technical provider records accessible but secondary. Reuse the existing invoice center's exact scoped form partials and server eligibility; redirects are resolved from the acted-on order/attempt, not a supplied URL. Existing live/test restrictions, explicit confirmations, single-attempt rules, money calculations and native POSTs remain unchanged. Read-only technical preflight reports and explicit downloads remain separate document views. No live provider calls during testing.

## Phase 3: catalog, insights and supporting workspaces
Product identity, price, stock, media and publish state stay visible. Optional fields remain in the original multipart form behind native disclosures; invalid fields reveal their section. Existing quick edit, category transfer and backend validations are preserved. Revenue and sales lead analytics without changing metric definitions or consent. Blog, announcements, logo and shipping settings use shared authenticated admin tokens. No storefront, provider, database or financial rule changes. Blog blocks still require an existing post.
