<?php
// `$o->$name` store / unset over a cell receiver through the property-name table
// (docs/design/native/name-tables.md, stage 2): visibility from global code, the declaring class, a subclass and an
// unrelated class; private shadowing; __get / __set / __isset / __unset; dynamic properties with and without a bag;
// readonly; typed uninitialized; references; unset then read; stdClass.
// @nbe-ptab-all

interface Shape {}
class Base implements Shape
{
    public $pub = 'p';
    protected $prot = 'pr';
    private $priv = 'base-priv';
    public int $typed;
    public ?int $nint = null;
    public float $fl = 1.5;
    public bool $flag = true;
    public ?string $ns = null;
    public string $s = 'str';
    public array $arr = [1, 2];
    public ?Shape $peer = null;
    public readonly int $ro;

    public function __construct() { $this->ro = 5; }
    public static function rd(mixed $o, string $n): string { return Probe::rd($o, $n); }
    public static function rdHere(mixed $o, string $n): string
    {
        try { return var_export($o->$n, true); } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
    public static function hasHere(mixed $o, string $n): string { return isset($o->$n) ? 'Y' : 'N'; }
    public static function qHere(mixed $o, string $n): string { return var_export($o->$n ?? 'dflt', true); }
    public static function setHere(mixed $o, string $n, mixed $v): string
    {
        try { $o->$n = $v; return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
    public static function unsetHere(mixed $o, string $n): string
    {
        try { unset($o->$n); return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
}
class Kid extends Base
{
    private $priv = 'kid-priv';
    public $own = 'own';
    public static function rdKid(mixed $o, string $n): string
    {
        try { return var_export($o->$n, true); } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
    public static function hasKid(mixed $o, string $n): string { return isset($o->$n) ? 'Y' : 'N'; }
    public static function setKid(mixed $o, string $n, mixed $v): string
    {
        try { $o->$n = $v; return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
}
class Fresh extends Base
{
    public function __construct() {}
}
class Magic
{
    private $hidden = 'h';
    public $vis = 'v';
    public function __get($n) { return 'get:' . $n; }
    public function __isset($n) { return $n === 'm' || $n === 'hidden'; }
    public function __set($n, $v) { echo 'set:', $n, '=', \is_scalar($v) ? $v : \gettype($v), "\n"; }
    public function __unset($n) { echo 'unset:', $n, "\n"; }
}
#[\AllowDynamicProperties]
class Dyn
{
    public $a = 1;
}
final class Probe
{
    public static function rd(mixed $o, string $n): string
    {
        try { return var_export($o->$n, true); } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
    public static function has(mixed $o, string $n): string { return isset($o->$n) ? 'Y' : 'N'; }
    public static function q(mixed $o, string $n): string { return var_export($o->$n ?? 'dflt', true); }
    public static function set(mixed $o, string $n, mixed $v): string
    {
        try { $o->$n = $v; return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
    public static function del(mixed $o, string $n): string
    {
        try { unset($o->$n); return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
}
function grd(mixed $o, string $n): string
{
    try { return var_export($o->$n, true); } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
}
function ghas(mixed $o, string $n): string { return isset($o->$n) ? 'Y' : 'N'; }
function gq(mixed $o, string $n): string { return var_export($o->$n ?? 'dflt', true); }
function gset(mixed $o, string $n, mixed $v): string
{
    try { $o->$n = $v; return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
}
function gdel(mixed $o, string $n): string
{
    try { unset($o->$n); return 'ok'; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
}

$k = new Kid();
$b = new Base();
$f = new Fresh();
$m = new Magic();
$d = new Dyn();
$std = new \stdClass();
$std->x = 'sx';
/** @var array<string, mixed> $objs */
$objs = ['kid' => $k, 'base' => $b, 'fresh' => $f, 'magic' => $m, 'dyn' => $d, 'std' => $std];
$names = ['pub', 'prot', 'priv', 'typed', 'nint', 'fl', 'flag', 'ns', 's', 'arr', 'peer', 'ro', 'own', 'hidden', 'vis', 'm', 'a', 'x', 'nope'];

echo "== store\n";
echo gset($k, 'pub', 'P2'), ' ', grd($k, 'pub'), "\n";
echo gset($k, 'typed', '42'), ' ', grd($k, 'typed'), "\n";
echo gset($k, 'typed', 'abc'), "\n";
echo gset($k, 'fl', 3), ' ', grd($k, 'fl'), "\n";
echo gset($k, 'ns', null), ' ', grd($k, 'ns'), "\n";
echo gset($k, 'arr', 'no'), "\n";
echo gset($k, 'peer', $b), ' ', \get_class($k->peer), "\n";
echo gset($k, 'peer', $m), "\n";
echo gset($k, 'prot', 1), ' | ', Base::setHere($k, 'prot', 'pr2'), ' ', Base::rdHere($k, 'prot'), "\n";
echo gset($k, 'priv', 1), ' | ', Kid::setKid($k, 'priv', 'kp2'), ' ', Kid::rdKid($k, 'priv'), "\n";
echo gset($k, 'ro', 9), ' | ', Base::setHere($k, 'ro', 9), "\n";
echo Base::setHere($f, 'ro', 7), ' ', grd($f, 'ro'), ' | ', Base::setHere($f, 'ro', 8), "\n";
echo gset($m, 'vis', 'v2'), ' ', grd($m, 'vis'), "\n";
echo gset($m, 'hidden', 'h2'), "\n";
echo gset($m, 'fresh', [1]), "\n";
echo gset($d, 'a', 2), ' ', gset($d, 'made', 'mm'), ' ', grd($d, 'made'), ' ', gq($d, 'made'), ' ', ghas($d, 'made'), "\n";
echo gset($std, 'y', 'sy'), ' ', grd($std, 'y'), ' ', Probe::set($std, 'x', 'sx2'), ' ', Probe::rd($std, 'x'), "\n";
echo "== unset\n";
echo gdel($k, 'pub'), ' ', ghas($k, 'pub'), ' ', gq($k, 'pub'), "\n";
echo gdel($k, 'typed'), ' ', grd($k, 'typed'), ' ', ghas($k, 'typed'), "\n";
echo gdel($k, 'prot'), ' | ', Base::unsetHere($b, 'prot'), ' ', Base::hasHere($b, 'prot'), "\n";
echo gdel($k, 'ro'), ' | ', Base::unsetHere($k, 'ro'), "\n";
echo gdel($m, 'vis'), ' ', gdel($m, 'hidden'), ' ', gdel($m, 'zz'), "\n";
echo gdel($d, 'made'), ' ', ghas($d, 'made'), ' ', gdel($std, 'x'), ' ', ghas($std, 'x'), ' ', gdel($b, 'nope'), "\n";
echo "== references\n";
$r = &$b->pub;
$r = 'by-ref';
echo grd($b, 'pub'), ' ', Probe::rd($b, 'pub'), "\n";
echo gset($b, 'pub', 'via-name'), ' ', $r, "\n";
$n = 'nint';
$b->$n = 7;
$o2 = $objs['base'];
echo grd($o2, 'nint'), ' ', ghas($o2, 'nint'), "\n";
echo "== non-objects\n";
echo ghas(null, 'x'), ' ', gq(5, 'x'), "\n";
echo gset(null, 'x', 1), "\n";
