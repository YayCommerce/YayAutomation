#!/bin/bash
# Due-date triggers at scale on a real site: a before-3 workflow on the example's "Reward expires", 20,000 rewards over 30 days,
# the sweep of a fake today (one run per reward due, claims with expiry, page time under 1 s), a second sweep starting none
# (a hidden broadcast-style workflow on the same trigger included),
# EXPLAIN on both expires_on keys and the run-link lookups, then reported changes (5,000 no run follows: no job; a storm of 200 for
# one: one job, one move), a sweep page's one link lookup, a held run an Update cancels keeping its claim, and a Worker claim and
# a second move both waiting on a run row a move holds (two wp-cli processes). Then yearly: 20,000 users with a birthday over 30
# month-days on "Customer birthday", one run per birthday due, claims to 2 January two years on, none on a second sweep, one per
# birthday again next year, EXPLAIN on KEY md, and three follow-ups (an edit after the run, a 60-day move inside the year, last
# year's waiting run). Needs dev/example-extension as acme-rewards.
# Removes what it made, also after a failure.
#   ./run.sh check-due-dates [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

"${WP[@]}" plugin activate acme-rewards >/dev/null || { echo "FAIL acme-rewards (dev/example-extension) isn't installed on this site"; exit 1; }
trap '"${WP[@]}" eval-file dev/scripts/check-due-dates.php cleanup 2>&1 | grep -v "^ℹ\|^✔"' EXIT

out=$("${WP[@]}" eval-file dev/scripts/check-due-dates.php run 2>&1)
echo "$out" | grep -E '^(PASS|FAIL) '
fails=$(grep -c '^FAIL ' <<<"$out")
grep -q '^PASS ' <<<"$out" || { echo "FAIL no result:"; echo "$out" | tail -8; fails=$((fails + 1)); }
[[ $fails -eq 0 ]] || { echo "$fails check(s) failed."; exit 1; }
echo "All checks passed."
