<?php
// foreach by reference over a non-iterable (null included) is php's warning text as a TypeError
// (warnings-are-exceptions; a difftest known divergence).
function pickRef(mixed $v): int { $r = 0; foreach ($v as &$x) { $r++; } return $r; }
function pickRefKv(mixed $v): int { $r = 0; foreach ($v as $k => &$x) { $x = $k; $r++; } return $r; }
try { $r = pickRef(null); echo "null: ", $r, "\n"; } catch (TypeError $e) { echo "null: ", $e->getMessage(), "\n"; }
echo "array: ", pickRef([1, 2]), "\n";
foreach ([1.5, "s", 3, false] as $v) {
    try {
        $r = pickRef($v);
        echo "walked ", $r, "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $r = pickRefKv($v);
        echo "walked ", $r, "\n";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
}
