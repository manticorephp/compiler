<?php
// m17 refusals: surplus arguments, variadics reached without a known callee, interface-typed property reads,
// by-ref properties of an erased receiver, include values, isset of scalar locals, `&$a['k'][]`.
function one(int $a): int { return $a * 2; }
class S { public static function s(int $a): int { return $a + 10; } }
$log = '';
function eff(string $t): int { global $log; $log .= $t; return 0; }
echo one(21, eff('A'), eff('B')), ' ', S::s(1, eff('C')), ' ', $log, "\n";

class InvVar { public function __invoke(...$a) { return count($a); } }
$f = new InvVar();
echo $f(1, 2, 3), "\n";
class QB { public array $s = []; public function select(mixed ...$sel): static { $this->s[] = implode('+', $sel); return $this; } }
class RD { public function select($db) { return 1; } }
function er(mixed $q) { return $q->select('e1', 'e2'); }
echo implode(',', er(new QB())->s), "\n";

interface Msg {}
final class IntMsg implements Msg { public function __construct(public int $payload) {} }
final class StrMsg implements Msg { public function __construct(public string $payload) {} }
final class NoMsg implements Msg {}
function pay(Msg $m): string { return var_export($m->payload ?? 'none', true); }
echo pay(new IntMsg(4)), ' ', pay(new StrMsg('s')), ' ', pay(new NoMsg()), "\n";
function viaClass(RuntimeException $t) { return $t->nope ?? 'dflt'; }
function viaNullsafe(?Throwable $t) { return $t?->nope ?? 'dflt'; }
echo viaClass(new RuntimeException('z')), ' ', viaNullsafe(new LogicException('z')), ' ', viaNullsafe(null), "\n";

final class B { public int $i = 1; public string $s = 'x'; public array $a = [1]; }
final class Sink {
    public function fi(int &$x): void { $x += 41; }
    public function fs(string &$x): void { $x .= 'abc'; }
    public function fa(array &$x): void { $x[] = 2; }
}
function feed(Sink $k, mixed $o): void { $k->fi($o->i); $k->fs($o->s); $k->fa($o->a); }
$b = new B();
feed(new Sink(), $b);
echo $b->i, ' ', $b->s, ' ', count($b->a), "\n";

$v = include __DIR__ . '/__nat_m17_absent__.php';
var_dump($v);
try { require '__nat_m17_absent__.php'; } catch (Error $e) { echo get_class($e), "\n"; }

function zero(): string { $e = 0; return isset($e) ? 'set' : 'unset'; }
function gone(): string { $i = 0; unset($i); return isset($i) ? 'set' : 'unset'; }
function fz(): string { $g = 0.0; return isset($g) ? 'set' : 'unset'; }
echo zero(), ' ', gone(), ' ', fz(), "\n";

$x = []; $r = &$x['k'][]; $r = 7; $r2 = &$x['k'][]; $r2 = 8; echo json_encode($x), "\n";
