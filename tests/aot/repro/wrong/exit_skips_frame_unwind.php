<?php
// exit() inside a function runs the shutdown functions before the destructors of that frame's locals (php 8 unwinds the frames first).
// issue: #755
class D
{
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}
register_shutdown_function(function () { echo "shutdown\n"; });
function f(): void
{
    $l = new D("local");
    echo "in f\n";
    exit(0);
}
f();
