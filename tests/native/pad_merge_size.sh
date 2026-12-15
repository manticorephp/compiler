#!/usr/bin/env bash
# Size guard for a landing pad's releases when a destructor may throw (a class has `__destruct`): each release and the
# merge of a new exception over the pad's goes through one shared helper call (ObjectRuntime::PX, Lower::call), not the
# release, the pending test, the take and the `__nrt_exc_merge` call inline; an edge both of whose targets are one block
# is a plain branch (Isel `chkexc`). The output (destructor order, the `previous` chain) stays php's.
#   [MC=compiler] bash tests/native/pad_merge_size.sh
# Measured (instructions of g / inline merge calls in g): before 339 / 9, after 279 / 0.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${PAD_MERGE_LIMIT:-290}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'PHP'
<?php
class D { public function __construct(public string $n, public bool $t = false) {} public function __destruct() { echo "d ", $this->n, "\n"; if ($this->t) { throw new LogicException("dtor " . $this->n); } } }
function mk(string $n, bool $t): array { return [new D($n, $t)]; }
function f(int $x): int { if ($x > 0) { throw new RuntimeException("f"); } return 1; }
function g(int $x): int { if ($x === -1) { return g(0); } $a = mk("a", $x > 1); $b = new D("b", $x > 0); $c = mk("c", false); return f($x) + count($a) + count($c); }
foreach ([0, 1, 2] as $x) {
    try { echo g($x), "\n"; } catch (Throwable $e) { echo get_class($e), " ", $e->getMessage(), "\n"; for ($p = $e->getPrevious(); $p; $p = $p->getPrevious()) { echo " prev ", get_class($p), " ", $p->getMessage(), "\n"; } }
}
echo "end\n";
PHP
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL pad_merge_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL pad_merge_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/g.s"
n=$(/usr/bin/grep -c . "$tmp/g.s" | tr -d ' ')
mg=$(/usr/bin/grep -c "nrt_exc_merge" "$tmp/g.s" | tr -d ' ')
px=$(/usr/bin/grep -c "nrt_px" "$tmp/g.s" | tr -d ' ')
[ "$mg" -eq 0 ] || { echo "FAIL pad_merge_size: g merges $mg exception(s) inline (one ObjectRuntime::PX call per release)"; exit 1; }
[ "$px" -ge 1 ] || { echo "FAIL pad_merge_size: g calls no release-and-merge helper"; exit 1; }
[ "$n" -le "$limit" ] || { echo "FAIL pad_merge_size: g is $n instructions (limit $limit)"; exit 1; }
echo "pad_merge_size: g $n instructions, $px release-and-merge calls (limit $limit)"
