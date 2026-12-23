#!/usr/bin/env bash
# Stdlib microbenchmarks, native against php: name<TAB>php_ns<TAB>native_ns<TAB>native/php
#   bash bench/stdlib/run.sh [-k name,name] [-o file.tsv]     MC=<compiler> overrides bin/manticore
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
[[ $mc == /* ]] || mc=$PWD/$mc
k= o=/dev/null
while getopts k:o: opt; do
  case $opt in k) k=$OPTARG ;; o) o=$OPTARG ;; *) exit 2 ;; esac
done
[[ $o == /* ]] || o=$PWD/$o
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
cd "$tmp" || exit 1
php "$root/bench/stdlib/gen.php" "$k" > bench.php || exit
names=$(php "$root/bench/stdlib/gen.php" --list "$k") || exit
"$mc" compile --backend=native --no-analyze --quiet bench.php -o bench >&2 || { echo "compile failed" >&2; exit 1; }
: > "$o"
val() { awk -F'\t' -v n="$1" '$1 == n { print $2 }'; }
for n in $names; do
  p=$(BENCH_CASE=$n php -d xdebug.mode=off -d memory_limit=1G -d display_errors=stderr -d error_reporting=24575 bench.php | val "$n")
  if BENCH_CASE=$n php "$root/tools/native_watchdog.php" ./bench out err; then
    nat=$(val "$n" < out)
  else
    nat=
  fi
  if [[ -z $nat ]]; then
    printf '%s\tCRASH\n' "$n"
  else
    awk -v n="$n" -v p="${p:-0}" -v v="$nat" 'BEGIN { printf "%s\t%s\t%s\t%s\n", n, p, v, (p > 0 ? sprintf("%.2f", v / p) : "-") }'
  fi | tee -a "$o"
done
