# Product requirements: Whyviru Profit Ledger (working name, see D-01)

Version 0.1 · Phase 0 · 2026-12-16

## 1. Problem

WooCommerce reports sales, not profit. Merchants who want to know what they actually keep must combine product costs, discounts, refunds, shipping, payment fees and overheads in spreadsheets. Native COGS (WooCommerce 10.3+) records product costs but does not give a profit view across fees, shipping costs, refunds and expenses, and does not tell merchants where cost data is missing.

## 2. Goal

A free, self-contained plugin that gives a trustworthy, auditable profit view for a WooCommerce store, with clear labelling of estimates and missing data. Accuracy and honesty over polish.

### Success criteria for 1.0

- Fixtures F1–F12 (`FINANCIAL-CALCULATIONS.md`) pass on HPOS and legacy storage.
- Dashboard totals equal CSV export totals for the same filters (automated test).
- Historical import of 100k orders completes without memory errors on a 256 MB PHP memory limit, resumable after interruption.
- Dashboard summary responds in < 1 s (p95) on 100k orders with a warm summary table.
- Plugin Check: 0 errors. PHPCS (WPCS): 0 errors.
- No external HTTP requests.

### Non-goals for 1.0

Currency conversion, automated gateway/ad integrations, recurring expenses, PDF/email reports, forecasting, inventory valuation (FIFO/LIFO/average cost), accounting exports (double-entry), multi-store. (Future add-on scope; hooks prepared.)

## 3. Users

| Persona | Needs |
|---|---|
| Owner of a small/medium store (primary) | "Am I making money, on which products, and where does it go?" |
| Store manager | Maintain costs and expenses; no access to settings |
| Bookkeeper / accountant (via export) | Reconcilable CSV with clear definitions |
| Agency developer | Predictable data model, hooks, no conflicts |

## 4. Functional requirements

IDs are referenced from the test plan.

### A. Onboarding (ONB)
- ONB-1 Welcome screen with what the plugin does and does not do (no external services).
- ONB-2 Dependency check: WooCommerce active and ≥ minimum; PHP/WP versions; HPOS mode; native COGS state.
- ONB-3 Shows detected store currency, other currencies found in orders, timezone; links to WooCommerce settings if wrong (we never change them).
- ONB-4 Eligible order statuses (D-05) with counts per status.
- ONB-5 Cost source choice (D-03) and cost coverage summary ("312 of 340 products have a cost").
- ONB-6 Historical import: from-date selector (default: all), estimated duration, starts background job, progress visible; can leave the page.
- ONB-7 Finish → dashboard. Skip available at every step; all choices editable in Settings; onboarding can be reopened.

### B. Dashboard (DSH)
- DSH-1 KPI tiles for every metric listed in the master brief §6B, grouped: Revenue · Costs · Profit · Orders.
- DSH-2 Date presets (today, yesterday, last 7/30 days, this/previous month, this/previous year) + custom range; store timezone.
- DSH-3 Previous-period comparison with zero/negative rules (`FINANCIAL-CALCULATIONS.md` §11).
- DSH-4 Charts: revenue vs contribution profit over time; expense breakdown; profit trend; top 10 profitable products; loss-making products. Each with table view.
- DSH-5 Currency switcher when more than one currency exists; never a combined total.
- DSH-6 Completeness banner when costs are missing, linking to the missing-cost report; "estimated" badges on fee/shipping/backfilled figures.
- DSH-7 Empty states: no orders yet; import running; no costs entered.
- DSH-8 No demo or fabricated data in production.

### C. Product costs (CST)
- CST-1 Cost field for simple products and each variation (when our source is primary).
- CST-2 Native COGS interoperability per D-03; source label everywhere costs are shown.
- CST-3 Bulk cost editor: table of products/variations, inline edit, filters (missing only, category, type), save in batches.
- CST-4 Cost history per product with user, date, source, note.
- CST-5 Captured cost on each order item at order time; immutable except audited overrides/backfill.
- CST-6 Missing-cost detection: product list badge, report, dashboard banner.
- CST-7 Explicit zero cost ("This product costs nothing") distinct from empty.
- CST-8 CSV import: template download; columns `product_id` or `sku`, `cost`, optional `effective_from`, `note`; preview with per-row validation (unknown SKU, duplicate rows, negative, non-numeric, locale decimal comma detection); commit; audit; undo by re-import of previous values (export of previous values provided at commit).
- CST-9 Never overwrite costs maintained by another plugin; third-party sources read-only.
- CST-10 Historical backfill: explicit wizard (date range, products, which cost to use), dry-run preview with impact, confirmation, job, audit, `estimated` flag on affected items.

### D. Order profitability (ORD)
- ORD-1 Paginated, searchable (order number), sortable table with all columns in brief §6D.
- ORD-2 Filters: date, status, currency, completeness, payment method, estimated-only.
- ORD-3 Drill-down page/drawer: line items with cost source, refunds with restock info, fee/shipping sources, audit history; editable actual fee, actual shipping cost, COGS reversal overrides.
- ORD-4 Profit meta box on WooCommerce order screen (HPOS and legacy).
- ORD-5 CSV export.
- ORD-6 Orders from classic checkout, block checkout, admin, REST and imports (via `woocommerce_new_order` + reconciler).

### E. Product profitability (PRD)
- PRD-1 Product and variation rows: qty sold, refunded qty, revenue (net product sales), discounts, adjusted COGS, gross profit, margin, completeness.
- PRD-2 Deleted products appear from snapshots with "(deleted)".
- PRD-3 Sort by profit/margin; "loss-making only" filter; CSV export.

### F. Expenses (EXP)
- EXP-1 CRUD with fields in brief §6F; soft delete.
- EXP-2 Default categories with type variable/operational (D-10); custom categories.
- EXP-3 Order-scoped expenses linked by order number lookup.
- EXP-4 Double-counting guard (D-10).
- EXP-5 Filters, pagination, CSV export.
- EXP-6 Currency must be one of the store's order currencies; warning otherwise.

### G. Gateway fees (FEE)
- FEE-1 Rules per payment method (and optional currency): fixed + percentage, base incl./excl. tax, refund behaviour (D-07).
- FEE-2 Rule versions preserved; snapshots keep the applied values.
- FEE-3 Actual fee per order overrides estimate; labelled actual vs estimated in all views.
- FEE-4 "Re-apply rules to past orders" for a date range (audited, affects estimates only).

### H. Shipping costs (SHP)
- SHP-1 Shipping income tracked separately from cost.
- SHP-2 Actual cost per order; rules per method/zone (fixed, per item, % of product sales, weight band).
- SHP-3 Missing shipping cost on orders with shipping reported in diagnostics; never assumed equal to income.

### I. Refunds (REF)
- REF-1 Full, partial, quantity, shipping, and amount-only refunds, using WooCommerce refund objects.
- REF-2 No double counting of discounts/refunds (fixture F3).
- REF-3 COGS reversal per D-06; merchant override.
- REF-4 Refund dating per D-04, documented in UI tooltip and readme FAQ.

### J. Reporting (RPT)
- RPT-1 Summary, order, product, expense, missing-cost reports.
- RPT-2 CSV export for each, rounded and "precise" variants; totals row; filter description header row (optional).
- RPT-3 Export values equal dashboard values for identical filters (automated test).
- RPT-4 Formula-injection-safe (SECURITY §4).

### K. Settings and status (SET)
- SET-1 General: refund dating mode, completeness default view, number of decimal places for percentages.
- SET-2 Eligible statuses. SET-3 Tax treatment notes (D-08). SET-4 Cost sources (D-03), COGS reversal mode (D-06), variation inheritance default.
- SET-5 Expense categories. SET-6 Historical sync (batch size, start/resume/cancel). SET-7 Data retention (keep snapshots for N years or forever; export files TTL).
- SET-8 Permissions per role (D-13). SET-9 Diagnostics + copy. SET-10 Background job status. SET-11 Rebuild analytics (range). SET-12 Remove data on uninstall (D-15).

## 5. Non-functional requirements

| Area | Requirement |
|---|---|
| Performance | No added queries on storefront pages; checkout adds ≤ 1 enqueue per order; admin report endpoints p95 < 1 s at 100k orders (warm); import ≥ 50 orders/s on reference hardware (to be measured, not promised) |
| Scalability | Keyset pagination, batch jobs, no unbounded `wc_get_orders` |
| Accessibility | WCAG 2.2 AA for admin screens; keyboard-operable; charts with table alternatives |
| i18n | All strings translatable; RTL; locale number/date formats; currency positions from WooCommerce |
| Compatibility | See ARCHITECTURE §10 |
| Security/Privacy | See SECURITY.md |
| Licensing | GPL-2.0-or-later; all bundled code GPL-compatible (licenses listed in `readme.txt` and `LICENSES/` folder) |
| Distribution | WordPress.org Detailed Plugin Guidelines; no trialware, no locked features, no unrequested upsell notices; at most one dismissible "Pro" mention on the plugin's own page after Pro exists |

## 6. Assumptions

1. Orders use a single currency each (true for WooCommerce core).
2. Merchants enter costs in the store currency; multi-currency stores enter costs per currency only via a later add-on (free: cost is assumed in store currency; orders in other currencies show costs as **missing** unless a converter is registered). *This is an important consequence of "no conversion" and is flagged in onboarding.*
3. WooCommerce's ex-tax line totals are authoritative for revenue.
4. Action Scheduler (bundled with WooCommerce) is available.
5. The store uses WordPress cron or a real cron; if cron is disabled the Status page warns.
6. Subscriptions, bookings, bundles and composite products appear as ordinary orders/items.

## 7. Open questions beyond the decision register

- Should "Shipping" business expenses be allowed at all when per-order shipping cost tracking is on? (Current answer: yes, with confirmation.)
- Do you want a WooCommerce Analytics integration (adding profit columns to WC Analytics) in a later version? Not planned for 1.0 because those tables are internal.
