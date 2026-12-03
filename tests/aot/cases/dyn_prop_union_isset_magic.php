<?php
// isset() / ?? on a dynamic name that no declared slot matches asks the runtime
// class's __isset, not __get: a class with __get alone is unset, and a
// __get behind a false __isset is never run.
abstract class Base { public int $w = 0; }
final class A extends Base {}
final class M extends Base {
    public function __get(string $k): mixed { echo "M::__get\n"; return 'value'; }
    public function __isset(string $k): bool { return false; }
}
final class N extends Base {
    public function __get(string $k): mixed { return 'v'; }
    public function __isset(string $k): bool { return true; }
}
final class G extends Base {
    public function __get(string $k): mixed { echo "G::__get\n"; return 'g'; }
}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new A(), new M(), new N(), new G()];
$k = name('zz', $argc);
var_dump(isset($objs[1]->$k));
var_dump($objs[1]->$k ?? 'dflt');
var_dump(isset($objs[2]->$k));
var_dump($objs[2]->$k ?? 'dflt');
var_dump(isset($objs[3]->$k));
var_dump($objs[3]->$k ?? 'dflt');
var_dump(isset($objs[0]->$k));
