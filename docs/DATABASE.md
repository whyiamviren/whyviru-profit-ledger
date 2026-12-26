# Database design

All tables use `$wpdb->prefix . 'marginly_'`, `$wpdb->get_charset_collate()`, InnoDB, and are created/updated with `dbDelta()` from `Database\Schema`. Version is tracked in option `marginly_db_version`; migrations live in `Database\Migrations\M{YYYYMMDD}_{name}.php` and run in order inside a lock (§8).

Monetary columns: `DECIMAL(20,6)`. Rates: `DECIMAL(12,8)` (fraction, e.g. 0.029). Currency: `CHAR(3)`. Dates: `DATETIME` in **UTC** (`*_gmt`) plus a `DATE` column in store-local time where used for grouping (`report_date_local`), recomputed if the store timezone changes (Rebuild).

## 1. What is stored where

| Data | Location | Why |
|---|---|---|
| Orders, items, refunds | WooCommerce (HPOS or posts) | source of truth; read via CRUD only |
| Current product cost (own source) | product meta `_marginly_cost`, `_marginly_cost_state` via `WC_Product` CRUD | travels with product export/import; product storage owned by WC |
| Native COGS values | WooCommerce | not duplicated except in snapshots |
| Per-order manual inputs | order meta `_marginly_gateway_fee_actual`, `_marginly_shipping_cost_actual`, `_marginly_cogs_overrides` (JSON) via `WC_Order` CRUD | HPOS-safe; stays with the order |
| Captured item cost | order item meta `_marginly_unit_cost`, `_marginly_cost_source`, `_marginly_cost_state` | immutable record at the order |
| Derived snapshots, history, expenses, rules, summaries, jobs, audit | custom tables below | query performance and integrity |
| Settings | option `marginly_settings` (autoload no), `marginly_db_version`, `marginly_onboarding` | small |

## 2. Tables

### 2.1 `marginly_order_snapshots`: one row per order

```sql
CREATE TABLE {prefix}marginly_order_snapshots (
  order_id BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  status VARCHAR(32) NOT NULL,
  is_eligible TINYINT(1) NOT NULL DEFAULT 0,
  created_via VARCHAR(32) NOT NULL DEFAULT '',
  payment_method VARCHAR(100) NOT NULL DEFAULT '',
  date_created_gmt DATETIME NOT NULL,
  date_paid_gmt DATETIME NULL,
  report_date_gmt DATETIME NOT NULL,
  report_date_local DATE NOT NULL,
  gross_product_sales DECIMAL(20,6) NOT NULL DEFAULT 0,
  discounts DECIMAL(20,6) NOT NULL DEFAULT 0,
  product_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_income_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_collected DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  order_total DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_gross DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_reversed DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_source VARCHAR(16) NOT NULL DEFAULT 'none',
  gateway_fee_rule_id BIGINT UNSIGNED NULL,
  gateway_fee_rule_json TEXT NULL,
  shipping_cost DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_cost_source VARCHAR(16) NOT NULL DEFAULT 'none',
  shipping_cost_rule_id BIGINT UNSIGNED NULL,
  order_expenses DECIMAL(20,6) NOT NULL DEFAULT 0,
  cost_completeness VARCHAR(8) NOT NULL DEFAULT 'none',
  missing_cost_items SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  has_estimated TINYINT(1) NOT NULL DEFAULT 0,
  flags VARCHAR(255) NOT NULL DEFAULT '',
  calc_version SMALLINT UNSIGNED NOT NULL,
  source_hash CHAR(40) NOT NULL,
  synced_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (order_id),
  KEY report (is_eligible, currency, report_date_local),
  KEY completeness (is_eligible, currency, cost_completeness, report_date_local),
  KEY status (status),
  KEY payment (payment_method, report_date_local)
) {charset_collate};
```

Derived totals (net revenue, profits) are **not** stored here; they are computed by the engine from these components so a rule change needs no schema change. `calc_version` lets Rebuild find stale rows. `source_hash` = SHA-1 of the order's relevant fields (`date_modified`, item ids/qty/totals, refund ids, our meta): re-syncing an unchanged order is a no-op (idempotency).

### 2.2 `marginly_order_item_snapshots`

```sql
CREATE TABLE {prefix}marginly_order_item_snapshots (
  item_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  product_name VARCHAR(255) NOT NULL DEFAULT '',
  sku VARCHAR(100) NOT NULL DEFAULT '',
  currency CHAR(3) NOT NULL,
  report_date_local DATE NOT NULL,
  is_eligible TINYINT(1) NOT NULL DEFAULT 0,
  qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  line_subtotal DECIMAL(20,6) NOT NULL DEFAULT 0,
  line_total DECIMAL(20,6) NOT NULL DEFAULT 0,
  refunded_qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  refunded_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  reversible_qty DECIMAL(14,4) NOT NULL DEFAULT 0,
  unit_cost DECIMAL(20,6) NULL,
  cogs_total DECIMAL(20,6) NULL,
  cost_state VARCHAR(16) NOT NULL DEFAULT 'missing',
  cost_source VARCHAR(48) NOT NULL DEFAULT '',
  PRIMARY KEY  (item_id),
  KEY order_id (order_id),
  KEY product (is_eligible, currency, product_id, variation_id, report_date_local),
  KEY cost_state (cost_state, report_date_local)
) {charset_collate};
```

`unit_cost`/`cogs_total` are `NULL` when missing: never 0.

### 2.3 `marginly_refund_snapshots`

```sql
CREATE TABLE {prefix}marginly_refund_snapshots (
  refund_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  refund_date_gmt DATETIME NOT NULL,
  refund_date_local DATE NOT NULL,
  amount_gross DECIMAL(20,6) NOT NULL DEFAULT 0,
  product_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  tax_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
  manual_amount_net DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_reversed DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fee_refunded DECIMAL(20,6) NOT NULL DEFAULT 0,
  restock_json TEXT NULL,
  estimated_tax_split TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (refund_id),
  KEY order_id (order_id),
  KEY period (currency, refund_date_local)
) {charset_collate};
```

Enables refund-date reporting without loading orders.

### 2.4 `marginly_cost_history`

```sql
CREATE TABLE {prefix}marginly_cost_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id BIGINT UNSIGNED NOT NULL,     -- variation id for variations
  parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  cost DECIMAL(20,6) NULL,                 -- NULL = cost removed (missing)
  cost_state VARCHAR(16) NOT NULL,         -- known | zero_explicit | missing | estimated
  currency CHAR(3) NOT NULL,
  effective_from_gmt DATETIME NOT NULL,
  effective_to_gmt DATETIME NULL,          -- NULL = current
  source VARCHAR(32) NOT NULL,             -- editor | bulk | csv_import | native_sync | backfill
  batch_id CHAR(36) NULL,
  user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (product_id, effective_from_gmt),
  KEY current_cost (product_id, effective_to_gmt),
  KEY batch (batch_id)
) {charset_collate};
```

Invariant (enforced in a transaction by `CostHistoryRepository::record()`): per product, intervals don't overlap; inserting a new current cost closes the previous row's `effective_to_gmt`. Rows are never updated except to close `effective_to_gmt`; corrections are new rows.

### 2.5 `marginly_expenses`

```sql
CREATE TABLE {prefix}marginly_expenses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(200) NOT NULL,
  category_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(20,6) NOT NULL,
  currency CHAR(3) NOT NULL,
  expense_date DATE NOT NULL,               -- store-local date
  scope VARCHAR(8) NOT NULL DEFAULT 'business',   -- business | order
  order_id BIGINT UNSIGNED NULL,
  description TEXT NULL,
  source VARCHAR(32) NOT NULL DEFAULT 'manual',   -- manual | csv_import | pro:<id>
  external_ref VARCHAR(191) NULL,           -- dedupe key for imports/integrations
  confirmed_not_order_level TINYINT(1) NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at_gmt DATETIME NOT NULL,
  updated_at_gmt DATETIME NOT NULL,
  deleted_at_gmt DATETIME NULL,             -- soft delete
  PRIMARY KEY  (id),
  KEY period (currency, deleted_at_gmt, expense_date),
  KEY category (category_id, expense_date),
  KEY order_id (order_id),
  UNIQUE KEY external (source, external_ref)
) {charset_collate};
```

### 2.6 `marginly_expense_categories`

`id, slug (unique), name, type ENUM-like VARCHAR(12) variable|operational, overlaps_order_level TINYINT, is_default TINYINT, sort_order, archived_at_gmt`. Default rows seeded on install (10 categories from the PRD). Default categories can be renamed/archived, not deleted while referenced.

### 2.7 `marginly_gateway_fee_rules`

`id, payment_method VARCHAR(100), currency CHAR(3) NULL, fixed_amount DECIMAL(20,6), rate DECIMAL(12,8), base_mode VARCHAR(12) (incl_tax|excl_tax), refund_mode VARCHAR(12) (none|full|prorata), valid_from_gmt, valid_to_gmt NULL, created_by, created_at_gmt`. Editing a rule creates a new version (closes the old one), so historical snapshots reference an immutable row. `UNIQUE KEY (payment_method, currency, valid_from_gmt)`.

### 2.8 `marginly_shipping_cost_rules`

`id, method_id VARCHAR(64), instance_id BIGINT NULL, zone_id BIGINT NULL, currency CHAR(3) NULL, fixed_amount, per_item_amount, rate, min_weight, max_weight, priority, valid_from_gmt, valid_to_gmt, created_by, created_at_gmt`. Versioned like fee rules.

### 2.9 `marginly_daily_summaries` (cache, fully rebuildable)

```sql
CREATE TABLE {prefix}marginly_daily_summaries (
  summary_date DATE NOT NULL,
  currency CHAR(3) NOT NULL,
  refund_mode VARCHAR(8) NOT NULL,          -- refund | order
  completeness_scope VARCHAR(8) NOT NULL,   -- all | complete
  orders_count INT UNSIGNED NOT NULL DEFAULT 0,
  orders_missing_costs INT UNSIGNED NOT NULL DEFAULT 0,
  gross_product_sales DECIMAL(20,6) NOT NULL DEFAULT 0,
  discounts DECIMAL(20,6) NOT NULL DEFAULT 0,
  product_refunds DECIMAL(20,6) NOT NULL DEFAULT 0,
  net_shipping_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  other_income DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_gross DECIMAL(20,6) NOT NULL DEFAULT 0,
  cogs_reversed DECIMAL(20,6) NOT NULL DEFAULT 0,
  gateway_fees DECIMAL(20,6) NOT NULL DEFAULT 0,
  shipping_costs DECIMAL(20,6) NOT NULL DEFAULT 0,
  order_expenses DECIMAL(20,6) NOT NULL DEFAULT 0,
  aov_net_revenue DECIMAL(20,6) NOT NULL DEFAULT 0,
  aov_contribution DECIMAL(20,6) NOT NULL DEFAULT 0,
  has_estimated TINYINT(1) NOT NULL DEFAULT 0,
  calc_version SMALLINT UNSIGNED NOT NULL,
  built_at_gmt DATETIME NOT NULL,
  PRIMARY KEY  (summary_date, currency, refund_mode, completeness_scope)
) {charset_collate};
```

Business expenses are summed live from `marginly_expenses` (small table) so edits appear immediately. A day is marked dirty when any order/refund/expense touching it changes; dirty days are rebuilt by a unique async job. Dashboard queries read summaries for full days and fall back to snapshots for "today".

### 2.10 `marginly_jobs`: sync/import/export state

`id CHAR(36), type (historical_import|rebuild|backfill|export|reconcile|csv_import), status (queued|running|paused|failed|done|cancelled), params_json, cursor_json, processed, total_estimate, errors, last_error TEXT, started_by, created_at_gmt, updated_at_gmt, heartbeat_gmt`. `KEY (type, status)`. Only one active job per type (enforced by `UNIQUE KEY active_type (active_lock)` where `active_lock = type` while queued/running and `NULL` otherwise: MySQL allows multiple NULLs).

### 2.11 `marginly_audit_log`

`id, event (cost_changed|cost_backfill|cogs_override|fee_rules_reapplied|settings_changed|data_rebuild|expense_deleted|csv_import), object_type, object_id, before_json, after_json, user_id, batch_id, created_at_gmt`. `KEY (object_type, object_id)`, `KEY (event, created_at_gmt)`. No customer personal data is written to this table.

### 2.12 `marginly_sync_errors`

`id, order_id, job_id NULL, error_code, message (sanitized, no PII), attempts, first_seen_gmt, last_seen_gmt, resolved_at_gmt`. `UNIQUE (order_id, error_code)`.

## 3. Index rationale

| Query | Index |
|---|---|
| Dashboard period totals (fallback path) | `order_snapshots.report` |
| Order table filtered by completeness | `order_snapshots.completeness` |
| Product report | `order_item_snapshots.product` |
| Missing cost report | `order_item_snapshots.cost_state` |
| Refund-date totals | `refund_snapshots.period` |
| Cost-as-of lookup | `cost_history.lookup` (product_id, effective_from desc scan, LIMIT 1) |
| Expense period sums | `expenses.period` |

Indexes will be verified with `EXPLAIN` on the 100k-order dataset in Phase 6.

## 4. Order synchronization data flow

1. Hook fires → `as_enqueue_async_action('marginly_sync_order', [ $order_id ], 'marginly', true )` (unique).
2. Handler loads `wc_get_order()`, computes `source_hash`; if equal to stored hash and `calc_version` current → exit.
3. Within a single DB transaction: upsert order snapshot, replace item and refund snapshots for that order, mark affected `summary_date`s dirty (old and new dates).
4. Enqueue unique `marginly_rebuild_summaries` job.

Deletion/trash: snapshot `is_eligible = 0` on trash (restorable), row deleted on permanent delete; summaries marked dirty.

## 5. Historical import (resumable, idempotent)

- Cursor = `(date_created_gmt, order_id)` keyset pagination via `wc_get_orders([ 'date_created' => '>=...', 'orderby' => 'date', 'order' => 'ASC', 'limit' => $batch, 'return' => 'ids', 'type' => 'shop_order' ])`, de-duplicating the boundary second by id.
- Batch size setting (default 100, range 10–500). Each batch is one Action Scheduler action that re-enqueues the next batch; a lock prevents concurrent batches.
- Each order goes through the same `Snapshotter` as live sync (hash makes re-runs no-ops).
- Failure: per-order errors go to `marginly_sync_errors` and the batch continues; batch-level failure retries with exponential backoff (3 attempts), then the job pauses with a visible error.
- Memory: only IDs are held per batch; `wc_get_order` objects are released and `wp_cache_flush_runtime()` (or `wp_cache_flush_group` fallback) is called between batches.

## 6. Reconciliation

Daily unique action `marginly_reconcile` scans orders with `date_modified` since the last successful reconcile cursor (keyset) and enqueues syncs for any whose hash differs. Catches orders changed by direct imports or by code that bypasses hooks.

## 7. Uninstall

`uninstall.php` checks `marginly_settings['remove_data_on_uninstall'] === true`. If set: drop all `marginly_` tables, delete options with `marginly_` prefix, delete product/order/item meta with `_marginly_` prefix **through batched CRUD-agnostic deletes** (`delete_post_meta_by_key` for product meta; for order and order-item meta, use `wc_get_orders` + `delete_meta_data` in batches, or the WC data store APIs), unschedule `marginly` group actions, delete export files, remove custom capabilities. Multisite: per site. Never touches WooCommerce core data or native COGS values.

## 8. Migrations

- `Database\Migrator` compares `marginly_db_version` to the code's target on `plugins_loaded` (admin and cron only, not front-end requests).
- Lock: `add_option( 'marginly_migration_lock', time(), '', false )` atomic insert; stale after 10 minutes.
- Each migration is idempotent and recorded in option `marginly_migrations_applied`.
- Data migrations that touch many rows run as Action Scheduler jobs, with the UI showing "Updating data…".
- Downgrade is not supported; the plugin refuses to run reports if the DB version is newer than the code (admin notice).
