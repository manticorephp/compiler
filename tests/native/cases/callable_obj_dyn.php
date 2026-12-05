<?php
// @nbe-rounds
// a closure / invokable object held in a callable-typed (cell) variable: called through the dynamic site's object arm
class Inv { public int $n = 0; public function __invoke(int $x): int { return $x * 10 + $this->n++; } }
class Plain { public int $v = 1; }
class Magic { public function __call($m, $a) { return "call:$m"; } }

function apply(callable $f, int $x): mixed { return $f($x); }
function applyMany(callable $f, array $xs): array { $o = []; foreach ($xs as $x) { $o[] = $f($x); } return $o; }

$k = 5;
$byVal = function (int $x) use ($k) { return $x + $k; };
$byRef = function (int $x) use (&$k) { $k++; return $x + $k; };
$arrow = fn(int $x) => $x * $k;
$inv = new Inv;
echo json_encode(applyMany($byVal, [1, 2, 3])), "\n";
echo json_encode(applyMany($byRef, [1, 2, 3])), " k=$k\n";
echo json_encode(applyMany($arrow, [1, 2, 3])), "\n";
echo json_encode(applyMany($inv, [1, 2, 3])), " n={$inv->n}\n";
echo json_encode(applyMany('abs', [-1, 2, -3])), "\n";
echo json_encode(applyMany([new Inv, '__invoke'], [4, 5])), "\n";
echo json_encode(applyMany(strlen(...), ['a', 'bb'])), "\n";
echo json_encode(applyMany($inv->__invoke(...), [7])), "\n";

class Bind { private int $secret = 42; public function make(): Closure { return function (int $x) { return $x + $this->secret; }; } }
$c = (new Bind)->make();
echo json_encode(applyMany($c, [1, 2])), "\n";
$rebound = Closure::bind(function (int $x) { return $x + $this->secret; }, new Bind, Bind::class);
echo json_encode(applyMany($rebound, [3])), "\n";

// by-reference parameters of a closure called through the cell
$inc = function (int &$x) { $x++; };
function bump(callable $f, int $x): int { $f($x); return $x; }
echo bump($inc, 1), "\n";

// an exception from the callee, and a non-callable object
$thrower = function (int $x) { throw new RuntimeException("boom $x"); };
try { apply($thrower, 7); } catch (RuntimeException $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$p = new Plain;
function applyAny(mixed $f, int $x): mixed { return $f($x); }
try { applyAny($p, 1); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo applyAny(new class { public function __invoke($x) { return "anon$x"; } }, 3), "\n";

// the same site sees a closure, a string, an array and an object in turn
$callbacks = [fn($x) => "c$x", 'strval', [new Inv, '__invoke'], new Inv, 'intval'];
foreach ($callbacks as $cb) { echo json_encode(applyAny($cb, 4)), ' '; }
echo "\n";
echo json_encode(array_map(fn($x) => $x + 1, [1, 2])), json_encode(array_filter([1, 2, 3, 4], fn($x) => $x % 2 === 0)), "\n";
usort($callbacks, fn($a, $b) => 0);
echo count($callbacks), "\n";
