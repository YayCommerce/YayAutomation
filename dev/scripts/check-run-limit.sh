#!/bin/bash
# Run limit on a real site: real orders over the limit, the refusal counter, PATCH through REST (shape, validation, merge, no draft or version), the sliding windows, EXPLAIN on the runs index, an Interval tick over the limit. Removes its workflows, orders and runs.
# Not for staging.
#   ./run.sh check-run-limit [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

out=$("${WP[@]}" eval-file dev/scripts/check-run-limit.php 2>&1)
echo "$out" | grep -E '^(PASS|FAIL) '
fails=$(grep -c '^FAIL ' <<<"$out")
grep -q '^PASS ' <<<"$out" || { echo "FAIL no result:"; echo "$out" | tail -8; fails=$((fails + 1)); }
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
