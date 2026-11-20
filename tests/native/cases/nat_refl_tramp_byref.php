<?php
// Reflection trampolines: a by-ref method slot fed `$a[0]` out of the trampoline's by-value args array copies that
// array on entry (VecCopyOnAssign sees the method's by-ref slot); a static method that returns nothing answers null.
class C {
    public function inc(int &$x, int $by = 1): int { $x += $by; return $x; }
    public static function app(array &$a, string $v): void { $a[] = $v; }
    public static function d() {}
}
$m = new ReflectionMethod('C', 'inc');
$n = 5;
$args = [&$n, 10];
echo $m->invokeArgs(new C, $args), "|$n\n";
$list = ['a'];
(new ReflectionMethod('C', 'app'))->invokeArgs(null, [&$list, 'b']);
echo implode(",", $list), "\n";
var_dump((new ReflectionMethod('C', 'd'))->invoke(null));
