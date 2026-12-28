<?php

namespace Compile\Native\Arm64;

use Compile\Native\AsmData;
use Compile\Native\Inst;
use Compile\Native\Target;

/** `Inst[]` + data → arm64 assembly, Apple syntax or GNU as ({@see Target}) (debug, and the `cc -c` cross-check). */
final class AsmText
{
    private const CONDS = ['eq', 'ne', 'hs', 'lo', 'mi', 'pl', 'vs', 'vc', 'hi', 'ls', 'ge', 'lt', 'gt', 'le'];

    private AsmData $ad;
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
        $p->ad = new AsmData($data, $bss, $ptrData, $rwData);
        if (Target::$linux) {
            $out = "\t.text\n";
            $k = 0;
            foreach ($functions as $name => $insts) {
                $p->fnTag = '.L' . $k++ . '_';
                $out .= "\t.globl " . $name . "\n\t.type " . $name . ",%function\n\t.p2align 2\n" . $name . ":\n";
                foreach ($insts as $in) {
                    $out .= $in->isMark() ? '' : $p->inst($in) . "\n";
                }
                $out .= "\t.size " . $name . ", .-" . $name . "\n";
            }
            return $out . $p->ad->elf($data, $bss, $ptrData, $rwData, $relocs);
        }
        $out = "\t.section __TEXT,__text,regular,pure_instructions\n";
        $k = 0;
        foreach ($functions as $name => $insts) {
            $p->fnTag = 'L' . $k++ . '_';
            $out .= "\t.globl _" . $name . "\n\t.p2align 2\n_" . $name . ":\n";
            foreach ($insts as $in) {
                $out .= $in->isMark() ? '' : $p->inst($in) . "\n";
            }
        }
        return $out . $p->ad->darwin($data, $bss, $ptrData, $rwData, $relocs);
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
        return $this->ad->sym($s);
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
            case 'addsi':
            case 'subsi':
                return "\t" . \substr($op, 0, 4) . ' ' . $x(0) . ', ' . $x(1) . ', #' . $in->imm;
            case 'addi12':
            case 'subi12':
                return "\t" . \substr($op, 0, 3) . ' ' . self::xs($r[0]) . ', ' . self::xs($r[1]) . ', #' . $in->imm . ', lsl #12';
            case 'addx':
                return "\tadd " . self::xs($r[0]) . ', ' . self::xs($r[1]) . ', ' . $x(2) . ', uxtx';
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
            case 'csel':
                return "\t" . $op . ' ' . $x(0) . ', ' . $x(1) . ', ' . $x(2) . ', ' . self::CONDS[$in->imm];
            case 'cmp':
                return "\tcmp " . $x(0) . ', ' . $x(1);
            case 'cmpi':
                return "\tcmp " . $x(0) . ', #' . $in->imm;
            case 'cset':
                return "\tcset " . $x(0) . ', ' . self::CONDS[$in->imm];
            case 'ccmpz':
                return "\tccmp " . $x(0) . ', ' . $x(1) . ', #4, ' . self::CONDS[$in->imm];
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
            case 'stpd':
            case 'ldpd':
                return "\t" . \substr($op, 0, 3) . ' d' . $r[0] . ', d' . $r[1] . ', [' . self::xs($r[2]) . ', #' . $in->imm . ']';
            case 'stp':
            case 'ldp':
                return "\t" . $op . ' ' . $x(0) . ', ' . $x(1) . ', [' . self::xs($r[2]) . ', #' . $in->imm . ']';
            case 'adrp':
                return "\tadrp " . $x(0) . ', ' . $this->sym($in->sym) . (Target::$linux ? '' : '@PAGE') . ($in->imm !== 0 ? '+' . $in->imm : '');
            case 'ldrpo':
            case 'strpo':
                return "\t" . \substr($op, 0, 3) . ' ' . $x(0) . ', [' . self::xs($r[1]) . ', ' . (Target::$linux ? ':lo12:' . $this->sym($in->sym) : $this->sym($in->sym) . '@PAGEOFF') . ($in->imm !== 0 ? '+' . $in->imm : '') . ']';
            case 'addpo':
                return "\tadd " . $x(0) . ', ' . $x(1) . ', ' . (Target::$linux ? ':lo12:' . $this->sym($in->sym) : $this->sym($in->sym) . '@PAGEOFF') . ($in->imm !== 0 ? '+' . $in->imm : '');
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
            case 'ldrbx':
            case 'strbx':
                return "\t" . \substr($op, 0, 4) . ' w' . $r[0] . ', [' . self::xs($r[1]) . ', ' . $x(2) . ']';
            case 'addl':
                return "\tadd " . $x(0) . ', ' . $x(1) . ', ' . $x(2) . ', lsl #' . $in->imm;
            case 'ldrx':
            case 'strx':
            case 'ldrdx':
            case 'strdx':
                return "\t" . \substr($op, 0, 3) . ' ' . (\strlen($op) === 5 ? 'd' . $r[0] : $x(0)) . ', [' . self::xs($r[1]) . ', ' . $x(2) . ($in->imm === 3 ? ', lsl #3]' : ']');
            case 'ubfx':
                return "\tubfx " . $x(0) . ', ' . $x(1) . ', #' . ($in->imm & 63) . ', #' . ($in->imm >> 8);
            case 'ldrd':
            case 'strd':
                return "\t" . \substr($op, 0, 3) . ' d' . $r[0] . ', [' . self::xs($r[1]) . ', #' . $in->imm . ']';
            case 'brk':
                return "\tbrk #" . $in->imm;
            case 'vdup2d':
                return "\tdup v" . $r[0] . '.2d, ' . $x(1);
            case 'vdup16b':
                return "\tdup v" . $r[0] . '.16b, w' . $r[1];
            case 'vldq':
            case 'vstq':
                return "\t" . ($op === 'vldq' ? 'ldr' : 'str') . ' q' . $r[0] . ', [' . self::xs($r[1]) . ', #' . $in->imm . ']';
            case 'vldpq':
                return "\tldp q" . $r[0] . ', q' . $r[1] . ', [' . self::xs($r[2]) . ', #' . $in->imm . ']';
            case 'vcmeq2d':
                return "\tcmeq v" . $r[0] . '.2d, v' . $r[1] . '.2d, v' . $r[2] . '.2d';
            case 'vcmeq16b':
            case 'vorr':
            case 'veor':
            case 'vbsl':
            case 'vand':
            case 'vcmhs16b':
            case 'vushl16b':
                return "\t" . \substr($op, 1, 4) . ' v' . $r[0] . '.16b, v' . $r[1] . '.16b, v' . $r[2] . '.16b';
            case 'vcmtst16b':
                return "\tcmtst v" . $r[0] . '.16b, v' . $r[1] . '.16b, v' . $r[2] . '.16b';
            case 'vrev64':
                return "\trev64 v" . $r[0] . '.16b, v' . $r[1] . '.16b';
            case 'vcmltz16b':
                return "\tcmlt v" . $r[0] . '.16b, v' . $r[1] . '.16b, #0';
            case 'vext':
                return "\text v" . $r[0] . '.16b, v' . $r[1] . '.16b, v' . $r[2] . '.16b, #' . $in->imm;
            case 'vtbl4':
                return "\ttbl v" . $r[0] . '.16b, { v' . $r[1] . '.16b, v' . ($r[1] + 1 & 31) . '.16b, v' . ($r[1] + 2 & 31) . '.16b, v'
                    . ($r[1] + 3 & 31) . '.16b }, v' . $r[2] . '.16b';
            case 'vtbl2':
                return "\ttbl v" . $r[0] . '.16b, { v' . $r[1] . '.16b, v' . ($r[1] + 1 & 31) . '.16b }, v' . $r[2] . '.16b';
            case 'vushr16b':
                return "\tushr v" . $r[0] . '.16b, v' . $r[1] . '.16b, #' . $in->imm;
            case 'vins_d1':
                return "\tins v" . $r[0] . '.d[1], x' . $r[1];
            case 'vmovi16b':
                return "\tmovi v" . $r[0] . '.16b, #' . $in->imm;
            case 'vaddpd':
                return "\taddp d" . $r[0] . ', v' . $r[1] . '.2d';
            case 'vaddv16b':
                return "\taddv b" . $r[0] . ', v' . $r[1] . '.16b';
            case 'vshrn4':
                return "\tshrn v" . $r[0] . '.8b, v' . $r[1] . '.8h, #4';
            case 'rbit':
            case 'clz':
                return "\t" . $op . ' ' . $x(0) . ', ' . $x(1);
            case 'crc32b':
            case 'crc32h':
            case 'crc32w':
            case 'crc32x':
                return "\t" . $op . ' w' . $r[0] . ', w' . $r[1] . ', ' . ($op === 'crc32x' ? $x(2) : 'w' . $r[2]);
        }
        throw new \LogicException('asm: unknown op ' . $op);
    }
}
