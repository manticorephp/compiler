<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Object helpers for {@see Runtime}, generated as LIR on demand. Layout and refcount
 * word are the {@see MemoryAbi} object exactly (tag word `RC_TAG_MAGIC` at -8, descriptor
 * at `OBJECT_DESCRIPTOR_OFFSET`, packed rc word at `OBJECT_RC_WORD_OFFSET`, handle word 0),
 * so prelude PHP reading an object by those offsets sees the LLVM path's shape.
 * The collector bits of the rc word are never set and never cleared (no cycle collector).
 */
final class ObjectRuntime
{
    public const NEW = '__nrt_obj_new';
    public const RETAIN = '__nrt_obj_retain';
    public const RELEASE = '__nrt_obj_release';
    public const CID_IN = '__nrt_cid_in';
    public const FIND = '__nrt_find';

    public static function owns(string $name): bool
    {
        return $name === self::NEW || $name === self::RETAIN || $name === self::RELEASE
            || $name === self::CID_IN || $name === self::FIND;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::NEW) {
            $this->alloc($b);
        } elseif ($name === self::RETAIN) {
            $p = $b->param();
            $this->nullRet($b, $p);
            $b->st($b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), 1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
            $b->ret();
        } elseif ($name === self::RELEASE) {
            $this->release($b);
        } else {
            $this->search($b, $name === self::FIND);
        }
    }

    private function nullRet(LirBuilder $b, int $p): void
    {
        $z = $b->block();
        $go = $b->block();
        $b->cbr('eq', $p, 0, true, $z, $go);
        $b->at($z);
        $b->ret();
        $b->at($go);
    }

    /** `obj_new(size, desc)`: zeroed block + tag word; desc, rc 1, handle 0. */
    private function alloc(LirBuilder $b): void
    {
        $size = $b->param();
        $desc = $b->param();
        $base = $b->call('calloc', [$b->k(1), $b->addi($size, 8)]);
        $b->st($b->k(MemoryAbi::RC_TAG_MAGIC), $base, 0);
        $p = $b->addi($base, -MemoryAbi::RC_TAG_OFFSET);
        $b->st($desc, $p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $b->st($b->k(1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $b->ret($p);
    }

    /** The low field of an rc word, sign-extended (`RC_SIGN_SHIFT`). */
    private function rcOf(LirBuilder $b, int $w): int
    {
        $s = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $s, [$w], MemoryAbi::RC_SIGN_SHIFT));
        $r = $b->f->newVreg();
        $b->emit(new LirOp('asri', $r, [$s], MemoryAbi::RC_SIGN_SHIFT));
        return $r;
    }

    /**
     * `__mir_rc_release` minus the collector: rc − 1; at ≤ 0 the descriptor's drop fn runs
     * (destructor, then the members), and the block is freed unless the drop resurrected it.
     */
    private function release(LirBuilder $b): void
    {
        $p = $b->param();
        $this->nullRet($b, $p);
        $w = $b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), -1);
        $b->st($w, $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $dead = $b->block();
        $live = $b->block();
        $b->cbr('gt', $this->rcOf($b, $w), 0, true, $live, $dead);
        $b->at($live);
        $b->ret();
        $b->at($dead);
        $fn = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET);
        $drop = $b->block();
        $free = $b->block();
        $b->cbr('eq', $fn, 0, true, $free, $drop);
        $b->at($drop);
        $b->emit(new LirOp('calli', -1, [$fn, $p]));
        $back = $b->block();
        $b->cbr('gt', $this->rcOf($b, $b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET)), 0, true, $back, $free);
        $b->at($back);
        $b->ret();
        $b->at($free);
        $b->call('free', [$b->addi($p, MemoryAbi::RC_TAG_OFFSET)], false);
        $b->ret();
    }

    /**
     * Binary search of a sorted table: `cid_in(cid, tab, n)` over `n` i64 class ids → 1 / 0;
     * `find(tab, n, cid)` over `n` rows `{i64 cid, ptr fn}` → fn / 0.
     */
    private function search(LirBuilder $b, bool $rows): void
    {
        if ($rows) {
            $tab = $b->param();
            $n = $b->param();
            $cid = $b->param();
        } else {
            $cid = $b->param();
            $tab = $b->param();
            $n = $b->param();
        }
        $lo = $b->k(0);
        $hi = $b->f->newVreg();
        $b->mov($hi, $n);
        $test = $b->block();
        $body = $b->block();
        $hit = $b->block();
        $ne = $b->block();
        $less = $b->block();
        $more = $b->block();
        $miss = $b->block();
        $b->at($test);
        $b->cbr('lt', $lo, $hi, false, $body, $miss);
        $b->at($body);
        $mid = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $mid, [$b->op('add', $lo, $hi)], 1));
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$mid], $rows ? 4 : 3));
        $at = $b->op('add', $tab, $off);
        $v = $b->ld($at, 0);
        $b->cbr('eq', $v, $cid, false, $hit, $ne);
        $b->at($hit);
        $b->ret($rows ? $b->ld($at, 8) : $b->k(1));
        $b->at($ne);
        $b->cbr('lt', $v, $cid, false, $less, $more);
        $b->at($less);
        $b->addi($mid, 1, $lo);
        $b->br($test);
        $b->at($more);
        $b->mov($hi, $mid);
        $b->br($test);
        $b->at($miss);
        $b->ret($b->k(0));
    }
}
