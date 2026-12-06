<?php
// array callables of instance methods take by-ref arguments
class C {
    public int $n = 0;
    public function set(&$v) { $v = "set" . $this->n; }
    public static function st(&$v) { $v = [1]; }
}
$o = new C();
$o->n = 3;
$i = 1;
[$o, 'set']($i);
var_dump($i);
$cb = [$o, 'set'];
$j = 2.5;
$cb($j);
var_dump($j);
$k = 4;
['C', 'st']($k);
var_dump($k);
$m = 5;
$cb2 = 'C::st';
$cb2($m);
var_dump($m);
$args = [7];
$p = 8;
call_user_func_array($cb, [&$p]);
var_dump($p);
function viaParam(callable $f) { $z = 10; $f($z); var_dump($z); }
viaParam([$o, 'set']);
viaParam($cb);
