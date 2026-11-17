<?php

namespace Compile\Native\Arm64;

/** `Inst[]` + cstrings → Apple-syntax arm64 assembly (debug, and the `cc -c` cross-check). */
final class AsmText
{
    private const CONDS = ['eq', 'ne', 'hs', 'lo', 'mi', 'pl', 'vs', 'vc', 'hi', 'ls', 'ge', 'lt', 'gt', 'le'];

    /** @var array<string, string> */
    private array $cstrings = [];
    private string $fnTag = '';

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $cstrings
     */
    public static function render(array $functions, array $cstrings): string
    {
        $p = new self();
        $p->cstrings = $cstrings;
        $out = "\t.section __TEXT,__text,regular,pure_instructions\n";
        $k = 0;
        foreach ($functions as $name => $insts) {
            $p->fnTag = 'L' . $k++ . '_';
            $out .= "\t.globl _" . $name . "\n\t.p2align 2\n_" . $name . ":\n";
            foreach ($insts as $in) {
                $out .= $p->inst($in) . "\n";
            }
        }
        $out .= "\t.section __TEXT,__cstring,cstring_literals\n";
        foreach ($cstrings as $name => $bytes) {
            $out .= 'l_' . $name . ":\n\t.asciz \"" . self::escape(\substr($bytes, 0, -1)) . "\"\n";
        }
        return $out . ".subsections_via_symbols\n";
    }

    private static function escape(string $s): string
    {
        $out = '';
        $len = \strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            $o = \ord($c);
            if ($c === '"' || $c === '\\') {
                $out .= '\\' . $c;
            } elseif ($o < 32 || $o > 126) {
                $out .= '\\' . \sprintf('%03o', $o);
            } else {
                $out .= $c;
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
        return isset($this->cstrings[$s]) ? 'l_' . $s : '_' . $s;
    }

    private function inst(Inst $in): string
    {
        $r = $in->r;
        $op = $in->op;
        $x = static fn(int $i): string => self::x($r[$i]);
        switch ($op) {
            case 'label':
                return $this->label($in->sym) . ':';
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
            case 'mul':
            case 'sdiv':
            case 'and':
            case 'orr':
            case 'eor':
            case 'lslv':
            case 'asrv':
                $m = $op === 'lslv' ? 'lsl' : ($op === 'asrv' ? 'asr' : $op);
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
                return "\tadrp " . $x(0) . ', ' . $this->sym($in->sym) . '@PAGE';
            case 'addpo':
                return "\tadd " . $x(0) . ', ' . $x(1) . ', ' . $this->sym($in->sym) . '@PAGEOFF';
            case 'brk':
                return "\tbrk #" . $in->imm;
        }
        throw new \LogicException('asm: unknown op ' . $op);
    }
}
