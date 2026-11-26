<?php
// in_array over an int list: four words per trip in one test, the tail one by one
for ($len = 0; $len < 10; $len++) {
    $a = [];
    for ($i = 0; $i < $len; $i++) { $a[] = $i * 3; }
    $line = '';
    for ($q = -1; $q < 3 * $len + 2; $q++) {
        $line .= in_array($q, $a, true) ? '1' : '0';
        $line .= in_array($q, $a) ? '1' : '0';
    }
    echo $len, ' ', $line, "\n";
}
$h = ['x' => 5, 'y' => 9, 'z' => 13, 'w' => 2, 'v' => 77];
var_dump(in_array(77, $h, true), in_array(3, $h, true), in_array(2, $h));
