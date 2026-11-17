<?php
// String cells: arithmetic on numeric strings (int vs float result), concat, comparison, echo.
function s(int $k): mixed {
    if ($k === 0) return "5";
    if ($k === 1) return " 2.5";
    if ($k === 2) return "1e3";
    if ($k === 3) return "-12 ";
    if ($k === 4) return "9223372036854775807";
    return "word";
}
for ($k = 0; $k < 5; $k++) {
    $v = s($k);
    echo $v + 1, " ", $v * 2, " ", $v - "3", " ", 10 / $v, " ", "[" . $v . "]", "\n";
}
$w = s(5);
echo $w . s(0) . "!", " ", strlen($w . "xy"), "\n";
echo s(0) + s(1), " ", s(0) * s(0), " ", s(4) + 1, "\n";
$acc = "";
for ($i = 0; $i < 3; $i++) { $acc = $acc . s($i) . ","; }
echo $acc, "\n";
