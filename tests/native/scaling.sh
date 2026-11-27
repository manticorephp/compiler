#!/usr/bin/env bash
# Native compile scaling guard (gaps.md 7c b): compile a generated program of size N/2, N and 2N with
# `--backend=native --no-cache -j 1` and fail when the second doubling costs more than 2.6x the first, in work or in
# peak memory: growth = (cost(2N) - cost(N)) / (cost(N) - cost(N/2)), 2 for a linear compile, 4 for a quadratic one.
# Differences cancel the fixed part (stdlib index, prelude, link); each size is the best of two runs.
# Work is the compiler's instructions retired on macOS (`time -l`: the process and what it execs, not its children —
# hence -j 1, one process; nearly independent of host load, where CPU time read 2.4-2.6 on a loaded host), user + sys
# CPU time elsewhere; memory is the peak footprint on macOS (compressed pages count: RSS read 1.5-3.3 under memory
# pressure), peak RSS elsewhere.
#   [MC=compiler] [SCALE_N=240] bash tests/native/scaling.sh
#   SCALE_SELFTEST=1 bash tests/native/scaling.sh   # the guard itself: a fake compiler adding work quadratic in the
#                                                   # input's lines (burnt in-process, then exec) must FAIL
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
n=${SCALE_N:-240}
limit=260   # percent
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
if [ "${SCALE_SELFTEST:-}" = 1 ]; then
  # lines^2 / K empty loop trips before the real compile, then exec: work quadratic in the input on top of the real one
  cat > "$tmp/fake.sh" <<FAKE
#!/usr/bin/env bash
for a in "\$@"; do case \$a in *.php) l=\$(wc -l < "\$a") ;; esac; done
k=\$((l * l / ${SCALE_SELFTEST_K:-15})); for ((i = 0; i < k; i++)); do :; done
exec "$mc" "\$@"
FAKE
  chmod +x "$tmp/fake.sh"
  mc=$tmp/fake.sh
fi

# gen K: K classes (props, a constructor, methods over arrays and strings) and K functions calling them
gen() {
  local k=$1 i
  echo '<?php'
  for ((i = 0; i < k; i++)); do
    cat <<EOF
final class C$i {
    /** @var array<string, int> */
    private array \$m = [];
    public function __construct(private string \$name, private int \$n) {}
    public function add(string \$k, int \$v): void { \$this->m[\$k] = (\$this->m[\$k] ?? 0) + \$v * $i; }
    /** @return string[] */
    public function keys(): array { \$o = []; foreach (\$this->m as \$k => \$v) { if (\$v > \$this->n) { \$o[] = \$this->name . ':' . \$k; } } return \$o; }
    public function total(): int { \$t = 0; foreach (\$this->m as \$v) { \$t += \$v % 7 === 0 ? \$v : -\$v; } return \$t; }
}
function f$i(int \$x): string
{
    \$c = new C$i('c$i', \$x);
    for (\$j = 0; \$j < \$x; \$j++) { \$c->add('k' . (\$j % 5), \$j); }
    \$s = '';
    foreach (\$c->keys() as \$k) { \$s .= strtoupper(\$k) . ','; }
    return \$s . \$c->total() . (\$x > 3 ? str_repeat('-', \$x % 4) : sprintf('%05d', \$x));
}
EOF
  done
  echo '$acc = 0;'
  for ((i = 0; i < k; i++)); do echo "\$acc += strlen(f$i($i % 9 + 2));"; done
  echo 'echo $acc, "\n";'
}

# measure FILE -> "work rss_kb" (best of two): work in M instructions (macOS) or CPU ms
measure() {
  local best_t= best_r= t r out
  for _ in 1 2; do
    if [ "$(uname)" = Darwin ]; then
      out=$( { /usr/bin/time -l "$mc" compile --backend=native --no-cache --no-analyze --quiet -j 1 "$1" -o "$1.bin" > /dev/null; } 2>&1 ) || { echo "compile failed: $1" >&2; echo "$out" | tail -5 >&2; exit 1; }
      t=$(echo "$out" | awk '/instructions retired/{ printf "%d", $1 / 1000000 }')
      r=$(echo "$out" | awk '/peak memory footprint/{ printf "%d", $1 / 1024 }')
    else
      out=$( { /usr/bin/time -v "$mc" compile --backend=native --no-cache --no-analyze --quiet -j 1 "$1" -o "$1.bin" > /dev/null; } 2>&1 ) || { echo "compile failed: $1" >&2; echo "$out" | tail -5 >&2; exit 1; }
      t=$(echo "$out" | awk -F': ' '/User time/{ u = $2 } /System time/{ s = $2 } END { printf "%d", (u + s) * 1000 }')
      r=$(echo "$out" | awk -F': ' '/Maximum resident set size/{ print $2 }')
    fi
    if [ -z "$best_t" ] || [ "$t" -lt "$best_t" ]; then best_t=$t; fi
    if [ -z "$best_r" ] || [ "$r" -lt "$best_r" ]; then best_r=$r; fi
  done
  echo "$best_t $best_r"
}

gen $((n / 2)) > "$tmp/s0.php"; gen "$n" > "$tmp/s1.php"; gen $((2 * n)) > "$tmp/s2.php"
"$mc" compile --backend=native --no-cache --no-analyze --quiet "$tmp/s1.php" -o "$tmp/s1.bin" && [ "$("$tmp/s1.bin")" != "" ] \
  || { echo "scaling: the generated program does not compile / run"; exit 1; }
read -r t0 r0 <<< "$(measure "$tmp/s0.php")"
read -r t1 r1 <<< "$(measure "$tmp/s1.php")"
read -r t2 r2 <<< "$(measure "$tmp/s2.php")"
dt1=$((t1 - t0)); dt2=$((t2 - t1)); dr1=$((r1 - r0)); dr2=$((r2 - r1))
[ "$dt1" -lt 1 ] && dt1=1; [ "$dr1" -lt 1 ] && dr1=1
pt=$((100 * dt2 / dt1)); pr=$((100 * dr2 / dr1))
unit="cpu ms"; mem="rss"; [ "$(uname)" = Darwin ] && unit="M instr" && mem="footprint"
echo "scaling: N=$n $unit N/2,N,2N = $t0/$t1/$t2 (x$((pt / 100)).$(printf '%02d' $((pt % 100)))), $mem MB N/2,N,2N = $((r0 / 1024))/$((r1 / 1024))/$((r2 / 1024)) (x$((pr / 100)).$(printf '%02d' $((pr % 100))))"
rc=0
[ "$pt" -gt "$limit" ] && { echo "scaling: FAIL $unit second doubling costs ${pt}% of the first (limit ${limit}%)"; rc=1; }
[ "$pr" -gt "$limit" ] && { echo "scaling: FAIL peak $mem second doubling ${pr}% of the first (limit ${limit}%)"; rc=1; }
[ $rc = 0 ] && echo "scaling: ok"
exit $rc
