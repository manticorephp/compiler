<?php

namespace Compile\Native\Arm64;

use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\Reloc;
use Compile\Native\CodeEncoder;

/** One function's {@see InstList} -> little-endian code bytes plus relocations. */
final class Encoder implements CodeEncoder
{
    /** the op names the encoder's switch dispatches on, as small ints (a switch over strings compares loosely, case by case) */
    private const OPS = ['movz' => 1, 'movk' => 2, 'movn' => 3, 'mov' => 4, 'movsp' => 5, 'add' => 6, 'sub' => 7, 'adds' => 8, 'subs' => 9, 'and' => 10, 'orr' => 11, 'eor' => 12, 'mul' => 13, 'sdiv' => 14, 'lslv' => 15, 'asrv' => 16, 'lsrv' => 17, 'umulh' => 18, 'msub' => 19, 'addi' => 20, 'subi' => 21, 'addi12' => 22, 'subi12' => 23, 'addx' => 24, 'lsli' => 25, 'lsri' => 26, 'asri' => 27, 'smulh' => 28, 'cmni' => 29, 'andi' => 30, 'orri' => 31, 'eori' => 32, 'negs' => 33, 'csneg' => 34, 'csel' => 116, 'addl' => 117, 'ldrx' => 118, 'strx' => 119, 'ldrdx' => 120, 'strdx' => 121, 'ubfx' => 122, 'cmp' => 35, 'cmpi' => 36, 'cset' => 37, 'b' => 38, 'bcond' => 39, 'cbz' => 40, 'cbnz' => 41, 'bl' => 42, 'ret' => 43, 'blr' => 44, 'ldr' => 45, 'str' => 46, 'ldur' => 47, 'stur' => 48, 'stp_pre' => 49, 'ldp_post' => 50, 'stp' => 51, 'ldp' => 52, 'stpd' => 53, 'ldpd' => 54, 'adrp' => 55, 'addpo' => 56, 'fadd' => 57, 'fsub' => 58, 'fmul' => 59, 'fdiv' => 60, 'fmovd' => 61, 'fabs' => 62, 'fneg' => 63, 'fsqrt' => 64, 'frintm' => 65, 'frintp' => 66, 'fmov_dx' => 67, 'fmov_xd' => 68, 'scvtf' => 69, 'fcvtzs' => 70, 'fcmp' => 71, 'fcmpz' => 72, 'ldrb' => 73, 'strb' => 74, 'ldrd' => 75, 'strd' => 76, 'brk' => 77, 'ldrbx' => 78, 'strbx' => 79, 'ccmpz' => 80, 'vdup2d' => 81, 'vdup16b' => 82, 'vldq' => 83, 'vstq' => 84, 'vldpq' => 85, 'vcmeq2d' => 86, 'vcmeq16b' => 87, 'vorr' => 88, 'vbsl' => 89, 'vaddpd' => 90, 'vaddv16b' => 91, 'vshrn4' => 92, 'rbit' => 93, 'clz' => 94, 'crc32b' => 95, 'crc32h' => 96, 'crc32w' => 97, 'crc32x' => 98, 'ldrpo' => 99, 'strpo' => 100, 'addsi' => 101, 'subsi' => 102, 'vrev64' => 103, 'vext' => 104, 'vtbl4' => 105, 'vmovi16b' => 106, 'veor' => 107, 'vcmltz16b' => 108, 'vcmhs16b' => 109, 'vand' => 110, 'vtbl2' => 111, 'vushr16b' => 112, 'vushl16b' => 113, 'vcmtst16b' => 114, 'vins_d1' => 115];
    /** @var list<int> relocations of the last {@see encode}: byte offset, target symbol, type (parallel lists) */
    private array $relocOff = [];
    /** @var list<string> */
    private array $relocSym = [];
    /** @var list<int> */
    private array $relocType = [];
    /** @var list<int> `loc` / `cfi` marks of the last {@see encode}: byte offset, mark */
    private array $markOff = [];
    /** @var list<Inst> */
    private array $markIn = [];

    /** @return list<int> */
    public function relocOff(): array
    {
        return $this->relocOff;
    }

    /** @return list<string> */
    public function relocSym(): array
    {
        return $this->relocSym;
    }

    /** @return list<int> */
    public function relocType(): array
    {
        return $this->relocType;
    }

    /** @return list<int> */
    public function markOff(): array
    {
        return $this->markOff;
    }

    /** @return list<Inst> */
    public function markIn(): array
    {
        return $this->markIn;
    }

    private function reloc(int $off, string $sym, int $type): void
    {
        $this->relocOff[] = $off;
        $this->relocSym[] = $sym;
        $this->relocType[] = $type;
    }

    /**
     * Branch relaxation: a `bcond` / `cbz` / `cbnz` (±1 MB) whose label is farther becomes the inverted branch over a
     * `b` (±128 MB) to it, until every branch reaches. Only a function past 1 MB of code can need it.
     */
    public static function relax(InstList $insts): InstList
    {
        if ($insts->count() < 1 << 18) {
            return $insts;
        }
        $n = 0;
        while (true) {
            $c = $insts->count();
            /** @var array<string, int> $labels */
            $labels = [];
            $off = 0;
            for ($i = 0; $i < $c; $i++) {
                if ($insts->op[$i] === 'label') {
                    $labels[$insts->sym[$i]] = $off;
                } elseif (!$insts->emitsNothing($i)) {
                    $off += 4;
                }
            }
            /** @var array<int, bool> $far index → a branch out of range */
            $far = [];
            $off = 0;
            for ($i = 0; $i < $c; $i++) {
                $op = $insts->op[$i];
                if (($op === 'bcond' || $op === 'cbz' || $op === 'cbnz') && isset($labels[$insts->sym[$i]])
                    && \abs($labels[$insts->sym[$i]] - $off) >= (1 << 20) - (1 << 16)) {
                    $far[$i] = true;
                }
                if (!$insts->emitsNothing($i)) {
                    $off += 4;
                }
            }
            if ($far === []) {
                // (no copy when every branch reaches: the list is the function's whole machine code)
                return $insts;
            }
            unset($labels);
            $out = new InstList();
            for ($i = 0; $i < $c; $i++) {
                $op = $insts->op[$i];
                $sym = $insts->sym[$i];
                if (isset($far[$i])) {
                    $skip = '.Lrelax' . (string)$n++;
                    $r = $insts->regs($i);
                    if ($op === 'bcond') {
                        $out->add('bcond', $r, $insts->imm[$i] ^ 1, $skip);
                    } else {
                        $out->add($op === 'cbz' ? 'cbnz' : 'cbz', $r, 0, $skip);
                    }
                    $out->add('b', [], 0, $sym);
                    $out->add('label', [], 0, $skip);
                } else {
                    $out->add($op, $insts->regs($i), $insts->imm[$i], $sym);
                }
            }
            $insts = $out;
        }
    }

    public function encode(InstList $insts): string
    {
        $this->relocOff = [];
        $this->relocSym = [];
        $this->relocType = [];
        $this->markOff = [];
        $this->markIn = [];
        $c = $insts->count();
        /** @var array<string, int> $labels */
        $labels = [];
        $off = 0;
        for ($i = 0; $i < $c; $i++) {
            if ($insts->op[$i] === 'label') {
                $labels[$insts->sym[$i]] = $off;
            } elseif (!$insts->emitsNothing($i)) {
                $off += 4;
            }
        }
        $out = '';
        $off = 0;
        for ($i = 0; $i < $c; $i++) {
            $op = $insts->op[$i];
            if ($op === 'label' || $op === 'note') {
                continue;
            }
            $in = $insts->at($i);
            if ($op === 'loc' || $op === 'cfi') {
                $this->markOff[] = $off;
                $this->markIn[] = $in;
                continue;
            }
            try {
                $word = $this->word($in, $off, $labels);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (arm64 op `' . $op . '`)');
            }
            // (four chr()s: ~7x cheaper than pack('V') per word)
            $out .= \chr($word & 0xFF) . \chr(($word >> 8) & 0xFF) . \chr(($word >> 16) & 0xFF) . \chr(($word >> 24) & 0xFF);
            $off += 4;
        }
        return $out;
    }

    /** @param array<string, int> $labels */
    private function word(Inst $in, int $off, array $labels): int
    {
        $r = $in->r;
        $imm = $in->imm;
        $code = self::OPS[$in->op] ?? 0;
        switch ($code) {
            case 1:
                return $this->wide(0xD2800000, $in);
            case 2:
                return $this->wide(0xF2800000, $in);
            case 3:
                return $this->wide(0x92800000, $in);
            case 4:
                return 0xAA0003E0 | ($this->reg($r, 1) << 16) | $this->reg($r, 0);
            case 5:
                return 0x91000000 | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 6:
                return $this->alu(0x8B000000, $r);
            case 7:
                return $this->alu(0xCB000000, $r);
            case 8:
                return $this->alu(0xAB000000, $r);
            case 9:
                return $this->alu(0xEB000000, $r);
            case 10:
                return $this->alu(0x8A000000, $r);
            case 11:
                return $this->alu(0xAA000000, $r);
            case 12:
                return $this->alu(0xCA000000, $r);
            case 13:
                return $this->alu(0x9B007C00, $r);
            case 14:
                return $this->alu(0x9AC00C00, $r);
            case 15:
                return $this->alu(0x9AC02000, $r);
            case 16:
                return $this->alu(0x9AC02800, $r);
            case 17:
                return $this->alu(0x9AC02400, $r);
            case 18:
                return $this->alu(0x9BC07C00, $r);
            case 19:
                return 0x9B008000 | ($this->reg($r, 2) << 16) | ($this->reg($r, 3) << 10)
                    | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 20:
                return 0x91000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 21:
                return 0xD1000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 22:
                return 0x91400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 23:
                return 0xD1400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 24:
                return 0x8B206000 | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 25:
                return 0xD3400000 | ((-$this->shift($imm) & 63) << 16) | ((63 - $imm) << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 26:
                return 0xD3400000 | ($this->shift($imm) << 16) | (63 << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 27:
                return 0x93400000 | ($this->shift($imm) << 16) | (63 << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 28:
                return $this->alu(0x9B407C00, $r);
            case 29:
                return 0xB100001F | $this->imm12($imm) | ($this->reg($r, 0) << 5);
            case 30:
                return 0x92000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 31:
                return 0xB2000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 32:
                return 0xD2000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 33:
                return 0xEB0003E0 | ($this->reg($r, 1) << 16) | $this->reg($r, 0);
            case 34:
                return 0xDA800400 | ($this->reg($r, 2) << 16) | ($this->cond($imm) << 12) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 116:
                return 0x9A800000 | ($this->reg($r, 2) << 16) | ($this->cond($imm) << 12) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 35:
                return 0xEB00001F | ($this->reg($r, 1) << 16) | ($this->reg($r, 0) << 5);
            case 36:
                return 0xF100001F | $this->imm12($imm) | ($this->reg($r, 0) << 5);
            case 37:
                return 0x9A9F07E0 | (($this->cond($imm) ^ 1) << 12) | $this->reg($r, 0);
            case 80:
                // ccmp Xn, Xm, #4 (Z), cond: compare when cond holds, else flags = Z
                return 0xFA400004 | ($this->reg($r, 1) << 16) | ($this->cond($imm) << 12) | ($this->reg($r, 0) << 5);
            case 38:
                return 0x14000000 | $this->branch($in->sym, $off, $labels, 26);
            case 39:
                return 0x54000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->cond($imm);
            case 40:
                return 0xB4000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->reg($r, 0);
            case 41:
                return 0xB5000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->reg($r, 0);
            case 42:
                $this->reloc($off, $in->sym, Reloc::BRANCH26);
                return 0x94000000;
            case 43:
                return 0xD65F03C0;
            case 44:
                return 0xD63F0000 | ($this->reg($r, 0) << 5);
            case 45:
                return 0xF9400000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 46:
                return 0xF9000000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 47:
                return 0xF8400000 | $this->unscaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 48:
                return 0xF8000000 | $this->unscaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 49:
                return $this->pair(0xA9800000, $r, $imm);
            case 50:
                return $this->pair(0xA8C00000, $r, $imm);
            case 51:
                return $this->pair(0xA9000000, $r, $imm);
            case 52:
                return $this->pair(0xA9400000, $r, $imm);
            case 53:
                return $this->pair(0x6D000000, $r, $imm);
            case 54:
                return $this->pair(0x6D400000, $r, $imm);
            case 55:
                $this->reloc($off, $in->sym, Reloc::PAGE21 | ($in->imm << Reloc::ADDEND_SHIFT));
                return 0x90000000 | $this->reg($r, 0);
            case 56:
                $this->reloc($off, $in->sym, Reloc::PAGEOFF12 | ($in->imm << Reloc::ADDEND_SHIFT));
                return 0x91000000 | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 57:
                return $this->alu(0x1E602800, $r);
            case 58:
                return $this->alu(0x1E603800, $r);
            case 59:
                return $this->alu(0x1E600800, $r);
            case 60:
                return $this->alu(0x1E601800, $r);
            case 61:
                return $this->unary(0x1E604000, $r);
            case 62:
                return $this->unary(0x1E60C000, $r);
            case 63:
                return $this->unary(0x1E614000, $r);
            case 64:
                return $this->unary(0x1E61C000, $r);
            case 65:
                return $this->unary(0x1E654000, $r);
            case 66:
                return $this->unary(0x1E64C000, $r);
            case 67:
                return $this->unary(0x9E670000, $r);
            case 68:
                return $this->unary(0x9E660000, $r);
            case 69:
                return $this->unary(0x9E620000, $r);
            case 70:
                return $this->unary(0x9E780000, $r);
            case 71:
                return 0x1E602000 | ($this->reg($r, 1) << 16) | ($this->reg($r, 0) << 5);
            case 72:
                return 0x1E602008 | ($this->reg($r, 0) << 5);
            case 73:
                return 0x39400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 74:
                return 0x39000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 75:
                return 0xFD400000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 76:
                return 0xFD000000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 77:
                if ($imm < 0 || $imm > 0xFFFF) {
                    throw new \LogicException("brk imm out of range: $imm");
                }
                return 0xD4200000 | ($imm << 5);
            case 78:
                return 0x38606800 | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 117:
                // add Xd, Xn, Xm, lsl #imm
                return $this->alu(0x8B000000, $r) | ($this->shift($imm) << 10);
            case 118:
                return $this->alu(0xF8606800, $r) | ($imm === 3 ? 0x1000 : 0);
            case 119:
                return $this->alu(0xF8206800, $r) | ($imm === 3 ? 0x1000 : 0);
            case 120:
                return $this->alu(0xFC606800, $r) | ($imm === 3 ? 0x1000 : 0);
            case 121:
                return $this->alu(0xFC206800, $r) | ($imm === 3 ? 0x1000 : 0);
            case 122:
                // ubfx Xd, Xn, #lsb, #width: imm = lsb | width << 8
                return 0xD3400000 | (($imm & 63) << 16) | (((($imm & 63) + ($imm >> 8) - 1) & 63) << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 79:
                return 0x38206800 | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            // NEON (register numbers are V registers unless noted)
            case 81:
                // dup Vd.2d, Xn
                return $this->unary(0x4E080C00, $r);
            case 82:
                // dup Vd.16b, Wn
                return $this->unary(0x4E010C00, $r);
            case 83:
            case 84:
                // ldr / str Qt, [Xn, #imm] (imm a multiple of 16)
                if ($imm < 0 || $imm > 65520 || ($imm & 15) !== 0) {
                    throw new \LogicException("ldr/str q offset out of range: $imm");
                }
                return ($in->op === 'vldq' ? 0x3DC00000 : 0x3D800000) | (($imm >> 4) << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 85:
                // ldp Qt1, Qt2, [Xn, #imm]
                if ($imm < -1024 || $imm > 1008 || ($imm & 15) !== 0) {
                    throw new \LogicException("ldp q offset out of range: $imm");
                }
                return 0xAD400000 | ((($imm >> 4) & 0x7F) << 15) | ($this->reg($r, 1) << 10) | ($this->reg($r, 2) << 5) | $this->reg($r, 0);
            case 86:
                return $this->alu(0x6EE08C00, $r);
            case 87:
                return $this->alu(0x6E208C00, $r);
            case 88:
                return $this->alu(0x4EA01C00, $r);
            case 89:
                return $this->alu(0x6E601C00, $r);
            case 90:
                // addp Dd, Vn.2d
                return $this->unary(0x5EF1B800, $r);
            case 91:
                // addv Bd, Vn.16b
                return $this->unary(0x4E31B800, $r);
            case 92:
                // shrn Vd.8b, Vn.8h, #4: a 4-bit mask per byte lane
                return $this->unary(0x0F0C8400, $r);
            case 93:
                return $this->unary(0xDAC00000, $r);
            case 94:
                return $this->unary(0xDAC01000, $r);
            case 95:
            case 96:
            case 97:
                // crc32b / h / w Wd, Wn, Wm (sz = 0 / 1 / 2)
                return $this->alu(0x1AC04000 | (($code - 95) << 10), $r);
            case 98:
                // crc32x Wd, Wn, Xm
                return $this->alu(0x9AC04C00, $r);
            case 99:
            case 100:
                // ldr / str Xt, [Xn, sym@PAGEOFF + addend]: the linker writes the scaled offset
                $this->reloc($off, $in->sym, Reloc::PAGEOFF12_LD64 | ($in->imm << Reloc::ADDEND_SHIFT));
                return ($code === 99 ? 0xF9400000 : 0xF9000000) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 101:
                return 0xB1000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 102:
                return 0xF1000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 103:
                // rev64 Vd.16b, Vn.16b
                return $this->unary(0x4E200800, $r);
            case 104:
                // ext Vd.16b, Vn.16b, Vm.16b, #imm
                if ($imm < 0 || $imm > 15) {
                    throw new \LogicException("ext index out of range: $imm");
                }
                return $this->alu(0x6E000000 | ($imm << 11), $r);
            case 105:
                // tbl Vd.16b, {Vn.16b - Vn+3.16b}, Vm.16b
                return $this->alu(0x4E006000, $r);
            case 106:
                // movi Vd.16b, #imm8
                if ($imm < 0 || $imm > 255) {
                    throw new \LogicException("movi byte out of range: $imm");
                }
                return 0x4F00E400 | (($imm >> 5) << 16) | (($imm & 31) << 5) | $this->reg($r, 0);
            case 107:
                return $this->alu(0x6E201C00, $r);
            case 108:
                // cmlt Vd.16b, Vn.16b, #0
                return $this->unary(0x4E20A800, $r);
            case 109:
                // cmhs Vd.16b, Vn.16b, Vm.16b (unsigned Vn >= Vm)
                return $this->alu(0x6E203C00, $r);
            case 110:
                return $this->alu(0x4E201C00, $r);
            case 111:
                // tbl Vd.16b, {Vn.16b, Vn+1.16b}, Vm.16b
                return $this->alu(0x4E002000, $r);
            case 112:
                // ushr Vd.16b, Vn.16b, #1..8
                if ($imm < 1 || $imm > 8) {
                    throw new \LogicException("ushr shift out of range: $imm");
                }
                return $this->unary(0x6F000400 | ((16 - $imm) << 16), $r);
            case 113:
                return $this->alu(0x6E204400, $r);
            case 114:
                return $this->alu(0x4E208C00, $r);
            case 115:
                // ins Vd.d[1], Xn
                return $this->unary(0x4E181C00, $r);
        }
        throw new \LogicException("unknown arm64 op: {$in->op}");
    }

    /** @param int[] $r */
    private function reg(array $r, int $i): int
    {
        if (!isset($r[$i]) || $r[$i] < 0 || $r[$i] > 31) {
            throw new \LogicException("bad register operand $i");
        }
        return $r[$i];
    }

    /** @param int[] $r */
    private function alu(int $base, array $r): int
    {
        return $base | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
    }

    /** @param int[] $r */
    private function unary(int $base, array $r): int
    {
        return $base | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
    }

    private function wide(int $base, Inst $in): int
    {
        $imm = $in->imm;
        if ($imm < 0 || $imm > 0x3FFFF) {
            throw new \LogicException("wide-move imm out of range: $imm");
        }
        return $base | (($imm >> 16) << 21) | (($imm & 0xFFFF) << 5) | $this->reg($in->r, 0);
    }

    private function imm12(int $imm): int
    {
        if ($imm < 0 || $imm > 4095) {
            throw new \LogicException("imm12 out of range: $imm");
        }
        return $imm << 10;
    }

    /**
     * 64-bit logical-immediate field (N, immr, imms), or -1: a single rotated run of ones in an element of 64, 32, 16,
     * 8, 4 or 2 bits, repeated (`0x00FF00FF00FF00FF`, `0x3F0000003F`).
     */
    public static function bitmask(int $v): int
    {
        if ($v === 0 || $v === -1) {
            return -1;
        }
        $e = 64;
        while ($e > 2) {
            $h = $e >> 1;
            $m = (1 << $h) - 1;
            if ((($v >> $h) & $m) !== ($v & $m)) {
                break;
            }
            $e = $h;
        }
        $n = 0;
        $s = -1;
        for ($i = 0; $i < $e; $i++) {
            $bit = ($v >> $i) & 1;
            $prev = ($v >> (($i + $e - 1) & ($e - 1))) & 1;
            $n += $bit;
            if ($bit === 1 && $prev === 0) {
                if ($s >= 0) {
                    return -1;
                }
                $s = $i;
            }
        }
        // imms: the element size as leading ones, then the run's length - 1
        return ($e === 64 ? 1 << 22 : 0) | ((($e - $s) & ($e - 1)) << 16) | (((-2 * $e) & 0x3F | ($n - 1)) << 10);
    }

    private function logical(int $imm): int
    {
        $f = self::bitmask($imm);
        if ($f < 0) {
            throw new \LogicException('not a logical immediate: ' . $imm);
        }
        return $f;
    }

    private function shift(int $imm): int
    {
        if ($imm < 0 || $imm > 63) {
            throw new \LogicException("shift out of range: $imm");
        }
        return $imm;
    }

    private function cond(int $c): int
    {
        if ($c < 0 || $c > 13) {
            throw new \LogicException("bad condition: $c");
        }
        return $c;
    }

    private function scaled(int $imm): int
    {
        if ($imm < 0 || $imm > 32760 || ($imm & 7) !== 0) {
            throw new \LogicException("ldr/str offset out of range: $imm");
        }
        return ($imm >> 3) << 10;
    }

    private function unscaled(int $imm): int
    {
        if ($imm < -256 || $imm > 255) {
            throw new \LogicException("ldur/stur offset out of range: $imm");
        }
        return ($imm & 0x1FF) << 12;
    }

    /** @param int[] $r */
    private function pair(int $base, array $r, int $imm): int
    {
        if ($imm < -512 || $imm > 504 || ($imm & 7) !== 0) {
            throw new \LogicException("ldp/stp offset out of range: $imm");
        }
        return $base | ((($imm >> 3) & 0x7F) << 15) | ($this->reg($r, 1) << 10)
            | ($this->reg($r, 2) << 5) | $this->reg($r, 0);
    }

    /** @param array<string, int> $labels */
    private function branch(string $label, int $off, array $labels, int $bits): int
    {
        if (!isset($labels[$label])) {
            throw new \LogicException("undefined label: $label");
        }
        $delta = $labels[$label] - $off;
        $words = $delta >> 2;
        $lim = 1 << ($bits - 1);
        if ($words < -$lim || $words >= $lim) {
            throw new \LogicException("branch to $label out of range");
        }
        return $words & ((1 << $bits) - 1);
    }
}
