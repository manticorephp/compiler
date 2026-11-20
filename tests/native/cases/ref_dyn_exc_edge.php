<?php
// A dynamic by-ref target writes, then throws: the write is the variable's on the exception edge too: a big int, a denormal float; a write of another class raises the retype TypeError chained to the pending exception.
$fs = [
    function (&$x) { $x = PHP_INT_MAX - 3; throw new RuntimeException('big'); },
    function (&$x) { $x = 1.0e-310; throw new RuntimeException('denormal'); },
    function (&$x) { $x = "str"; throw new RuntimeException('retype'); },
];
function viaParam(array $fs, int $w, int &$p): void
{
    $f = $fs[$w];
    try { $f($p); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
}
function run(array $fs): void
{
    $f = $fs[0];
    $ints = [1, 2];
    try { $f($ints[0]); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    var_dump($ints[0]);
    $g = $fs[1];
    $fl = [1.5];
    try { $g($fl[0]); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    var_dump($fl[0] > 0.0 && $fl[0] < 1.0e-300);
    $i = 3;
    viaParam($fs, 0, $i);
    var_dump($i);
    $h = $fs[2];
    try {
        $h($ints[1]);
    } catch (TypeError $e) {
        echo get_class($e), ' ', get_class($e->getPrevious()), ' ', $e->getPrevious()->getMessage(), "\n";
    } catch (RuntimeException $e) {
        echo $e->getMessage(), "\n";
        var_dump($ints[1]);
    }
}
run($fs);
