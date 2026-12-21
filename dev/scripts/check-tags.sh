#!/bin/bash
# Check tags on a real site: tables, tag names and keys, customer and order links, the delete hooks; on the posts store, on HPOS
# with sync on and on HPOS with sync off.
# Uses temporary tags, users and orders and removes them; restores the store settings. Not for staging.
#   ./run.sh check-tags --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

hpos_option=woocommerce_custom_orders_table_enabled
sync_option=woocommerce_custom_orders_table_data_sync_enabled
was_hpos=$("${WP[@]}" option get "$hpos_option" 2>/dev/null | tail -1)
was_sync=$("${WP[@]}" option get "$sync_option" 2>/dev/null | tail -1)
move() { "${WP[@]}" eval-file dev/scripts/check-query-store.php "$1" "$2" 2>&1 | tail -3; }
restore() {
  move "${was_hpos:-no}" "${was_sync:-no}" >/dev/null
}
trap restore EXIT

fails=0
run() {
  local out
  out=$("${WP[@]}" eval-file dev/scripts/check-tags.php "$@" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL|INFO) '
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS done' <<<"$out" || { echo "FAIL $*: no result"; echo "$out" | tail -8; fails=$((fails + 1)); }
}
run store
for store in posts hpos-sync hpos; do
  case $store in
    posts) move no no >/dev/null ;;
    hpos-sync) move yes yes >/dev/null ;;
    hpos) move yes no >/dev/null ;;
  esac
  run orders "$store"
done
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
