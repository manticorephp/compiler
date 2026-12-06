<?php
class Lost extends Exception {}
class Other extends Exception {}
function run(callable $f): string {
    $ok = false;
    $log = '';
    try {
        $f();
        $ok = true;
    } catch (Lost $lost) {
        throw $lost;
    } finally {
        $log = (!isset($lost) && !$ok) ? 'rollback' : 'keep';
    }
    return $log;
}
echo run(fn () => 1), "\n";
foreach ([new Lost('a'), new Other('b')] as $e) {
    try { echo run(function () use ($e) { throw $e; }), "\n"; } catch (Exception $x) { echo get_class($x), "\n"; }
}
