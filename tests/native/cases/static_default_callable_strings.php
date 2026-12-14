<?php
class V {
    /** @var array<string, ?(callable(mixed): bool)> */
    protected static $validators = [
        'array' => 'is_array',
        'int' => 'is_int',
        'ctype' => [self::class, 'isDigits'],
        'pattern' => null,
    ];
    public static function isDigits(mixed $v): bool { return is_string($v) && ctype_digit($v); }
    public static function is(string $type, mixed $value): bool {
        $f = static::$validators[$type] ?? null;
        return $f !== null && $f($value);
    }
}
var_dump(V::is('array', []), V::is('int', 'x'), V::is('ctype', '123'), V::is('pattern', 1), V::is('none', 1));
