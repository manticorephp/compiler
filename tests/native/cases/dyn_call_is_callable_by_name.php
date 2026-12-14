<?php
final class R {
    private const VF = ['array' => 'is_array', 'bool' => 'is_bool', 'callable' => 'is_callable', 'float' => 'is_float', 'int' => 'is_int', 'iterable' => 'is_iterable', 'null' => 'is_null', 'object' => 'is_object', 'resource' => 'is_resource', 'scalar' => 'is_scalar', 'string' => 'is_string', 'countable' => 'is_countable'];
    public static function check(string $type, mixed $value): bool { return isset(self::VF[$type]) ? self::VF[$type]($value) : $value instanceof $type; }
}
foreach (['array', 'callable', 'iterable', 'string', 'countable', 'scalar', 'resource', 'object'] as $t) {
    echo $t, ' ', (int)R::check($t, 'strlen'), (int)R::check($t, [1]), (int)R::check($t, fn() => 1), "\n";
}
$f = 'is_callable'; echo (int)$f('strlen'), "\n";
