#!/bin/bash
# Ends a queued or waiting run's wait now and runs it as if today were the day (default today); prints its status and reason.
# A run in any other status is left as it is. Development sites only.
#   ./run.sh wake-run [--wp-env|--wp-env-min] <run id> [<Y-m-d>]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
target=
[[ $1 == --* ]] && { target=$1; shift; }
. dev/scripts/lib/wp-target.sh "$target" check || exit 1
[[ -n $1 ]] || { echo "Usage: ./run.sh wake-run [--wp-env] <run id> [<Y-m-d>]"; exit 1; }
"${WP[@]}" eval-file dev/scripts/wake-run.php "$@"
