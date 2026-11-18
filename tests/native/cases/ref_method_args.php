<?php
class C {
    public int $n = 0;
    public function __construct(int &$x) { $x += 100; }
    public function inc(int &$x): void { $x++; $this->n++; }
    public static function dbl(array &$a): void { foreach ($a as $k => $v) { $a[$k] = $v * 2; } }
    public function setS(string &$s): void { $s = "set" . $this->n; }
    public function ap(string &$s, string $t): void { $s .= $t; }
    public function boom(int &$x): void { $x = 77; throw new RuntimeException("boom"); }
}
abstract class B { abstract public function bump(int &$v): void; }
class B1 extends B { public function bump(int &$v): void { $v += 1; } }
class B2 extends B { public function bump(int &$v): void { $v += 10; } }
function mk(int $i): B { return $i % 2 ? new B1() : new B2(); }
function viaParam(C $c, int &$p): void { $c->inc($p); }
$x = 1;
$c = new C($x);
echo $x, "\n";
$c->inc($x); $c->inc($x);
echo $x, " ", $c->n, "\n";
$a = [1, 2, 3];
C::dbl($a);
echo implode(",", $a), "\n";
$s = "";
$c->setS($s);
echo $s, "\n";
$t = 0;
for ($i = 0; $i < 4; $i++) { mk($i)->bump($t); }
echo $t, "\n";
$arr = [5, 6];
$c->inc($arr[1]);
echo $arr[1], "\n";
$m = [[1, 2], [3, 4]];
$c->inc($m[1][0]);
echo $m[1][0], "\n";
$q = 5;
viaParam($c, $q);
echo $q, "\n";
$e = 0;
try { $c->boom($e); } catch (RuntimeException $ex) { echo $ex->getMessage(), " ", $e, "\n"; }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $str = "a" . $i;
    $c->ap($str, "b");
    $c->setS($str);
    $v = ["k" . $i];
    C::dbl($a);
    $o = new C($i);
    mk($i)->bump($i);
}
echo $str, " ", $i, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
