<?php
// A dynamic property passed by reference: any receiver, evaluated once; hooks raise; a throwing callee keeps the write.
class O { public string $t = "t"; public mixed $m = "m"; public $u = "u"; public ?O $o = null; }
class H { public string $h = "x" { get => $this->h; set => $value . "!"; } public readonly mixed $r; function __construct() { $this->r = 1; } }
class W { public O $o; function __construct() { $this->o = new O; }
    function go(string $n): void { gen($this->o->$n); gen($this->o->$n); echo $this->o->$n, "\n"; } }
function gen(string &$s): void { $s .= str_repeat("z", 8); }
function add(array &$a): void { $a[] = "n"; }
function inc(mixed &$v): void { $v .= "1"; }
function pick(string &$s, string $other): void { $s .= $other; }
function thr(string &$s): void { $s = str_repeat("y", 8); throw new Exception("x"); }
function thrm(mixed &$v): void { $v = str_repeat("w", 8); throw new Exception("x"); }
function arr(array $xs, string $n): void { gen($xs[0]->$n); gen($xs[0]->$n); echo $xs[0]->$n, "\n"; }
function hooks($o, string $n): void { try { inc($o->$n); echo "no\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; } }
function throwing(O $o): void {
    foreach (['t', 'm'] as $n) {
        if ($n === 't') { try { thr($o->$n); } catch (Exception $x) {} }
        try { thrm($o->$n); } catch (Exception $x) {}
    }
    try { thr($o->o->t); } catch (Exception $x) {}
}
arr([new O], 't');
(new W)->go('t'); (new W)->go('u');
$o = new O; $n = 't'; pick($o->$n, $n = 'u'); echo $o->t, " ", $o->u, "\n";
foreach (['h', 'r'] as $n) { hooks(new H, $n); }
$h = new H; $n = 'h'; try { inc($h->$n); echo "no\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; } echo $h->h, "\n";
function thrErased($e, string $n) { try { thr($e->$n); } catch (Exception $x) {} echo $e->$n, "\n"; }
thrErased(new O, 't');
$o = new O; $n = 't'; try { thr($o->$n); } catch (Exception $e) {} $j = str_repeat("j", 8); echo $o->t, "\n";
$n = 'm'; try { thrm($o->$n); } catch (Exception $e) {} $j = str_repeat("k", 8); echo $o->m, "\n";
function loop(int $c): void { $o = new O; $o->o = new O; for ($i = 0; $i < $c; $i++) { throwing($o); } echo $o->t, $o->m, "\n"; }
loop(1000); $m0 = memory_get_peak_usage(); loop(100000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
