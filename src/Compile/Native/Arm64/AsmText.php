<?php

namespace Compile\Native\Arm64;

use Compile\Native\Target;

/** `Inst[]` + data → arm64 assembly, Apple syntax or GNU as ({@see Target}) (debug, and the `cc -c` cross-check). */
final class AsmText
{
    private const CONDS = ['eq', 'ne', 'hs', 'lo', 'mi', 'pl', 'vs', 'vc', 'hi', 'ls', 'ge', 'lt', 'gt', 'le'];

    /** @var array<string, string> */
    private array $data = [];
    private string $fnTag = '';

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data symbol → bytes, 8-aligned in __TEXT,__const
     * @param array<string, int> $bss symbol → size, zero-filled in __DATA,__bss
     * @param array<string, string> $ptrData symbol → bytes in __DATA,__const
     * @param array<string, string> $rwData symbol → bytes in __DATA,__data
     * @param array<string, array<int, string>> $relocs data symbol → byte offset → symbol whose address is stored there
     */
    public static function render(array $functions, array $data, array $bss = [], array $ptrData = [], array $rwData = [],
                                  array $relocs = []): string
    {
        $p = new self();
        $p->data = $data;
        foreach ($bss as $name => $_) {
            $p->data[$name] = '';
        }
        foreach ($ptrData as $name => $_) {
            $p->data[$name] = '';
        }
        foreach ($rwData as $name => $_) {
            $p->data[$name] = '';
        }
        if (Target::$linux) {
            return $p->renderElf($functions, $data, $bss, $ptrData, $rwData, $relocs);
        }
        $out = "\t.section __TEXT,__text,regular,pure_instructions\n";
        $k = 0;
        foreach ($functions as $name => $insts) {
            $p->fnTag = 'L' . $k++ . '_';
            $out .= "\t.globl _" . $name . "\n\t.p2align 2\n_" . $name . ":\n";
            foreach ($insts as $in) {
                $out .= $p->inst($in) . "\n";
            }
        }
        if ($data !== []) {
            $out .= "\t.section __TEXT,__const\n";
        }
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
        if ($ptrData !== []) {
            $out .= "\t.section __DATA,__const\n" . $p->words($ptrData, $relocs);
        }
        if ($rwData !== []) {
            $out .= "\t.section __DATA,__data\n" . $p->words($rwData, $relocs);
        }
        foreach ($bss as $name => $size) {
            $out .= "\t.zerofill __DATA,__bss,l_" . $name . ',' . (string)$size . ",4\n";
        }
        return $out . ".subsections_via_symbols\n";
    }

    /**
     * GNU as text for ELF: same sections the {@see \Compile\Native\Elf\ObjectWriter} writes.
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     * @param array<string, array<int, string>> $relocs
     */
    private function renderElf(array $functions, array $data, array $bss, array $ptrData, array $rwData, array $relocs): string
    {
        $out = "\t.text\n";
        $k = 0;
        foreach ($functions as $name => $insts) {
            $this->fnTag = '.L' . $k++ . '_';
            $out .= "\t.globl " . $name . "\n\t.type " . $name . ",%function\n\t.p2align 2\n" . $name . ":\n";
            foreach ($insts as $in) {
                $out .= $this->inst($in) . "\n";
            }
            $out .= "\t.size " . $name . ", .-" . $name . "\n";
        }
        if ($data !== []) {
            $out .= "\t.section .rodata\n";
        }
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

    private static function x(int $r): string
    {
        return $r === 31 ? 'xzr' : 'x' . $r;
    }

    private static function xs(int $r): string
    {
        return $r === 31 ? 'sp' : 'x' . $r;
    }

    private function label(string $l): string
    {
        return $this->fnTag . \substr($l, 2);
    }

    private function sym(string $s): string
    {
        return isset($this->data[$s]) ? 'l_' . $s : Target::sym($s);
    }

    private function inst(Inst $in): string
    {
        $r = $in->r;
        $op = $in->op;
        $x = static fn(int $i): string => self::x($r[$i]);
        switch ($op) {
            case 'label':
                return $this->label($in->sym) . ':';
            case 'note':
                return "\t// " . $in->sym;
            case 'movz':
            case 'movk':
            case 'movn':
                return "\t" . $op . ' ' . $x(0) . ', #' . ($in->imm & 0xFFFF) . ', lsl #' . (16 * ($in->imm >> 16));
            case 'mov':
                return "\tmov " . $x(0) . ', ' . $x(1);
            case 'movsp':
                return "\tmov " . self::xs($r[0]) . ', ' . self::xs($r[1]);
            case 'add':
            case 'sub':
            case 'adds':
            case 'subs':
            case 'mul':
            case 'sdiv':
            case 'and':
            case 'orr':
            case 'eor':
            case 'lslv':
            case 'asrv':
            case 'lsrv':
            case 'umulh':
                $m = $op === 'lslv' ? 'lsl' : ($op === 'asrv' ? 'asr' : ($op === 'lsrv' ? 'lsr' : $op));
                return "\t" . $m . ' ' . $x(0) . ', ' . $x(1) . ', ' . $x(2);
            case 'msub':
                return "\tmsub " . $x(0) . ', ' . $x(1) . ', ' . $x(2) . ', ' . $x(3);
            case 'addi':
            case 'subi':
                return "\t" . \substr($op, 0, 3) . ' ' . self::xs($r[0]) . ', ' . self::xs($r[1]) . ', #' . $in->imm;
            case 'lsli':
            case 'lsri':
            case 'asri':
                return "\t" . \substr($op, 0, 3) . ' ' . $x(0) . ', ' . $x(1) . ', #' . $in->imm;
            case 'smulh':
                return "\tsmulh " . $x(0) . ', ' . $x(1) . ', ' . $x(2);
            case 'cmni':
                return "\tcmn " . $x(0) . ', #' . $in->imm;
            case 'andi':
            case 'orri':
            case 'eori':
                return "\t" . \substr($op, 0, 3) . ' ' . $x(0) . ', ' . $x(1) . ', #0x' . \dechex($in->imm);
            case 'negs':
                return "\tnegs " . $x(0) . ', ' . $x(1);
            case 'csneg':
                return "\tcsneg " . $x(0) . ', ' . $x(1) . ', ' . $x(2) . ', ' . self::CONDS[$in->imm];
            case 'cmp':
                return "\tcmp " . $x(0) . ', ' . $x(1);
            case 'cmpi':
                return "\tcmp " . $x(0) . ', #' . $in->imm;
            case 'cset':
                return "\tcset " . $x(0) . ', ' . self::CONDS[$in->imm];
            case 'b':
                return "\tb " . $this->label($in->sym);
            case 'bcond':
                return "\tb." . self::CONDS[$in->imm] . ' ' . $this->label($in->sym);
            case 'cbz':
            case 'cbnz':
                return "\t" . $op . ' ' . $x(0) . ', ' . $this->label($in->sym);
            case 'bl':
                return "\tbl " . $this->sym($in->sym);
            case 'ret':
                return "\tret";
            case 'blr':
                return "\tblr " . $x(0);
            case 'ldr':
            case 'str':
            case 'ldur':
            case 'stur':
                return "\t" . $op . ' ' . $x(0) . ', [' . self::xs($r[1]) . ', #' . $in->imm . ']';
            case 'stp_pre':
                return "\tstp " . $x(0) . ', ' . $x(1) . ', [' . self::xs($r[2]) . ', #' . $in->imm . ']!';
            case 'ldp_post':
                return "\tldp " . $x(0) . ', ' . $x(1) . ', [' . self::xs($r[2]) . '], #' . $in->imm;
            case 'stp':
            case 'ldp':
                return "\t" . $op . ' ' . $x(0) . ', ' . $x(1) . ', [' . self::xs($r[2]) . ', #' . $in->imm . ']';
            case 'adrp':
                return "\tadrp " . $x(0) . ', ' . $this->sym($in->sym) . (Target::$linux ? '' : '@PAGE');
            case 'addpo':
                return "\tadd " . $x(0) . ', ' . $x(1) . ', ' . (Target::$linux ? ':lo12:' . $this->sym($in->sym) : $this->sym($in->sym) . '@PAGEOFF');
            case 'fadd':
            case 'fsub':
            case 'fmul':
            case 'fdiv':
                return "\t" . $op . ' d' . $r[0] . ', d' . $r[1] . ', d' . $r[2];
            case 'fmovd':
            case 'fabs':
            case 'fneg':
            case 'fsqrt':
            case 'frintm':
            case 'frintp':
                return "\t" . ($op === 'fmovd' ? 'fmov' : $op) . ' d' . $r[0] . ', d' . $r[1];
            case 'fmov_dx':
                return "\tfmov d" . $r[0] . ', ' . $x(1);
            case 'scvtf':
                return "\tscvtf d" . $r[0] . ', ' . $x(1);
            case 'fmov_xd':
                return "\tfmov " . $x(0) . ', d' . $r[1];
            case 'fcvtzs':
                return "\tfcvtzs " . $x(0) . ', d' . $r[1];
            case 'fcmp':
                return "\tfcmp d" . $r[0] . ', d' . $r[1];
            case 'fcmpz':
                return "\tfcmp d" . $r[0] . ', #0.0';
            case 'ldrb':
            case 'strb':
                return "\t" . $op . ' w' . $r[0] . ', [' . self::xs($r[1]) . ', #' . $in->imm . ']';
            case 'ldrd':
            case 'strd':
                return "\t" . \substr($op, 0, 3) . ' d' . $r[0] . ', [' . self::xs($r[1]) . ', #' . $in->imm . ']';
            case 'brk':
                return "\tbrk #" . $in->imm;
        }
        throw new \LogicException('asm: unknown op ' . $op);
    }
}
