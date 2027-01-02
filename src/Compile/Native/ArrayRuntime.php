<?php

namespace Compile\Native;

use Compile\Debug;
use Compile\MemoryAbi;

/**
 * The unified-array helpers of a native program, generated as LIR next to {@see Runtime}.
 *
 * Layout and algorithms are the LLVM path's (`UnifiedArrayRuntime`, MemoryAbi §4.1): the
 * tag word at -8, the 56-byte header, packed i64 slots or 24-byte hashed entries, the v16
 * bucket index (linear probing over `(h32 << 32) | (entry + 1)` words, FNV-1a + fmix64 for a
 * string key, the folded golden-ratio multiply for an int key, built lazily at 8 entries),
 * tombstone unset with compaction on the next full walk, and php's int-string key rule.
 * Ownership is the buffer-only model: retain / release are rc ± 1, and the keys and the
 * elements (by the element hint) are dropped once, when the count reaches 0.
 *
 * An empty array is NULL until its first write: every helper accepts NULL, and a mutator
 * hands back a fresh heap buffer for it.
 */
final class ArrayRuntime
{
    public const ALLOC = '__nrt_a_alloc';
    public const ALLOC_A = '__nrt_a_alloc_a';
    public const RETAIN = '__nrt_a_retain';
    public const RELEASE = '__nrt_a_release';
    public const RELEASE_BUF = '__nrt_a_release_buf';
    public const COPY = '__nrt_a_copy';
    public const COW = '__nrt_a_cow';
    public const GET = '__nrt_a_get';
    public const SET = '__nrt_a_set';
    public const APPEND = '__nrt_a_append';
    public const HAS = '__nrt_a_has';
    public const UNSET = '__nrt_a_unset';
    public const GET_S = '__nrt_a_get_s';
    public const SET_S = '__nrt_a_set_s';
    public const HAS_S = '__nrt_a_has_s';
    public const UNSET_S = '__nrt_a_unset_s';
    public const GET_C = '__nrt_a_get_c';
    /** `lookup*(a, key)`: the ADDRESS of the element word, 0 when absent — one probe for `??`. */
    public const LOOKUP = '__nrt_a_lookup';
    public const LOOKUP_S = '__nrt_a_lookup_s';
    public const LOOKUP_C = '__nrt_a_lookup_c';
    public const SET_C = '__nrt_a_set_c';
    public const HAS_C = '__nrt_a_has_c';
    public const UNSET_C = '__nrt_a_unset_c';
    public const COUNT = '__nrt_a_count';
    public const LIVE_LEN = '__nrt_a_live_len';
    public const KEY_CELL_AT = '__nrt_a_key_cell_at';
    public const CELL_STR = CellRuntime::STR;
    public const CELL_RETAIN = CellRuntime::RETAIN;
    public const CELL_DROP = CellRuntime::DROP;
    public const STR_EQ = '__nrt_str_eq';
    public const IN_ARRAY = '__nrt_a_in';
    public const IN_ARRAY_S = '__nrt_a_in_s';
    public const SUM_F = '__nrt_a_sum_f';
    public const IMPLODE = '__nrt_a_implode';
    /** `implode_n(sep, a)` of an int / float array: the digits appended in place (an int straight, a float by `ftoa_buf`) */
    public const IMPLODE_N = '__nrt_a_implode_n';
    /** `sort_int(a)` → 1 with unshared `a` sorted in place when it is a packed raw-int list (no tombstones), else 0 untouched */
    public const SORT_INT = '__nrt_a_sort_int';
    /** `sort_str(a, fold)` / `rsort_str`: as SORT_INT for a packed raw-string list, ordered by strcmp (`fold` != 0: strcasecmp); stable */
    public const SORT_STR = '__nrt_a_sort_str';
    public const RSORT_STR = '__nrt_a_rsort_str';
    public const HAS_REFS = '__nrt_a_has_refs';
    /** `is_list(a)` → php's array_is_list (compacts tombstones first, as every live-position reader) */
    public const IS_LIST = '__nrt_a_is_list';
    /** `key_msg*(key)` → php's `Undefined array key 5` / `Undefined array key "y"`, +1 (the missing-key raise). */
    public const KEY_MSG = '__nrt_key_msg';
    public const KEY_MSG_S = '__nrt_key_msg_s';
    public const KEY_MSG_C = '__nrt_key_msg_c';
    /** `soff_msg_c(key)` → php's `Uninitialized string offset 5` for an int-valued key cell, +1 (a string base's miss). */
    public const SOFF_MSG_C = '__nrt_soff_msg_c';

    /** `(l, r)` → a fresh array: php's `l + r` over arrays of one element hint (keys of `l` win). */
    /** `(a)` → a fresh cell-hinted array with `a`'s keys and every element boxed; consumes the caller's reference to `a`. */
    public const CELLIFY = '__nrt_a_cellify';
    /** `(a, cases)` → a fresh cell-hinted array of `a`'s keys whose elements are the enum case singletons (`cases` + ordinal * `ENUM_REC` + 8) its ordinals name; consumes `a`. */
    public const ENUM_CELLS = '__nrt_a_enum_cells';
    /** `enum_cells2(a, cases)`: {@see ENUM_CELLS} one level down — an array of typed enum arrays as a cell array of cell arrays. */
    public const ENUM_CELLS2 = '__nrt_a_enum_cells2';
    /** `(a, hint, site, suffix)`: `a` (borrowed) as a buffer of element class `hint` (+1), or 0 and php's TypeError. */
    public const TYPED = '__nrt_a_typed';
    /** `(a, classId, site, suffix)`: cell array `a` (borrowed) as a typed enum array (ordinals under the INT hint, +1), or 0 and php's TypeError for an element that is not a case of enum class `classId`. */
    public const ENUM_ORDS = '__nrt_a_enum_ords';
    /** `(a, desc, site, suffix)`: {@see TYPED} through nested arrays (`array<string, int[]>`): `desc` points at the level hints, outer first (ARR … the leaf class), 0xFF-terminated. */
    public const TYPED_DEEP = '__nrt_a_typed_deep';
    /** `(a, kind, inner)` → 0 when every element of `a` meets a docblock element claim (`kind` an `ARRAY_ELEM_HINT_*`,
     *  `inner` the nested claim of an ARR kind or 0), else the cell tag of the first that does not. Read-only. */
    public const CLAIM = '__nrt_a_claim';
    public const UNION = '__nrt_a_union';
    public const STR_KEYS = '__nrt_a_str_keys';
    public const SPREAD_C = '__nrt_a_spread_c';
    /** `(l, r, mode)`: mode 0 `==` (0/1), 1 `===` (0/1), 2 `<=>` (-1 / 0 / 1, 2 uncomparable) between two arrays. */
    public const CMP = '__nrt_a_cmp';
    /** `(a)` → `a` with every int key a string key (php's property names: a plain object's `foreach`); consumes `a`. */
    public const NAME_KEYS = '__nrt_a_name_keys';
    public const CMP_EQ = 0;
    public const CMP_SAME = 1;
    public const CMP_ORDER = 2;

    private const REALLOC = '__nrt_a_realloc';
    /** The release slow path (count reached 0): keys, elements, free. Kept a call ({@see Inline::outlined}). */
    public const DTOR = '__nrt_a_dtor';
    private const PROMOTE = '__nrt_a_promote';
    private const HINSERT = '__nrt_a_hinsert';
    private const PUSH = '__nrt_a_push';
    /** `push(a, kind, key, v)` → a: a new last entry of a hashed buffer (key and v consumed; the key must be absent) */
    public const PUSH_PUB = self::PUSH;
    private const FIND_INT = '__nrt_a_find_int';
    private const FIND_STR = '__nrt_a_find_str';
    /** `find_str(a, key)` of a hashed buffer: the entry index of string key `key` (taken as is: no int-key rule), -1 when absent */
    public const FIND_STR_PUB = self::FIND_STR;
    private const IX_BUILD = '__nrt_a_ix_build';
    private const IX_ADD = '__nrt_a_ix_add';
    private const IX_REMOVE = '__nrt_a_ix_remove';
    private const IX_DROP = '__nrt_a_ix_drop';
    private const COMPACT = '__nrt_a_compact';
    public const ELEM_DROP = '__nrt_a_elem_drop';
    private const ELEM_RETAIN = '__nrt_a_elem_retain';
    /** `elem_dup(w, flags) → w'`: the word a copy's slot holds, co-owned (REF cells: rc 1 unwraps, else shared). */
    public const ELEM_DUP = '__nrt_a_elem_dup';
    /**
     * `ref_next(a, pos, box, len0) → pos'` for a by-ref foreach bound per element: the position after the element that
     * is `cell(REF, box)` (at `pos`, else found by a scan: a shift moved it); not found (the body unset it) → `pos` when
     * the array shrank below `len0`, else `pos + 1`.
     * ponytail: O(n) scan only when the element moved; a freed box's address reused by a new REF in the same array
     * would match it.
     */
    public const REF_NEXT = '__nrt_a_ref_next';
    public const HASH_STR = '__nrt_hash_str';
    private const CANON = '__nrt_canon_int';
    private const CANON_V = 'nrt_canon_v';

    private const H = MemoryAbi::ARRAY_HEADER_SIZE;
    private const ESZ = MemoryAbi::ARRAY_ENTRY_SIZE;
    private const K_OFF = MemoryAbi::ARRAY_ENTRY_KEY_OFFSET;
    private const V_OFF = MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET;
    private const INDEX_THRESHOLD = 8;
    private const LOW32 = 4294967295;
    private const GOLDEN = -7046029254386353131;

    public function __construct(private Runtime $rt)
    {
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::ALLOC) {
            $this->alloc($b, false);
        } elseif ($name === self::ALLOC_A) {
            $this->alloc($b, true);
        } elseif ($name === self::REALLOC) {
            $this->realloc($b);
        } elseif ($name === self::RETAIN) {
            $this->retain($b);
        } elseif ($name === self::RELEASE) {
            $this->release($b, true);
        } elseif ($name === self::RELEASE_BUF) {
            $this->release($b, false);
        } elseif ($name === self::DTOR) {
            $this->dtor($b);
        } elseif ($name === self::ELEM_DROP) {
            $this->elemOp($b, false);
        } elseif ($name === self::ELEM_RETAIN) {
            $this->elemOp($b, true);
        } elseif ($name === self::ELEM_DUP) {
            $this->elemDup($b);
        } elseif ($name === self::REF_NEXT) {
            $this->refNext($b);
        } elseif ($name === self::COPY) {
            $this->copy($b);
        } elseif ($name === self::COW) {
            $this->cow($b);
        } elseif ($name === self::GET) {
            $this->getInt($b, 0);
        } elseif ($name === self::HAS) {
            $this->getInt($b, 1);
        } elseif ($name === self::SET) {
            $this->setInt($b);
        } elseif ($name === self::APPEND) {
            $this->append($b);
        } elseif ($name === self::PROMOTE) {
            $this->promote($b);
        } elseif ($name === self::HINSERT) {
            $this->hinsert($b);
        } elseif ($name === self::PUSH) {
            $this->push($b);
        } elseif ($name === self::UNSET) {
            $this->unsetInt($b);
        } elseif ($name === self::GET_S) {
            $this->getStr($b, 0);
        } elseif ($name === self::HAS_S) {
            $this->getStr($b, 1);
        } elseif ($name === self::SET_S) {
            $this->setStr($b);
        } elseif ($name === self::UNSET_S) {
            $this->unsetStr($b);
        } elseif ($name === self::LOOKUP) {
            $this->getInt($b, 2);
        } elseif ($name === self::LOOKUP_S) {
            $this->getStr($b, 2);
        } elseif ($name === self::GET_C || $name === self::LOOKUP_C || $name === self::HAS_C || $name === self::SET_C || $name === self::UNSET_C) {
            $this->cellKey($b, $name);
        } elseif ($name === self::FIND_INT) {
            $this->findInt($b);
        } elseif ($name === self::FIND_STR) {
            $this->findStr($b);
        } elseif ($name === self::IX_BUILD) {
            $this->ixBuild($b);
        } elseif ($name === self::IX_ADD) {
            $this->ixAdd($b);
        } elseif ($name === self::IX_REMOVE) {
            $this->ixRemove($b);
        } elseif ($name === self::IX_DROP) {
            $this->ixDrop($b);
        } elseif ($name === self::COMPACT) {
            $this->compact($b);
        } elseif ($name === self::LIVE_LEN) {
            $this->liveLen($b);
        } elseif ($name === self::COUNT) {
            $this->count($b);
        } elseif ($name === self::KEY_CELL_AT) {
            $this->keyCellAt($b);
        } elseif ($name === self::HASH_STR) {
            $this->hashStr($b);
        } elseif ($name === self::STR_EQ) {
            $this->strEq($b);
        } elseif ($name === self::CANON) {
            $this->canon($b);
        } elseif ($name === self::SORT_STR || $name === self::RSORT_STR) {
            $this->sortStr($b, $name === self::RSORT_STR);
        } elseif ($name === self::SORT_INT) {
            $this->sortInt($b);
        } elseif ($name === self::HAS_REFS) {
            $this->hasRefs($b);
        } elseif ($name === self::IS_LIST) {
            $this->isList($b);
        } elseif ($name === self::IN_ARRAY) {
            $this->inArray($b, false);
        } elseif ($name === self::IN_ARRAY_S) {
            $this->inArray($b, true);
        } elseif ($name === self::SUM_F) {
            $this->sumF($b);
        } elseif ($name === self::IMPLODE) {
            $this->implode($b);
        } elseif ($name === self::IMPLODE_N) {
            $this->implodeN($b);
        } elseif ($name === self::KEY_MSG || $name === self::KEY_MSG_S || $name === self::KEY_MSG_C || $name === self::SOFF_MSG_C) {
            $this->keyMsg($b, $name);
        } elseif ($name === self::STR_KEYS) {
            $this->strKeys($b);
        } elseif ($name === self::UNION) {
            $this->union($b);
        } elseif ($name === self::SPREAD_C) {
            $this->spreadC($b);
        } elseif ($name === self::CELLIFY) {
            $this->cellify($b);
        } elseif ($name === self::ENUM_CELLS) {
            $this->enumCells($b);
        } elseif ($name === self::ENUM_CELLS2) {
            $this->enumCells($b, true);
        } elseif ($name === self::CLAIM) {
            $this->claim($b);
        } elseif ($name === self::TYPED) {
            $this->typed($b);
        } elseif ($name === self::TYPED_DEEP) {
            $this->typedDeep($b);
        } elseif ($name === self::ENUM_ORDS) {
            $this->enumOrds($b);
        } elseif ($name === self::CMP) {
            $this->cmp($b);
        } elseif ($name === self::NAME_KEYS) {
            $this->nameKeys($b);
        } else {
            throw new \LogicException('native runtime: no array helper ' . $name);
        }
    }

    // ── small LIR idioms ──────────────────────────────────────────────

    private static function shl(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$a], $k));
        return $d;
    }

    private static function lsr(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $d, [$a], $k));
        return $d;
    }

    private static function andk(LirBuilder $b, int $a, int $k): int
    {
        return $b->op('and', $a, $b->k($k));
    }

    /** Address of hashed entry `$j` (fields at +H + field). */
    private static function entry(LirBuilder $b, int $a, int $j): int
    {
        return $b->op('add', $a, $b->op('mul', $j, $b->k(self::ESZ)));
    }

    /** Address of packed slot `$i` (the value at +H). */
    private static function slot(LirBuilder $b, int $a, int $i): int
    {
        return $b->op('add', $a, self::shl($b, $i, 3));
    }

    private static function hashed(LirBuilder $b, int $a): int
    {
        return self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_FLAG_HASHED);
    }

    private static function tombs(LirBuilder $b, int $flags): int
    {
        return self::andk($b, self::lsr($b, $flags, MemoryAbi::ARRAY_TOMB_SHIFT), MemoryAbi::ARRAY_TOMB_VALUE_MASK);
    }

    /** `if (a == 0) return <ret>` — `$ret` < 0: void. */
    private static function nullRet(LirBuilder $b, int $a, int $ret): void
    {
        $z = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $z, $go);
        $b->at($z);
        $ret >= 0 ? $b->ret($ret) : $b->ret();
        $b->at($go);
    }

    /** The folded golden-ratio int bucket hash (`intBucketHash`). */
    private static function ihash(LirBuilder $b, int $k): int
    {
        return $b->op('mul', $b->op('eor', $k, self::lsr($b, $k, 12)), $b->k(self::GOLDEN));
    }

    // ── allocation, rc, copy ──────────────────────────────────────────

    /** `alloc(cap, hashed)`: rc 1, empty; a hashed buffer holds at least 4 entries. */
    private function alloc(LirBuilder $b, bool $arena): void
    {
        $cap = $b->param();
        $h = $b->param();
        $packed = $b->block();
        $isH = $b->block();
        $mk = $b->block();
        $esz = $b->k(8);
        $b->cbr('eq', $h, 0, true, $packed, $isH);
        $b->at($isH);
        $b->mov($esz, $b->k(self::ESZ));
        $small = $b->block();
        $b->cbr('lt', $cap, 4, true, $small, $mk);
        $b->at($small);
        $b->mov($cap, $b->k(4));
        $b->br($mk);
        $b->at($packed);
        $b->at($mk);
        $bytes = $b->addi($b->op('mul', $cap, $esz), self::H + 8);
        $base = $arena ? $b->call(Runtime::ARENA_ALLOC, [$bytes]) : $this->blockAlloc($b, $bytes);
        $b->st($b->k($arena ? MemoryAbi::ARRAY_TAG_ARENA : MemoryAbi::ARRAY_TAG_MAGIC), $base, 0);
        $a = $b->addi($base, 8);
        $z = $b->k(0);
        $b->st($z, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $b->st($cap, $a, MemoryAbi::ARRAY_CAPACITY_OFFSET);
        $b->st($z, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->st($b->k(1), $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->st($h, $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->st($z, $a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->st($z, $a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b->ret($a);
    }

    /** `realloc(a, bytes)` (bytes: header + body): heap → libc realloc; arena → a fresh arena block, old abandoned. */
    private function realloc(LirBuilder $b): void
    {
        $a = $b->param();
        $bytes = $b->param();
        $ar = $b->block();
        $hp = $b->block();
        $base = $b->addi($a, -8);
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $ar, $hp);
        $b->at($hp);
        $b->ret($b->addi($this->blockRealloc($b, $a, $b->addi($bytes, 8)), 8));
        $b->at($ar);
        $esz = $b->addi(self::shl($b, self::hashed($b, $a), 4), 8);
        $old = $b->addi($b->op('mul', $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), $esz), self::H + 8);
        $nb = $b->call(Runtime::ARENA_ALLOC, [$b->addi($bytes, 8)]);
        $b->call('memcpy', [$nb, $base, $old], false);
        $b->ret($b->addi($nb, 8));
    }

    /**
     * The array block pool: LLVM's `__mir_pool_alloc` size classes (multiples of `POOL_GRAIN` up to `POOL_MAX_SMALL`),
     * one free list of malloc blocks per class. A block's class follows from its header (capacity × entry size), so
     * free needs no span lookup, and a pooled block stays a malloc chunk (libc `realloc` / `free` remain valid on it).
     * At most {@see APOOL_MAX} blocks wait per class; `NBE_CHECK` bypasses the pool.
     */
    private const APOOL = 'nrt_apool';
    private const APOOL_N = 'nrt_apool_n';
    private const APOOL_MAX = MemoryAbi::STRING_POOL_MAX;

    /** `$bytes` (tag word included) → a block base: off its class list, else malloc of the class size; big → malloc. */
    private function blockAlloc(LirBuilder $b, int $bytes): int
    {
        if (Program::$check) {
            return $b->call('malloc', [$bytes]);
        }
        $this->poolSyms();
        $r = $b->f->newVreg();
        $small = $b->block();
        $big = $b->block();
        $pop = $b->block();
        $mal = $b->block();
        $done = $b->block();
        $b->cbr('gt', $bytes, MemoryAbi::POOL_MAX_SMALL, true, $big, $small);
        $b->at($small);
        $off = self::shl($b, self::lsr($b, $b->addi($bytes, MemoryAbi::POOL_GRAIN - 1), 4), 3);
        $hp = $b->op('add', $b->adr(self::APOOL), $off);
        $h = $b->ld($hp, 0);
        $b->cbr('eq', $h, 0, true, $mal, $pop);
        $b->at($pop);
        $b->st($b->ld($h, 0), $hp, 0);
        $cp = $b->op('add', $b->adr(self::APOOL_N), $off);
        $b->st($b->addi($b->ld($cp, 0), -1), $cp, 0);
        $b->mov($r, $h);
        $b->br($done);
        $b->at($mal);
        $b->mov($r, $b->call('malloc', [self::shl($b, $off, 1)]));
        $b->br($done);
        $b->at($big);
        $b->mov($r, $b->call('malloc', [$bytes]));
        $b->at($done);
        return $r;
    }

    private function poolSyms(): void
    {
        $this->rt->bss[self::APOOL] = 8 * MemoryAbi::POOL_CLASSES;
        $this->rt->bss[self::APOOL_N] = 8 * MemoryAbi::POOL_CLASSES;
    }

    /** Bytes of `$a`'s block, tag word included: what {@see blockAlloc} was asked for at its capacity. */
    private static function blockBytes(LirBuilder $b, int $a): int
    {
        $esz = $b->addi(self::shl($b, self::hashed($b, $a), 4), 8);
        return $b->addi($b->op('mul', $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), $esz), self::H + 8);
    }

    /** `$a`'s block back to its class list (or libc when big / the list is full). */
    private function blockFree(LirBuilder $b, int $a): void
    {
        $base = $b->addi($a, -8);
        if (ObjectRuntime::$poison) {
            $this->poisonBlock($b, $base, self::blockBytes($b, $a));
            return;
        }
        if (Program::$check) {
            $b->call('free', [$base], false);
            return;
        }
        $this->blockFreeSized($b, $base, self::blockBytes($b, $a));
    }

    /** NBE_POOL_POISON=1: the freed block is filled with 0xDE and never reused or freed, so a dangling read meets a poisoned count or tag, and a second free of it traps ("double free of an array block"). */
    private function poisonBlock(LirBuilder $b, int $base, int $bytes): void
    {
        $this->rt->checkIf($b, 'eq', $b->ld($base, 0), $b->k(-2387225703656530210), 'double free of an array block');
        $b->call('memset', [$base, $b->k(0xDE), $bytes], false);
    }

    /** Block `$base` of `$bytes` (as {@see blockAlloc} was asked) back to its class list, or to libc past the class cap. */
    private function blockFreeSized(LirBuilder $b, int $base, int $bytes): void
    {
        if (ObjectRuntime::$poison) {
            $this->poisonBlock($b, $base, $bytes);
            return;
        }
        if (Program::$check) {
            $b->call('free', [$base], false);
            return;
        }
        $this->poolSyms();
        $small = $b->block();
        $lib = $b->block();
        $push = $b->block();
        $done = $b->block();
        $b->cbr('gt', $bytes, MemoryAbi::POOL_MAX_SMALL, true, $lib, $small);
        $b->at($small);
        $off = self::shl($b, self::lsr($b, $b->addi($bytes, MemoryAbi::POOL_GRAIN - 1), 4), 3);
        $cp = $b->op('add', $b->adr(self::APOOL_N), $off);
        $n = $b->ld($cp, 0);
        $b->cbr('ge', $n, self::APOOL_MAX, true, $lib, $push);
        $b->at($push);
        $hp = $b->op('add', $b->adr(self::APOOL), $off);
        $b->st($b->ld($hp, 0), $base, 0);
        $b->st($base, $hp, 0);
        $b->st($b->addi($n, 1), $cp, 0);
        $b->br($done);
        $b->at($lib);
        $b->call('free', [$base], false);
        $b->at($done);
    }

    /** Heap `$a`'s block resized to `$nbytes` (tag included) → the new base; two big blocks go through libc realloc. */
    private function blockRealloc(LirBuilder $b, int $a, int $nbytes): int
    {
        $base = $b->addi($a, -8);
        if (Program::$check) {
            return $b->call('realloc', [$base, $nbytes]);
        }
        $r = $b->f->newVreg();
        $old = self::blockBytes($b, $a);
        $lib = $b->block();
        $chk = $b->block();
        $mv = $b->block();
        $done = $b->block();
        $b->cbr('gt', $nbytes, MemoryAbi::POOL_MAX_SMALL, true, $chk, $mv);
        $b->at($chk);
        $b->cbr('gt', $old, MemoryAbi::POOL_MAX_SMALL, true, $lib, $mv);
        $b->at($lib);
        $b->mov($r, $b->call('realloc', [$base, $nbytes]));
        $b->br($done);
        $b->at($mv);
        $n = $b->f->newVreg();
        $b->mov($n, $old);
        $shrink = $b->block();
        $cp = $b->block();
        $b->cbr('gt', $old, $nbytes, false, $shrink, $cp);
        $b->at($shrink);
        $b->mov($n, $nbytes);
        $b->at($cp);
        $nb = $this->blockAlloc($b, $nbytes);
        $b->call('memcpy', [$nb, $base, $n], false);
        $this->blockFree($b, $a);
        $b->mov($r, $nb);
        $b->at($done);
        return $r;
    }

    /**
     * NBE_CHECK: trap when non-null `$a` handed to an array helper has neither array tag at `ptr-8` (a freed block under
     * NBE_POOL_POISON, a string or object word in an ARRAY cell): the first bad operation, not the later corruption.
     */
    private function chkBlock(LirBuilder $b, int $a, string $what): void
    {
        if (Program::$check) {
            $this->rt->checkIf($b, 'hi', $b->op('sub', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC)), $b->k(1),
                'array ' . $what . ' of a block that is not an array (freed, or not an array)');
        }
    }

    private function retain(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, -1);
        $this->chkBlock($b, $a, 'retain');
        $bump = $b->block();
        $done = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false, $bump, $done);
        $b->at($bump);
        $b->st($b->addi($b->ld($a, MemoryAbi::ARRAY_RC_OFFSET), 1), $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->at($done);
        $b->ret();
    }

    /** rc − 1 on a heap buffer; at 0 the dtor drops keys (and, `$walk`, elements) and frees. */
    private function release(LirBuilder $b, bool $walk): void
    {
        $a = $b->param();
        self::nullRet($b, $a, -1);
        $this->chkBlock($b, $a, 'release');
        $dec = $b->block();
        $done = $b->block();
        $free = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false, $dec, $done);
        $b->at($dec);
        if (Program::$check) {
            $this->rt->checkIf($b, 'le', $b->ld($a, MemoryAbi::ARRAY_RC_OFFSET), $b->k(0), 'rc underflow (array)');
        }
        $rc = $b->addi($b->ld($a, MemoryAbi::ARRAY_RC_OFFSET), -1);
        $b->st($rc, $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->cbr('le', $rc, 0, true, $free, $done);
        $b->at($free);
        $b->call(self::DTOR, [$a, $b->k($walk ? 1 : 0)], false);
        $b->at($done);
        $b->ret();
    }

    /**
     * {@see release} of array `$a` inline (a nested element in the dtor's loops): rc − 1 on a heap buffer, the dtor at
     * 0 — one call per level of a deep structure instead of two. NBE_CHECK keeps the call (its underflow check).
     */
    private static function releaseInline(LirBuilder $b, int $a): void
    {
        if (Program::$check) {
            $b->call(self::RELEASE, [$a], false);
            return;
        }
        $nn = $b->block();
        $dec = $b->block();
        $free = $b->block();
        $done = $b->block();
        $b->cbr('eq', $a, 0, true, $done, $nn);
        $b->at($nn);
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false, $dec, $done);
        $b->at($dec);
        $rc = $b->addi($b->ld($a, MemoryAbi::ARRAY_RC_OFFSET), -1);
        $b->st($rc, $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->cbr('le', $rc, 0, true, $free, $done);
        $b->at($free);
        $b->call(self::DTOR, [$a, $b->k(1)], false);
        $b->at($done);
    }

    /** Drop every string key, every element the hint names rc-managed (`walk`), the index, the block. */
    private function dtor(LirBuilder $b): void
    {
        $a = $b->param();
        $walk = $b->param();
        $flags = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $hint = self::andk($b, $flags, MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $rcEl = $b->k(0);
        $chkA = $b->block();
        $yes = $b->block();
        $go = $b->block();
        $b->cbr('ne', $walk, 0, true, $chkA, $go);
        $b->at($chkA);
        $chkB = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $yes, $chkB);
        $b->at($chkB);
        $chkC = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $yes, $chkC);
        $b->at($chkC);
        $chkD = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $yes, $chkD);
        $b->at($chkD);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $yes, $go);
        $b->at($yes);
        $b->mov($rcEl, $b->k(1));
        $b->at($go);
        $i = $b->k(0);
        $hs = $b->block();
        $pk = $b->block();
        $fin = $b->block();
        $b->cbr('ne', self::andk($b, $flags, MemoryAbi::ARRAY_FLAG_HASHED), 0, true, $hs, $pk);
        // packed: one loop per counted hint, each element released directly (no elem_drop hop; a cell's scalar or
        // nested array without the cell_drop one)
        $drops = [
            MemoryAbi::ARRAY_ELEM_HINT_STR => static fn(LirBuilder $b, int $w) => $b->call(Runtime::RELEASE, [$w], false),
            MemoryAbi::ARRAY_ELEM_HINT_ARR => static fn(LirBuilder $b, int $w) => self::releaseInline($b, $w),
            MemoryAbi::ARRAY_ELEM_HINT_OBJ => static fn(LirBuilder $b, int $w) => $b->call(ObjectRuntime::RELEASE, [$w], false),
            MemoryAbi::ARRAY_ELEM_HINT_CELL => static function (LirBuilder $b, int $w): void {
                $tg = $b->block();
                $arr = $b->block();
                $other = $b->block();
                $rc = $b->block();
                $skip = $b->block();
                $b->cbr('ls', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $skip, $tg);
                $b->at($tg);
                $t = self::andk($b, self::lsr($b, $w, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::CELL_TAG_MASK);
                $b->cbr('eq', $t, MemoryAbi::CELL_TAG_ARRAY, true, $arr, $other);
                $b->at($arr);
                self::releaseInline($b, self::andk($b, $w, MemoryAbi::CELL_PAYLOAD_MASK));
                $b->br($skip);
                $b->at($other);
                // ints, bools and null hold nothing
                $b->cbr('le', $t, MemoryAbi::CELL_TAG_NULL, true, $skip, $rc);
                $b->at($rc);
                $b->call(CellRuntime::DROP, [$w], false);
                $b->at($skip);
            },
        ];
        $b->at($pk);
        $pd = $b->block();
        $b->cbr('eq', $rcEl, 0, true, $fin, $pd);
        $b->at($pd);
        foreach ($drops as $h => $drop) {
            $loop = $b->block();
            $next = $b->block();
            $b->cbr('eq', $hint, $h, true, $loop, $next);
            $b->at($loop);
            $pl = $b->block();
            $pb = $b->block();
            $b->br($pl);
            $b->at($pl);
            $b->cbr('ge', $i, $len, false, $fin, $pb);
            $b->at($pb);
            $drop($b, $b->ld(self::slot($b, $a, $i), self::H));
            $b->addi($i, 1, $i);
            $b->br($pl);
            $b->at($next);
        }
        $b->br($fin);
        // hashed
        $b->at($hs);
        $hl = $b->block();
        $hb = $b->block();
        $hlive = $b->block();
        $hkey = $b->block();
        $hval = $b->block();
        $hdrop = $b->block();
        $hnext = $b->block();
        $frb = $b->block();
        $b->at($hl);
        $b->cbr('ge', $i, $len, false, $frb, $hb);
        $b->at($hb);
        $e = self::entry($b, $a, $i);
        $kind = $b->ld($e, self::H);
        $b->cbr('lt', $kind, 0, true, $hnext, $hlive);
        $b->at($hlive);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_KIND_STRING, true, $hkey, $hval);
        $b->at($hkey);
        // an immortal key (a literal) without the call
        $hk = $b->ld($e, self::H + self::K_OFF);
        $hrel = $b->block();
        $b->cbr('lt', $b->ld($hk, MemoryAbi::STRING_RC_OFFSET), 0, true, $hval, $hrel);
        $b->at($hrel);
        $b->call(Runtime::RELEASE, [$hk], false);
        $b->at($hval);
        $b->cbr('eq', $rcEl, 0, true, $hnext, $hdrop);
        $b->at($hdrop);
        $hw = $b->ld($e, self::H + self::V_OFF);
        foreach ($drops as $h => $drop) {
            $one = $b->block();
            $other = $b->block();
            $b->cbr('eq', $hint, $h, true, $one, $other);
            $b->at($one);
            $drop($b, $hw);
            $b->br($hnext);
            $b->at($other);
        }
        $b->at($hnext);
        $b->addi($i, 1, $i);
        $b->br($hl);
        $b->at($frb);
        $bk = $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $fbk = $b->block();
        $b->cbr('eq', $bk, 0, true, $fin, $fbk);
        $b->at($fbk);
        $this->blockFreeSized($b, $bk, self::shl($b, $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET), 3));
        $b->at($fin);
        $this->blockFree($b, $a);
        $b->ret();
    }

    /** `elem_drop(w, flags)` / `elem_retain(w, flags)`: by the element hint (STR, ARR, CELL by its tag); scalars untouched. */
    private function elemOp(LirBuilder $b, bool $retain): void
    {
        $w = $b->param();
        $flags = $b->param();
        $hint = self::andk($b, $flags, MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $s = $b->block();
        $na = $b->block();
        $ar = $b->block();
        $done = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $s, $na);
        $b->at($s);
        $b->call($retain ? Runtime::RETAIN : Runtime::RELEASE, [$w], false);
        $b->ret();
        $b->at($na);
        $nc = $b->block();
        $cl = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $ar, $nc);
        $b->at($ar);
        $b->call($retain ? self::RETAIN : self::RELEASE, [$w], false);
        $b->ret();
        $b->at($nc);
        $no = $b->block();
        $ob = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $ob, $no);
        $b->at($ob);
        $b->call($retain ? ObjectRuntime::RETAIN : ObjectRuntime::RELEASE, [$w], false);
        $b->ret();
        $b->at($no);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cl, $done);
        $b->at($cl);
        $b->call($retain ? CellRuntime::RETAIN : CellRuntime::DROP, [$w], false);
        $b->at($done);
        $b->ret();
    }

    /**
     * Value copy (`__mir_array_copy`): a fresh rc-1 heap buffer holding the same entries
     * at the same positions, the index duplicated, and a count taken on every string key
     * and every rc-managed element — the copy owns what its release will give back.
     */
    private function copy(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, $a);
        if (Program::$check) {
            $this->rt->checkIf($b, 'gt', $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), 'array length past its capacity (copy)');
        }
        $flags = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $isH = self::andk($b, $flags, MemoryAbi::ARRAY_FLAG_HASHED);
        $esz = $b->addi(self::shl($b, $isH, 4), 8);
        $bytes = $b->addi($b->op('mul', $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), $esz), self::H);
        $base = $this->blockAlloc($b, $b->addi($bytes, 8));
        $b->st($b->k(MemoryAbi::ARRAY_TAG_MAGIC), $base, 0);
        $c = $b->addi($base, 8);
        $b->call('memcpy', [$c, $a, $bytes], false);
        $z = $b->k(0);
        $b->st($b->k(1), $c, MemoryAbi::ARRAY_RC_OFFSET);
        $b->st($z, $c, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->st($z, $c, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $nb = $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $ix = $b->block();
        $adopt = $b->block();
        $chk = $b->block();
        $b->cbr('eq', $isH, 0, true, $adopt, $chk);
        $b->at($chk);
        $b->cbr('eq', $nb, 0, true, $adopt, $ix);
        $b->at($ix);
        $nbytes = self::shl($b, $nb, 3);
        $nbuf = $this->blockAlloc($b, $nbytes);
        $b->call('memcpy', [$nbuf, $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET), $nbytes], false);
        $b->st($nbuf, $c, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b->st($nb, $c, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->at($adopt);
        $len = $b->ld($c, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $i = $b->k(0);
        $hs = $b->block();
        $pk = $b->block();
        $fin = $b->block();
        $b->cbr('ne', $isH, 0, true, $hs, $pk);
        $b->at($pk);
        $pl = $b->block();
        $pb = $b->block();
        $b->at($pl);
        $b->cbr('ge', $i, $len, false, $fin, $pb);
        $b->at($pb);
        $this->copyElem($b, $b->addi(self::slot($b, $c, $i), self::H), $flags);
        $b->addi($i, 1, $i);
        $b->br($pl);
        $b->at($hs);
        $hl = $b->block();
        $hb = $b->block();
        $hlive = $b->block();
        $hkey = $b->block();
        $hval = $b->block();
        $hnext = $b->block();
        $b->at($hl);
        $b->cbr('ge', $i, $len, false, $fin, $hb);
        $b->at($hb);
        $e = self::entry($b, $c, $i);
        $kind = $b->ld($e, self::H);
        $b->cbr('lt', $kind, 0, true, $hnext, $hlive);
        $b->at($hlive);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_KIND_STRING, true, $hkey, $hval);
        $b->at($hkey);
        $b->call(Runtime::RETAIN, [$b->ld($e, self::H + self::K_OFF)], false);
        $b->at($hval);
        $this->copyElem($b, $b->addi($e, self::H + self::V_OFF), $flags);
        $b->at($hnext);
        $b->addi($i, 1, $i);
        $b->br($hl);
        $b->at($fin);
        $b->ret($c);
    }

    /** The copy's element at `$p` (a memcpy of the source's word) takes its count; with REF cells, {@see elemDup}'s word. */
    private function copyElem(LirBuilder $b, int $p, int $flags): void
    {
        if (Program::$refCells) {
            $b->st($b->call(self::ELEM_DUP, [$b->ld($p, 0), $flags]), $p, 0);
        } else {
            $b->call(self::ELEM_RETAIN, [$b->ld($p, 0), $flags], false);
        }
    }

    /**
     * php's `zend_array_dup` per element: a REF cell only this array holds (box rc 1) is copied as its value, a shared
     * one stays shared (the copy retains the box); every other word as {@see elemOp} retains it.
     */
    private function elemDup(LirBuilder $b): void
    {
        $w = $b->param();
        $flags = $b->param();
        $cell = $b->block();
        $other = $b->block();
        $ref = $b->block();
        $solo = $b->block();
        $keep = $b->block();
        $b->cbr('eq', self::andk($b, $flags, MemoryAbi::ARRAY_ELEM_HINT_MASK), MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cell, $other);
        $b->at($other);
        $b->call(self::ELEM_RETAIN, [$w, $flags], false);
        $b->ret($w);
        $b->at($cell);
        RefRuntime::isRef($b, $w, $ref, $keep);
        $b->at($ref);
        $bx = RefRuntime::boxOf($b, $w);
        $b->cbr('eq', $b->ld($bx, MemoryAbi::REF_RC_OFFSET), 1, true, $solo, $keep);
        $b->at($solo);
        $v = RefRuntime::load($b, $bx);
        $b->call(CellRuntime::RETAIN, [$v], false);
        $b->ret($v);
        $b->at($keep);
        $b->call(CellRuntime::RETAIN, [$w], false);
        $b->ret($w);
    }

    private function hasRefs(LirBuilder $b): void
    {
        $arr = $b->param();
        $hint = $b->block();
        $scan = $b->block();
        $head = $b->block();
        $body = $b->block();
        $next = $b->block();
        $yes = $b->block();
        $no = $b->block();
        $b->cbr('eq', $arr, 0, true, $no, $hint);
        $b->at($hint);
        $elem = $b->op('and', $b->ld($arr, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $b->cbr('eq', $elem, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $scan, $no);
        $b->at($scan);
        $len = $b->call(self::LIVE_LEN, [$arr]);
        $hashed = self::hashed($b, $arr);
        $i = $b->k(0);
        $b->br($head);
        $b->at($head);
        $b->cbr('lt', $i, $len, false, $body, $no);
        $b->at($body);
        $word = self::elemAt($b, $arr, $i, $hashed);
        RefRuntime::isRef($b, $word, $yes, $next);
        $b->at($next);
        $b->mov($i, $b->addi($i, 1));
        $b->br($head);
        $b->at($yes);
        $b->ret($b->k(1));
        $b->at($no);
        $b->ret($b->k(0));
    }

    private function refNext(LirBuilder $b): void
    {
        $a = $b->param();
        $pos = $b->param();
        $box = $b->param();
        $len0 = $b->param();
        $next = $b->addi($pos, 1);
        $none = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $none, $go);
        $b->at($none);
        $b->ret($next);
        $b->at($go);
        $len = $b->call(self::LIVE_LEN, [$a]);
        $want = $b->op('orr', $box, $b->k(MemoryAbi::CELL_REF_TAG_BITS));
        $h = self::hashed($b, $a);
        $chk = $b->block();
        $scan = $b->block();
        $hit = $b->block();
        $b->cbr('ge', $pos, $len, false, $scan, $chk);
        $b->at($chk);
        $b->cbr('eq', self::elemAt($b, $a, $pos, $h), $want, false, $hit, $scan);
        $b->at($hit);
        $b->ret($next);
        $b->at($scan);
        $j = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $found = $b->block();
        $step = $b->block();
        $miss = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $j, $len, false, $miss, $body);
        $b->at($body);
        $b->cbr('eq', self::elemAt($b, $a, $j, $h), $want, false, $found, $step);
        $b->at($found);
        $b->ret($b->addi($j, 1));
        $b->at($step);
        $b->addi($j, 1, $j);
        $b->br($loop);
        $b->at($miss);
        $stay = $b->block();
        $adv = $b->block();
        $b->cbr('lt', $len, $len0, false, $stay, $adv);
        $b->at($stay);
        $b->ret($pos);
        $b->at($adv);
        $b->ret($next);
    }

    /** Separate a shared buffer before a write: rc > 1 → copy and give the source one count back. */
    private function cow(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, $a);
        $rc = $b->ld($a, MemoryAbi::ARRAY_RC_OFFSET);
        $keep = $b->block();
        $clone = $b->block();
        $b->cbr('le', $rc, 1, true, $keep, $clone);
        $b->at($keep);
        $b->ret($a);
        $b->at($clone);
        $c = $b->call(self::COPY, [$a]);
        $b->st($b->addi($rc, -1), $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->ret($c);
    }

    // ── int keys ──────────────────────────────────────────────────────

    /** mode 0: `get(a, i)` → the element word, 0 when absent; 1: `has` → 1 / 0; 2: `lookup` → its address / 0. */
    private function getInt(LirBuilder $b, int $mode): void
    {
        $a = $b->param();
        $i = $b->param();
        $z = $b->k(0);
        self::nullRet($b, $a, $z);
        $hs = $b->block();
        $pk = $b->block();
        $miss = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $pk);
        $b->at($pk);
        $hit = $b->block();
        $b->cbr('hs', $i, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), false, $miss, $hit);
        $b->at($hit);
        $p = self::slot($b, $a, $i);
        $b->ret($mode === 1 ? $b->k(1) : ($mode === 2 ? $b->addi($p, self::H) : $b->ld($p, self::H)));
        $b->at($hs);
        $j = $b->call(self::FIND_INT, [$a, $i]);
        $found = $b->block();
        $b->cbr('lt', $j, 0, true, $miss, $found);
        $b->at($found);
        $e = self::entry($b, $a, $j);
        $b->ret($mode === 1 ? $b->k(1) : ($mode === 2 ? $b->addi($e, self::H + self::V_OFF) : $b->ld($e, self::H + self::V_OFF)));
        $b->at($miss);
        $b->ret($z);
    }

    /** `set(a, i, v)` → the (possibly moved / promoted) buffer: overwrite, append with ×2 growth, or promote. */
    private function setInt(LirBuilder $b): void
    {
        $a = $b->param();
        $i = $b->param();
        $v = $b->param();
        $fresh = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $fresh, $go);
        $b->at($fresh);
        $b->mov($a, $b->call(self::ALLOC, [$b->k(0), $b->k(0)]));
        $b->at($go);
        $hs = $b->block();
        $pk = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $pk);
        $b->at($pk);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $inb = $b->block();
        $out = $b->block();
        $b->cbr('lo', $i, $len, false, $inb, $out);
        $b->at($inb);
        $b->st($v, self::slot($b, $a, $i), self::H);
        $b->ret($a);
        $b->at($out);
        $app = $b->block();
        $sparse = $b->block();
        $b->cbr('eq', $i, $len, false, $app, $sparse);
        $b->at($app);
        $cap = $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET);
        $grow = $b->block();
        $put = $b->block();
        $b->cbr('ge', $len, $cap, false, $grow, $put);
        $b->at($grow);
        $nc = $b->op('add', $cap, $cap);
        $four = $b->block();
        $rl = $b->block();
        $b->cbr('lt', $nc, 4, true, $four, $rl);
        $b->at($four);
        $b->mov($nc, $b->k(4));
        $b->at($rl);
        $b->mov($a, $b->call(self::REALLOC, [$a, $b->addi(self::shl($b, $nc, 3), self::H)]));
        $b->st($nc, $a, MemoryAbi::ARRAY_CAPACITY_OFFSET);
        $b->at($put);
        $b->st($v, self::slot($b, $a, $len), self::H);
        $nl = $b->addi($len, 1);
        $b->st($nl, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $b->st($nl, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->ret($a);
        $b->at($sparse);
        $b->mov($a, $b->call(self::PROMOTE, [$a]));
        $b->at($hs);
        $b->ret($b->call(self::HINSERT, [$a, $i, $v]));
    }

    /** Hashed int insert: update on a hit; a key at/above next_int is known absent and appends directly (PHP_INT_MAX is always looked up: next_int cannot pass it). */
    private function hinsert(LirBuilder $b): void
    {
        $a = $b->param();
        $i = $b->param();
        $v = $b->param();
        $look = $b->block();
        $push = $b->block();
        $b->cbr('gt', $b->addi($i, 1), $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), false, $push, $look);
        $b->at($look);
        $j = $b->call(self::FIND_INT, [$a, $i]);
        $upd = $b->block();
        $b->cbr('lt', $j, 0, true, $push, $upd);
        $b->at($upd);
        $b->st($v, self::entry($b, $a, $j), self::H + self::V_OFF);
        $b->ret($a);
        $b->at($push);
        $b->ret($b->call(self::PUSH, [$a, $b->k(MemoryAbi::ARRAY_KIND_INT), $i, $v]));
    }

    /**
     * Append entry {kind, key, v} to a hashed buffer: when full, compact if tombstones are at
     * least 1/{@see Debug::$tombRatio} of the entries, else grow ×2; an int key raises next_int;
     * the index takes the entry incrementally.
     */
    private function push(LirBuilder $b): void
    {
        $a = $b->param();
        $kind = $b->param();
        $key = $b->param();
        $v = $b->param();
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $cap = $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET);
        if (Program::$check) {
            $this->rt->checkIf($b, 'gt', $len, $cap, 'array length past its capacity (push)');
        }
        $full = $b->block();
        $grow = $b->block();
        $comp = $b->block();
        $put = $b->block();
        $b->cbr('ge', $len, $cap, false, $full, $put);
        $b->at($full);
        $ratio = Debug::$tombRatio;
        if ($ratio < 0) {
            $b->br($grow);
        } else {
            $t = self::tombs($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET));
            $tchk = $b->block();
            $b->cbr('eq', $t, 0, true, $grow, $ratio === 0 ? $comp : $tchk);
            $b->at($tchk);
            $b->cbr('ge', $b->op('mul', $t, $b->k($ratio)), $len, false, $comp, $grow);
        }
        $b->at($comp);
        $b->call(self::COMPACT, [$a], false);
        $b->mov($len, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET));
        $b->br($put);
        $b->at($grow);
        $nc = $b->op('add', $cap, $cap);
        $four = $b->block();
        $rl = $b->block();
        $b->cbr('lt', $nc, 4, true, $four, $rl);
        $b->at($four);
        $b->mov($nc, $b->k(4));
        $b->at($rl);
        $b->mov($a, $b->call(self::REALLOC, [$a, $b->addi($b->op('mul', $nc, $b->k(self::ESZ)), self::H)]));
        $b->st($nc, $a, MemoryAbi::ARRAY_CAPACITY_OFFSET);
        $b->at($put);
        if (Program::$check) {
            $this->rt->checkIf($b, 'ge', $len, $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), 'array push past its capacity');
        }
        $e = self::entry($b, $a, $len);
        $b->st($kind, $e, self::H);
        $b->st($key, $e, self::H + self::K_OFF);
        $b->st($v, $e, self::H + self::V_OFF);
        $b->st($b->addi($len, 1), $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $ik = $b->block();
        $ix = $b->block();
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_KIND_INT, true, $ik, $ix);
        $b->at($ik);
        $cand = $b->addi($key, 1);
        $raise = $b->block();
        $low = $b->block();
        $sat = $b->block();
        $b->cbr('gt', $cand, $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), false, $raise, $low);
        $b->at($low);
        $b->cbr('eq', $key, $b->k(\PHP_INT_MAX), false, $sat, $ix);
        $b->at($sat);
        $b->mov($cand, $key);
        $b->br($raise);
        $b->at($raise);
        $b->st($cand, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->at($ix);
        $b->call(self::IX_ADD, [$a, $len], false);
        $b->ret($a);
    }

    /** `append(a, v)` (`$a[] = v`): packed → at len; hashed → at next_int. */
    private function append(LirBuilder $b): void
    {
        $a = $b->param();
        $v = $b->param();
        $fresh = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $fresh, $go);
        $b->at($fresh);
        $b->mov($a, $b->call(self::ALLOC, [$b->k(0), $b->k(0)]));
        $b->at($go);
        $hs = $b->block();
        $pk = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $pk);
        $b->at($pk);
        $b->ret($b->call(self::SET, [$a, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), $v]));
        $b->at($hs);
        $b->ret($b->call(self::HINSERT, [$a, $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), $v]));
    }

    /** PACKED → HASHED: entry k = {INT, k, v}; len / next_int / rc / hint carried; same arena-ness. */
    private function promote(LirBuilder $b): void
    {
        $a = $b->param();
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $isA = $b->block();
        $isH = $b->block();
        $mk = $b->block();
        $n = $b->f->newVreg();
        $arena = $b->k(0);
        $one = $b->k(1);
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $isA, $isH);
        $b->at($isA);
        $b->mov($arena, $one);
        $b->mov($n, $b->call(self::ALLOC_A, [$len, $one]));
        $b->br($mk);
        $b->at($isH);
        $b->mov($n, $b->call(self::ALLOC, [$len, $one]));
        $b->at($mk);
        $b->st($len, $n, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $b->st($len, $n, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->st($b->ld($a, MemoryAbi::ARRAY_RC_OFFSET), $n, MemoryAbi::ARRAY_RC_OFFSET);
        $b->st($b->op('orr', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $one), $n, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $i = $b->k(0);
        $kInt = $b->k(MemoryAbi::ARRAY_KIND_INT);
        $l = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($l);
        $b->cbr('ge', $i, $len, false, $done, $body);
        $b->at($body);
        $e = self::entry($b, $n, $i);
        $b->st($kInt, $e, self::H);
        $b->st($i, $e, self::H + self::K_OFF);
        $b->st($b->ld(self::slot($b, $a, $i), self::H), $e, self::H + self::V_OFF);
        $b->addi($i, 1, $i);
        $b->br($l);
        $b->at($done);
        $fr = $b->block();
        $ret = $b->block();
        $b->cbr('ne', $arena, 0, true, $ret, $fr);
        $b->at($fr);
        $this->blockFree($b, $a);
        $b->at($ret);
        $b->ret($n);
    }

    /** `unset($a[$i])` → the buffer: a packed in-range index promotes first (php leaves a hole); tombstone delete. */
    private function unsetInt(LirBuilder $b): void
    {
        $a = $b->param();
        $i = $b->param();
        self::nullRet($b, $a, $a);
        $hs = $b->block();
        $pk = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $pk);
        $b->at($pk);
        $prom = $b->block();
        $same = $b->block();
        $b->cbr('lo', $i, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), false, $prom, $same);
        $b->at($same);
        $b->ret($a);
        $b->at($prom);
        $b->mov($a, $b->call(self::PROMOTE, [$a]));
        $b->at($hs);
        $j = $b->call(self::FIND_INT, [$a, $i]);
        $del = $b->block();
        $miss = $b->block();
        $b->cbr('lt', $j, 0, true, $miss, $del);
        $b->at($miss);
        $b->ret($a);
        $b->at($del);
        $this->tombstone($b, $a, $j);
        $b->ret($a);
    }

    private function tombstone(LirBuilder $b, int $a, int $j): void
    {
        $b->call(self::IX_REMOVE, [$a, $j], false);
        $b->st($b->k(MemoryAbi::ARRAY_KIND_DELETED), self::entry($b, $a, $j), self::H);
        $b->st($b->addi($b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), 1 << MemoryAbi::ARRAY_TOMB_SHIFT), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
    }

    /** Entry index of int key `i` in a hashed buffer, -1 when absent (linear below the index threshold). */
    private function findInt(LirBuilder $b): void
    {
        $a = $b->param();
        $key = $b->param();
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $lin = $b->block();
        $idx = $b->block();
        $miss = $b->block();
        $b->cbr('lt', $len, self::INDEX_THRESHOLD, true, $lin, $idx);
        $b->at($lin);
        $i = $b->k(0);
        $ll = $b->block();
        $lb = $b->block();
        $lk = $b->block();
        $lhit = $b->block();
        $lnext = $b->block();
        $b->at($ll);
        $b->cbr('ge', $i, $len, false, $miss, $lb);
        $b->at($lb);
        $e = self::entry($b, $a, $i);
        $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_INT, true, $lk, $lnext);
        $b->at($lk);
        $b->cbr('eq', $b->ld($e, self::H + self::K_OFF), $key, false, $lhit, $lnext);
        $b->at($lhit);
        $b->ret($i);
        $b->at($lnext);
        $b->addi($i, 1, $i);
        $b->br($ll);
        $b->at($idx);
        $h = self::ihash($b, $key);
        $this->probe($b, $a, $h, $miss, function (LirBuilder $b, int $e, LirBlock $hit, LirBlock $next) use ($key): void {
            $kk = $b->block();
            $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_INT, true, $kk, $next);
            $b->at($kk);
            $b->cbr('eq', $b->ld($e, self::H + self::K_OFF), $key, false, $hit, $next);
        });
        $b->at($miss);
        $b->ret($b->k(-1));
    }

    /**
     * The index probe of `__mir_array_index_find`: build lazily, start at `h & mask`, skip a slot whose
     * 32-bit tag differs, `$match` decides on the entry; an empty slot is a miss. Returns the entry index.
     * @param callable(LirBuilder, int, LirBlock, LirBlock): void $match
     */
    private function probe(LirBuilder $b, int $a, int $h, LirBlock $miss, callable $match): void
    {
        $bld = $b->block();
        $ready = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET), 0, true, $bld, $ready);
        $b->at($bld);
        $b->call(self::IX_BUILD, [$a], false);
        $b->at($ready);
        $mask = $b->addi($b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET), -1);
        $bk = $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $tag = self::andk($b, $h, self::LOW32);
        $s = $b->op('and', $h, $mask);
        $head = $b->block();
        $ftag = $b->block();
        $fent = $b->block();
        $hit = $b->block();
        $next = $b->block();
        $b->at($head);
        $bv = $b->ld($b->op('add', $bk, self::shl($b, $s, 3)), 0);
        $b->cbr('eq', $bv, 0, true, $miss, $ftag);
        $b->at($ftag);
        $b->cbr('ne', self::lsr($b, $bv, 32), $tag, false, $next, $fent);
        $b->at($fent);
        $j = $b->addi(self::andk($b, $bv, self::LOW32), -1);
        $match($b, self::entry($b, $a, $j), $hit, $next);
        $b->at($hit);
        $b->ret($j);
        $b->at($next);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->br($head);
    }

    /** Bucket hash of entry `j`'s key: FNV for a string, the int fold otherwise. */
    private function entryHash(LirBuilder $b, int $a, int $j): int
    {
        $e = self::entry($b, $a, $j);
        $h = $b->f->newVreg();
        $s = $b->block();
        $n = $b->block();
        $done = $b->block();
        $k = $b->ld($e, self::H + self::K_OFF);
        $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_STRING, true, $s, $n);
        $b->at($s);
        // a literal or an already hashed key: its cached hash without the call
        $b->mov($h, StrHdr::hash($b, $k));
        $calc = $b->block();
        $b->cbr('ne', $h, 0, true, $done, $calc);
        $b->at($calc);
        $b->mov($h, $b->call(self::HASH_STR, [$k]));
        $b->br($done);
        $b->at($n);
        $b->mov($h, self::ihash($b, $k));
        $b->at($done);
        return $h;
    }

    private static function packBucket(LirBuilder $b, int $h, int $j): int
    {
        return $b->op('orr', self::shl($b, self::andk($b, $h, self::LOW32), 32), $b->addi($j, 1));
    }

    /** Store `word` at the first empty slot from `h & mask` (linear probing). */
    private static function place(LirBuilder $b, int $bk, int $mask, int $h, int $word): void
    {
        $s = $b->op('and', $h, $mask);
        $scan = $b->block();
        $step = $b->block();
        $put = $b->block();
        $b->at($scan);
        $p = $b->op('add', $bk, self::shl($b, $s, 3));
        $b->cbr('eq', $b->ld($p, 0), 0, true, $put, $step);
        $b->at($step);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->br($scan);
        $b->at($put);
        $b->st($word, $p, 0);
    }

    private function bucketsAlloc(LirBuilder $b, int $a, int $bytes): int
    {
        $r = $b->f->newVreg();
        $ar = $b->block();
        $hp = $b->block();
        $done = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $ar, $hp);
        $b->at($ar);
        $b->mov($r, $b->call(Runtime::ARENA_ALLOC, [$bytes]));
        $b->br($done);
        $b->at($hp);
        // the array block pool's size classes (an index of 16 / 32 / 64 slots is 128–512 bytes), as the LLVM path's pool
        $b->mov($r, $this->blockAlloc($b, $bytes));
        $b->at($done);
        return $r;
    }

    /** (Re)build the index: next power of two ≥ max(16, 2·len) slots; tombstones are not indexed. */
    private function ixBuild(LirBuilder $b): void
    {
        $a = $b->param();
        $b->call(self::IX_DROP, [$a], false);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $need = $b->op('add', $len, $len);
        $nb = $b->k(16);
        $cl = $b->block();
        $cg = $b->block();
        $cd = $b->block();
        $b->at($cl);
        $b->cbr('ge', $nb, $need, false, $cd, $cg);
        $b->at($cg);
        $b->op('add', $nb, $nb, $nb);
        $b->br($cl);
        $b->at($cd);
        $bytes = self::shl($b, $nb, 3);
        $bk = $this->bucketsAlloc($b, $a, $bytes);
        $b->call('memset', [$bk, $b->k(0), $bytes], false);
        $b->st($nb, $a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->st($bk, $a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $mask = $b->addi($nb, -1);
        $i = $b->k(0);
        $l = $b->block();
        $body = $b->block();
        $live = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($l);
        $b->cbr('ge', $i, $len, false, $done, $body);
        $b->at($body);
        $b->cbr('lt', $b->ld(self::entry($b, $a, $i), self::H), 0, true, $next, $live);
        $b->at($live);
        $h = $this->entryHash($b, $a, $i);
        self::place($b, $bk, $mask, $h, self::packBucket($b, $h, $i));
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($l);
        $b->at($done);
        $b->ret();
    }

    /**
     * Add entry `j` to a built index; past a 0.7 load factor double the index in place first. Each bucket word
     * carries its own home (h32), so the rehash walks the old side-array alone: no entry, key or hash is read.
     */
    private function ixAdd(LirBuilder $b): void
    {
        $a = $b->param();
        $j = $b->param();
        $nb = $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $ret = $b->block();
        $chk = $b->block();
        $full = $b->block();
        $go = $b->block();
        $b->cbr('eq', $nb, 0, true, $ret, $chk);
        $b->at($chk);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $b->cbr('ge', $b->op('mul', $len, $b->k(10)), $b->op('mul', $nb, $b->k(7)), false, $full, $go);
        $b->at($full);
        $old = $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $nb2 = $b->op('add', $nb, $nb);
        $bytes = self::shl($b, $nb2, 3);
        $nbk = $this->bucketsAlloc($b, $a, $bytes);
        $b->call('memset', [$nbk, $b->k(0), $bytes], false);
        $mask2 = $b->addi($nb2, -1);
        $i = $b->k(0);
        $head = $b->block();
        $body = $b->block();
        $mv = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($head);
        $b->cbr('ge', $i, $nb, false, $done, $body);
        $b->at($body);
        $w = $b->ld($b->op('add', $old, self::shl($b, $i, 3)), 0);
        $b->cbr('eq', $w, 0, true, $next, $mv);
        $b->at($mv);
        self::place($b, $nbk, $mask2, self::lsr($b, $w, 32), $w);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($head);
        $b->at($done);
        $fr = $b->block();
        $swap = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $swap, $fr);
        $b->at($fr);
        $this->blockFreeSized($b, $old, self::shl($b, $nb, 3));
        $b->at($swap);
        $b->st($nb2, $a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->st($nbk, $a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b->br($go);
        $b->at($go);
        $nbNow = $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $h = $this->entryHash($b, $a, $j);
        self::place($b, $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET), $b->addi($nbNow, -1), $h, self::packBucket($b, $h, $j));
        $b->at($ret);
        $b->ret();
    }

    /** Remove entry `j` from the index by backshift deletion (no entry moves, so no sweep). */
    private function ixRemove(LirBuilder $b): void
    {
        $a = $b->param();
        $j = $b->param();
        $nb = $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $ret = $b->block();
        $go = $b->block();
        $b->cbr('eq', $nb, 0, true, $ret, $go);
        $b->at($go);
        $bk = $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $mask = $b->addi($nb, -1);
        $h = $this->entryHash($b, $a, $j);
        $want = self::packBucket($b, $h, $j);
        $s = $b->op('and', $h, $mask);
        $c = $b->k(0);
        $loc = $b->block();
        $lchk = $b->block();
        $lstep = $b->block();
        $bail = $b->block();
        $bsInit = $b->block();
        $b->at($loc);
        $b->cbr('ge', $c, $nb, false, $bail, $lchk);
        $b->at($lchk);
        $b->cbr('eq', $b->ld($b->op('add', $bk, self::shl($b, $s, 3)), 0), $want, false, $bsInit, $lstep);
        $b->at($lstep);
        $b->op('and', $b->addi($s, 1), $mask, $s);
        $b->addi($c, 1, $c);
        $b->br($loc);
        $b->at($bail);
        $b->call(self::IX_DROP, [$a], false);
        $b->ret();
        $b->at($bsInit);
        $t = $b->f->newVreg();
        $b->mov($t, $s);
        $step = $b->block();
        $cmp = $b->block();
        $move = $b->block();
        $fin = $b->block();
        $b->at($step);
        $b->op('and', $b->addi($t, 1), $mask, $t);
        $bv = $b->ld($b->op('add', $bk, self::shl($b, $t, 3)), 0);
        $b->cbr('eq', $bv, 0, true, $fin, $cmp);
        $b->at($cmp);
        $home = $b->op('and', self::lsr($b, $bv, 32), $mask);
        $dmk = $b->op('and', $b->op('sub', $t, $home), $mask);
        $dms = $b->op('and', $b->op('sub', $t, $s), $mask);
        $b->cbr('hs', $dmk, $dms, false, $move, $step);
        $b->at($move);
        $b->st($bv, $b->op('add', $bk, self::shl($b, $s, 3)), 0);
        $b->mov($s, $t);
        $b->br($step);
        $b->at($fin);
        $b->st($b->k(0), $b->op('add', $bk, self::shl($b, $s, 3)), 0);
        $b->at($ret);
        $b->ret();
    }

    private function ixDrop(LirBuilder $b): void
    {
        $a = $b->param();
        $ret = $b->block();
        $go = $b->block();
        $fr = $b->block();
        $zero = $b->block();
        $bk = $b->ld($a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b->cbr('eq', $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET), 0, true, $ret, $go);
        $b->at($go);
        $b->cbr('eq', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $zero, $fr);
        $b->at($fr);
        $this->blockFreeSized($b, $bk, self::shl($b, $b->ld($a, MemoryAbi::ARRAY_NBUCKETS_OFFSET), 3));
        $b->at($zero);
        $z = $b->k(0);
        $b->st($z, $a, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $b->st($z, $a, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b->at($ret);
        $b->ret();
    }

    /** Remove tombstones, order preserved; clears the tombstone and pointer fields and the index. */
    private function compact(LirBuilder $b): void
    {
        $a = $b->param();
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $r = $b->k(0);
        $w = $b->k(0);
        // the internal pointer is a physical index: renumbered with the entries (onto the next live one, as php's
        // delete moves it), past-the-end staying past the end
        $old = self::ptrGet($b, $a);
        $np = $b->k(-1);
        $l = $b->block();
        $body = $b->block();
        $at = $b->block();
        $scan = $b->block();
        $live = $b->block();
        $mv = $b->block();
        $adv = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($l);
        $b->cbr('ge', $r, $len, false, $done, $body);
        $b->at($body);
        $b->cbr('eq', $r, $old, false, $at, $scan);
        $b->at($at);
        $b->mov($np, $w);
        $b->at($scan);
        $er = self::entry($b, $a, $r);
        $b->cbr('lt', $b->ld($er, self::H), 0, true, $next, $live);
        $b->at($live);
        $b->cbr('eq', $w, $r, false, $adv, $mv);
        $b->at($mv);
        $b->call('memcpy', [$b->addi(self::entry($b, $a, $w), self::H), $b->addi($er, self::H), $b->k(self::ESZ)], false);
        $b->at($adv);
        $b->addi($w, 1, $w);
        $b->at($next);
        $b->addi($r, 1, $r);
        $b->br($l);
        $b->at($done);
        $b->st($w, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $b->st(self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_FLAGS_LOW_MASK), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $past = $b->block();
        $put = $b->block();
        $b->cbr('lt', $np, 0, true, $past, $put);
        $b->at($past);
        $b->mov($np, $w);
        $b->at($put);
        self::ptrSet($b, $a, $np);
        $b->call(self::IX_DROP, [$a], false);
        $b->ret();
    }

    /** php's internal pointer of non-null array `$a`: bits 36-63 of the flags, stored + 1 (0 = position 0). */
    public static function ptrGet(LirBuilder $b, int $a): int
    {
        $raw = self::andk($b, self::lsr($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_PTR_SHIFT), MemoryAbi::ARRAY_PTR_VALUE_MASK);
        $d = $b->f->newVreg();
        $b->mov($d, $raw);
        $z = $b->block();
        $done = $b->block();
        $b->cbr('eq', $raw, 0, true, $done, $z);
        $b->at($z);
        $b->addi($raw, -1, $d);
        $b->at($done);
        return $d;
    }

    /** Store `$pos` as the internal pointer of non-null array `$a` (the caller separated it). */
    public static function ptrSet(LirBuilder $b, int $a, int $pos): void
    {
        $fl = self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), ~MemoryAbi::ARRAY_PTR_FIELD_MASK);
        $enc = self::shl($b, self::andk($b, $b->addi($pos, 1), MemoryAbi::ARRAY_PTR_VALUE_MASK), MemoryAbi::ARRAY_PTR_SHIFT);
        $b->st($b->op('orr', $fl, $enc), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
    }

    /** The bound of a full walk: tombstones compacted away first, then len. */
    private function liveLen(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, $a);
        $this->chkBlock($b, $a, 'length');
        $comp = $b->block();
        $ret = $b->block();
        $b->cbr('eq', self::tombs($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET)), 0, true, $ret, $comp);
        $b->at($comp);
        $b->call(self::COMPACT, [$a], false);
        $b->at($ret);
        $b->ret($b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET));
    }

    private function count(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, $a);
        $b->ret($b->op('sub', $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), self::tombs($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET))));
    }

    /**
     * Key of position `i` as a cell (`__mir_array_key_cell_at`): an int inline (a counted BIGINT box past
     * ±2^47), a string key by pointer (borrowed).
     */
    private function keyCellAt(LirBuilder $b): void
    {
        $a = $b->param();
        $i = $b->param();
        $k = $b->f->newVreg();
        $b->mov($k, $i);
        $hs = $b->block();
        $int = $b->block();
        $str = $b->block();
        $ik = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $int);
        $b->at($hs);
        $e = self::entry($b, $a, $i);
        $b->mov($k, $b->ld($e, self::H + self::K_OFF));
        $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_STRING, true, $str, $ik);
        $b->at($str);
        $b->ret($b->op('orr', self::andk($b, $k, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR))));
        $b->at($ik);
        $bad = $b->block();
        $b->cbr('ne', $b->op('sub', self::sext48($b, $k), $k), 0, true, $bad, $int);
        $b->at($bad);
        $b->ret($b->call(CellRuntime::BOX_BIG, [$k]));
        $b->at($int);
        $b->ret($b->op('orr', self::andk($b, $k, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT))));
    }

    private static function sext48(LirBuilder $b, int $v): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('asri', $d, [self::shl($b, $v, 16)], 16));
        return $d;
    }

    // ── string keys ───────────────────────────────────────────────────

    /**
     * php's int-string key rule (`__mir_str_canon_int`): an optional '-', then "0" alone or a
     * digit run without a leading zero, fitting an int64. 1 and the value in {@see CANON_V}, else 0.
     */
    private function canon(LirBuilder $b): void
    {
        $this->rt->bss[self::CANON_V] = 8;
        $s = $b->param();
        $z = $b->k(0);
        $no = $b->block();
        $st = $b->block();
        $len = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $b->cbr('le', $len, 0, true, $no, $st);
        $b->at($st);
        $neg = $b->k(0);
        $c0 = $b->ldb($s);
        $isNeg = $b->block();
        $first = $b->block();
        $b->cbr('eq', $c0, 45, true, $isNeg, $first);
        $b->at($isNeg);
        $b->mov($neg, $b->k(1));
        $b->at($first);
        $i = $b->f->newVreg();
        $b->mov($i, $neg);
        $fd = $b->block();
        $b->cbr('ge', $i, $len, false, $no, $fd);
        $b->at($fd);
        $f = $b->ldb($b->op('add', $s, $i));
        $zc = $b->block();
        $dg = $b->block();
        $b->cbr('eq', $f, 48, true, $zc, $dg);
        $b->at($zc);
        $zc1 = $b->block();
        $zok = $b->block();
        $b->cbr('eq', $len, 1, true, $zc1, $no);
        $b->at($zc1);
        $b->cbr('eq', $neg, 0, true, $zok, $no);
        $b->at($zok);
        $b->st($z, $b->adr(self::CANON_V), 0);
        $b->ret($b->k(1));
        $b->at($dg);
        $dg1 = $b->block();
        $loop = $b->block();
        $b->cbr('lo', $f, 49, true, $no, $dg1);
        $b->at($dg1);
        $b->cbr('hi', $f, 57, true, $no, $loop);
        $acc = $b->k(0);
        $body = $b->block();
        $acc1 = $b->block();
        $acc2 = $b->block();
        $step = $b->block();
        $fin = $b->block();
        $lim = $b->k(922337203685477580);
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $d = $b->addi($b->ldb($b->op('add', $s, $i)), -48);
        $b->cbr('hi', $d, 9, true, $no, $acc1);
        $b->at($acc1);
        $b->cbr('gt', $acc, $lim, false, $no, $acc2);
        $b->at($acc2);
        $atEq = $b->block();
        $b->cbr('eq', $acc, $lim, false, $atEq, $step);
        $b->at($atEq);
        $top = $b->addi($neg, 7);
        $b->cbr('gt', $d, $top, false, $no, $step);
        $b->at($step);
        $b->op('add', $b->op('mul', $acc, $b->k(10)), $d, $acc);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $v = $b->f->newVreg();
        $b->mov($v, $acc);
        $ng = $b->block();
        $put = $b->block();
        $b->cbr('ne', $neg, 0, true, $ng, $put);
        $b->at($ng);
        $b->op('sub', $z, $acc, $v);
        $b->at($put);
        $b->st($v, $b->adr(self::CANON_V), 0);
        $b->ret($b->k(1));
        $b->at($no);
        $b->ret($z);
    }

    /**
     * To `$ci` when `$k` is a canonical int string (its value then in `canonValue`), else to `$str`. A key that is
     * empty or opens with a byte above '9' (an identifier) is a string key without the call.
     */
    private static function canonBranch(LirBuilder $b, int $k, LirBlock $ci, LirBlock $str): void
    {
        $byte = $b->block();
        $call = $b->block();
        $b->cbr('le', $b->ld($k, MemoryAbi::STRING_LEN_OFFSET), 0, true, $str, $byte);
        $b->at($byte);
        $b->cbr('hi', $b->ldb($k), 57, true, $str, $call);
        $b->at($call);
        $b->cbr('ne', $b->call(self::CANON, [$k]), 0, true, $ci, $str);
    }

    private function canonValue(LirBuilder $b): int
    {
        return $b->ld($b->adr(self::CANON_V), 0);
    }

    /** `get_s(a, k)` / `has_s(a, k)`: an int-string key reads the int key; packed holds no string keys. */
    private function getStr(LirBuilder $b, int $mode): void
    {
        $a = $b->param();
        $k = $b->param();
        $z = $b->k(0);
        self::nullRet($b, $a, $z);
        $ci = $b->block();
        $str = $b->block();
        self::canonBranch($b, $k, $ci, $str);
        $b->at($ci);
        $b->ret($b->call($mode === 1 ? self::HAS : ($mode === 2 ? self::LOOKUP : self::GET), [$a, $this->canonValue($b)]));
        $b->at($str);
        $hs = $b->block();
        $miss = $b->block();
        $b->cbr('eq', self::hashed($b, $a), 0, true, $miss, $hs);
        $b->at($hs);
        $j = $b->call(self::FIND_STR, [$a, $k]);
        $found = $b->block();
        $b->cbr('lt', $j, 0, true, $miss, $found);
        $b->at($found);
        $e = self::entry($b, $a, $j);
        $b->ret($mode === 1 ? $b->k(1) : ($mode === 2 ? $b->addi($e, self::H + self::V_OFF) : $b->ld($e, self::H + self::V_OFF)));
        $b->at($miss);
        $b->ret($z);
    }

    /** `set_s(a, k, v)` → buffer: update in place, else append a {STRING, k, v} entry co-owning the key. */
    private function setStr(LirBuilder $b): void
    {
        $a = $b->param();
        $k = $b->param();
        $v = $b->param();
        $fresh = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $fresh, $go);
        $b->at($fresh);
        $b->mov($a, $b->call(self::ALLOC, [$b->k(0), $b->k(0)]));
        $b->at($go);
        $ci = $b->block();
        $str = $b->block();
        self::canonBranch($b, $k, $ci, $str);
        $b->at($ci);
        $b->ret($b->call(self::SET, [$a, $this->canonValue($b), $v]));
        $b->at($str);
        $hs = $b->block();
        $prom = $b->block();
        $b->cbr('eq', self::hashed($b, $a), 0, true, $prom, $hs);
        $b->at($prom);
        $b->mov($a, $b->call(self::PROMOTE, [$a]));
        $b->at($hs);
        if (Program::$check) {
            $this->rt->checkIf($b, 'gt', $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), $b->ld($a, MemoryAbi::ARRAY_CAPACITY_OFFSET), 'array length past its capacity (set_s)');
        }
        $j = $b->call(self::FIND_STR, [$a, $k]);
        $upd = $b->block();
        $app = $b->block();
        $b->cbr('lt', $j, 0, true, $app, $upd);
        $b->at($upd);
        $b->st($v, self::entry($b, $a, $j), self::H + self::V_OFF);
        $b->ret($a);
        $b->at($app);
        $b->call(Runtime::RETAIN, [$k], false);
        $b->ret($b->call(self::PUSH, [$a, $b->k(MemoryAbi::ARRAY_KIND_STRING), $k, $v]));
    }

    /** `unset($a[$k])`, string key: the key's reference dies with the entry. */
    private function unsetStr(LirBuilder $b): void
    {
        $a = $b->param();
        $k = $b->param();
        self::nullRet($b, $a, $a);
        $ci = $b->block();
        $str = $b->block();
        self::canonBranch($b, $k, $ci, $str);
        $b->at($ci);
        $b->ret($b->call(self::UNSET, [$a, $this->canonValue($b)]));
        $b->at($str);
        $hs = $b->block();
        $miss = $b->block();
        $b->cbr('eq', self::hashed($b, $a), 0, true, $miss, $hs);
        $b->at($hs);
        $j = $b->call(self::FIND_STR, [$a, $k]);
        $del = $b->block();
        $b->cbr('lt', $j, 0, true, $miss, $del);
        $b->at($del);
        $b->call(self::IX_REMOVE, [$a, $j], false);
        $e = self::entry($b, $a, $j);
        $b->call(Runtime::RELEASE, [$b->ld($e, self::H + self::K_OFF)], false);
        $b->st($b->k(0), $e, self::H + self::K_OFF);
        $b->st($b->k(MemoryAbi::ARRAY_KIND_DELETED), $e, self::H);
        $b->st($b->addi($b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), 1 << MemoryAbi::ARRAY_TOMB_SHIFT), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->at($miss);
        $b->ret($a);
    }

    private function findStr(LirBuilder $b): void
    {
        $a = $b->param();
        $key = $b->param();
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $lin = $b->block();
        $idx = $b->block();
        $miss = $b->block();
        $match = function (LirBuilder $b, int $e, LirBlock $hit, LirBlock $next) use ($key): void {
            $kk = $b->block();
            $cmp = $b->block();
            $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_STRING, true, $kk, $next);
            $b->at($kk);
            $ek = $b->ld($e, self::H + self::K_OFF);
            $b->cbr('eq', $ek, $key, false, $hit, $cmp);
            $b->at($cmp);
            // lengths first: most keys of a small table differ there, and the byte compare is a call + memcmp
            $bytes = $b->block();
            $b->cbr('ne', $b->ld($ek, MemoryAbi::STRING_LEN_OFFSET), $b->ld($key, MemoryAbi::STRING_LEN_OFFSET), false, $next, $bytes);
            $b->at($bytes);
            // then the first byte (every string has one: its NUL), still before the call
            $rest = $b->block();
            $b->cbr('ne', $b->ldb($ek), $b->ldb($key), false, $next, $rest);
            $b->at($rest);
            self::strEqInline($b, $ek, $key, $b->ld($key, MemoryAbi::STRING_LEN_OFFSET), $hit, $next);
        };
        $b->cbr('lt', $len, self::INDEX_THRESHOLD, true, $lin, $idx);
        $b->at($lin);
        $i = $b->k(0);
        $ll = $b->block();
        $lb = $b->block();
        $lhit = $b->block();
        $lnext = $b->block();
        $b->at($ll);
        $b->cbr('ge', $i, $len, false, $miss, $lb);
        $b->at($lb);
        $match($b, self::entry($b, $a, $i), $lhit, $lnext);
        $b->at($lhit);
        $b->ret($i);
        $b->at($lnext);
        $b->addi($i, 1, $i);
        $b->br($ll);
        $b->at($idx);
        $this->probe($b, $a, $b->call(self::HASH_STR, [$key]), $miss, $match);
        $b->at($miss);
        $b->ret($b->k(-1));
    }


    /**
     * Bytes [x, x + n) == [y, y + n) for two strings of length n whose first bytes agree: up to 16 bytes as two
     * overlapping words in place (below 8, the one word ending at the last byte, shifted down past the header bytes it
     * starts in: every string has its header before its bytes), longer through {@see STR_EQ}.
     */
    private static function strEqInline(LirBuilder $b, int $x, int $y, int $n, LirBlock $hit, LirBlock $next): void
    {
        $long = $b->block();
        $mid = $b->block();
        $small = $b->block();
        $tail = $b->block();
        $b->cbr('gt', $n, 16, true, $long, $mid);
        $b->at($long);
        $b->cbr('ne', $b->call(self::STR_EQ, [$x, $y]), 0, true, $hit, $next);
        $b->at($mid);
        $o = $b->addi($n, -8);
        $b->cbr('le', $n, 8, true, $small, $tail);
        $b->at($tail);
        // 9..16 bytes: the first word, then the word ending at the last byte
        $last = $b->block();
        $b->cbr('ne', $b->ld($x, 0), $b->ld($y, 0), false, $next, $last);
        $b->at($last);
        $b->cbr('eq', $b->ld($b->op('add', $x, $o), 0), $b->ld($b->op('add', $y, $o), 0), false, $hit, $next);
        $b->at($small);
        // 1..8 bytes (0: both empty, equal by the first-byte test): the word ending at the last byte, its low 8 - n
        // bytes (the header's) shifted out
        $some = $b->block();
        $b->cbr('eq', $n, 0, true, $hit, $some);
        $b->at($some);
        $sh = self::shl($b, $b->op('sub', $b->k(8), $n), 3);
        $wx = $b->op('shr', $b->ld($b->op('add', $x, $o), 0), $sh);
        $wy = $b->op('shr', $b->ld($b->op('add', $y, $o), 0), $sh);
        $b->cbr('eq', $wx, $wy, false, $hit, $next);
    }
    /** Byte equality over the header lengths. */
    private function strEq(LirBuilder $b): void
    {
        $x = $b->param();
        $y = $b->param();
        $yes = $b->block();
        $no = $b->block();
        $c1 = $b->block();
        $c2 = $b->block();
        $b->cbr('eq', $x, $y, false, $yes, $c1);
        $b->at($c1);
        $n = $b->ld($x, MemoryAbi::STRING_LEN_OFFSET);
        $b->cbr('ne', $n, $b->ld($y, MemoryAbi::STRING_LEN_OFFSET), false, $no, $c2);
        $b->at($c2);
        // up to 16 bytes in place: a literal compare in a character walk must not pay a libc call
        $short = $b->block();
        $long = $b->block();
        $b->cbr('gt', $n, 16, true, $long, $short);
        $b->at($short);
        self::strEqInline($b, $x, $y, $n, $yes, $no);
        $b->at($long);
        $b->cbr('eq', $b->callInt32('memcmp', [$x, $y, $n]), 0, true, $yes, $no);
        $b->at($yes);
        $b->ret($b->k(1));
        $b->at($no);
        $b->ret($b->k(0));
    }

    /**
     * {@see MemoryAbi::stringHash} at run time (`__mir_array_hash_str`): the cached word at
     * hash@-32 when set, else FNV-1a over 8-byte little-endian words then the tail, fmix64;
     * cached back into a heap string (rc > 0).
     */
    private function hashStr(LirBuilder $b): void
    {
        $s = $b->param();
        $hit = $b->block();
        $go = $b->block();
        $cached = StrHdr::hash($b, $s);
        $b->cbr('ne', $cached, 0, true, $hit, $go);
        $b->at($hit);
        $b->ret($cached);
        $b->at($go);
        $n = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $h = $b->k(-3750763034362895579);
        $prime = $b->k(1099511628211);
        $i = $b->k(0);
        $wl = $b->block();
        $wb = $b->block();
        $tl = $b->block();
        $tb = $b->block();
        $mix = $b->block();
        $b->at($wl);
        $b->cbr('gt', $b->addi($i, 8), $n, false, $tl, $wb);
        $b->at($wb);
        $b->op('mul', $b->op('eor', $h, $b->ld($b->op('add', $s, $i), 0)), $prime, $h);
        $b->addi($i, 8, $i);
        $b->br($wl);
        $b->at($tl);
        $b->cbr('ge', $i, $n, false, $mix, $tb);
        $b->at($tb);
        $b->op('mul', $b->op('eor', $h, $b->ldb($b->op('add', $s, $i))), $prime, $h);
        $b->addi($i, 1, $i);
        $b->br($tl);
        $b->at($mix);
        $b->op('eor', $h, self::lsr($b, $h, 33), $h);
        $b->op('mul', $h, $b->k(-49064778989728563), $h);
        $b->op('eor', $h, self::lsr($b, $h, 33), $h);
        $b->op('mul', $h, $b->k(-4265267296055464877), $h);
        $b->op('eor', $h, self::lsr($b, $h, 33), $h);
        $b->mov($h, StrHdr::masked($b, $h));
        $store = $b->block();
        $ret = $b->block();
        $b->cbr('gt', $b->ld($s, MemoryAbi::STRING_RC_OFFSET), 0, true, $store, $ret);
        $b->at($store);
        StrHdr::setHash($b, $s, $h);
        $b->at($ret);
        $b->ret($h);
    }

    private function keyMsg(LirBuilder $b, string $name): void
    {
        $k = $b->param();
        if ($name === self::SOFF_MSG_C) {
            $isStr = $b->f->newVreg();
            $kv = $b->f->newVreg();
            CellRuntime::keyOf($b, $this->rt, $k, $isStr, $kv);
            $this->rt->data['nrt_soff_head'] = Runtime::literal('Uninitialized string offset ');
            $v = $b->call(Runtime::ITOA, [$kv]);
            $r = $b->call(Runtime::CONCAT, [$b->adr('nrt_soff_head', MemoryAbi::STRING_HEADER_SIZE), $v]);
            $b->call(Runtime::RELEASE, [$v], false);
            $b->ret($r);
            return;
        }
        if ($name === self::KEY_MSG_C) {
            $isStr = $b->f->newVreg();
            $kv = $b->f->newVreg();
            CellRuntime::keyOf($b, $this->rt, $k, $isStr, $kv);
            $isP = $b->block();
            $isI = $b->block();
            $b->cbr('ne', $isStr, 0, true, $isP, $isI);
            $b->at($isP);
            $b->ret($b->call(self::KEY_MSG_S, [$kv]));
            $b->at($isI);
            $b->ret($b->call(self::KEY_MSG, [$kv]));
            return;
        }
        $str = $name === self::KEY_MSG_S;
        if ($str) {
            // a canonical int string is the int key (`$a['9']` misses key 9): php names it unquoted
            $ci = $b->block();
            $sb = $b->block();
            self::canonBranch($b, $k, $ci, $sb);
            $b->at($ci);
            $b->ret($b->call(self::KEY_MSG, [$this->canonValue($b)]));
            $b->at($sb);
        }
        $head = 'Undefined array key ' . ($str ? '"' : '');
        $this->rt->data['nrt_km_head' . ($str ? 's' : '')] = Runtime::literal($head);
        $h = $b->adr('nrt_km_head' . ($str ? 's' : ''), MemoryAbi::STRING_HEADER_SIZE);
        $v = $str ? $k : $b->call(Runtime::ITOA, [$k]);
        $r = $b->call(Runtime::CONCAT, [$h, $v]);
        if (!$str) {
            $b->call(Runtime::RELEASE, [$v], false);
            $b->ret($r);
            return;
        }
        $this->rt->data['nrt_km_q'] = Runtime::literal('"');
        $r2 = $b->call(Runtime::CONCAT, [$r, $b->adr('nrt_km_q', MemoryAbi::STRING_HEADER_SIZE)]);
        $b->call(Runtime::RELEASE, [$r], false);
        $b->ret($r2);
    }

    // ── cells (foreach keys of a string-keyed array) ──────────────────

    /** get / has / set / unset by a key cell: dispatch on its tag to the int or string helper. */
    private function cellKey(LirBuilder $b, string $name): void
    {
        $a = $b->param();
        $c = $b->param();
        $v = $name === self::SET_C ? $b->param() : -1;
        $intFn = $name === self::GET_C ? self::GET : ($name === self::HAS_C ? self::HAS : ($name === self::SET_C ? self::SET : ($name === self::LOOKUP_C ? self::LOOKUP : self::UNSET)));
        $strFn = $name === self::GET_C ? self::GET_S : ($name === self::HAS_C ? self::HAS_S : ($name === self::SET_C ? self::SET_S : ($name === self::LOOKUP_C ? self::LOOKUP_S : self::UNSET_S)));
        $isStr = $b->f->newVreg();
        $kv = $b->f->newVreg();
        CellRuntime::keyOf($b, $this->rt, $c, $isStr, $kv);
        $isP = $b->block();
        $isI = $b->block();
        $b->cbr('ne', $isStr, 0, true, $isP, $isI);
        $b->at($isP);
        /** @var int[] $pa */
        $pa = [$a, $kv];
        if ($v >= 0) {
            $pa[] = $v;
        }
        $b->ret($b->call($strFn, $pa));
        $b->at($isI);
        /** @var int[] $ia */
        $ia = [$a, $kv];
        if ($v >= 0) {
            $ia[] = $v;
        }
        $b->ret($b->call($intFn, $ia));
    }

    // ── union, comparison ─────────────────────────────────────────────

    /**
     * A copy of `a` (elements retained by the hint) whose every slot becomes a cell that owns that retain, hint CELL;
     * then `a` is released, so the caller's reference moves to the copy's elements.
     */
    private function cellify(LirBuilder $b): void
    {
        $a = $b->param();
        // `[]` is the null buffer: nothing to convert, and no header to stamp
        $some = $b->block();
        $none = $b->block();
        $b->cbr('eq', $a, 0, true, $none, $some);
        $b->at($none);
        $b->ret($a);
        $b->at($some);
        $c = $b->call(self::COPY, [$a]);
        $flags = $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
        $nullStr = $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE);
        $len = $b->call(self::LIVE_LEN, [$c]);
        $h = self::hashed($b, $c);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $addr = $b->f->newVreg();
        $hs = $b->block();
        $pk = $b->block();
        $go = $b->block();
        $b->cbr('ne', $h, 0, true, $hs, $pk);
        $b->at($pk);
        $b->mov($addr, $b->op('add', self::slot($b, $c, $i), $b->k(self::H)));
        $b->br($go);
        $b->at($hs);
        $b->mov($addr, $b->op('add', self::entry($b, $c, $i), $b->k(self::H + self::V_OFF)));
        $b->at($go);
        $b->st(CellRuntime::boxElem($b, $b->ld($addr, 0), $flags, $nullStr), $addr, 0);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $keep = self::andk($b, $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET), ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->st($b->op('orr', $keep, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)), $c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->call(self::RELEASE, [$a], false);
        $b->ret($c);
    }

    /** {@see ENUM_CELLS}: the ordinals of a typed enum array as OBJ cells of the case singletons (LowerEnums::enumCase). */
    private function enumCells(LirBuilder $b, bool $nested = false): void
    {
        $a = $b->param();
        $cases = $b->param();
        $some = $b->block();
        $none = $b->block();
        $b->cbr('eq', $a, 0, true, $none, $some);
        $b->at($none);
        $b->ret($b->k(0));
        $b->at($some);
        $c = $b->call(self::COPY, [$a]);
        $flags = $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $len = $b->call(self::LIVE_LEN, [$c]);
        $h = self::hashed($b, $c);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $addr = $b->f->newVreg();
        $hs = $b->block();
        $pk = $b->block();
        $go = $b->block();
        $b->cbr('ne', $h, 0, true, $hs, $pk);
        $b->at($pk);
        $b->mov($addr, $b->op('add', self::slot($b, $c, $i), $b->k(self::H)));
        $b->br($go);
        $b->at($hs);
        $b->mov($addr, $b->op('add', self::entry($b, $c, $i), $b->k(self::H + self::V_OFF)));
        $b->at($go);
        if ($nested) {
            // the copy holds a count on each inner array: ENUM_CELLS consumes it for the converted copy
            $in = $b->call(self::ENUM_CELLS, [$b->ld($addr, 0), $cases]);
            $b->st($b->op('orr', self::andk($b, $in, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))), $addr, 0);
        } else {
            $p = $b->op('add', $cases, $b->op('mul', $b->ld($addr, 0), $b->k(Lower::ENUM_REC)));
            $p = $b->addi($p, 8);
            $b->st($b->op('orr', self::andk($b, $p, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ))), $addr, 0);
        }
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $keep = self::andk($b, $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET), ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->st($b->op('orr', $keep, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)), $c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->call(self::RELEASE, [$a], false);
        $b->ret($c);
    }

    /**
     * An array value crossing into a parameter the front end typed `T[]` (a dynamic call, a cell argument): the
     * buffer itself when it already holds class `hint`, else a cell copy ({@see CELLIFY}) converted in place.
     * Pass 1 checks each element's tag (string: no array / object; array / object: that tag), a misfit raising
     * the boundary TypeError for it; pass 2 converts (int / float / bool by php's casts, string by its
     * conversion, array / object by payload, retained) and drops the cell.
     * ponytail: an object element's class is not checked (the narrowing the callee was compiled under)
     */
    private function typed(LirBuilder $b): void
    {
        $a = $b->param();
        $hint = $b->param();
        $site = $b->param();
        $suffix = $b->param();
        $same = $b->block();
        $conv = $b->block();
        $some = $b->block();
        $empty = $b->block();
        // the empty array (a null buffer) is every class's
        $b->cbr('eq', $a, 0, true, $empty, $some);
        $b->at($empty);
        $b->ret($b->k(0));
        $b->at($some);
        $b->cbr('eq', self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK), $hint, false, $same, $conv);
        $b->at($same);
        $b->call(self::RETAIN, [$a], false);
        $b->ret($a);
        $b->at($conv);
        $b->call(self::RETAIN, [$a], false);
        $c = $b->call(self::CELLIFY, [$a]);
        $cells = $b->block();
        $raw = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cells, $raw);
        $b->at($cells);
        $b->ret($c);
        $b->at($raw);
        $flags = $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $len = $b->call(self::LIVE_LEN, [$c]);
        $h = self::hashed($b, $c);
        $pm = MemoryAbi::CELL_PAYLOAD_MASK;
        foreach ([1, 2] as $pass) {
            $i = $b->k(0);
            $loop = $b->block();
            $body = $b->block();
            $fin = $b->block();
            $b->br($loop);
            $b->at($loop);
            $b->cbr('ge', $i, $len, false, $fin, $body);
            $b->at($body);
            $addr = $b->f->newVreg();
            $hs = $b->block();
            $pk = $b->block();
            $go = $b->block();
            $b->cbr('ne', $h, 0, true, $hs, $pk);
            $b->at($pk);
            $b->mov($addr, $b->op('add', self::slot($b, $c, $i), $b->k(self::H)));
            $b->br($go);
            $b->at($hs);
            $b->mov($addr, $b->op('add', self::entry($b, $c, $i), $b->k(self::H + self::V_OFF)));
            $b->at($go);
            $w0 = $b->ld($addr, 0);
            $w = $w0;
            if (Program::$refCells) {
                // a REF cell converts as its box's value; the slot's own word (the REF) is what the drop gives back
                $w = $b->f->newVreg();
                $b->mov($w, $w0);
                $ref = $b->block();
                $plain = $b->block();
                RefRuntime::isRef($b, $w0, $ref, $plain);
                $b->at($ref);
                $b->mov($w, RefRuntime::load($b, RefRuntime::boxOf($b, $w0)));
                $b->at($plain);
            }
            $tg = self::andk($b, self::lsr($b, $w, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::CELL_TAG_MASK);
            $tagged = $b->block();
            $next = $b->block();
            $untag = $b->block();
            $b->cbr('hi', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $tagged, $pass === 1 ? $untag : $next);
            if ($pass === 2) {
                $b->at($tagged);
            }
            if ($pass === 1) {
                // a misfit: string wants no array / object, array / object want their own tag (a float is untagged)
                $bad = $b->block();
                $b->at($untag);
                $ptr = $b->block();
                $b->cbr('ge', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $ptr, $next);
                $b->at($ptr);
                $b->cbr('le', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $bad, $next);
                $b->at($tagged);
                $chkS = $b->block();
                $chkP = $b->block();
                $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $chkS, $chkP);
                $b->at($chkS);
                $b->cbr('ge', $tg, MemoryAbi::CELL_TAG_ARRAY, true, $bad, $next);
                $b->at($chkP);
                $isA = $b->block();
                $notA = $b->block();
                $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $isA, $notA);
                $b->at($isA);
                $b->cbr('eq', $tg, MemoryAbi::CELL_TAG_ARRAY, true, $next, $bad);
                $b->at($notA);
                $isO = $b->block();
                $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $isO, $next);
                $b->at($isO);
                // a null fits an object buffer as its null word 0 (php checks no element class: `?C` slots, `C[]` with a null)
                $isNull = $b->block();
                $b->cbr('eq', $tg, MemoryAbi::CELL_TAG_OBJ, true, $next, $isNull);
                $b->at($isNull);
                $b->cbr('eq', $tg, MemoryAbi::CELL_TAG_NULL, true, $next, $bad);
                $b->at($bad);
                $b->call(CellRuntime::ARG_FAIL, [$w, $site, $suffix], false);
                $b->call(self::RELEASE, [$c], false);
                $b->ret($b->k(0));
                $b->at($next);
            } else {
                $b->br($next);
                $b->at($next);
                $v = $b->f->newVreg();
                $done = $b->block();
                foreach ([MemoryAbi::ARRAY_ELEM_HINT_INT, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, MemoryAbi::ARRAY_ELEM_HINT_BOOL, MemoryAbi::ARRAY_ELEM_HINT_STR] as $hk) {
                    $y = $b->block();
                    $n = $b->block();
                    $b->cbr('eq', $hint, $hk, true, $y, $n);
                    $b->at($y);
                    if ($hk === MemoryAbi::ARRAY_ELEM_HINT_INT) {
                        $b->mov($v, $b->call(CellRuntime::TO_INT, [$w]));
                    } elseif ($hk === MemoryAbi::ARRAY_ELEM_HINT_BOOL) {
                        $b->mov($v, $b->call(CellRuntime::TRUTHY, [$w]));
                    } elseif ($hk === MemoryAbi::ARRAY_ELEM_HINT_FLOAT) {
                        $fv = $b->f->newFvreg();
                        $b->emit(new LirOp('call', $fv, [$w], 0, false, CellRuntime::TO_FLOAT));
                        $b->emit(new LirOp('fbits', $v, [$fv]));
                    } else {
                        // a null element (`array<int, ?string>`) stays null: the readable null string, not ''
                        $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
                        $b->mov($v, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE));
                        $conv = $b->block();
                        $b->cbr('eq', $w, $b->k(MemoryAbi::CELL_NULL), false, $done, $conv);
                        $b->at($conv);
                        $b->mov($v, $b->call(CellRuntime::STR, [$w]));
                        $land = $b->block();
                        $ok = $b->block();
                        // pass 1 refused arrays and objects: STR does not raise here
                        $b->chkexc($land, $ok);
                        $b->at($land);
                        $b->trap();
                        $b->at($ok);
                    }
                    $b->br($done);
                    $b->at($n);
                }
                // array / object: the payload, retained (the cell's count is dropped below)
                $p = self::andk($b, $w, $pm);
                $b->mov($v, $p);
                $isA = $b->block();
                $isO = $b->block();
                $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $isA, $isO);
                $b->at($isA);
                $b->call(self::RETAIN, [$p], false);
                $b->br($done);
                $b->at($isO);
                $b->call(ObjectRuntime::RETAIN, [$p], false);
                $b->br($done);
                $b->at($done);
                $b->st($v, $addr, 0);
                $b->call(CellRuntime::DROP, [$w0], false);
            }
            $b->addi($i, 1, $i);
            $b->br($loop);
            $b->at($fin);
        }
        $keep = self::andk($b, $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET), ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->st($b->op('orr', $keep, $hint), $c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->ret($c);
    }

    /** {@see ENUM_ORDS}: pass 1 checks every element is an OBJ cell of enum class `cid`, pass 2 stores the case ordinals. */
    private function enumOrds(LirBuilder $b): void
    {
        $a = $b->param();
        $cid = $b->param();
        $site = $b->param();
        $suffix = $b->param();
        $some = $b->block();
        $empty = $b->block();
        $b->cbr('eq', $a, 0, true, $empty, $some);
        $b->at($empty);
        $b->ret($b->k(0));
        $b->at($some);
        $b->call(self::RETAIN, [$a], false);
        $c = $b->call(self::CELLIFY, [$a]);
        $len = $b->call(self::LIVE_LEN, [$c]);
        $h = self::hashed($b, $c);
        foreach ([1, 2] as $pass) {
            $i = $b->k(0);
            $loop = $b->block();
            $body = $b->block();
            $fin = $b->block();
            $b->br($loop);
            $b->at($loop);
            $b->cbr('ge', $i, $len, false, $fin, $body);
            $b->at($body);
            $addr = $b->f->newVreg();
            $hs = $b->block();
            $pk = $b->block();
            $go = $b->block();
            $b->cbr('ne', $h, 0, true, $hs, $pk);
            $b->at($pk);
            $b->mov($addr, $b->op('add', self::slot($b, $c, $i), $b->k(self::H)));
            $b->br($go);
            $b->at($hs);
            $b->mov($addr, $b->op('add', self::entry($b, $c, $i), $b->k(self::H + self::V_OFF)));
            $b->at($go);
            $w0 = $b->ld($addr, 0);
            $w = $w0;
            if (Program::$refCells) {
                $w = $b->f->newVreg();
                $b->mov($w, $w0);
                $ref = $b->block();
                $plain = $b->block();
                RefRuntime::isRef($b, $w0, $ref, $plain);
                $b->at($ref);
                $b->mov($w, RefRuntime::load($b, RefRuntime::boxOf($b, $w0)));
                $b->at($plain);
            }
            $bad = $b->block();
            $objTag = $b->block();
            $fit = $b->block();
            $b->cbr('hi', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $objTag, $bad);
            $b->at($objTag);
            $tg = self::andk($b, self::lsr($b, $w, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::CELL_TAG_MASK);
            $isObj = $b->block();
            $b->cbr('eq', $tg, MemoryAbi::CELL_TAG_OBJ, true, $isObj, $bad);
            $b->at($isObj);
            $p = self::andk($b, $w, MemoryAbi::CELL_PAYLOAD_MASK);
            $ecid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            $b->cbr('eq', $ecid, $cid, false, $fit, $bad);
            $b->at($bad);
            if ($pass === 1) {
                $b->call(CellRuntime::ARG_FAIL, [$w, $site, $suffix], false);
                $b->call(self::RELEASE, [$c], false);
                $b->ret($b->k(0));
            } else {
                $b->trap();
            }
            $b->at($fit);
            if ($pass === 2) {
                $b->st($b->ld($p, Lower::ENUM_ORD), $addr, 0);
                $b->call(CellRuntime::DROP, [$w0], false);
            }
            $b->addi($i, 1, $i);
            $b->br($loop);
            $b->at($fin);
        }
        $keep = self::andk($b, $b->ld($c, MemoryAbi::ARRAY_FLAGS_OFFSET), ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->st($b->op('orr', $keep, $b->k(MemoryAbi::ARRAY_ELEM_HINT_INT)), $c, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->ret($c);
    }

    /**
     * {@see TYPED_DEEP}: {@see TYPED} level by level. The outer level converts to raw array words (a +1, made private
     * by {@see COW}), then each element goes through the next level; a converted element replaces the old word, whose
     * count the copy held. A level that raises (TYPED answered 0 for a non-empty array) releases the copy and answers 0.
     */
    private function typedDeep(LirBuilder $b): void
    {
        $a = $b->param();
        $desc = $b->param();
        $site = $b->param();
        $suffix = $b->param();
        $h0 = $b->ldb($desc);
        $next = $b->addi($desc, 1);
        $h1 = $b->ldb($next);
        $leaf = $b->block();
        $deep = $b->block();
        $b->cbr('eq', $h1, 0xFF, true, $leaf, $deep);
        $b->at($leaf);
        $b->ret($b->call(self::TYPED, [$a, $h0, $site, $suffix]));
        $b->at($deep);
        $c0 = $b->call(self::TYPED, [$a, $b->k(MemoryAbi::ARRAY_ELEM_HINT_ARR), $site, $suffix]);
        $zero = $b->block();
        $some = $b->block();
        $b->cbr('eq', $c0, 0, true, $zero, $some);
        $b->at($zero);
        $b->ret($b->k(0));
        $b->at($some);
        $c = $b->call(self::COW, [$c0]);
        $len = $b->call(self::LIVE_LEN, [$c]);
        $h = self::hashed($b, $c);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $addr = $b->f->newVreg();
        $hs = $b->block();
        $pk = $b->block();
        $go = $b->block();
        $b->cbr('ne', $h, 0, true, $hs, $pk);
        $b->at($pk);
        $b->mov($addr, $b->op('add', self::slot($b, $c, $i), $b->k(self::H)));
        $b->br($go);
        $b->at($hs);
        $b->mov($addr, $b->op('add', self::entry($b, $c, $i), $b->k(self::H + self::V_OFF)));
        $b->at($go);
        $e = $b->ld($addr, 0);
        $ne = $b->call(self::TYPED_DEEP, [$e, $next, $site, $suffix]);
        $bad = $b->block();
        $chk = $b->block();
        $ok = $b->block();
        $b->cbr('eq', $ne, 0, true, $chk, $ok);
        $b->at($chk);
        $b->cbr('ne', $e, 0, true, $bad, $ok);
        $b->at($bad);
        $b->call(self::RELEASE, [$c], false);
        $b->ret($b->k(0));
        $b->at($ok);
        $b->st($ne, $addr, 0);
        $b->call(self::RELEASE, [$e], false);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $b->ret($c);
    }

    /**
     * {@see CLAIM}: does every element of the buffer meet a docblock element claim.
     * A buffer hinted `kind` answers at once; an int meets a float claim; a REF is seen through;
     * an untagged word with clear top bits is a raw value (a CELL-stamped buffer may hold raw pointers) and answers for itself.
     */
    private function claim(LirBuilder $b): void
    {
        $a = $b->param();
        $kind = $b->param();
        $inner = $b->param();
        $ok = $b->block();
        $some = $b->block();
        $b->cbr('eq', $a, 0, true, $ok, $some);
        $b->at($ok);
        $b->ret($b->k(0));
        $b->at($some);
        $hint = self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $same = $b->block();
        $diff = $b->block();
        $b->cbr('eq', $hint, $kind, false, $same, $diff);
        $b->at($same);
        $b->cbr('eq', $inner, 0, true, $ok, $diff);
        $b->at($diff);
        $walk = $b->block();
        $notCell = $b->block();
        $notZero = $b->block();
        $b->cbr('eq', $hint, 0, true, $walk, $notZero);
        $b->at($notZero);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $walk, $notCell);
        $b->at($notCell);
        $rawArr = $b->block();
        $raw = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $rawArr, $raw);
        $b->at($rawArr);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $walk, $raw);
        // a typed buffer of another kind: its kind is every element's (an int meets a float claim, a scalar a string one)
        $b->at($raw);
        $intBuf = $b->block();
        $rawBad = $b->block();
        $strK = $b->block();
        $numK = $b->block();
        $notInt = $b->block();
        $notFloat = $b->block();
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $strK, $numK);
        $b->at($strK);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $ok, $notInt);
        $b->at($notInt);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, true, $ok, $notFloat);
        $b->at($notFloat);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_BOOL, true, $ok, $rawBad);
        $b->at($numK);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $intBuf, $rawBad);
        $b->at($intBuf);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, true, $ok, $rawBad);
        $b->at($rawBad);
        $b->ret(self::claimTag($b, $hint));
        $b->at($walk);
        $want = self::claimTag($b, $kind);
        $len = $b->call(self::LIVE_LEN, [$a]);
        $h = self::hashed($b, $a);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $ok, $body);
        $b->at($body);
        $w = $b->f->newVreg();
        $b->mov($w, self::elemAt($b, $a, $i, $h));
        $t = $b->f->newVreg();
        $judge = $b->block();
        $notArr = $b->block();
        $b->mov($t, $b->k(MemoryAbi::CELL_TAG_ARRAY));
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $judge, $notArr);
        $b->at($notArr);
        if (Program::$refCells) {
            $ref = $b->block();
            $plain = $b->block();
            RefRuntime::isRef($b, $w, $ref, $plain);
            $b->at($ref);
            $b->mov($w, RefRuntime::load($b, RefRuntime::boxOf($b, $w)));
            $b->br($plain);
            $b->at($plain);
        }
        $tagged = $b->block();
        $untag = $b->block();
        $b->cbr('hi', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $tagged, $untag);
        $b->at($tagged);
        $b->mov($t, self::andk($b, self::lsr($b, $w, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::CELL_TAG_MASK));
        $b->br($judge);
        $b->at($untag);
        $b->mov($t, $b->k(MemoryAbi::CELL_TAG_FLOAT));
        // a CELL-stamped buffer holds cells only (#776 was its last raw-word producer): an untagged word there is a
        // double, 0.0 and the denormals included; only an unhinted buffer may still hold raw words
        $top = $b->block();
        $unhinted = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $judge, $unhinted);
        $b->at($unhinted);
        $b->cbr('eq', self::lsr($b, $w, 48), 0, true, $top, $judge);
        $b->at($top);
        $b->mov($t, $b->k(0));
        $b->br($judge);
        $b->at($judge);
        $good = $b->block();
        $c1 = $b->block();
        $c2 = $b->block();
        $intLike = $b->block();
        $c3 = $b->block();
        $bad = $b->block();
        $b->cbr('eq', $t, $want, false, $good, $c1);
        $b->at($c1);
        $b->cbr('eq', $t, 0, true, $good, $c2);
        $b->at($c2);
        // a string claim takes any scalar, as a coercive `string` parameter does
        $strC = $b->block();
        $numC = $b->block();
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $strC, $numC);
        $b->at($strC);
        foreach ([MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_FLOAT] as $st) {
            $nx = $b->block();
            $b->cbr('eq', $t, $st, true, $good, $nx);
            $b->at($nx);
        }
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BOOL, true, $good, $bad);
        $b->at($numC);
        $isBig = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_INT, true, $intLike, $isBig);
        $b->at($isBig);
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BIGINT, true, $intLike, $bad);
        $b->at($intLike);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $good, $c3);
        $b->at($c3);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, true, $good, $bad);
        $b->at($bad);
        $big = $b->block();
        $other = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BIGINT, true, $big, $other);
        $b->at($big);
        $b->ret($b->k(MemoryAbi::CELL_TAG_INT));
        $b->at($other);
        $b->ret($t);
        $b->at($good);
        $next = $b->block();
        $arrEl = $b->block();
        $nest = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_ARRAY, true, $arrEl, $next);
        $b->at($arrEl);
        $b->cbr('ne', $inner, 0, true, $nest, $next);
        $b->at($nest);
        $r = $b->call(self::CLAIM, [self::andk($b, $w, MemoryAbi::CELL_PAYLOAD_MASK), $inner, $b->k(0)]);
        $nestBad = $b->block();
        $b->cbr('ne', $r, 0, true, $nestBad, $next);
        $b->at($nestBad);
        $b->ret($r);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($loop);
    }

    /** The cell tag every element of a buffer hinted `$hint` carries ({@see claim}). */
    private static function claimTag(LirBuilder $b, int $hint): int
    {
        $t = $b->f->newVreg();
        $b->mov($t, $b->k(MemoryAbi::CELL_TAG_PTR));
        foreach ([[MemoryAbi::ARRAY_ELEM_HINT_OBJ, MemoryAbi::CELL_TAG_OBJ], [MemoryAbi::ARRAY_ELEM_HINT_ARR, MemoryAbi::CELL_TAG_ARRAY],
                [MemoryAbi::ARRAY_ELEM_HINT_INT, MemoryAbi::CELL_TAG_INT], [MemoryAbi::ARRAY_ELEM_HINT_FLOAT, MemoryAbi::CELL_TAG_FLOAT],
                [MemoryAbi::ARRAY_ELEM_HINT_BOOL, MemoryAbi::CELL_TAG_BOOL]] as $m) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $hint, $m[0], true, $y, $n);
            $b->at($y);
            $b->mov($t, $b->k($m[1]));
            $b->br($n);
            $b->at($n);
        }
        return $t;
    }

    /** The element word at position `$i` of a compacted array with flags `$hashed`. */
    private static function elemAt(LirBuilder $b, int $a, int $i, int $hashed): int
    {
        $w = $b->f->newVreg();
        $hs = $b->block();
        $pk = $b->block();
        $done = $b->block();
        $b->cbr('ne', $hashed, 0, true, $hs, $pk);
        $b->at($pk);
        $b->mov($w, $b->ld(self::slot($b, $a, $i), self::H));
        $b->br($done);
        $b->at($hs);
        $b->mov($w, $b->ld(self::entry($b, $a, $i), self::H + self::V_OFF));
        $b->at($done);
        return $w;
    }

    /** `KEY_CELL_AT` boxes a key past 48 bits into a counted BIGINT; give that box back (a string key is borrowed). */
    private function dropKey(LirBuilder $b, int $k): void
    {
        $big = $b->block();
        $done = $b->block();
        $b->cbr('eq', $b->op('and', $k, $b->k(~MemoryAbi::CELL_PAYLOAD_MASK)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BIGINT)), false, $big, $done);
        $b->at($big);
        $b->call(CellRuntime::DROP, [$k], false);
        $b->at($done);
    }

    /** 1 when `a` holds string keys only and no int index was ever taken: php's array_merge keeps it as it is. */
    private function strKeys(LirBuilder $b): void
    {
        $a = $b->param();
        $no = $b->block();
        $some = $b->block();
        $hs = $b->block();
        $clean = $b->block();
        $b->cbr('eq', $a, 0, true, $no, $some);
        $b->at($some);
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $no);
        $b->at($hs);
        $b->cbr('eq', $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), 0, true, $clean, $no);
        $b->at($clean);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $live = $b->block();
        $next = $b->block();
        $yes = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $yes, $body);
        $b->at($body);
        // a tombstone (kind < 0) is skipped
        $kind = $b->ld(self::entry($b, $a, $i), self::H);
        $b->cbr('lt', $kind, 0, true, $next, $live);
        $b->at($live);
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_KIND_STRING, true, $next, $no);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($yes);
        $b->ret($b->k(1));
        $b->at($no);
        $b->ret($b->k(0));
    }

    /**
     * `l + r` for two arrays of ONE element hint (Lower refuses other shapes): a copy of `l`, then every key of
     * `r` that `l` lacks, in `r`'s order, its element retained by the hint. An empty `l` takes `r`'s hint.
     */
    private function union(LirBuilder $b): void
    {
        $l = $b->param();
        $r = $b->param();
        $res = $b->f->newVreg();
        $b->mov($res, $b->call(self::COPY, [$l]));
        $rn = $b->block();
        $go = $b->block();
        $b->cbr('eq', $r, 0, true, $rn, $go);
        $b->at($rn);
        $b->ret($res);
        $b->at($go);
        $len = $b->call(self::LIVE_LEN, [$r]);
        $rflags = $b->ld($r, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $rh = self::hashed($b, $r);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $take = function () use ($b, $r, $i, $rh, $rflags): int {
            $w = self::elemAt($b, $r, $i, $rh);
            if (Program::$refCells) {
                return $b->call(self::ELEM_DUP, [$w, $rflags]);
            }
            $b->call(self::ELEM_RETAIN, [$w, $rflags], false);
            return $w;
        };
        $next = $b->block();
        // a string key of a hashed `r` into a hashed result: one lookup, then appended as it is stored
        $cell = $b->block();
        $hs = $b->block();
        $str = $b->block();
        $miss = $b->block();
        $b->cbr('ne', $rh, 0, true, $hs, $cell);
        $b->at($hs);
        $e = self::entry($b, $r, $i);
        $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_STRING, true, $str, $cell);
        $b->at($str);
        $resHashed = $b->block();
        $b->cbr('eq', $res, 0, true, $cell, $resHashed);
        $b->at($resHashed);
        $look = $b->block();
        $b->cbr('ne', self::hashed($b, $res), 0, true, $look, $cell);
        $b->at($look);
        $sk = $b->ld($e, self::H + self::K_OFF);
        $b->cbr('ne', $b->call(self::HAS_S, [$res, $sk]), 0, true, $next, $miss);
        $b->at($miss);
        $w = $take();
        $b->call(Runtime::RETAIN, [$sk], false);
        $b->mov($res, $b->call(self::PUSH, [$res, $b->k(MemoryAbi::ARRAY_KIND_STRING), $sk, $w]));
        $b->br($next);
        $b->at($cell);
        $k = $b->call(self::KEY_CELL_AT, [$r, $i]);
        $add = $b->block();
        $drop = $b->block();
        $b->cbr('ne', $b->call(self::HAS_C, [$res, $k]), 0, true, $drop, $add);
        $b->at($add);
        $b->mov($res, $b->call(self::SET_C, [$res, $k, $take()]));
        $b->at($drop);
        $this->dropKey($b, $k);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $out = $b->block();
        $stamp = $b->block();
        $b->cbr('eq', $res, 0, true, $out, $stamp);
        $b->at($stamp);
        $f0 = $b->ld($res, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $keep = self::andk($b, $f0, ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->st($b->op('orr', $keep, self::andk($b, $rflags, MemoryAbi::ARRAY_ELEM_HINT_MASK)), $res, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->at($out);
        $b->ret($res);
    }

    /**
     * `spread_c(acc, xs) → acc'`: a copy of `acc` (borrowed) with cell-hinted `xs` (borrowed) spread onto it, php's
     * ZEND_ADD_ARRAY_UNPACK: integer keys appended, string keys kept; a REF element stays a shared reference unless
     * `xs` holds its only count ({@see ELEM_DUP}).
     */
    private function spreadC(LirBuilder $b): void
    {
        $acc = $b->param();
        $xs = $b->param();
        $res = $b->f->newVreg();
        $b->mov($res, $b->call(self::COPY, [$acc]));
        $len = $b->call(self::LIVE_LEN, [$xs]);
        $xflags = $b->ld($xs, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $xh = self::hashed($b, $xs);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $k = $b->call(self::KEY_CELL_AT, [$xs, $i]);
        $w = $b->call(self::ELEM_DUP, [self::elemAt($b, $xs, $i, $xh), $xflags]);
        $str = $b->block();
        $int = $b->block();
        $next = $b->block();
        $b->cbr('eq', self::lsr($b, $k, MemoryAbi::CELL_TAG_SHIFT), $b->k((MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT) & 0xFFFF), false, $str, $int);
        $b->at($str);
        $old = $b->call(self::GET_C, [$res, $k]);
        $b->mov($res, $b->call(self::SET_C, [$res, $k, $w]));
        $b->call(self::ELEM_DROP, [$old, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)], false);
        $b->br($next);
        $b->at($int);
        $b->mov($res, $b->call(self::APPEND, [$res, $w]));
        $b->at($next);
        $this->dropKey($b, $k);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $out = $b->block();
        $stamp = $b->block();
        $b->cbr('eq', $res, 0, true, $out, $stamp);
        $b->at($stamp);
        $f0 = $b->ld($res, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->st($b->op('orr', self::andk($b, $f0, ~MemoryAbi::ARRAY_ELEM_HINT_MASK), $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)), $res, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->at($out);
        $b->ret($res);
    }

    /** Element `$w` under `$flags`' hint as a cell-helper operand: `$ow` the word, `$ok` its {@see CellRuntime} kind. */
    private function operandOf(LirBuilder $b, int $w, int $flags, int $ow, int $ok): void
    {
        $hint = self::andk($b, $flags, MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $b->mov($ow, $w);
        $done = $b->block();
        if (Program::$refCells) {
            $chk = $b->block();
            $ref = $b->block();
            $go = $b->block();
            $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $chk, $go);
            $b->at($chk);
            RefRuntime::isRef($b, $w, $ref, $go);
            $b->at($ref);
            $b->mov($ow, RefRuntime::load($b, RefRuntime::boxOf($b, $w)));
            $b->at($go);
        }
        $map = [MemoryAbi::ARRAY_ELEM_HINT_INT => CellRuntime::K_INT, MemoryAbi::ARRAY_ELEM_HINT_FLOAT => CellRuntime::K_FLOAT,
            MemoryAbi::ARRAY_ELEM_HINT_BOOL => CellRuntime::K_BOOL, MemoryAbi::ARRAY_ELEM_HINT_STR => CellRuntime::K_STR,
            MemoryAbi::ARRAY_ELEM_HINT_CELL => CellRuntime::K_CELL];
        // a null `?object` element is the 0 word, a null `?string` one that or Runtime::NULL_STR: both compare as null
        $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
        $nul = $b->block();
        foreach ($map as $h => $kind) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $hint, $h, true, $y, $n);
            $b->at($y);
            $b->mov($ok, $b->k($kind));
            if ($kind === CellRuntime::K_STR) {
                $set2 = $b->block();
                $b->cbr('eq', $ow, 0, true, $nul, $set2);
                $b->at($set2);
                $b->cbr('eq', $ow, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE), false, $nul, $done);
            } else {
                $b->br($done);
            }
            $b->at($n);
        }
        $arr = $b->block();
        $bad = $b->block();
        $notArr = $b->block();
        $obj = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $arr, $notArr);
        $b->at($notArr);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $obj, $bad);
        // an object element compares as its cell (the object compare behind the cell helpers)
        $b->at($obj);
        $set = $b->block();
        $b->cbr('eq', $w, 0, true, $nul, $set);
        $b->at($set);
        $b->mov($ow, $b->op('orr', self::andk($b, $w, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ))));
        $b->mov($ok, $b->k(CellRuntime::K_CELL));
        $b->br($done);
        // an element hint with no cell form: trap, never a wrong answer
        $b->at($bad);
        $b->trap();
        $b->at($arr);
        $b->mov($ow, $b->op('orr', self::andk($b, $w, MemoryAbi::CELL_PAYLOAD_MASK), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))));
        $b->mov($ok, $b->k(CellRuntime::K_CELL));
        $b->br($done);
        $b->at($nul);
        $b->mov($ow, $b->k(MemoryAbi::CELL_NULL));
        $b->mov($ok, $b->k(CellRuntime::K_CELL));
        $b->at($done);
    }

    /**
     * `l == r`, `l === r`, `l <=> r` between arrays (php's `zend_compare` / `zend_is_identical` over
     * hashes): count first; `==` / `<=>` look each key of `l` up in `r`, `===` walks both in order and
     * wants identical keys; elements go through {@see CellRuntime}'s compare helpers by their hints.
     */
    /**
     * {@see NAME_KEYS}: an array holding an int key is separated (cow) and promoted, then each INT entry becomes a
     * STRING one keyed by the int's decimal text (owned by the array, released with it); the bucket index is dropped
     * (rebuilt from the new keys). ponytail: an arena view's new keys are heap strings its release leaves behind.
     */
    private function nameKeys(LirBuilder $b): void
    {
        $a = $b->param();
        self::nullRet($b, $a, $a);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $none = $b->block();
        $conv = $b->block();
        $scan = $b->block();
        $pk = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $scan, $pk);
        $b->at($pk);
        $b->cbr('eq', $len, 0, true, $none, $conv);
        $b->at($scan);
        $i = $b->k(0);
        $l = $b->block();
        $body = $b->block();
        $nx = $b->block();
        $b->at($l);
        $b->cbr('ge', $i, $len, false, $none, $body);
        $b->at($body);
        $b->cbr('eq', $b->ld(self::entry($b, $a, $i), self::H), MemoryAbi::ARRAY_KIND_INT, true, $conv, $nx);
        $b->at($nx);
        $b->addi($i, 1, $i);
        $b->br($l);
        $b->at($none);
        $b->ret($a);
        $b->at($conv);
        $c = $b->f->newVreg();
        $b->mov($c, $b->call(self::COW, [$a]));
        $go = $b->block();
        $prom = $b->block();
        $b->cbr('ne', self::hashed($b, $c), 0, true, $go, $prom);
        $b->at($prom);
        $b->mov($c, $b->call(self::PROMOTE, [$c]));
        $b->at($go);
        $b->call(self::IX_DROP, [$c], false);
        $n = $b->ld($c, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $j = $b->k(0);
        $l2 = $b->block();
        $body2 = $b->block();
        $fix = $b->block();
        $nx2 = $b->block();
        $done = $b->block();
        $b->at($l2);
        $b->cbr('ge', $j, $n, false, $done, $body2);
        $b->at($body2);
        $e = self::entry($b, $c, $j);
        $b->cbr('eq', $b->ld($e, self::H), MemoryAbi::ARRAY_KIND_INT, true, $fix, $nx2);
        $b->at($fix);
        $b->st($b->call(Runtime::ITOA, [$b->ld($e, self::H + self::K_OFF)]), $e, self::H + self::K_OFF);
        $b->st($b->k(MemoryAbi::ARRAY_KIND_STRING), $e, self::H);
        $b->at($nx2);
        $b->addi($j, 1, $j);
        $b->br($l2);
        $b->at($done);
        $b->ret($c);
    }

    private function cmp(LirBuilder $b): void
    {
        $l = $b->param();
        $r = $b->param();
        $mode = $b->param();
        $nl = $b->call(self::COUNT, [$l]);
        $nr = $b->call(self::COUNT, [$r]);
        $eqc = $b->block();
        $neq = $b->block();
        $b->cbr('eq', $nl, $nr, false, $eqc, $neq);
        $b->at($neq);
        $ord = $b->block();
        $no = $b->block();
        $b->cbr('eq', $mode, self::CMP_ORDER, true, $ord, $no);
        $b->at($no);
        $b->ret($b->k(0));
        $b->at($ord);
        $lt = $b->f->newVreg();
        $b->emit(new LirOp('cset', $lt, [$nl, $nr], 0, false, '', 'lt'));
        $b->ret($b->op('sub', $b->k(1), $b->op('add', $lt, $lt)));
        $b->at($eqc);
        // the answer when every element matched: `==` / `===` true, `<=>` 0
        $allSame = $b->f->newVreg();
        $b->emit(new LirOp('cset', $allSame, [$mode], self::CMP_ORDER, true, '', 'ne'));
        $zero = $b->block();
        $walk = $b->block();
        $b->cbr('eq', $nl, 0, true, $zero, $walk);
        $b->at($zero);
        $b->ret($allSame);
        $b->at($walk);
        $len = $b->call(self::LIVE_LEN, [$l]);
        $b->call(self::LIVE_LEN, [$r], false);
        $lflags = $b->ld($l, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $rflags = $b->ld($r, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $lh = self::hashed($b, $l);
        $rh = self::hashed($b, $r);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $cont = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $fin, $body);
        $b->at($body);
        $k = $b->call(self::KEY_CELL_AT, [$l, $i]);
        $wl = self::elemAt($b, $l, $i, $lh);
        $wr = $b->f->newVreg();
        $strict = $b->block();
        $loose = $b->block();
        $have = $b->block();
        $b->cbr('eq', $mode, self::CMP_SAME, true, $strict, $loose);
        $b->at($strict);
        $k2 = $b->call(self::KEY_CELL_AT, [$r, $i]);
        $same = $b->call(CellRuntime::SAME, [$k, $k2, $b->k(0)]);
        $this->dropKey($b, $k2);
        $kok = $b->block();
        $kbad = $b->block();
        $b->cbr('ne', $same, 0, true, $kok, $kbad);
        $b->at($kbad);
        $this->dropKey($b, $k);
        $b->ret($b->k(0));
        $b->at($kok);
        $b->mov($wr, self::elemAt($b, $r, $i, $rh));
        $b->br($have);
        $b->at($loose);
        $p = $b->call(self::LOOKUP_C, [$r, $k]);
        $hit = $b->block();
        $miss = $b->block();
        $b->cbr('ne', $p, 0, true, $hit, $miss);
        $b->at($miss);
        $this->dropKey($b, $k);
        // a key `r` lacks: `==` false, `<=>` uncomparable (2)
        $isOrd = $b->f->newVreg();
        $b->emit(new LirOp('cset', $isOrd, [$mode], self::CMP_ORDER, true, '', 'eq'));
        $b->ret(self::shl($b, $isOrd, 1));
        $b->at($hit);
        $b->mov($wr, $b->ld($p, 0));
        $b->at($have);
        $this->dropKey($b, $k);
        $ow1 = $b->f->newVreg();
        $ok1 = $b->f->newVreg();
        $ow2 = $b->f->newVreg();
        $ok2 = $b->f->newVreg();
        $this->operandOf($b, $wl, $lflags, $ow1, $ok1);
        $this->operandOf($b, $wr, $rflags, $ow2, $ok2);
        $m = $b->op('orr', self::shl($b, $ok1, 4), self::shl($b, $ok2, 8));
        $isS = $b->block();
        $notS = $b->block();
        $b->cbr('eq', $mode, self::CMP_SAME, true, $isS, $notS);
        $b->at($isS);
        $sr = $b->call(CellRuntime::SAME, [$ow1, $ow2, $m]);
        $b->cbr("ne", $sr, 0, true, $cont, $this->retBlock($b, 0));
        $b->at($notS);
        $isE = $b->block();
        $isO = $b->block();
        $b->cbr('eq', $mode, self::CMP_EQ, true, $isE, $isO);
        $b->at($isE);
        $er = $b->call(CellRuntime::EQ, [$ow1, $ow2, $m]);
        $b->cbr('ne', $er, 0, true, $cont, $this->retBlock($b, 0));
        $b->at($isO);
        $or = $b->call(CellRuntime::CMP, [$ow1, $ow2, $m]);
        $oDiff = $b->block();
        $b->cbr('eq', $or, 0, true, $cont, $oDiff);
        $b->at($oDiff);
        $b->ret($or);
        $b->at($cont);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($fin);
        $b->ret($allSame);
    }

    /** A block that returns the constant `$v`, laid out after the current code (the builder resumes where it was). */
    private function retBlock(LirBuilder $b, int $v): LirBlock
    {
        $blk = $b->block();
        $saved = $b->cur;
        $b->f->blocks[] = $blk;
        $b->cur = $blk;
        $b->ret($b->k($v));
        $b->cur = $saved;
        return $blk;
    }

    // ── builtins over one walk ───────────────────────────────────────

    /**
     * Walk the live elements of `a` in order: `$body($b, $word)` per element. One loop per layout (packed words,
     * hashed entries), each four elements per trip with constant offsets plus a one-element tail, so the scan pays
     * one bound test and one pointer step per four elements (bench `in_array_int`: LLVM vectorizes this). `$oct`, when
     * given, first takes the packed words eight at a time by their address (a vector test).
     * @param callable(LirBuilder, int): void $body
     * @param ?callable(LirBuilder, list<int>): void $quad
     * @param ?callable(LirBuilder, int): void $oct
     */
    private function walk(LirBuilder $b, int $a, callable $body, ?callable $quad = null, ?callable $oct = null): void
    {
        $len = $b->call(self::LIVE_LEN, [$a]);
        $go = $b->block();
        $done = $b->block();
        $hs = $b->block();
        $packed = $b->block();
        $b->cbr('eq', $len, 0, true, $done, $go);
        $b->at($go);
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $packed);
        $b->at($packed);
        $this->walkLoop($b, $b->addi($a, self::H), $len, 8, $body, $done, $quad, $oct);
        $b->at($hs);
        $this->walkLoop($b, $b->addi($a, self::H + self::V_OFF), $len, self::ESZ, $body, $done, $quad);
        $b->at($done);
    }

    /**
     * `$len` (> 0) elements of `$esz` bytes from `$p`, unrolled by four, then `br $done`. `$quad`, when given, takes the
     * four words of an unrolled trip at once (`$body` still takes the tail one by one); `$oct` (8-byte elements only)
     * takes eight elements by their address before that.
     * @param callable(LirBuilder, int): void $body
     * @param ?callable(LirBuilder, list<int>): void $quad
     * @param ?callable(LirBuilder, int): void $oct
     */
    private function walkLoop(LirBuilder $b, int $p0, int $len, int $esz, callable $body, LirBlock $done, ?callable $quad = null, ?callable $oct = null): void
    {
        $p = $b->f->newVreg();
        $b->mov($p, $p0);
        $i = $b->k(0);
        $four = $quad;
        $l8 = $oct !== null ? $b->block() : null;
        $eight = $oct !== null ? $b->block() : null;
        $l4 = $b->block();
        $quad = $b->block();
        $l1 = $b->block();
        $one = $b->block();
        if ($oct !== null && $l8 !== null && $eight !== null) {
            $b->br($l8);
            $b->at($l8);
            $b->cbr('gt', $b->addi($i, 8), $len, false, $l4, $eight);
            $b->at($eight);
            $oct($b, $p);
            $b->addi($p, 64, $p);
            $b->addi($i, 8, $i);
            $b->br($l8);
        } else {
            $b->br($l4);
        }
        $b->at($l4);
        $b->cbr('gt', $b->addi($i, 4), $len, false, $l1, $quad);
        $b->at($quad);
        if ($four !== null) {
            /** @var list<int> $ws */
            $ws = [];
            for ($k = 0; $k < 4; $k++) {
                $ws[] = $b->ld($p, $k * $esz);
            }
            $four($b, $ws);
        } else {
            for ($k = 0; $k < 4; $k++) {
                $body($b, $b->ld($p, $k * $esz));
            }
        }
        $b->addi($p, 4 * $esz, $p);
        $b->addi($i, 4, $i);
        $b->br($l4);
        $b->at($l1);
        $b->cbr('ge', $i, $len, false, $done, $one);
        $b->at($one);
        $body($b, $b->ld($p, 0));
        $b->addi($p, $esz, $p);
        $b->addi($i, 1, $i);
        $b->br($l1);
    }

    /** {@see IS_LIST}: packed is a list; a hashed buffer when its keys are the ints 0..n-1 in order. */
    private function isList(LirBuilder $b): void
    {
        $a = $b->param();
        $len = $b->call(self::LIVE_LEN, [$a]);
        $yes = $this->retBlock($b, 1);
        $no = $this->retBlock($b, 0);
        $go = $b->block();
        $b->cbr('eq', $len, 0, true, $yes, $go);
        $b->at($go);
        $hs = $b->block();
        $b->cbr('eq', self::hashed($b, $a), 0, true, $yes, $hs);
        $b->at($hs);
        $i = $b->k(0);
        $e = $b->f->newVreg();
        $b->mov($e, $b->addi($a, self::H));
        $head = $b->block();
        $body = $b->block();
        $key = $b->block();
        $next = $b->block();
        $b->br($head);
        $b->at($head);
        $b->cbr('ge', $i, $len, false, $yes, $body);
        $b->at($body);
        $b->cbr('ne', $b->ld($e, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET), MemoryAbi::ARRAY_KIND_INT, true, $no, $key);
        $b->at($key);
        $b->cbr('ne', $b->ld($e, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET), $i, false, $no, $next);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->addi($e, self::ESZ, $e);
        $b->br($head);
    }

    /**
     * {@see SORT_INT}: insertion-sorted runs of 16 in place, then bottom-up merges between the buffer and a malloc'd
     * one (byte offsets throughout), copied back when the last pass ends in the scratch buffer.
     */
    private function sortInt(LirBuilder $b): void
    {
        $a = $b->param();
        $no = $this->retBlock($b, 0);
        $yes = $this->retBlock($b, 1);
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $yes, $go);
        $b->at($go);
        $fl = self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET),
            MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_TOMB_FIELD_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $ints = $b->block();
        $notInt = $b->block();
        $cells = $b->block();
        $p = $b->addi($a, self::H);
        $end = self::shl($b, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), 3);
        // a cell list of inline ints (a typed list widened at a by-ref `array` boundary): sorted as `w << 16` (the
        // 48-bit payload sign-extended, its order) and boxed back after; any other cell leaves the buffer untouched
        $boxed = $b->k(0);
        $b->cbr('eq', $fl, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $ints, $notInt);
        $b->at($notInt);
        $b->cbr('ne', $fl, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $no, $cells);
        $b->at($cells);
        $ih = (MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) >> MemoryAbi::CELL_TAG_SHIFT) & 0xFFFF;
        foreach ([0, 1] as $pass) {
            $q = $b->k(0);
            $qh = $b->block();
            $qb = $b->block();
            $qd = $b->block();
            $b->br($qh);
            $b->at($qh);
            $b->cbr('ge', $q, $end, false, $qd, $qb);
            $b->at($qb);
            $at = $b->op('add', $p, $q);
            $w = $b->ld($at, 0);
            if ($pass === 0) {
                $isInt = $b->block();
                $b->cbr('ne', self::lsr($b, $w, MemoryAbi::CELL_TAG_SHIFT), $b->k($ih), false, $no, $isInt);
                $b->at($isInt);
            } else {
                $b->st(self::shl($b, $w, 16), $at, 0);
            }
            $b->addi($q, 8, $q);
            $b->br($qh);
            $b->at($qd);
        }
        $b->mov($boxed, $b->k(1));
        $b->at($ints);
        $min = function (LirBuilder $b, int $x, int $y): int {
            $d = $b->f->newVreg();
            $b->mov($d, $x);
            $big = $b->block();
            $ok = $b->block();
            $b->cbr('gt', $d, $y, false, $big, $ok);
            $b->at($big);
            $b->mov($d, $y);
            $b->at($ok);
            return $d;
        };
        // runs of 16: [lo, hi)
        $lo = $b->k(0);
        $rh = $b->block();
        $rb = $b->block();
        $merge = $b->block();
        $b->br($rh);
        $b->at($rh);
        $b->cbr('ge', $lo, $end, false, $merge, $rb);
        $b->at($rb);
        $hi = $min($b, $b->addi($lo, 128), $end);
        $j = $b->f->newVreg();
        $b->mov($j, $b->addi($lo, 8));
        $jh = $b->block();
        $jb = $b->block();
        $jn = $b->block();
        $b->br($jh);
        $b->at($jh);
        $b->cbr('ge', $j, $hi, false, $jn, $jb);
        $b->at($jb);
        $v = $b->ld($b->op('add', $p, $j), 0);
        $k = $b->f->newVreg();
        $b->mov($k, $j);
        $kh = $b->block();
        $kc = $b->block();
        $kb = $b->block();
        $kd = $b->block();
        $b->br($kh);
        $b->at($kh);
        $b->cbr('le', $k, $lo, false, $kd, $kc);
        $b->at($kc);
        $at = $b->op('add', $p, $k);
        $u = $b->ld($at, -8);
        $b->cbr('le', $u, $v, false, $kd, $kb);
        $b->at($kb);
        $b->st($u, $at, 0);
        $b->addi($k, -8, $k);
        $b->br($kh);
        $b->at($kd);
        $b->st($v, $b->op('add', $p, $k), 0);
        $b->addi($j, 8, $j);
        $b->br($jh);
        $b->at($jn);
        $b->addi($lo, 128, $lo);
        $b->br($rh);
        // merges of width w (bytes) from src into dst
        $b->at($merge);
        $done = $b->block();
        $big = $b->block();
        $fin = $b->block();
        $b->cbr('le', $end, 128, true, $fin, $big);
        $b->at($big);
        $tmp = $b->call('malloc', [$end]);
        $src = $b->f->newVreg();
        $dst = $b->f->newVreg();
        $b->mov($src, $p);
        $b->mov($dst, $tmp);
        $w = $b->k(128);
        $wh = $b->block();
        $wb = $b->block();
        $b->br($wh);
        $b->at($wh);
        $b->cbr('ge', $w, $end, false, $done, $wb);
        $b->at($wb);
        $l0 = $b->k(0);
        $lh = $b->block();
        $lb = $b->block();
        $ln = $b->block();
        $b->br($lh);
        $b->at($lh);
        $b->cbr('ge', $l0, $end, false, $ln, $lb);
        $b->at($lb);
        $mid = $min($b, $b->op('add', $l0, $w), $end);
        $hi2 = $min($b, $b->op('add', $mid, $w), $end);
        $l = $b->f->newVreg();
        $r = $b->f->newVreg();
        $o = $b->f->newVreg();
        $b->mov($l, $l0);
        $b->mov($r, $mid);
        $b->mov($o, $l0);
        $mh = $b->block();
        $mc = $b->block();
        $mb = $b->block();
        $left = $b->block();
        $right = $b->block();
        $mn = $b->block();
        $tail = $b->block();
        $b->br($mh);
        $b->at($mh);
        $b->cbr('ge', $l, $mid, false, $tail, $mc);
        $b->at($mc);
        $b->cbr('ge', $r, $hi2, false, $tail, $mb);
        $b->at($mb);
        $x1 = $b->ld($b->op('add', $src, $l), 0);
        $x2 = $b->ld($b->op('add', $src, $r), 0);
        $b->cbr('le', $x1, $x2, false, $left, $right);
        $b->at($left);
        $b->st($x1, $b->op('add', $dst, $o), 0);
        $b->addi($l, 8, $l);
        $b->br($mn);
        $b->at($right);
        $b->st($x2, $b->op('add', $dst, $o), 0);
        $b->addi($r, 8, $r);
        $b->at($mn);
        $b->addi($o, 8, $o);
        $b->br($mh);
        $b->at($tail);
        $nl = $b->op('sub', $mid, $l);
        $b->call('memcpy', [$b->op('add', $dst, $o), $b->op('add', $src, $l), $nl], false);
        $o2 = $b->op('add', $o, $nl);
        $b->call('memcpy', [$b->op('add', $dst, $o2), $b->op('add', $src, $r), $b->op('sub', $hi2, $r)], false);
        $b->op('add', $l0, self::shl($b, $w, 1), $l0);
        $b->br($lh);
        $b->at($ln);
        $t = $b->f->newVreg();
        $b->mov($t, $src);
        $b->mov($src, $dst);
        $b->mov($dst, $t);
        $b->op('add', $w, $w, $w);
        $b->br($wh);
        $b->at($done);
        $back = $b->block();
        $free = $b->block();
        $b->cbr('eq', $src, $p, false, $free, $back);
        $b->at($back);
        $b->call('memcpy', [$p, $src, $end], false);
        $b->at($free);
        $b->call('free', [$tmp], false);
        $b->br($fin);
        $b->at($fin);
        $unbox = $b->block();
        $b->cbr('eq', $boxed, 0, true, $yes, $unbox);
        $b->at($unbox);
        $q = $b->k(0);
        $uh = $b->block();
        $ub = $b->block();
        $b->br($uh);
        $b->at($uh);
        $b->cbr('ge', $q, $end, false, $yes, $ub);
        $b->at($ub);
        $at = $b->op('add', $p, $q);
        $b->st($b->op('orr', self::lsr($b, $b->ld($at, 0), 16), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT))), $at, 0);
        $b->addi($q, 8, $q);
        $b->br($uh);
    }

    /**
     * {@see SORT_STR} / {@see RSORT_STR}: the stable merge sort of {@see sortInt} over a packed raw-string list, the
     * order from {@see StdRuntime::STR_CMP} (`fold` = SORT_FLAG_CASE). The elements are only permuted, so the counts stay.
     */
    private function sortStr(LirBuilder $b, bool $desc): void
    {
        $a = $b->param();
        $fold = $b->param();
        $no = $this->retBlock($b, 0);
        $yes = $this->retBlock($b, 1);
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $yes, $go);
        $b->at($go);
        $fl = self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET),
            MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_TOMB_FIELD_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $ok = $b->block();
        $b->cbr('eq', $fl, MemoryAbi::ARRAY_ELEM_HINT_STR, true, $ok, $no);
        $b->at($ok);
        $p = $b->addi($a, self::H);
        $end = self::shl($b, $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), 3);
        // in order: x may stay before y (a tie keeps the original order, the sort is stable)
        $inOrder = function (LirBuilder $b, int $x, int $y, LirBlock $t, LirBlock $f) use ($fold, $desc): void {
            $d = $b->call(StdRuntime::STR_CMP, [$x, $y, $b->k(-1), $fold]);
            $b->cbr($desc ? 'ge' : 'le', $d, 0, true, $t, $f);
        };
        $min = function (LirBuilder $b, int $x, int $y): int {
            $d = $b->f->newVreg();
            $b->mov($d, $x);
            $big = $b->block();
            $okb = $b->block();
            $b->cbr('gt', $d, $y, false, $big, $okb);
            $b->at($big);
            $b->mov($d, $y);
            $b->at($okb);
            return $d;
        };
        $lo = $b->k(0);
        $rh = $b->block();
        $rb = $b->block();
        $merge = $b->block();
        $b->br($rh);
        $b->at($rh);
        $b->cbr('ge', $lo, $end, false, $merge, $rb);
        $b->at($rb);
        $hi = $min($b, $b->addi($lo, 128), $end);
        $j = $b->f->newVreg();
        $b->mov($j, $b->addi($lo, 8));
        $jh = $b->block();
        $jb = $b->block();
        $jn = $b->block();
        $b->br($jh);
        $b->at($jh);
        $b->cbr('ge', $j, $hi, false, $jn, $jb);
        $b->at($jb);
        $v = $b->ld($b->op('add', $p, $j), 0);
        $k = $b->f->newVreg();
        $b->mov($k, $j);
        $kh = $b->block();
        $kc = $b->block();
        $kb = $b->block();
        $kd = $b->block();
        $b->br($kh);
        $b->at($kh);
        $b->cbr('le', $k, $lo, false, $kd, $kc);
        $b->at($kc);
        $at = $b->op('add', $p, $k);
        $u = $b->ld($at, -8);
        $inOrder($b, $u, $v, $kd, $kb);
        $b->at($kb);
        $b->st($u, $at, 0);
        $b->addi($k, -8, $k);
        $b->br($kh);
        $b->at($kd);
        $b->st($v, $b->op('add', $p, $k), 0);
        $b->addi($j, 8, $j);
        $b->br($jh);
        $b->at($jn);
        $b->addi($lo, 128, $lo);
        $b->br($rh);
        $b->at($merge);
        $done = $b->block();
        $big = $b->block();
        $b->cbr('le', $end, 128, true, $yes, $big);
        $b->at($big);
        $tmp = $b->call('malloc', [$end]);
        $src = $b->f->newVreg();
        $dst = $b->f->newVreg();
        $b->mov($src, $p);
        $b->mov($dst, $tmp);
        $w = $b->k(128);
        $wh = $b->block();
        $wb = $b->block();
        $b->br($wh);
        $b->at($wh);
        $b->cbr('ge', $w, $end, false, $done, $wb);
        $b->at($wb);
        $l0 = $b->k(0);
        $lh = $b->block();
        $lb = $b->block();
        $ln = $b->block();
        $b->br($lh);
        $b->at($lh);
        $b->cbr('ge', $l0, $end, false, $ln, $lb);
        $b->at($lb);
        $mid = $min($b, $b->op('add', $l0, $w), $end);
        $hi2 = $min($b, $b->op('add', $mid, $w), $end);
        $l = $b->f->newVreg();
        $r = $b->f->newVreg();
        $o = $b->f->newVreg();
        $b->mov($l, $l0);
        $b->mov($r, $mid);
        $b->mov($o, $l0);
        $mh = $b->block();
        $mc = $b->block();
        $mb = $b->block();
        $left = $b->block();
        $right = $b->block();
        $mn = $b->block();
        $tail = $b->block();
        $b->br($mh);
        $b->at($mh);
        $b->cbr('ge', $l, $mid, false, $tail, $mc);
        $b->at($mc);
        $b->cbr('ge', $r, $hi2, false, $tail, $mb);
        $b->at($mb);
        $x1 = $b->ld($b->op('add', $src, $l), 0);
        $x2 = $b->ld($b->op('add', $src, $r), 0);
        $inOrder($b, $x1, $x2, $left, $right);
        $b->at($left);
        $b->st($x1, $b->op('add', $dst, $o), 0);
        $b->addi($l, 8, $l);
        $b->br($mn);
        $b->at($right);
        $b->st($x2, $b->op('add', $dst, $o), 0);
        $b->addi($r, 8, $r);
        $b->at($mn);
        $b->addi($o, 8, $o);
        $b->br($mh);
        $b->at($tail);
        $nl = $b->op('sub', $mid, $l);
        $b->call('memcpy', [$b->op('add', $dst, $o), $b->op('add', $src, $l), $nl], false);
        $o2 = $b->op('add', $o, $nl);
        $b->call('memcpy', [$b->op('add', $dst, $o2), $b->op('add', $src, $r), $b->op('sub', $hi2, $r)], false);
        $b->op('add', $l0, self::shl($b, $w, 1), $l0);
        $b->br($lh);
        $b->at($ln);
        $t = $b->f->newVreg();
        $b->mov($t, $src);
        $b->mov($src, $dst);
        $b->mov($dst, $t);
        $b->op('add', $w, $w, $w);
        $b->br($wh);
        $b->at($done);
        $back = $b->block();
        $free = $b->block();
        $b->cbr('eq', $src, $p, false, $free, $back);
        $b->at($back);
        $b->call('memcpy', [$p, $src, $end], false);
        $b->at($free);
        $b->call('free', [$tmp], false);
        $b->ret($b->k(1));
    }

    /** `in_array(v, a)` strict over raw words (int / bool), or by string bytes (`$str`). */
    private function inArray(LirBuilder $b, bool $str): void
    {
        $v = $b->param();
        $a = $b->param();
        $this->walk($b, $a, function (LirBuilder $b, int $w) use ($v, $str): void {
            $yes = $b->block();
            $no = $b->block();
            if ($str) {
                $b->cbr('ne', $b->call(self::STR_EQ, [$w, $v]), 0, true, $yes, $no);
            } else {
                $b->cbr('eq', $w, $v, false, $yes, $no);
            }
            $b->at($yes);
            $b->ret($b->k(1));
            $b->at($no);
        }, $str ? null : function (LirBuilder $b, array $ws) use ($v): void {
            // four raw words against the needle in one test (arm64: cmp + three ccmp)
            /** @var list<int> $srcs (a typed list: a cell-element literal here floors `LirOp::$srcs` program-wide) */
            $srcs = [$v];
            foreach ($ws as $w) {
                $srcs[] = (int)$w;
            }
            $hit = $b->f->newVreg();
            $b->emit(new LirOp('eqany', $hit, $srcs));
            $yes = $b->block();
            $no = $b->block();
            $b->cbr('ne', $hit, 0, true, $yes, $no);
            $b->at($yes);
            $b->ret($b->k(1));
            $b->at($no);
        }, $str ? null : function (LirBuilder $b, int $p) use ($v): void {
            // eight packed words against the needle in one vector test
            $hit = $b->f->newVreg();
            $b->emit(new LirOp('veqw', $hit, [$v, $p]));
            $yes = $b->block();
            $no = $b->block();
            $b->cbr('ne', $hit, 0, true, $yes, $no);
            $b->at($yes);
            $b->ret($b->k(1));
            $b->at($no);
        });
        $b->ret($b->k(0));
    }

    /** `array_sum` of a float list: a float sum over double bits. (An int list's sum is `int|float`, the prelude body's.) */
    private function sumF(LirBuilder $b): void
    {
        $a = $b->param();
        $acc = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $acc, [], 0));
        $this->walk($b, $a, function (LirBuilder $b, int $w) use ($acc): void {
            $d = $b->f->newFvreg();
            $b->emit(new LirOp('bitsf', $d, [$w]));
            $b->emit(new LirOp('fadd', $acc, [$acc, $d]));
        });
        $b->ret($acc);
    }

    /**
     * `implode(sep, a)` of an int / float array into one buffer grown by `reserve`: an int's digits, a float's echo text
     * (`ftoa_buf`, precision 14) written in place; an element of any other hint (a cell) through its string form.
     */
    private function implodeN(LirBuilder $b): void
    {
        $sep = $b->param();
        $a = $b->param();
        $sl = $b->ld($sep, MemoryAbi::STRING_LEN_OFFSET);
        $len = $b->call(self::LIVE_LEN, [$a]);
        $s = $b->f->newVreg();
        $b->mov($s, $b->call(Runtime::ALLOC, [$b->addi(self::shl($b, $len, 3), 16)]));
        $b->st($b->k(0), $s, MemoryAbi::STRING_LEN_OFFSET);
        $done = $b->block();
        $go = $b->block();
        $b->cbr('eq', $len, 0, true, $done, $go);
        $b->at($go);
        $fl = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $hint = self::andk($b, $fl, MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $p = $b->f->newVreg();
        $b->mov($p, $b->addi($a, self::H));
        $esz = $b->f->newVreg();
        $b->mov($esz, $b->k(8));
        $hs = $b->block();
        $loop = $b->block();
        $b->cbr('ne', self::hashed($b, $a), 0, true, $hs, $loop);
        $b->at($hs);
        $b->mov($esz, $b->k(self::ESZ));
        $b->addi($p, self::V_OFF, $p);
        $b->br($loop);
        $b->at($loop);
        $j = $b->k(0);
        $head = $b->block();
        $body = $b->block();
        $b->br($head);
        $b->at($head);
        $b->cbr('ge', $j, $len, false, $done, $body);
        $b->at($body);
        $put = $b->block();
        $sepb = $b->block();
        $b->cbr('eq', $j, 0, true, $put, $sepb);
        $b->at($sepb);
        $l0 = $this->strRoom($b, $s, $sl);
        $b->call('memcpy', [$b->op('add', $s, $l0), $sep, $sl], false);
        $b->st($b->op('add', $l0, $sl), $s, MemoryAbi::STRING_LEN_OFFSET);
        $b->at($put);
        $w = $b->ld($p, 0);
        $flt = $b->block();
        $nf = $b->block();
        $int = $b->block();
        $other = $b->block();
        $next = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, true, $flt, $nf);
        $b->at($flt);
        // (ftoa_buf may use 64 bytes of its buffer as scratch)
        $l1 = $this->strRoom($b, $s, $b->k(64));
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $d, [$w]));
        $n1 = $b->call(FloatRuntime::FTOA_BUF, [$d, $b->op('add', $s, $l1)]);
        $b->st($b->op('add', $l1, $n1), $s, MemoryAbi::STRING_LEN_OFFSET);
        $b->br($next);
        $b->at($nf);
        $i2 = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $int, $i2);
        $b->at($i2);
        $b->cbr('eq', $hint, 0, true, $int, $other);
        $b->at($int);
        $l2 = $this->strRoom($b, $s, $b->k(20));
        $n2 = $b->call(Runtime::INT_LEN, [$w]);
        $b->call(Runtime::PUT_INT, [$b->op('add', $s, $l2), $w, $n2], false);
        $b->st($b->op('add', $l2, $n2), $s, MemoryAbi::STRING_LEN_OFFSET);
        $b->br($next);
        $b->at($other);
        $str = $b->call(CellRuntime::STR, [$b->call(StdRuntime::ELEM_CELL, [$w, $fl])]);
        $ol = $b->ld($str, MemoryAbi::STRING_LEN_OFFSET);
        $l3 = $this->strRoom($b, $s, $ol);
        $b->call('memcpy', [$b->op('add', $s, $l3), $str, $ol], false);
        $b->st($b->op('add', $l3, $ol), $s, MemoryAbi::STRING_LEN_OFFSET);
        $b->call(Runtime::RELEASE, [$str], false);
        $b->at($next);
        $b->addi($j, 1, $j);
        $b->op('add', $p, $esz, $p);
        $b->br($head);
        $b->at($done);
        $fin = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $b->stb($b->k(0), $b->op('add', $s, $fin));
        StrHdr::mutated($b, $s);
        $b->ret($s);
    }

    /** Room for `$n` more bytes (and the NUL) in string `$s` (a mutable vreg `reserve` may move): its length before. */
    private function strRoom(LirBuilder $b, int $s, int $n): int
    {
        $len = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $grow = $b->block();
        $ok = $b->block();
        $b->cbr('gt', $b->addi($b->op('add', $len, $n), 1), $b->ld($s, MemoryAbi::STRING_CAP_OFFSET), false, $grow, $ok);
        $b->at($grow);
        $b->mov($s, $b->call(Runtime::RESERVE, [$s, $n]));
        $b->at($ok);
        return $len;
    }

    /** `implode(sep, a)` over string elements: sized once, then copied. */
    private function implode(LirBuilder $b): void
    {
        $sep = $b->param();
        $a = $b->param();
        $sl = $b->ld($sep, MemoryAbi::STRING_LEN_OFFSET);
        $tot = $b->k(0);
        $n = $b->k(0);
        $this->walk($b, $a, function (LirBuilder $b, int $w) use ($tot, $n): void {
            $b->op('add', $tot, $b->ld($w, MemoryAbi::STRING_LEN_OFFSET), $tot);
            $b->addi($n, 1, $n);
        });
        $seps = $b->k(0);
        $some = $b->block();
        $mk = $b->block();
        $b->cbr('eq', $n, 0, true, $mk, $some);
        $b->at($some);
        $b->mov($seps, $b->op('mul', $b->addi($n, -1), $sl));
        $b->at($mk);
        $d = $b->call(Runtime::ALLOC, [$b->op('add', $tot, $seps)]);
        $p = $b->f->newVreg();
        $b->mov($p, $d);
        $first = $b->k(1);
        $this->walk($b, $a, function (LirBuilder $b, int $w) use ($p, $first, $sep, $sl): void {
            $put = $b->block();
            $sp = $b->block();
            $b->cbr('ne', $first, 0, true, $put, $sp);
            $b->at($sp);
            $b->call('memcpy', [$p, $sep, $sl], false);
            $b->op('add', $p, $sl, $p);
            $b->at($put);
            $b->mov($first, $b->k(0));
            $wl = $b->ld($w, MemoryAbi::STRING_LEN_OFFSET);
            $b->call('memcpy', [$p, $w, $wl], false);
            $b->op('add', $p, $wl, $p);
        });
        $b->ret($d);
    }
}
