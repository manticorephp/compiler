<?php
final class A { public ?string $name = 'a'; public $u = 'uu'; }
final class B { public ?string $name = null; }
function m(mixed $o): void
{
    echo $o->name ?? 'dflt', ' ', isset($o->name) ? 'set' : 'unset', ' ', $o->nope ?? 'np', ' ', isset($o->u) ? 'u' : '-', "\n";
}
foreach ([new A(), new B(), null, 5, 's', true, 1.5, [1]] as $v) { m($v); }
$x = new stdClass(); $x->name = 'std';
m($x);
function n(?A $a): void { echo $a->name ?? 'd', ' ', isset($a->name) ? 's' : 'u', "\n"; }
n(new A()); n(null);
