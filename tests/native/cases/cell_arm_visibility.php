<?php
// Inaccessible members behind one erased receiver: one arm per visibility outcome, the Error names the object's class.
class A
{
    private int $p = 1;
    protected int $q = 2;
    public int $r = 3;
    public static function inside(mixed $o, string $what): string { return probe($o, $what); }
}
class B extends A
{
    public static function inB(mixed $o, string $what): string { return probe($o, $what); }
}
class C
{
    private string $p = 'c';
    protected string $q = 'cq';
    public string $r = 'cr';
    public static function inC(mixed $o, string $what): string { return probe($o, $what); }
}
final class D
{
    private int $p = 5;
    public function __get(string $n): string { return "magic-get:$n"; }
    public function __set(string $n, mixed $v): void { echo "magic-set:$n\n"; }
    public function __isset(string $n): bool { return true; }
    public function __unset(string $n): void { echo "magic-unset:$n\n"; }
}
final class E extends A { private int $p = 9; protected int $q = 8; }

function probe(mixed $o, string $what): string
{
    try {
        switch ($what) {
            case 'p': if ($o instanceof B && !($o instanceof E)) { return 'B skipped (undefined, a warning in php)'; } return get_class($o) . ' p=' . var_export($o->p, true);
            case 'q': return get_class($o) . ' q=' . var_export($o->q, true);
            case 'r': return get_class($o) . ' r=' . var_export($o->r, true);
            case 'sp': $o->p = $o->p ?? 0; return get_class($o) . ' sp ok';
            case 'sq': $o->q = 7; return get_class($o) . ' sq ok';
            case 'ip': return get_class($o) . ' isset p=' . var_export(isset($o->p), true);
            case 'iq': return get_class($o) . ' isset q=' . var_export(isset($o->q), true);
            case 'up': unset($o->p); return get_class($o) . ' unset p ok';
            case 'uq': unset($o->q); return get_class($o) . ' unset q ok';
            case 'cp': return get_class($o) . ' p??=' . var_export($o->p ?? 'dflt', true);
        }
    } catch (Error $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
    return '?';
}
$objs = [new A, new B, new C, new D, new E];
foreach (['p', 'q', 'r', 'sq', 'ip', 'iq', 'up', 'uq', 'cp'] as $w) {
    echo "-- global $w\n";
    foreach ($objs as $o) { echo '  ', probe($o, $w), "\n"; }
}
foreach (['p', 'q', 'sq', 'ip', 'iq', 'up', 'cp'] as $w) {
    echo "-- in A $w\n";
    foreach ($objs as $o) { echo '  ', A::inside($o, $w), "\n"; }
    echo "-- in B $w\n";
    foreach ($objs as $o) { echo "  ", B::inB($o, $w), "\n"; }
    echo "-- in C $w\n";
    foreach ($objs as $o) { echo '  ', C::inC($o, $w), "\n"; }
}
