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
  [[ -n $jars ]] && rm -rf "$jars"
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
  local url code body nonce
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
  # The done state's Subscribe again: its own nonce, and it lifts the unsubscribe.
  body=$(curl -s "$url")
  nonce=$(grep -oE 'name="_wpnonce" value="[^"]*"' <<<"$body" | sed -E 's/.*value="([^"]*)"/\1/')
  grep -q 'Subscribe again' <<<"$body" && pass "the done page offers Subscribe again" || fail "the done page has no Subscribe again"
  body=$(curl -s -o - -w '\n%{http_code}' -X POST --data-urlencode "_wpnonce=$nonce" -d 'yaymatik_subscribe=1' "$url")
  [[ $(tail -1 <<<"$body") == 200 ]] && grep -q 'You’re subscribed again' <<<"$body" && pass "Subscribe again: You’re subscribed again" || fail "Subscribe again: $(tail -1 <<<"$body")"
  run page-check subscribed
  run cleanup
}

home=$("${WP[@]}" option get home 2>/dev/null | tail -1 | tr -d '\r')
jars=$(mktemp -d -t check-consent.XXXXXX)
pass() { echo "PASS $*"; }
fail() { echo "FAIL $*"; fails=$((fails + 1)); }
info() { sed -n "s/^INFO $1=//p" <<<"$last_out"; }
jget() { php -r '$v = json_decode( stream_get_contents( STDIN ), true ); foreach ( array_slice( $argv, 1 ) as $k ) { $v = is_array( $v ) ? ( $v[ $k ] ?? null ) : null; } echo is_bool( $v ) ? var_export( $v, true ) : ( is_array( $v ) ? json_encode( $v ) : (string) $v );' "$@"; }
# The Store API's nonce for this cookie jar's session.
store_nonce() { curl -s -D - -o /dev/null -b "$1" -c "$1" "$home/?rest_route=/wc/store/v1/cart" | tr -d '\r' | sed -n 's/^[Nn]once: //p'; }
store_add() { curl -s -o /dev/null -b "$1" -c "$1" -H "Nonce: $2" -H 'Content-Type: application/json' -d "{\"id\":$product,\"quantity\":1}" "$home/?rest_route=/wc/store/v1/cart/add-item"; }
# A Store API checkout, as the Checkout block posts it. $1 jar, $2 billing email, $3 ticked (true / false), $4 any = open an account. Sets order_id.
block_checkout() {
  local nonce address account=''
  nonce=$(store_nonce "$1")
  store_add "$1" "$nonce"
  address="{\"first_name\":\"Check\",\"last_name\":\"Consent\",\"address_1\":\"1 Main St\",\"city\":\"Austin\",\"state\":\"TX\",\"postcode\":\"78701\",\"country\":\"US\",\"email\":\"$2\",\"phone\":\"5550100\"}"
  [[ -n ${4:-} ]] && account=',"create_account":true,"customer_password":"Check-consent-9!"'
  curl -s -b "$1" -c "$1" -H "Nonce: $nonce" -H 'Content-Type: application/json' \
    -d "{\"billing_address\":$address,\"shipping_address\":$address,\"payment_method\":\"cod\",\"additional_fields\":{\"yaymatik/marketing-opt-in\":$3}$account}" \
    "$home/?rest_route=/wc/store/v1/checkout" | jget order_id >"$jars/order"
  order_id=$(cat "$jars/order")
}
# The classic checkout form posted to wc-ajax=checkout. $1 jar, $2 billing email, $3 ticked (1 / empty), $4 any = open an account. Sets order_id.
classic_checkout() {
  local page nonce tick=()
  curl -s -o /dev/null -b "$1" -c "$1" "$home/?add-to-cart=$product"
  page=$(curl -s -b "$1" -c "$1" "$classic")
  # Before the payment box: WooCommerce redraws that part on every checkout update, which would untick the box.
  grep -q 'name="yaymatik_marketing_opt_in"' <<<"${page%%id=\"payment\"*}" && pass "[$store] classic: the checkout shows the checkbox, outside the redrawn order review ($2)" || fail "[$store] classic: no checkbox before the payment box ($2)"
  nonce=$(grep -oE 'name="woocommerce-process-checkout-nonce" value="[^"]*"' <<<"$page" | sed -E 's/.*value="([^"]*)"/\1/')
  [[ -n $3 ]] && tick=(-d 'yaymatik_marketing_opt_in=1')
  [[ -n ${4:-} ]] && tick+=(-d 'createaccount=1' -d 'account_password=Check-consent-9!')
  curl -s -b "$1" -c "$1" --data-urlencode "billing_email=$2" -d 'billing_first_name=Check&billing_last_name=Consent&billing_country=US&billing_address_1=1+Main+St&billing_city=Austin&billing_state=TX&billing_postcode=78701&billing_phone=5550100&payment_method=cod' \
    "${tick[@]}" --data-urlencode "woocommerce-process-checkout-nonce=$nonce" "$home/?wc-ajax=checkout" | jget redirect | grep -oE 'order-received(/|=)[0-9]+' | grep -oE '[0-9]+$' >"$jars/order"
  order_id=$(cat "$jars/order")
}
login() { # $1 jar, $2 login, $3 password
  curl -s -o /dev/null -c "$1" "$home/wp-login.php"
  curl -s -o /dev/null -b "$1" -c "$1" --data-urlencode "log=$2" --data-urlencode "pwd=$3" -d 'wp-submit=Log+In&testcookie=1' "$home/wp-login.php"
}
# Checkouts on both forms, guest and account, ticked and not, tracking on and off; then the order screen and the store.
optin() {
  local store=$1 j=$jars/$1 id ids=() edit html nonce
  mkdir -p "$j"
  run optin-prepare "$store"
  product=$(info product) classic=$(info classic)
  [[ -n $product && -n $classic ]] || return
  for who in optin-block:true nooptin-block:false optout:true; do
    block_checkout "$j/${who%%:*}" "${who%%:*}@check-consent.test" "${who##*:}"
    id=$order_id
    [[ -n $id ]] && pass "[$store] block: ${who%%:*} placed order $id" || fail "[$store] block: ${who%%:*} placed no order"
    ids+=("$id")
  done
  login "$j/acct" "$(info login)" "$(info password)"
  block_checkout "$j/acct" optacct@check-consent.test true
  id=$order_id
  [[ -n $id ]] && pass "[$store] block: the account placed order $id" || fail "[$store] block: the account placed no order"
  # The account's next checkout: a fresh draft order, so the box isn't ticked again.
  nonce=$(store_nonce "$j/acct")
  store_add "$j/acct" "$nonce"
  [[ $(curl -s -b "$j/acct" -c "$j/acct" -H "Nonce: $nonce" "$home/?rest_route=/wc/store/v1/checkout" | jget additional_fields yaymatik/marketing-opt-in) != true ]] \
    && pass "[$store] block: the account's next checkout isn't ticked" || fail "[$store] block: the account's next checkout comes ticked"
  # Someone opens an account at checkout with an unsubscribed person's address and ticks: an unproven address never lifts.
  block_checkout "$j/optnew-block" optnew-block@check-consent.test true new
  [[ -n $order_id ]] && pass "[$store] block: a new account placed order $order_id" || fail "[$store] block: the new account placed no order"
  classic_checkout "$j/optnew-classic" optnew-classic@check-consent.test 1 new
  [[ -n $order_id ]] && pass "[$store] classic: a new account placed order $order_id" || fail "[$store] classic: the new account placed no order"
  for who in optin-classic:1 nooptin-classic:; do
    classic_checkout "$j/${who%%:*}" "${who%%:*}@check-consent.test" "${who##*:}"
    id=$order_id
    [[ -n $id ]] && pass "[$store] classic: ${who%%:*} placed order $id" || fail "[$store] classic: ${who%%:*} placed no order"
  done
  run optin-tracking off
  block_checkout "$j/off" optin-off@check-consent.test true
  id=$order_id
  [[ -n $id ]] && pass "[$store] block, tracking off: order $id" || fail "[$store] block, tracking off: no order"
  classic_checkout "$j/coff" optin-classic-off@check-consent.test 1
  id=$order_id
  [[ -n $id ]] && pass "[$store] classic, tracking off: order $id" || fail "[$store] classic, tracking off: no order"
  run optin-tracking on
  # The order screen as an admin sees it: the line, read-only.
  login "$j/admin" admin password
  for pair in "${ids[0]}:Marketing emails: opted in at checkout" "${ids[1]}:Marketing emails: not ticked at checkout"; do
    id=${pair%%:*}
    [[ $store == hpos ]] && edit="$home/wp-admin/admin.php?page=wc-orders&action=edit&id=$id" || edit="$home/wp-admin/post.php?post=$id&action=edit"
    html=$(curl -s -b "$j/admin" -c "$j/admin" "$edit")
    grep -q "${pair#*:}" <<<"$html" && pass "[$store] order screen $id reads “${pair#*:}”" || fail "[$store] order screen $id lacks “${pair#*:}”"
    grep -q 'name="_wc_other/yaymatik/marketing-opt-in"' <<<"$html" && fail "[$store] order screen $id has an editable opt-in input" || pass "[$store] order screen $id has no editable opt-in input"
  done
  run optin-check "$store"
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
  optin "$store"
  run optin-cart "$store"
  run privacy "$store"
  run privacy-keys "$store"
  run privacy-text "$store"
  run privacy-loop "$store"
  run privacy-call "$store"
done

[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
