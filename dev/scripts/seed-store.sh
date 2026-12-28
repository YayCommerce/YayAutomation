#!/bin/bash
# A demo coffee and tea shop that looks like a real store: products, customers, a year of orders, reviews. `clean` removes it. Target: local site, --wp-env or --staging.
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
target=$1
mode=seed
[[ $1 == clean ]] && { target=''; mode=clean; }
[[ $2 == clean ]] && mode=clean
. dev/scripts/lib/wp-target.sh "$target" || exit 1

# As an argument, not eval-file: dev/ isn't on staging.
"${WP[@]}" eval "\$yay_mode = '$mode'; $(sed 1d dev/scripts/seed-store.php)"
