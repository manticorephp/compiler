<?php
// Out-of-line cell switches (class-tables phase 3, stdlib.md §83): the ArrayAccess object arm of `$c[$k]`, isset($c[$k]) and
// `$c[$k] ?? d` over an erased receiver is one shared helper per (method, offset type). 26 classes with six different
// offsetGet / offsetExists implementations behind `mixed` receivers in many functions and scopes, plus arrays, strings, null,
// scalars and objects that are not ArrayAccess: every result, order of calls, Error line and trace frame is php's.
$log = [];
function lg(string $s): void { global $log; $log[] = $s; }
final class Dtor { public function __construct(public string $n) {} public function __destruct() { lg('~' . $this->n); } }
class A0 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 'p0:' . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A1 implements ArrayAccess { public function offsetGet(mixed $k): mixed { lg('get1'); return $k === 'null' ? null : [$k, 1]; } public function offsetExists(mixed $k): bool { lg('has1'); return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A2 implements ArrayAccess { public function offsetGet(mixed $k): mixed { if ($k === 'boom') { throw new RuntimeException('boom2'); } return in_array($k, ['obj', 'x', 'b', 'k'], true) ? new Dtor('d2' . $k) : 'v2' . $k; } public function offsetExists(mixed $k): bool { return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A3 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return is_int($k) ? $k * 3 : ($k === 'no' ? null : strlen((string)$k)); } public function offsetExists(mixed $k): bool { return $k !== 'no' && $k !== 'nul'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A4 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return $this->d[(string)$k] ?? 'm4'; } public function offsetExists(mixed $k): bool { return isset($this->d[(string)$k]); } private array $d = ['a' => 'A4', 'z' => null, 5 => 'five4']; public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A5 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 1.5 * 5; } public function offsetExists(mixed $k): bool { return (string)$k === 'yes'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A6 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 'p6:' . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A7 implements ArrayAccess { public function offsetGet(mixed $k): mixed { lg('get7'); return $k === 'null' ? null : [$k, 7]; } public function offsetExists(mixed $k): bool { lg('has7'); return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A8 implements ArrayAccess { public function offsetGet(mixed $k): mixed { if ($k === 'boom') { throw new RuntimeException('boom8'); } return in_array($k, ['obj', 'x', 'b', 'k'], true) ? new Dtor('d8' . $k) : 'v8' . $k; } public function offsetExists(mixed $k): bool { return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A9 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return is_int($k) ? $k * 9 : ($k === 'no' ? null : strlen((string)$k)); } public function offsetExists(mixed $k): bool { return $k !== 'no' && $k !== 'nul'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A10 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return $this->d[(string)$k] ?? 'm10'; } public function offsetExists(mixed $k): bool { return isset($this->d[(string)$k]); } private array $d = ['a' => 'A10', 'z' => null, 5 => 'five10']; public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A11 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 1.5 * 11; } public function offsetExists(mixed $k): bool { return (string)$k === 'yes'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A12 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 'p12:' . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A13 implements ArrayAccess { public function offsetGet(mixed $k): mixed { lg('get13'); return $k === 'null' ? null : [$k, 13]; } public function offsetExists(mixed $k): bool { lg('has13'); return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A14 implements ArrayAccess { public function offsetGet(mixed $k): mixed { if ($k === 'boom') { throw new RuntimeException('boom14'); } return in_array($k, ['obj', 'x', 'b', 'k'], true) ? new Dtor('d14' . $k) : 'v14' . $k; } public function offsetExists(mixed $k): bool { return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A15 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return is_int($k) ? $k * 15 : ($k === 'no' ? null : strlen((string)$k)); } public function offsetExists(mixed $k): bool { return $k !== 'no' && $k !== 'nul'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A16 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return $this->d[(string)$k] ?? 'm16'; } public function offsetExists(mixed $k): bool { return isset($this->d[(string)$k]); } private array $d = ['a' => 'A16', 'z' => null, 5 => 'five16']; public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A17 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 1.5 * 17; } public function offsetExists(mixed $k): bool { return (string)$k === 'yes'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A18 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 'p18:' . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A19 implements ArrayAccess { public function offsetGet(mixed $k): mixed { lg('get19'); return $k === 'null' ? null : [$k, 19]; } public function offsetExists(mixed $k): bool { lg('has19'); return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A20 implements ArrayAccess { public function offsetGet(mixed $k): mixed { if ($k === 'boom') { throw new RuntimeException('boom20'); } return in_array($k, ['obj', 'x', 'b', 'k'], true) ? new Dtor('d20' . $k) : 'v20' . $k; } public function offsetExists(mixed $k): bool { return $k !== 'no'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A21 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return is_int($k) ? $k * 21 : ($k === 'no' ? null : strlen((string)$k)); } public function offsetExists(mixed $k): bool { return $k !== 'no' && $k !== 'nul'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A22 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return $this->d[(string)$k] ?? 'm22'; } public function offsetExists(mixed $k): bool { return isset($this->d[(string)$k]); } private array $d = ['a' => 'A22', 'z' => null, 5 => 'five22']; public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class A23 implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 1.5 * 23; } public function offsetExists(mixed $k): bool { return (string)$k === 'yes'; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
class Sub6 extends A4 { public function offsetGet(mixed $k): mixed { return 'sub:' . $k; } }
class Sub7 extends A0 {}
class Plain { public $x = 1; }
class Magic { public function __get($n) { return 'g'; } }
function g(mixed $o, mixed $k): string { return json_encode($o[$k]); }
function gi(mixed $o): string { return json_encode([$o[3], $o[-1], $o[0]]); }
function gs(mixed $o): string { return json_encode([$o['a'], $o["5"], $o['z'] ?? 'zz']); }
function gb(mixed $o): string { return json_encode($o[true]); }
function gf(mixed $o): string { return json_encode($o[1.5]); }
function ex(mixed $o, mixed $k): string { return isset($o[$k]) ? 'Y' : 'N'; }
function nc(mixed $o, mixed $k): string { return json_encode($o[$k] ?? 'dflt'); }
function nn(mixed $o, mixed $k): string { return json_encode($o[$k]['x'] ?? 'dflt2'); }
class S1 { public function g(mixed $o, mixed $k): string { return json_encode($o[$k]); } public static function e(mixed $o, mixed $k): string { return isset($o[$k]) ? 'Y' : 'N'; } }
class S2 { private $secret = 1; public function g(mixed $o, mixed $k): string { return json_encode($o[$k]) . $this->secret; } }
function gen(mixed $o): Generator { yield $o['a']; yield isset($o['yes']) ? 'Y' : 'N'; yield $o['c'] ?? 'g'; }
function tryAll(string $label, mixed $o, bool $withG = true): void
{
    $ops = ['g' => fn($k) => g($o, $k), 'ex' => fn($k) => ex($o, $k), 'nc' => fn($k) => nc($o, $k), 'nn' => fn($k) => nn($o, $k)];
    if (!$withG) {
        unset($ops['g']);
    }
    foreach ($ops as $fn => $f) {
        foreach (['a', 'no', 'nul', 'yes', 5, 'null', 'boom'] as $k) {
            try { echo $label, ' ', $fn, ' ', var_export($k, true), ' = ', $f($k), "\n"; }
            catch (Throwable $e) { echo $label, ' ', $fn, ' ', var_export($k, true), ' ! ', get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), "\n"; }
        }
    }
}
$objs = [];
for ($i = 0; $i < 24; $i++) { $c = "A$i"; $objs[] = new $c; }
$objs[] = new Sub6; $objs[] = new Sub7;
foreach ($objs as $i => $o) { tryAll(get_class($o), $o); }
foreach ([[1, 2, 3, 'a' => 'A', 'z' => null, 5 => 'five'], 'hello', null, 42, 3.5, true, new Plain, new Magic] as $o) {
    tryAll(is_object($o) ? get_class($o) : gettype($o), $o, $o instanceof Plain || $o instanceof Magic);
}
echo g([1, 2, 3, 'a' => 'A', 5 => 'five'], 'a'), g([1, 2, 3, 'a' => 'A', 5 => 'five'], 5), g('hello', 4), "\n";
foreach ($objs as $o) { echo gi($o), ' ', gs($o), ' ', gb($o), ' ', gf($o), "\n"; }
echo (new S1)->g($objs[3], 'k'), ' ', S1::e($objs[5], 'yes'), ' ', (new S2)->g($objs[0], 'q'), "\n";
foreach ($objs as $o) { foreach (gen($o) as $v) { echo json_encode($v), ','; } echo "\n"; }
$cl = function (mixed $o) { return json_encode($o['k']) . (isset($o['yes']) ? 'Y' : 'N'); };
foreach ($objs as $o) { echo $cl($o), ' '; }
echo "\n";
// the result outlives the statement only as long as php keeps it: destructor order
function keep(mixed $o): void { $v = $o['obj']; echo "kept\n"; $v = null; echo "released\n"; }
keep($objs[2]);
function chain(mixed $o): void { echo $o['x']->n, "\n"; echo "after\n"; }
chain($objs[8]);
echo implode(',', $log), "\n";
// a fiber suspended inside the offset call
$fb = new Fiber(function (mixed $o): string { return g($o, 'f'); });
class Susp implements ArrayAccess { public function offsetGet(mixed $k): mixed { return Fiber::suspend('s') . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }
$fb = new Fiber(function (mixed $o): string { return $o['f'] . (isset($o['g']) ? 'Y' : 'N'); });
echo $fb->start(new Susp), "\n";
$fb->resume('R');
echo $fb->getReturn(), "\n";
// the trace of an exception from inside offsetGet: no frame for the helper
function viaTrace(mixed $o): void { $o['boom']; }
function frames(Throwable $e): string { $r = ''; foreach ($e->getTrace() as $t) { $r .= ($t['class'] ?? '') . ($t['type'] ?? '') . $t['function'] . '@' . $t['line'] . ' '; } return $r; }
try { viaTrace($objs[2]); } catch (RuntimeException $e) { echo frames($e), "\n"; }
try { viaTrace(new Plain); } catch (Error $e) { echo $e->getMessage(), ' @', $e->getLine(), "\n", frames($e), "\n"; }
