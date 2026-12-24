#!/bin/bash
# Time segment reads on a big store, HPOS and posts order storage (count, preview, broadcast audience, one customer's segments; EXPLAIN). wp-env only; removes its rows.
#   ./run.sh bench-segments --wp-env [orders]   (default 50000)
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
[[ $1 == --wp-env ]] || { echo "Refused: bench-segments seeds tens of thousands of orders, so it runs on --wp-env only."; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1
orders=${2:-50000}

# Reads go to the posts tables for one process only: the site's own setting is never changed.
posts_hook=dev/.bench-segments-posts.php
cat > "$posts_hook" <<'PHP'
<?php
WP_CLI::add_wp_hook( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => 'no' );
PHP
cleanup() {
  "${WP[@]}" eval-file dev/scripts/bench-segments.php clean
  rm -f "$posts_hook"
}
trap cleanup EXIT

"${WP[@]}" eval-file dev/scripts/bench-segments.php seed "$orders" || exit 1
"${WP[@]}" eval-file dev/scripts/bench-segments.php run
"${WP[@]}" --require="$posts_hook" eval-file dev/scripts/bench-segments.php run
