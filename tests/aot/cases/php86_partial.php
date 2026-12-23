<?php
// PHP 8.6 partial function application: functions, stdlib, callables held in values

function f(int $a, $b = 5, $c = 'c', ...$r) { echo "f($a,$b,$c)", json_encode($r), " n=", func_num_args(), "\n"; }
function g($a, $b, $c = 3) { echo "$a$b$c\n"; }
function v($x, ...$a) { echo json_encode(func_get_args()), "\n"; }
function t($s) { echo "eval $s\n"; return $s; }
function w(int $a): void { echo "w$a\n"; }
function bump(string &$x, string $y): void { $x .= $y; }
function sig($c) {
    $out = [];
    foreach ((new ReflectionFunction($c))->getParameters() as $p) {
        $out[] = ($p->getType() ? $p->getType() . ' ' : '') . ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->name
            . ($p->isDefaultValueAvailable() ? '=' . var_export($p->getDefaultValue(), true) : '');
    }
    echo '(', implode(', ', $out), ") req=", (new ReflectionFunction($c))->getNumberOfRequiredParameters(), "\n";
}
function attempt(callable $do): void {
    try { $do(); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}

echo "-- eager\n";
$p = f(?, t('x')); echo "made\n"; $p(1); $p(1); sig($p);
echo "-- rest\n";
$p = f(?, ...); sig($p); $p(2, 3, 4, 5);
$p = f(1, 2, ...); sig($p); $p(3, 4);
$p = f(1, ?, ?); sig($p); $p(2, 3, 9);
$p = g(?, 9, ...); $p(1); $p(1, 100);
$p = g(c: 9, ...); $p(1, 2);
echo "-- named\n";
$p = f(c: ?, a: 7); sig($p); $p('z');
$p = f(b: t('B'), a: ?); sig($p); $p(8);
$p = g(c: ?, b: ?, a: 1); sig($p); $p(30, 20);
echo "-- variadic\n";
$p = v(?, ?, ?); sig($p); $p(1, 2, 3);
$p = v(1, ?, ...); sig($p);
$p = v(?, x2: 5); $p(1);
echo "-- errors\n";
attempt(fn() => g(1, 2, 3, 4, ?));
attempt(fn() => g(?));
attempt(fn() => g(1, c: ?));
attempt(fn() => g(z: ?, a: 1, b: 2));
attempt(fn() => g(?, a: 1));
echo "-- byref\n";
$s = 'a'; $bp = bump(?, 'b'); sig($bp); $bp($s); echo "$s\n";
$s = 'a'; $bp = bump($s, ?); $bp('c'); echo "$s\n";
echo "-- void, partial of partial, value callables\n";
$p = w(?); var_dump($p(1)); echo (new ReflectionFunction($p))->getReturnType(), "\n";
$p = g(?, ...); $q = $p(?, 'Q'); $q('P');
$name = 'g'; $p = $name(?, 'y'); $p('x'); echo (new ReflectionFunction($p))->getNumberOfParameters(), "\n";
$cl = function ($a, $b) { echo "$a/$b\n"; }; $p = $cl(t('first'), ?); $p('second');
$p = $cl(?, ...); $p('m', 'n');
echo "-- stdlib\n";
$r = str_replace('a', 'o', ?); echo $r('banana'), "\n";
echo "abc" |> str_replace("a", "z", ?), "\n";
print_r(array_map(str_repeat(?, 2), ['a', 'b']));
var_dump(in_array(?, [1, 2], true)(2));
echo "-- one site, many closures\n";
$made = [];
for ($i = 0; $i < 3; $i++) { $made[] = g($i, ?, $i * 10); }
foreach ($made as $m) { $m('-'); }
function size(array $a, string $k): int { return count($a) + strlen($k); }
$before = 0; $sum = 0;
for ($i = 0; $i < 60000; $i++) {
    $p = size([$i, 'x' . $i], ?);
    $sum += $p('k');
    if ($i === 1000) { $before = memory_get_usage(); }
}
echo $sum, " ", memory_get_usage() - $before < 2000000 ? "flat" : "growing", "\n";
