<?php
foreach ([[1, 'a' => 2, 5 => 'x'], null, 5, 'str', 2.5, true] as $v) {
    $w = $v;
    settype($w, 'object');
    echo get_class($w), ' ', json_encode((array)$w), "\n";
}
$o = new ArrayObject([1]);
$p = $o;
settype($p, 'object');
var_dump($p === $o);
