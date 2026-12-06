<?php
// line / file / trace of exceptions: the `new` site's line, the source file, getTraceAsString through
// functions, an instance and a static method; a raise site's line. Traces are compared against strings
// built from __FILE__ (the path differs per checkout). php's trace also lists args; these frames have none.
function thrower(): void {
    throw new RuntimeException("bad");
}
function mid(): void { thrower(); }
class K { public function m(): void { mid(); } public static function s(): void { (new K)->m(); } }
try {
    K::s();
} catch (RuntimeException $e) {
    echo $e->getLine(), "\n";
    echo $e->getFile() === __FILE__ ? "file ok\n" : "file bad\n";
    $f = __FILE__;
    $want = "#0 " . $f . "(8): thrower()\n#1 " . $f . "(9): mid()\n#2 " . $f . "(9): K->m()\n#3 " . $f . "(11): K::s()\n#4 {main}";
    echo $e->getTraceAsString() === $want ? "trace ok\n" : "trace bad:\n" . $e->getTraceAsString() . "\n";
}
$e = new LogicException("x");
echo $e->getLine(), " ", $e->getTraceAsString(), "\n";
function dz(int $z): int { return intdiv(1, $z); }
try { echo dz(0); } catch (DivisionByZeroError $e) { echo $e->getLine(), " ", $e->getMessage(), "\n"; }
function deep(int $n): int { if ($n === 0) { throw new LogicException("deep"); } return deep($n - 1) + 1; }
try { deep(5000); } catch (LogicException $e) { echo strlen($e->getTraceAsString()) > 0 ? "deep ok\n" : "deep bad\n"; }
