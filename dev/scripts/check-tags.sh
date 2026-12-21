#!/bin/bash
# Check tags on a real site: tables, tag names and keys, customer and order links, the delete hooks, and Get data tag rules;
# on the posts store, on HPOS with sync on and on HPOS with sync off. The customer rules run again with wp_users in another
# collation (unicode_ci <-> unicode_520_ci), restored on exit. --bench: EXPLAIN on 20,000 accounts and 50,000 links.
# Uses temporary tags, users and orders and removes them; restores the store settings. Not for staging.
#   ./run.sh check-tags --wp-env [--bench]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1
bench=no
[[ $2 == --bench ]] && bench=yes

hpos_option=woocommerce_custom_orders_table_enabled
sync_option=woocommerce_custom_orders_table_data_sync_enabled
was_hpos=$("${WP[@]}" option get "$hpos_option" 2>/dev/null | tail -1)
was_sync=$("${WP[@]}" option get "$sync_option" 2>/dev/null | tail -1)
move() { "${WP[@]}" eval-file dev/scripts/check-query-store.php "$1" "$2" 2>&1 | tail -3; }
# Prints the users table's collation, or converts the table to the one given.
users_collation() {
  "${WP[@]}" eval-file dev/scripts/check-tags.php users-collation "$@" 2>/dev/null | grep -o 'collation=[a-z0-9_]*' | cut -d= -f2
}
was_users=$(users_collation)
[[ -n $was_users ]] || { echo "FAIL could not read the users table's collation"; exit 1; }
restore() {
  [[ $(users_collation) == "$was_users" ]] || users_collation "$was_users" >/dev/null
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
run trigger
run rest
for store in posts hpos-sync hpos; do
  case $store in
    posts) move no no >/dev/null ;;
    hpos-sync) move yes yes >/dev/null ;;
    hpos) move yes no >/dev/null ;;
  esac
  run orders "$store"
  run actions "$store"
  run filters "$store"
done

case $was_users in
  *unicode_520_ci) other=${was_users%_520_ci}_ci ;;
  *unicode_ci) other=${was_users%_ci}_520_ci ;;
  *) other=utf8mb4_unicode_ci ;;
esac
if [[ $(users_collation "$other") == "$other" ]]; then
  run customers "users-$other"
else
  echo "FAIL could not convert the users table to $other"
  fails=$((fails + 1))
fi
users_collation "$was_users" >/dev/null
[[ $(users_collation) == "$was_users" ]] && echo "PASS users table back to $was_users" || { echo "FAIL users table not restored to $was_users"; fails=$((fails + 1)); }

[[ $bench == yes ]] && run bench
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
