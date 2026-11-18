<?php
// a foreach whose body arena-allocates (a string cast) over an EMPTY array, left by break or by its end: the
// arena mark must exist on every path to the exit (it used to be taken only when the loop ran)
function u(array $arr, int $flags = 2): array
{
    /** @var mixed[] $out */
    $out = [];
    foreach ($arr as $k => $v) {
        $dup = false;
        foreach ($out as $w) {
            if ($flags === 0) {
                if ($w == $v) { $dup = true; break; }
            } elseif ((string)$w === (string)$v) {
                $dup = true;
                break;
            }
        }
        if (!$dup) { $out[$k] = $v; }
    }
    return $out;
}
var_export(u(["b", "a", "b"], 0));
echo "\n";
var_export(u(["10", "1e1", "x"], 3));
echo "\n";
$n = 0;
foreach ([] as $e) { $n = $n + strlen((string)$e . "!"); }
/** @var int[] $none */
$none = [];
foreach ($none as $i) { $n = $n + strlen("v" . $i); }
echo $n, "\n";
