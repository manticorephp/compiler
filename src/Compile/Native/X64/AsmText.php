<?php

namespace Compile\Native\X64;

use Compile\Native\AsmData;
use Compile\Native\Inst;
use Compile\Native\Target;

/**
 * `Inst[]` + data → x86_64 assembly in `.intel_syntax noprefix` (clang's assembler on macOS and GNU as on Linux
 * both take it), Apple or ELF directives by {@see Target}. Debug, and the `cc -c` cross-check of {@see Encoder}.
 */
final class AsmText
{
    private const R64 = ['rax', 'rcx', 'rdx', 'rbx', 'rsp', 'rbp', 'rsi', 'rdi', 'r8', 'r9', 'r10', 'r11', 'r12', 'r13', 'r14', 'r15'];
    private const R32 = ['eax', 'ecx', 'edx', 'ebx', 'esp', 'ebp', 'esi', 'edi', 'r8d', 'r9d', 'r10d', 'r11d', 'r12d', 'r13d', 'r14d', 'r15d'];
    private const R8 = ['al', 'cl', 'dl', 'bl', 'spl', 'bpl', 'sil', 'dil', 'r8b', 'r9b', 'r10b', 'r11b', 'r12b', 'r13b', 'r14b', 'r15b'];
    private const CC = ['o', 'no', 'b', 'ae', 'e', 'ne', 'be', 'a', 's', 'ns', 'p', 'np', 'l', 'ge', 'le', 'g'];
    /** ops spelled as `mnemonic d, s` over two GPRs */
    private const RR = ['mov' => 'mov', 'add' => 'add', 'sub' => 'sub', 'and' => 'and', 'or' => 'or', 'xor' => 'xor',
        'cmp' => 'cmp', 'test' => 'test', 'imul' => 'imul'];
    private const RI = ['addi' => 'add', 'subi' => 'sub', 'andi' => 'and', 'ori' => 'or', 'xori' => 'xor', 'cmpi' => 'cmp',
        'shli' => 'shl', 'shri' => 'shr', 'sari' => 'sar', 'btc' => 'btc', 'btr' => 'btr', 'movi' => 'mov'];
    private const R1 = ['neg' => 'neg', 'not' => 'not', 'imul1' => 'imul', 'mul1' => 'mul', 'idiv' => 'idiv',
        'push' => 'push', 'pop' => 'pop'];
    private const XX = ['movaps' => 'movaps', 'addsd' => 'addsd', 'subsd' => 'subsd', 'mulsd' => 'mulsd', 'divsd' => 'divsd',
        'sqrtsd' => 'sqrtsd', 'ucomisd' => 'ucomisd', 'xorpd' => 'xorpd', 'pcmpeqb' => 'pcmpeqb', 'pcmpgtb' => 'pcmpgtb', 'pcmpeqd' => 'pcmpeqd',
        'pand' => 'pand', 'pandn' => 'pandn', 'por' => 'por', 'pxor' => 'pxor', 'punpcklbw' => 'punpcklbw', 'punpcklwd' => 'punpcklwd',
        'punpcklqdq' => 'punpcklqdq', 'psubb' => 'psubb', 'psadbw' => 'psadbw', 'pmaxub' => 'pmaxub', 'pminub' => 'pminub'];

    private AsmData $ad;
    private string $fnTag = '';

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data
     * @param array<string, int> $bss
     * @param array<string, string> $ptrData
     * @param array<string, string> $rwData
     * @param array<string, array<int, string>> $relocs
     */
    public static function render(array $functions, array $data, array $bss = [], array $ptrData = [], array $rwData = [],
                                  array $relocs = []): string
    {
        $p = new self();
        $p->ad = new AsmData($data, $bss, $ptrData, $rwData);
        $elf = Target::$linux;
        $out = "\t.intel_syntax noprefix\n" . ($elf ? "\t.text\n" : "\t.section __TEXT,__text,regular,pure_instructions\n");
        $k = 0;
        foreach ($functions as $name => $insts) {
            $p->fnTag = ($elf ? '.L' : 'L') . $k++ . '_';
            $g = Target::sym($name);
            $out .= "\t.globl " . $g . "\n" . ($elf ? "\t.type " . $g . ",@function\n" : '') . $g . ":\n";
            foreach ($insts as $in) {
                $out .= $in->isMark() ? '' : $p->inst($in) . "\n";
            }
            if ($elf) {
                $out .= "\t.size " . $g . ", .-" . $g . "\n";
            }
        }
        if ($elf) {
            return $out . $p->ad->elf($data, $bss, $ptrData, $rwData, $relocs);
        }
        return $out . $p->ad->darwin($data, $bss, $ptrData, $rwData, $relocs);
    }

    private function label(string $l): string
    {
        return $this->fnTag . \substr($l, 2);
    }

    private static function mem(string $size, int $base, int $disp): string
    {
        $d = $disp === 0 ? '' : ($disp < 0 ? ' - ' . (string)(-$disp) : ' + ' . (string)$disp);
        return $size . ' ptr [' . self::R64[$base] . $d . ']';
    }

    /** `[base + index * scale + disp]` ({@see Encoder::sib}) @param int[] $r */
    private static function sib(array $r, int $imm): string
    {
        $d = $imm >> 4;
        return 'qword ptr [' . self::R64[$r[1]] . ' + ' . self::R64[$r[2]] . ' * ' . (string)(1 << ($imm & 3)) . ($d < 0 ? ' - ' . (string)(-$d) : ' + ' . (string)$d) . ']';
    }

    private function inst(Inst $in): string
    {
        $r = $in->r;
        $op = $in->op;
        if (isset(self::RR[$op])) {
            return "\t" . self::RR[$op] . ' ' . self::R64[$r[0]] . ', ' . self::R64[$r[1]];
        }
        if (isset(self::RI[$op])) {
            return "\t" . self::RI[$op] . ' ' . self::R64[$r[0]] . ', ' . (string)$in->imm;
        }
        if (isset(self::R1[$op])) {
            return "\t" . self::R1[$op] . ' ' . self::R64[$r[0]];
        }
        if (isset(self::XX[$op])) {
            return "\t" . self::XX[$op] . ' xmm' . $r[0] . ', xmm' . $r[1];
        }
        switch ($op) {
            case 'label':
                return $this->label($in->sym) . ':';
            case 'note':
                return "\t# " . $in->sym;
            case 'zero':
                return "\txor " . self::R32[$r[0]] . ', ' . self::R32[$r[0]];
            case 'shl':
            case 'shr':
            case 'sar':
                return "\t" . $op . ' ' . self::R64[$r[0]] . ', cl';
            case 'cqo':
            case 'ret':
            case 'ud2':
                return "\t" . $op;
            case 'setcc':
                return "\tset" . self::CC[$in->imm] . ' ' . self::R8[$r[0]];
            case 'movzxb':
                return "\tmovzx " . self::R32[$r[0]] . ', ' . self::R8[$r[1]];
            case 'cmov':
                return "\tcmov" . self::CC[$in->imm] . ' ' . self::R64[$r[0]] . ', ' . self::R64[$r[1]];
            case 'jmp':
                return "\tjmp " . $this->label($in->sym);
            case 'jcc':
                return "\tj" . self::CC[$in->imm] . ' ' . $this->label($in->sym);
            case 'call':
                return "\tcall " . $this->ad->sym($in->sym);
            case 'calli':
                return "\tcall " . self::R64[$r[0]];
            case 'ld':
                return "\tmov " . self::R64[$r[0]] . ', ' . self::mem('qword', $r[1], $in->imm);
            case 'st':
                return "\tmov " . self::mem('qword', $r[1], $in->imm) . ', ' . self::R64[$r[0]];
            case 'lea':
                return "\tlea " . self::R64[$r[0]] . ', ' . self::mem('qword', $r[1], $in->imm);
            case 'ldx':
                return "\tmov " . self::R64[$r[0]] . ', ' . self::sib($r, $in->imm);
            case 'stx':
                return "\tmov " . self::sib($r, $in->imm) . ', ' . self::R64[$r[0]];
            case 'leax':
                return "\tlea " . self::R64[$r[0]] . ', ' . self::sib($r, $in->imm);
            case 'ldsdx':
                return "\tmovsd xmm" . $r[0] . ', ' . self::sib($r, $in->imm);
            case 'stsdx':
                return "\tmovsd " . self::sib($r, $in->imm) . ', xmm' . $r[0];
            case 'learip':
                return "\tlea " . self::R64[$r[0]] . ', [rip + ' . $this->ad->sym($in->sym) . ']';
            case 'ldb':
                return "\tmovzx " . self::R32[$r[0]] . ', ' . self::mem('byte', $r[1], $in->imm);
            case 'stb':
                return "\tmov " . self::mem('byte', $r[1], $in->imm) . ', ' . self::R8[$r[0]];
            case 'ldsd':
                return "\tmovsd xmm" . $r[0] . ', ' . self::mem('qword', $r[1], $in->imm);
            case 'stsd':
                return "\tmovsd " . self::mem('qword', $r[1], $in->imm) . ', xmm' . $r[0];
            case 'cvtsi2sd':
                return "\tcvtsi2sd xmm" . $r[0] . ', ' . self::R64[$r[1]];
            case 'cvttsd2si':
                return "\tcvttsd2si " . self::R64[$r[0]] . ', xmm' . $r[1];
            case 'movq_xr':
                return "\tmovq xmm" . $r[0] . ', ' . self::R64[$r[1]];
            case 'movq_rx':
                return "\tmovq " . self::R64[$r[0]] . ', xmm' . $r[1];
            case 'roundsd':
                return "\troundsd xmm" . $r[0] . ', xmm' . $r[1] . ', ' . (string)$in->imm;
            case 'pmovmskb':
                return "\tpmovmskb " . self::R32[$r[0]] . ', xmm' . $r[1];
            case 'psrlwi':
            case 'psllwi':
                return "\t" . \substr($op, 0, 5) . ' xmm' . $r[0] . ', ' . (string)$in->imm;
            case 'pshufd':
            case 'pshuflw':
            case 'pshufhw':
                return "\t" . $op . ' xmm' . $r[0] . ', xmm' . $r[1] . ', ' . (string)$in->imm;
            case 'movdqu_ld':
                return "\tmovdqu xmm" . $r[0] . ', ' . self::mem('xmmword', $r[1], $in->imm);
            case 'movdqu_st':
                return "\tmovdqu " . self::mem('xmmword', $r[1], $in->imm) . ', xmm' . $r[0];
            case 'bsf':
                return "\tbsf " . self::R64[$r[0]] . ', ' . self::R64[$r[1]];
        }
        throw new \LogicException('x64 asm: unknown op ' . $op);
    }
}
