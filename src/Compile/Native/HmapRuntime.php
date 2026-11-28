<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The native insertion-ordered hash tables behind Manticore\Ds\Map / Set (`__mc_hmap_*` builtins), generated as LIR
 * on demand next to {@see Runtime}. One header block per table in {@see MemoryAbi}'s `HMAP_*` layout (EmitLlvm's
 * `RuntimeLibrary::hmap` is the other owner of the same rules): entries appended in insertion order, a delete
 * tombstones its entry and leaves a dead u32 index slot (an empty one when the next slot is empty), an entry owns its
 * key and value cells (put retains, delete / clear / free drop, key / val hand out a +1). The u32 index slots are read
 * and written through the 8-byte word at the slot, so the index carries {@see SLACK} bytes past its last slot.
 * Keys: int, string, object (by identity); anything else answers -2. The PHP twins are src/Runtime/Stdlib/HMap.php.
 */
final class HmapRuntime
{
    public const FREE = '__nrt_hmap_free';
    public const CLONE = '__nrt_hmap_clone';
    /** the builtins this runtime answers, as `__mc_hmap_<op>` => `__nrt_hmap_<op>` (shape: RuntimeLibrary::hmapSig) */
    public const OPS = ['alloc', 'free', 'len', 'epoch', 'find', 'key', 'val', 'put', 'delat', 'del', 'next', 'clear', 'clone'];
    private const HASH = '__nrt_hmap_hash';
    private const FINDH = '__nrt_hmap_findh';
    private const IXINS = '__nrt_hmap_ixins';
    private const REINDEX = '__nrt_hmap_reindex';
    private const COMPACT = '__nrt_hmap_compact';
    private const DROPALL = '__nrt_hmap_dropall';
    private const SLACK = 8;
    private const U32 = 0xFFFFFFFF;
    private const EMPTY = 0xFFFFFFFF;
    private const DEAD = MemoryAbi::HMAP_SLOT_DEAD & 0xFFFFFFFF;
    private const NUL = MemoryAbi::CELL_NULL;
    private const PM = MemoryAbi::CELL_PAYLOAD_MASK;

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_hmap_');
    }

    /** The op of builtin `$fn` this runtime answers (`__mc_hmap_put` → `put`), '' for any other name. */
    public static function op(string $fn): string
    {
        if (!\str_starts_with($fn, '__mc_hmap_')) {
            return '';
        }
        $op = \substr($fn, 10);
        return \in_array($op, self::OPS, true) ? $op : '';
    }

    public function gen(LirBuilder $b, string $name): void
    {
        match (\substr($name, \strlen('__nrt_hmap_'))) {
            'hash' => $this->hash($b),
            'findh' => $this->findh($b),
            'ixins' => $this->ixins($b),
            'reindex' => $this->reindex($b),
            'compact' => $this->compact($b),
            'dropall' => $this->dropall($b),
            'alloc' => $this->alloc($b),
            'free' => $this->free($b),
            'len' => $b->ret($b->ld($b->param(), MemoryAbi::HMAP_LEN_OFFSET)),
            'epoch' => $b->ret($b->ld($b->param(), MemoryAbi::HMAP_EPOCH_OFFSET)),
            'find' => $this->find($b),
            'key' => $this->key($b),
            'val' => $this->val($b),
            'put' => $this->put($b),
            'delat' => $this->delat($b),
            'del' => $this->del($b),
            'next' => $this->next($b),
            'clear' => $this->clear($b),
            'clone' => $this->clone($b),
        };
    }

    private static function un(LirBuilder $b, string $op, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$v], $k));
        return $d;
    }

    private static function isSet(LirBuilder $b, int $h): int
    {
        return $b->op('and', $b->ld($h, MemoryAbi::HMAP_FLAGS_OFFSET), $b->k(MemoryAbi::HMAP_FLAG_SET));
    }

    /** Entry bytes of table `$h`: the set form has no value column. */
    private static function stride(LirBuilder $b, int $h): int
    {
        return $b->op('sub', $b->k(MemoryAbi::HMAP_ENTRY_SIZE_MAP),
            $b->op('mul', self::isSet($b, $h), $b->k(MemoryAbi::HMAP_ENTRY_SIZE_MAP - MemoryAbi::HMAP_ENTRY_SIZE_SET)));
    }

    private static function ent(LirBuilder $b, int $h, int $e): int
    {
        return $b->op('add', $b->ld($h, MemoryAbi::HMAP_ENTRIES_OFFSET), $b->op('mul', $e, self::stride($b, $h)));
    }

    private static function slotAddr(LirBuilder $b, int $ix, int $s): int
    {
        return $b->op('add', $ix, self::un($b, 'lsli', $s, 2));
    }

    private static function slotLd(LirBuilder $b, int $ix, int $s): int
    {
        return $b->op('and', $b->ld(self::slotAddr($b, $ix, $s), 0), $b->k(self::U32));
    }

    private static function slotSt(LirBuilder $b, int $ix, int $s, int $v): void
    {
        $p = self::slotAddr($b, $ix, $s);
        $keep = $b->op('and', $b->ld($p, 0), $b->k(~self::U32));
        $b->st($b->op('orr', $keep, $b->op('and', $v, $b->k(self::U32))), $p, 0);
    }

    private static function bump(LirBuilder $b, int $h, int $off, int $by): void
    {
        $b->st($b->addi($b->ld($h, $off), $by), $h, $off);
    }

    /** A REF cell's target value; any other word as is. */
    private static function deref(LirBuilder $b, int $c): int
    {
        $v = $b->f->newVreg();
        $b->mov($v, $c);
        $tg = $b->block();
        $rf = $b->block();
        $done = $b->block();
        $b->cbr('hi', $c, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $tg, $done);
        $b->at($tg);
        $t = $b->op('and', self::un($b, 'lsri', $c, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::CELL_TAG_MASK));
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_REF, true, $rf, $done);
        $b->at($rf);
        $b->mov($v, $b->ld($b->op('and', $c, $b->k(self::PM)), MemoryAbi::REF_VALUE_OFFSET));
        $b->at($done);
        return $v;
    }

    /** splitmix64's finalizer, masked to 63 bits (a live hash is never {@see MemoryAbi::HMAP_TOMB_HASH}). */
    private static function mix(LirBuilder $b, int $x): int
    {
        $x = $b->op('eor', $x, self::un($b, 'lsri', $x, 30));
        $x = $b->op('mul', $x, $b->k(-4658895280553007687));
        $x = $b->op('eor', $x, self::un($b, 'lsri', $x, 27));
        $x = $b->op('mul', $x, $b->k(-7723592293110705685));
        $x = $b->op('eor', $x, self::un($b, 'lsri', $x, 31));
        return $b->op('and', $x, $b->k(\PHP_INT_MAX));
    }

    /** `hash(key)` (dereferenced) → its 63-bit hash; -2 for a key that is not an int, string or object. */
    private function hash(LirBuilder $b): void
    {
        $k = $b->param();
        $tg = $b->block();
        $bad = $b->block();
        $b->cbr('hi', $k, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $tg, $bad);
        $b->at($bad);
        $b->ret($b->k(-2));
        $b->at($tg);
        $t = $b->op('and', self::un($b, 'lsri', $k, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::CELL_TAG_MASK));
        $p = $b->op('and', $k, $b->k(self::PM));
        foreach ([MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_OBJ] as $tt) {
            $hit = $b->block();
            $n = $b->block();
            $b->cbr('eq', $t, $tt, true, $hit, $n);
            $b->at($hit);
            $x = match ($tt) {
                MemoryAbi::CELL_TAG_INT => self::un($b, 'asri', self::un($b, 'lsli', $k, 16), 16),
                MemoryAbi::CELL_TAG_BIGINT => $b->ld($p, 0),
                MemoryAbi::CELL_TAG_PTR => $b->call('__nrt_hash_str', [$p]),
                default => self::un($b, 'lsri', $p, 4),
            };
            $b->ret(self::mix($b, $x));
            $b->at($n);
        }
        $b->ret($b->k(-2));
    }

    /** `findh(h, key, hash)` → the entry of `key` (dereferenced), -1 when absent. */
    private function findh(LirBuilder $b): void
    {
        $h = $b->param();
        $key = $b->param();
        $hash = $b->param();
        $mask = $b->ld($h, MemoryAbi::HMAP_MASK_OFFSET);
        $ix = $b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET);
        $s = $b->op('and', $hash, $mask);
        $loop = $b->block();
        $miss = $b->block();
        $c0 = $b->block();
        $chk = $b->block();
        $cmp = $b->block();
        $slow = $b->block();
        $hit = $b->block();
        $next = $b->block();
        $b->at($loop);
        $sl = self::slotLd($b, $ix, $s);
        $b->cbr('eq', $sl, $b->k(self::EMPTY), false, $miss, $c0);
        $b->at($c0);
        $b->cbr('eq', $sl, $b->k(self::DEAD), false, $next, $chk);
        $b->at($chk);
        $ep = self::ent($b, $h, $sl);
        $b->cbr('eq', $b->ld($ep, MemoryAbi::HMAP_ENTRY_HASH), $hash, false, $cmp, $next);
        $b->at($cmp);
        $kk = $b->ld($ep, MemoryAbi::HMAP_ENTRY_KEY);
        $b->cbr('eq', $kk, $key, false, $hit, $slow);
        $b->at($slow);
        $b->cbr('ne', $b->call(CellRuntime::SAME, [$kk, $key, $b->k(0)]), 0, true, $hit, $next);
        $b->at($next);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->br($loop);
        $b->at($hit);
        $b->ret($sl);
        $b->at($miss);
        $b->ret($b->k(-1));
    }

    /** `ixins(h, hash, e)`: entry `e` into the first empty or dead slot of its probe run. */
    private function ixins(LirBuilder $b): void
    {
        $h = $b->param();
        $hash = $b->param();
        $e = $b->param();
        $mask = $b->ld($h, MemoryAbi::HMAP_MASK_OFFSET);
        $ix = $b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET);
        $s = $b->op('and', $hash, $mask);
        $loop = $b->block();
        $put = $b->block();
        $next = $b->block();
        $b->at($loop);
        $b->cbr('hs', self::slotLd($b, $ix, $s), $b->k(self::DEAD), false, $put, $next);
        $b->at($next);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->br($loop);
        $b->at($put);
        self::slotSt($b, $ix, $s, $e);
        $b->ret();
    }

    private static function newIndex(LirBuilder $b, int $h, int $slots): void
    {
        $bytes = self::un($b, 'lsli', $slots, 2);
        $np = $b->call('malloc', [$b->addi($bytes, self::SLACK)]);
        $b->call('memset', [$np, $b->k(255), $b->addi($bytes, self::SLACK)], false);
        $b->st($np, $h, MemoryAbi::HMAP_INDEX_OFFSET);
        $b->st($b->addi($slots, -1), $h, MemoryAbi::HMAP_MASK_OFFSET);
    }

    /** Every index slot back to empty. */
    private static function wipeIndex(LirBuilder $b, int $h): void
    {
        $bytes = self::un($b, 'lsli', $b->addi($b->ld($h, MemoryAbi::HMAP_MASK_OFFSET), 1), 2);
        $b->call('memset', [$b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET), $b->k(255), $bytes], false);
    }

    /** `reindex(h, slots)`: a fresh index of `slots` slots over the live entries. */
    private function reindex(LirBuilder $b): void
    {
        $h = $b->param();
        $slots = $b->param();
        $b->call('free', [$b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET)], false);
        self::newIndex($b, $h, $slots);
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $e = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $ins = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $e, $used, false, $body, $done);
        $b->at($body);
        $eh = $b->ld(self::ent($b, $h, $e), MemoryAbi::HMAP_ENTRY_HASH);
        $b->cbr('eq', $eh, $b->k(MemoryAbi::HMAP_TOMB_HASH), false, $next, $ins);
        $b->at($ins);
        $b->call(self::IXINS, [$h, $eh, $e], false);
        $b->at($next);
        $b->addi($e, 1, $e);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /** `compact(h)`: the live entries slid down over the tombstones (order kept), the index rebuilt, epoch bumped. */
    private function compact(LirBuilder $b): void
    {
        $h = $b->param();
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $st = self::stride($b, $h);
        $e = $b->k(0);
        $j = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $keep = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $e, $used, false, $body, $done);
        $b->at($body);
        $ep = self::ent($b, $h, $e);
        $b->cbr('eq', $b->ld($ep, MemoryAbi::HMAP_ENTRY_HASH), $b->k(MemoryAbi::HMAP_TOMB_HASH), false, $next, $keep);
        $b->at($keep);
        $b->call('memmove', [self::ent($b, $h, $j), $ep, $st], false);
        $b->addi($j, 1, $j);
        $b->at($next);
        $b->addi($e, 1, $e);
        $b->br($test);
        $b->at($done);
        $b->st($j, $h, MemoryAbi::HMAP_USED_OFFSET);
        self::bump($b, $h, MemoryAbi::HMAP_EPOCH_OFFSET, 1);
        $b->call(self::REINDEX, [$h, $b->addi($b->ld($h, MemoryAbi::HMAP_MASK_OFFSET), 1)], false);
        $b->ret();
    }

    private function alloc(LirBuilder $b): void
    {
        $isSet = $b->param();
        $h = $b->call('calloc', [$b->k(1), $b->k(MemoryAbi::HMAP_HEADER_SIZE)]);
        $b->st($b->op('and', $isSet, $b->k(MemoryAbi::HMAP_FLAG_SET)), $h, MemoryAbi::HMAP_FLAGS_OFFSET);
        $b->st($b->k(MemoryAbi::HMAP_MIN_CAP), $h, MemoryAbi::HMAP_CAP_OFFSET);
        $b->st($b->call('malloc', [$b->op('mul', self::stride($b, $h), $b->k(MemoryAbi::HMAP_MIN_CAP))]), $h, MemoryAbi::HMAP_ENTRIES_OFFSET);
        self::newIndex($b, $h, $b->k(MemoryAbi::HMAP_MIN_CAP * 2));
        $b->ret($h);
    }

    /** The key and (map) value cells of entry `$ep`, unless a tombstone, through `$fn` (retain / drop). */
    private static function entCells(LirBuilder $b, int $h, int $ep, string $fn): void
    {
        $go = $b->block();
        $val = $b->block();
        $done = $b->block();
        $b->cbr('eq', $b->ld($ep, MemoryAbi::HMAP_ENTRY_HASH), $b->k(MemoryAbi::HMAP_TOMB_HASH), false, $done, $go);
        $b->at($go);
        $b->call($fn, [$b->ld($ep, MemoryAbi::HMAP_ENTRY_KEY)], false);
        $b->cbr('ne', self::isSet($b, $h), 0, true, $done, $val);
        $b->at($val);
        $b->call($fn, [$b->ld($ep, MemoryAbi::HMAP_ENTRY_VAL)], false);
        $b->at($done);
    }

    /** `dropall(h, old, used, rev)`: the cells of the `used` entries of detached buffer `old` (last to first when `rev`), then the buffer. */
    private function dropall(LirBuilder $b): void
    {
        $h = $b->param();
        $old = $b->param();
        $used = $b->param();
        $rev = $b->param();
        $st = self::stride($b, $h);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $r = $b->block();
        $f = $b->block();
        $go = $b->block();
        $done = $b->block();
        $e = $b->f->newVreg();
        $b->at($test);
        $b->cbr('lt', $i, $used, false, $body, $done);
        $b->at($body);
        $b->mov($e, $i);
        $b->cbr('ne', $rev, 0, true, $r, $f);
        $b->at($r);
        $b->mov($e, $b->op('sub', $b->addi($used, -1), $i));
        $b->at($f);
        $b->at($go);
        self::entCells($b, $h, $b->op('add', $old, $b->op('mul', $e, $st)), CellRuntime::DROP);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $b->call('free', [$old], false);
        $b->ret();
    }

    /** A fresh empty entry buffer of `$cap` entries in place (length, used 0, epoch bumped, index wiped); → the old buffer. */
    private static function detach(LirBuilder $b, int $h, int $cap): int
    {
        $old = $b->ld($h, MemoryAbi::HMAP_ENTRIES_OFFSET);
        $b->st($b->call('malloc', [$b->op('mul', $cap, self::stride($b, $h))]), $h, MemoryAbi::HMAP_ENTRIES_OFFSET);
        $b->st($cap, $h, MemoryAbi::HMAP_CAP_OFFSET);
        $b->st($b->k(0), $h, MemoryAbi::HMAP_USED_OFFSET);
        $b->st($b->k(0), $h, MemoryAbi::HMAP_LEN_OFFSET);
        self::bump($b, $h, MemoryAbi::HMAP_EPOCH_OFFSET, 1);
        self::wipeIndex($b, $h);
        return $old;
    }

    /** php releases a table's entries last to first; a destructor that re-fills the table is drained again. */
    private function free(LirBuilder $b): void
    {
        $h = $b->param();
        $out = $b->block();
        $again = $b->block();
        $drop = $b->block();
        $fr = $b->block();
        $b->cbr('eq', $h, 0, true, $out, $again);
        $b->at($again);
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $b->cbr('eq', $used, 0, true, $fr, $drop);
        $b->at($drop);
        $old = self::detach($b, $h, $b->k(MemoryAbi::HMAP_MIN_CAP));
        $b->call(self::DROPALL, [$h, $old, $used, $b->k(1)], false);
        $b->br($again);
        $b->at($fr);
        $b->call('free', [$b->ld($h, MemoryAbi::HMAP_ENTRIES_OFFSET)], false);
        $b->call('free', [$b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET)], false);
        $b->call('free', [$h], false);
        $b->at($out);
        $b->ret();
    }

    private function find(LirBuilder $b): void
    {
        $h = $b->param();
        $key = self::deref($b, $b->param());
        $hash = $b->call(self::HASH, [$key]);
        $bad = $b->block();
        $go = $b->block();
        $b->cbr('eq', $hash, $b->k(-2), false, $bad, $go);
        $b->at($bad);
        $b->ret($b->k(-2));
        $b->at($go);
        $b->ret($b->call(self::FINDH, [$h, $key, $hash]));
    }

    private function key(LirBuilder $b): void
    {
        $h = $b->param();
        $e = $b->param();
        $v = $b->ld(self::ent($b, $h, $e), MemoryAbi::HMAP_ENTRY_KEY);
        $b->call(CellRuntime::RETAIN, [$v], false);
        $b->ret($v);
    }

    private function val(LirBuilder $b): void
    {
        $h = $b->param();
        $e = $b->param();
        $set = $b->block();
        $map = $b->block();
        $b->cbr('ne', self::isSet($b, $h), 0, true, $set, $map);
        $b->at($set);
        $b->ret($b->k(self::NUL));
        $b->at($map);
        $v = $b->ld(self::ent($b, $h, $e), MemoryAbi::HMAP_ENTRY_VAL);
        $b->call(CellRuntime::RETAIN, [$v], false);
        $b->ret($v);
    }

    /** `put(h, key, val)` → -2 invalid key, 0 replaced (a map's old value dies after the store), 1 appended. */
    private function put(LirBuilder $b): void
    {
        $h = $b->param();
        $key = self::deref($b, $b->param());
        $val = $b->param();
        $hash = $b->call(self::HASH, [$key]);
        $bad = $b->block();
        $go = $b->block();
        $b->cbr('eq', $hash, $b->k(-2), false, $bad, $go);
        $b->at($bad);
        $b->ret($b->k(-2));
        $b->at($go);
        $e = $b->call(self::FINDH, [$h, $key, $hash]);
        $upd = $b->block();
        $upd2 = $b->block();
        $retz = $b->block();
        $miss = $b->block();
        $b->cbr('ge', $e, 0, true, $upd, $miss);
        $b->at($upd);
        $b->cbr('ne', self::isSet($b, $h), 0, true, $retz, $upd2);
        $b->at($upd2);
        $vp = $b->addi(self::ent($b, $h, $e), MemoryAbi::HMAP_ENTRY_VAL);
        $b->call(CellRuntime::RETAIN, [$val], false);
        $old = $b->ld($vp, 0);
        $b->st($val, $vp, 0);
        $b->call(CellRuntime::DROP, [$old], false);
        $b->at($retz);
        $b->ret($b->k(0));
        $b->at($miss);
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $len = $b->ld($h, MemoryAbi::HMAP_LEN_OFFSET);
        $c1 = $b->block();
        $comp = $b->block();
        $grow = $b->block();
        $b->cbr('ge', $used, MemoryAbi::HMAP_MIN_CAP, true, $c1, $grow);
        $b->at($c1);
        $tb = $b->op('sub', $used, $len);
        $b->cbr('gt', $b->op('add', $tb, $tb), $len, false, $comp, $grow);
        $b->at($comp);
        $b->call(self::COMPACT, [$h], false);
        $b->at($grow);
        $cap = $b->ld($h, MemoryAbi::HMAP_CAP_OFFSET);
        $regrow = $b->block();
        $idx = $b->block();
        $b->cbr('eq', $b->ld($h, MemoryAbi::HMAP_USED_OFFSET), $cap, false, $regrow, $idx);
        $b->at($regrow);
        $nc = $b->op('add', $cap, $cap);
        $b->st($b->call('realloc', [$b->ld($h, MemoryAbi::HMAP_ENTRIES_OFFSET), $b->op('mul', $nc, self::stride($b, $h))]), $h, MemoryAbi::HMAP_ENTRIES_OFFSET);
        $b->st($nc, $h, MemoryAbi::HMAP_CAP_OFFSET);
        $b->at($idx);
        $slots = $b->addi($b->ld($h, MemoryAbi::HMAP_MASK_OFFSET), 1);
        $q = self::un($b, 'lsli', $b->addi($b->ld($h, MemoryAbi::HMAP_USED_OFFSET), 1), 2);
        $rein = $b->block();
        $app = $b->block();
        $b->cbr('gt', $q, $b->op('mul', $slots, $b->k(3)), false, $rein, $app);
        $b->at($rein);
        $b->call(self::REINDEX, [$h, $b->op('add', $slots, $slots)], false);
        $b->at($app);
        $u = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $ep = self::ent($b, $h, $u);
        $b->st($hash, $ep, MemoryAbi::HMAP_ENTRY_HASH);
        $b->call(CellRuntime::RETAIN, [$key], false);
        $b->st($key, $ep, MemoryAbi::HMAP_ENTRY_KEY);
        $wval = $b->block();
        $fin = $b->block();
        $b->cbr('ne', self::isSet($b, $h), 0, true, $fin, $wval);
        $b->at($wval);
        $b->call(CellRuntime::RETAIN, [$val], false);
        $b->st($val, $ep, MemoryAbi::HMAP_ENTRY_VAL);
        $b->at($fin);
        $b->call(self::IXINS, [$h, $hash, $u], false);
        $b->st($b->addi($u, 1), $h, MemoryAbi::HMAP_USED_OFFSET);
        self::bump($b, $h, MemoryAbi::HMAP_LEN_OFFSET, 1);
        self::bump($b, $h, MemoryAbi::HMAP_EPOCH_OFFSET, 1);
        $b->ret($b->k(1));
    }

    /** `delat(h, e)` → 1: entry `e` tombstoned, its slot dead (empty before an empty slot), its cells dropped last. */
    private function delat(LirBuilder $b): void
    {
        $h = $b->param();
        $e = $b->param();
        $ep = self::ent($b, $h, $e);
        $hash = $b->ld($ep, MemoryAbi::HMAP_ENTRY_HASH);
        $dk = $b->ld($ep, MemoryAbi::HMAP_ENTRY_KEY);
        $dv = $b->f->newVreg();
        $b->mov($dv, $b->k(self::NUL));
        $map = $b->block();
        $go = $b->block();
        $b->cbr('ne', self::isSet($b, $h), 0, true, $go, $map);
        $b->at($map);
        $b->mov($dv, $b->ld($ep, MemoryAbi::HMAP_ENTRY_VAL));
        $b->at($go);
        $b->st($b->k(MemoryAbi::HMAP_TOMB_HASH), $ep, MemoryAbi::HMAP_ENTRY_HASH);
        self::bump($b, $h, MemoryAbi::HMAP_LEN_OFFSET, -1);
        $mask = $b->ld($h, MemoryAbi::HMAP_MASK_OFFSET);
        $ix = $b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET);
        $s = $b->op('and', $hash, $mask);
        $loop = $b->block();
        $next = $b->block();
        $found = $b->block();
        $b->at($loop);
        $b->cbr('eq', self::slotLd($b, $ix, $s), $e, false, $found, $next);
        $b->at($next);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->br($loop);
        $b->at($found);
        $mark = $b->f->newVreg();
        $b->mov($mark, $b->k(self::DEAD));
        $em = $b->block();
        $st = $b->block();
        $b->cbr('eq', self::slotLd($b, $ix, $b->op('and', $b->addi($s, 1), $mask)), $b->k(self::EMPTY), false, $em, $st);
        $b->at($em);
        $b->mov($mark, $b->k(self::EMPTY));
        $b->at($st);
        self::slotSt($b, $ix, $s, $mark);
        $b->call(CellRuntime::DROP, [$dk], false);
        $b->call(CellRuntime::DROP, [$dv], false);
        $b->ret($b->k(1));
    }

    private function del(LirBuilder $b): void
    {
        $h = $b->param();
        $key = self::deref($b, $b->param());
        $hash = $b->call(self::HASH, [$key]);
        $no = $b->block();
        $go = $b->block();
        $hit = $b->block();
        $b->cbr('eq', $hash, $b->k(-2), false, $no, $go);
        $b->at($go);
        $e = $b->call(self::FINDH, [$h, $key, $hash]);
        $b->cbr('ge', $e, 0, true, $hit, $no);
        $b->at($hit);
        $b->ret($b->call('__nrt_hmap_delat', [$h, $e]));
        $b->at($no);
        $b->ret($b->k(0));
    }

    /** `next(h, e)` → the first live entry at or past `e`, -1 at the end. */
    private function next(LirBuilder $b): void
    {
        $h = $b->param();
        $e = $b->f->newVreg();
        $b->mov($e, $b->param());
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $test = $b->block();
        $body = $b->block();
        $nx = $b->block();
        $hit = $b->block();
        $miss = $b->block();
        $b->at($test);
        $b->cbr('lt', $e, $used, false, $body, $miss);
        $b->at($body);
        $b->cbr('eq', $b->ld(self::ent($b, $h, $e), MemoryAbi::HMAP_ENTRY_HASH), $b->k(MemoryAbi::HMAP_TOMB_HASH), false, $nx, $hit);
        $b->at($nx);
        $b->addi($e, 1, $e);
        $b->br($test);
        $b->at($hit);
        $b->ret($e);
        $b->at($miss);
        $b->ret($b->k(-1));
    }

    private function clear(LirBuilder $b): void
    {
        $h = $b->param();
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $old = self::detach($b, $h, $b->ld($h, MemoryAbi::HMAP_CAP_OFFSET));
        $b->call(self::DROPALL, [$h, $old, $used, $b->k(0)], false);
        $b->ret();
    }

    private function clone(LirBuilder $b): void
    {
        $h = $b->param();
        $n = $b->call('malloc', [$b->k(MemoryAbi::HMAP_HEADER_SIZE)]);
        $b->call('memcpy', [$n, $h, $b->k(MemoryAbi::HMAP_HEADER_SIZE)], false);
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $st = self::stride($b, $h);
        $ne = $b->call('malloc', [$b->op('mul', $b->ld($h, MemoryAbi::HMAP_CAP_OFFSET), $st)]);
        $b->call('memcpy', [$ne, $b->ld($h, MemoryAbi::HMAP_ENTRIES_OFFSET), $b->op('mul', $used, $st)], false);
        $b->st($ne, $n, MemoryAbi::HMAP_ENTRIES_OFFSET);
        $ib = self::un($b, 'lsli', $b->addi($b->ld($h, MemoryAbi::HMAP_MASK_OFFSET), 1), 2);
        $ni = $b->call('malloc', [$b->addi($ib, self::SLACK)]);
        $b->call('memcpy', [$ni, $b->ld($h, MemoryAbi::HMAP_INDEX_OFFSET), $b->addi($ib, self::SLACK)], false);
        $b->st($ni, $n, MemoryAbi::HMAP_INDEX_OFFSET);
        $e = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $e, $used, false, $body, $done);
        $b->at($body);
        self::entCells($b, $n, self::ent($b, $n, $e), CellRuntime::RETAIN);
        $b->addi($e, 1, $e);
        $b->br($test);
        $b->at($done);
        $b->ret($n);
    }

    /** The cycle collector's walk ({@see CycleRuntime::E_HMAP}): each live entry's key and (map) value cell through `$cell`. */
    public static function kids(LirBuilder $b, int $h, int $act, string $cell): void
    {
        $go = $b->block();
        $done = $b->block();
        $b->cbr('eq', $h, 0, true, $done, $go);
        $b->at($go);
        $used = $b->ld($h, MemoryAbi::HMAP_USED_OFFSET);
        $e = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $live = $b->block();
        $val = $b->block();
        $next = $b->block();
        $b->at($test);
        $b->cbr('lt', $e, $used, false, $body, $done);
        $b->at($body);
        $ep = self::ent($b, $h, $e);
        $b->cbr('eq', $b->ld($ep, MemoryAbi::HMAP_ENTRY_HASH), $b->k(MemoryAbi::HMAP_TOMB_HASH), false, $next, $live);
        $b->at($live);
        $b->call($cell, [$b->ld($ep, MemoryAbi::HMAP_ENTRY_KEY), $act], false);
        $b->cbr('ne', self::isSet($b, $h), 0, true, $next, $val);
        $b->at($val);
        $b->call($cell, [$b->ld($ep, MemoryAbi::HMAP_ENTRY_VAL), $act], false);
        $b->at($next);
        $b->addi($e, 1, $e);
        $b->br($test);
        $b->at($done);
    }
}
