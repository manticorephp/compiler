<?php
// Out-of-line cell switches, store / unset / count kinds (class-tables phase 3, stdlib.md §83): `$c[$k] = $v`, `$c[] = $v`,
// unset($c[$k]) and count($c) over erased receivers are shared helpers per (offset type, value type). 24 ArrayAccess /
// Countable classes with six different implementations behind `mixed` receivers, arrays, strings and objects that are none:
// the order of calls, values coerced into typed offsetSet parameters, Errors with their lines and traces are php's.
$log = [];
function lg(string $s): void { global $log; $log[] = $s; }
class A0 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s0:' . json_encode($k) . '=' . json_encode($v)); } public function offsetUnset(mixed $k): void { lg('u0:' . json_encode($k)); } public function count(): int { return 0; } }
class A1 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { if ($k === 'boom') { throw new RuntimeException('set1'); } $this->d[$k ?? count($this->d)] = $v; } public function offsetUnset(mixed $k): void { unset($this->d[$k]); lg('u1'); } public function count(): int { return count($this->d); } public array $d = []; }
class A2 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s2:' . gettype($k) . ':' . gettype($v)); } public function offsetUnset(mixed $k): void { if ($k === 'boom') { throw new LogicException('unset2'); } lg('u2'); } public function count(): int { return 100 + 2; } }
class A3 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s3:' . var_export($k, true)); } public function offsetUnset(mixed $k): void { lg('u3:' . var_export($k, true)); } public function count(): int { return -3; } }
class A4 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { $this->v = $v; lg('s4:' . json_encode($v)); } public function offsetUnset(mixed $k): void { $this->v = null; } public function count(): int { return $this->v === null ? 0 : 1; } public $v = null; }
class A5 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s5'); } public function offsetUnset(mixed $k): void { lg('u5'); } public function count(): int { throw new DomainException('count5'); } }
class A6 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s6:' . json_encode($k) . '=' . json_encode($v)); } public function offsetUnset(mixed $k): void { lg('u6:' . json_encode($k)); } public function count(): int { return 6; } }
class A7 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { if ($k === 'boom') { throw new RuntimeException('set7'); } $this->d[$k ?? count($this->d)] = $v; } public function offsetUnset(mixed $k): void { unset($this->d[$k]); lg('u7'); } public function count(): int { return count($this->d); } public array $d = []; }
class A8 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s8:' . gettype($k) . ':' . gettype($v)); } public function offsetUnset(mixed $k): void { if ($k === 'boom') { throw new LogicException('unset8'); } lg('u8'); } public function count(): int { return 100 + 8; } }
class A9 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s9:' . var_export($k, true)); } public function offsetUnset(mixed $k): void { lg('u9:' . var_export($k, true)); } public function count(): int { return -9; } }
class A10 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { $this->v = $v; lg('s10:' . json_encode($v)); } public function offsetUnset(mixed $k): void { $this->v = null; } public function count(): int { return $this->v === null ? 0 : 1; } public $v = null; }
class A11 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s11'); } public function offsetUnset(mixed $k): void { lg('u11'); } public function count(): int { throw new DomainException('count11'); } }
class A12 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s12:' . json_encode($k) . '=' . json_encode($v)); } public function offsetUnset(mixed $k): void { lg('u12:' . json_encode($k)); } public function count(): int { return 12; } }
class A13 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { if ($k === 'boom') { throw new RuntimeException('set13'); } $this->d[$k ?? count($this->d)] = $v; } public function offsetUnset(mixed $k): void { unset($this->d[$k]); lg('u13'); } public function count(): int { return count($this->d); } public array $d = []; }
class A14 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s14:' . gettype($k) . ':' . gettype($v)); } public function offsetUnset(mixed $k): void { if ($k === 'boom') { throw new LogicException('unset14'); } lg('u14'); } public function count(): int { return 100 + 14; } }
class A15 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s15:' . var_export($k, true)); } public function offsetUnset(mixed $k): void { lg('u15:' . var_export($k, true)); } public function count(): int { return -15; } }
class A16 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { $this->v = $v; lg('s16:' . json_encode($v)); } public function offsetUnset(mixed $k): void { $this->v = null; } public function count(): int { return $this->v === null ? 0 : 1; } public $v = null; }
class A17 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s17'); } public function offsetUnset(mixed $k): void { lg('u17'); } public function count(): int { throw new DomainException('count17'); } }
class A18 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s18:' . json_encode($k) . '=' . json_encode($v)); } public function offsetUnset(mixed $k): void { lg('u18:' . json_encode($k)); } public function count(): int { return 18; } }
class A19 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { if ($k === 'boom') { throw new RuntimeException('set19'); } $this->d[$k ?? count($this->d)] = $v; } public function offsetUnset(mixed $k): void { unset($this->d[$k]); lg('u19'); } public function count(): int { return count($this->d); } public array $d = []; }
class A20 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s20:' . gettype($k) . ':' . gettype($v)); } public function offsetUnset(mixed $k): void { if ($k === 'boom') { throw new LogicException('unset20'); } lg('u20'); } public function count(): int { return 100 + 20; } }
class A21 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s21:' . var_export($k, true)); } public function offsetUnset(mixed $k): void { lg('u21:' . var_export($k, true)); } public function count(): int { return -21; } }
class A22 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { $this->v = $v; lg('s22:' . json_encode($v)); } public function offsetUnset(mixed $k): void { $this->v = null; } public function count(): int { return $this->v === null ? 0 : 1; } public $v = null; }
class A23 implements ArrayAccess, Countable { public function offsetGet(mixed $k): mixed { return null; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { lg('s23'); } public function offsetUnset(mixed $k): void { lg('u23'); } public function count(): int { throw new DomainException('count23'); } }
class Sub6 extends A4 { public function offsetSet(mixed $k, mixed $v): void { lg('sub'); } }
class Plain { public $x = 1; }
class Dt { function __destruct() { lg('~dt'); } }
function put(mixed $o, mixed $k, mixed $v): void { $o[$k] = $v; }
function putS(mixed $o): void { $o['s'] = 'str'; $o[7] = 70; $o[1.5 > 1 ? 'f' : 'g'] = 1.5; $o[true] = false; }
function app(mixed $o, mixed $v): void { $o[] = $v; }
function appI(mixed $o): void { $o[] = 5; $o[] = 'x'; $o[] = null; $o[] = [1, 2]; }
function del(mixed $o, mixed $k): void { unset($o[$k]); }
function delS(mixed $o): void { unset($o['k'], $o[3]); }
function cnt(mixed $o): int { return count($o); }
function res(mixed $o, mixed $k, mixed $v): string { return json_encode($o[$k] = $v); }
function frames(Throwable $e): string { $r = ''; foreach ($e->getTrace() as $t) { if (str_starts_with($t['function'], '{closure') || $t['function'] === 'guard') { continue; } $r .= ($t['class'] ?? '') . ($t['type'] ?? '') . $t['function'] . '@' . $t['line'] . ' '; } return $r; }
function guard(callable $f): void
{
    try { $f(); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), ' ', frames($e), "\n"; }
}
$objs = [];
for ($i = 0; $i < 24; $i++) { $c = "A$i"; $objs[] = new $c; }
$objs[] = new Sub6;
foreach ($objs as $i => $o) {
    guard(fn() => put($o, 'k', 1));
    guard(fn() => put($o, 5, 'five'));
    guard(fn() => put($o, 'boom', 0));
    guard(fn() => putS($o));
    guard(fn() => app($o, new Dt));
    guard(fn() => appI($o));
    guard(fn() => del($o, 'k'));
    guard(fn() => del($o, 'boom'));
    guard(fn() => delS($o));
    guard(function () use ($o) { echo cnt($o), "\n"; });
    echo implode(',', $log), "\n";
    $log = [];
}
// arrays, strings and objects that are none: the same operations
$a = ['x' => 1];
put($a, 'k', 1); app($a, 3); del($a, 'x'); echo json_encode($a), cnt($a), "\n";
$s = 'abc';
guard(fn() => put($s, 1, 'X'));
guard(fn() => cnt($s));
guard(fn() => cnt(5));
guard(fn() => cnt(new Plain));
guard(fn() => put(new Plain, 'k', 1));
guard(fn() => app(new Plain, 1));
guard(fn() => del(new Plain, 'k'));
// the value of an assignment expression is the value, not offsetSet's result
foreach ([$objs[0], $objs[3], [1], null] as $o) { echo res($o, 'k', 'v'), "\n"; }
// the call is the site's: a fiber suspended inside offsetSet
class Susp implements ArrayAccess { public function offsetGet(mixed $k): mixed { return 1; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void { echo Fiber::suspend('in-set'), "\n"; } public function offsetUnset(mixed $k): void { echo Fiber::suspend('in-unset'), "\n"; } }
$fb = new Fiber(function (mixed $o): void { $o['a'] = 1; unset($o['b']); echo "fiber done\n"; });
echo $fb->start(new Susp), "\n";
echo $fb->resume('r1'), "\n";
$fb->resume('r2');
echo implode(',', $log), "\n";
