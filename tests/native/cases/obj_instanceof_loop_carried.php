<?php
// instanceof on a loop-carried local the front end types from its entry value (`$b = $acc; while ($b instanceof Acc) { $b = $b->array; }`): a class-id test, never a null test from the static type
abstract class N { }
final class Acc extends N { public function __construct(public N $array) {} }
final class Leaf extends N { public function __construct(public string $name) {} }
function root(?Acc $src): string
{
    if ($src === null) { return '-'; }
    $b = $src;
    $g = 0;
    while ($b instanceof Acc && $g < 16) { $b = $b->array; $g = $g + 1; }
    return $b instanceof Leaf ? $b->name : '?';
}
echo root(new Acc(new Acc(new Leaf('x')))), root(null), "\n";
