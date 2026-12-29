#!/bin/bash
# Run every PASS/FAIL check on one site, keep going on a failure, print one PASS / FAIL / SKIP table; exits 1 on any FAIL. Target: local site, --wp-env or --wp-env-min.
#   ./run.sh check-all [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

# check-orders and check-status-flow print JSON to diff before / after a change, so they are not here.
# extension, due-dates and templates need dev/example-extension as a plugin (mapped by .wp-env.json).
# plugin-lifecycle uninstalls the plugin and reseeds the site, so it runs last and on wp-env only.
checks=(storage runs late-module carts privacy-index lifecycle winback catalog stock stop settings login extension due-dates ecosystem edition query loop interval retries run-limit call-workflow manual-runs broadcasts tags consent templates plugin-lifecycle)
wp_env_only=(extension due-dates query loop retries run-limit call-workflow manual-runs broadcasts tags consent templates plugin-lifecycle)
# check-edition refuses the minimum site: --wp-env only.
latest_only=(edition)
logs=$(mktemp -d -t yaymatik-check-all.XXXXXX) || exit 1
results=()
failed=0
# PHPUnit as YayMatik Pro and as the free YayMatik (no includes/Pro).
for edition in pro lite; do
  echo "=== phpunit $edition"
  if pnpm "test:php$([[ $edition == lite ]] && echo :lite)" > "$logs/phpunit-$edition.log" 2>&1; then
    results+=("PASS phpunit $edition")
  else
    results+=("FAIL phpunit $edition")
    failed=1
    tail -20 "$logs/phpunit-$edition.log"
  fi
done
for name in "${checks[@]}"; do
  if [[ $1 != --wp-env* && " ${wp_env_only[*]} " == *" $name "* ]]; then
    results+=("SKIP check-$name (wp-env only)")
    continue
  fi
  if [[ $1 != --wp-env && " ${latest_only[*]} " == *" $name "* ]]; then
    results+=("SKIP check-$name (--wp-env only)")
    continue
  fi
  echo "=== check-$name"
  if dev/scripts/check-"$name".sh "$1" > "$logs/$name.log" 2>&1; then
    results+=("PASS check-$name")
  else
    results+=("FAIL check-$name")
    failed=1
    tail -20 "$logs/$name.log"
  fi
done

echo
printf '%s\n' "${results[@]}"
echo "Logs: $logs"
exit $failed
