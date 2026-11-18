<?php
class S {
    public static int $n = 3;
    public static string $s = "a";
    /** @var string[] */
    public static array $l = ["1"];
    public static float $f = 1.5;
    public static $c = "cell";
}
class T extends S {}
function &sp(): int { return S::$n; }
function &ss(): string { return S::$s; }
function inc(int &$x): void { $x++; }
/** @param string[] $a */
function ap(array &$a, string $v): void { $a[] = $v; }
function viaAlias(): void { $x = &S::$l; $x[] = "9"; }
$r = &sp();
$r++;
echo S::$n, "\n";
inc(S::$n);
echo S::$n, " ", T::$n, "\n";
$q = &S::$n;
$q += 10;
echo S::$n, "\n";
$t = &ss();
$t .= "b";
echo S::$s, "\n";
viaAlias();
ap(S::$l, "5");
echo implode(",", S::$l), "\n";
$fr = &S::$f;
$fr *= 2;
echo S::$f, "\n";
echo S::$c, "\n";
T::$n = 100;
echo S::$n, "\n";
$g = 5;
function bumpG(): void { global $g; $g++; }
bumpG();
unset($g);
bumpG();
echo $g, "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = &ss();
    $t = "s" . $i;
    $l = &S::$l;
    $l = ["a" . $i, "x" . $i];
    ap(S::$l, "e" . $i);
}
echo S::$s, " ", count(S::$l), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
