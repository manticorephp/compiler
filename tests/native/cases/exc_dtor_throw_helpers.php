<?php
// Throwing destructors reached through helpers: an object in a cell local, a cell property, a throw while a
// finally has an exception pending (chained as previous), and a recursion unwinding three throwing frames.
class D {
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; throw new RuntimeException("from " . $this->n); }
}
class Box { public mixed $v = null; public function __destruct() { echo "box dtor\n"; } }
function show(Throwable $e): void {
    echo "caught ", get_class($e), ": ", $e->getMessage(), "\n";
    $p = $e->getPrevious();
    while ($p !== null) { echo "  prev ", get_class($p), ": ", $p->getMessage(), "\n"; $p = $p->getPrevious(); }
}
function cell(int $k): void { $x = $k > 0 ? new D("cell") : 5; echo "cell body\n"; }
function cellMember(): void { $b = new Box(); $b->v = new D("in-box"); echo "cm body\n"; }
function inFinally(): void {
    try { throw new LogicException("pending"); }
    finally { $d = new D("fin"); unset($d); echo "unreached\n"; }
}
function deep(int $n): void { $d = new D("deep$n"); if ($n > 0) { deep($n - 1); } }
try { cell(1); } catch (Exception $e) { show($e); }
try { cellMember(); } catch (Exception $e) { show($e); }
try { inFinally(); } catch (Exception $e) { show($e); }
try { deep(2); } catch (Exception $e) { show($e); }
echo "end\n";
