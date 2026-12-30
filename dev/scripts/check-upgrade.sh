#!/bin/bash
# Data continuity on a throwaway wp-env site: install the first zip, seed it, replace the plugin with the second zip, check nothing was lost.
#   ./run.sh check-upgrade --wp-env <from.zip> <to.zip>
# A `to` zip of the same edition as `from` replaces the plugin in place (wp plugin install --force). A Pro zip (folder yaymatik-pro)
# over a free one is installed and activated with wp-env's dev license, then the free plugin is deactivated and deleted, as the Pro
# handoff says. Not part of check-all.
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
[[ $1 == --wp-env && -f $2 && -f $3 ]] || { echo "Usage: ./run.sh check-upgrade --wp-env <from.zip> <to.zip>"; exit 1; }
repo=$(pwd)
from=$2
to=$3
edition=lite
unzip -l "$to" | grep -q ' yaymatik-pro/yaymatik-pro.php$' && edition=pro
from_edition=lite
unzip -l "$from" | grep -q ' yaymatik-pro/yaymatik-pro.php$' && from_edition=pro
# Plugin folders as the zips name them (the free one is the WordPress.org slug).
folder() { unzip -Z1 "$1" | head -1 | cut -d/ -f1; }
from_folder=$(folder "$from")
to_folder=$(folder "$to")
port=8930

# The site's own folder: its .wp-env.json, and what the container reads and writes (zips, this script, snapshots).
env=$(mktemp -d -t yaymatik-upgrade.XXXXXX) || exit 1
mkdir -p "$env/work"
cp "$from" "$env/work/from.zip"
cp "$to" "$env/work/to.zip"
cp dev/scripts/check-upgrade.php tests/Unit/Pro/fixtures/login-no-cart.json "$env/work/"
cat > "$env/.wp-env.json" <<JSON
{
  "core": null,
  "phpVersion": "8.1",
  "port": $port,
  "testsEnvironment": false,
  "plugins": ["https://downloads.wordpress.org/plugin/woocommerce.11.3.0.zip"],
  "mappings": {
    "wp-content/mu-plugins": "$repo/dev/wp/mu-plugins",
    "wp-content/plugins/acme-rewards": "$repo/dev/example-extension",
    "wp-content/yaymatik-upgrade": "$env/work"
  },
  "config": { "WP_DEBUG_LOG": true, "WP_DEBUG_DISPLAY": false }
}
JSON
wpenv() { (cd "$env" && "$repo/node_modules/.bin/wp-env" "$@"); }
wp() { wpenv run cli wp "$@" 2>&1; }
phase() { wp eval-file wp-content/yaymatik-upgrade/check-upgrade.php "$@"; }
cleanup() {
  wpenv destroy --force >/dev/null 2>&1
  rm -rf "$env"
}
trap cleanup EXIT

fails=0
report() { grep -E '^(PASS|FAIL) ' <<<"$1"; fails=$((fails + $(grep -c '^FAIL ' <<<"$1"))); }
step() { "$@" >/dev/null 2>&1 || { echo "FAIL $*"; fails=$((fails + 1)); }; }

echo "=== $(basename "$from") → $(basename "$to") ($edition), sha256 of the first: $(shasum -a 256 "$from" | cut -d' ' -f1)"
wpenv start >/dev/null 2>&1 || { echo "Could not start the throwaway site."; exit 1; }
step wpenv run cli wp plugin install wp-content/yaymatik-upgrade/from.zip --activate
report "$(phase seed)"
report "$(phase events order)"
report "$(phase events review)"
report "$(phase events rest)"
# From a build with due dates (DB 20): a due-date workflow with the example extension's rewards, before the baseline below.
due=false
unzip -l "$from" | grep -q 'Workflow/Core/Runtime/DueSweep.php$' && due=true
if $due; then
  step wpenv run cli wp plugin activate acme-rewards
  report "$(phase due-seed)"
fi
# Claims and stops: settings that 1.0 workflows don't have, and the claims 1.0 made.
report "$(phase claims-seed)"
report "$(phase claims-wait)"
# Steps and triggers: an Order note added run at its Wait and a Generate coupon run with its box, on the old build.
report "$(phase steps-seed)"
# The same requests on the old build first: debug.log then holds what this site logs without the new build.
requests() {
  local jar code
  jar=$(mktemp)
  curl -s -o /dev/null "http://localhost:$port/"
  curl -s -o /dev/null -c "$jar" "http://localhost:$port/wp-login.php"
  curl -s -o /dev/null -b "$jar" -c "$jar" -d 'log=admin&pwd=password&wp-submit=Log+In&testcookie=1' "http://localhost:$port/wp-login.php"
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" "http://localhost:$port/wp-admin/admin.php?page=yaymatik")
  rm -f "$jar"
  echo "$code"
}
logged() { wpenv run cli cat wp-content/debug.log 2>/dev/null | grep -E 'PHP (Notice|Warning|Fatal|Deprecated|Parse)' | sed -E 's/^\[[^]]*\] //' | sort -u; }
requests >/dev/null
baseline=$(logged)
phase snapshot wp-content/yaymatik-upgrade/before.json >/dev/null

if [[ $edition == "$from_edition" ]]; then
  step wpenv run cli wp plugin install wp-content/yaymatik-upgrade/to.zip --force
else
  step wpenv run cli wp plugin install wp-content/yaymatik-upgrade/to.zip --activate
  step wpenv run cli wp plugin deactivate "$from_folder"
  step wpenv run cli wp plugin delete "$from_folder"
fi
active=$(wp plugin list --status=active --field=name | grep -xE "$from_folder|$to_folder" | tr -d '\r' | paste -sd, -)
[[ $active == "$to_folder" ]] && echo "PASS Active after the replace: $active" || { echo "FAIL Active after the replace: '$active'"; fails=$((fails + 1)); }

# One admin and one storefront request on the new build.
code=$(requests)
[[ $code == 200 ]] && echo "PASS The YayMatik admin page loads ($code)" || { echo "FAIL The YayMatik admin page: $code"; fails=$((fails + 1)); }

$due && report "$(phase due-verify)"
out=$(phase verify wp-content/yaymatik-upgrade/before.json "$edition")
report "$out"
echo "Changed keys: $(sed -n 's/^CHANGED //p' <<<"$out")"
$due && report "$(phase due-link)"
report "$(phase opens)"
report "$(phase claims-verify)"
report "$(phase steps-verify)"
report "$(phase finish wp-content/yaymatik-upgrade/before.json)"
before=$(phase starts | sed -n 's/^BEFORE //p' | tr -d '\r')
report "$(phase started "$before")"
[[ $edition == pro ]] && report "$(phase pro wp-content/yaymatik-upgrade/login-no-cart.json)"
# The control steps on the updated site, in their own calls: runs start at the end of the process that saw the orders.
report "$(phase controls "$edition")"
report "$(phase controls-check "$edition")"
# 1.0 workflows with rules on order fields that now declare a query, and with Generate coupon: the same paths and outputs.
report "$(phase legacy)"
report "$(phase legacy-check)"
# Get data on the updated site: 120 orders first, then one more starts one run, which waits in item 2 through a second update of the
# same zip (the upgrade path runs again) and then finishes.
report "$(phase query)"
report "$(phase query-wait)"
step wpenv run cli wp plugin install wp-content/yaymatik-upgrade/to.zip --force
[[ $(wp plugin list --status=active --field=name | grep -cxE "$to_folder") == 1 ]] && echo "PASS Active after the second update: $to_folder" || { echo "FAIL Active after the second update"; fails=$((fails + 1)); }
report "$(phase query-finish)"
report "$(phase query-pro "$edition")"
# A loop on the updated site: it waits in item 2, then finishes; then the item limit.
report "$(phase loop "$edition")"
report "$(phase loop-wait)"
report "$(phase loop-finish "$edition")"
report "$(phase limit)"
report "$(phase limit-check)"
# Order steps in a loop over orders act on each item; a 1.0 workflow without a loop is unchanged.
report "$(phase actions "$edition")"
report "$(phase actions-check "$edition")"
# An Interval workflow on the updated site: one tick action; after the plugin is deactivated and activated, still one.
report "$(phase interval)"
step wpenv run cli wp plugin deactivate "$to_folder"
left=$(wp eval "echo 'LEFT ', count( as_get_scheduled_actions( [ 'hook' => 'yaymatik_interval_tick', 'status' => 'pending', 'per_page' => -1 ], 'ids' ) ), PHP_EOL;" | sed -n 's/^LEFT //p' | tr -d '\r')
[[ $left == 0 ]] && echo "PASS Interval: deactivating the plugin leaves no tick action" || { echo "FAIL Interval: deactivating the plugin left '$left' tick action(s)"; fails=$((fails + 1)); }
step wpenv run cli wp plugin activate "$to_folder"
# The next request repairs the action in Cleanup::ensure(), then the check reads it.
wp eval 'echo 1;' >/dev/null
report "$(phase interval-check)"
# A Called by workflow and a caller saved after the update: one child run, the typed input, and no schema change.
report "$(phase call)"
report "$(phase call-check)"
# A test run of a 1.0 workflow and a Run now saved after the update.
report "$(phase manual)"
# A 1.0 workflow has no template id: it opens, activates and Activate names nothing.
report "$(phase template)"
# The run limit on a 1.0 workflow, last: it refuses the next start of the paid workflow.
report "$(phase runlimit)"
report "$(phase runlimit-check)"

new=$(comm -13 <(echo "$baseline") <(logged))
[[ -z $baseline ]] || echo "Logged before the replace too (not counted): $(echo "$baseline" | cut -c1-160 | paste -sd'|' -)"
[[ -z $new ]] && echo "PASS No new PHP notice or warning in debug.log" || { echo "FAIL debug.log, new since the replace:"; echo "$new" | head -20; fails=$((fails + 1)); }

echo
[[ $fails == 0 ]] && echo "All checks passed." || echo "$fails check(s) failed."
[[ $fails == 0 ]]
