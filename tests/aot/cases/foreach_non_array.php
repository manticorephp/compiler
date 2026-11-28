<?php
// foreach over a non-iterable: null walks nothing (php: a warning and a skip; #801 keeps null a no-op), any other
// scalar is php's warning text as a TypeError (warnings-are-exceptions; a difftest known divergence).
// Covers: a missing key probed to null, literal null, a `mixed` param holding null / array / scalar,
// typed scalars and key => value loops (by reference: foreach_non_array_byref).
$a = ["x" => 1];
$out = [];
foreach ($a["missing"] ?? null as $e) { $out[] = $e; }   // missing key -> null (a bare read throws, #718)
echo "undef: ", count($out), "\n";

$n = null;
foreach ($n as $e) { echo $e; }                  // literal null
echo "null done\n";

function pick(mixed $v): array { $r = []; foreach ($v as $x) { $r[] = $x; } return $r; }
function pickKv(mixed $v): int { $r = 0; foreach ($v as $k => $x) { $r++; } return $r; }
function typedStr(string $s): int { $r = 0; foreach ($s as $x) { $r++; } return $r; }
function typedInt(int $i): int { $r = 0; foreach ($i as $k => $x) { $r++; } return $r; }
echo "mixed-null: ", count(pick(null)), "\n";
echo "mixed-array: ", count(pick([1, 2, 3])), "\n";
foreach (['pick' => "str", 'pickKv' => 7, 'typedStr' => "abc", 'typedInt' => 3] as $f => $v) {
    try {
        $r = $f($v);
        echo $f, ": ", $r, "\n";
    } catch (TypeError $e) {
        echo $f, ": ", $e->getMessage(), "\n";
    }
}
try { echo count(pick(true)), "\n"; } catch (TypeError $e) { echo "bool: ", $e->getMessage(), "\n"; }
echo "end\n";
