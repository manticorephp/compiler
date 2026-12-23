<?php
// an array destructuring used as a value is not the source array (if/while condition is false)
$q = [[1, 2], [3, 0]];
$n = 0;
while ([$a, $b] = array_shift($q)) {
    $n += $a + $b;
}
echo "while: $n\n";
$x = [0];
if ([$c] = $x) {
    echo "if: true $c\n";
} else {
    echo "if: false\n";
}
$r = ([$d, $e] = [7, 0]);
var_dump($r);
$src = [5, 0];
$s = ([&$f, $g] = $src);
echo $s[0], " ", $s[1], " ", $f, " ", $g, "\n";
