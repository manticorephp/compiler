<?php
// Invalid operand types raise php's TypeError, names from the runtime tags; `/` and `%` by zero raise DivisionByZeroError.
class P { public int $n = 1; }
function v(int $k): mixed {
    if ($k === 0) return "x";
    if ($k === 1) return [1];
    if ($k === 2) return new P();
    if ($k === 3) return null;
    if ($k === 4) return true;
    if ($k === 5) return 1.5;
    if ($k === 6) return 3;
    if ($k === 7) return "";
    if ($k === 8) return "12";
    return 0;
}
function op(mixed $a, mixed $b, int $k): mixed {
    try {
        if ($k === 0) return $a + $b;
        if ($k === 1) return $a - $b;
        if ($k === 2) return $a * $b;
        if ($k === 3) return $a / $b;
        return $a % $b;
    } catch (TypeError $e) {
        return "TE(" . $e->getMessage() . ")";
    } catch (DivisionByZeroError $e) {
        return "DZ(" . $e->getMessage() . ")";
    }
}
for ($i = 0; $i < 10; $i++) {
    for ($k = 0; $k < 5; $k++) {
        echo op(v($i), 2, $k), " ", op(4, v($i), $k), "\n";
    }
}
function neg(mixed $a): mixed { try { return -$a; } catch (TypeError $e) { return "TE(" . $e->getMessage() . ")"; } }
echo neg("abc"), " ", neg(null), " ", neg("7"), " ", neg(v(2)), "\n";
function g(mixed $v) { try { return $v + 1; } catch (TypeError $e) { return $e->getMessage(); } }
echo g(new P()), "\n";
