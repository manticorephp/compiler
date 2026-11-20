<?php
// ReflectionFunction of a closure: parameters, invoke, used variables, the bound $this
// @nbe-openssl
class Host
{
    public function __construct(public int $v = 4) {}
    public function make(): Closure { $k = 'kk'; return function (int $a) use ($k) { return $this->v + $a; }; }
}
$f = function (int $a, string $b = 'x'): int { return $a; };
$r = new ReflectionFunction($f);
echo $r->getNumberOfParameters(), ' ', $r->getNumberOfRequiredParameters(), "\n";
echo $r->getParameters()[1]->getName(), "\n";
echo $r->invoke(7), "\n";
var_dump($r->getClosureThis());
$n = 3;
$s = 'str';
$g = function () use ($n, $s) { return $n; };
var_dump((new ReflectionFunction($g))->getClosureUsedVariables());
$h = (new Host(9))->make();
$rh = new ReflectionFunction($h);
echo get_class($rh->getClosureThis()), ' ', $rh->getClosureThis()->v, "\n";
var_dump($rh->getClosureUsedVariables());
echo $rh->invoke(1), "\n";
