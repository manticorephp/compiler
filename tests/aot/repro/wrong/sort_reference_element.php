<?php
// sort() drops the reference of an array element: a write through the reference no longer reaches the sorted array.
// issue: #893
$r = ['pear', 'apple', 'fig', 'kiwi'];
$ref = &$r[1];
sort($r, SORT_STRING);
$ref = 'ZZZ';
echo json_encode($r), "\n";
