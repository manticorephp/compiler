<?php
interface Shape { public static function sides(int $k): int; public function name(): string; }
final class Tri implements Shape {
    public static function sides(int $k): int { return 3 * $k; }
    public function name(): string { return 'tri'; }
}
final class Sq implements Shape {
    public static function sides(int $k): int { return 4 * $k; }
    public function name(): string { return 'sq'; }
}
final class One {
    public static function id(int $x): int { return $x + 1; }
}
function mk(int $i): Shape { echo "mk$i\n"; return $i % 2 === 0 ? new Tri() : new Sq(); }
function show(Shape $s): void { echo $s->name(), ' ', $s->sides(2), "\n"; }
show(new Tri());
show(new Sq());
echo mk(1)->sides(5), "\n";
$o = new One();
echo $o->id(41), "\n";
