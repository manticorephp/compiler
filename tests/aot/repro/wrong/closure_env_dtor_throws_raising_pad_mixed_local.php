<?php
// A destructor throwing while an exception unwinds a closure that holds a sometimes-owned local loses the exception chain and fails at shutdown on the LLVM backend.
// issue: #1051
class K {}
class D { function __construct(private string $n) {} function __destruct() { throw new Exception('dtor ' . $this->n); } }
function make(K|D $keep) {
    $d = new D('env');
    return function (bool $own) use ($d, $keep) {
        global $g;
        $x = $keep;
        if ($own) $x = new D('local');
        $g = null;
        throw new LogicException('body');
    };
}
$k = new K;
$g = make($k);
try { $g(true); } catch (Exception $e) { for (; $e !== null; $e = $e->getPrevious()) echo get_class($e), ' ', $e->getMessage(), "\n"; }
echo "end\n";
