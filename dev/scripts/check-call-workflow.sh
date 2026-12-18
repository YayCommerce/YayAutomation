#!/bin/bash
# Check Call workflow on a real site: typed inputs reach the called run, a replayed Call starts one child, 150 calls from one run don't pause the target, depth 5, off / deleted / missing-input refusals, the email index, and the grouped run count.
# Uses temporary workflows and runs and removes them. Not for staging.
#   ./run.sh check-call-workflow --wp-env
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

out=$("${WP[@]}" eval-file dev/scripts/check-call-workflow.php 2>&1)
echo "$out" | grep -E '^(PASS|FAIL|INFO) '
grep -q '^PASS ' <<<"$out" || { echo "FAIL no result"; echo "$out" | tail -8; exit 1; }
fails=$(grep -c '^FAIL ' <<<"$out")
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
