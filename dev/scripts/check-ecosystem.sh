#!/bin/bash
# Run `wp yaymatik extension check` and the email and value stacks' cells (docs/extensions-roadmap.md) on a real site, an installed product in place of its scaffold (wp-cli).
#   ./run.sh check-ecosystem [--wp-env|--wp-env-min]
# The scaffolds load in dev mode: on the local site wp-config.php needs YAYMATIK_IS_DEVELOPMENT. No email is sent.
cd "$(dirname "$0")/../.." || exit 1
[[ -f yaymatik.php ]] || { echo "Not the plugin root: $(pwd)"; exit 1; }
. dev/scripts/lib/wp-target.sh "$1" check || exit 1
# wp-env's wp-config has no YAYMATIK_IS_DEVELOPMENT: each wp-cli process defines it, so the scaffolds load there too.
[[ $1 == --wp-env* ]] && WP+=(--exec="define( 'YAYMATIK_IS_DEVELOPMENT', true );")

products=(yaymail yaymagic yaysmtp yaypricing yaywholesale yayloyalty)
value_products=(yaypricing yaywholesale yayloyalty)
# `wp plugin …` with every scaffold off: loading a product's build beside its scaffold is a fatal error.
plugin() {
  "${WP[@]}" --exec="define( 'YAYMATIK_DEV_ECOSYSTEM_OFF', '$(IFS=,; echo "${products[*]}")' );" plugin "$@"
}
# A product installed as a plugin replaces its scaffold, whose class names its build declares too.
# Its folder is <product> or <product>-pro: the active one, else the Pro one. folders[i] is installed[i]'s.
installed=()
folders=()
was_active=()
for p in "${products[@]}"; do
  folder=
  active=
  for f in "$p-pro" "$p"; do
    plugin is-installed "$f" 2>/dev/null || continue
    if plugin is-active "$f" 2>/dev/null; then
      [[ -n $active ]] && { echo "$p and $p-pro are both active: deactivate one."; exit 1; }
      active=$f
    fi
    folder=${folder:-$f}
  done
  [[ -n $folder ]] || continue
  installed+=("$p")
  folders+=("${active:-$folder}")
  [[ -n $active ]] && was_active+=("$p")
done
# An installed product's plugin folder; fails for a scaffold.
folder_of() {
  local i
  for i in "${!installed[@]}"; do
    [[ ${installed[$i]} == "$1" ]] && { echo "${folders[$i]}"; return; }
  done
  return 1
}
# The installed products as they were, also after a failed cell.
restore_products=("${installed[@]}")
restore_folders=("${folders[@]}")
restore() {
  local i
  for i in "${!restore_products[@]}"; do
    if [[ " ${was_active[*]} " == *" ${restore_products[$i]} "* ]]; then plugin activate "${restore_folders[$i]}" >/dev/null; else plugin deactivate "${restore_folders[$i]}" >/dev/null; fi
  done
}
trap restore EXIT

# An installed product that registers no YayMatik module yet stays off for the whole check, and its scaffold
# stands in: on beside the scaffold, a real YayMail or YaySMTP would wrap or log each email a second time.
kept=()
kept_folders=()
with_module=()
with_folders=()
for i in "${!installed[@]}"; do
  p=${installed[$i]}
  plugin activate "${folders[$i]}" >/dev/null
  if "${WP[@]}" --exec="define( 'YAYMATIK_DEV_ECOSYSTEM_OFF', '$(IFS=,; echo "${products[*]}")' );" eval "exit( isset( YayMatik\\Workflow\\ModuleRegistry::modules()['$p'] ) ? 0 : 1 );" 2>/dev/null; then
    with_module+=("$p")
    with_folders+=("${folders[$i]}")
  else
    plugin deactivate "${folders[$i]}" >/dev/null
    kept+=("$p")
    kept_folders+=("${folders[$i]}")
  fi
done
installed=("${with_module[@]}")
folders=("${with_folders[@]}")

# Puts the site in a cell's state: the listed products on, the others off. Prints the --exec that leaves scaffolds out.
site() {
  local on=" $* " off=() p folder
  for p in "${products[@]}"; do
    if folder=$(folder_of "$p"); then
      off+=("$p")
      if [[ $on == *" $p "* ]]; then plugin activate "$folder" >/dev/null; else plugin deactivate "$folder" >/dev/null; fi
    elif [[ $on != *" $p "* ]]; then
      off+=("$p")
    fi
  done
  local IFS=,
  echo "define( 'YAYMATIK_DEV_ECOSYSTEM_OFF', '${off[*]}' );"
}
phase() {
  local exec=$1
  shift
  "${WP[@]}" --exec="$exec" eval-file dev/scripts/check-ecosystem.php "$@"
}

results=()
step() {
  local label=$1
  shift
  if "$@"; then results+=("PASS $label"); else results+=("FAIL $label"); fi
}

step "extension check" "${WP[@]}" --exec="$(site "${products[@]}")" yaymatik extension check
step "setup" phase "$(site "${products[@]}")" setup
for source in core yaymail yaymagic; do
  others=()
  for p in yaymail yaymagic; do [[ $p != "$source" ]] && others+=("$p"); done
  for smtp in on off; do
    for other in on off; do
      removed_cases=(no)
      [[ $source != core ]] && removed_cases+=(yes)
      for removed in "${removed_cases[@]}"; do
        on=()
        [[ $source != core && $removed == no ]] && on+=("$source")
        [[ $other == on ]] && on+=("${others[@]}")
        [[ $smtp == on ]] && on+=(yaysmtp)
        label="$source, smtp $smtp, $(IFS=+; echo "${others[*]}") $other$([[ $removed == yes ]] && echo ', removed')"
        step "$label" phase "$(site "${on[@]}")" cell "$source" "$(IFS=,; echo "${on[*]}")"
      done
    done
  done
done
step "cleanup" phase "$(site "${products[@]}")" cleanup
step "yaysmtp bounce → tag (template 8)" phase "$(site yaysmtp)" bounce

step "value setup" phase "$(site "${products[@]}")" value-setup
for scenario in once retried replayed "two workflows"; do
  for mask in 7 6 5 4 3 2 1 0; do
    on=()
    mix=()
    for i in 0 1 2; do
      p=${value_products[$i]}
      if (( mask & (1 << i) )); then on+=("$p"); mix+=("$p on"); else mix+=("$p removed"); fi
    done
    label="$scenario: $(IFS=,; echo "${mix[*]}" | sed 's/,/, /g')"
    step "$label" phase "$(site "${on[@]}")" value-cell "$scenario" "$(IFS=,; echo "${on[*]}")"
  done
done
step "value cleanup" phase "$(site "${products[@]}")" value-cleanup

echo
printf '%s\n' "${results[@]}"
for p in "${products[@]}"; do
  if folder=$(folder_of "$p"); then
    echo "$p: installed ($folder)"
    continue
  fi
  note=
  for i in "${!kept[@]}"; do
    [[ ${kept[$i]} == "$p" ]] && note=" (${kept_folders[$i]} installed, no YayMatik extension; kept off)"
  done
  echo "$p: scaffold$note"
done
[[ " ${results[*]} " != *" FAIL "* ]]
