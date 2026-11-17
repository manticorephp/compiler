<?php
// A destructor that throws at scope exit skips the other locals' destructors (they run at shutdown) and loses the chain.
// issue: #750
class D {
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; throw new RuntimeException("from " . $this->n); }
}
class Quiet { public function __destruct() { echo "quiet\n"; } }
function two(): void { $a = new D("a"); $q = new Quiet(); $b = new D("b"); echo "body\n"; }
try { two(); } catch (Exception $e) {
    echo "caught ", $e->getMessage(), "\n";
    $p = $e->getPrevious();
    echo $p === null ? "no previous\n" : "previous " . $p->getMessage() . "\n";
}
echo "end\n";
