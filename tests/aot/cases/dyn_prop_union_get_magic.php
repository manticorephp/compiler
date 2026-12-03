<?php
// A dynamic-name read on a class-union receiver must reach the object's own
// __get (or its dynamic bag) for a name no declared slot matches, not answer
// the zero the result slot was seeded with (read back as float(0)).
abstract class Base { public int $w = 0; }
final class A extends Base { public int $w = 3; }
final class M extends Base { public function __get(string $k): mixed { return 'magic:' . $k; } }
#[AllowDynamicProperties]
final class D extends Base {}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$d = new D();
$d->zz = 'bag';
$objs = [new A(), new M(), $d];
$k = name('zz', $argc);
$w = name('w', $argc);
var_dump($objs[1]->$k);
var_dump($objs[2]->$k);
var_dump($objs[0]->$w);
var_dump($objs[1]->$w);
foreach ($objs as $o) {
    if ($o instanceof A) { continue; }
    echo $o->$k, "\n";
}
// The same miss on a true class-union receiver (`obj<M>|obj<A>`).
$u = $argc > 0 ? new M() : new A();
var_dump($u->$k);
