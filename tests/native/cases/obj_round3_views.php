<?php
// Object views: a `?string` slot's null is null (get_object_vars / (array) / json_encode / foreach), and integer
// property names are strings to foreach / var_export (#770) on stdClass, json_decode objects and bags.
class Row { public ?string $note = null; public ?string $t = "x"; public ?int $i = null; public string $s = ''; }
$r = new Row;
var_dump(get_object_vars($r));
var_dump((array)$r);
echo json_encode($r), "\n";
foreach ($r as $k => $v) { var_dump($k, $v); }
$r->note = 'n';
echo json_encode($r), "\n";

$o = (object)['1' => 2, 'x' => 3];
var_export($o); echo "\n";
foreach ($o as $k => $v) { var_dump($k); }
var_dump(get_object_vars($o), (array)$o, json_encode($o));
var_dump($o->{'1'});
$o->{'5'} = 6; $o->{'05'} = 7;
foreach ($o as $k => $v) { var_dump($k); }
var_dump($o->{'5'}, array_keys(get_object_vars($o)));
$j = json_decode('{"0":1,"x":2}');
foreach ($j as $k => $v) { var_dump($k); }
foreach ($j as $k => $v) { var_dump($k); }
var_export($j); echo "\n";
$p = json_decode('{"0":1,"1":2}');
foreach ($p as $k => $v) { var_dump($k); }
var_export($p); echo "\n";
$arr = json_decode('[5,6]');
foreach ($arr as $k => $v) { var_dump($k); }
#[AllowDynamicProperties]
class D { public $a = 1; }
$d = new D; $d->{'3'} = 4;
foreach ($d as $k => $v) { var_dump($k); }
var_export($d); echo "\n";
