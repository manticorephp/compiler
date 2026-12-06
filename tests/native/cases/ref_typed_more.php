<?php
// Typed-property references: a bare `array` property, a global bound to a typed property (checked), `++` past
// PHP_INT_MAX through a typed int reference (php's message), a fractional float into an int one (php deprecates and
// truncates: an exception here).
class T { public int $i = 0; public array $a = [1]; public ?string $s = null; }
$t = new T();
$ra = &$t->a;
$ra[] = 2;
echo json_encode($t->a), "\n";
try {
    $ra = "x";
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$g = 5;
function bindG(T $t): void { global $g; $t->i = &$g; }
bindG($t);
$g = "7";
var_dump($t->i);
try {
    $g = "seven";
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$ri = &$t->i;
$ri = PHP_INT_MAX;
try {
    $ri++;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$ri = PHP_INT_MIN;
try {
    $ri--;
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
$ri = "12";
var_dump($t->i);
try {
    $ri = "1.5";
} catch (TypeError $e) {
    echo get_class($e), "\n";
}
try {
    $ri = 2.5;
} catch (TypeError $e) {
    echo get_class($e), "\n";
}
$ri = 3.0;
var_dump($t->i, $g);
