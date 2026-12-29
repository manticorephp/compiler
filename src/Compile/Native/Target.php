<?php

namespace Compile\Native;

/**
 * The per-OS and per-architecture differences of the native backend, in one place
 * (docs/design/native/elf.md, docs/design/native/amd64.md). Set once per compile by the driver;
 * default is Darwin arm64 so every existing caller is unchanged.
 */
final class Target
{
    public static bool $linux = false;
    public static bool $x64 = false;

    public static function linux(bool $on): void
    {
        self::$linux = $on;
    }

    public static function x64(bool $on): void
    {
        self::$x64 = $on;
    }

    /**
     * Prefix of an external symbol an `#[Ffi\\Weak]` binding references: a weak undefined symbol, 0 when no linked library
     * has it (an older ICU).
     */
    public const WEAK = 'weak:';

    /** `$sym` without {@see WEAK}. */
    public static function plain(string $sym): string
    {
        return \str_starts_with($sym, self::WEAK) ? \substr($sym, \strlen(self::WEAK)) : $sym;
    }

    /** Object-file name of a global symbol: Mach-O prefixes `_`, ELF does not. */
    public static function sym(string $name): string
    {
        $name = self::plain($name);
        return self::$linux ? $name : '_' . $name;
    }

    /** Darwin arm64 passes variadic arguments on the stack; AAPCS64 (Linux) and SysV (x86_64) pass them in registers. */
    public static function variadicOnStack(): bool
    {
        return !self::$linux && !self::$x64;
    }

    /** libc's per-thread errno accessor (`int *`): glibc / musl `__errno_location`, Darwin `__error`. */
    public static function errnoFn(): string
    {
        return self::$linux ? '__errno_location' : '__error';
    }

    /** libc's `FILE *` globals stdin, stdout, stderr: glibc / musl name them so, Darwin `__stdinp` …. @return string[] */
    public static function stdioSyms(): array
    {
        return self::$linux ? ['stdin', 'stdout', 'stderr'] : ['__stdinp', '__stdoutp', '__stderrp'];
    }

    /** CLOCK_MONOTONIC: 1 on Linux, 6 on Darwin. */
    public static function clockMonotonic(): int
    {
        return self::$linux ? 1 : 6;
    }

    /** 100 ms in the echo tick's clock units: ns, but mach ticks (24 MHz) on Darwin arm64. */
    public static function out100ms(): int
    {
        return self::$linux || self::$x64 ? 100000000 : 2400000;
    }

    /**
     * Does the target's libc lack C symbol `$sym`? Only the OS-specific ones `#[Ffi\\Weak]` bindings name: their callers
     * test the OS first (io_poll's backends, the signal watch), so a call the target cannot link is never reached.
     */
    public static function lacks(string $sym): bool
    {
        return \in_array($sym, self::$linux ? ['kqueue', 'kevent', '__error', 'malloc_zone_statistics'] : ['epoll_create1', 'epoll_ctl', 'epoll_wait', 'signalfd', 'sendfile64', '__errno_location'], true);
    }

    /**
     * The C symbol to reference for `$sym`. musl links no `sendfile64` (the native object's reference is strong), and on
     * 64-bit Linux `sendfile` is the same function on both libcs.
     */
    public static function linkName(string $sym): string
    {
        return self::$linux && $sym === 'sendfile64' ? 'sendfile' : $sym;
    }

    public static function encoder(): CodeEncoder
    {
        if (self::$x64) {
            return new X64\Encoder();
        }
        return new Arm64\Encoder();
    }

    /**
     * `Inst[]` + data → assembly text for `cc -c`.
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     * @param array<string, array<int, string>> $relocs
     */
    public static function asm(array $functions, array $data, array $bss, array $ptrData, array $rwData, array $relocs): string
    {
        if (self::$x64) {
            return X64\AsmText::render($functions, $data, $bss, $ptrData, $rwData, $relocs);
        }
        return Arm64\AsmText::render($functions, $data, $bss, $ptrData, $rwData, $relocs);
    }

    /** Mach-O header cputype. */
    public static function machoCpuType(): int
    {
        return self::$x64 ? 0x01000007 : 0x0100000C;
    }

    /** Mach-O header cpusubtype (x86_64: CPU_SUBTYPE_X86_64_ALL). */
    public static function machoCpuSubtype(): int
    {
        return self::$x64 ? 3 : 0;
    }

    /** Mach-O __text alignment, log2. */
    public static function machoTextAlign(): int
    {
        return self::$x64 ? 4 : 2;
    }

    /**
     * Mach-O relocation_info word bits (type, pcrel, length = 2) of an encoder {@see Reloc} type; extern is
     * added by the writer. x86_64: BRANCH (call rel32) and SIGNED (rip-relative disp32), both pc-relative.
     */
    public static function machoReloc(int $type): int
    {
        if (self::$x64) {
            $mt = $type === Reloc::X64_BRANCH ? 2 : 1;
            return (1 << 24) | (2 << 25) | ($mt << 28);
        }
        if ($type === Reloc::PAGEOFF12_LD64) {
            $type = Reloc::PAGEOFF12;
        }
        $pcrel = $type === 4 ? 0 : 1;
        return ($pcrel << 24) | (2 << 25) | ($type << 28);
    }

    public static function elfMachine(): int
    {
        return self::$x64 ? 62 : 183;
    }

    /** ELF relocation type of an encoder {@see Reloc} type. */
    public static function elfReloc(int $type): int
    {
        if (self::$x64) {
            return $type === Reloc::X64_BRANCH ? 4 : 2;
        }
        return $type === Reloc::BRANCH26 ? 283 : ($type === Reloc::PAGE21 ? 275 : ($type === Reloc::PAGEOFF12_LD64 ? 286 : 277));
    }

    /** RELA addend of a text relocation: x86_64 pc-relative fields are relative to the end of the 4-byte field. */
    public static function elfAddend(): int
    {
        return self::$x64 ? -4 : 0;
    }

    /** ELF absolute 64-bit data word (R_AARCH64_ABS64 / R_X86_64_64). */
    public static function elfAbs64(): int
    {
        return self::$x64 ? 1 : 257;
    }

    /** ELF .text alignment. */
    public static function elfTextAlign(): int
    {
        return self::$x64 ? 16 : 4;
    }
}
