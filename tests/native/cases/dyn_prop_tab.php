<?php
// `$o->$name` read / quiet read / isset over a cell receiver through the property-name table (stores: dyn_prop_tab_store)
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

echo "== read\n";
$base = ['pub', 'prot', 'priv', 'typed', 'nint', 'fl', 'flag', 'ns', 's', 'arr', 'peer', 'ro'];
foreach ($objs as $on => $o) {
    foreach ($names as $n) {
        $decl = match (true) {
            $o instanceof Kid => [...$base, 'own'],
            $o instanceof Fresh => \array_diff($base, ['priv']),
            $o instanceof Base => $base,
            $o instanceof Magic => ['hidden', 'vis', 'm', 'nope'],
            $o instanceof Dyn => ['a'],
            default => ['x'],
        };
        if (!\in_array($n, $decl, true)) {
            continue;
        }
        echo $on, '->', $n, ': g ', grd($o, $n), ' | probe ', Probe::rd($o, $n), ' | base ', Base::rdHere($o, $n), ' | kid ', Kid::rdKid($o, $n), "\n";
    }
}
echo "== isset / ??\n";
foreach ($objs as $on => $o) {
    $line = $on . ':';
    foreach ($names as $n) {
        $line .= ' ' . $n . '=' . ghas($o, $n) . Probe::has($o, $n) . Base::hasHere($o, $n) . Kid::hasKid($o, $n);
    }
    echo $line, "\n";
    foreach (['typed', 'ns', 'prot', 'nope', 'm', 'hidden'] as $n) {
        echo '  ', $n, ' ?? ', gq($o, $n), ' ', Base::qHere($o, $n), "\n";
    }
}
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
