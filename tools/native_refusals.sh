#!/usr/bin/env bash
# Tally why tests/aot cases do not compile with --backend=native (the M-roadmap driver, gaps.md §9).
#   bash tools/native_refusals.sh [-k substr]... [-n max] [--run] [-v]
# Each -k adds a filter (OR). Key = the backend's refusal with the function name dropped; a front-end
# failure is "front-end"; a compile that succeeds is "compiled" (with --run: "pass" / "wrong" vs expected/).
# -v prints case → key lines too.
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
mc=${MC:-$root/bin/manticore}
filters=(); max=0; run=0; verbose=0
while [ $# -gt 0 ]; do
  case $1 in -k) filters+=("$2"); shift ;; -n) max=$2; shift ;; --run) run=1 ;; -v) verbose=1 ;; esac; shift
done
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
n=0
for src in "$root"/tests/aot/cases/*.php; do
  name=$(basename "$src" .php)
  if [ ${#filters[@]} -gt 0 ]; then
    hit=0; for f in "${filters[@]}"; do [[ $name == *$f* ]] && hit=1; done
    [ $hit = 0 ] && continue
  fi
  [ "$max" -gt 0 ] && [ $n -ge "$max" ] && break
  n=$((n+1))
  if timeout 60 "$mc" compile --backend=native --quiet --no-analyze "$src" -o "$tmp/bin" > /dev/null 2> "$tmp/err"; then
    key=compiled
    if [ $run = 1 ]; then
      (cd "$(dirname "$src")" && timeout 10 "$tmp/bin" > "$tmp/out" 2> /dev/null)
      # tests/aot/run.sh trims exactly one trailing newline on both sides before comparing
      if [ "$(cat "$tmp/out"; echo x)" = "$(cat "$root/tests/aot/expected/$name.out"; echo x)" ] \
        || [ "$(cat "$tmp/out")" = "$(cat "$root/tests/aot/expected/$name.out")" ]; then key=pass; else key=wrong; fi
    fi
  else
    msg=$(/usr/bin/grep -m1 'native backend:' "$tmp/err" | sed -E 's/.*native backend: //; s/^native: [^:]*: //')
    if [ -z "$msg" ]; then key=front-end; else key=$msg; fi
  fi
  rm -f "$tmp/bin"
  echo "$key" >> "$tmp/keys"
  [ $verbose = 1 ] && echo "$name: $key"
done
echo "cases: $n"
[ -f "$tmp/keys" ] && sort "$tmp/keys" | uniq -c | sort -rn | head -${TOP:-40}
