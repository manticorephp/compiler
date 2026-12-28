<?php
// by-ref generators read by value and by reference: every place a generator can live, keys, current(), yield from
function &one() { $item = 1; yield $item; echo "[one $item]"; }
function &each_() { foreach ([1, 2] as $item) { yield $item; echo "[each $item]"; } }
function &keyed() { foreach (['a' => 1.5, 'b' => 2.5] as $k => $v) { yield $k => $v; echo "[$k $v]"; } }
function &strs() { foreach (['x', 'y'] as $s) { yield $s; } $s .= '!'; yield $s; }
function &kvar() { foreach (['p' => 1, 'q' => 2] as $k => $v) { yield $k; echo "[$k]"; } }
function &objs() { foreach ([new ArrayObject([1]), new ArrayObject([1, 2])] as $o) { yield $o; } }
function &arrs() { $a = [1, 2]; yield $a; echo count($a), "\n"; }
function &param(int $n, string $s) { yield $n; yield $s; echo "[$n $s]"; }
function fromGen() { yield 'pre' => 0; $r = yield from ret(); echo "[r $r]"; yield from [7, 8]; yield from each_(); }
function plainFrom() { yield from each_(); }
function &counted() { for ($i = 0; $i < 3; $i++) { yield $i; } }
function &ret() { $x = 5; yield $x; return $x; }
function &nested() { foreach (each_() as $q) { yield $q; } }
class P { public int $n = 1; public $u = 'u'; public array $m = ['x' => 1]; public static int $st = 1;
    public function &slots() { yield 'n' => $this->n; yield 'u' => $this->u; yield 'm' => $this->m['x']; foreach (array_keys($this->m) as $k) { yield $k => $this->m[$k]; } } }
function &elems(array &$a) { foreach ($a as $k => $_) { yield $k => $a[$k]; } }
class M {
    private array $l = [3, 4];
    public function &vals() { foreach ($this->l as $k => $v) { yield $k => $v; echo "[$v]"; } }
    public function &refs() { foreach ($this->l as &$v) { yield $v; } }
    public static function &st() { foreach (['s', 't'] as $v) { yield $v; echo "[$v]"; } }
    public function sum(): int { return array_sum($this->l); }
}
class Agg implements IteratorAggregate { public function &gen() { $a = 1; yield $a; } public function getIterator(): Generator { return $this->gen(); } }

foreach (one() as $v) { echo $v; $v = 50; }
echo "\n";
foreach (one() as &$r) { echo $r; $r = 50; }
unset($r); echo "\n";
foreach (each_() as $v) { echo $v; $v += 10; }
echo "\n";
foreach (each_() as &$r) { echo $r; $r += 10; }
unset($r); echo "\n";
foreach (keyed() as $k => $v) { echo $k, $v; }
echo "\n";
foreach (keyed() as $k => &$r) { $r *= 2; }
unset($r); echo "\n";
foreach (strs() as $s) { echo $s, strlen($s), ' '; }
echo "\n";
foreach (kvar() as &$r) { $r .= '_'; }
unset($r); echo "\n";
foreach (objs() as $o) { echo count($o), ' '; }
echo "\n";
foreach (arrs() as $a) { $a[] = 3; echo count($a), ' '; }
foreach (arrs() as &$a) { $a[] = 3; }
unset($a);
foreach (param(4, 'str') as $v) { var_dump($v); }
echo "\n";
foreach (param(4, 'str') as &$r) { $r = 'w'; }
unset($r); echo "\n";
foreach (fromGen() as $k => $v) { echo "$k=>$v "; }
echo "\n";
foreach (plainFrom() as $k => $v) { echo "$k=>$v "; }
echo "\n";
foreach (counted() as &$r) { echo $r; $r++; }
unset($r); echo "\n";
foreach (nested() as $v) { echo $v; }
echo "\n";
$m = new M;
foreach ($m->vals() as $k => $v) { echo "$k:$v "; $v = 0; }
foreach ($m->vals() as $k => &$r) { $r = 0; }
unset($r);
echo $m->sum(), "\n";
foreach ($m->refs() as $v) { $v = 0; }
echo $m->sum(), "\n";
foreach ($m->refs() as &$r) { $r *= 10; }
unset($r);
echo $m->sum(), "\n";
foreach (M::st() as $v) { echo $v; }
foreach (M::st() as &$r) { $r .= '?'; }
unset($r); echo "\n";
foreach (new Agg as $v) { echo $v, "\n"; }
$c = function &(array $in) { foreach ($in as $k => $v) { yield $k => $v; echo "[$v]"; } };
foreach ($c(['k' => 1, 'l' => 'z']) as $k => $v) { echo $k, $v; }
foreach ($c([1, 2]) as &$r) { $r = -$r; }
unset($r); echo "\n";
$g = each_();
echo $g->current(), $g->key(), ' '; $g->next(); echo $g->current(), $g->key(), ' '; $g->next(); var_dump($g->valid(), $g->current());
$g = ret(); foreach ($g as $v) { echo $v; } echo $g->getReturn(), "\n";
function it(iterable $i) { foreach ($i as $k => $v) { echo "$k=$v;"; } echo "\n"; }
it(each_()); it($c([5, 6]));
function mx(mixed $i) { foreach ($i as $v) { echo $v, ';'; } echo "\n"; }
mx(each_()); mx([1]);
$p = new P;
foreach ($p->slots() as $k => $v) { echo "$k=$v "; $v = 9; }
echo json_encode($p), "\n";
foreach ($p->slots() as $k => &$r) { $r .= 1; }
unset($r); echo json_encode($p), "\n";
$arr = [1, 2, "z" => "q"];
foreach (elems($arr) as $v) { echo $v; $v = 0; }
foreach (elems($arr) as &$r) { $r .= "!"; }
unset($r); echo json_encode($arr), "\n";
function &refp(int &$n, array &$l) { yield $n; foreach ($l as &$x) { yield $x; } }
$n = 5; $l = [1, 2];
foreach (refp($n, $l) as $v) { echo $v; }
foreach (refp($n, $l) as &$r) { $r += 10; }
unset($r); echo $n, json_encode($l), "\n";
$t = 0; $base = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) { foreach ($c(["s" . $i]) as $v) { $t += strlen($v); ob_start(); } ob_get_clean(); foreach (strs() as &$q) { $q .= $i; } unset($q); }
echo $t, memory_get_peak_usage() - $base < 2000000 ? " flat\n" : " grows\n";
class A implements ArrayAccess { private $d = ['x' => 1];
  public function offsetExists($k): bool { return true; } public function &offsetGet($k): mixed { return $this->d[$k]; }
  public function offsetSet($k, $v): void {} public function offsetUnset($k): void {} }
function &aa() { $a = new A; yield $a['x']; }
foreach (aa() as $v) echo $v, "\n";
trait T { public int $q = 3; public function &tg() { yield $this->q; foreach ([1, 'b', null, 2.5] as $i => $x) { yield $x; } } }
class U { use T; } class W extends U {}
foreach ((new W)->tg() as $k => $v) var_dump($v);
function &un() { yield $nope; yield; yield 5; yield 'a' . 'b'; }
foreach (un() as $k => $v) { var_dump($k, $v); }
function &snd() { $x = 1; $r = yield $x; echo "got $r $x\n"; $r = yield $x; echo "got $r\n"; }
$g = snd(); echo $g->current(); $g->send('A'); $g->send('B');
function &dlx() { foreach ([[1, 2], [3, 4]] as [$a, $b]) { yield $a => $b; } }
foreach (dlx() as $a => $b) echo $a, $b, ' ';
$f = function &() use (&$z) { $z = 1; yield $z; yield $z; }; foreach ($f() as &$q) { $q++; } unset($q); echo $z, "\n";
$x = 7; $h = function &() use ($x) { yield $x; echo $x, "\n"; }; foreach ($h() as &$q) { $q = 'n'; } unset($q); echo $x, "\n";
class S { public static array $l = ['a' => 1]; public static function &g() { foreach (self::$l as $k => &$v) { yield $k => $v; } unset($v); } }
foreach (S::g() as $k => $v) echo $k, $v; foreach (S::g() as &$v) $v = 'zz'; unset($v); echo S::$l['a'], "\n";
function &tr() { try { foreach (['o'] as $s) { yield $s; } } finally { echo "fin $s\n"; } }
foreach (tr() as &$s) { $s = 'mod'; break; } unset($s);
function &brk() { foreach ([1, 2, 3] as $i) { if ($i === 2) { continue; } foreach ([10, 20] as $i2) { yield $i2; if ($i === 3) break 2; } } echo "$i $i2\n"; }
foreach (brk() as $v) echo $v, ' ';
