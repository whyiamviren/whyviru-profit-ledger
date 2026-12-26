# REST API: `marginly-profit-analytics/v1`

Admin-only API consumed by the plugin's React screens. It is not a public API; there are **no unauthenticated routes**. Every route has a `permission_callback`; every argument has a JSON-schema `type`, `sanitize_callback` and `validate_callback`. Authentication is the standard cookie + `X-WP-Nonce` (`wp_rest`) via `@wordpress/api-fetch`; application passwords also work for users with the capability.

Nothing here is exposed to the Store API, storefront HTML or WooCommerce's public product/order REST responses. Our product cost fields are not added to `wc/v3` product responses (to avoid leaking to API keys with read access); native COGS fields remain whatever WooCommerce itself exposes.

## Conventions

- Money values are returned as **strings** with 6 decimals (`"63.148700"`) plus a `display` string formatted for the currency. Clients never do money math.
- Every financial response includes `currency` and a `meta` block: `{ completeness: { orders_missing_costs, items_missing_costs }, has_estimated, calc_version, generated_at }`.
- Multi-currency: list endpoints accept `currency` (required when the store has orders in more than one currency; default = store currency). Summary endpoints return `{ currencies: { USD: {...}, EUR: {...} } }`, never a combined total.
- Dates: `after`, `before` as `YYYY-MM-DD` in store timezone, or `preset` ∈ `today, yesterday, last_7_days, last_30_days, this_month, last_month, this_year, last_year`. `compare=previous_period` adds a `previous` block and `change` block (see FINANCIAL-CALCULATIONS §11).
- Pagination: `page`, `per_page` (max 100), headers `X-WP-Total`, `X-WP-TotalPages`.
- Errors: `WP_Error` with codes prefixed `marginly_` and translated messages, HTTP 400/403/404/409/422.
- Filters common to reports: `statuses[]` (subset of eligible), `complete_costs_only` (bool), `refund_mode` (`refund`|`order`, default from settings).

## Endpoints

| Method & route | Capability | Purpose |
|---|---|---|
| `GET /summary` | `marginly_view_reports` | KPI block for the dashboard (all metrics in PRD §B) |
| `GET /timeseries` | `marginly_view_reports` | `interval` = day/week/month; revenue, COGS, profit series |
| `GET /breakdown/expenses` | `marginly_view_reports` | variable vs operational by category |
| `GET /orders` | `marginly_view_reports` | order profitability table; `search` (order number), `orderby` (date, net_revenue, contribution, margin), `completeness` |
| `GET /orders/{id}` | `marginly_view_reports` | drill-down: lines, refunds, cost sources, fee/shipping sources, audit entries |
| `PATCH /orders/{id}/costs` | `marginly_manage_costs` | set actual gateway fee, actual shipping cost, per-item COGS reversal override; audited; triggers resync |
| `GET /products` | `marginly_view_reports` | product/variation profitability; `group` = product/variation; includes deleted products |
| `GET /missing-costs` | `marginly_view_reports` | products and orders with missing costs, with sales impact |
| `GET /costs` | `marginly_manage_costs` | product cost list (search, type, stock status, missing only) |
| `PATCH /costs` | `marginly_manage_costs` | bulk update `[ { product_id, cost: "12.50" \| null, state } ]`, max 200 per request; writes history |
| `GET /costs/{product_id}/history` | `marginly_manage_costs` | cost history rows |
| `POST /costs/import/preview` | `marginly_manage_costs` | upload CSV (multipart, ≤ 2 MB, ≤ 5 000 rows), returns parsed rows, errors per row, changes vs current, `import_token` |
| `POST /costs/import/commit` | `marginly_manage_costs` | `{ import_token, effective_from? }` applies preview atomically per batch |
| `POST /costs/backfill/preview` | `marginly_manage_costs` | dry run: which historical items would get estimated costs, totals impact |
| `POST /costs/backfill` | `marginly_manage_costs` | starts backfill job; requires `confirm: true`; marks results `estimated` |
| `GET /expenses` | `marginly_manage_expenses` | list with filters (category, scope, date, search) |
| `POST /expenses` | `marginly_manage_expenses` | create; overlap guard (D-10) returns 422 `marginly_expense_overlap` unless confirmed |
| `GET/PUT/DELETE /expenses/{id}` | `marginly_manage_expenses` | read/update/soft-delete |
| `GET/POST /expense-categories`, `PUT/DELETE /expense-categories/{id}` | `marginly_manage_expenses` | categories |
| `GET/POST /gateway-fee-rules`, `PUT/DELETE /gateway-fee-rules/{id}` | `marginly_manage_settings` | versioned rules; lists available gateways from `WC()->payment_gateways()` plus methods seen in orders |
| `POST /gateway-fee-rules/reapply` | `marginly_manage_settings` | re-estimate fees for a date range (not actual fees); audited; job |
| `GET/POST /shipping-cost-rules`, `PUT/DELETE /shipping-cost-rules/{id}` | `marginly_manage_settings` | versioned rules |
| `GET/PUT /settings` | `marginly_manage_settings` | settings object (schema-validated) |
| `GET /status` | `marginly_view_reports` | sync and job status, queue health |
| `POST /sync/import` | `marginly_manage_settings` | start/resume historical import (`from` date optional) |
| `POST /sync/rebuild` | `marginly_manage_settings` | rebuild snapshots and summaries (range optional) |
| `POST /jobs/{id}/cancel`, `POST /jobs/{id}/resume` | `marginly_manage_settings` | job control |
| `GET /diagnostics` | `marginly_manage_settings` | PII-free diagnostics text |
| `POST /exports` | `marginly_export_reports` | `{ report, filters, precise }` → small exports return `download_url` immediately, large ones return a job id |
| `GET /exports/{id}` | `marginly_export_reports` | job status + `download_url` when ready |

## Downloads

`download_url` points to `admin-post.php?action=marginly_download&export={id}&_wpnonce=…`. The handler checks capability, nonce and that the export belongs to the current user, then streams the file with `Content-Type: text/csv; charset=utf-8`, `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, and deletes it if the export is single-use. Files are stored in `wp-content/uploads/marginly-exports/` with a random 32-hex name, an `index.php`, a deny-all `.htaccess`, and are deleted after 24 hours by a scheduled action. The download handler is the only supported access path.

## Example: `GET /summary?preset=this_month&compare=previous_period`

```json
{
  "currencies": {
    "USD": {
      "period": { "after": "2026-12-01", "before": "2026-12-16", "timezone": "Asia/Kolkata" },
      "current": {
        "gross_product_sales": { "value": "130.000000", "display": "$130.00" },
        "net_revenue": { "value": "127.000000", "display": "$127.00" },
        "contribution_profit": { "value": "63.148700", "display": "$63.15", "estimated": true },
        "net_margin_pct": { "value": "49.723386", "display": "49.72%" }
      },
      "previous": {
        "net_revenue": { "value": "0.000000", "display": "$0.00" },
        "net_margin_pct": { "value": null, "display": "n/a", "reason": "marginly_zero_revenue" }
      },
      "change": {
        "net_revenue": { "type": "new" },
        "gross_margin_pct": { "type": "points", "value": "2.30" }
      },
      "meta": { "completeness": { "orders_missing_costs": 0, "items_missing_costs": 0 }, "has_estimated": true, "calc_version": 1 }
    }
  }
}
```

## PHP hooks (extension API)

Documented with `@since`, listed in `ARCHITECTURE.md` §8, and exported to `docs/hooks.md` by a docblock parser at release time.
