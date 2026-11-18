<?php
// Dynamic calls through the argv thunk ABI: defaults, > 8 arguments, a spread (also into a direct call), named
// arguments (php's errors), ArgumentCountError / TypeError with the caller's "in F on line N", Closure::fromCallable
// of a non-literal callable.
function add3(int $a, int $b = 10, int $c = 100): int { return $a + $b + $c; }
$f = 'add3';
echo $f(1), " ", $f(1, 2), " ", $f(1, 2, 3), "\n";
$g = fn(string ...$xs) => 1;
$h = function (int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i) { return $a + $b + $c + $d + $e + $f + $g + $h + $i; };
$hh = $h;
$k = [$hh][0];
echo $k(1, 2, 3, 4, 5, 6, 7, 8, 9), "\n";
$args = [1, 2];
echo $f(...$args), " ", $f(...[5]), " ", $f(1, ...[2, 3]), "\n";
echo $f(1, c: 5), " ", $f(a: 7), " ", $f(...['a' => 1, 'c' => 3]), "\n";
try { $f(b: 2); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $f(1, d: 2); } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $f(1, a: 2); } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $f(); } catch (ArgumentCountError $e) { echo $e->getMessage(), "\n"; }
try { $f("x"); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$cl = fn(int $x, int $y = 2) => $x * $y;
echo $cl(y: 5, x: 3), " ", $cl(...[4]), "\n";
echo implode(",", array_map($f, [1, 2])), "\n";

final class P { public function m(string $s): string { return "<$s>"; } public static function st(int $x): int { return $x * 3; } }
function pick(int $i): mixed { return [$i === 0 ? 'add3' : 'nope', [new P(), 'm'], 'P::st'][$i]; }
$c = Closure::fromCallable(pick(0));
echo $c(1), " ", $c(1, 2), "\n";
$m = Closure::fromCallable(pick(1));
echo $m("x"), "\n";
$s = Closure::fromCallable(pick(2));
echo $s(4), "\n";
var_dump($c instanceof Closure);
$pp = new P();
$xs = ["s"];
echo $pp->m(...$xs), " ", P::st(...[7]), " ", $pp->m(s: "named"), "\n";
