<?php
function g(int $a = PHP_INT_SIZE, $b = E_ALL, $c = 3) {}
function f(\ReflectionParameter $param): mixed {
    if ($param->isDefaultValueConstant()) {
        $const = $orig = $param->getDefaultValueConstantName() ?? throw new \LogicException('x');
        if (!defined($const)) {
            $const = substr((string) strrchr($const, '\\'), 1);
            if (!defined($const)) { throw new \Exception("Unable $orig"); }
        }
        return constant($const);
    }
    return $param->getDefaultValue();
}
foreach ((new ReflectionFunction('g'))->getParameters() as $p) { echo f($p), "\n"; }
