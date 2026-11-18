<?php
// Reading a property off an erased (mixed) receiver that holds null or a scalar SIGSEGVs instead of throwing Error.
// issue: #754
final class A { public string $name = 'a'; public string $only = 'o'; }
final class B { public string $name = 'b'; }
function rd(mixed $o, string $which): string
{
    try {
        return $which === 'name' ? (string)$o->name : (string)$o->only;
    } catch (\Error $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
}
foreach ([new A(), new B(), null, 5, 's', true, false, 1.5, [1]] as $v) {
    echo rd($v, 'name'), "\n";
}
foreach ([new A(), null, 7] as $v) {
    echo rd($v, 'only'), "\n";
}
