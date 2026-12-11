<?php
// Dynamic-name reads, isset and `??` on an untyped receiver go through shared helpers (class-tables.md phase 5):
// visibility from the calling scope, __get / __isset, readonly, hooks, virtual, bags, uninitialized, undefined.
interface HasId { }
class P implements HasId { public $a = 'pa'; public int $n = 1; protected $prot = 'pp'; private $priv = 'ppriv'; public ?string $nul = null;
    public function in(string $k): mixed { return $this->$k; }
    public function inIs(string $k): bool { return isset($this->$k); }
    public function inCo(string $k): mixed { return $this->$k ?? 'dflt'; } }
class Q extends P { public readonly int $ro; public int $un; public function __construct() { $this->ro = 7; } }
class H implements HasId { private string $raw = 'raw'; public string $up { get => strtoupper($this->raw); } public int $virt { get => 42; } }
class G implements HasId { public $real = 'r'; public function __get($k) { return "get:$k"; } public function __isset($k) { return $k === 'magic'; } }
#[AllowDynamicProperties] class D implements HasId { public $decl = 'd'; }
final class Other { public function peek(object $o, string $k): mixed { return $o->$k; } }
enum E: string implements HasId { case A = 'aa'; }

function rd($o, string $n) { return $o->$n; }
function isn($o, string $n): bool { return isset($o->$n); }
function co($o, string $n) { return $o->$n ?? 'dflt'; }
function chain($o, string $n, string $m) { return $o->$n->$m ?? 'chain-dflt'; }

set_error_handler(function (int $no, string $msg) { throw new ErrorException($msg); });
$d = new D; $d->extra = 'dyn';
$std = new stdClass; $std->x = 1; $std->nul = null;
$objs = ['P' => new P, 'Q' => new Q, 'H' => new H, 'G' => new G, 'D' => $d, 'std' => $std, 'E' => E::A];
$names = ['a', 'n', 'prot', 'priv', 'nul', 'ro', 'un', 'up', 'virt', 'real', 'magic', 'decl', 'extra', 'x', 'name', 'value', 'zz'];
foreach ($objs as $label => $o) {
    foreach ($names as $k) {
        try { $r = var_export(rd($o, $k), true); echo "$label->$k = $r\n"; } catch (Throwable $e) { echo "$label->$k ! ", $e->getMessage(), "\n"; }
        echo "  isset=", var_export(isn($o, $k), true), " co=";
        try { echo var_export(co($o, $k), true), "\n"; } catch (Throwable $e) { echo "! ", $e->getMessage(), "\n"; }
    }
}
$p = new Q;
foreach (['a', 'prot', 'priv', 'zz', 'un'] as $k) {
    try { $r = var_export($p->in($k), true); echo "in $k = $r\n"; } catch (Throwable $e) { echo "in $k ! ", $e->getMessage(), "\n"; }
    echo "  inIs=", var_export($p->inIs($k), true), " inCo=", var_export($p->inCo($k), true), "\n";
}
foreach (['a', 'prot', 'priv'] as $k) {
    try { $r = var_export((new Other)->peek($p, $k), true); echo "other $k = $r\n"; } catch (Throwable $e) { echo "other $k ! ", $e->getMessage(), "\n"; }
}
foreach ([null, 5, 'str', [1], 1.5, true] as $v) {
    try { $r = var_export(rd($v, "k"), true); echo "scalar $r\n"; } catch (Throwable $e) { echo "scalar ! ", $e->getMessage(), "\n"; }
    echo "  isset=", var_export(isn($v, 'k'), true), " co=", var_export(co($v, 'k'), true), "\n";
}
class W { public $inner; function __construct() { $this->inner = new P; } }
echo chain(new W, 'inner', 'a'), ' ', chain(new W, 'inner', 'zz'), ' ', chain(new P, 'a', 'b'), "\n";
$o = new P; $o->a = [1, 2]; $s = str_repeat('x', 3) . 'y';
echo json_encode(rd($o, 'a')), rd($o, 'n'), rd($o, 'a')[1], "\n";
for ($i = 0; $i < 3; $i++) { $t = rd($objs['G'], 'k' . $i); echo $t, ' '; }
echo "\n";
