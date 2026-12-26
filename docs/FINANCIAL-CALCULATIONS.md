# Financial calculation specification

Version 0.1 (Phase 0 draft). This document is normative: the calculation engine (`src/Finance`) must implement exactly these rules, and the fixtures in §12 are the acceptance tests. Items marked **[D-xx]** depend on an open decision in `DECISIONS.md`.

## 1. Principles

1. Tax-exclusive by default. Collected tax is never revenue. **[D-08]**
2. Unknown ≠ zero. A cost is one of: `known(value ≥ 0)`, `zero_explicit`, `missing`, `estimated(value)`. Only `known`, `zero_explicit` and `estimated` contribute to COGS. `missing` contributes nothing and is counted.
3. No currency mixing. Every metric is computed per currency (`order.currency`). Expenses only combine with orders of the same currency.
4. Each amount is counted once. Discounts reduce gross sales once; refunds reduce net sales once; refunded discounts are not re-added.
5. Every derived figure can be traced to the snapshot rows that produced it (drill-down and CSV use the same query service as the dashboard).

## 2. Number handling

| Rule | Value |
|---|---|
| Internal type | `Decimal` (wrapper around `brick/math` BigDecimal) **[D-11]** |
| Internal scale | 6 decimal places for amounts; 10 for rates |
| Storage | `DECIMAL(20,6)` for amounts, `DECIMAL(12,8)` for percentages stored as fractions |
| Rounding during calculation | none: sums of unrounded values |
| Rounding for display/export | `ROUND_HALF_UP` (away from zero for .5) to the currency's decimals (`wc_get_price_decimals()` for store currency; ISO 4217 minor units for others) |
| Percentages | computed unrounded, displayed at 1 decimal in tiles, 2 in tables and CSV |
| Floats | forbidden for money; values read from WooCommerce (strings/floats) are converted with `Decimal::of((string) $value)` after `wc_format_decimal()` |
| Negative zero | normalized to zero before display |

Rounding happens only at the presentation boundary. CSV exports carry the rounded value **and** a raw column set is available via the "precise values" export option, so totals reconcile with the dashboard (which sums unrounded values, then rounds once).

## 3. Source fields per order (all ex-tax, order currency)

For each product line item `i` (`WC_Order_Item_Product`):

| Symbol | WooCommerce source | Meaning |
|---|---|---|
| `qty_i` | `get_quantity()` | ordered quantity |
| `sub_i` | `get_subtotal()` | line price before coupon discounts, ex-tax |
| `tot_i` | `get_total()` | line price after coupon discounts, ex-tax |
| `rqty_i` | `abs($order->get_qty_refunded_for_item($id))` | refunded quantity |
| `ramt_i` | `abs($order->get_total_refunded_for_item($id))` | refunded amount, ex-tax |

Order level:

| Symbol | Source |
|---|---|
| `ship` | Σ shipping items `get_total()` (ex-tax) |
| `ship_ref` | Σ refunded shipping (refund shipping items, abs) |
| `fee_pos` | Σ fee items with `get_total() > 0` **[D-14]** |
| `fee_neg` | abs Σ fee items with `get_total() < 0` **[D-14]** |
| `fee_ref` | Σ refunded fee lines (abs), split by sign of the original fee |
| `manual_ref` | refund amount not attributable to any line (amount-only refunds), ex-tax: `refund_total − refund_tax − Σ line refunds` |

Tax-inclusive stores: WooCommerce stores `subtotal`/`total` ex-tax even when prices are entered inclusive, so no extra conversion is required. A unit test asserts this for each tax configuration.

Amount-only refunds carry no tax split in WooCommerce. Rule: `manual_ref` is treated as tax-inclusive when the order has tax, and the ex-tax portion is derived with the order's effective tax ratio `order_total_ex_tax / order_total`. The snapshot stores `manual_ref_gross`, `manual_ref_net` and flags the order `refund_estimated_tax_split = 1`.

## 4. Revenue metrics

```
gross_product_sales   = Σ sub_i
discounts             = Σ (sub_i − tot_i) + fee_neg
product_refunds       = Σ ramt_i + manual_ref_net_product
net_product_sales     = gross_product_sales − discounts − product_refunds
net_shipping_income   = ship − ship_ref
other_income          = fee_pos − fee_ref_pos
net_revenue           = net_product_sales + net_shipping_income + other_income
```

Allocation of `manual_ref_net`: amount-only refunds are attributed to products (`manual_ref_net_product`) unless the merchant assigns them to shipping in the drill-down. This is the conservative choice (it reduces product sales and therefore gross profit).

**Discount double-counting guard.** A line refund amount `ramt_i` is already post-discount (WooCommerce refunds the discounted line total), so `discounts` are never reduced when a line is refunded. Test fixture F3 enforces this.

## 5. Cost of goods sold

Unit cost resolution for an order item (performed once per snapshot, `CostResolver`):

1. Native COGS enabled and the item has a stored value (`has_cogs()` and value not null) → `item_cogs = get_cogs_value()` (already line total), source `native`. **[D-03]**
2. Otherwise our cost history: the cost record for `variation_id ?: product_id` whose `effective_from ≤ order.date_created_gmt < effective_to` → `unit_cost × qty`, source `plugin`.
3. Otherwise enabled third-party adapter → source `third_party:<id>`.
4. Otherwise status `missing`.

A cost recorded as `0` with state `zero_explicit` is a valid, known cost.

```
cogs_gross            = Σ item_cogs over items with known/zero/estimated cost
cogs_reversed         = Σ reversible_qty_i × unit_cost_i            (see §6)
adjusted_cogs         = cogs_gross − cogs_reversed
missing_cost_items    = count of items with status missing (qty-weighted count also stored)
cost_completeness     = complete | partial | none
has_estimated_costs   = any item cost status estimated
```

Snapshot immutability: once an item's unit cost is captured (`_marginly_unit_cost` on the order item, plus the snapshot row), later product cost changes do not alter it. The only paths that change a captured cost are (a) the merchant editing the cost on that order (audited), (b) an explicit historical backfill job (audited, marks `estimated`).

## 6. Refunds and COGS reversal [D-06]

For each refund `r` (a `WC_Order_Refund`):

- `restocked_qty_{r,i}`: quantity of item `i` restocked by that refund. WooCommerce records restocking through the `_restock_refunded_items` meta on the order item; the per-refund restock quantity is captured by listening to `woocommerce_restock_refunded_item` and stored on our refund snapshot. (Exact meta key and hook signature to be re-verified against WooCommerce 11.3/11.4 source at the start of Phase 3.)
- Mode `restocked_only` (default): `reversible_qty_i = Σ_r restocked_qty_{r,i}`
- Mode `never`: `reversible_qty_i = 0`
- Mode `always`: `reversible_qty_i = rqty_i`
- Merchant override in drill-down replaces the computed value for that item and is audited.

Constraint: `0 ≤ reversible_qty_i ≤ rqty_i ≤ qty_i`. Values outside this range are clamped and recorded in diagnostics.

**Refund dating [D-04].** In default mode, a refund contributes negative revenue and COGS reversal to the period containing `refund.date_created`. In "original order date" mode, it contributes to the order's period. Both modes produce identical all-time totals (test F10).

## 7. Order-level variable costs

### 7.1 Payment gateway fees [D-07]

Resolution order:
1. Actual fee entered by the merchant on the order (meta `_marginly_gateway_fee_actual`) → `fee_source = actual`.
2. Otherwise the gateway rule matching `order.payment_method` (and optional currency) at order time: `fee = fixed + rate × base`, where `base` is the order total **including tax** by default (processors charge on the amount captured); configurable per rule to "ex-tax". → `fee_source = estimated`.
3. Otherwise `fee = 0`, `fee_source = none` (not "missing": a store may have no fee for e.g. COD). Diagnostics list gateways with orders but no rule.

The rule values used are copied into the order snapshot (`fee_rule_id`, `fee_fixed`, `fee_rate`, `fee_base_mode`) so changing a rule never changes past fees unless the merchant runs "Re-apply fee rules" for a date range (audited).

Refunded fees: `fee_refunded = 0` unless the rule says the gateway returns fees: full refunds → whole fee; partial (pro-rata) → `fee × refunded_amount / captured_amount` (capped at the fee).

`gateway_fees = Σ (fee − fee_refunded)`

### 7.2 Shipping costs

Shipping income and shipping cost are independent. Never `cost = income`.

1. Actual cost entered on order (meta `_marginly_shipping_cost_actual`) → `actual`.
2. Otherwise matching shipping-cost rule (by shipping method id/instance, zone, optional weight band): `fixed + per_item × Σqty + rate × net_product_sales_at_order` → `estimated`.
3. Otherwise `none` and counted in diagnostics ("orders with shipping but no shipping cost").

### 7.3 Order-linked expenses

Expenses with `scope = order` and `order_id` set (e.g., packaging for that order). They are added to that order's variable costs and reported in the order's reporting period (its paid/created date), not in the period of the expense date, so the order's profit is complete in one place.

```
variable_order_costs = gateway_fees + shipping_costs + order_linked_expenses
```

## 8. Period-level expenses [D-10]

Business-scope expenses are included in a period when `expense_date` (store timezone) falls in that period, and only for the matching currency.

```
variable_business_expenses    = Σ business expenses in categories typed "variable"
operational_expenses          = Σ business expenses in categories typed "operational"
```

Double-counting rule: business expenses in categories flagged `overlaps_order_level` (Shipping, Payment gateway) are accepted only with `confirmed_not_order_level = 1`.

## 9. Profit metrics

```
gross_profit           = net_product_sales − adjusted_cogs
contribution_profit    = net_revenue − adjusted_cogs − variable_order_costs − variable_business_expenses
estimated_net_profit   = contribution_profit − operational_expenses
```

Margins (`null` → displayed as "n/a" with tooltip "Not meaningful: revenue is zero or negative"):

```
gross_margin_pct        = gross_profit / net_product_sales × 100      if net_product_sales > 0 else null
contribution_margin_pct = contribution_profit / net_revenue × 100     if net_revenue > 0 else null
net_margin_pct          = estimated_net_profit / net_revenue × 100    if net_revenue > 0 else null
```

Per-order and per-product views stop at contribution profit (business expenses are not allocated). Product contribution excludes shipping income and order-level costs (those cannot be fairly attributed to a line in the free version); the product report therefore shows **gross profit** and margin, with order-level costs shown only on the order report.

## 10. Other KPIs

```
eligible_orders         = count of orders with reporting date in period (refund-only periods do not add orders)
average_order_value     = net_revenue_of_period_orders / eligible_orders     (null if 0 orders)
profit_per_order        = contribution_profit_of_period_orders / eligible_orders
orders_missing_costs    = count of eligible orders with completeness ≠ complete
```

AOV and profit per order use the order-dated view of refunds regardless of the refund dating setting, so the average describes the orders actually placed in the period. The tooltip states this.

## 11. Period comparison

`change_pct = (current − previous) / |previous| × 100`, except:

| previous | current | display |
|---|---|---|
| 0 | 0 | "No change" |
| 0 | ≠ 0 | "New" (no percentage) |
| < 0 | any | absolute change only, e.g. "+120.00", plus direction arrow; no percentage |
| > 0 | any | percentage |

Margins compare in **percentage points** ("+2.3 pp"), never as percent-of-percent. The previous period is the same length immediately before; for "current month" it is the previous full month (month-to-date vs same day count is a later option).

Date ranges use the store timezone (`wp_timezone()`), inclusive start at 00:00:00 and exclusive end at 00:00:00 of the next day, converted to UTC for queries. DST transitions are handled by converting boundaries, not by adding 86 400 seconds.

## 12. Acceptance fixtures (expected results)

Common setup unless stated: store currency USD (2 decimals), store timezone `Asia/Kolkata`, prices entered exclusive of tax, 10 % tax on products and shipping, gateway rule for `stripe`: 2.9 % + 0.30 on order total incl. tax, refund dating = refund date, COGS reversal mode = restocked only.

Products: **A** price 50.00 cost 20.00; **B** price 30.00 cost 12.00.

**F1: Basic order with coupon.** 2 × A, 1 × B, 10 % coupon, shipping 10.00, actual shipping cost 7.50, paid via stripe.
Lines: A sub 100.00 tot 90.00; B sub 30.00 tot 27.00. Tax 12.70. Order total 139.70.

| Metric | Expected |
|---|---|
| gross_product_sales | 130.00 |
| discounts | 13.00 |
| net_product_sales | 117.00 |
| net_shipping_income | 10.00 |
| net_revenue | 127.00 |
| adjusted_cogs | 52.00 |
| gross_profit | 65.00 |
| gross_margin_pct | 55.56 |
| gateway_fees (raw) | 4.351300 (displayed 4.35, estimated) |
| shipping_costs | 7.50 (actual) |
| contribution_profit (raw) | 63.148700 → 63.15 |
| contribution_margin_pct | 49.72 |

**F2: Tax-inclusive pricing.** Same as F1 but prices entered inclusive of 10 % tax (A 55.00, B 33.00). Expected revenue and profit figures identical to F1 (within storage precision); tax never appears in revenue.

**F3: Partial quantity refund, restocked.** F1, then refund 1 × A (amount 45.00 + tax 4.50 = 49.50), "restock" ticked.

| Metric | Expected |
|---|---|
| product_refunds | 45.00 |
| discounts | 13.00 (unchanged) |
| net_product_sales | 72.00 |
| net_revenue | 82.00 |
| cogs_reversed | 20.00 |
| adjusted_cogs | 32.00 |
| gross_profit | 40.00 |
| gateway_fees | 4.351300 (not refunded) |
| contribution_profit | 38.148700 → 38.15 |

**F3b: Same refund, not restocked.** adjusted_cogs 52.00, gross_profit 20.00, contribution 18.148700 → 18.15.

**F4: Full refund, no restock.** F1 fully refunded (products 117.00 ex-tax, shipping 10.00), no restock. net_revenue 0.00, adjusted_cogs 52.00, contribution −63.851300 → −63.85, all margins "n/a".

**F5: Missing cost.** F1 with B having no cost. adjusted_cogs (known) 40.00, gross_profit 77.00 with completeness `partial`, missing_cost_items 1, orders_missing_costs 1. With filter "complete costs only": 0 orders, all metrics empty state.

**F6: Explicit zero cost.** F1 with B cost `zero_explicit`. adjusted_cogs 40.00, completeness `complete`, gross_profit 77.00.

**F7: Two currencies.** F1 in USD and an equivalent order in EUR. Two separate result sets; no combined total exists in any API response.

**F8: Timezone boundary.** Order paid at `2026-03-31T19:00:00Z` (= 2026-04-01 00:30 IST) is reported in April, not March. Order paid `2026-03-31T18:29:59Z` is in March.

**F9: Fee lines.** F1 plus a positive fee "Gift wrap" 5.00 and a negative fee "Loyalty" −4.00. other_income 5.00; discounts 17.00; net_product_sales 113.00; net_revenue 128.00.

**F10: Refund in a later period.** F1 in March, F3's refund in April. Refund-date mode: March contribution 63.15; April net_revenue −45.00, COGS reversal −20.00 (adjusted_cogs −20.00), contribution −25.00. Order-date mode: March contribution 38.15; April nothing. Sum over both months equal in both modes (38.15 after rounding of the sum of raw values).

**F11: Amount-only refund.** F1 then refund 11.00 with no lines. manual_ref_net = 11.00 × 127.00 / 139.70 = 10.000000, product_refunds 10.00, flagged `refund_estimated_tax_split`, no COGS reversal.

**F12: Expenses.** For April: business expense Advertising 100.00 (variable), Hosting 30.00 (operational). With F1 in April: contribution 63.148700 − 100.00 = −36.851300 → −36.85; estimated_net_profit −66.851300 → −66.85; net_revenue is 127.00 (> 0), so net_margin = −52.64 %.

Edge assertions (unit tests, no fixtures needed): zero denominators return null; negative net revenue returns null margins; previous-period rules in §11; rounding of 0.005 → 0.01 and −0.005 → −0.01; summing 1 000 orders of 0.333333 gives 333.333000 before rounding.

## 13. Known limitations (free version)

- No currency conversion; multi-currency stores see one report per currency.
- No allocation of business expenses to orders or products.
- Gateway fees and shipping costs are manual or rule-based estimates unless entered per order.
- Returns that WooCommerce did not restock need a manual override to reverse COGS.
- Subscriptions renewals, bookings and bundles are treated as ordinary orders/line items; bundle child items with zero price are costed individually if they have costs.
