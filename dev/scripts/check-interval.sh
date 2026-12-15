#!/bin/bash
# Check the Interval trigger on the real Action Scheduler: one pending tick action after Activate, none after Deactivate and Delete, one again after Reactivate and after a plugin deactivate / activate. Removes its workflow, also after a crash.
#   ./run.sh check-interval [--wp-env|--wp-env-min]
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1

phase() { "${WP[@]}" eval-file dev/scripts/check-interval.php "$@" 2>&1; }
fails=0
# A phase that printed no PASS / FAIL line crashed.
report() {
  if grep -qE '^(PASS|FAIL) ' <<<"$1"; then
    grep -E '^(PASS|FAIL) ' <<<"$1"
    fails=$((fails + $(grep -c '^FAIL ' <<<"$1")))
  else
    echo "FAIL a phase printed no result:"; echo "$1"; fails=$((fails + 1))
  fi
}
cleanup() {
  "${WP[@]}" plugin activate "$PLUGIN_FOLDER" >/dev/null 2>&1
  phase cleanup >/dev/null
}
trap cleanup EXIT

out=$(phase setup)
flow=$(sed -n 's/^FLOW //p' <<<"$out")
[[ -n $flow ]] || { echo "$out"; echo "Setup failed."; exit 1; }

echo '--- activate, deactivate, reactivate'
report "$(phase pending "$flow" 1)"
report "$(phase deactivate "$flow")"
report "$(phase pending "$flow" 0)"
report "$(phase activate "$flow")"
report "$(phase pending "$flow" 1)"
report "$(phase activate "$flow")"
report "$(phase pending "$flow" 1)"

echo '--- a tick on the real Action Scheduler'
report "$(phase backdate "$flow")"
action=$(phase action "$flow" | sed -n 's/^ACTION //p' | tr -d '\r')
"${WP[@]}" action-scheduler action run "$action" >/dev/null 2>&1
report "$(phase runs "$flow" 1)"
report "$(phase pending "$flow" 1)"
report "$(phase twice "$flow")"

echo '--- the lock, a busy workflow, the indexes'
report "$(phase lock "$flow")"
report "$(phase busy "$flow")"
report "$(phase explain "$flow")"

echo '--- the Daily order digest template'
report "$(phase digest)"

echo '--- plugin deactivate and activate'
"${WP[@]}" plugin deactivate "$PLUGIN_FOLDER" >/dev/null 2>&1
# The plugin's classes are gone: ask Action Scheduler directly.
left=$("${WP[@]}" eval "echo 'LEFT ', count( as_get_scheduled_actions( [ 'hook' => 'yaymatik_interval_tick', 'status' => 'pending', 'per_page' => -1 ], 'ids' ) ), PHP_EOL;" 2>&1 | sed -n 's/^LEFT //p' | tr -d '\r')
if [[ $left == 0 ]]; then echo 'PASS plugin deactivate leaves no tick action'; else echo "FAIL plugin deactivate left $left tick action(s)"; fails=$((fails + 1)); fi
"${WP[@]}" plugin activate "$PLUGIN_FOLDER" >/dev/null 2>&1
# The next request repairs the action in Cleanup::ensure().
phase pending "$flow" 1 >/dev/null
report "$(phase pending "$flow" 1)"

echo '--- delete'
report "$(phase delete "$flow")"
report "$(phase pending "$flow" 0)"

echo "$([[ $fails == 0 ]] && echo 'All passed' || echo "$fails check(s) failed")"
exit $((fails > 0))
