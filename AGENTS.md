# AGENTS.md: Marginly

Guidance for any contributor working in this repository. Read this first, then `docs/DECISIONS.md`.

## Current status

- Version **1.0.0**, submitted to the WordPress.org plugin directory on 2026-12-16 (slug `marginly-profit-analytics`, awaiting review).
- Name and slug are final (decision D-01 in `docs/DECISIONS.md`): Plugin Check passes with no errors or warnings.
- Releases go to WordPress.org through `.github/workflows/wporg-deploy.yml` when a version tag is pushed; directory artwork lives in `.wordpress-org/`.
- Implementation checklist: `docs/ROADMAP.md` § Implementation checklist

## Identifiers

| Item | Value |
|---|---|
| Plugin display name | Marginly – Profit Analytics for WooCommerce |
| Slug / folder / text domain | `marginly-profit-analytics` |
| PHP namespace | `Marginly` |
| Function / option / meta / hook prefix | `marginly_` (meta keys: `_marginly_`) |
| DB table prefix | `{$wpdb->prefix}marginly_` |
| REST namespace | `marginly-profit-analytics/v1` |
| Capability prefix | `marginly_` |
| JS global / script handles | `marginly-*` |
| Action Scheduler group | `marginly` |

## Non-negotiable rules

1. **Financial accuracy first.** All money math goes through `Marginly\Finance\Money` / `Decimal`. Never use PHP floats for money. Never round until presentation. Rules live in `docs/FINANCIAL-CALCULATIONS.md`: the code must match that document, and any change to a rule changes the document first.
2. **Unknown is not zero.** A missing cost is `null`, carried as "missing", and reported. Only an explicitly entered `0` is a zero cost.
3. **WooCommerce is the source of truth for orders and products.** Use `wc_get_orders()`, `wc_get_order()`, `wc_get_product()` and CRUD getters. Never query `posts`/`postmeta` or `wc_orders*` tables for orders. Never use WooCommerce Analytics lookup tables (`wc_order_stats`, `wc_order_product_lookup`): they are internal.
4. **HPOS and legacy storage both supported.** Order meta goes through `$order->get_meta()` / `update_meta_data()` / `save()`.
5. **No currency mixing.** Every aggregate is keyed by currency. No totals across currencies in the free plugin.
6. **Historical integrity.** Changing a product cost never changes past order snapshots. Backfills are explicit, logged in the audit table, and flagged `estimated`.
7. **No work at checkout beyond enqueueing.** Order hooks enqueue a unique Action Scheduler job; snapshots are computed asynchronously.
8. **Security.** Every REST route has a `permission_callback` checking a `marginly_*` capability. Every admin form has a nonce. Sanitize on input, validate against schema, escape on output, `$wpdb->prepare()` for every query with variables. CSV string cells are formula-escaped.
9. **No external calls.** No CDNs, no telemetry, no remote fonts, no license checks. All JS/CSS bundled.
10. **No locked features.** Nothing in the free plugin is gated, time-limited or license-checked. Extension points for a future Pro add-on are hooks and interfaces only.
11. **Don't claim tests passed unless they ran.** Report actual command output.
12. **Don't publish or submit anything externally** (WordPress.org SVN, GitHub releases, packages) without explicit approval.
13. **Code changes in reviews and reports:** show only the changed snippet or section, not whole rewritten files.

## Repository layout (target)

```
marginly-profit-analytics/
├── marginly-profit-analytics.php            # bootstrap only: headers, constants, autoloader, Plugin::boot()
├── uninstall.php              # honours marginly_remove_data_on_uninstall
├── readme.txt
├── composer.json / package.json / phpcs.xml.dist / phpunit.xml.dist
├── src/                       # PSR-4: Marginly\
│   ├── Plugin.php             # service container wiring
│   ├── Admin/                 # menu pages, asset loading, onboarding
│   ├── Rest/                  # controllers (one per resource)
│   ├── Finance/               # Money, Decimal, Calculator, Rules: pure PHP, no WP calls
│   ├── Costs/                 # CostResolver, sources (Native, Plugin, ThirdParty), history
│   ├── Orders/                # Snapshotter, SyncListener, Reconciler
│   ├── Expenses/              # repository, categories
│   ├── Fees/                  # GatewayFeeRules, ShippingCostRules
│   ├── Reports/               # query services, summaries, exports
│   ├── Jobs/                  # Action Scheduler handlers, locks
│   ├── Database/              # Schema, Migrations, repositories
│   ├── Security/              # Capabilities, CsvEscaper
│   └── Support/               # Clock, Logger, Settings, Compat
├── assets/src/                # React (@wordpress/scripts)
├── assets/build/              # compiled (committed only in release ZIP)
├── languages/
├── tests/php/{unit,integration}/  tests/e2e/  tests/fixtures/
├── bin/                       # build-zip.sh, seed-orders.php (dev only)
└── docs/
```

`src/Finance` must stay free of WordPress and WooCommerce calls so it can be unit-tested without a WordPress install.

## Commands (to be created in Phase 1)

```bash
composer install                 # dev deps + Strauss prefixing of runtime deps
composer lint                    # php -l over src/
composer phpcs                   # WordPress Coding Standards + PHPCompatibilityWP
composer test:unit               # PHPUnit, no WP
composer test:integration        # PHPUnit with wp-env (WP + WC test suite)
npm ci && npm run build          # @wordpress/scripts
npm run test:e2e                 # Playwright against wp-env
npm run lint:js && npm run lint:css
bin/build-zip.sh                 # production ZIP in dist/
```

## Workflow per phase

1. Re-read the relevant docs. 2. Implement only that phase. 3. Run tests and paste real results. 4. Update `docs/ROADMAP.md` checklist and `CHANGELOG.md` (Unreleased). 5. List files created/modified and remaining issues. 6. Stop and wait for approval.

## Environment notes (from Phase 0 inspection, 2026-12-16)

- Workspace had no existing repository; this is a fresh project.
- Available: PHP 8.3.6 CLI, Node 22, npm 10, git, Composer (plugins disabled in non-interactive mode: Strauss must run as a script, not a Composer plugin).
- Not available: MySQL/MariaDB, WP-CLI, Docker. Integration and E2E tests need `@wordpress/env` (Docker) in CI or on a developer machine. Performance tests (10k / 100k orders) must run in CI or locally, not in this workspace.
