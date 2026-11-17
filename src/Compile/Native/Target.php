<?php

namespace Compile\Native;

/**
 * The per-OS differences of the native backend, in one place (docs/design/native/elf.md).
 * Set once per compile by the driver; default is Darwin so every existing caller is unchanged.
 */
final class Target
{
    public static bool $linux = false;

    public static function linux(bool $on): void
    {
        self::$linux = $on;
    }

    /** Object-file name of a global symbol: Mach-O prefixes `_`, ELF does not. */
    public static function sym(string $name): string
    {
        return self::$linux ? $name : '_' . $name;
    }

    /** Darwin arm64 passes variadic arguments on the stack; AAPCS64 (Linux) passes them in registers. */
    public static function variadicOnStack(): bool
    {
        return !self::$linux;
    }

    /** getrusage ru_maxrss unit: bytes on Darwin, KiB on Linux. */
    public static function maxrssScale(): int
    {
        return self::$linux ? 1024 : 1;
    }
}
