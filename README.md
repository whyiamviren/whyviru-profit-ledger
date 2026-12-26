# Marginly – Profit Analytics for WooCommerce

See what a WooCommerce store actually earns: product costs, refunds, payment gateway fees, shipping costs and expenses in one profit report. Built for submission to the WordPress.org plugin directory.

- Requires WordPress 7.1+, WooCommerce 11.3+, PHP 8.1+
- HPOS and legacy order storage, block and classic checkout
- No external services, no telemetry, no CDNs
- License: GPL-2.0-or-later

## Repository layout

| Path | What it is | In release ZIP |
|---|---|---|
| `marginly-profit-analytics.php`, `src/`, `assets/`, `readme.txt`, `uninstall.php` | The plugin | Yes |
| `tests/` | Engine tests (CLI) and integration tests (need WordPress + WooCommerce) | No |
| `docs/` | PRD, architecture, database, financial rules, security, test plan, submission guide | No |
| `dev/local-site/` | Local XAMPP helpers: site builder with sample data, test runner, HPOS switch | No |
| `bin/build-zip.sh` | Builds `dist/marginly-profit-analytics-<version>.zip` using `.distignore` | No |

## Quick start

```bash
php tests/run-finance-tests.php          # calculation engine, 41 checks
php tests/run-finance-tests.php --int    # same, without bcmath
bin/build-zip.sh                         # release ZIP in dist/
```

Integration tests: copy `dev/local-site/marginly-dev.php` and the `tests/` folder into a folder inside a local WordPress site (see the header comment in the file), then open `marginly-dev.php?do=tests` from localhost.

## Status (1.0.0 release candidate, 16 Dec 2026)

- Plugin Check: no errors, no warnings (all categories)
- 41 engine + 79 integration tests pass on HPOS and legacy storage
- Figures identical on both storage modes; real block-checkout order verified

How calculations work: [`docs/FINANCIAL-CALCULATIONS.md`](docs/FINANCIAL-CALCULATIONS.md). How to submit: [`docs/SUBMISSION.md`](docs/SUBMISSION.md).
