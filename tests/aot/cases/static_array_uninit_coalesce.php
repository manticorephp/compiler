<?php
// An array static with no default reads unset under ??= (a lazy init: symfony ProgressIndicator).
final class PI {
    private static array $formatters;
    private static function init(): array { echo "init\n"; return ['a' => fn () => 'A', 'b' => fn () => 'B']; }
    public static function get(string $name): ?callable
    {
        self::$formatters ??= self::init();
        return self::$formatters[$name] ?? null;
    }
}
echo (PI::get('a'))(), ' ', PI::get('x') === null ? 'null' : 'set', ' ', (PI::get('b'))(), "\n";
