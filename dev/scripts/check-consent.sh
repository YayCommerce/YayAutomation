#!/bin/bash
# Check email consent on a real site: the DB 14 install from a 1.0-shaped table, the store's upserts, fail closed while another
# load installs (an order email waits and sends after; the unsubscribe page shows its error); Unsubscribe customer on an account
# and a guest; transactional-only workflows; on the posts store and on HPOS.
# Needs the dev mail log (wp-env). Uses temporary workflows, orders and consent rows and removes them. Not for staging.
#   ./run.sh check-consent --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

hpos_option=woocommerce_custom_orders_table_enabled
sync_option=woocommerce_custom_orders_table_data_sync_enabled
was_hpos=$("${WP[@]}" option get "$hpos_option" 2>/dev/null | tail -1)
was_sync=$("${WP[@]}" option get "$sync_option" 2>/dev/null | tail -1)
move() { "${WP[@]}" eval-file dev/scripts/check-query-store.php "$1" "$2" 2>&1 | tail -3; }
restore() {
  "${WP[@]}" eval-file dev/scripts/check-consent.php cleanup >/dev/null 2>&1
  move "${was_hpos:-no}" "${was_sync:-no}" >/dev/null
}
trap restore EXIT

fails=0
run() {
  local out
  out=$("${WP[@]}" eval-file dev/scripts/check-consent.php "$@" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL|INFO) ' | grep -v '^PASS done'
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS done' <<<"$out" || { echo "FAIL $*: no result"; echo "$out" | tail -8; fails=$((fails + 1)); }
  last_out=$out
}

# The unsubscribe page as a mail app's one-click posts it: while another load installs, then after.
page() {
  local url code body
  run page-prepare
  url=$(sed -n 's/^INFO url=//p' <<<"$last_out")
  [[ -n $url ]] || return
  run page-installing
  body=$(curl -s -o - -w '\n%{http_code}' -X POST --data 'List-Unsubscribe=One-Click' "$url")
  code=$(tail -1 <<<"$body")
  [[ $code == 500 ]] && grep -q 'We couldn’t unsubscribe you just now' <<<"$body" && echo "PASS the page POST while installing shows the error (500)" || { echo "FAIL the page POST while installing: $code"; fails=$((fails + 1)); }
  run page-check error
  run page-prepare
  url=$(sed -n 's/^INFO url=//p' <<<"$last_out")
  body=$(curl -s -o - -w '\n%{http_code}' -X POST --data 'List-Unsubscribe=One-Click' "$url")
  code=$(tail -1 <<<"$body")
  [[ $code == 200 ]] && grep -q 'You’re unsubscribed' <<<"$body" && echo "PASS the page POST after the install: You’re unsubscribed" || { echo "FAIL the page POST after the install: $code"; fails=$((fails + 1)); }
  run page-check done
}

run schema
run store
page
for store in posts hpos; do
  case $store in
    posts) move no no >/dev/null ;;
    hpos) move yes no >/dev/null ;;
  esac
  run install "$store"
  run action "$store"
  run transactional "$store"
done

[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
