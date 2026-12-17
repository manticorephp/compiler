<?php
// A reference follows its element when sort() changes its index.
$items = ['pear', 'apple', 'fig', 'kiwi'];
$ref = &$items[1];
$before = $items;
sort($items, SORT_STRING);
$ref = 'ZZZ';
$after = $items;
$items[1] = 'plum';
echo json_encode($items), "\n";
echo json_encode($before), "\n";
echo json_encode($after), "\n";

$sparse = ['keep' => 'pear', 4 => 'apple', 8 => 'fig', 'end' => 'kiwi'];
$sparseRef = &$sparse[4];
sort($sparse, SORT_STRING);
$sparseRef = 'ZZZ';
echo json_encode($sparse), "\n";

$ints = [8, 2, 4, 1, 2];
$intRef = &$ints[1];
sort($ints);
$intRef = 99;
echo json_encode($ints), "\n";
