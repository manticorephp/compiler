<?php
abstract class A { abstract public function getLoader(): int; public function ok(): int { return 5; } }
class A2 extends A { public function getLoader(): int { return 2; } }
class B { public static function getLoader(): int { return 1; } }
$a2 = new A2; echo $a2->getLoader(), $a2->ok(), "\n";
foreach (get_declared_classes() as $class) {
    if ($class === 'B' && $class::getLoader() === 1) { echo "found\n"; }
}
foreach (['A', 'B'] as $class) {
    try { echo $class::getLoader(), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
}
