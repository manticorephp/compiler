<?php
// Calls into functions that cannot throw get no check: the LIR fixpoint strips their chkexc.
function sq(int $x): int { return $x * $x; }
function add3(int $a, int $b, int $c): int { return $a + $b + sq($c); }
function maybe(int $x): int { if ($x < 0) { throw new InvalidArgumentException("neg"); } return $x; }
$s = 0;
for ($i = 0; $i < 3000000; $i++) {
    $s = ($s + add3($i, 1, $i & 7)) & 0xffffff;
}
echo $s, "\n";
try { echo maybe(3), maybe(-1), "\n"; } catch (InvalidArgumentException $e) { echo "|", $e->getMessage(), "\n"; }
