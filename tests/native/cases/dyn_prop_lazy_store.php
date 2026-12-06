<?php
// @nbe-rounds
// A dynamic-name store into lazy ghosts: classes of one hierarchy share one arm (same slot, same init bit), the
// store starts the initializer when the slot's bit is clear; a class with its own offset keeps its own arm.
class B { public string $name = ''; public int $n; public ?array $opts; function __construct() { echo "ctor\n"; } }
class C1 extends B { public int $extra; }
class C2 extends B { public string $other = 'x'; public int $n2; }
class D { public int $z; public string $name = 'd'; }
function setIt(object $o, string $k, mixed $v): void { $o->$k = $v; }

$g1 = (new ReflectionClass(C1::class))->newLazyGhost(function (C1 $o) { echo "init c1\n"; $o->n = 1; $o->extra = 2; });
setIt($g1, 'n', 5);
var_dump($g1->n, $g1->extra);

$g2 = (new ReflectionClass(C2::class))->newLazyGhost(function (C2 $o) { echo "init c2\n"; $o->n = 10; $o->n2 = 20; });
setIt($g2, 'name', 'zed');
var_dump($g2->name, $g2->n, $g2->n2);

$g3 = (new ReflectionClass(D::class))->newLazyGhost(function (D $o) { echo "init d\n"; $o->z = 3; });
setIt($g3, 'name', 'dd');
var_dump($g3->z, $g3->name);

$plain = new C1;
setIt($plain, 'extra', 7);
setIt($plain, 'opts', [1]);
var_dump($plain->extra, $plain->opts);
try {
    setIt($plain, 'n', 'nope');
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
try {
    setIt($g2, 'n2', []);
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
