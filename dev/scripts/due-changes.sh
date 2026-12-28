#!/bin/bash
# Runs the pending due-date change jobs (yaymatik_due_change, queued by the yaymatik_due_changed hook) as if today were the day,
# at 08:00 store time, then prints what each waiting run of their items did. Development sites only.
#   ./run.sh due-changes [--wp-env|--wp-env-min] <Y-m-d>
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
target=
[[ $1 == --* ]] && { target=$1; shift; }
. dev/scripts/lib/wp-target.sh "$target" check || exit 1
[[ -n $1 ]] || { echo "Usage: ./run.sh due-changes [--wp-env] <Y-m-d>"; exit 1; }
"${WP[@]}" eval-file dev/scripts/due-changes.php "$@"
