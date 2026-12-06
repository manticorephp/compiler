<?php
// a null cell into a `?array` static (`self::$s = $on ? $leaves : null`) is the static's null, not a TypeError
final class P {
    /** @var ?array<string, bool> */
    private static ?array $leaves = null;
    public static function set(bool $on, array $l): void { self::$leaves = $on ? $l : null; }
    public static function show(): string { $a = self::$leaves; return $a === null ? 'null' : (string)\count($a); }
}
P::set(true, ['a' => true, 'b' => false]);
echo P::show(), "\n";
P::set(false, ['a' => true]);
echo P::show(), "\n";
