<?php
// Destructors of foreach temporaries throw inside the try; a by-reference callee's argument temporaries are freed.
class D { function __construct(public string $n = '') {} function __destruct() { throw new Exception('dtor' . $this->n); } }
function mk() { return [new D('call')]; }
function lit() { try { foreach ([new D] as $v) { unset($v); return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } return 0; }
function call() { try { foreach (mk() as $v) { unset($v); return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } return 0; }
class It implements Iterator {
    private $i = 0;
    function __destruct() { throw new Exception('it'); }
    function current(): mixed { return 1; }
    function key(): mixed { return 0; }
    function next(): void { $this->i++; }
    function rewind(): void {}
    function valid(): bool { return $this->i < 1; }
}
class Agg implements IteratorAggregate { function getIterator(): Iterator { return new It; } }
function agg() { try { foreach (new Agg as $v) { return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } return 0; }
function local() { try { $x = new D('local'); return 1; } catch (Exception $e) { echo "inside\n"; return 2; } return 0; }
$cl = function () { try { foreach ([new D] as $v) { unset($v); return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } return 0; };
$y = 5;
$cl2 = function () use ($y) { try { foreach (new Agg as $v) { return $y; } } catch (Exception $e) { echo "inside\n"; return 2; } return 0; };
foreach (['lit', 'call', 'agg', 'local', $cl, $cl2] as $i => $f) {
    echo "-- $i\n";
    try { var_dump($f()); } catch (Exception $e) { echo "outer ", $e->getMessage(), "\n"; }
}

class P { public string $s = ''; }
function obj(int $i): P { $p = new P; $p->s = str_repeat("q", 40) . $i; return $p; }
function &pass(string $p) { return $p; }
function &prop(P $p) { return $p->s; }
class C {
    function &pass(string $p) { return $p; }
    function &prop(P $p) { return $p->s; }
    static function &spass(string $p) { return $p; }
    static function &sprop(P $p) { return $p->s; }
}
function run(string $k, \Closure $pass, \Closure $prop, C $c): void {
    $n = 0;
    $last = '';
    $start = memory_get_peak_usage();
    for ($i = 0; $i < 100000; $i++) {
        $a = "x$i";
        if ($k === 'fn') $last = pass($a . "z");
        elseif ($k === 'method') $last = $c->pass($a . "z");
        elseif ($k === 'static') $last = C::spass($a . "z");
        elseif ($k === 'closure') $last = $pass($a . "z");
        elseif ($k === 'fn-prop') $last = prop(obj($i));
        elseif ($k === 'method-prop') $last = $c->prop(obj($i));
        elseif ($k === 'static-prop') $last = C::sprop(obj($i));
        else $last = $prop(obj($i));
        $n += strlen($last);
    }
    echo $k, " ", $n, " ", $last, " ", memory_get_peak_usage() - $start < 4000000 ? "flat" : "grew", "\n";
}
$pass = function &(string $p) { return $p; };
$prop = function &(P $p) { return $p->s; };
foreach (['fn', 'method', 'static', 'closure', 'fn-prop', 'method-prop', 'static-prop', 'closure-prop'] as $k) run($k, $pass, $prop, new C);
