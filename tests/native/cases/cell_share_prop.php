<?php
// Out-of-line cell switches, property kinds (class-tables phase 3, stdlib.md §83): `$c->p`, `$c->p ?? d`, isset($c->p) and
// unset($c->p) over an erased receiver are shared helpers per (member, quiet, scope). 26 classes (public, typed, private,
// protected, uninitialized, readonly, hooked, magic, dynamic) behind `mixed` receivers in functions of different scopes:
// every value, Error text, line and visibility decision is php's.
$log = [];
function lg(string $s): void { global $log; $log[] = $s; }
class P0 { public $a = 'a0'; public int $n = 0; private $sec = 's0'; protected $pro = 'p0'; public ?string $u; public array $arr = [0]; }
class P1 { public $b = 'b1'; public $a = 1; protected $sec = 's1'; public int $pro = 1; public ?int $u = null; public $obj; function __construct() { $this->obj = new P0; } }
class P2 { public string $a = 'z2'; private $n = 'priv2'; public $sec = 'pub2'; public $pro = 'pro2'; public readonly int $u; function __construct() { $this->u = 2; } }
class P3 { public $a; public $n = 1.5; function __get($k) { return "magic3:$k"; } function __isset($k) { return true; } function __unset($k) { lg('unset' . $k . '3'); } private $sec = 'm3'; }
class P4 { public $a = 'a4'; public int $n = 4; private $sec = 's4'; protected $pro = 'p4'; public ?string $u; public array $arr = [4]; }
class P5 { public $b = 'b5'; public $a = 5; protected $sec = 's5'; public int $pro = 5; public ?int $u = null; public $obj; function __construct() { $this->obj = new P0; } }
class P6 { public string $a = 'z6'; private $n = 'priv6'; public $sec = 'pub6'; public $pro = 'pro6'; public readonly int $u; function __construct() { $this->u = 6; } }
class P7 { public $a; public $n = 1.5; function __get($k) { return "magic7:$k"; } function __isset($k) { return true; } function __unset($k) { lg('unset' . $k . '7'); } private $sec = 'm7'; }
class P8 { public $a = 'a8'; public int $n = 8; private $sec = 's8'; protected $pro = 'p8'; public ?string $u; public array $arr = [8]; }
class P9 { public $b = 'b9'; public $a = 9; protected $sec = 's9'; public int $pro = 9; public ?int $u = null; public $obj; function __construct() { $this->obj = new P0; } }
class P10 { public string $a = 'z10'; private $n = 'priv10'; public $sec = 'pub10'; public $pro = 'pro10'; public readonly int $u; function __construct() { $this->u = 10; } }
class P11 { public $a; public $n = 1.5; function __get($k) { return "magic11:$k"; } function __isset($k) { return true; } function __unset($k) { lg('unset' . $k . '11'); } private $sec = 'm11'; }
class P12 { public $a = 'a12'; public int $n = 12; private $sec = 's12'; protected $pro = 'p12'; public ?string $u; public array $arr = [12]; }
class P13 { public $b = 'b13'; public $a = 13; protected $sec = 's13'; public int $pro = 13; public ?int $u = null; public $obj; function __construct() { $this->obj = new P0; } }
class P14 { public string $a = 'z14'; private $n = 'priv14'; public $sec = 'pub14'; public $pro = 'pro14'; public readonly int $u; function __construct() { $this->u = 14; } }
class P15 { public $a; public $n = 1.5; function __get($k) { return "magic15:$k"; } function __isset($k) { return true; } function __unset($k) { lg('unset' . $k . '15'); } private $sec = 'm15'; }
class Hooked { public string $a { get => 'hooked-a'; } public int $n = 7 { set => $value * 2; } private $sec = 'hs'; }
class Fin { public function __construct(public readonly string $a = 'fin', public readonly int $n = 3) {} }
#[AllowDynamicProperties] class Bag { public $a = 'bag'; }
enum E: string { case X = 'x'; case Y = 'y'; }
enum U { case One; }
class Child extends P0 { public $a = 'child'; }
class Priv { private $a = 'priv-a'; public function show(mixed $o): string { try { return json_encode($o->a); } catch (Error $e) { return $e->getMessage(); } } }
class Other { private $a = 'other-a'; public function show(mixed $o): string { try { return json_encode($o->a); } catch (Error $e) { return $e->getMessage(); } } }
function rd(mixed $o, string $label, array $names): void
{
    foreach ($names as $p) {
        // (a name per call site: the helper is keyed by the property)
        try {
            $v = match ($p) {
                'a' => $o->a, 'n' => $o->n, 'sec' => $o->sec, 'pro' => $o->pro, 'u' => $o->u, 'b' => $o->b, 'arr' => $o->arr,
                'name' => $o->name, 'value' => $o->value,
            };
            echo $label, '.', $p, ' = ', json_encode($v), "\n";
        } catch (Error $e) {
            echo $label, '.', $p, ' ! ', $e->getMessage(), ' @', $e->getLine(), "\n";
        }
    }
}
function qu(mixed $o, string $label): void
{
    echo $label, ' ?? ', json_encode([$o->a ?? 'd', $o->n ?? 'd', $o->sec ?? 'd', $o->pro ?? 'd', $o->u ?? 'd', $o->b ?? 'd', $o->nope ?? 'd', $o->obj->a ?? 'd', $o->obj->zz ?? 'd']), "\n";
    echo $label, ' isset ', json_encode([isset($o->a), isset($o->n), isset($o->sec), isset($o->pro), isset($o->u), isset($o->b), isset($o->nope), isset($o->obj->a), isset($o->obj->zz)]), "\n";
}
function un(mixed $o, string $label): void
{
    foreach (['a', 'n', 'sec', 'b'] as $p) {
        try {
            match ($p) { 'a' => (function () use ($o) { unset($o->a); })(), 'n' => (function () use ($o) { unset($o->n); })(), 'sec' => (function () use ($o) { unset($o->sec); })(), 'b' => (function () use ($o) { unset($o->b); })() };
        } catch (Error $e) {
            echo $label, ' unset ', $p, ' ! ', $e->getMessage(), "\n";
        }
    }
}
$objs = [];
for ($i = 0; $i < 16; $i++) { $c = "P$i"; $objs["P$i"] = new $c; }
$objs['Hooked'] = new Hooked; $objs['Fin'] = new Fin; $objs['Bag'] = new Bag; $objs['Child'] = new Child; $objs['std'] = (object)['a' => 'std', 'b' => null];
function names(string $l): array
{
    return match (true) {
        $l === 'Hooked' => ['a', 'n', 'sec'], $l === 'Fin' => ['a', 'n'], $l === 'Bag' => ['a'], $l === 'std' => ['a', 'b'],
        $l === 'Child' => ['a', 'n', 'pro', 'u', 'arr'],
        (int)substr($l, 1) % 4 === 0 => ['a', 'n', 'sec', 'pro', 'u', 'arr'], (int)substr($l, 1) % 4 === 1 => ['b', 'a', 'sec', 'pro', 'u'],
        (int)substr($l, 1) % 4 === 2 => ['a', 'n', 'sec', 'pro', 'u'], default => ['a', 'n', 'sec', 'b'],
    };
}
foreach ($objs as $l => $o) { rd($o, $l, names($l)); if ($l !== 'Hooked') { qu($o, $l); } }
foreach ([E::X, E::Y, U::One, null, 5, 'str', [1], 1.5, true] as $i => $o) { qu($o, 'v' . $i); }
rd(E::X, 'E::X', ['name', 'value']); rd(E::Y, 'E::Y', ['value', 'name']); rd(U::One, 'U::One', ['name']);
// scopes: the same read from class Priv, class Other and the global scope
$pr = new Priv; $ot = new Other;
foreach ([$pr, $ot, new P0, new P2] as $o) { echo $pr->show($o), ' | ', $ot->show($o), "\n"; }
// unset (clones: the objects are shared)
foreach ($objs as $l => $o) { if (!in_array($l, ['Hooked', 'Fin'], true)) { un(clone $o, $l); } }
function un2(mixed $m): void { unset($m->zzz); echo isset($m->zzz) ? 'set' : 'unset', "\n"; }
un2(new P3);
echo implode(',', $log), "\n";
function inGen(mixed $o): Generator { yield $o->a ?? 'd'; yield isset($o->n) ? 'y' : 'n'; }
foreach ($objs as $o) { foreach (inGen($o) as $v) { echo json_encode($v), ','; } }
echo "\n";
// holds: a read result outlives its statement as php's does
class Dt { function __destruct() { lg('~dt'); } }
class Hold { public $d; public $e = 1; function __construct() { $this->d = new Dt; } }
function keep(mixed $o): void { $x = $o->d; echo "kept\n"; $o->d = null; echo "dropped holder\n"; $x = null; echo "released\n"; }
keep(new Hold);
function viaTrace(mixed $o): mixed { return $o->sec; }
function frames(Throwable $e): string { $r = ''; foreach ($e->getTrace() as $t) { $r .= ($t['class'] ?? '') . ($t['type'] ?? '') . $t['function'] . '@' . $t['line'] . ' '; } return $r; }
try { viaTrace(new P0); } catch (Error $e) { echo $e->getMessage(), ' @', $e->getLine(), ' ', frames($e), "\n"; }
echo implode(',', $log), "\n";
