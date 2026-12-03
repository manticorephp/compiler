<?php
// An untyped __isset result is judged by PHP truthiness: '0' is false.
abstract class Base { public int $w = 0; }
final class Z extends Base {
    public function __get($k) { echo "GET\n"; return 'v'; }
    public function __isset($k) { return '0'; }
}
final class O extends Base {
    public function __get($k) { return 'v'; }
    public function __isset($k) { return 'yes'; }
}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new Z(), new O()];
$k = name('q', $argc);
var_dump(isset($objs[0]->$k));
var_dump($objs[0]->$k ?? 'dflt');
var_dump(isset($objs[1]->$k));
var_dump($objs[1]->$k ?? 'dflt');
