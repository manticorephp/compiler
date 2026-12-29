<?php
// A dynamic call hands an element of a by-value array param to a target that may take it by reference: the callee
// writes its own copy, never the caller's array.
function bumpRef(int &$a, int &$b): void { $a += 10; $b += 10; }
function sum(int $a, int $b): int { return $a + $b; }
function run(callable $f, array $ex): void { $r = $f($ex[0], $ex[1]); var_dump($r, $ex); }

$data = [1, 2];
run(fn(int $a, int $b): int => $a - $b, $data);
run('sum', $data);
run(function (int &$a, int &$b): void { $a += 100; $b += 100; }, $data);
run('bumpRef', $data);
var_dump($data);

// the same through a by-value capture (`use ($ex)`), in both shapes of array
function runCaptured(callable $f, array $ex): void {
    $g = static function () use ($f, $ex): void { $f($ex[0], $ex[1]); var_dump($ex); };
    $g();
    $g();
    var_dump($ex);
}
runCaptured('bumpRef', $data);
runCaptured('sum', $data);
var_dump($data);

// ... and a capture of a plain local (no array parameter around it)
function runLocal(callable $f, object $o): void {
    $ex = $o->items;
    $g = static function () use ($f, $ex): void { $f($ex[0], $ex[1]); var_dump($ex); };
    $g();
    $g();
    var_dump($ex, $o->items);
}
$o = new stdClass();
$o->items = [5, 6];
runLocal('bumpRef', $o);
runLocal('sum', $o);
