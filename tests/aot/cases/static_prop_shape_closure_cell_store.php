<?php
final class R
{
    /** @var array<class-string, array{get: \Closure, set: \Closure}> */
    public static array $acc = [];
}
function setit(mixed $v): void { R::$acc = $v; }
setit(['X' => ['get' => fn() => 'g', 'set' => fn() => 's']]);
echo (R::$acc['X']['get'])(), (R::$acc['X']['set'])(), "\n";
$rp = new \ReflectionProperty(R::class, 'acc');
$rp->setValue(null, ['Y' => ['get' => fn() => 'G', 'set' => fn() => 'S']]);
echo (R::$acc['Y']['get'])(), "\n";
