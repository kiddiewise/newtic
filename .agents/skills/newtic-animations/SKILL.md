---
name: newtic-animations
description: Implement purposeful loading feedback, transitions, status changes and reusable motion for NEWTIC; never fabricate financial progress.
---

# newtic-animations

Use DESIGN.md motion defaults and the isolated docs/ai-skills/prototype as a reference, not production code. Map idle/pending/confirmed/failed/unknown to actual server states. Display indeterminate progress until measurable stages are known; only show 100% when the relevant outcome is verified. Lock duplicate submissions on client and enforce idempotency/server checks separately. Unknown outcome offers read-only status reconciliation, not blind retry. Use transform/opacity, reduced-motion fallback, semantic aria-live status, no flashy continuous effects, and cleanup listeners/timers. Test double-click, timeout, network error, delayed or stale response, keyboard, and reduced motion. Do not import animation libraries without a demonstrated need and review.
