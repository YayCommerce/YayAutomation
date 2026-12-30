#!/bin/bash
# Check Stop waiting runs (wp-cli) on real users, orders and run rows, on both order stores; on wp-env also the queries for a person with 200 orders. Removes its rows.
#   ./run.sh check-stop [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

"${WP[@]}" eval-file dev/scripts/check-stop.php main || exit 1
echo '--- posts store'
"${WP[@]}" --require=dev/scripts/check-catalog-posts.php eval-file dev/scripts/check-stop.php main || exit 1
if [[ $1 == --wp-env* ]]; then
  echo '--- measure, HPOS'
  "${WP[@]}" eval-file dev/scripts/check-stop.php measure || exit 1
  echo '--- measure, posts store'
  "${WP[@]}" --require=dev/scripts/check-catalog-posts.php eval-file dev/scripts/check-stop.php measure
else
  echo 'SKIP measure: 200 orders, wp-env only'
fi
