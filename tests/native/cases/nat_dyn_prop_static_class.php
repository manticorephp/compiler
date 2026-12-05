<?php
// a dynamic property name on a receiver of a known class dispatches over that class and its subclasses
class Base
{
    public int $x = 1;
}
class Child extends Base
{
    public int $y = 2;
}
final class Other
{
    public int $y = 99;
}
function put(Base $o, string $k, int $v): void
{
    $o->{$k} = $v;
}
function get(Base $o, string $k): int
{
    return $o->{$k};
}
$c = new Child();
put($c, 'y', 20);
put($c, 'x', 10);
echo get($c, 'x'), ' ', get($c, 'y'), "\n";
$s = new \stdClass();
$s->{'k' . (string)\strlen('abc')} = 'v';
echo \json_encode($s), ' ', (new Other())->y, "\n";
