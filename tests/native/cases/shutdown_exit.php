<?php
// exit() unwinds like php 8 (locals dropped, no catch, no finally), then the shutdown functions (in order, with
// their arguments, one registered while they run included), then the remaining destructors; status 3.
class D
{
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}
$d = new D("global");
register_shutdown_function(function () { echo "shutdown 1\n"; });
register_shutdown_function(function (string $a, int $b) { echo "shutdown 2 $a $b\n"; }, "x", 5);
function f(int $n): void
{
    $l = new D("local");
    register_shutdown_function('g');
    echo "in f\n";
    try {
        try {
            if ($n > 0) {
                exit($n);
            }
        } finally {
            echo "finally (never)\n";
        }
    } catch (Throwable $e) {
        echo "caught (never)\n";
    }
}
function g(): void
{
    echo "g\n";
    register_shutdown_function(function () { echo "nested\n"; });
}
echo "start\n";
f(3);
echo "not reached\n";
