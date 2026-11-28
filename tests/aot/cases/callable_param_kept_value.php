<?php
// A `callable` parameter keeps the value the caller passed (#806, #615): a string stays a string, an array an array.
final class K { public static function lo(string $x): string { return strtolower($x); } public function __invoke($v) { return "inv:$v"; } }
function ap(callable $f, string $x): string { return $f($x); }
function maybe(?callable $f): string { return $f === null ? 'none' : (is_string($f) ? 's:' . $f('X') : (is_array($f) ? 'a:' . $f('Y') : 'o:' . $f('Z'))); }
function show(callable $c): void { var_dump($c); }
function same(callable $c): bool { return $c === 'strrev'; }
function kind(callable $c): string { return get_debug_type($c) . ($c instanceof Closure ? '+closure' : ''); }
echo ap('strtoupper', 'a'), ap(['K', 'lo'], 'B'), ap(fn($v) => "<$v>", 'c'), ap(new K(), 'd'), "\n";
echo maybe(null), ' ', maybe('strtolower'), ' ', maybe(['K', 'lo']), ' ', maybe(fn($v) => $v . $v), "\n";
show('strlen');
show(['K', 'lo']);
var_dump(same('strrev'), same('strlen'));
echo kind('strlen'), ' ', kind(['K', 'lo']), ' ', kind(fn() => 1), ' ', kind(new K()), "\n";
