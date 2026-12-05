<?php
// `$o->$name = &$local;` over a dynamic name lowers to a call of a shared helper taking the local by reference:
// the property and the local stay aliases, from functions, methods and closures, foreach-by-ref variables included.
#[AllowDynamicProperties]
class A { public $x = 0; public int $n = 1; }
#[AllowDynamicProperties]
class B { public $x = 'b'; private $secret = 's'; public function bind(string $k, &$v): void { $this->$k = &$v; } public function secret() { return $this->secret; } }

function bindref(object $o, string $k, &$v): void { $o->$k = &$v; }
function bindany($o, $k, &$v): void { $o->$k = &$v; }

$a = new A; $b = new B; $loc = 5;
bindref($a, 'x', $loc);
$loc = 7; echo $a->x, "\n";
$a->x = 9; echo $loc, "\n";
bindref($a, 'dyn', $loc);
$loc = 11; echo $a->dyn, ' ', $a->x, "\n";
$b->bind('x', $loc); $loc = 12; echo $b->x, "\n";
$b->bind('secret', $loc); $loc = 13; echo $b->secret(), "\n";

$hyd = static function (array &$props, object $o): void {
    foreach ($props as $name => &$value) {
        $o->$name = $value;
        $o->$name = &$value;
    }
};
$props = ['x' => 1, 'dyn' => 2];
$o = new A;
$hyd($props, $o);
$props['x'] = 100; $props['dyn'] = 200;
echo $o->x, ' ', $o->dyn, "\n";
$o->x = 'viaobj';
echo $props['x'], "\n";

$bound = Closure::bind(static function (array &$props, object $o): void {
    foreach ($props as $name => &$value) {
        $o->$name = &$value;
    }
}, null, B::class);
$p2 = ['x' => 'one', 'secret' => 'two'];
$o2 = new B;
$bound($p2, $o2);
$p2['secret'] = 'three';
echo $o2->x, ' ', $o2->secret(), "\n";

try {
    $n = 'n';
    $z = 'str';
    bindref($a, $n, $z);
    echo $a->n, "\n";
} catch (TypeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try {
    $nul = null;
    bindany($nul, "x", $loc);
} catch (Error $e) { echo get_class($e), "\n"; }
