<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Frame slots back into registers (inliner.md §3.2). A by-ref argument's `fslot` is copied in before the
 * call and out after it; once the callee is inlined, the slot is read and written only here. A slot qualifies
 * when every vreg holding its address (defined only by `fslot i`, or by `mov` from such a vreg) is used only as
 * the base of `ld` / `st` / `ldf` / `stf` at offset 0, or copied into another such
 * vreg: never stored, passed to a call or computed with. Then nothing else can address it (a frame slot is
 * private to its frame), and it becomes a vreg (no initial value: Lower stores a slot before any read of it,
 * and an initial def would start the vreg's live range at the entry and defeat the allocator's copy coalescing): `st v,[a]` → `mov s, v`, `ld d,[a]` → `mov d, s`. A slot used both
 * as an integer and as a float (Lower reuses one slot index for the by-ref args of successive calls) gets one
 * vreg per class: Lower types every access of one call's slot by the param's value class (it refuses a by-ref
 * argument of another class), so a float load never reads an integer store.
 */
final class SlotPromote
{
    public static function run(LirFunc $f): void
    {
        if ($f->frameSlots === 0) {
            return;
        }
        /** @var array<int, int> $slot address vreg → slot; -1 = defined otherwise too */
        $slot = [];
        /** @var array<int, int> $movFrom vreg → the source of its `mov` defs (-1: several) */
        $movFrom = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst < 0) {
                    continue;
                }
                $d = $op->dst;
                if ($op->op === 'fslot') {
                    $slot[$d] = isset($slot[$d]) && $slot[$d] !== $op->imm ? -1 : $op->imm;
                } elseif ($op->op === 'mov') {
                    $movFrom[$d] = isset($movFrom[$d]) && $movFrom[$d] !== $op->srcs[0] ? -1 : $op->srcs[0];
                    $slot[$d] = isset($slot[$d]) && $slot[$d] !== -2 ? -1 : -2;
                } else {
                    $slot[$d] = -1;
                }
            }
        }
        do {
            $changed = false;
            foreach ($movFrom as $d => $s) {
                if ($slot[$d] !== -2) {
                    continue;
                }
                $to = $s >= 0 ? ($slot[$s] ?? -1) : -1;
                if ($to !== -2) {
                    $slot[$d] = $to;
                    $changed = true;
                }
            }
        } while ($changed);
        /** @var array<int, bool> $bad slot → disqualified (a `ld` / `st` at the guard offset is not an access of the slot) */
        $bad = [];
        /** @var array<int, int> $kind slot → 1 integer, 2 float */
        $kind = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $i => $s) {
                    $sl = $slot[$s] ?? -1;
                    if ($sl < 0) {
                        continue;
                    }
                    if (self::guard($op, $i)) {
                        continue;
                    }
                    $k = 0;
                    if (($op->op === 'ld' || $op->op === 'ldf') && $i === 0 && $op->imm === 0) {
                        $k = $op->op === 'ld' ? 1 : 2;
                    } elseif (($op->op === 'st' || $op->op === 'stf') && $i === 1 && $op->imm === 0) {
                        $k = $op->op === 'st' ? 1 : 2;
                    } elseif ($op->op === 'mov' && ($slot[$op->dst] ?? -1) === $sl) {
                        continue;
                    }
                    if ($k === 0) {
                        $bad[$sl] = true;
                    }
                    $kind[$sl] = ($kind[$sl] ?? $k) | $k;
                }
            }
        }
        /** @var array<int, array<int, int>> $reg slot → class (1 integer, 2 float) → its vreg */
        $reg = [];
        foreach ($kind as $sl => $k) {
            if (!isset($bad[$sl])) {
                if (($k & 1) !== 0) {
                    $reg[$sl][1] = $f->newVreg();
                }
                if (($k & 2) !== 0) {
                    $reg[$sl][2] = $f->newFvreg();
                }
            }
        }
        if ($reg === []) {
            return;
        }
        foreach ($f->blocks as $b) {
            $dropped = false;
            foreach ($b->ops as $i => $op) {
                $base = $op->op === 'ld' || $op->op === 'ldf' ? $op->srcs[0] : ($op->op === 'st' || $op->op === 'stf' ? $op->srcs[1] : -1);
                $sl = $base >= 0 ? ($slot[$base] ?? -1) : -1;
                if ($sl < 0 || !isset($reg[$sl])) {
                    continue;
                }
                if ($op->imm === MemoryAbi::REF_MAGIC_OFFSET) {
                    // the guard word of a promoted slot: nothing to store, reads as the zero it held
                    if ($op->op === 'st') {
                        unset($b->ops[$i]);
                        $dropped = true;
                    } else {
                        $b->ops[$i] = new LirOp('const', $op->dst, [], 0);
                    }
                    continue;
                }
                $r = $reg[$sl][$op->op === 'ldf' || $op->op === 'stf' ? 2 : 1];
                $b->ops[$i] = $op->op === 'ld' || $op->op === 'ldf'
                    ? new LirOp('mov', $op->dst, [$r])
                    : new LirOp('mov', $r, [$op->srcs[0]]);
            }
            if ($dropped) {
                $b->ops = \array_values($b->ops);
            }
        }
    }

    /** Is operand `$i` of `$op` the base of an access to the guard word before a slot? */
    private static function guard(LirOp $op, int $i): bool
    {
        return $op->imm === MemoryAbi::REF_MAGIC_OFFSET && ($op->op === 'ld' && $i === 0 || $op->op === 'st' && $i === 1);
    }
}
