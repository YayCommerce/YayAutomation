#!/bin/bash
# Check Run now and test runs on a real site: a test sends and changes nothing, starts no Call child, reaches an extension's handle
# with is_test(), never counts toward limits, stats or claims, caps loops at 20 per run; Run now starts a live run; permissions; the
# pre-fill on the posts store and on HPOS.
# Uses temporary workflows, orders, users and runs and removes them; restores the store settings and acme-rewards. Not for staging.
#   ./run.sh check-manual-runs --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

hpos_option=woocommerce_custom_orders_table_enabled
sync_option=woocommerce_custom_orders_table_data_sync_enabled
was_hpos=$("${WP[@]}" option get "$hpos_option" 2>/dev/null | tail -1)
was_sync=$("${WP[@]}" option get "$sync_option" 2>/dev/null | tail -1)
"${WP[@]}" plugin is-active acme-rewards 2>/dev/null && was_acme=yes || was_acme=no
move() { "${WP[@]}" eval-file dev/scripts/check-query-store.php "$1" "$2" 2>&1 | tail -3; }
restore() {
  move "${was_hpos:-no}" "${was_sync:-no}" >/dev/null
  [[ $was_acme == yes ]] || "${WP[@]}" plugin deactivate acme-rewards >/dev/null 2>&1
}
trap restore EXIT
"${WP[@]}" plugin activate acme-rewards >/dev/null 2>&1

fails=0
run() {
  local out
  out=$("${WP[@]}" eval-file dev/scripts/check-manual-runs.php "$@" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL|INFO) '
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS ' <<<"$out" || { echo "FAIL $*: no result"; echo "$out" | tail -8; fails=$((fails + 1)); }
}
run all
for store in posts hpos; do
  [[ $store == hpos ]] && hpos=yes || hpos=no
  move "$hpos" no >/dev/null
  run prefill "$store"
done
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
