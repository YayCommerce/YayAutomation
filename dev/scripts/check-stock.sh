#!/bin/bash
# Check the stock triggers (wp-cli) on real products and orders, on both order stores; on wp-env also 1,001 crossings in one process. Removes its rows.
#   ./run.sh check-stock [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

"${WP[@]}" eval-file dev/scripts/check-stock.php main || exit 1
echo '--- posts store'
"${WP[@]}" --require=dev/scripts/check-catalog-posts.php eval-file dev/scripts/check-stock.php main || exit 1
if [[ $1 == --wp-env* ]]; then
  echo '--- ceiling'
  "${WP[@]}" eval-file dev/scripts/check-stock.php ceiling
else
  echo 'SKIP ceiling: 1,001 products, wp-env only'
fi
