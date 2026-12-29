<?php

namespace Compile\Native;

/**
 * The data sections of an assembly listing, shared by every target's AsmText: Apple (`__TEXT,__const`,
 * `__DATA,__const`, `__DATA,__data`, `.zerofill`) or GNU as for ELF (`.rodata`, `.data.rel.ro`, `.data`, `.bss`).
 * Data symbols are local `l_<name>`; a relocated word is `.quad <symbol>+<addend>`.
 */
final class AsmData
{
    /** @var array<string, string> every data symbol (bytes unused here) */
    private array $names = [];
    /** @var array<string, bool> the weak undefined symbols ({@see Target::WEAK}) the code before the data references */
    private array $weak = [];

    /**
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     */
    public function __construct(array $data, array $bss, array $ptrData, array $rwData)
    {
        $this->names = $data;
        foreach ($bss as $name => $_) {
            $this->names[$name] = '';
        }
        foreach ($ptrData as $name => $_) {
            $this->names[$name] = '';
        }
        foreach ($rwData as $name => $_) {
            $this->names[$name] = '';
        }
    }

    /** Assembly name of a symbol: `l_<name>` for data, else the object-file global name. */
    public function sym(string $s): string
    {
        if (Target::plain($s) !== $s) {
            $this->weak[Target::sym($s)] = true;
        }
        return isset($this->names[$s]) ? 'l_' . $s : Target::sym($s);
    }

    /**
     * Everything after the functions, Apple syntax.
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     * @param array<string, array<int, string>> $relocs
     */
    public function darwin(array $data, array $bss, array $ptrData, array $rwData, array $relocs): string
    {
        $out = '';
        foreach ($this->weak as $w => $_) {
            $out .= "\t.weak_reference " . $w . "\n";
        }
        if ($data !== []) {
            $out .= "\t.section __TEXT,__const\n";
        }
        $out .= self::bytes($data);
        if ($ptrData !== []) {
            $out .= "\t.section __DATA,__const\n" . $this->words($ptrData, $relocs);
        }
        if ($rwData !== []) {
            $out .= "\t.section __DATA,__data\n" . $this->words($rwData, $relocs);
        }
        foreach ($bss as $name => $size) {
            $out .= "\t.zerofill __DATA,__bss,l_" . $name . ',' . (string)$size . ",4\n";
        }
        return $out . ".subsections_via_symbols\n";
    }

    /**
     * Everything after the functions, GNU as for ELF.
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     * @param array<string, array<int, string>> $relocs
     */
    public function elf(array $data, array $bss, array $ptrData, array $rwData, array $relocs): string
    {
        $out = '';
        foreach ($this->weak as $w => $_) {
            $out .= "\t.weak " . $w . "\n";
        }
        if ($data !== []) {
            $out .= "\t.section .rodata\n";
        }
        $out .= self::bytes($data);
        if ($ptrData !== []) {
            $out .= "\t.section .data.rel.ro,\"aw\"\n" . $this->words($ptrData, $relocs);
        }
        if ($rwData !== []) {
            $out .= "\t.data\n" . $this->words($rwData, $relocs);
        }
        if ($bss !== []) {
            $out .= "\t.bss\n";
        }
        foreach ($bss as $name => $size) {
            $out .= "\t.p2align 4\nl_" . $name . ":\n\t.zero " . (string)$size . "\n";
        }
        return $out . "\t.section .note.GNU-stack,\"\",@progbits\n";
    }

    /** @param array<string, string> $data */
    private static function bytes(array $data): string
    {
        $out = '';
        foreach ($data as $name => $bytes) {
            $out .= "\t.p2align 3\nl_" . $name . ":\n";
            /** @var string[] $b */
            $b = [];
            $len = \strlen($bytes);
            for ($i = 0; $i < $len; $i++) {
                $b[] = (string)\ord($bytes[$i]);
            }
            foreach (\array_chunk($b, 16) as $row) {
                $out .= "\t.byte " . \implode(',', $row) . "\n";
            }
        }
        return $out;
    }

    /**
     * 8-byte words (`.quad`), a relocated word as `.quad <symbol>+<addend>` (the addend is the word's own value).
     * @param array<string, string> $blobs
     * @param array<string, array<int, string>> $relocs
     */
    private function words(array $blobs, array $relocs): string
    {
        $out = '';
        foreach ($blobs as $name => $bytes) {
            $out .= "\t.p2align 3\nl_" . $name . ":\n";
            $len = \strlen($bytes);
            for ($i = 0; $i + 8 <= $len; $i += 8) {
                $t = $relocs[$name][$i] ?? '';
                $w = 0;
                for ($k = 7; $k >= 0; $k--) {
                    $w = ($w << 8) | \ord($bytes[$i + $k]);
                }
                if ($t !== '') {
                    $out .= "\t.quad " . $this->sym($t) . ($w !== 0 ? '+' . (string)$w : '') . "\n";
                    continue;
                }
                $out .= "\t.quad " . (string)$w . "\n";
            }
            for ($i = $len & ~7; $i < $len; $i++) {
                $out .= "\t.byte " . (string)\ord($bytes[$i]) . "\n";
            }
        }
        return $out;
    }
}
