<?php
// @native
function thrower(int $x): int { throw new RuntimeException("t$x"); }
function show(Throwable $e): void {
    foreach ($e->getTrace() as $fr) { echo ($fr['class'] ?? ''), ($fr['type'] ?? ''), (str_starts_with($fr['function'], '{closure') ? '{closure}' : $fr['function']), "\n"; }
    echo "--\n";
}
$f = function (int $x): int { return thrower($x); };
try { $f(1); } catch (RuntimeException $e) { show($e); }
try { array_map(fn(int $x): int => thrower($x), [2]); } catch (RuntimeException $e) { show($e); }
