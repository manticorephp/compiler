<?php
// @nbe-check
final class Box { public function __construct(public int $v) {} }
final class C {
    /** @var array<string, bool> */
    public static array $loaded = [];
    /** @var array<int, int[]> */
    public static array $deep = [];
    public static array $plain = [];
    public static ?Box $box = null;
}
function s1(mixed $v): void { \C::$loaded = $v; }
function s2(mixed $v): void { \C::$deep = $v; }
function s3(mixed $v): void { \C::$plain = $v; }
function s4(mixed $v): void { \C::$box = $v; }
s1(['a' => true]); s2([1 => [5, 6]]); s3([1, 'x']); s4(new Box(3));
echo count(C::$loaded), C::$deep[1][1], count(C::$plain), C::$box->v, "\n";
s4(null); var_dump(C::$box);
try { s3("no"); } catch (\TypeError $e) { echo "TE\n"; }
final class D { public static ?Box $b = null; public static ?string $s = null; }
function s5(mixed $v): mixed { return \D::$b = $v; }
function s6(mixed $v): mixed { return \D::$s = $v; }
var_dump(s5(null), s5(new Box(4))->v, s6(null), s6("y"));
