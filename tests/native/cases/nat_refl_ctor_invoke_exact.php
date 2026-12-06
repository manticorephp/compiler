<?php
// @nbe-openssl
class Base { public string $tag = ''; public function __construct(string $t) { $this->tag = 'base:' . $t; } }
class Sub extends Base { public function __construct(int $n, int $m) { parent::__construct((string)($n + $m)); $this->tag .= '+sub'; } }
class Other extends Base { public function __construct() { parent::__construct('o'); } }
$s = new Sub(1, 2);
echo $s->tag, "\n";
$names = ['Base', '__construct'];
$rm = new ReflectionMethod($names[0], $names[1]);
$rm->invoke($s, 'again');
echo $s->tag, "\n";
$o = new Other();
$rm->invoke($o, 'x');
echo $o->tag, "\n";
