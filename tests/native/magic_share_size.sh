#!/usr/bin/env bash
# A magic method (`__get`, `__isset`, `__call`, `__serialize`) is a method like any other for the shared dynamic-name and
# cell-call helpers (LowerBags::dynScope): `$this->target->{$k}` inside `Proxy::__get` calls the scope's shared helper (the
# property table) instead of lowering the class switch inline. 20 classes with `__get`, read / isset / call through a proxy.
# Measured: inline switches in the magic methods 88.6 KB (Proxy + helpers); shared helpers 16.5 KB.
#   [MC=compiler] bash tests/native/magic_share_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${MAGIC_LIMIT:-30000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in $(seq 0 19); do echo "class C$i { public \$a = $i; public \$b = 'b$i'; protected \$p = $i; private \$q$i = 1; public function __get(\$n) { return \"get$i:\$n\"; } }"; done
  cat <<'EOF'
class Proxy {
  public function __construct(public mixed $target) {}
  public function __get($k) { return $this->target->{$k}; }
  public function __isset($k) { return isset($this->target->{$k}); }
  public function __call($m, $a) { return $this->target->{$m}; }
  public function __serialize(): array { $o = []; foreach (['target'] as $n) { $o[$n] = $this->{$n}; } return $o; }
}
$all = [];
EOF
  for i in $(seq 0 19); do echo "\$all[] = new C$i();"; done
  echo 'foreach ($all as $o) { $p = new Proxy($o); echo $p->a, $p->b, $p->zz, isset($p->a) ? "Y" : "N", isset($p->nope) ? "Y" : "N", $p->foo(), count($p->__serialize()), "\n"; }'
  echo 'try { $p = new Proxy(new C3()); echo $p->p, "\n"; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL magic_share_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL magic_share_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm -n "$tmp/c" | php -r '
$prev = null; $pn = ""; $sum = 0;
while (($l = fgets(STDIN)) !== false) {
    $p = preg_split("/\s+/", trim($l));
    if (count($p) < 3 || ($p[1] !== "t" && $p[1] !== "T")) continue;
    $a = hexdec($p[0]);
    if ($prev !== null && preg_match("/Proxy|__cellp_|__ndyn|__cellmm_/", $pn)) { $sum += $a - $prev; }
    $prev = $a; $pn = $p[2];
}
echo $sum;')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL magic_share_size: magic methods + dynamic-name helpers $n bytes (limit $limit): a magic method lowers the class switch inline again"
  exit 1
fi
echo "magic_share_size: magic methods + dynamic-name helpers $n bytes (limit $limit)"
