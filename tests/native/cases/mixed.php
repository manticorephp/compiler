<?php
function label(float $v): string
{
    if ($v < 0.0) {
        return "neg";
    }
    $s = "v=" . $v;
    if ($v > 100.0) {
        return $s . "!";
    }
    return $s;
}
function mandel(float $cx, float $cy, int $max): int
{
    $x = 0.0;
    $y = 0.0;
    $i = 0;
    while ($i < $max && $x * $x + $y * $y <= 4.0) {
        $t = $x * $x - $y * $y + $cx;
        $y = 2.0 * $x * $y + $cy;
        $x = $t;
        $i++;
    }
    return $i;
}
function row(float $cy): string
{
    $line = "";
    for ($px = 0; $px < 40; $px++) {
        $n = mandel(-2.0 + $px * 0.0625, $cy, 50);
        $line = $line . ($n >= 50 ? "#" : ($n > 10 ? "+" : "."));
    }
    return $line;
}
echo label(-1.0), " ", label(2.5), " ", label(1000.0), "\n";
for ($r = 0; $r < 12; $r++) {
    echo row(-1.2 + $r * 0.2), "\n";
}
$sum = 0.0;
$names = "";
for ($i = 1; $i <= 10; $i++) {
    if ($i % 3 === 0) {
        continue;
    }
    if ($i > 8) {
        break;
    }
    $sum = $sum + 1.0 / $i;
    $names = $names . "[" . $i . "]";
}
echo $sum, " ", $names, "\n";
