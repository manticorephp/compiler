<?php
// An undefined variable passed to a typed by-reference int parameter raises no TypeError (php: null given).
function f(int &$s): int { $s = 5; return 1; }
function n(?int &$s): void { var_dump($s); $s = 5; }
class C
{
    public function m(int &$s): void { $s = 5; }
    public static function sm(int &$s): void { $s = 5; }
}
function msg(TypeError $e): string { return preg_replace('/^\{closure[^}]*\}|, called.*/', '', $e->getMessage()); }
function t(): void
{
    try { f($st); echo "no error ", $st, "\n"; } catch (TypeError $e) { echo msg($e), "\n"; }
    var_dump(isset($st), $st ?? 'unset');
    try { (new C())->m($m); } catch (TypeError $e) { echo msg($e), "\n"; }
    var_dump($m);
    try { C::sm($sm); } catch (TypeError $e) { echo msg($e), "\n"; }
    var_dump($sm);
    $c = function (int &$s) { $s = 5; };
    try { $c($cv); } catch (TypeError $e) { echo msg($e), "\n"; }
    var_dump($cv);
    n($ns);
    var_dump($ns);
}
t();
try { f($top); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
var_dump($top);
// an implicitly nullable typed parameter takes the null
function mx(): mixed { return 2; }
$imp = function (int &$p = null) { $p = 7; };
$a = [null];
$imp($a[0]);
var_dump($a[0]);
$m = mx();
$imp($m);
var_dump($m);
// a null default takes null, every other wrong type is still refused
function ms(): mixed { return 'abc'; }
$imp2 = function (int &$p = null) {};
$m = ms();
try { $imp2($m); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
var_dump($m);
$s = [ms()];
try { $imp2($s[0]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
var_dump($s[0]);
