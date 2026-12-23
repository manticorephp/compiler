<?php
// A by-reference out parameter of a builtin or of a `&...$xs` pack is not written back when the callee is a run-time name on the LLVM backend.
// issue: #1036
function inc(int $by, &...$xs) { foreach ($xs as &$x) { $x += $by; } }
function call(mixed $f, array $how): void {
    $m = null; $a = 1; $b = 2;
    if ($how[0] === 'preg') { $f('/b(.)/', 'abc', $m); var_dump($m); } else { $f(10, $a, $b); echo $a, ' ', $b, "\n"; }
}
call('preg_match', ['preg']);
call('inc', ['inc']);
