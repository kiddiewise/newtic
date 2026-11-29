---
name: newtic-hostinger-deploy
description: Prepare and verify GitHub releases and authorized Hostinger staging deployments; keep production, merchant data and customer packages protected.
---

# newtic-hostinger-deploy

Read AGENTS.md, .github/workflows/checks.yml, deploy-staging.yml, docs/staging-deployment.md and scripts/build-customer-release.sh. Start from a verified SHA, make a narrow feature branch, inspect diff and run CI before main. Never force push, bypass checks or publish to polariskursun.com. Agent-only files are export-ignored; verify customer package excludes them. No deployment is needed for agent docs. Existing main workflow can publish automatically; check exact trigger and use [package-only] only for approved non-deployment releases. Do not merge if CI is pending or failed. For authorized runtime staging release record pre-change revision, backup/rollback method, exact artifact SHA, test and build results and verified deployed revision. Never print credentials or enable live providers; no real financial smoke tests without explicit authorization. Stop on mismatches or unknown provider outcomes.
