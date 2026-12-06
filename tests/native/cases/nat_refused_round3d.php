<?php
function e(mixed $v): string { return is_float($v) && is_nan($v) ? 'NAN' : str_replace("\n", '', var_export($v, true)); }
// implode($array), count() modes on a Countable
var_dump(implode([1, 'a', 2.5]), join(['x', 'y']));
class Bag implements Countable { public function count(): int { return 7; } }
$b = new Bag(); $m = COUNT_RECURSIVE;
var_dump(count([[1, 2], [3]], COUNT_NORMAL), count($b, COUNT_RECURSIVE), count($b, $m));
// min / max: php's two-argument body, the variadic loop, the one-array form
function mn2(mixed $a, mixed $b): mixed { return min($a, $b); }
function mx3(mixed $a, mixed $b, mixed $c): mixed { return max($a, $b, $c); }
echo e(mn2('1', '01')), e(max('1', '01')), e(mn2(NAN, 1.0)), e(max(NAN, 1.0)), e(mx3(0, NAN, true)), e(mx3([1], 5, 'a')), e(max([null, 5, NAN])), "\n";
$x = [1]; $y = 5;
echo e(mx3($x, $y, $y)), e(max($x)), "\n";
try { max('abc'); } catch (TypeError $t) { echo $t->getMessage(), "\n"; }
// loose / mixed-kind comparisons
function bi(bool $a, int $c): string { return ($a <=> $c) . ',' . (int)($a == $c) . (int)($a < $c); }
function bf(bool $a, float $c): string { return ($a <=> $c) . ',' . (int)($a == $c); }
var_dump(bi(true, 5), bf(true, 0.5), null == [], [1] == 'a', 1 === 1.0, null < -1);
// float / null array keys
$k = 1.0; $a = []; $a[$k] = "f"; $l = [2.0 => "x", "" => "n"]; var_dump($a, $l, array_key_exists(1.0, $a));
// goto, switch over a mixed / bool subject
$n = 0;
again:
$n++;
for ($i = 0; $i < 5; $i++) { if ($i === 2) { goto out; } }
out:
if ($n < 2) { goto again; }
echo "n=$n i=$i\n";
function sw(mixed $v): string { switch ($v) { case 1: return 'one'; case 'a': return 'a'; default: return 'other'; } }
function swt(int $v): string { switch (true) { case $v > 5: return 'big'; case $v > 0: return 'small'; } return 'none'; }
echo sw('1'), sw('a'), sw(null), swt(9), swt(1), swt(-1), "\n";
// too few arguments, an omitted variadic
class Svc { public function get(string $h, string $k): string { return "$h/$k"; } public function many(string ...$xs): int { return count($xs); } }
$s = new Svc();
try { echo $s->get('h'); } catch (ArgumentCountError $ex) { echo get_class($ex), "\n"; }
echo $s->many(), "\n";
// unset of a typed property, compare with a null ?object
class UpBox { public ?string $s = 'x'; public int $i = 3; }
$u = new UpBox(); unset($u->s, $u->i);
var_dump(isset($u->s), isset($u->i));
try { echo $u->i; } catch (Error $er) { echo $er->getMessage(), "\n"; }
$u->i = 4; var_dump($u->i);
function cmpn(UpBox $p, ?UpBox $q): string { return (int)($p == $q) . ($p <=> $q) . ($q <=> $p); }
echo cmpn($u, null), cmpn($u, $u), "\n";
// a function returning a Closure::bind result
class Priv { private int $v = 42; }
function mk() { $r = function (): int { return $this->v; }; return Closure::bind($r, new Priv(), Priv::class); }
$g = mk(); echo $g(), "\n";
