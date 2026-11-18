#!/usr/bin/env bash
# Native backend bench: best-of-N wall time, binary size, output checked against php.
#   bash tests/native/bench/run.sh [-n 5] [--o2 <llvm compiler>] [--arch x86_64] [-k substr]
# MC = native compiler (default bin/manticore). With --o2, each case is also built with `<compiler> compile -O2`.
# --arch x86_64: the native x86_64 backend (on an arm64 Mac it runs under Rosetta 2: not native x86 numbers).
set -u
here=$(cd "$(dirname "$0")" && pwd); root=$(cd "$here/../../.." && pwd)
mc=${MC:-$root/bin/manticore}; n=5; o2=; filter=; arch=
while [ $# -gt 0 ]; do case $1 in -n) n=$2; shift ;; --o2) o2=$2; shift ;; --arch) arch="--arch $2"; shift ;; -k) filter=$2; shift ;; esac; shift; done
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
best() { local b=99 s; for _ in $(seq "$n"); do
  s=$( { /usr/bin/time -p "$1" > /dev/null; } 2>&1 | awk '/^real/{print $2}'); b=$(echo "$s $b" | awk '{print ($1<$2)?$1:$2}'); done; echo "$b"; }
printf '%-10s %8s %9s %8s %9s  %s\n' case native size -O2 size ok
for src in "$here"/*.php; do
  c=$(basename "$src" .php); [ -n "$filter" ] && [[ $c != *$filter* ]] && continue
  want=$(php -d xdebug.mode=off "$src")
  "$mc" compile --backend=native $arch --quiet "$src" -o "$tmp/$c" || { echo "$c: native compile failed"; continue; }
  ok=ok; [ "$("$tmp/$c")" = "$want" ] || ok=DIFF
  tn=$(best "$tmp/$c"); sn=$(stat -f %z "$tmp/$c" 2>/dev/null || stat -c %s "$tmp/$c")
  to=-; so=-
  if [ -n "$o2" ] && "$o2" compile -O2 --quiet "$src" -o "$tmp/$c.o2" > /dev/null 2>&1; then
    to=$(best "$tmp/$c.o2"); so=$(stat -f %z "$tmp/$c.o2" 2>/dev/null || stat -c %s "$tmp/$c.o2")
  fi
  printf '%-10s %8s %9s %8s %9s  %s\n' "$c" "$tn" "$sn" "$to" "$so" "$ok"
done
