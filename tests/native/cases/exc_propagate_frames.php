<?php
function f5(int $n): int { if ($n > 0) { throw new LogicException("deep " . $n); } return 1; }
function f4(int $n): int { return f5($n) + 1; }
function f3(int $n): int { $x = f4($n); return $x * 2; }
function f2(int $n): int { return f3($n) + f3(0); }
function f1(int $n): int { return f2($n) - 1; }
try {
    echo f1(0), "\n";
    echo f1(3), "\n";
    echo "unreached\n";
} catch (LogicException $e) {
    echo "caught ", $e->getMessage(), "\n";
}
echo "after\n";
