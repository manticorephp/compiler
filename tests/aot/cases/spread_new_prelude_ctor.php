<?php
final class Greeter { public function hello(string $who): string { return 'hi ' . $who; } }
$callable = [new Greeter(), 'hello'];
$rm = method_exists(...$callable) ? new \ReflectionMethod(...$callable) : null;
echo $rm->getName(), ' ', $rm->class, "\n";
echo $rm->invoke($callable[0], 'there'), "\n";
$args = ['Greeter', 'hello'];
echo (new \ReflectionMethod(...$args))->getNumberOfParameters(), "\n";
