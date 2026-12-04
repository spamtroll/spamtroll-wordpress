#!/bin/bash
#
# Checks that the built ZIP is a plugin and not just a folder of files.
#
# Validate the packaged files and the metadata WordPress.org reads from them.
#
# Usage: bash dev/verify-zip.sh

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

SLUG="spamtroll"
ZIP="build/${SLUG}.zip"
OUT="build/verify"
PLUGIN_FILE="${OUT}/${SLUG}/${SLUG}.php"

[ -f "$ZIP" ] || { echo "No $ZIP — run dev/build-zip.sh first" >&2; exit 2; }

rm -rf "$OUT"
mkdir -p "$OUT"
unzip -q "$ZIP" -d "$OUT"

fail() { echo "FAIL: $1" >&2; exit 1; }

[ -f "$PLUGIN_FILE" ] || fail "no ${SLUG}/${SLUG}.php in the archive"
[ -f "${OUT}/${SLUG}/vendor/autoload.php" ] || fail "no vendor/autoload.php — the plugin would refuse to load"
[ -f "${OUT}/${SLUG}/readme.txt" ] || fail "no readme.txt — wordpress.org requires one"

for unwanted in tests dev .github phpstan.neon vendor/bin vendor/phpunit vendor/pestphp; do
  [ ! -e "${OUT}/${SLUG}/${unwanted}" ] || fail "${unwanted} was packaged"
done

[ -f "${OUT}/${SLUG}/composer.json" ] || fail "no Composer manifest for bundled dependencies"
[ -f "${OUT}/${SLUG}/composer.lock" ] || fail "no lock file identifying bundled dependency versions"

header_version=$(sed -n 's/^ \* Version:[[:space:]]*//p' "$PLUGIN_FILE" | head -1 | tr -d '[:space:]')
stable_tag=$(sed -n 's/^Stable tag:[[:space:]]*//p' "${OUT}/${SLUG}/readme.txt" | head -1 | tr -d '[:space:]')

[ -n "$header_version" ] || fail "no Version in the plugin header"
[ "$header_version" = "$stable_tag" ] || fail "header says ${header_version}, readme.txt Stable tag says ${stable_tag}"

text_domain=$(sed -n 's/^ \* Text Domain:[[:space:]]*//p' "$PLUGIN_FILE" | head -1 | tr -d '[:space:]')
[ "$text_domain" = "spamtroll-anti-spam" ] || fail "Text Domain must match the directory slug spamtroll-anti-spam"

plugin_uri=$(sed -n 's/^ \* Plugin URI:[[:space:]]*//p' "$PLUGIN_FILE" | head -1 | tr -d '[:space:]')
author_uri=$(sed -n 's/^ \* Author URI:[[:space:]]*//p' "$PLUGIN_FILE" | head -1 | tr -d '[:space:]')
if [ -n "$plugin_uri" ] && [ -n "$author_uri" ] && [ "${plugin_uri%/}" = "${author_uri%/}" ]; then
  fail "Plugin URI and Author URI must point to different pages"
fi

echo "OK: ${SLUG} ${header_version}, vendor/ present, no development files packaged"
