<?php
// Store / isset / unset / read of one property name over classes with different slot attributes (untyped, typed, nullable,
// uninitialized, readonly, hooked, typed-reference, bag, magic, redeclared, enum) behind ONE erased receiver per site:
// the arms of classes with an equal layout signature are shared, every other attribute must still decide its own arm.
class U { public $v = 1; }
class U2 { public $v = 1; }
class U3 extends U {}
class TI { public int $v = 1; }
class TI2 extends TI {}
class TIo extends TI { public int $v = 9; public int $pad = 0; }
class TS { public string $v = 's'; }
class TN { public ?int $v = null; }
class TF { public float $v = 1.5; }
class TA { public array $v = []; }
class TU { public int $v; }
class TUN { public ?int $v; }
class TUS { public string $pad = ''; public int $v; }
class RO { public function __construct(public readonly int $v = 3) {} }
class ROU { public readonly int $v; public function init(int $x): void { $this->v = $x; } }
class ROC { public function __construct(public readonly array $v = [1]) {} }
class HK
{
    private int $b = 0;
    public int $v { get => $this->b * 2; set => $this->b = $value + 1; }
}
class HKG { public int $v { get => 7; } }
class TR { public int $v = 0; }
class PV { private int $v = 4; }
class PR { protected int $v = 4; }
#[AllowDynamicProperties]
class BG { public int $pad = 0; }
class MG
{
    public function __get(string $n): mixed { return "get:$n"; }
    public function __set(string $n, mixed $v): void { echo "  set:$n=", json_encode($v), "\n"; }
    public function __isset(string $n): bool { return true; }
    public function __unset(string $n): void { echo "  unset:$n\n"; }
}
enum En: int { case A = 1; public const v = 1; }
final class Fin { public int|string $v = 0; }
final class Nul { public ?string $v = null; }

$tr = new TR;
$ref = &$tr->v;
$ref = 5;

function put(mixed $o, mixed $x): void { $o->v = $x; }
function got(mixed $o): mixed { return $o->v; }
function maybe(mixed $o): mixed { return $o->v ?? 'N'; }
function has(mixed $o): bool { return isset($o->v); }
function drop(mixed $o): void { unset($o->v); }

function desc(mixed $x): string { return get_debug_type($x) . ':' . json_encode($x); }

$mk = [
    'U' => fn() => new U, 'U2' => fn() => new U2, 'U3' => fn() => new U3, 'TI' => fn() => new TI, 'TI2' => fn() => new TI2, 'TIo' => fn() => new TIo, 'TS' => fn() => new TS,
    'TN' => fn() => new TN, 'TF' => fn() => new TF, 'TA' => fn() => new TA, 'TU' => fn() => new TU, 'TUN' => fn() => new TUN,
    'TUS' => fn() => new TUS, 'RO' => fn() => new RO, 'ROU' => fn() => new ROU, 'ROC' => fn() => new ROC, 'HK' => fn() => new HK,
    'TR' => fn() => $tr, 'PV' => fn() => new PV, 'PR' => fn() => new PR, 'BG' => fn() => new BG,
    'MG' => fn() => new MG, 'En' => fn() => En::A, 'Fin' => fn() => new Fin, 'Nul' => fn() => new Nul,
];
$plain = ['TU' => 1, 'TUN' => 1, 'TUS' => 1, 'ROU' => 1, 'PV' => 1, 'PR' => 1];
// (#878: a wrong-typed store into ?T skips the check; #879: readonly beats the type check in php) those classes take valid values only
$only = ["TN" => [5, null], "TUN" => [5, null], "RO" => [5], "ROU" => [5], "ROC" => [[1]],
    "HK" => [5, '7', 2.0, true], "TR" => [5, '7', 2.0, true], "Fin" => [5, '7', 'abc']];
// (#880: hook / virtual / union / readonly-unset texts; #879) no unset round for those
$nodrop = ['HK' => 1, 'ROU' => 1, 'ROC' => 1, 'RO' => 1];
$vals = [5, '7', 'abc', 2.0, null, true, [1], 'x1'];
foreach ($mk as $n => $f) {
    echo "== $n\n";
    $o = $f();
    if ($n !== 'HK') { // (#880: isset of a hooked property)
    echo ' isset=', var_export(has($o), true), ' ??=', desc(maybe($o)), "\n";
    if (isset($plain[$n]) || has($o)) {
        try { echo ' read=', desc(got($o)), "\n"; } catch (Error $e) { echo ' read ', get_class($e), ': ', $e->getMessage(), "\n"; }
    }
    }
    foreach ($only[$n] ?? $vals as $v) {
        try {
            put($f(), $v);
            $o = $f();
            put($o, $v);
            echo ' put ', desc($v), ' -> ', desc(maybe($o)), "\n";
        } catch (Error $e) {
            echo ' put ', desc($v), ' ', get_class($e), ': ', $e->getMessage(), "\n";
        }
    }
    if ($n === 'ROU') {
        $o = $f();
        $o->init(8);
        echo ' init -> ', desc(maybe($o)), "\n";
        try { put($o, 9); } catch (Error $e) { echo ' put ', $e->getMessage(), "\n"; }
    }
    if (isset($nodrop[$n])) { continue; }
    $o = $f();
    try { drop($o); echo ' unset ok isset=', var_export(has($o), true), ' ??=', desc(maybe($o)), "\n"; }
    catch (Error $e) { echo ' unset ', get_class($e), ': ', $e->getMessage(), "\n"; }
    try { put($o, 3); echo ' reput -> ', desc(maybe($o)), "\n"; }
    catch (Error $e) { echo ' reput ', get_class($e), ': ', $e->getMessage(), "\n"; }
}
