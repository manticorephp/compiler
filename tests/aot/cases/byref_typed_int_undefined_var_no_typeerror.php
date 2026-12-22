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
