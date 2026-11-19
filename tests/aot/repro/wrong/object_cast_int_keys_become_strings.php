<?php
// (object) of an array with integer keys keeps them as integers: foreach yields int keys and var_export prints them unquoted (php: string property names)
// issue: #770
$o = (object)['1' => 2, 'x' => 3];
var_export($o);
echo "\n";
foreach ($o as $k => $v) {
    var_dump($k);
}
$j = json_decode('{"0":1,"x":2}');
foreach ($j as $k => $v) {
    var_dump($k);
}
