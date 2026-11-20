<?php
class P { public $a = 1; protected $b = 2; private $c = 3;
  function vars() { return get_object_vars($this); } }
class Q extends P { private $d = 4; public $e = 5;
  function mine() { return get_object_vars($this); }
  function other(P $p) { return get_object_vars($p); } }
class Z { function look(object $o) { return get_object_vars($o); } }
print_r((new P)->vars()); print_r((new Q)->vars()); print_r((new Q)->mine());
print_r((new Q)->other(new P)); print_r((new Q)->other(new Q)); print_r((new Z)->look(new Q));
foreach ((new Q)->mine() as $k => $v) echo "$k=$v ";
echo "\n";
