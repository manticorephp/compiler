<?php
// Uncaught: the unwound frame's locals are destroyed before the fatal line, the globals after it (php's order).
class Q { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
function f(): void { $l = new Q("local"); throw new RuntimeException("boom"); }
$g = new Q("global");
f();
