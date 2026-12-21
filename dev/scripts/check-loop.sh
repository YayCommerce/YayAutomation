#!/bin/bash
# Order and customer actions in a For each over real orders, on posts and on HPOS: Interval → Get orders → For each → note + status, a listener on the status change, run detail, and the chained run limits.
# Uses temporary orders, customers, workflows and runs and removes them; restores the store settings it changed. Not for staging.
#   ./run.sh check-loop --wp-env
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
for mode in posts hpos; do
  [[ $mode == hpos ]] && hpos=yes || hpos=no
  move "$hpos" no >/dev/null
  out=$("${WP[@]}" eval-file dev/scripts/check-loop.php "$mode" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL) '
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS ' <<<"$out" || { echo "FAIL $mode: no result"; echo "$out" | tail -8; fails=$((fails + 1)); }
done
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
