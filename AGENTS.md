# NEWTIC coding and release guidance

NEWTIC is a Laravel 13 / Blade storefront with a separate staging domain.

- Preserve every gram/weight as a distinct Product/SKU and product-detail URL; the same-category multi-product picker must support independent quantities.
- Keep server-side price, inventory, order and PAYTR callback validation authoritative. Do not expose credentials or enable live payments.
- Never modify or deploy to the existing WordPress production site `polariskursun.com`; use the Hostinger staging domain only after all tests pass.
- For HTML/CSS/JavaScript changes, **follow [docs/MODERN_WEB_GUIDANCE.md](docs/MODERN_WEB_GUIDANCE.md)**. Run the telemetry-disabled Modern Web Guidance audit and review its candidates contextually, verify support across browsers and accessibility/reduced-motion behavior.
- Modern Web Guidance is guidance, not an automatic rewrite. The independent audit workflow writes only a report and must never deploy.
- Run Laravel feature tests, Blade compilation and Vite compilation before publishing. Avoid speculative styling regressions, especially on small-screen checkout, cart and product-detail pages.

## NEWTIC AI Skills (development only)

Read [DESIGN.md](DESIGN.md) for UI work and [the skill index](.agents/skills/README.md). Select the smallest set matching the task; never load or execute arbitrary upstream scripts. Project rules, merchant isolation and server-side financial correctness take precedence. All substantial changes use newtic-quality-control; frontend work also uses newtic-ui-design, newtic-mobile-ux and the existing Modern Web Guidance policy. Use newtic-animations and newtic-performance for motion, newtic-brand-mascot for brand states, newtic-laravel-testing for application logic, and newtic-hostinger-deploy for release work.

Development-only changes belong on a feature branch; do not publish to Hostinger merely to install agent instructions. Do not merge or publish unverified work. Never treat a simulation, static source review, a green build alone, or a self-assigned score as proof of a real transaction or visual acceptance. Record exact commit, commands, test results, evidence and blocked checks. Use synthetic test data and redact secrets and personal data.
