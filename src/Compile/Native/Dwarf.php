<?php

namespace Compile\Native;

/**
 * DWARF 5 for one object (docs/design/native/debuginfo.md): `.debug_line` from the `loc` marks, a compile unit in
 * `.debug_info` (with `-g`: one `DW_TAG_subprogram` per function that has a source file, `DW_TAG_inlined_subroutine`
 * per contiguous range of an inline scope), `.debug_abbrev`, `.debug_str`, `.debug_line_str`.
 *
 * A field that holds an address or a section offset is written with its value as if every section started at 0:
 * that is the Mach-O answer (an MH_OBJECT's sections are laid out from address 0, the debug map relocates). ELF adds
 * one relocation per such field ({@see $relocs}: the writer zeroes the field and puts the value in the RELA addend).
 */
final class Dwarf
{
    /** @var array<string, string> section ('line', 'info', 'abbrev', 'str', 'line_str') → bytes */
    public array $sections = [];
    /** @var array<string, array<int, array{int, int, string, int}>> section → [field offset, size 4|8, target section ('text' or a debug section), addend] */
    public array $relocs = [];

    private string $str = '';
    /** @var array<string, int> */
    private array $strOff = [];
    private string $lineStr = '';
    /** @var array<string, int> */
    private array $lineStrOff = [];
    /** @var array<string, int> path → file index */
    private array $fileIdx = [];

    public static function build(Text $t, Debug $d): self
    {
        $w = new self();
        $w->file($d->unit !== '' ? $d->unit : 'unknown.php');
        foreach ($t->off as $sym => $_) {
            foreach ($d->scopes[$sym] ?? [] as $sc => $_s) {
                $w->file($d->fileOf($sym, $sc));
            }
            if (($d->files[$sym] ?? '') !== '') {
                $w->file($d->files[$sym]);
            }
        }
        $line = $w->lineProgram($t, $d);
        $w->sections['line'] = $line;
        $w->info($t, $d);
        $w->sections['str'] = $w->str;
        $w->sections['line_str'] = $w->lineStr;
        return $w;
    }

    public static function uleb(int $v): string
    {
        $s = '';
        do {
            $b = $v & 0x7F;
            $v >>= 7;
            $s .= \chr($v !== 0 ? $b | 0x80 : $b);
        } while ($v !== 0);
        return $s;
    }

    public static function sleb(int $v): string
    {
        $s = '';
        while (true) {
            $b = $v & 0x7F;
            $v >>= 7;
            if (($v === 0 && ($b & 0x40) === 0) || ($v === -1 && ($b & 0x40) !== 0)) {
                return $s . \chr($b);
            }
            $s .= \chr($b | 0x80);
        }
    }

    private function file(string $path): int
    {
        return $this->fileIdx[self::abs($path)] ??= \count($this->fileIdx);
    }

    /** A source path made absolute (relative ones are relative to the compile directory), so one file has one entry. */
    private static function abs(string $path): string
    {
        return $path !== '' && $path[0] !== '/' ? self::compDir() . '/' . $path : $path;
    }

    private function strp(string $s): int
    {
        if (!isset($this->strOff[$s])) {
            $this->strOff[$s] = \strlen($this->str);
            $this->str .= $s . "\0";
        }
        return $this->strOff[$s];
    }

    private function lineStrp(string $s): int
    {
        if (!isset($this->lineStrOff[$s])) {
            $this->lineStrOff[$s] = \strlen($this->lineStr);
            $this->lineStr .= $s . "\0";
        }
        return $this->lineStrOff[$s];
    }

    private function reloc(string $sec, int $at, int $size, string $target, int $addend): void
    {
        $this->relocs[$sec][] = [$at, $size, $target, $addend];
    }

    /**
     * Rows of one function: [offset, line, scope], the first moved to offset 0 (the prologue takes the first line).
     * @return array<int, array{int, int, int}>
     */
    public static function rows(Text $t, string $sym): array
    {
        $rows = [];
        foreach ($t->markIn[$sym] ?? [] as $i => $in) {
            if ($in->op === 'loc') {
                $rows[] = [$t->markOff[$sym][$i], $in->imm, $in->r[0] ?? 0];
            }
        }
        if ($rows !== []) {
            $rows[0][0] = 0;
        }
        return $rows;
    }

    private function lineProgram(Text $t, Debug $d): string
    {
        $unit = Target::$x64 ? 1 : 4;
        $prog = '';
        foreach ($t->off as $sym => $base) {
            $rows = ($d->files[$sym] ?? '') !== '' ? self::rows($t, $sym) : [];
            if ($rows === []) {
                continue;
            }
            $prog .= "\0" . self::uleb(9) . "\x02";
            $this->reloc('line', \strlen($prog), 8, 'text', $base);
            $prog .= \pack('P', $base);
            $addr = 0;
            $ln = 1;
            $file = -1;
            foreach ($rows as [$off, $line, $scope]) {
                $f = $this->file($d->fileOf($sym, $scope));
                if ($f !== $file) {
                    $prog .= "\x04" . self::uleb($f);
                    $file = $f;
                }
                $da = \intdiv($off - $addr, $unit);
                $dl = $line - $ln;
                $op = ($dl + 5) + 14 * $da + 13;
                if ($dl >= -5 && $dl < 9 && $op <= 255) {
                    $prog .= \chr($op);
                } else {
                    if ($da > 0) {
                        $prog .= "\x02" . self::uleb($da);
                    }
                    if ($dl !== 0) {
                        $prog .= "\x03" . self::sleb($dl);
                    }
                    $prog .= "\x01";
                }
                $addr = $off;
                $ln = $line;
            }
            $end = \intdiv($t->size[$sym] - $addr, $unit);
            if ($end > 0) {
                $prog .= "\x02" . self::uleb($end);
            }
            $prog .= "\0\x01\x01";
        }
        // header: everything after header_length up to the program
        $h = \chr($unit) . "\x01\x01" . \chr(-5 & 0xFF) . "\x0E\x0D" . "\x00\x01\x01\x01\x01\x00\x00\x00\x01\x00\x00\x01";
        /** @var array<int, int> $hdrRel offset in the header → line_str offset stored there */
        $hdrRel = [];
        // directories: the compile directory, then every other directory a file lives in (path as line_strp)
        /** @var array<string, int> $dirs */
        $dirs = [self::compDir() => 0];
        foreach ($this->fileIdx as $path => $_) {
            $dirs[\dirname($path)] ??= \count($dirs);
        }
        $h .= "\x01" . self::uleb(1) . self::uleb(0x1F) . self::uleb(\count($dirs));
        foreach ($dirs as $dir => $_) {
            $hdrRel[\strlen($h)] = $this->lineStrp($dir);
            $h .= \pack('V', $this->lineStrp($dir));
        }
        // files: name (line_strp), directory index (udata)
        $h .= "\x02" . self::uleb(1) . self::uleb(0x1F) . self::uleb(2) . self::uleb(0x0F);
        $h .= self::uleb(\count($this->fileIdx));
        foreach ($this->fileIdx as $path => $_) {
            $hdrRel[\strlen($h)] = $this->lineStrp(\basename($path));
            $h .= \pack('V', $this->lineStrp(\basename($path))) . self::uleb($dirs[\dirname($path)]);
        }
        // version 5, address_size 8, segment_selector_size 0, header_length; unit_length goes in front
        $pre = \pack('v', 5) . "\x08\x00" . \pack('V', \strlen($h));
        $hdrAt = 4 + \strlen($pre);
        $progAt = $hdrAt + \strlen($h);
        /** @var array<int, array{int, int, string, int}> $fixed */
        $fixed = [];
        foreach ($hdrRel as $at => $v) {
            $fixed[] = [$hdrAt + $at, 4, 'line_str', $v];
        }
        foreach ($this->relocs['line'] ?? [] as [$at, $size, $target, $add]) {
            $fixed[] = [$progAt + $at, $size, $target, $add];
        }
        $this->relocs['line'] = $fixed;
        $body = $pre . $h . $prog;
        return \pack('V', \strlen($body)) . $body;
    }

    private static function compDir(): string
    {
        $c = \getcwd();
        return \is_string($c) ? $c : '/';
    }

    private function info(Text $t, Debug $d): void
    {
        $full = Debug::$full;
        $abbrev = self::abbrev(1, 0x11, true, [[0x25, 0x0E], [0x13, 0x05], [0x03, 0x0E], [0x1B, 0x0E], [0x10, 0x17], [0x11, 0x01], [0x12, 0x07]])
            . self::abbrev(2, 0x11, false, [[0x25, 0x0E], [0x13, 0x05], [0x03, 0x0E], [0x1B, 0x0E], [0x10, 0x17], [0x11, 0x01], [0x12, 0x07]])
            . self::abbrev(3, 0x2E, true, [[0x03, 0x0E], [0x11, 0x01], [0x12, 0x06]])
            . self::abbrev(4, 0x2E, false, [[0x03, 0x0E], [0x11, 0x01], [0x12, 0x06]])
            . self::abbrev(5, 0x2E, false, [[0x03, 0x0E], [0x20, 0x0B]])
            . self::abbrev(6, 0x1D, true, [[0x31, 0x13], [0x11, 0x01], [0x12, 0x06], [0x58, 0x0F], [0x59, 0x0F]])
            . self::abbrev(7, 0x1D, false, [[0x31, 0x13], [0x11, 0x01], [0x12, 0x06], [0x58, 0x0F], [0x59, 0x0F]])
            . "\0";
        $this->sections['abbrev'] = $abbrev;
        /** @var array<int, array{int, int, string, int}> $rel */
        $rel = [];
        // CU header: unit_length (patched), version 5, DW_UT_compile, address_size 8, abbrev offset
        $u = \pack('v', 5) . "\x01\x08";
        $rel[] = [4 + \strlen($u), 4, 'abbrev', 0];
        $u .= \pack('V', 0);
        $u .= self::uleb($full ? 1 : 2);
        $rel[] = [4 + \strlen($u), 4, 'str', $this->strp('manticore native')];
        $u .= \pack('V', $this->strp('manticore native')) . \pack('v', 0x0C);
        $unit = self::abs($d->unit !== '' ? $d->unit : 'unknown.php');
        $rel[] = [4 + \strlen($u), 4, 'str', $this->strp($unit)];
        $u .= \pack('V', $this->strp($unit));
        $rel[] = [4 + \strlen($u), 4, 'str', $this->strp(self::compDir())];
        $u .= \pack('V', $this->strp(self::compDir()));
        $rel[] = [4 + \strlen($u), 4, 'line', 0];
        $u .= \pack('V', 0);
        $rel[] = [4 + \strlen($u), 8, 'text', 0];
        $u .= \pack('P', 0) . \pack('P', \strlen($t->bytes));
        if ($full) {
            /** @var array<string, int> $origin callee symbol → offset of its abstract DIE (from the unit start) */
            $origin = [];
            foreach ($d->scopes as $sym => $sc) {
                if (!isset($t->off[$sym])) {
                    continue;
                }
                foreach ($sc as [$callee, $_p, $_l]) {
                    if (isset($origin[$callee])) {
                        continue;
                    }
                    $origin[$callee] = 4 + \strlen($u);
                    $nm = $d->names[$callee] ?? $callee;
                    $rel[] = [4 + \strlen($u) + 1, 4, 'str', $this->strp($nm)];
                    $u .= self::uleb(5) . \pack('V', $this->strp($nm)) . "\x01";
                }
            }
            foreach ($t->off as $sym => $base) {
                if (($d->files[$sym] ?? '') === '') {
                    continue;
                }
                $nm = $d->names[$sym] ?? $sym;
                $tree = $this->scopeRanges($t, $sym, $d->scopes[$sym] ?? []);
                $kids = ($tree[0] ?? []) !== [];
                $u .= self::uleb($kids ? 3 : 4);
                $rel[] = [4 + \strlen($u), 4, 'str', $this->strp($nm)];
                $u .= \pack('V', $this->strp($nm));
                $rel[] = [4 + \strlen($u), 8, 'text', $base];
                $u .= \pack('P', $base) . \pack('V', $t->size[$sym]);
                if ($kids) {
                    $this->inlined($u, $rel, $tree, 0, 0, $t->size[$sym], $base, $sym, $d, $origin);
                    $u .= "\0";
                }
            }
            $u .= "\0";
        }
        $this->sections['info'] = \pack('V', \strlen($u)) . $u;
        $this->relocs['info'] = $rel;
    }

    /**
     * The children of scope `$s` that fall in [`$lo`, `$hi`): one inlined-subroutine DIE per contiguous range.
     * @param array<int, array<int, array{int, int, int}>> $tree parent scope → [child scope, lo, hi] ranges
     * @param array<int, array{int, int, string, int}> $rel
     * @param array<string, int> $origin
     */
    private function inlined(string &$u, array &$rel, array $tree, int $s, int $lo, int $hi, int $base, string $sym, Debug $d, array $origin): void
    {
        foreach ($tree[$s] ?? [] as [$c, $clo, $chi]) {
            if ($clo < $lo || $clo >= $hi) {
                continue;
            }
            $sc = $d->scopes[$sym][$c];
            $kids = false;
            foreach ($tree[$c] ?? [] as [$_g, $glo, $_gh]) {
                if ($glo >= $clo && $glo < $chi) {
                    $kids = true;
                    break;
                }
            }
            $u .= self::uleb($kids ? 6 : 7) . \pack('V', $origin[$sc[0]]);
            $rel[] = [4 + \strlen($u), 8, 'text', $base + $clo];
            $u .= \pack('P', $base + $clo) . \pack('V', $chi - $clo)
                . self::uleb($this->file($d->fileOf($sym, $sc[1]))) . self::uleb($sc[2]);
            if ($kids) {
                $this->inlined($u, $rel, $tree, $c, $clo, $chi, $base, $sym, $d, $origin);
                $u .= "\0";
            }
        }
    }

    /**
     * Contiguous byte ranges of every inline scope (a range of scope s covers the rows of s and its descendants),
     * grouped by parent scope.
     * @param array<int, array{string, int, int}> $scopes
     * @return array<int, array<int, array{int, int, int}>>
     */
    private function scopeRanges(Text $t, string $sym, array $scopes): array
    {
        if ($scopes === []) {
            return [];
        }
        $rows = self::rows($t, $sym);
        $size = $t->size[$sym];
        /** @var array<int, array{int, int}> $open scope → [start, end] of its range being extended */
        $open = [];
        /** @var array<int, array<int, array{int, int, int}>> $tree */
        $tree = [];
        $n = \count($rows);
        for ($i = 0; $i < $n; $i++) {
            $lo = $rows[$i][0];
            $hi = $i + 1 < $n ? $rows[$i + 1][0] : $size;
            if ($hi <= $lo) {
                continue;
            }
            /** @var array<int, bool> $chain */
            $chain = [];
            for ($s = $rows[$i][2]; $s !== 0 && isset($scopes[$s]); $s = $scopes[$s][1]) {
                $chain[$s] = true;
            }
            foreach ($open as $s => [$a, $b]) {
                if (!isset($chain[$s]) || $b !== $lo) {
                    $tree[$scopes[$s][1]][] = [$s, $a, $b];
                    unset($open[$s]);
                }
            }
            foreach ($chain as $s => $_) {
                if (isset($open[$s])) {
                    $open[$s][1] = $hi;
                } else {
                    $open[$s] = [$lo, $hi];
                }
            }
        }
        foreach ($open as $s => [$a, $b]) {
            $tree[$scopes[$s][1]][] = [$s, $a, $b];
        }
        return $tree;
    }

    /** @param array<int, array{int, int}> $attrs [attribute, form] */
    private static function abbrev(int $code, int $tag, bool $children, array $attrs): string
    {
        $s = self::uleb($code) . self::uleb($tag) . ($children ? "\x01" : "\x00");
        foreach ($attrs as [$a, $f]) {
            $s .= self::uleb($a) . self::uleb($f);
        }
        return $s . "\0\0";
    }
}
