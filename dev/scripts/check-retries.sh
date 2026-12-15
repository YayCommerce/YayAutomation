#!/bin/bash
# Retries on the real Action Scheduler: a failing Send email waits for a backoff job, the job runs, the same row tries again; the last failure fails the run.
# Needs the dev mail log (yay-mail-log mu-plugin, wp-env). Uses temporary orders, workflows and runs and removes them. Not for staging.
#   ./run.sh check-retries --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

out=$("${WP[@]}" eval-file dev/scripts/check-retries.php 2>&1)
echo "$out" | grep -E '^(PASS|FAIL) '
fails=$(grep -c '^FAIL ' <<<"$out")
grep -q '^PASS ' <<<"$out" || { echo "FAIL no result:"; echo "$out" | tail -8; fails=$((fails + 1)); }
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
