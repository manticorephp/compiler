<?php
// preg_replace_callback through its stdlib body (PCRE2 over FFI): closures, a function name, callable arrays,
// a pattern list, a subject list, named groups, limit + count; the general gaps it crossed: `return null` from a
// ?string function, a cell stored into an unknown-element array, `C::$a[k] = v`, untyped (mixed) params,
// a cell into a native builtin's string param.
echo preg_replace_callback('/\d+/', fn($m) => (string)($m[0] * 2), "a1 b22 c333"), "\n";
function up(array $m): string { return strtoupper($m[1]); }
echo preg_replace_callback('/_(\w)/', 'up', "foo_bar_baz"), "\n";
$n = 0;
echo preg_replace_callback('/o/', function ($m) { return strtoupper($m[0]) . '0'; }, "foo boo", 2, $n), "|$n\n";
echo preg_replace_callback(['/a/', '/b/'], fn($m) => $m[0] === 'a' ? 'b' : 'c', "aabb"), "\n";
print_r(preg_replace_callback('/(?<d>\d)/', fn($m) => "<{$m['d']}>", ["x1", "y2z3"]));
$f = fn(array $m): string => '[' . $m[0] . ']';
echo preg_replace_callback('/\w+/', $f, "hi there"), "\n";
class R
{
    public function cb(array $m): string { return strrev($m[0]); }
    public static function s(array $m): string { return ucfirst($m[0]); }
}
echo preg_replace_callback('/\w+/', [new R, 'cb'], "abc def"), "\n";
echo preg_replace_callback('/\w+/', 'R::s', "abc def"), "\n";
var_dump(preg_match('/(\d+)-(\d+)/', 'a 12-34 b', $mm), $mm);
echo preg_replace('/b+/', 'X', 'abbcb'), "\n";
function mixedUp($v): string { return strtoupper($v); }
echo mixedUp("cell"), mixedUp(7), "\n";
try {
    echo mixedUp([1]);
} catch (TypeError $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
var_dump(preg_match("/z/", "abc"), preg_match("/b/", "abc"));
