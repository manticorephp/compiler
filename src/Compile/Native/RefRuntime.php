<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Reference helpers for {@see Runtime}, generated as LIR on demand (docs/design/native/references.md §3.2).
 * A box is the {@see MemoryAbi} reference box exactly: `[magic @-8, value @0, rc @8]`, the pointer every
 * holder keeps is `data` (so a box pointer is also a value-slot address). A module cell is a static box in
 * `__DATA,__data` with rc {@see MemoryAbi::REF_RC_STATIC}: retain / release skip it.
 */
final class RefRuntime
{
    public const NEW = '__nrt_ref_new';
    public const RETAIN = '__nrt_ref_retain';
    /** Release by the box value's kind: '' scalar, s string, o object, a array, ab array of scalars (buffer only), c cell. */
    public const REL = '__nrt_ref_rel';
    /** The release slow path of {@see REL} (count reached 0): the value by kind, then the box. */
    public const FREE = '__nrt_ref_free';
    public const SLOT = '__nrt_a_ref_slot';

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_ref_') || \str_starts_with($name, self::SLOT);
    }

    /** The release helper for a box value of rc flavor `$fl` ({@see \Compile\Mir\Ownership::boxValueFlavor}); null = no native helper. */
    public static function relFor(string $fl): ?string
    {
        if ($fl === '') {
            return self::REL;
        }
        if ($fl === 'str') {
            return self::REL . '_s';
        }
        if ($fl === 'obj') {
            return self::REL . '_o';
        }
        if ($fl === 'cell') {
            return self::REL . '_c';
        }
        if (\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) {
            return self::REL . (\str_contains($fl, 'buf') ? '_ab' : '_a');
        }
        return null;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::NEW) {
            $v = $b->param();
            $base = $b->call('malloc', [$b->k(MemoryAbi::REF_BOX_BYTES)]);
            $b->st($b->k(MemoryAbi::REF_TAG_MAGIC), $base, 0);
            $d = $b->addi($base, -MemoryAbi::REF_MAGIC_OFFSET);
            $b->st($v, $d, MemoryAbi::REF_VALUE_OFFSET);
            $b->st($b->k(1), $d, MemoryAbi::REF_RC_OFFSET);
            $b->ret($d);
        } elseif ($name === self::RETAIN) {
            $d = $b->param();
            $rc = $this->counted($b, $d);
            $b->st($b->addi($rc, 1), $d, MemoryAbi::REF_RC_OFFSET);
            $b->ret();
        } elseif (\str_starts_with($name, self::FREE)) {
            $this->free($b, \substr($name, \strlen(self::FREE)));
        } elseif (\str_starts_with($name, self::REL)) {
            $this->release($b, \substr($name, \strlen(self::REL)));
        } else {
            $this->refSlot($b, \substr($name, \strlen(self::SLOT)));
        }
    }

    /** null or static box → return; else the rc word. */
    private function counted(LirBuilder $b, int $d): int
    {
        $out = $b->block();
        $go = $b->block();
        $live = $b->block();
        $b->cbr('eq', $d, 0, true, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $rc = $b->ld($d, MemoryAbi::REF_RC_OFFSET);
        $b->cbr('lt', $rc, 0, true, $out, $live);
        $b->at($live);
        return $rc;
    }

    private function release(LirBuilder $b, string $k): void
    {
        $d = $b->param();
        $rc = $this->counted($b, $d);
        $n = $b->addi($rc, -1);
        $keep = $b->block();
        $free = $b->block();
        $b->cbr('ne', $n, 0, true, $keep, $free);
        $b->at($keep);
        $b->st($n, $d, MemoryAbi::REF_RC_OFFSET);
        $b->ret();
        $b->at($free);
        $b->call(self::FREE . $k, [$d], false);
        $b->ret();
    }

    private function free(LirBuilder $b, string $k): void
    {
        $d = $b->param();
        $sym = ['' => '', '_s' => Runtime::RELEASE, '_o' => ObjectRuntime::RELEASE, '_a' => ArrayRuntime::RELEASE, '_ab' => ArrayRuntime::RELEASE_BUF, '_c' => CellRuntime::DROP][$k];
        if ($sym !== '') {
            $b->call($sym, [$b->ld($d, MemoryAbi::REF_VALUE_OFFSET)], false);
        }
        $b->call('free', [$b->addi($d, MemoryAbi::REF_MAGIC_OFFSET)], false);
        $b->ret();
    }

    /**
     * `a_ref_slot{,_s,_c}(slot, key, null) → element address`: separate the array at `*slot` in place (a
     * shared buffer is copied; the slot owns its count), vivify a missing key with the channel's `null`
     * word, write the possibly new header back to `*slot`, answer the element word's address. Chainable:
     * the answer is the slot of the next level.
     */
    private function refSlot(LirBuilder $b, string $k): void
    {
        $slot = $b->param();
        $key = $b->param();
        $null = $b->param();
        $a = $b->call(ArrayRuntime::COW, [$b->ld($slot, 0)]);
        $lookup = ['' => ArrayRuntime::LOOKUP, '_s' => ArrayRuntime::LOOKUP_S, '_c' => ArrayRuntime::LOOKUP_C][$k];
        $set = ['' => ArrayRuntime::SET, '_s' => ArrayRuntime::SET_S, '_c' => ArrayRuntime::SET_C][$k];
        $p = $b->call($lookup, [$a, $key]);
        $miss = $b->block();
        $done = $b->block();
        $b->cbr('eq', $p, 0, true, $miss, $done);
        $b->at($miss);
        $b->emit(new LirOp('call', $a, [$a, $key, $null], 0, false, $set));
        $b->emit(new LirOp('call', $p, [$a, $key], 0, false, $lookup));
        $b->at($done);
        $b->st($a, $slot, 0);
        $b->ret($p);
    }
}
