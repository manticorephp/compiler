<?php
// Native: a method argument that reassigns the receiver's variable passes the int argument as its raw cell word
function erase(mixed $v): mixed { return $v; }
final class Acc
{
    public function add(int $k): int { return $k + 1; }
}
$a = [erase(new Acc())];
echo $a[0]->add($a = 5), "\n";
$c = erase(new Acc());
echo $c->add($c = 6), "\n";
