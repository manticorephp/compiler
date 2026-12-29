<?php
// The value of an assignment of a mixed value to a typed property is what the property holds, as php has it.
final class R {
    public int $i = 0; public float $f = 0.0; public string $s = ''; public bool $b = false;
    public static int $si = 0; public static float $sf = 0.0; public static string $ss = ''; public static bool $sb = false;
}
function prI(R $o, mixed $v): mixed { return $o->i = $v; }
function pf(R $o, mixed $v): mixed { return $o->f = $v; }
function ps(R $o, mixed $v): mixed { return $o->s = $v; }
function pb(R $o, mixed $v): mixed { return $o->b = $v; }
function si(mixed $v): mixed { return R::$si = $v; }
function sf(mixed $v): mixed { return R::$sf = $v; }
function ss(mixed $v): mixed { return R::$ss = $v; }
function sb(mixed $v): mixed { return R::$sb = $v; }
function mk(): R { return new R; }
function chain(R $o, mixed $v): mixed { $x = $o->i = $v; $a = [$o->f = $v, $o->i = $v]; return [$x, $a]; }
$r = new R;
$seven = $argc > 5 ? 'x' : 7;
$big = $argc > 5 ? 'x' : PHP_INT_MAX;
var_dump(prI($r, $seven), prI($r, $big), pf($r, $seven), ps($r, $argc > 5 ? 1 : 'str'), pb($r, $argc > 5 ? 1 : true));
var_dump(si($seven), si($big), sf($seven), ss($argc > 5 ? 1 : 'str'), sb($argc > 5 ? 1 : true));
var_dump(chain($r, $seven));
var_dump(prI($r, $argc > 5 ? 1 : '12'), si($argc > 5 ? 1 : '12'));
