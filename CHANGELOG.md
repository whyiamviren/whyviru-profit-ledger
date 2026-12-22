# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning: [SemVer](https://semver.org/).

## [1.0.0]: release candidate (2026-12-16)

### Changed
- Renamed to Whyviru Profit Ledger for WooCommerce (slug `whyviru-profit-ledger`) after the WordPress.org plugin review.
- Chart.js updated to 4.6.3.
- Report output is passed through `wp_kses()` with an explicit list of allowed tags.

### Added
- Profit dashboard: revenue, net profit, total costs, net margin and orders cards; performance chart (revenue and costs bars, net profit and margin lines; daily, weekly or monthly); cost breakdown donut; profit statement; compare with the previous period or the same period last year.
- Order, product, missing-cost and expense reports with CSV export (formula-injection safe).
- Product and variation cost fields, bulk cost editor, cost history.
- Gateway fee and shipping cost rules with actual per-order overrides.
- Expense manager with double-counting guard.
- Background order analysis on Action Scheduler; HPOS and legacy storage.
- Cost/profit meta stripped from WooCommerce REST responses.

### Changed
- Renamed from the working name WooProfitIQ to Whyviru Profit Ledger (WordPress.org trademark rules).
- All database queries use prepared statements with %i identifiers.
- Amount-only refund tax split computed without an intermediate rounded ratio.

### Verified
- 41 engine tests + 79 integration tests pass on legacy storage and on HPOS.
- Identical figures on legacy and HPOS storage (to 6 decimals).
- Real block-checkout order captured automatically.
- Plugin Check: "No errors found" (all categories, errors and warnings).

## [Unreleased]

### Added
- Phase 0 documentation: AGENTS.md, PRD, architecture, database schema, financial calculation specification with acceptance fixtures F1–F12, REST API design, security design, roadmap with implementation checklist, test plan, release checklist, decision register (D-01 … D-18).

### Notes
- No plugin code yet. Product name and slug are provisional pending decision D-01 (trademark conflict with "Woo").
