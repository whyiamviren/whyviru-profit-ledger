# Technical architecture

## 1. Overview

```
 WooCommerce (orders, products, refunds, native COGS)  ── CRUD only ──┐
                                                                       ▼
 Order hooks ──enqueue──▶ Action Scheduler (group "marginly") ──▶ Snapshotter ──▶ snapshot tables
                                                                       │            │
 Cost editor / CSV import ──▶ CostService ──▶ product meta + cost_history          │
 Expenses / fee & shipping rules ──▶ repositories ──▶ custom tables                 ▼
                                                     SummaryBuilder ──▶ daily_summaries (cache)
                                                                       │
 React admin (wp-admin) ◀── REST marginly-profit-analytics/v1 ◀── ReportService ◀── Finance\Calculator
                                                   └─▶ CsvExporter (same ReportService)
```

Key properties:
- The **calculation engine** (`Finance\`) is pure PHP: input DTOs in, result DTOs out. No WordPress calls, so it is unit-tested exhaustively without a database.
- **Snapshots** persist *components* (sales, discounts, refunds, costs…), not conclusions. Profit is always computed by the engine at read time from components, so the dashboard, order table, product table and CSV share one code path.
- **Writes never happen at checkout** beyond one unique `as_enqueue_async_action` call.

## 2. Boot sequence

1. `marginly-profit-analytics.php`: header, `defined('ABSPATH') || exit;`, constants (`MARGINLY_VERSION`, `MARGINLY_FILE`, `MARGINLY_PATH`), Composer autoloader (prefixed vendor), `register_activation_hook`, `register_deactivation_hook`.
2. `before_woocommerce_init`: declare compatibility via `FeaturesUtil::declare_compatibility()` for `custom_order_tables` and `cart_checkout_blocks` (and any other feature WooCommerce asks extensions to declare at that time, e.g. COGS if it becomes declarable): **only after the matching tests pass** (Phase 6). Must live in the main file so it also runs under WP-CLI.
3. `plugins_loaded` (priority 20): if WooCommerce is missing or below the minimum version, register an admin notice and stop. `Requires Plugins: woocommerce` header is also set, so WordPress blocks activation without WooCommerce.
4. `Plugin::boot()` builds a small hand-written container (no framework) and registers services by context: always (sync listeners, jobs, REST), admin only (menus, assets, onboarding), never on the storefront except the order hooks.

Activation: create tables (`dbDelta`), seed categories, add capabilities, set `marginly_onboarding = pending`. No order processing on activation: the historical import is started from onboarding. Deactivation: unschedule recurring actions only; no data removal.

## 3. Module map

| Namespace | Responsibility | Key classes |
|---|---|---|
| `Finance` | Money math and all formulas | `Decimal`, `Money`, `OrderInput`, `OrderResult`, `PeriodInput`, `PeriodResult`, `Calculator`, `Comparison`, `Rounding` |
| `Costs` | Resolve cost for item at a time; manage current cost and history | `CostResolver`, `CostService`, `CostHistoryRepository`, `Source\NativeCogsSource`, `Source\PluginMetaSource`, `Source\ThirdPartySourceInterface`, `CsvCostImporter`, `BackfillJob` |
| `Orders` | Build snapshots from WC orders; listen to hooks | `Snapshotter`, `OrderReader` (WC → `OrderInput`), `SyncListener`, `RefundListener`, `Reconciler`, `SnapshotRepository` |
| `Fees` | Gateway fee and shipping cost rules | `GatewayFeeRuleRepository`, `GatewayFeeEstimator`, `ShippingCostRuleRepository`, `ShippingCostEstimator` |
| `Expenses` | CRUD, categories, overlap guard | `ExpenseRepository`, `CategoryRepository`, `ExpenseValidator` |
| `Reports` | Period, order, product, expense, missing-cost queries; summaries; exports | `ReportService`, `PeriodResolver`, `SummaryBuilder`, `OrderReport`, `ProductReport`, `ExpenseReport`, `MissingCostReport`, `CsvExporter` |
| `Jobs` | Action Scheduler wiring, locks, retries | `JobRunner`, `JobRepository`, `Lock`, handlers per job type |
| `Rest` | Controllers extending `WP_REST_Controller` | one per resource, see `API.md` |
| `Admin` | Menus, React mount points, onboarding, notices | `Menu`, `Assets`, `OnboardingController`, `Notices` |
| `Database` | Schema, migrations | `Schema`, `Migrator`, migrations |
| `Security` | Capabilities, CSV escaping, request guards | `Capabilities`, `CsvEscaper`, `Nonce` |
| `Support` | Settings, clock, logger, compatibility | `Settings`, `Clock` (injectable for tests), `Logger` (wraps `wc_get_logger()`, source `marginly-profit-analytics`, PII-free), `Compat` |
| `Extension` | Public hooks/interfaces for add-ons | see §8 |

## 4. Order sync

Hooks listened to (all enqueue `marginly_sync_order` with `unique = true`):

| Event | Hook |
|---|---|
| Created (classic, block/Store API, admin, REST, CLI) | `woocommerce_new_order` |
| Updated | `woocommerce_update_order` |
| Status change | `woocommerce_order_status_changed` |
| Refund created / deleted | `woocommerce_order_refunded`, `woocommerce_refund_deleted` |
| Restock of refunded item | `woocommerce_restock_refunded_item` (captures restock qty, then sync) |
| Trash / untrash / delete | `woocommerce_trash_order`, `woocommerce_untrash_order`, `woocommerce_delete_order` (+ legacy `wp_trash_post`/`before_delete_post` filtered to order types via `OrderUtil::is_order()`) |
| Our own meta edits | after `$order->save()` in our controllers |

Hook names and signatures will be re-verified against WooCommerce 11.3/11.4 source at the start of Phase 3; any missing hook is covered by the daily reconciler.

Concurrency: the snapshot write for one order is wrapped in a transaction and guarded by `GET_LOCK('marginly_order_{id}', 5)`; if the lock is not obtained the action re-queues itself once with a 30 s delay. Duplicate Action Scheduler actions are prevented by `unique = true` and by the hash check, so double execution is harmless.

## 5. Cost resolution

`CostResolver::resolve(ItemContext $item, DateTimeImmutable $at): ResolvedCost` returns `{ unitCost: ?Decimal, lineCost: ?Decimal, state, source }`, applying the precedence in `FINANCIAL-CALCULATIONS.md` §5. Sources implement `CostSourceInterface` and are ordered by the settings (decision D-03). Third-party sources ship as small adapters behind a filter (`marginly_cost_sources`); none are enabled by default.

Variations: own cost field per variation; if the variation has no own cost, the parent's cost applies only if the merchant ticked "Variations inherit the parent cost" for that product (stored as `_marginly_cost_inherit`), mirroring native COGS behaviour. Otherwise missing.

## 6. Admin UI

- Top-level menu "Profit" under WooCommerce (`woocommerce` parent) with subpages: Dashboard, Orders, Products, Costs, Expenses, Reports, Settings, Status. Each page is one PHP-rendered root `<div id="marginly-app" data-page="…">` plus one React bundle using code-splitting per page.
- Packages: `@wordpress/element`, `components`, `data`, `api-fetch`, `i18n`, `date`, `url`, `dataviews` where suitable for tables. Charts: Chart.js 4 (D-12), lazily loaded.
- Scoped styles: all CSS under `.marginly-app`; SCSS compiled by `@wordpress/scripts`; RTL stylesheet generated (`rtlcss`) and registered with `wp_style_add_data( 'marginly-admin', 'rtl', 'replace' )`.
- i18n: PHP `__()` with text domain; JS `@wordpress/i18n` + `wp_set_script_translations()`. Numbers and currency formatted client-side with `Intl.NumberFormat(locale, { currency })` using WP locale, server-side with `wc_price()`-equivalent formatting for CSV-free contexts.
- Accessibility: every chart has an adjacent "View as table" toggle; colors are not the only signal for loss/profit (icons and signs); focus management on modals; tables are real `<table>` with sortable headers announced via `aria-sort`.
- Product edit screen: a "Cost" field in the General tab (simple) and per-variation field, rendered only when our source is primary; otherwise a read-only "Cost used for profit reports: … (source)" line.
- Order edit screen: a "Profit" meta box (HPOS screen `woocommerce_page_wc-orders` and legacy `shop_order`), showing the drill-down and editable actual shipping cost / gateway fee / COGS reversal overrides.

## 7. Caching

- Summaries table is the main cache. Dirty-day tracking keeps it current.
- Short-lived object cache (`wp_cache_*`, group `marginly`) for report responses keyed by a hash of filters + `marginly_cache_generation` option; any sync/expense/settings write increments the generation (targeted invalidation without scanning keys).
- No transients for large payloads (they bloat `wp_options` on hosts without object cache).

## 8. Extension architecture (future Pro add-on)

Free plugin exposes, documents and tests these; it contains no Pro code:

| Extension point | Type | Purpose |
|---|---|---|
| `Marginly\Extension\CostSourceInterface` + filter `marginly_cost_sources` | interface | additional cost providers |
| `Marginly\Extension\GatewayFeeProviderInterface` + filter `marginly_gateway_fee_providers` | interface | actual fee import (Stripe, PayPal…), which sets `fee_source = actual` |
| `Marginly\Extension\ExpenseProviderInterface` + filter `marginly_expense_providers` | interface | ad platforms, recurring expenses; must use `external_ref` dedupe |
| `Marginly\Extension\CurrencyConverterInterface` + filter `marginly_currency_converter` | interface | multi-currency consolidation; free plugin returns null (no conversion) |
| filter `marginly_report_registry` | filter | register additional reports/pages |
| filter `marginly_rest_routes` | filter | register extra REST routes under the same permission model |
| action `marginly_order_snapshot_saved` ( `$order_id, OrderResult $result` ) | action | alerts, forecasting |
| action `marginly_summaries_rebuilt` ( `array $dates, string $currency` ) | action | email/PDF reports |
| filter `marginly_order_input` ( `OrderInput $input, WC_Order $order` ) | filter | adjust inputs (e.g. marketplace commissions as order costs); the result is validated |
| JS slot fills `marginly.dashboard.after-kpis`, `marginly.order.drilldown` | `@wordpress/plugins` slots | UI extensions |

Interfaces carry `@since` tags and are covered by contract tests. Breaking changes require a major version.

## 9. Error handling and diagnostics

- Status page shows: WC/WP/PHP versions, HPOS on/off and sync mode, native COGS on/off, Action Scheduler queue state for group `marginly` (pending/failed/past-due), last reconcile time, jobs table, sync error list (order id + code, no customer data), DB version, table sizes, cost coverage %.
- "Copy diagnostics" produces a plain-text block with no customer data and no store URL unless the merchant ticks "include site URL".
- Logs via `wc_get_logger()` source `marginly-profit-analytics`; debug logging off by default.

## 10. Compatibility matrix (to be tested in Phase 6; nothing is declared before then)

| Axis | Values |
|---|---|
| WordPress | 7.1, 7.2 |
| WooCommerce | 11.3, 11.4 (+ latest at release) |
| PHP | 8.1, 8.3, 8.5 |
| DB | MySQL 8.4, MariaDB 10.11 / 11.4 |
| Order storage | HPOS (sync off), HPOS (sync on), legacy posts |
| Checkout | block checkout, classic shortcode checkout, admin-created, REST-created |
| Tax | exclusive, inclusive, no tax |
| Native COGS | enabled, disabled |
| Multisite | network-activated and per-site |

## 11. Risks

| Risk | Impact | Mitigation |
|---|---|---|
| Name/slug rejected (D-01) | submission blocked | rename before Phase 1 |
| WooCommerce changes COGS/refund internals | wrong costs | adapter isolation, contract tests against WC latest in CI weekly |
| Hooks bypassed by imports or direct SQL | stale snapshots | daily reconciler + manual "Rebuild" |
| Amount-only refunds have no tax split | small revenue error | documented ratio rule, flagged estimated |
| Host without object cache or slow cron | stale summaries | WP-Cron fallback + "Run now" button + async request runner; Status page shows past-due actions |
| Large stores (100k+ orders) | slow import | keyset batches, resumable jobs, measured in Phase 6 |
| Conflicts with other COGS plugins | double data, confusion | read-only adapters, never write other plugins' meta, clear source labels |
| Merchant expectation of "true net profit" | misreading | estimated labels, completeness badges, plain-language docs |
