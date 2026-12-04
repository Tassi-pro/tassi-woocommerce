#!/usr/bin/env bash
#
# Builds the installable plugin: build/tassi-woocommerce-<version>.zip
#
# - production dependencies only (composer install --no-dev);
# - dependencies prefixed with Strauss (TassiWC\Vendor\...), so another plugin bundling
#   tassi-php, nyholm/psr7 or the PSR interfaces in another version cannot conflict;
# - translations compiled; tests and development files left out.
#
# Usage: composer build (needs the dev dependencies: composer install)
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
slug="tassi-woocommerce"
version="$(sed -n 's/^ \* Version: *//p' "$root/$slug.php" | tr -d '[:space:]')"
build="$root/build"
dir="$build/$slug"

if [ ! -x "$root/vendor/bin/strauss" ]; then
    echo "Strauss is missing: run composer install first." >&2
    exit 1
fi

rm -rf "$build"
mkdir -p "$dir"

# Files of the working tree that git tracks or would track (respects .gitignore).
(cd "$root" && git ls-files -z --cached --others --exclude-standard \
    | while IFS= read -r -d '' f; do [ -e "$f" ] && printf '%s\0' "$f"; done \
    | xargs -0 tar -cf -) | tar -xf - -C "$dir"

# Translations are compiled from the sources being packaged.
php "$root/bin/i18n.php" check
php "$root/bin/i18n.php" mo
cp "$root"/languages/*.mo "$dir/languages/"

cd "$dir"
# Without its own suffix, the build's autoloader has the same class name as the project's one
# (both come from composer.lock) and Strauss, which loads both, stops with a fatal error.
composer config autoloader-suffix TassiWooCommerce
composer install --no-dev --no-interaction --no-progress --prefer-dist --quiet
# Strauss loads the autoloader of the current folder (the build, without Strauss): the project one comes first.
php -d auto_prepend_file="$root/vendor/autoload.php" "$root/vendor/brianhenryie/strauss/bin/strauss" --no-interaction
# Point the plugin code at the prefixed copies. Done here rather than by Strauss, which would
# also rename the plugin's own namespace (Tassi\WooCommerce is inside Tassi\, tassi-php's namespace).
find src tassi-woocommerce.php -name '*.php' -print0 | xargs -0 perl -pi -e '
    s/(?<![\w\\])Tassi\\(?!WooCommerce\b)/TassiWC\\Vendor\\Tassi\\/g;
    s/(?<![\w\\])(Psr|Nyholm|Http\\Discovery)\\/TassiWC\\Vendor\\$1\\/g;
'
composer dump-autoload --no-dev --classmap-authoritative --quiet

# Nothing a shop needs at runtime.
rm -rf tests bin .github phpunit.xml.dist .gitignore .gitattributes composer.json composer.lock CONTRIBUTING.md
rm -rf vendor-prefixed/*/*/tests

# The plugin must not reference an unprefixed dependency any more.
if grep -rqE '^use (Tassi\\(TassiClient|Exception|Service|Currency|OptionType|PackageStatus|Webhook)|Psr\\|Nyholm\\)' src; then
    echo "Unprefixed dependency left in src/:" >&2
    grep -rnE '^use (Tassi\\(TassiClient|Exception|Service|Currency|OptionType|PackageStatus|Webhook)|Psr\\|Nyholm\\)' src >&2
    exit 1
fi

cd "$build"
zip -rqX "$slug-$version.zip" "$slug"
echo "build/$slug-$version.zip"
