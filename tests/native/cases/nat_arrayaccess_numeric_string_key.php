<?php
// An ArrayAccess object gets a numeric-string offset as written; only an array canonicalises it.
class A implements ArrayAccess {
    public function offsetSet(mixed $o, mixed $v): void { var_dump($o); }
    public function offsetGet(mixed $o): mixed { var_dump($o); return null; }
    public function offsetExists(mixed $o): bool { var_dump($o); return false; }
    public function offsetUnset(mixed $o): void { var_dump($o); }
}
$a = new A;
$a['1'] = 1;
$a[1] = 2;
$x = $a['7'];
var_dump(isset($a['3']));
unset($a['4']);
$arr = [];
$arr['1'] = 'x';
var_dump(array_keys($arr));
