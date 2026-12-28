#!/bin/bash
# Deletes what the due-date browser steps made: workflows on the example's due-date triggers (Reward expires, Customer birthday,
# Membership anniversary) with their runs, the coupons those runs made, the example's rewards and customer dates, every due-date
# claim, the sweep's day markers and the lists' diagnostics. Development sites only.
#   ./run.sh due-reset [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1
"${WP[@]}" eval-file dev/scripts/due-reset.php
