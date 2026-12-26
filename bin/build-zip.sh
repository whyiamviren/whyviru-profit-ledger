#!/usr/bin/env bash
# Builds the WordPress.org release ZIP (runtime files only, per .distignore) into dist/.
set -euo pipefail
cd "$(dirname "$0")/.."
SLUG=marginly-profit-analytics
VERSION=$(grep -m1 "Version:" "$SLUG.php" | awk '{print $NF}')
STABLE=$(grep -m1 "Stable tag:" readme.txt | awk '{print $NF}')
[ "$VERSION" = "$STABLE" ] || { echo "Version ($VERSION) and Stable tag ($STABLE) differ" >&2; exit 1; }
rm -rf dist && mkdir -p "dist/$SLUG"
mapfile -t IGNORE < <(grep -v '^\s*$' .distignore | sed 's#^/##')
git ls-files | while read -r f; do
	for pat in "${IGNORE[@]}"; do
		[[ "$f" == "$pat" || "$f" == "$pat"/* ]] && continue 2
	done
	mkdir -p "dist/$SLUG/$(dirname "$f")"
	cp "$f" "dist/$SLUG/$f"
done
( cd dist && zip -qr "$SLUG-$VERSION.zip" "$SLUG" )
echo "dist/$SLUG-$VERSION.zip"
