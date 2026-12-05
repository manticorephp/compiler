<?php
// set_exception_handler / restore_exception_handler: the top handler gets the uncaught exception after the
// unwound frames' destructors; the program then ends normally (exit 0) and the globals are destroyed after it.
class Q { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
function h1(Throwable $e): void { echo "h1: ", get_class($e), ": ", $e->getMessage(), "\n"; }
function h2(Throwable $e): void { echo "h2 must not run\n"; }
function f(): void { $l = new Q("local"); throw new RuntimeException("boom"); }
set_exception_handler('h1');
set_exception_handler('h2');
restore_exception_handler();
$g = new Q("global");
echo "before\n";
f();
echo "unreached\n";
