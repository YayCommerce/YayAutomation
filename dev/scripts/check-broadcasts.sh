#!/bin/bash
# Broadcasts on a real site: the hidden workflow out of the workflow list and REST, audience with an unsubscribe, schedule and unschedule,
# the lock once sending starts, a run with a sent, a failed and a skipped email, the report, copy, and delete with its workflow and runs.
# No mail leaves the site. Removes its orders, segment, broadcasts and runs. Not for staging.
#   ./run.sh check-broadcasts [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

out=$("${WP[@]}" eval-file dev/scripts/check-broadcasts.php 2>&1)
echo "$out" | grep -E '^(PASS|FAIL) '
fails=$(grep -c '^FAIL ' <<<"$out")
grep -q '^PASS ' <<<"$out" || { echo "FAIL no result:"; echo "$out" | tail -8; fails=$((fails + 1)); }
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
