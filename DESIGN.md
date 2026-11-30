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
