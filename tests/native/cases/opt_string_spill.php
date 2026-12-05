<?php
// String concat in loops with many values live across runtime calls: callee-saved and spilled
// strings, ints and floats; refcounts must survive the allocator's moves.
function tag(string $s, int $i, float $f): string
{
    return "<" . $s . ":" . $i . ":" . $f . ">";
}
function build(int $n): string
{
    $a = "a";
    $b = "bb";
    $c = "ccc";
    $d = "dddd";
    $e = "eeeee";
    $i1 = 1;
    $i2 = 2;
    $i3 = 3;
    $i4 = 4;
    $i5 = 5;
    $i6 = 6;
    $i7 = 7;
    $i8 = 8;
    $i9 = 9;
    $i10 = 10;
    $i11 = 11;
    $f1 = 0.5;
    $f2 = 1.5;
    $f3 = 2.5;
    $f4 = 3.5;
    $f5 = 4.5;
    $f6 = 5.5;
    $f7 = 6.5;
    $f8 = 7.5;
    $f9 = 8.5;
    $out = "";
    for ($k = 0; $k < $n; $k++) {
        $out = $out . tag($a, $i1 + $k, $f1) . $b . $i2 . $c . $f2;
        $a = $a . $e;
        $i1 = $i1 + $i3 * $i4 - $i5;
        $f1 = $f1 * $f3 + $f4 - $f5;
        $i2 = $i2 + $i6 + $i7 + $i8 + $i9 + $i10 + $i11;
        $f2 = $f2 + $f6 + $f7 + $f8 + $f9;
        $e = strtoupper($d) . $k;
    }
    return $out . "|" . $a . "|" . $b . $c . $d . $e . "|" . ($i1 + $i2 + $i3 + $i4 + $i5 + $i6 + $i7 + $i8 + $i9 + $i10 + $i11)
        . "|" . ($f1 + $f2 + $f3 + $f4 + $f5 + $f6 + $f7 + $f8 + $f9);
}
echo build(4), "\n";
echo strlen(build(200)), "\n";
$acc = "";
for ($i = 0; $i < 50; $i++) {
    $acc = $acc . str_repeat("-", $i % 3) . $i;
}
echo $acc, " ", strlen($acc), "\n";
