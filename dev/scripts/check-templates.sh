#!/bin/bash
# Check template ids on a real site: create, every PUT and action keeps the id, Activate's similar list, and an acme template
# with acme-rewards off (its state restored on exit). Uses temporary workflows and removes them. Not for staging.
#   ./run.sh check-templates --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

"${WP[@]}" plugin is-installed acme-rewards >/dev/null 2>&1 || { echo "FAIL acme-rewards (dev/example-extension) isn't installed on this site"; exit 1; }
was_acme=active
"${WP[@]}" plugin is-active acme-rewards >/dev/null 2>&1 || was_acme=inactive
"${WP[@]}" plugin activate acme-rewards >/dev/null 2>&1
restore() {
  "${WP[@]}" plugin activate acme-rewards >/dev/null 2>&1
  "${WP[@]}" eval-file dev/scripts/check-templates.php cleanup 2>&1 | grep -E '^(PASS|FAIL) ' | grep -v '^PASS done'
  [[ $was_acme == active ]] || "${WP[@]}" plugin deactivate acme-rewards >/dev/null 2>&1
}
trap restore EXIT

fails=0
run() {
  local out
  out=$("${WP[@]}" eval-file dev/scripts/check-templates.php "$@" 2>&1)
  echo "$out" | grep -E '^(PASS|FAIL|INFO|---) ' | grep -v '^PASS done'
  fails=$((fails + $(grep -c '^FAIL ' <<<"$out")))
  grep -q '^PASS done' <<<"$out" || { echo "FAIL $*: no result"; echo "$out" | tail -8; fails=$((fails + 1)); }
  last=$out
}
run main
acme=$(sed -n 's/^INFO acme=//p' <<<"$last")
"${WP[@]}" plugin deactivate acme-rewards >/dev/null
run acme-off "${acme:-0}"

[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
