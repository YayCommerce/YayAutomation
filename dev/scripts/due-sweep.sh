#!/bin/bash
# The due-date sweep as if today were the day, at 08:00 store time: every chain to its end, then the runs it started, unless
# --queue-only (they stay queued with no Action Scheduler job). Prints each run and its status. Development sites only.
# It marks the day swept, and the marker only moves forward: until due-reset, the site's real sweep sees every day up to it as
# done and never catches one up.
#   ./run.sh due-sweep [--wp-env|--wp-env-min] <Y-m-d> [--queue-only]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
target=
[[ $1 == --* && $1 != --queue-only ]] && { target=$1; shift; }
. dev/scripts/lib/wp-target.sh "$target" check || exit 1
[[ -n $1 ]] || { echo "Usage: ./run.sh due-sweep [--wp-env] <Y-m-d> [--queue-only]"; exit 1; }
# wp-cli takes --flags as its own: the PHP side gets the word.
"${WP[@]}" eval-file dev/scripts/due-sweep.php "${@/#--queue-only/queue-only}"
