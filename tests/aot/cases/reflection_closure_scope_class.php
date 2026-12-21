<?php
// ReflectionFunction::getClosureScopeClass(): the bound class of a closure, typed so a captured result's methods resolve
class Svc {
    public function mk(): \Closure { return function (string $n) { return $n . '1'; }; }
}
function scopeName(\Closure $c): string
{
    $reflection = new \ReflectionFunction($c);
    if (!$class = $reflection->getClosureScopeClass()) {
        return 'none';
    }
    return \implode(',', \array_map(static function (string $n) use ($class, $reflection) {
        return $n . '@' . $class->getName() . '/' . ($reflection->isClosure() ? 'c' : 'f');
    }, ['a', 'b']));
}
echo scopeName((new Svc())->mk()), "\n";
echo scopeName(static fn() => 1), "\n";
$cc = (new ReflectionFunction((new Svc())->mk()))->getClosureCalledClass();
echo $cc === null ? 'null' : $cc->getName(), "\n";
