<?php

namespace Compile\Native;

/**
 * Removes side-effect-free ops whose result nothing reads, to a fixpoint (reverse sweep per round).
 * A dead `param` goes only while its index is below every ABI's argument-register count (6): past that it may be
 * stack-passed, and Isel finds a stack argument's slot by counting the stack `param` ops that precede it.
 * Loads (but the shadow stack's depth word, marked `bt`), stores, calls (refcount, arena, output) and trapping div / mod / fdiv / shl / sar always stay: those four
 * trap only with `imm` 0 (divisor or amount not proven safe), so with `imm` 1 (and, for shifts, 2) they go like arithmetic.
 */
final class Dce
{
    private const PURE = ['const' => true, 'mov' => true, 'add' => true, 'sub' => true, 'mul' => true,
        'and' => true, 'orr' => true, 'eor' => true, 'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true,
        'asri' => true, 'smulh' => true, 'neg' => true, 'bnot' => true, 'cset' => true, 'sel' => true, 'eqany' => true, 'msub' => true,
        'andi' => true, 'orri' => true, 'eori' => true, 'smod2' => true, 'fslot' => true, 'adr' => true,
        'fconst' => true, 'fadd' => true, 'fsub' => true, 'fmul' => true, 'fneg' => true, 'fabs' => true,
        'fsqrt' => true, 'frintm' => true, 'frintp' => true, 'i2f' => true, 'f2i' => true, 'ldh' => true,
        'shr' => true, 'umulh' => true, 'fbits' => true, 'bitsf' => true, 'crc32' => true];

    public static function run(LirFunc $f): void
    {
        $uses = $f->vregZeros();
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $uses[$s]++;
                }
            }
        }
        do {
            $changed = false;
            foreach ($f->blocks as $b) {
                /** @var LirOp[] $kept */
                $kept = [];
                $gone = false;
                for ($i = \count($b->ops) - 1; $i >= 0; $i--) {
                    $op = $b->ops[$i];
                    $dead = $op->dst >= 0 && $uses[$op->dst] === 0
                        && (isset(self::PURE[$op->op]) || ($op->op === 'ld' && $op->sym === 'bt')
                            || ($op->op === 'param' && $op->imm < 6)
                            || (($op->op === 'div' || $op->op === 'mod' || $op->op === 'fdiv') && $op->imm === 1)
                            || (($op->op === 'shl' || $op->op === 'sar') && $op->imm !== 0));
                    if ($dead) {
                        foreach ($op->srcs as $s) {
                            $uses[$s]--;
                        }
                        $changed = true;
                        $gone = true;
                        continue;
                    }
                    $kept[] = $op;
                }
                if (!$gone) {
                    // (a block that lost nothing keeps its list)
                    continue;
                }
                // (not array_reverse: its prelude body answers a cell-keyed array, which re-keyed `LirBlock::$ops`
                // program-wide — scanDocListKeyPromote — and erased every op read to a cell)
                /** @var LirOp[] $ops */
                $ops = [];
                for ($i = \count($kept) - 1; $i >= 0; $i--) {
                    $ops[] = $kept[$i];
                }
                $b->ops = $ops;
            }
        } while ($changed);
    }
}
