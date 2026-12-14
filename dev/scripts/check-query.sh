#!/bin/bash
# The Get data query layer on a real site, in each of the four order stores (posts, posts with sync, HPOS, HPOS with sync): the same fixture orders give the same rows, counts and pages.
# Uses temporary orders and removes them; restores the store settings it changed. Not for staging.
#   ./run.sh check-query --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

hpos_option=woocommerce_custom_orders_table_enabled
sync_option=woocommerce_custom_orders_table_data_sync_enabled
was_hpos=$("${WP[@]}" option get "$hpos_option" 2>/dev/null | tail -1)
was_sync=$("${WP[@]}" option get "$sync_option" 2>/dev/null | tail -1)
move() { "${WP[@]}" eval-file dev/scripts/check-query-store.php "$1" "$2" 2>&1 | tail -3; }
restore() { move "${was_hpos:-no}" "${was_sync:-no}" >/dev/null; }
trap restore EXIT

fails=0
for mode in posts posts-sync hpos hpos-sync; do
  [[ $mode == hpos* ]] && hpos=yes || hpos=no
  [[ $mode == *-sync ]] && sync=yes || sync=no
  move "$hpos" "$sync" >/dev/null
  out=$("${WP[@]}" eval-file dev/scripts/check-query.php "$mode" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL) '
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS ' <<<"$out" || { echo "FAIL $mode: no result"; echo "$out" | tail -5; fails=$((fails + 1)); }
done
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
