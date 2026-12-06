<?php
// By-ref returns of an untyped by-ref parameter, stored through and read back.
function &keep(&$p) { return $p; }
function &bump(&$p) { $p = 9; return $p; }
class H {
    public $v = 1;
    public function &slot(&$p) { return $p; }
    public static function &sslot(&$p) { return $p; }
}
$q = 1;
$z = &keep($q);
$z = 7;
echo $q, "\n";
$w = 1;
$y = &bump($w);
$y = "s";
echo $w, "\n";
$a = [1, 2];
$r = &keep($a);
$r[] = 3;
echo count($a), "\n";
$h = new H;
$m = 5;
$k = &$h->slot($m);
$k = 6;
echo $m, "\n";
$n = 5;
$k2 = &H::sslot($n);
$k2 = "t";
echo $n, "\n";
