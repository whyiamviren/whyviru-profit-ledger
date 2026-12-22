# Decisions requiring approval

Status: owner asked to proceed with all recommendations (2026-12-16). D-01 resolved as Whyviru Profit Ledger; the rest are implemented as recommended unless noted. Each item lists the recommendation first. Reply with the ID and "approve", or the alternative you prefer.

---

## D-01: Product name and slug ✅ RESOLVED 2026-12-16

**Decision:** "Whyviru Profit Ledger for WooCommerce", slug `whyviru-profit-ledger`, namespace `Whyviru Profit Ledger`, prefix `wvpl_`. Plugin Check confirmed the old name was rejected (restricted term "woo").

### Original analysis

**Problem.** The provisional name cannot be used as is.

- The Woo trademark guidelines say a product built for WooCommerce must not include "Woo" or "WooCommerce" in its name, and they prohibit "Woo" as a prefix in names and domains.
- WordPress.org's submission check rejects slugs containing restricted trademark terms; "woo" is on that list for Automattic marks, and plugin names may not *start* with a trademark. The accepted pattern is "Distinct Name for WooCommerce".
- "ProfitIQ" on its own is already used by a Shopify profit app launched in August 2026, so it is a weak choice as a distinct brand.

**Recommendation.** Pick a distinct name with no "Woo" in it, and use WooCommerce only as a compatibility suffix in the display name:

- Display name: `<Name> – Profit Analytics for WooCommerce`
- Slug: `<name>` or `<name>-profit-analytics` (no "woo", no "woocommerce" at the start)
- Text domain = slug; namespace and prefix derived from the name.

Candidate names to check for availability (WordPress.org, trademark search, domain): *Whyviru Profit Ledger*, *Profitlens*, *Netwise*, *Ledgerline*, *Grossline*. I could not query WordPress.org slug availability from this workspace, so availability is unverified.

**Needs from you:** the final name and slug. Everything else is written so the rename is one find-and-replace.

## D-02: Minimum supported versions

**Recommendation:** PHP **8.1+**, WordPress **7.1+**, WooCommerce **11.3+**. Tested up to WordPress 7.2 and WooCommerce 11.4.

Why: WordPress 7.2 shipped on 8 Dec 2026 and its minimum PHP is 7.4, but WooCommerce has announced PHP 8.1 as its minimum from 11.6, and Woo follows an L-1 support policy. Native COGS left experimental in WooCommerce 10.3. A PHP 8.1 floor lets us use enums, readonly properties and current `brick/math`.

Alternative: WP 7.0+ / WC 10.3+ / PHP 7.4+: wider reach but a much larger test matrix and older language features. Not recommended.

## D-03: Cost data source of truth

**Recommendation:**
1. If WooCommerce native COGS is enabled (feature id `cost_of_goods_sold`), it is the **primary** cost source. We read `WC_Product::get_cogs_effective_value()` for products and `WC_Order_Item::get_cogs_value()` for order items (WooCommerce stores the item cost at order time).
2. If native COGS is disabled, our own cost field (product meta `_wvpl_cost`, written through CRUD) is primary.
3. Third-party COGS plugins: **read-only** adapters (opt-in per source in settings). We never write to their meta.
4. Writing our edits *into* native COGS happens only if the merchant enables "Use WooCommerce Cost of Goods as the storage for costs I edit here".

Needs from you: approve, or choose "always use our own field, import from native COGS on demand".

## D-04: Revenue recognition date

**Recommendation:** an order is reported on its **paid date** (`date_paid`), falling back to `date_created` if never paid (e.g., COD, manual). Refunds are reported on the **refund date** (matches WooCommerce Analytics). A setting allows "report refunds against the original order date" instead.

Alternatives: created date only; completed date only.

## D-05: Eligible order statuses (default)

**Recommendation:** `processing` and `completed` by default. `on-hold` is off by default (often unpaid bank transfer). Custom statuses are listed and selectable. `refunded` orders are always included when they were previously eligible, so the refund is visible. `cancelled`, `failed`, `pending`, `checkout-draft` and `trash` are never included.

## D-06: COGS treatment on refunds

**Recommendation:** default rule "**Reverse COGS only for quantities WooCommerce restocked**" (the merchant ticked *Restock refunded items*). Amount-only refunds never reverse COGS. The merchant can override per refund from the order drill-down ("Items returned to sellable stock: N"), which is logged. Settings offer three modes: *restocked only* (default), *never*, *always reverse refunded quantities*.

Needs from you: approve default, or choose "never" as the safer default.

## D-07: Gateway fees on refunds

**Recommendation:** fees are **not** refunded by default. Each gateway rule has an option "Gateway refunds its fee on full refunds / partial refunds (pro-rata)". Actual fees entered manually always win over estimates.

## D-08: Tax treatment

**Recommendation:** all revenue figures exclude collected tax (sales tax, VAT, GST) using WooCommerce's stored ex-tax line totals, including stores that enter prices inclusive of tax. Shipping income also excludes shipping tax. Product costs are entered **excluding recoverable input tax**; a per-store setting "Costs I enter include non-recoverable tax" is informational and recorded in the snapshot. Tax is shown in the order drill-down for reconciliation but never in profit.

## D-09: Missing-cost handling in totals

**Recommendation:** include all eligible orders in revenue. COGS and profit use **known costs only**, and every profit figure carries a completeness badge ("Costs missing for 14 items in 9 orders: profit is overstated"). A filter "Only orders with complete costs" recalculates everything on the complete subset. Margins on incomplete data are shown with an "incomplete" label, never silently.

Alternative: exclude incomplete orders from profit by default.

## D-10: Expense classification and double counting

**Recommendation:**
- Each expense category has a type: **variable** (Advertising, Shipping, Packaging, Payment gateway) or **operational** (Salaries, Hosting, Rent, Software subscriptions, Utilities, Miscellaneous). Variable expenses reduce contribution profit; operational expenses reduce estimated net profit.
- Each expense has a **scope**: `order` (linked to one order) or `business` (period-level).
- When order-level shipping costs or gateway fees are being tracked, saving a business-level expense in the *Shipping* or *Payment gateway* category requires the merchant to tick "Not already counted in order-level costs": otherwise it is rejected with an explanation. Diagnostics flag likely overlaps.
- Business-level expenses are **not allocated** to orders or products in the free plugin. Product reports stop at contribution profit.

## D-11: Monetary arithmetic implementation

**Recommendation:** use `brick/math` (MIT, GPL-compatible) `BigDecimal` inside a thin `Decimal` wrapper, prefixed with Strauss into `WhyviruProfitLedger\Vendor\` to avoid conflicts with other plugins. Internal scale: 6 decimals. It works without bcmath/GMP (pure-PHP fallback).

Alternative: own integer "micro-unit" implementation (no dependency, but we own overflow and division edge cases).

## D-12: Charting library

**Recommendation:** Chart.js 4 (MIT), bundled, with accessible data-table fallbacks for every chart.

## D-13: Default permissions

**Recommendation:** new capabilities `wvpl_view_reports`, `wvpl_export_reports`, `wvpl_manage_costs`, `wvpl_manage_expenses`, `wvpl_manage_settings`.
- Administrator: all.
- Shop manager: view, export, manage costs, manage expenses, but **not** settings.
- No other role by default. Settings → Permissions lets an administrator grant/revoke per role.

## D-14: Fee lines and other income

**Recommendation:** positive WooCommerce fee lines (`WC_Order_Item_Fee`, e.g., "gift wrap") count as **other income**. Negative fee lines (manual discounts added as fees) count as **discounts**. Both ex-tax.

## D-15: Data on uninstall

**Recommendation:** keep all data by default. "Delete all Whyviru Profit Ledger data when the plugin is deleted" is off by default, requires typing a confirmation word to enable, and removes only plugin-owned tables, options, product/order meta with the `_wvpl_` prefix, scheduled actions in group `wvpl`, and export files.

## D-16: Performance testing environment

**Recommendation:** 10k- and 100k-order benchmarks run in a GitHub Actions job (wp-env + MariaDB 11.4) and on one local machine, using a deterministic seeding script. This workspace has no database server, so no measurement can be produced here. Targets are in `docs/TEST-PLAN.md`.

## D-17: Product reports for deleted products

Approved by requirement; noted for completeness: product reports group by the item snapshot (`product_id`, `variation_id`, stored name and SKU), so deleted products remain reportable under their last known name with a "(deleted)" marker.

## D-18: Costs for orders in a non-store currency

Costs are entered in the store currency. Without conversion (free version), an order paid in another currency (via a multi-currency plugin) cannot be costed reliably.

**Recommendation:** treat item costs on non-store-currency orders as **missing** (visible in completeness), and allow an optional per-currency fixed cost list later. Alternative: apply store-currency costs unconverted (rejected, because it produces wrong profit silently).
