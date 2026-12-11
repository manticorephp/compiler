<?php
// `self::$cache[$k] ??= <array> + f()` : the arm is a statement list (the operand hoisted to a temp); its value must box as an array, not an int.
function cp(string $c): array|false { return ['P' => 'P']; }
class L {
    private static array $cache = [];
    public static function g(string $class): array {
        $h = self::$cache[$class] ??= [$class => $class] + cp($class);
        return $h;
    }
}
print_r(L::g('B'));
print_r(L::g('B'));
