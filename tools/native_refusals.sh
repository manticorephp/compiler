#!/usr/bin/env bash
# Tally why tests/aot cases do not compile with --backend=native (the M-roadmap driver, gaps.md §9).
#   bash tools/native_refusals.sh [-k substr]... [-n max] [-P jobs] [--run] [-v] [--keep DIR]
# Each -k adds a filter (OR). Key = the backend's refusal with the function name dropped; a front-end
# failure is "front-end"; a compile that succeeds is "compiled" (with --run: "pass" / "wrong" vs expected/,
# compared the way tests/aot/run.sh does: per-OS expected file, `.sed` sidecar, a non-zero exit is wrong,
# a case without an expected file is "skip"). `@allow-undefined-traps` cases get the flag, as in run.sh.
# -P runs that many cases at once (default: all cores). -v prints case → key lines too.
# --keep DIR keeps, per wrong case, <name>.out/.err/.rc, and per front-end failure <name>.fe (the compiler's stderr).
# Each binary runs under tools/native_watchdog.php (60 s, 2 GB RSS).
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
export NR_MC=${MC:-$root/bin/manticore} NR_ROOT=$root NR_RUN=0 NR_KEEP=
export NBE_CELL_VERIFY=${NBE_CELL_VERIFY:-1}
filters=(); max=0; verbose=0; par=$(sysctl -n hw.ncpu 2>/dev/null || nproc)
while [ $# -gt 0 ]; do
  case $1 in -k) filters+=("$2"); shift ;; -n) max=$2; shift ;; -P) par=$2; shift ;; --run) NR_RUN=1 ;; -v) verbose=1 ;;
    --keep) NR_KEEP=$2; mkdir -p "$2"; shift ;; esac; shift
done
export NR_OS=$(uname -s | tr '[:upper:]' '[:lower:]')
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
one() {
  local name=$1 src="$NR_ROOT/tests/aot/cases/$1.php" t key msg flags= exp
  t=$(mktemp -d)
  grep -q '@allow-undefined-traps' "$src" && flags=--allow-undefined-traps
  if timeout 120 "$NR_MC" compile --backend=native --quiet --no-analyze $flags "$src" -o "$t/bin" > /dev/null 2> "$t/err"; then
    key=compiled
    if [ "$NR_RUN" = 1 ]; then
      exp="$NR_ROOT/tests/aot/expected/$name.out"
      [ -f "$NR_ROOT/tests/aot/expected/$name.$NR_OS.out" ] && exp="$NR_ROOT/tests/aot/expected/$name.$NR_OS.out"
      if [ ! -f "$exp" ]; then key=skip; else
        (cd "$(dirname "$src")" && php -d xdebug.mode=off "$NR_ROOT/tools/native_watchdog.php" "$t/bin" "$t/out" "$t/rerr"; echo $? > "$t/rc")
        cp "$exp" "$t/exp"
        if [ -f "${src%.php}.sed" ]; then sed -f "${src%.php}.sed" "$t/exp" > "$t/e2"; mv "$t/e2" "$t/exp"; sed -f "${src%.php}.sed" "$t/out" > "$t/o2"; else cp "$t/out" "$t/o2"; fi
        # tests/aot/run.sh trims exactly one trailing newline on both sides before comparing
        if [ "$(cat "$t/rc")" = 0 ] && { [ "$(cat "$t/o2"; echo x)" = "$(cat "$t/exp"; echo x)" ] || [ "$(cat "$t/o2")" = "$(cat "$t/exp")" ]; }; then key=pass
        else
          key=wrong
          if [ -n "$NR_KEEP" ]; then head -c 20000 "$t/out" > "$NR_KEEP/$name.out"; head -c 4000 "$t/rerr" > "$NR_KEEP/$name.err"; cp "$t/rc" "$NR_KEEP/$name.rc"; fi
        fi
      fi
    fi
  else
    msg=$(/usr/bin/grep -m1 'native backend:' "$t/err" | sed -E 's/.*native backend: //; s/^native: [^:]*: //')
    if [ -z "$msg" ]; then key=front-end; [ -n "$NR_KEEP" ] && head -c 3000 "$t/err" > "$NR_KEEP/$name.fe"; else key=$msg; fi
  fi
  rm -rf "$t"
  printf '%s: %s\n' "$name" "$key"
}
export -f one
for src in "$root"/tests/aot/cases/*.php; do
  name=$(basename "$src" .php)
  if [ ${#filters[@]} -gt 0 ]; then
    hit=0; for f in "${filters[@]}"; do [[ $name == *$f* ]] && hit=1; done
    [ $hit = 0 ] && continue
  fi
  echo "$name"
done | { if [ "$max" -gt 0 ]; then head -n "$max"; else cat; fi; } > "$tmp/names"
xargs -P "$par" -I{} bash -c 'one "$1"' _ {} < "$tmp/names" | sort > "$tmp/lines"
[ $verbose = 1 ] && cat "$tmp/lines"
echo "cases: $(wc -l < "$tmp/names" | tr -d ' ')"
sed 's/^[^:]*: //' "$tmp/lines" | sort | uniq -c | sort -rn | head -"${TOP:-40}"
