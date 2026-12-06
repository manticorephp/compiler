<?php
// a void method call as an operand of `&&` / `||` / `if` (TagAwareAdapter::reset: `$p instanceof R && $p->reset()`)
interface Resettable { public function reset(): void; }
class Pool implements Resettable { public int $n = 0; public function reset(): void { $this->n++; echo "reset\n"; } }
class Plain {}
function go(object $p): void {
    $p instanceof Resettable && $p->reset();
    if ($p instanceof Resettable && $p->reset()) { echo "never\n"; }
    $r = $p instanceof Resettable || false;
    var_dump($r, $p instanceof Resettable ? ($p->reset() || true) : null);
}
go(new Pool); go(new Plain);
