#!/bin/bash
# Fails when the free zip holds YayMatik Pro: includes/Pro, a Pro step id or `yaymatik-pro` in assets/dist, or a Pro template id in assets/dist or PHP;
# while the teaser is hidden, also its text or link in assets/dist or the .pot; and when its classmap names RegisterDev.
# WordPress.org's own rules: dev/scripts/check-wporg.sh.
#   dev/scripts/lib/check-lite-zip.sh release/yaymatik-automation-for-woocommerce.zip   (run by release.sh for the free edition)
cd "$(dirname "$0")/../../.." || exit 1
source dev/scripts/lib/wporg.sh
zip=$1
[[ -f $zip ]] || { echo "No zip: $zip"; exit 1; }

# One source each: ProCatalog for step ids, Pro's template classes for template ids.
steps=$(php -r 'define( "ABSPATH", "/" ); require "includes/Workflow/Core/Definition/ProCatalog.php"; echo implode( " ", array_keys( YayMatik\Workflow\Core\Definition\ProCatalog::STEPS ) );') || exit 1
templates=$(grep -rhoE "const ID = '[a-z0-9-]+'" includes/Pro/Workflow/Templates | sed -E "s/.*'(.*)'/\1/")
[[ -n $templates ]] || { echo "No Pro template ids found in includes/Pro/Workflow/Templates"; exit 1; }

found=()
unzip -Z1 "$zip" | grep -q "^$WPORG_SLUG/includes/Pro/" && found+=("includes/Pro")
# The zip leaves RegisterDev.php out: a classmap naming it breaks a site with YAYMATIK_IS_DEVELOPMENT.
unzip -p "$zip" "$WPORG_SLUG/vendor/composer/autoload_classmap.php" | grep -q RegisterDev && found+=("RegisterDev in the classmap")
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
unzip -q "$zip" -d "$tmp" || exit 1
[[ -d $tmp/$WPORG_SLUG/assets/dist && -d $tmp/$WPORG_SLUG/languages ]] || { echo "The zip has no assets/dist or languages/"; exit 1; }
# The free yaymatik.php names yaymatik-pro.php on purpose (the hand-off to Pro): `yaymatik-pro` is looked for in assets/dist only.
for word in yaymatik-pro $templates; do
    # Quoted: `cart-series` is also the start of a longer template id.
    grep -rqE "[\"'\`]$word[\"'\`]|$word/" "$tmp/$WPORG_SLUG/assets/dist" && found+=("$word in assets/dist")
done
for word in $templates; do
    grep -rqE --include='*.php' "[\"'\`]$word[\"'\`]" "$tmp/$WPORG_SLUG" && found+=("$word in PHP")
done
for step in $steps; do
    # A whole word: minified object keys aren't quoted.
    grep -rqwF "$step" "$tmp/$WPORG_SLUG/assets/dist" && found+=("$step in assets/dist")
done

# Remove with the revert of the hidden teaser (src/lite/teaser.ts).
TEASER_HIDDEN=true
if $TEASER_HIDDEN; then
    # Without the plugin header's Plugin URI: the same address as the teaser's link.
    sed '/^#\. Plugin URI of the plugin$/,/^msgstr/d' "$tmp/$WPORG_SLUG/languages/$WPORG_SLUG.pot" > "$tmp/pot"
    for text in 'Get YayMatik Pro' 'yaycommerce.com/yaymatik'; do
        grep -rqF "$text" "$tmp/$WPORG_SLUG/assets/dist" "$tmp/pot" && found+=("$text in assets/dist or the .pot")
    done
fi

if [[ ${#found[@]} -gt 0 ]]; then
    printf 'Lite zip check failed, found:\n'
    printf '  %s\n' "${found[@]}"
    exit 1
fi
echo "Lite zip check: no Pro code ($(( 1 + $(wc -w <<< "$templates") + $(wc -w <<< "$steps") )) names checked)."
