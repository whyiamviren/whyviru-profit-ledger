# Release checklist

Every box needs evidence (link to CI run, report, or screenshot). Nothing is published or submitted without explicit owner approval.

## Naming and legal
- ☐ Final name/slug approved (D-01); no "Woo" prefix; display name uses "for WooCommerce" only as compatibility suffix
- ☐ No WordPress/WooCommerce logos or implied affiliation in name, banner, icon, screenshots or readme
- ☐ `License: GPL-2.0-or-later` in main file and readme; `LICENSE` file present
- ☐ Every bundled library listed with its license in `readme.txt` and `LICENSES/` (brick/math MIT, Chart.js MIT, @wordpress/* GPL-2.0-or-later, …)

## Code quality
- ☐ PHPCS (WPCS, PHPCompatibilityWP 8.1+) 0 errors
- ☐ PHPStan level 6 0 errors
- ☐ ESLint / Stylelint 0 errors
- ☐ Plugin Check (PCP) on the built ZIP: 0 errors, warnings reviewed and justified below
- ☐ No `error_log`/`var_dump`/debug code; `WP_DEBUG` on produces no notices on any plugin screen

## Tests (executed, results attached)
- ☐ Unit suite green · ☐ Integration suite green on HPOS (sync off), HPOS (sync on), legacy
- ☐ E2E green on block and classic checkout
- ☐ Fixtures F1–F12 green · ☐ Dashboard = export test green
- ☐ 10k and 100k benchmarks run, results recorded
- ☐ Security tests (permission matrix, CSV escaping, leakage) green

## Compatibility
- ☐ Minimum versions in headers match tested minimums (D-02)
- ☐ `Tested up to` = latest WordPress major tested; `WC tested up to` = latest WooCommerce tested
- ☐ HPOS / cart-checkout-blocks compatibility declared only after tests pass
- ☐ Multisite activation tested

## WordPress.org Detailed Plugin Guidelines
- ☐ GPL-compatible everything (G1)
- ☐ Human-readable source or documented build: `assets/src` included in ZIP or public repo linked in readme with build steps (G4)
- ☐ No trialware, locked features or license checks (G5)
- ☐ No external services; if any added, disclosed in readme (G6)
- ☐ No tracking without opt-in (G7)
- ☐ No executable code from third parties; no remote updates (G8)
- ☐ No illegal/dishonest behaviour, no review manipulation (G9)
- ☐ No unrequested front-end credits/links (G10)
- ☐ Admin notices dismissible, limited to the plugin's context; no dashboard hijacking (G11)
- ☐ readme not spammy, ≤ 5 tags, accurate claims (G12)
- ☐ Uses WordPress-bundled libraries (React via `wp-element`, etc.) (G13)
- ☐ Version number increments each release; SVN only for releases (G14–15)
- ☐ Plugin complete at submission (G16)
- ☐ Trademarks respected (G17)

## Package
- ☐ `bin/build-zip.sh` produces `dist/<slug>-<version>.zip` from a clean checkout
- ☐ ZIP contains only: main file, `uninstall.php`, `readme.txt`, `src/`, `vendor-prefixed/`, `assets/build/`, `assets/src/` (or source link), `languages/`, `LICENSE`, `LICENSES/`
- ☐ ZIP excludes: `node_modules`, `tests`, `bin`, `.github`, `.git*`, dotfiles, `composer.lock` (optional), `phpunit*`, `phpcs*`, caches, `.env`, credentials, `*.sql`, `dist/`
- ☐ Installs and activates on a clean site from the ZIP
- ☐ `.pot` generated (`wp i18n make-pot`)

## readme.txt
- ☐ Description, Installation, FAQ (refund dating, missing costs, taxes, multi-currency, native COGS), Screenshots, Changelog, Upgrade Notice, Privacy section
- ☐ Validated with the WordPress.org readme validator

## Release
- ☐ `CHANGELOG.md` and readme changelog updated
- ☐ Version bumped in main file, `readme.txt` Stable tag, `MARGINLY_VERSION`, `package.json`
- ☐ SVN steps prepared (trunk, tag, assets): **execute only after approval**
- ☐ Known-issues document updated
- ☐ Owner approval recorded (date, name)
