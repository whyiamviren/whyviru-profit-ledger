# Submitting Marginly to WordPress.org

Status on 2026-12-16: the release ZIP passes Plugin Check with no errors or warnings, and 120/120 automated tests pass on both HPOS and legacy order storage.

## Before you submit (owner actions)

1. **WordPress.org account.** `readme.txt` lists `Contributors: whyiamviren`. Replace it with your exact WordPress.org username (case-sensitive) if different.
2. **Check the name is free.** Open https://wordpress.org/plugins/marginly-profit-analytics/: it should be "not found". Also search the directory for "Marginly".
3. **Optional but recommended:** add `Plugin URI` / `Author URI` headers if you have a product page (e.g. on nextdevera.com). Do not use "woo" in any domain you link.
4. **Screenshots and banner** go to the SVN `/assets` folder after approval, not in the ZIP:
   - `screenshot-1.png` … `screenshot-5.png` matching the captions in readme.txt
   - `banner-772x250.png`, `banner-1544x500.png`, `icon-128x128.png`, `icon-256x256.png`
   - No WooCommerce or WordPress logos in them.

## Submit

1. Go to https://wordpress.org/plugins/developers/add/ while logged in.
2. Upload `marginly-profit-analytics-1.0.0.zip`.
3. Confirm the slug shown is `marginly-profit-analytics`.
4. Reviews take 1–10 weeks. Reply to the review email from the same address; fix and re-upload in the reply flow.

## After approval (SVN)

```
svn co https://plugins.svn.wordpress.org/marginly-profit-analytics marginly-svn
cd marginly-svn
# copy the ZIP contents into trunk/
cp -r /path/to/marginly-profit-analytics/* trunk/
svn add --force trunk
svn cp trunk tags/1.0.0
# copy banners, icons and screenshots into assets/
svn add --force assets
svn ci -m "Release 1.0.0" --username YOUR_WPORG_USERNAME
```

Stable tag in readme.txt must equal the tag folder (1.0.0). Bump `Version`, `MARGINLY_VERSION` and `Stable tag` together for every release.

## Known limitations (documented in readme FAQ / to address later)

- Admin screens are server-rendered PHP with a small vanilla JS file (React UI from the original plan not built).
- Decimal maths uses a built-in class (bcmath when available, 64-bit integer fallback) instead of brick/math.
- Fee and shipping rules are stored in settings; each order keeps the rule it was analysed with.
- No daily summary cache yet; reports query snapshot tables directly (fine at the tested scale; 10k/100k-order benchmarks not yet run).
- Classic (shortcode) checkout not exercised through the UI; it uses the same `woocommerce_new_order` hook as the tested paths.
- CSV cost import and historical cost backfill wizard are not built yet.
