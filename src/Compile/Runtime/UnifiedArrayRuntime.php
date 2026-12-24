<?php

namespace Compile\Runtime;

use Codegen\Llvm\Block;
use Codegen\Llvm\FunctionDef;
use Codegen\Llvm\Module;
use Codegen\Llvm\SwitchCase;
use Codegen\Llvm\Type;
use Codegen\Llvm\Value;
use Compile\Debug;
use Compile\MemoryAbi;
use Compile\Mir\StrHdr;

/**
 * The unified PhpArray runtime (`docs/design/memory-abi.md` §4).
 *
 * Emits ONE array runtime that replaces the dual vec/assoc split: a
 * single 48-byte header (len/cap/next_int/rc/flags/buckets) with TWO
 * runtime modes — PACKED (contiguous i64 values, implicit int keys =
 * the vec fast path) and HASHED (24-byte entries + bucket index = the
 * assoc map). A buffer starts PACKED and is promoted to HASHED lazily
 * on the first string / sparse-int key. Because rc lives at
 * {@see MemoryAbi::ARRAY_RC_OFFSET} for EVERY array regardless of mode,
 * a value can never have its rc read at the wrong offset — the
 * structural kill for the vec/assoc layout heisenbug.
 *
 * The ONE array runtime (Stage 4: dual vec/assoc split deleted). Emits the
 * runtime only; codegen is not yet routed here (Stage 2). Depends only
 * on a {@see Module} + {@see RuntimeHost} + {@see MemoryAbi}. The caller
 * must declare `malloc` / `free` / `memset` / `memcpy` / `realloc` /
 * `strcmp` before {@see emitAll}.
 */
final class UnifiedArrayRuntime
{
    /**
     * HASHED arrays below this many entries use the linear scan (the
     * bucket index's alloc + build cost is not worth it for small maps).
     * At/above it, get/isset lazily build an open-addressed FNV index.
     */
    private const INDEX_THRESHOLD = 8;

    /** NaN-box carriers: header 0xFFF0.. | tag<<48 (NULL 3, PTR 4, ARRAY 7, OBJECT 8). */
    private const CELL_NULL = -3659174697238528;
    private const CELL_STR = -3377699720527872;
    private const CELL_ARR = -2533274790395904;
    private const CELL_OBJ = -2251799813685248;
    private const CELL_BOOL = -3940649673949184;

    public function __construct(
        private Module $module,
        private RuntimeHost $host,
    ) {
    }

    /**
     * Emit the Stage 1 core: tagged alloc + alloc + retain + release.
     * get/set/append (with lazy PACKED→HASHED promotion), foreach,
     * count, cow and the element-drop walkers land in later increments.
     */
    public function emitAll(): void
    {
        $this->emitAllocTagged();
        $this->emitAlloc();
        $this->emitAllocHashed();
        $this->emitRetainVariant('__mir_array_retain', 'repr');
        $this->emitRetainVariant('__mir_array_retain_buf', '');
        $this->emitRetainVariant('__mir_array_retain_obj', 'obj');
        $this->emitRetainVariant('__mir_array_retain_str', 'str');
        $this->emitRetainVariant('__mir_array_retain_cell', 'cell');
        $this->emitRetainVariant('__mir_array_retain_arr', 'arr');
        // …and one per KNOWN inner flavor, so a `vec[vec[string]]` says so
        // statically instead of hoping the inner buffer describes itself.
        // Three levels deep: unused definitions are dropped by PruneIr, so
        // the cost of a level nobody reaches is compile time, not IR.
        foreach (self::nestedFlavors() as $in) {
            $this->emitRetainVariant('__mir_array_retain_' . $in, $in);
        }
        // ADOPT = retain MINUS the rc bump: co-own the hashed keys and the
        // elements of a buffer this frame already owns outright. That is exactly
        // what a value COPY needs — `__mir_array_copy` hands back a FRESH rc=1
        // buffer whose keys and elements are still the SOURCE's, so a full retain
        // would leave it at rc 2 against one release and the buffer would never
        // be freed (one per `$stmts = $n->stmts;`, i.e. per call of every
        // predicate that reads an array property).
        $this->emitRetainVariant('__mir_array_adopt_obj', 'obj', false);
        $this->emitRetainVariant('__mir_array_adopt_str', 'str', false);
        $this->emitRetainVariant('__mir_array_adopt_cell', 'cell', false);
        $this->emitRetainVariant('__mir_array_adopt_arr', 'arr', false);
        foreach (self::nestedFlavors() as $in) {
            $this->emitRetainVariant('__mir_array_adopt_' . $in, $in, false);
        }
        $this->emitRetainVariant('__mir_array_adopt_buf', '', false);
        $this->emitRetainVariant('__mir_array_adopt', 'repr', false);
        $this->emitRelease();
        $this->emitIsHashed();
        $this->emitGetInt();
        $this->emitGetStr();
        if (Debug::$emptyArraySingleton) { $this->emitDeimmortal(); }
        $this->emitPromote();
        $this->emitSetInt();
        $this->emitSetStr();
        $this->emitAppend();
        $this->emitCowVariant('__mir_array_cow', 'repr');
        $this->emitCowVariant('__mir_array_cow_obj', 'obj');
        $this->emitCowVariant('__mir_array_cow_str', 'str');
        $this->emitCowVariant('__mir_array_cow_cell', 'cell');
        $this->emitCowVariant('__mir_array_clone_cell', 'cell', false, true);
        $this->emitCellOwnAlias();
        // A cow CONSUMES the caller's reference (it hands back the clone and
        // gives up the source), so a caller whose reference owns element refs
        // must give them back here too — otherwise `$s = $this->map; $s[$k] = v;`
        // strands one ref per element on the SOURCE buffer every iteration.
        $this->emitCowVariant('__mir_array_cow_ownel_obj', 'obj', true);
        $this->emitCowVariant('__mir_array_cow_ownel_str', 'str', true);
        $this->emitCowVariant('__mir_array_cow_ownel_cell', 'cell', true);
        $this->emitRefSlot();
        $this->emitRefSlotAppend();
        $this->emitRefSlotStr();
        $this->emitRefSlotCell();
        $this->emitRefBox();
        $this->emitRefBoxAppend();
        $this->emitDerefCell();
        $this->emitValueAt();
        // `+` and the param-entry copies, once per OWNER flavor: the result
        // adopts exactly the way its owner releases ({@see adoptSymbol}).
        foreach (self::ownerFlavors() as $of) {
            $sfx = $of === 'repr' ? '' : '_' . ($of === '' ? 'buf' : $of);
            if ($of !== 'repr') { $this->emitAdoptFor($of); }
            $this->emitArrayUnion('__mir_array_union' . $sfx, $of);
            $this->emitCopyDeep('__mir_array_copy_deep' . $sfx, $of);
        }
        $this->emitKeyAt();
        $this->emitKeyCellAt();
        $this->emitPtrGet();
        $this->emitPtrSet();
        $this->emitPtrSeek();
        $this->emitSpreadInto();
        $this->emitBagSetStr();
        $this->emitPop();
        $this->emitShift();
        $this->emitBoxByRepr();
        $this->emitElemDecode();
        $this->emitElemDecodeFast();
        $this->emitCellifyInplace();
        $this->emitElemEncode();
        $this->emitCellifiedCopy();
        $this->emitCellToBag();
        $this->emitCellToKind();
        $this->emitArrayConform();
        $this->emitArrayConformInner();
        $this->emitClaimCheck();
        $this->emitArrayIsList();
        $this->emitArrayPosPrefix();
        $this->emitListRange();
        $this->emitFastList();
        $this->emitFastCat();
        $this->emitListCat();
        $this->emitIntSeq();
        $this->emitSortWords();
        $this->emitSortAssoc();
        $this->emitArrayHasRefs();
        $this->emitArrayReindexInplace();
        $this->emitElemUntagKind();
        $this->emitElemEnumOrdinal();
        $this->emitElemKindIs();
        $this->emitElemEncodeRaw();
        $this->emitElemStampRaw();
        $this->emitCloStamp();
        $this->emitCloDrop();
        $this->emitTakeCell('__mir_array_pop_cell', '__mir_array_pop');
        $this->emitTakeCell('__mir_array_shift_cell', '__mir_array_shift');
        $this->emitShiftMv();
        $this->emitShiftMvCell();
        $this->emitUnshift();
        $this->emitUnshiftAll();
        $this->emitImplode();
        $this->emitImplodeInt();
        $this->emitInArrayStr();
        $this->emitInArrayStr('__mir_array_find_str', true);
        $this->emitInArrayWord();
        $this->emitInArrayWord('__mir_array_find_word', true);
        $this->emitImplodeFloat();
        $this->emitIssetInt();
        $this->emitIssetStr();
        $this->emitLookupInt();
        $this->emitLookupStr();
        $this->emitPosInt();
        $this->emitPosStr();
        $this->emitUnsetStr();
        $this->emitUnsetStrAt();
        $this->emitUnsetInt();
        $this->emitUnsetAt();
        $this->emitCopy();
        $this->emitCopyCells();
        $this->emitHashStr();
        $this->emitStrCanonInt();
        $this->emitCkeyBoxInt();
        $this->emitCkeyUnboxInt();
        $this->emitIndexDrop();
        $this->emitIndexBuild();
        $this->emitIndexFind();
        $this->emitIndexAdd();
        $this->emitIndexUnset();
        $this->emitIndexRemove();
        $this->emitCompact();
        $this->emitLiveLen();
    }

    /**
     * `__mir_array_index_unset(arr, j) -> void` — surgically remove entry j
     * from the bucket index BEFORE the entry array memmove-compacts it away,
     * keeping the index valid across unset/pop/shift instead of dropping and
     * O(n)-rebuilding it on the next lookup (the drop made an unset+lookup
     * interleave O(n²)). Three steps: locate the slot holding j+1 (probe from
     * the entry key's home; a bounded miss degrades to index_drop, defensive),
     * classic linear-probe BACKSHIFT deletion (a following slot moves back
     * into the gap iff its home lies outside the emptied cyclic range — every
     * probe chain stays unbroken), then one O(nbuckets) sweep decrementing
     * slot values > j+1 (the memmove shifts those entries down one index).
     * No-op when no index is built. MUST be called before the memmove — the
     * entry keys are still in place for home recomputation.
     */
    private function emitIndexUnset(): void
    {
        $fn = $this->module->func('__mir_array_index_unset', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $j = $fn->param(Type::i64(), 'j');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $hs = $fn->block('iu_hs');
        $hi = $fn->block('iu_hi');
        $linit = $fn->block('iu_linit');
        $loc = $fn->block('iu_loc');
        $lchk = $fn->block('iu_lchk');
        $lstep = $fn->block('iu_lstep');
        $bail = $fn->block('iu_bail');
        $bsInit = $fn->block('iu_bs_init');
        $bsStep = $fn->block('iu_bs_step');
        $bsHome = $fn->block('iu_bs_home');
        $bsCmp = $fn->block('iu_bs_cmp');
        $bsMove = $fn->block('iu_bs_move');
        $bsFin = $fn->block('iu_bs_fin');
        $swHead = $fn->block('iu_sw_head');
        $swBody = $fn->block('iu_sw_body');
        $swDec = $fn->block('iu_sw_dec');
        $swNext = $fn->block('iu_sw_next');
        $ret = $fn->block('iu_ret');

        $nb = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $e->brIf($e->icmp('eq', $nb, Value::int(Type::i64(), 0)), $ret, $go);

        $buckets = $go->load(Type::ptr(), $this->hdr($go, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $mask = $go->sub($nb, Value::int(Type::i64(), 1));
        $want = $go->add($j, Value::int(Type::i64(), 1));
        $hSlot = $go->alloca(Type::i64(), 'iu_h');
        $sSlot = $go->alloca(Type::i64(), 'iu_s');
        $tSlot = $go->alloca(Type::i64(), 'iu_t');
        $cSlot = $go->alloca(Type::i64(), 'iu_c');
        $h2Slot = $go->alloca(Type::i64(), 'iu_h2');
        $kind = $go->load(Type::i64(), $this->entryAddr($go, $arr, $j, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $go->brIf($go->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hs, $hi);
        $kp = $hs->load(Type::ptr(), $this->entryAddr($hs, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hs->store($hs->call('__mir_array_hash_str', Type::i64(), [$kp]), $hSlot);
        $hs->br($linit);
        $hi->store($this->intBucketHash($hi, $hi->load(Type::i64(), $this->entryAddr($hi, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET))), $hSlot);
        $hi->br($linit);
        $h0 = $linit->load(Type::i64(), $hSlot);
        $want64 = $this->packBucket($linit, $h0, $want);
        $linit->store($linit->and_($h0, $mask), $sSlot);
        $linit->store(Value::int(Type::i64(), 0), $cSlot);
        $linit->br($loc);

        // Locate the slot holding j+1 (bounded: a full lap without a hit means
        // the index is inconsistent — drop it and let the next lookup rebuild).
        $c = $loc->load(Type::i64(), $cSlot);
        $loc->brIf($loc->icmp('sge', $c, $nb), $bail, $lchk);
        $s = $lchk->load(Type::i64(), $sSlot);
        $bv = $lchk->load(Type::i64(), $lchk->gep(Type::i64(), $buckets, [$s]));
        $lchk->brIf($lchk->icmp('eq', $bv, $want64), $bsInit, $lstep);
        $sn = $lstep->load(Type::i64(), $sSlot);
        $lstep->store($lstep->and_($lstep->add($sn, Value::int(Type::i64(), 1)), $mask), $sSlot);
        $lstep->store($lstep->add($lstep->load(Type::i64(), $cSlot), Value::int(Type::i64(), 1)), $cSlot);
        $lstep->br($loc);
        $bail->call('__mir_array_index_drop', Type::void(), [$arr]);
        $bail->retVoid();

        // Backshift deletion from the located slot.
        $bsInit->store($bsInit->load(Type::i64(), $sSlot), $tSlot);
        $bsInit->br($bsStep);
        $t0 = $bsStep->load(Type::i64(), $tSlot);
        $t = $bsStep->and_($bsStep->add($t0, Value::int(Type::i64(), 1)), $mask);
        $bsStep->store($t, $tSlot);
        $bv2 = $bsStep->load(Type::i64(), $bsStep->gep(Type::i64(), $buckets, [$t]));
        $bsStep->brIf($bsStep->icmp('eq', $bv2, Value::int(Type::i64(), 0)), $bsFin, $bsHome);
        // The slot's home is its tag's low bits: no entry load, no re-hash.
        $bsHome->store($bsHome->lshr($bv2, Value::int(Type::i64(), 32)), $h2Slot);
        $bsHome->br($bsCmp);
        // Move back iff dist(home → t) >= dist(gap → t), i.e. the gap sits on
        // the probe path from this slot's home.
        $home = $bsCmp->and_($bsCmp->load(Type::i64(), $h2Slot), $mask);
        $tc = $bsCmp->load(Type::i64(), $tSlot);
        $sc = $bsCmp->load(Type::i64(), $sSlot);
        $dmk = $bsCmp->and_($bsCmp->sub($tc, $home), $mask);
        $dms = $bsCmp->and_($bsCmp->sub($tc, $sc), $mask);
        $bsCmp->brIf($bsCmp->icmp('uge', $dmk, $dms), $bsMove, $bsStep);
        $sm = $bsMove->load(Type::i64(), $sSlot);
        $bsMove->store($bv2, $bsMove->gep(Type::i64(), $buckets, [$sm]));
        $bsMove->store($bsMove->load(Type::i64(), $tSlot), $sSlot);
        $bsMove->br($bsStep);
        $sf = $bsFin->load(Type::i64(), $sSlot);
        $bsFin->store(Value::int(Type::i64(), 0), $bsFin->gep(Type::i64(), $buckets, [$sf]));
        $bsFin->store(Value::int(Type::i64(), 0), $cSlot);
        $bsFin->br($swHead);

        // Sweep: entries above j slide down one after the memmove.
        $c2 = $swHead->load(Type::i64(), $cSlot);
        $swHead->brIf($swHead->icmp('sge', $c2, $nb), $ret, $swBody);
        $bv3 = $swBody->load(Type::i64(), $swBody->gep(Type::i64(), $buckets, [$c2]));
        $bv3i = $swBody->and_($bv3, Value::int(Type::i64(), 4294967295));
        $swBody->brIf($swBody->icmp('sgt', $bv3i, $want), $swDec, $swNext);
        $swDec->store($swDec->sub($bv3, Value::int(Type::i64(), 1)), $swDec->gep(Type::i64(), $buckets, [$c2]));
        $swDec->br($swNext);
        $swNext->store($swNext->add($swNext->load(Type::i64(), $cSlot), Value::int(Type::i64(), 1)), $cSlot);
        $swNext->br($swHead);
        $ret->retVoid();
    }

    /**
     * Bucket word: `(h32 << 32) | (entry_index + 1)`, 0 = empty. h32 is the low
     * 32 bits of the key's hash, so the slot's HOME is `h32 & mask` (the index
     * has < 2^32 slots: nbuckets is a power of two >= 2*len, and an array of
     * 2^31 entries is past the 24-byte-entry address-space limits anyway) and a
     * backshift needs neither the entry nor a re-hash. A probe compares the tag
     * before it loads the entry. EVERY bucket site goes through this layout.
     */
    private function packBucket(Block $b, Value $hash, Value $idxPlus1): Value
    {
        $tag = $b->and_($hash, Value::int(Type::i64(), 4294967295));
        return $b->or_($b->shl($tag, Value::int(Type::i64(), 32)), $idxPlus1);
    }

    /**
     * Bucket home for an INT key. The key ITSELF is a terrible open-addressing
     * hash: sequential keys (`$v[0..n]`, the shape every list has) land in one
     * contiguous run, and backshift deletion has to walk to the END of that run
     * — so `unset($v[$k])` measured exactly O(n), 0.40 s at 2k live entries and
     * 7.92 s at 40k over 200k operations, while the SAME churn over STRING keys
     * stayed flat at 0.03 s because FNV spreads them. php is O(1) (it chains
     * instead of probing, so the identity hash costs it nothing).
     *
     * Fold `k >> 12` into the key (identity for keys below 4096, so a sequential
     * list scatters exactly as the plain multiply did), then multiply by the
     * 64-bit golden ratio, wrapping. An ODD multiplier is a bijection modulo any
     * power of two, but the product's low n bits depend only on the key's low n
     * bits, so a stride of 2^n (`$i * 4096`) piled every key into one probe run
     * (1.1 us per lookup at 4096 keys); the pre-fold brings the high bits down.
     *
     * The cost is small and measured: 100k random sparse ids build+read about 10%
     * slower than the plain multiply, strides 1/7/64/1024/4096 stay at
     * 2.7/3.6/2.6/2.6/2.6 ns per lookup. A dense list (`$v[] =`, PACKED, no
     * index) and every string-keyed shape are untouched.
     *
     * EVERY site that computes an int home must agree — index build, add, find,
     * unset and both backshift loops — or a key is inserted at one slot and
     * hunted at another, which is a silent miss, not a crash.
     */
    private function intBucketHash(Block $b, Value $k): Value
    {
        $f = $b->xor_($k, $b->lshr($k, Value::int(Type::i64(), 12)));
        return $b->mulWrap($f, Value::int(Type::i64(), -7046029254386353131));   // 0x9E3779B97F4A7C15
    }

    /**
     * `__mir_array_index_remove(arr, j) -> void` — remove entry `j` from the
     * bucket index by classic linear-probe BACKSHIFT deletion, WITHOUT the
     * O(nbuckets) sweep {@see emitIndexUnset} does. Correct precisely because a
     * TOMBSTONE unset does NOT memmove the entry array, so no OTHER entry's
     * index changes — only j's slot must go. This is what makes a tombstone
     * unset O(1) (vs the compaction path's O(n) memmove + O(nbuckets) sweep).
     * No index built (nbuckets==0) → no-op.
     */
    private function emitIndexRemove(): void
    {
        $fn = $this->module->func('__mir_array_index_remove', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $j = $fn->param(Type::i64(), 'j');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $hs = $fn->block('ir_hs');
        $hi = $fn->block('ir_hi');
        $linit = $fn->block('ir_linit');
        $loc = $fn->block('ir_loc');
        $lchk = $fn->block('ir_lchk');
        $lstep = $fn->block('ir_lstep');
        $bail = $fn->block('ir_bail');
        $bsInit = $fn->block('ir_bs_init');
        $bsStep = $fn->block('ir_bs_step');
        $bsHome = $fn->block('ir_bs_home');
        $bsCmp = $fn->block('ir_bs_cmp');
        $bsMove = $fn->block('ir_bs_move');
        $bsFin = $fn->block('ir_bs_fin');
        $ret = $fn->block('ir_ret');

        $nb = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $e->brIf($e->icmp('eq', $nb, Value::int(Type::i64(), 0)), $ret, $go);

        $buckets = $go->load(Type::ptr(), $this->hdr($go, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $mask = $go->sub($nb, Value::int(Type::i64(), 1));
        $want = $go->add($j, Value::int(Type::i64(), 1));
        $hSlot = $go->alloca(Type::i64(), 'ir_h');
        $sSlot = $go->alloca(Type::i64(), 'ir_s');
        $tSlot = $go->alloca(Type::i64(), 'ir_t');
        $cSlot = $go->alloca(Type::i64(), 'ir_c');
        $h2Slot = $go->alloca(Type::i64(), 'ir_h2');
        $kind = $go->load(Type::i64(), $this->entryAddr($go, $arr, $j, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $go->brIf($go->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hs, $hi);
        $kp = $hs->load(Type::ptr(), $this->entryAddr($hs, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hs->store($hs->call('__mir_array_hash_str', Type::i64(), [$kp]), $hSlot);
        $hs->br($linit);
        $hi->store($this->intBucketHash($hi, $hi->load(Type::i64(), $this->entryAddr($hi, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET))), $hSlot);
        $hi->br($linit);
        $h0 = $linit->load(Type::i64(), $hSlot);
        $want64 = $this->packBucket($linit, $h0, $want);
        $linit->store($linit->and_($h0, $mask), $sSlot);
        $linit->store(Value::int(Type::i64(), 0), $cSlot);
        $linit->br($loc);

        $c = $loc->load(Type::i64(), $cSlot);
        $loc->brIf($loc->icmp('sge', $c, $nb), $bail, $lchk);
        $s = $lchk->load(Type::i64(), $sSlot);
        $bv = $lchk->load(Type::i64(), $lchk->gep(Type::i64(), $buckets, [$s]));
        $lchk->brIf($lchk->icmp('eq', $bv, $want64), $bsInit, $lstep);
        $sn = $lstep->load(Type::i64(), $sSlot);
        $lstep->store($lstep->and_($lstep->add($sn, Value::int(Type::i64(), 1)), $mask), $sSlot);
        $lstep->store($lstep->add($lstep->load(Type::i64(), $cSlot), Value::int(Type::i64(), 1)), $cSlot);
        $lstep->br($loc);
        $bail->call('__mir_array_index_drop', Type::void(), [$arr]);
        $bail->retVoid();

        $bsInit->store($bsInit->load(Type::i64(), $sSlot), $tSlot);
        $bsInit->br($bsStep);
        $t0 = $bsStep->load(Type::i64(), $tSlot);
        $t = $bsStep->and_($bsStep->add($t0, Value::int(Type::i64(), 1)), $mask);
        $bsStep->store($t, $tSlot);
        $bv2 = $bsStep->load(Type::i64(), $bsStep->gep(Type::i64(), $buckets, [$t]));
        $bsStep->brIf($bsStep->icmp('eq', $bv2, Value::int(Type::i64(), 0)), $bsFin, $bsHome);
        // The slot's home is its tag's low bits: no entry load, no re-hash.
        $bsHome->store($bsHome->lshr($bv2, Value::int(Type::i64(), 32)), $h2Slot);
        $bsHome->br($bsCmp);
        $home = $bsCmp->and_($bsCmp->load(Type::i64(), $h2Slot), $mask);
        $tc = $bsCmp->load(Type::i64(), $tSlot);
        $sc = $bsCmp->load(Type::i64(), $sSlot);
        $dmk = $bsCmp->and_($bsCmp->sub($tc, $home), $mask);
        $dms = $bsCmp->and_($bsCmp->sub($tc, $sc), $mask);
        $bsCmp->brIf($bsCmp->icmp('uge', $dmk, $dms), $bsMove, $bsStep);
        $sm = $bsMove->load(Type::i64(), $sSlot);
        $bsMove->store($bv2, $bsMove->gep(Type::i64(), $buckets, [$sm]));
        $bsMove->store($bsMove->load(Type::i64(), $tSlot), $sSlot);
        $bsMove->br($bsStep);
        $sf = $bsFin->load(Type::i64(), $sSlot);
        $bsFin->store(Value::int(Type::i64(), 0), $bsFin->gep(Type::i64(), $buckets, [$sf]));
        $bsFin->br($ret);
        $ret->retVoid();
    }

    /**
     * `__mir_array_compact(arr) -> void` — remove TOMBSTONE (KIND_DELETED)
     * entries: copy each live entry down over the holes (order preserved), set
     * len = live count, clear the tombstone counter in the flags word, and drop
     * the bucket index (entry indices changed → rebuilt lazily on next lookup).
     * The dead entries' key/value bytes are overwritten without an rc drop —
     * the SAME Stage-3 leak the old memmove-unset already had (never worse). A
     * clean array (tombstone count 0) is left untouched by {@see emitLiveLen}.
     */
    private function emitCompact(): void
    {
        $this->module->declare('memcpy', Type::ptr(), [Type::ptr(), Type::ptr(), Type::i64()]);
        $fn = $this->module->func('__mir_array_compact', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $head = $fn->block('c_head');
        $body = $fn->block('c_body');
        $live = $fn->block('c_live');
        $copy = $fn->block('c_copy');
        $adv = $fn->block('c_adv');
        $next = $fn->block('c_next');
        $done = $fn->block('c_done');
        $rz = $fn->block('c_rz');
        // Allocas live in ENTRY so they dominate the $done block (which the
        // null-check edge reaches without passing through $head).
        $rSlot = $e->alloca(Type::i64(), 'cr');   // read cursor
        $wSlot = $e->alloca(Type::i64(), 'cw');   // write cursor
        $pSlot = $e->alloca(Type::i64(), 'cp');   // the internal pointer, renumbered
        $e->brIf($e->icmp('eq', $arr, Value::null()), $rz, $head);
        $rz->retVoid();
        $len = $head->load(Type::i64(), $arr);
        $head->store(Value::int(Type::i64(), 0), $rSlot);
        $head->store(Value::int(Type::i64(), 0), $wSlot);
        // php's internal pointer is a PHYSICAL entry index, so it moves with
        // its entry — onto the next live one when its own entry is a hole (php
        // advances it at the delete). Resetting it made `end($a); prev($a);
        // unset($a[$k]); current($a)` answer the FIRST element.
        $oldPos = $head->call('__mir_array_ptr_get', Type::i64(), [$arr]);
        $head->store(Value::int(Type::i64(), -1), $pSlot);
        $head->br($body);
        $r = $body->load(Type::i64(), $rSlot);
        $body->brIf($body->icmp('sge', $r, $len), $done, $live);
        $atPos = $live->and_(
            $live->icmp('eq', $r, $oldPos),
            $live->icmp('eq', $live->load(Type::i64(), $pSlot), Value::int(Type::i64(), -1)),
        );
        $live->store($live->select($atPos, $live->load(Type::i64(), $wSlot), $live->load(Type::i64(), $pSlot)), $pSlot);
        $kind = $live->load(Type::i64(), $this->entryAddr($live, $arr, $r, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $live->brIf($live->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $next, $copy);
        // Live entry: move it to the write cursor if they differ (memcpy the
        // whole 24-byte entry). Then advance the write cursor.
        $w = $copy->load(Type::i64(), $wSlot);
        $copy->brIf($copy->icmp('eq', $w, $r), $adv, $this->compactMove($fn, $copy, $arr, $w, $r, $adv));
        $adv->store($adv->add($adv->load(Type::i64(), $wSlot), Value::int(Type::i64(), 1)), $wSlot);
        $adv->br($next);
        $next->store($next->add($next->load(Type::i64(), $rSlot), Value::int(Type::i64(), 1)), $rSlot);
        $next->br($body);
        $wf = $done->load(Type::i64(), $wSlot);
        $done->store($wf, $arr);
        // Clear the tombstone counter (flags bits 8+), keep the low byte
        // (HASHED flag). Then drop the now-stale index.
        $flags = $done->load(Type::i64(), $this->hdr($done, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $done->store($done->and_($flags, Value::int(Type::i64(), 255)), $this->hdr($done, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        // A pointer at or past the old end parks at the new one.
        $np = $done->load(Type::i64(), $pSlot);
        $np = $done->select($done->icmp('eq', $np, Value::int(Type::i64(), -1)), $wf, $np);
        $done->call('__mir_array_ptr_set', Type::void(), [$arr, $np]);
        $done->call('__mir_array_index_drop', Type::void(), [$arr]);
        $done->retVoid();
    }

    /** Helper block for {@see emitCompact}: memcpy entry `r` → `w`, then br to $adv. */
    private function compactMove(FunctionDef $fn, Block $from, Value $arr, Value $w, Value $r, Block $adv): Block
    {
        $mv = $fn->block($this->host->rtFreshLabel('c_move'));
        $dst = $this->entryAddr($mv, $arr, $w, 0);
        $src = $this->entryAddr($mv, $arr, $r, 0);
        $mv->call('memcpy', Type::ptr(), [$dst, $src, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)]);
        $mv->br($adv);
        return $mv;
    }

    /**
     * `__mir_array_live_len(arr) -> i64` — the physical entry count with holes
     * removed: if the array carries tombstones (flags bits 8+ nonzero) it is
     * COMPACTED first, then len is returned (now == live count). A clean array
     * (the overwhelming common case — no unset ever ran) returns len@0 directly
     * with only a flags load + branch. Every full ITERATION (foreach, json
     * walk, implode, spread, var_dump, array_keys/values, …) reads its bound
     * through here so it never visits a tombstone.
     */
    private function emitLiveLen(): void
    {
        // Array consumers often receive erased values as a pointer-typed slot.
        // The slot may actually contain a NaN-boxed cell, so classify the word
        // before the raw implementation reads arr-8. A boxed ARRAY cell is
        // unboxed and delegated; every other boxed tag is the PHP empty case.
        $this->emitLiveLenRaw();
        $fn = $this->module->func('__mir_array_live_len', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('cellchk');
        $tagged = $fn->block('celltag');
        $array = $fn->block('cellarray');
        $z = $fn->block('z');
        $raw = $fn->block('raw');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $ai = $chk->ptrtoint($arr, Type::i64());
        $isTagged = $chk->icmp('ugt', $ai, Value::int(Type::i64(), -4503599627370496));
        $chk->brIf($isTagged, $tagged, $raw);
        $nib = $tagged->and_($tagged->lshr($ai, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $tagged->brIf($tagged->icmp('eq', $nib, Value::int(Type::i64(), 7)), $array, $z);
        $payload = $array->and_($ai, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK));
        $ap = $array->inttoptr($payload, Type::ptr());
        $array->ret($array->call('__mir_array_live_len_raw', Type::i64(), [$ap]));
        $raw->ret($raw->call('__mir_array_live_len_raw', Type::i64(), [$arr]));
        $z->ret(Value::int(Type::i64(), 0));
    }

    private function emitLiveLenRaw(): void
    {
        $fn = $this->module->func('__mir_array_live_len_raw', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $comp = $fn->block('comp');
        $ret = $fn->block('ret');
        $z = $fn->block('z');
        // A non-array base reaching here is an ERASED value — a `mixed`/cell, an
        // undefined array-key read, or the empty-array zero word — that isn't an
        // array at runtime. php iterates/counts such a value as empty (foreach
        // warns and skips). Guard the header magic (0x7E66 high16 of RC_TAG):
        // anything else returns len 0 BEFORE the header is read, so a non-array
        // never reaches compact/index_drop (previously a wild bucket ptr was
        // free()d — an invalid free that glibc aborts on; macOS tolerated it).
        // Once per call (foreach/count/compare), not per iteration.
        $tagchk = $fn->block('ll_tagchk');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $tagchk);
        $z->ret(Value::int(Type::i64(), 0));
        $llTag = $tagchk->load(Type::i64(), $this->hdr($tagchk, $arr, MemoryAbi::RC_TAG_OFFSET));
        $llHi = $tagchk->lshr($llTag, Value::int(Type::i64(), 48));
        $tagchk->brIf($tagchk->icmp('ne', $llHi, Value::int(Type::i64(), 0x7E66)), $z, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        // MASKED: the internal pointer lives above the tombstone field, and an
        // unmasked read would see a moved pointer as tombstones and COMPACT the
        // array on every foreach/count.
        $tombRaw = $chk->lshr($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_TOMB_SHIFT));
        $tomb = $chk->and_($tombRaw, Value::int(Type::i64(), MemoryAbi::ARRAY_TOMB_VALUE_MASK));
        $chk->brIf($chk->icmp('eq', $tomb, Value::int(Type::i64(), 0)), $ret, $comp);
        $comp->call('__mir_array_compact', Type::void(), [$arr]);
        $comp->br($ret);
        $ret->ret($ret->load(Type::i64(), $arr));
    }

    /**
     * `__mir_array_hash_str(ptr key) -> i64` — FNV-1a 64-bit over the key's
     * `len@-16` bytes (binary-safe: an embedded NUL is hashed, not a
     * terminator), with __mir_strlen's libc fallback for a raw key. Agrees
     * with the __mir_str_eq key comparison (both len-based). NULL → 0. Raw
     * LLVM: FNV needs a WRAPPING `mul`, but the structured builder forces
     * `mul nsw` (overflow UB).
     */
    /**
     * `__mir_str_canon_int(key, out) -> i64`. 1 (and *out = the value) when the
     * key is a string php would normalise to an INT array key, else 0.
     *
     * php's rule, exactly: an optional '-', then either a lone "0" (never
     * "-0") or a digit run with no leading zero, and the whole thing must fit
     * in an int64. "01", "1.0", " 1", "+1", "1e2" and an out-of-range run all
     * stay string keys. The common case (a key whose first byte is not a digit
     * or '-') bails after one load.
     */
    private function emitStrCanonInt(): void
    {
        $ro = (string)MemoryAbi::STRING_RC_OFFSET;
        $lo = (string)MemoryAbi::STRING_LEN_OFFSET;
        $co = (string)MemoryAbi::STRING_CAP_OFFSET;
        $fn = $this->module->func('__mir_str_canon_int', Type::i64());
        $key = $fn->param(Type::ptr(), 'key');
        $out = $fn->param(Type::ptr(), 'out');
        $k = $key->operand;
        $o = $out->operand;

        $e = $fn->block('entry');
        $e->raw('  %isn = icmp eq ptr ' . $k . ', null');
        $e->raw('  br i1 %isn, label %z, label %hdrchk');
        // Same header heuristic __mir_array_hash_str uses: a RAW headerless key
        // must not have -16 read off it.
        $hc = $fn->block('hdrchk');
        $hc->raw('  %rcp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $ro);
        $hc->raw('  %rc = load i64, ptr %rcp');
        $hc->raw('  %lp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $lo);
        $hc->raw('  %hlen = load i64, ptr %lp');
        $hc->raw('  %cp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $co);
        $hc->raw('  %cap = load i64, ptr %cp');
        $hc->raw('  %rlo = icmp slt i64 %rc, -1');
        $hc->raw('  %rhi = icmp sgt i64 %rc, 268435456');
        $hc->raw('  %llo = icmp slt i64 %hlen, 0');
        $hc->raw('  %lhi = icmp sgt i64 %hlen, %cap');
        $hc->raw('  %b1 = or i1 %rlo, %rhi');
        $hc->raw('  %b2 = or i1 %llo, %lhi');
        $hc->raw('  %bad = or i1 %b1, %b2');
        $hc->raw('  br i1 %bad, label %rawlen, label %hdrlen');
        $hl = $fn->block('hdrlen');
        $hl->raw('  br label %len');
        $rl = $fn->block('rawlen');
        $rl->raw('  %rawn = call i64 @strlen(ptr ' . $k . ')');
        $rl->raw('  br label %len');
        $len = $fn->block('len');
        $len->raw('  %n = phi i64 [ %hlen, %hdrlen ], [ %rawn, %rawlen ]');
        $len->raw('  %isempty = icmp sle i64 %n, 0');
        $len->raw('  br i1 %isempty, label %z, label %start');
        // Optional leading '-'; "-" alone is not a key.
        $st = $fn->block('start');
        $st->raw('  %c0 = load i8, ptr ' . $k);
        $st->raw('  %isneg = icmp eq i8 %c0, 45');
        $st->raw('  %i0 = select i1 %isneg, i64 1, i64 0');
        $st->raw('  %nodig = icmp sge i64 %i0, %n');
        $st->raw('  br i1 %nodig, label %z, label %firstdig');
        $fd = $fn->block('firstdig');
        $fd->raw('  %fp = getelementptr inbounds i8, ptr ' . $k . ', i64 %i0');
        $fd->raw('  %f = load i8, ptr %fp');
        $fd->raw('  %iszero = icmp eq i8 %f, 48');
        $fd->raw('  br i1 %iszero, label %zerocase, label %digits');
        // A leading zero is canonical only as the whole key "0" (not "-0").
        $zc = $fn->block('zerocase');
        $zc->raw('  %isone = icmp eq i64 %n, 1');
        $zc->raw('  %notneg = xor i1 %isneg, true');
        $zc->raw('  %ok0 = and i1 %isone, %notneg');
        $zc->raw('  br i1 %ok0, label %retzero, label %z');
        $rz = $fn->block('retzero');
        $rz->raw('  store i64 0, ptr ' . $o);
        $rz->raw('  ret i64 1');
        $dg = $fn->block('digits');
        $dg->raw('  %flo = icmp ult i8 %f, 49');
        $dg->raw('  %fhi = icmp ugt i8 %f, 57');
        $dg->raw('  %fbad = or i1 %flo, %fhi');
        $dg->raw('  br i1 %fbad, label %z, label %loopinit');
        $li = $fn->block('loopinit');
        $li->raw('  %acc.addr = alloca i64');
        $li->raw('  store i64 0, ptr %acc.addr');
        $li->raw('  %i.addr = alloca i64');
        $li->raw('  store i64 %i0, ptr %i.addr');
        $li->raw('  br label %loop');
        $lp = $fn->block('loop');
        $lp->raw('  %i = load i64, ptr %i.addr');
        $lp->raw('  %atend = icmp sge i64 %i, %n');
        $lp->raw('  br i1 %atend, label %fin, label %body');
        $bd = $fn->block('body');
        $bd->raw('  %bp = getelementptr inbounds i8, ptr ' . $k . ', i64 %i');
        $bd->raw('  %b = load i8, ptr %bp');
        $bd->raw('  %blo = icmp ult i8 %b, 48');
        $bd->raw('  %bhi = icmp ugt i8 %b, 57');
        $bd->raw('  %bbad = or i1 %blo, %bhi');
        $bd->raw('  br i1 %bbad, label %z, label %accum');
        // Overflow gate: 922337203685477580 is (2^63-1)/10; the last digit may
        // reach 8 only when negative, which lands exactly on PHP_INT_MIN.
        $ac = $fn->block('accum');
        $ac->raw('  %d8 = sub i8 %b, 48');
        $ac->raw('  %d = zext i8 %d8 to i64');
        $ac->raw('  %a = load i64, ptr %acc.addr');
        $ac->raw('  %ovf = icmp ugt i64 %a, 922337203685477580');
        $ac->raw('  br i1 %ovf, label %z, label %ovfchk');
        $oc = $fn->block('ovfchk');
        $oc->raw('  %ateq = icmp eq i64 %a, 922337203685477580');
        $oc->raw('  %lim = select i1 %isneg, i64 8, i64 7');
        $oc->raw('  %dhi = icmp ugt i64 %d, %lim');
        $oc->raw('  %bad2 = and i1 %ateq, %dhi');
        $oc->raw('  br i1 %bad2, label %z, label %step');
        $sp = $fn->block('step');
        $sp->raw('  %a10 = mul i64 %a, 10');
        $sp->raw('  %an = add i64 %a10, %d');
        $sp->raw('  store i64 %an, ptr %acc.addr');
        $sp->raw('  %inext = add i64 %i, 1');
        $sp->raw('  store i64 %inext, ptr %i.addr');
        $sp->raw('  br label %loop');
        // Negating the unsigned accumulator is what makes PHP_INT_MIN work.
        $fin = $fn->block('fin');
        $fin->raw('  %af = load i64, ptr %acc.addr');
        $fin->raw('  %negv = sub i64 0, %af');
        $fin->raw('  %vf = select i1 %isneg, i64 %negv, i64 %af');
        $fin->raw('  store i64 %vf, ptr ' . $o);
        $fin->raw('  ret i64 1');
        $z = $fn->block('z');
        $z->raw('  ret i64 0');
    }

    private function emitHashStr(): void
    {
        // FNV-1a over the content, with a per-string hash CACHE at
        // {@see MemoryAbi::STRING_HASH_OFFSET} (php's zend_string cache): a
        // repeated map key is hashed once. The cache is gated by a header
        // sanity check (the same rc/len/cap heuristic __mir_strlen uses) — a
        // RAW headerless key skips it (reading hash@-32 would be OOB) and hashes
        // uncached via libc strlen. The cache is WRITTEN only for a heap string
        // (rc > 0); an immortal literal (.rodata, rc=-1) is read-only so it
        // relies on its compile-time-baked hash, and an arena string (rc=-1)
        // recomputes (rare as a key). String literals never hash at runtime.
        $ro  = (string)MemoryAbi::STRING_RC_OFFSET;   // -8
        $lo  = (string)MemoryAbi::STRING_LEN_OFFSET;  // -16
        $co  = (string)MemoryAbi::STRING_CAP_OFFSET;  // -24
        $fn = $this->module->func('__mir_array_hash_str', Type::i64());
        $key = $fn->param(Type::ptr(), 'key');
        $k = $key->operand;
        $e = $fn->block('entry');
        $e->raw('  %isn = icmp eq ptr ' . $k . ', null');
        $e->raw('  br i1 %isn, label %znull, label %hdrchk');
        $zn = $fn->block('znull');
        $zn->raw('  ret i64 0');
        // Header sanity: is this a real headered string (safe to touch -32)?
        $hc = $fn->block('hdrchk');
        $hc->raw('  %rcp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $ro);
        $hc->raw('  %rc = load i64, ptr %rcp');
        $hc->raw('  %lp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $lo);
        $hc->raw('  %hlen = load i64, ptr %lp');
        $hc->raw('  %cp = getelementptr inbounds i8, ptr ' . $k . ', i64 ' . $co);
        $hc->raw('  %cap = load i64, ptr %cp');
        $hc->raw('  %rlo = icmp slt i64 %rc, -1');
        $hc->raw('  %rhi = icmp sgt i64 %rc, 268435456');
        $hc->raw('  %llo = icmp slt i64 %hlen, 0');
        $hc->raw('  %lhi = icmp sgt i64 %hlen, %cap');
        $hc->raw('  %b1 = or i1 %rlo, %rhi');
        $hc->raw('  %b2 = or i1 %llo, %lhi');
        $hc->raw('  %bad = or i1 %b1, %b2');
        $hc->raw('  br i1 %bad, label %raw, label %hdr');
        // Headered: check the cache, else fall to FNV with len from the header.
        $hdr = $fn->block('hdr');
        $hdr->raw(\rtrim(StrHdr::hash($k, '%hp', '%cached')));
        $hdr->raw('  %hit = icmp ne i64 %cached, 0');
        $hdr->raw('  br i1 %hit, label %rethit, label %fnvh');
        $rh = $fn->block('rethit');
        $rh->raw('  ret i64 %cached');
        // Raw (headerless): libc strlen, hash uncached.
        $raw = $fn->block('raw');
        $raw->raw('  %rawlen = call i64 @strlen(ptr ' . $k . ')');
        $raw->raw('  %rawh = call i64 @__mir_array_hash_miss(ptr ' . $k . ', i64 %rawlen, i64 -1)');
        $raw->raw('  ret i64 %rawh');
        $fh = $fn->block('fnvh');
        $fh->raw('  %newh = call i64 @__mir_array_hash_miss(ptr ' . $k . ', i64 %hlen, i64 %rc)');
        $fh->raw('  ret i64 %newh');
        $this->emitHashMiss();
    }

    /**
     * `__mir_array_hash_miss(key, len, rc) -> i64` — compute the hash of the `len` bytes at `key`, and cache it when `rc` > 0
     * (a heap string's header). Out of line, so the hit path of `__mir_array_hash_str` inlines into every lookup.
     */
    private function emitHashMiss(): void
    {
        $fn = $this->module->func('__mir_array_hash_miss', Type::i64());
        $fn->attrs = 'noinline';
        $k = $fn->param(Type::ptr(), 'key')->operand;
        $fn->param(Type::i64(), 'len');
        $fn->param(Type::i64(), 'rc');
        // The shared hash over %len bytes — {@see EmitLlvm::fnvHash64} is its
        // compile-time twin and must agree bit for bit: FNV-1a over little-endian
        // 8-byte words, the tail bytes one by one, then fmix64.
        $start = $fn->block('entry');
        $start->raw('  %h.addr = alloca i64');
        $start->raw('  store i64 -3750763034362895579, ptr %h.addr'); // FNV offset basis
        $start->raw('  %i.addr = alloca i64');
        $start->raw('  store i64 0, ptr %i.addr');
        $start->raw('  br label %wloop');
        $wl = $fn->block('wloop');
        $wl->raw('  %wi = load i64, ptr %i.addr');
        $wl->raw('  %wi8 = add i64 %wi, 8');
        $wl->raw('  %wfits = icmp sle i64 %wi8, %len');
        $wl->raw('  br i1 %wfits, label %wbody, label %loop');
        $wb = $fn->block('wbody');
        $wb->raw('  %wptr = getelementptr inbounds i8, ptr ' . $k . ', i64 %wi');
        $wb->raw('  %w = load i64, ptr %wptr, align 1');
        $wb->raw('  %wh = load i64, ptr %h.addr');
        $wb->raw('  %whx = xor i64 %wh, %w');
        $wb->raw('  %whm = mul i64 %whx, 1099511628211');
        $wb->raw('  store i64 %whm, ptr %h.addr');
        $wb->raw('  store i64 %wi8, ptr %i.addr');
        $wb->raw('  br label %wloop');
        $loop = $fn->block('loop');
        $loop->raw('  %i = load i64, ptr %i.addr');
        $loop->raw('  %atend = icmp sge i64 %i, %len');
        $loop->raw('  br i1 %atend, label %done, label %body');
        $body = $fn->block('body');
        $body->raw('  %bptr = getelementptr inbounds i8, ptr ' . $k . ', i64 %i');
        $body->raw('  %b = load i8, ptr %bptr');
        $body->raw('  %bz = zext i8 %b to i64');
        $body->raw('  %h = load i64, ptr %h.addr');
        $body->raw('  %hx = xor i64 %h, %bz');
        $body->raw('  %hm = mul i64 %hx, 1099511628211'); // FNV prime, wrapping
        $body->raw('  store i64 %hm, ptr %h.addr');
        $body->raw('  %inext = add i64 %i, 1');
        $body->raw('  store i64 %inext, ptr %i.addr');
        $body->raw('  br label %loop');
        // Cache the result only for a headered HEAP string (rc > 0): never a
        // .rodata literal or arena string (both rc=-1, read-only / abandoned).
        $done = $fn->block('done');
        $done->raw('  %hr = load i64, ptr %h.addr');
        $done->raw('  %f1s = lshr i64 %hr, 33');
        $done->raw('  %f1 = xor i64 %hr, %f1s');
        $done->raw('  %f2 = mul i64 %f1, -49064778989728563');
        $done->raw('  %f2s = lshr i64 %f2, 33');
        $done->raw('  %f3 = xor i64 %f2, %f2s');
        $done->raw('  %f4 = mul i64 %f3, -4265267296055464877');
        $done->raw('  %f4s = lshr i64 %f4, 33');
        $done->raw('  %f5 = xor i64 %f4, %f4s');
        $done->raw(\rtrim(StrHdr::masked('%f5', '%hf')));
        $done->raw('  %docache = icmp sgt i64 %rc, 0');
        $done->raw('  br i1 %docache, label %store, label %retf');
        $st = $fn->block('store');
        $st->raw(\rtrim(StrHdr::setHash($k, '%hf', '%hp2')));
        $st->raw('  br label %retf');
        $rf = $fn->block('retf');
        $rf->raw('  ret i64 %hf');
    }

    /**
     * `__mir_array_index_drop(arr) -> void` — invalidate the bucket index
     * (free the side-array, zero nbuckets / buckets ptr). Called whenever
     * the entry set may change shape (a set that appends, an unset). The
     * index is rebuilt lazily on the next large-map lookup.
     */
    /**
     * `__mir_array_name_keys(arr) -> ptr` — `arr` (owned, consumed) with every int key a string key: php's
     * property names, which a plain object's `foreach` hands out as strings while its `(array)` view keeps
     * them ints (#770). An array holding an int key is separated (cow) and promoted, then each INT entry
     * becomes a STRING one keyed by `__mir_int_to_str` (owned by the array, released with it); the bucket
     * index is dropped (rebuilt from the new keys). Emitted only on demand (the caller defines int_to_str).
     */
    public function emitNameKeys(): void
    {
        $fn = $this->module->func('__mir_array_name_keys', Type::ptr());
        $fn->linkage = 'linkonce_odr';
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $pk = $fn->block('packed');
        $scan = $fn->block('scan');
        $sbody = $fn->block('sbody');
        $snext = $fn->block('snext');
        $keep = $fn->block('keep');
        $conv = $fn->block('conv');
        $prom = $fn->block('prom');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $fix = $fn->block('fix');
        $next = $fn->block('next');
        $done = $fn->block('done');
        $zero = Value::int(Type::i64(), 0);
        $one = Value::int(Type::i64(), 1);
        $kindInt = Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT);
        $iSlot = $e->alloca(Type::i64(), 'i');
        $aSlot = $e->alloca(Type::ptr(), 'a');
        $e->store($zero, $iSlot);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $keep, $chk);
        $len = $chk->load(Type::i64(), $arr);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), $zero), $scan, $pk);
        $pk->brIf($pk->icmp('eq', $len, $zero), $keep, $conv);
        $si = $scan->load(Type::i64(), $iSlot);
        $scan->brIf($scan->icmp('sge', $si, $len), $keep, $sbody);
        $sk = $sbody->load(Type::i64(), $this->entryAddr($sbody, $arr, $si, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $sbody->brIf($sbody->icmp('eq', $sk, $kindInt), $conv, $snext);
        $snext->store($snext->add($si, $one), $iSlot);
        $snext->br($scan);
        $keep->ret($arr);
        $c = $conv->call('__mir_array_cow', Type::ptr(), [$arr]);
        $conv->store($c, $aSlot);
        $cf = $conv->load(Type::i64(), $this->hdr($conv, $c, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $conv->brIf($conv->icmp('ne', $this->hashedBit($conv, $cf), $zero), $go, $prom);
        $prom->store($prom->call('__mir_array_promote', Type::ptr(), [$c]), $aSlot);
        $prom->br($go);
        $a = $go->load(Type::ptr(), $aSlot);
        $go->call('__mir_array_index_drop', Type::void(), [$a]);
        $go->store($zero, $iSlot);
        $go->br($head);
        $hi = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $hi, $head->load(Type::i64(), $a)), $done, $body);
        $bk = $body->load(Type::i64(), $this->entryAddr($body, $a, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('eq', $bk, $kindInt), $fix, $next);
        $kAddr = $this->entryAddr($fix, $a, $hi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET);
        $s = $fix->call('__mir_int_to_str', Type::ptr(), [$fix->load(Type::i64(), $kAddr)]);
        $fix->store($s, $kAddr);
        $fix->store(Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $this->entryAddr($fix, $a, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $fix->br($next);
        $next->store($next->add($hi, $one), $iSlot);
        $next->br($head);
        $done->ret($a);
    }

    private function emitIndexDrop(): void
    {
        $fn = $this->module->func('__mir_array_index_drop', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $doFree = $fn->block('do_free');
        $ret = $fn->block('ret');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $ret, $chk);
        $nbAddr = $this->hdr($chk, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $nb = $chk->load(Type::i64(), $nbAddr);
        $chk->brIf($chk->icmp('eq', $nb, Value::int(Type::i64(), 0)), $ret, $doFree);
        $bAddr = $this->hdr($doFree, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET);
        $b = $doFree->load(Type::ptr(), $bAddr);
        if (Debug::$arenaArrays) {
            // Arena arrays hold an arena-allocated bucket side-array — never
            // free() it; just invalidate the index (arena reclaims the buffer).
            $doFreeH = $fn->block('idrop_freeh');
            $zero = $fn->block('idrop_zero');
            $tag = $doFree->load(Type::i64(), $this->hdr($doFree, $arr, MemoryAbi::RC_TAG_OFFSET));
            $doFree->brIf($doFree->icmp('eq', $tag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_ARENA)), $zero, $doFreeH);
            $this->poolFree($doFreeH, $b);
            $doFreeH->br($zero);
            $zero->store(Value::int(Type::i64(), 0), $this->hdr($zero, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
            $zero->store(Value::null(), $this->hdr($zero, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
            $zero->br($ret);
            $ret->retVoid();
            return;
        }
        $this->poolFree($doFree, $b);
        $doFree->store(Value::int(Type::i64(), 0), $nbAddr);
        $doFree->store(Value::null(), $bAddr);
        $doFree->br($ret);
        $ret->retVoid();
    }

    /**
     * `__mir_array_index_build(arr) -> void` — (re)build the open-addressed
     * bucket index over the current HASHED entries. `nbuckets` = next power
     * of two >= max(16, len*2); each bucket holds `(h32 << 32) | (entry_index + 1)`
     * (0 = empty, see {@see packBucket}). DELETED entries are skipped. h32 is the low
     * 32 bits of the key hash ({@see intBucketHash} for an int key, FNV for a string).
     */
    private function emitIndexBuild(): void
    {
        $fn = $this->module->func('__mir_array_index_build', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $sizeIt = $fn->block('size_it');
        $hasOld = $fn->block('has_old');
        $caploop = $fn->block('caploop');
        $capgrow = $fn->block('capgrow');
        $capdone = $fn->block('capdone');
        $head = $fn->block('bhead');
        $bbody = $fn->block('bbody');
        $bkind = $fn->block('bkind');
        $bstr = $fn->block('bstr');
        $bint = $fn->block('bint');
        $probe = $fn->block('bprobe');
        $pscan = $fn->block('bpscan');
        $pstep = $fn->block('bpstep');
        $pput = $fn->block('bpput');
        $bnext = $fn->block('bnext');
        $done = $fn->block('bdone');

        $len = $e->load(Type::i64(), $arr);
        $oldb = $e->load(Type::ptr(), $this->hdr($e, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        // Arena arrays: bucket side-array lives in the arena — never free() it,
        // and allocate a fresh index from the arena (old abandoned). $isA
        // dominates every block below (all reached from entry).
        $isA = null;
        $bkSlot = null;
        if (Debug::$arenaArrays) {
            $atag = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::RC_TAG_OFFSET));
            $isA = $e->icmp('eq', $atag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_ARENA));
            $bkSlot = $e->alloca(Type::ptr(), 'bk_slot');
        }
        $e->brIf($e->icmp('ne', $oldb, Value::null()), $hasOld, $sizeIt);
        if (Debug::$arenaArrays) {
            $hfree = $fn->block('build_freeold');
            $hasOld->brIf($isA, $sizeIt, $hfree);
            $this->poolFree($hfree, $oldb);
            $hfree->br($sizeIt);
        } else {
            $this->poolFree($hasOld, $oldb);
            $hasOld->br($sizeIt);
        }

        $need = $sizeIt->mul($len, Value::int(Type::i64(), 2));
        $nbSlot = $sizeIt->alloca(Type::i64(), 'nb');
        $sizeIt->store(Value::int(Type::i64(), 16), $nbSlot);
        $sizeIt->br($caploop);
        $nbc = $caploop->load(Type::i64(), $nbSlot);
        $caploop->brIf($caploop->icmp('sge', $nbc, $need), $capdone, $capgrow);
        $capgrow->store($capgrow->shl($nbc, Value::int(Type::i64(), 1)), $nbSlot);
        $capgrow->br($caploop);

        $nb = $capdone->load(Type::i64(), $nbSlot);
        $bytes = $capdone->mul($nb, Value::int(Type::i64(), 8));
        if (Debug::$arenaArrays) {
            $bAr = $fn->block('build_bkarena');
            $bHp = $fn->block('build_bkheap');
            $bMg = $fn->block('build_bkdone');
            $capdone->brIf($isA, $bAr, $bHp);
            $bAr->store($bAr->call('__mir_arena_alloc', Type::ptr(), [$bytes]), $bkSlot);
            $bAr->br($bMg);
            $this->profBucket($bHp);
            $bHp->store($this->poolAlloc($bHp, $bytes), $bkSlot);
            $bHp->br($bMg);
            $buckets = $bMg->load(Type::ptr(), $bkSlot);
            $capdone = $bMg;
        } else {
            $this->profBucket($capdone);
            $buckets = $this->poolAlloc($capdone, $bytes);
        }
        $capdone->call('memset', Type::ptr(), [$buckets, Value::int(Type::i32(), 0), $bytes]);
        $capdone->store($nb, $this->hdr($capdone, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $capdone->store($buckets, $this->hdr($capdone, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $mask = $capdone->sub($nb, Value::int(Type::i64(), 1));
        $iSlot = $capdone->alloca(Type::i64(), 'bi');
        $capdone->store(Value::int(Type::i64(), 0), $iSlot);
        $hSlot = $capdone->alloca(Type::i64(), 'bh');
        $sSlot = $capdone->alloca(Type::i64(), 'bs');
        $capdone->br($head);

        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $done, $bbody);
        $kind = $bbody->load(Type::i64(), $this->entryAddr($bbody, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        // DELETED (-1) entries are not indexed.
        $bbody->brIf($bbody->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $bnext, $bkind);
        $bkind->brIf($bkind->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $bstr, $bint);
        $skp = $bstr->load(Type::ptr(), $this->entryAddr($bstr, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $bstr->store($bstr->call('__mir_array_hash_str', Type::i64(), [$skp]), $hSlot);
        $bstr->br($probe);
        $iki = $bint->load(Type::i64(), $this->entryAddr($bint, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $bint->store($this->intBucketHash($bint, $iki), $hSlot);
        $bint->br($probe);

        $h = $probe->load(Type::i64(), $hSlot);
        $probe->store($probe->and_($h, $mask), $sSlot);
        $probe->br($pscan);
        $s = $pscan->load(Type::i64(), $sSlot);
        $slotAddr = $pscan->gep(Type::i64(), $buckets, [$s]);
        $bv = $pscan->load(Type::i64(), $slotAddr);
        $pscan->brIf($pscan->icmp('eq', $bv, Value::int(Type::i64(), 0)), $pput, $pstep);
        $pstep->store($pstep->and_($pstep->add($s, Value::int(Type::i64(), 1)), $mask), $sSlot);
        $pstep->br($pscan);
        // Store the packed bucket word (h32 << 32 | entry_index + 1) at the empty slot.
        $sput = $pput->load(Type::i64(), $sSlot);
        $putAddr = $pput->gep(Type::i64(), $buckets, [$sput]);
        $pput->store($this->packBucket($pput, $pput->load(Type::i64(), $hSlot), $pput->add($i, Value::int(Type::i64(), 1))), $putAddr);
        $pput->br($bnext);
        $bnext->store($bnext->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $bnext->br($head);
        $done->retVoid();
    }

    /**
     * `__mir_array_index_add(arr, j) -> void` — INCREMENTALLY add the just-
     * appended entry `j` to the bucket index, instead of dropping it. Keeps a
     * large string-keyed BUILD O(n) (a drop-on-every-append rebuilds the index
     * O(n) on the next lookup → O(n²)). No index yet (nbuckets==0) → no-op
     * (lazy-built on first lookup). Past ~0.7 load factor → double the index in
     * place from its own bucket words ({@see emitIndexGrow}), amortized O(1) per append.
     */
    private function emitIndexAdd(): void
    {
        $fn = $this->module->func('__mir_array_index_add', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $j = $fn->param(Type::i64(), 'j');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $full = $fn->block('full');
        $go = $fn->block('go');
        $kstr = $fn->block('kstr');
        $kint = $fn->block('kint');
        $probe = $fn->block('probe');
        $scan = $fn->block('scan');
        $step = $fn->block('step');
        $put = $fn->block('put');
        $ret = $fn->block('ret');

        $nbAddr = $this->hdr($e, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $nb = $e->load(Type::i64(), $nbAddr);
        $e->brIf($e->icmp('eq', $nb, Value::int(Type::i64(), 0)), $ret, $chk);
        // Load factor: len*10 >= nb*7  (~0.7) → drop + lazy rebuild.
        $len = $chk->load(Type::i64(), $arr);
        $lhs = $chk->mul($len, Value::int(Type::i64(), 10));
        $rhs = $chk->mul($nb, Value::int(Type::i64(), 7));
        $chk->brIf($chk->icmp('sge', $lhs, $rhs), $full, $go);
        $grow = $fn->block('grow');
        if (Debug::$arenaArrays) {
            // An arena array's side-array is arena memory: keep the drop + lazy rebuild there.
            $fullDrop = $fn->block('full_drop');
            $atag = $full->load(Type::i64(), $this->hdr($full, $arr, MemoryAbi::RC_TAG_OFFSET));
            $full->brIf($full->icmp('eq', $atag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_ARENA)), $fullDrop, $grow);
            $fullDrop->call('__mir_array_index_drop', Type::void(), [$arr]);
            $fullDrop->br($ret);
        } else {
            $full->br($grow);
        }
        $this->emitIndexGrow($fn, $grow, $arr, $nb, $go);

        $nbNow = $go->load(Type::i64(), $nbAddr);
        $buckets = $go->load(Type::ptr(), $this->hdr($go, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $mask = $go->sub($nbNow, Value::int(Type::i64(), 1));
        $hSlot = $go->alloca(Type::i64(), 'h');
        $sSlot = $go->alloca(Type::i64(), 's');
        $kind = $go->load(Type::i64(), $this->entryAddr($go, $arr, $j, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $go->brIf($go->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $kstr, $kint);
        $skp = $kstr->load(Type::ptr(), $this->entryAddr($kstr, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kstr->store($kstr->call('__mir_array_hash_str', Type::i64(), [$skp]), $hSlot);
        $kstr->br($probe);
        $iki = $kint->load(Type::i64(), $this->entryAddr($kint, $arr, $j, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kint->store($this->intBucketHash($kint, $iki), $hSlot);
        $kint->br($probe);

        $h = $probe->load(Type::i64(), $hSlot);
        $probe->store($probe->and_($h, $mask), $sSlot);
        $probe->br($scan);
        $s = $scan->load(Type::i64(), $sSlot);
        $slotAddr = $scan->gep(Type::i64(), $buckets, [$s]);
        $bv = $scan->load(Type::i64(), $slotAddr);
        $scan->brIf($scan->icmp('eq', $bv, Value::int(Type::i64(), 0)), $put, $step);
        $step->store($step->and_($step->add($s, Value::int(Type::i64(), 1)), $mask), $sSlot);
        $step->br($scan);
        $sput = $put->load(Type::i64(), $sSlot);
        $putAddr = $put->gep(Type::i64(), $buckets, [$sput]);
        $put->store($this->packBucket($put, $put->load(Type::i64(), $hSlot), $put->add($j, Value::int(Type::i64(), 1))), $putAddr);
        $put->br($ret);
        $ret->retVoid();
    }

    /**
     * Double a full bucket index IN PLACE, then continue at `$then`. Each word
     * carries its own home (`h32`, {@see packBucket}), so the rehash walks the
     * old side-array alone: no entry, key or hash is touched. It replaces the
     * drop + lazy rebuild, which re-read every entry and its key's hash on the
     * next lookup — 8.6M rebuilds over 279M entries in one self-compile.
     */
    private function emitIndexGrow(FunctionDef $fn, Block $grow, Value $arr, Value $nb, Block $then): void
    {
        $rhead = $fn->block('grow_head');
        $rbody = $fn->block('grow_body');
        $rprobe = $fn->block('grow_probe');
        $rscan = $fn->block('grow_scan');
        $rstep = $fn->block('grow_step');
        $rput = $fn->block('grow_put');
        $rnext = $fn->block('grow_next');
        $rdone = $fn->block('grow_done');
        $oldb = $grow->load(Type::ptr(), $this->hdr($grow, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $nb2 = $grow->shl($nb, Value::int(Type::i64(), 1));
        $bytes = $grow->mul($nb2, Value::int(Type::i64(), 8));
        $this->profBucket($grow);
        $nbk = $this->poolAlloc($grow, $bytes);
        $grow->call('memset', Type::ptr(), [$nbk, Value::int(Type::i32(), 0), $bytes]);
        $mask2 = $grow->sub($nb2, Value::int(Type::i64(), 1));
        $iSlot = $grow->alloca(Type::i64(), 'gi');
        $sSlot = $grow->alloca(Type::i64(), 'gs');
        $grow->store(Value::int(Type::i64(), 0), $iSlot);
        $grow->br($rhead);
        $i = $rhead->load(Type::i64(), $iSlot);
        $rhead->brIf($rhead->icmp('sge', $i, $nb), $rdone, $rbody);
        $w = $rbody->load(Type::i64(), $rbody->gep(Type::i64(), $oldb, [$i]));
        $rbody->brIf($rbody->icmp('eq', $w, Value::int(Type::i64(), 0)), $rnext, $rprobe);
        $rprobe->store($rprobe->and_($rprobe->lshr($w, Value::int(Type::i64(), 32)), $mask2), $sSlot);
        $rprobe->br($rscan);
        $s = $rscan->load(Type::i64(), $sSlot);
        $bv = $rscan->load(Type::i64(), $rscan->gep(Type::i64(), $nbk, [$s]));
        $rscan->brIf($rscan->icmp('eq', $bv, Value::int(Type::i64(), 0)), $rput, $rstep);
        $rstep->store($rstep->and_($rstep->add($s, Value::int(Type::i64(), 1)), $mask2), $sSlot);
        $rstep->br($rscan);
        $rput->store($w, $rput->gep(Type::i64(), $nbk, [$rput->load(Type::i64(), $sSlot)]));
        $rput->br($rnext);
        $rnext->store($rnext->add($rnext->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $rnext->br($rhead);
        $this->poolFree($rdone, $oldb);
        $rdone->store($nb2, $this->hdr($rdone, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $rdone->store($nbk, $this->hdr($rdone, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $rdone->br($then);
    }

    /**
     * `__mir_array_index_find(arr, wantKind, keyptr, keyint) -> i64` —
     * probe the bucket index for a key. Returns the entry index, `-1` on a
     * confirmed miss, or `-2` when the map is below {@see INDEX_THRESHOLD}
     * (caller should linear-scan). Builds the index lazily on first use.
     */
    private function emitIndexFind(): void
    {
        $fn = $this->module->func('__mir_array_index_find', Type::i64());
        // Every caller passes wantKind as a constant: inlined, the other key
        // kind's arm folds away and the probe loop runs in the caller's frame
        // instead of behind a call that saved twelve registers for the str_eq
        // path an int probe never takes.
        $fn->attrs = 'alwaysinline';
        $arr = $fn->param(Type::ptr(), 'arr');
        $wantKind = $fn->param(Type::i64(), 'wantKind');
        $keyptr = $fn->param(Type::ptr(), 'keyptr');
        $keyint = $fn->param(Type::i64(), 'keyint');
        // Precomputed string-key hash: when haveHash != 0, %hash is used instead
        // of calling __mir_array_hash_str — the compiler folds the FNV of a
        // LITERAL key at compile time, so a `$x["lit"]` access on a large map
        // skips the runtime hash scan. haveHash == 0 → compute as before.
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $big = $fn->block('big');
        $small = $fn->block('small');
        $needBuild = $fn->block('need_build');
        $build = $fn->block('build');
        $ready = $fn->block('ready');
        $hstr = $fn->block('hstr');
        $hstrHave = $fn->block('hstr_have');
        $hstrComp = $fn->block('hstr_comp');
        $hint = $fn->block('hint');
        $startp = $fn->block('startp');
        $head = $fn->block('fhead');
        $ftag = $fn->block('ftag');
        $fkind = $fn->block('fkind');
        $fdisp = $fn->block('fdisp');
        $fstr = $fn->block('fstr');
        $fstrCmp = $fn->block('fstr_cmp');
        $fint = $fn->block('fint');
        $next = $fn->block('fnext');
        $hit = $fn->block('fhit');
        $miss = $fn->block('fmiss');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $miss, $big);
        $len = $big->load(Type::i64(), $arr);
        $big->brIf($big->icmp('slt', $len, Value::int(Type::i64(), self::INDEX_THRESHOLD)), $small, $needBuild);
        $small->ret(Value::int(Type::i64(), -2));

        $nbAddr = $this->hdr($needBuild, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET);
        $nb0 = $needBuild->load(Type::i64(), $nbAddr);
        $needBuild->brIf($needBuild->icmp('eq', $nb0, Value::int(Type::i64(), 0)), $build, $ready);
        $build->call('__mir_array_index_build', Type::void(), [$arr]);
        $build->br($ready);

        $nb = $ready->load(Type::i64(), $nbAddr);
        $buckets = $ready->load(Type::ptr(), $this->hdr($ready, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $mask = $ready->sub($nb, Value::int(Type::i64(), 1));
        $hSlot = $ready->alloca(Type::i64(), 'fh');
        $sSlot = $ready->alloca(Type::i64(), 'fs');
        $jSlot = $ready->alloca(Type::i64(), 'fj');
        $ready->brIf($ready->icmp('eq', $wantKind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hstr, $hint);
        // Use the precomputed hash when provided, else compute it (only here —
        // after the small-map early-out, so a small map never hashes).
        $hstr->brIf($hstr->icmp('ne', $haveHash, Value::int(Type::i64(), 0)), $hstrHave, $hstrComp);
        $hstrHave->store($hash, $hSlot);
        $hstrHave->br($startp);
        $hstrComp->store($hstrComp->call('__mir_array_hash_str', Type::i64(), [$keyptr]), $hSlot);
        $hstrComp->br($startp);
        $hint->store($this->intBucketHash($hint, $keyint), $hSlot);
        $hint->br($startp);

        $h = $startp->load(Type::i64(), $hSlot);
        $startp->store($startp->and_($h, $mask), $sSlot);
        $startp->br($head);

        $s = $head->load(Type::i64(), $sSlot);
        $slotAddr = $head->gep(Type::i64(), $buckets, [$s]);
        $bv = $head->load(Type::i64(), $slotAddr);
        $head->brIf($head->icmp('eq', $bv, Value::int(Type::i64(), 0)), $miss, $ftag);
        // Tag first: a slot whose 32-bit hash tag differs is skipped without
        // touching its entry (a different cache line, a different string).
        $htag = $ftag->and_($ftag->load(Type::i64(), $hSlot), Value::int(Type::i64(), 4294967295));
        $ftag->brIf($ftag->icmp('ne', $ftag->lshr($bv, Value::int(Type::i64(), 32)), $htag), $next, $fkind);
        $j = $fkind->sub($fkind->and_($bv, Value::int(Type::i64(), 4294967295)), Value::int(Type::i64(), 1));
        $fkind->store($j, $jSlot);
        $ekind = $fkind->load(Type::i64(), $this->entryAddr($fkind, $arr, $j, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $fkind->brIf($fkind->icmp('ne', $ekind, $wantKind), $next, $fdisp);
        $fdisp->brIf($fdisp->icmp('eq', $wantKind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $fstr, $fint);
        $jS = $fstr->load(Type::i64(), $jSlot);
        $ek = $fstr->load(Type::ptr(), $this->entryAddr($fstr, $arr, $jS, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $fstr->brIf($fstr->icmp('eq', $ek, $keyptr), $hit, $fstrCmp);
        $fstrCmp->brIf($fstrCmp->call('__mir_str_eq', Type::i1(), [$ek, $keyptr]), $hit, $next);
        $jI = $fint->load(Type::i64(), $jSlot);
        $eki = $fint->load(Type::i64(), $this->entryAddr($fint, $arr, $jI, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $fint->brIf($fint->icmp('eq', $eki, $keyint), $hit, $next);
        $sn = $next->load(Type::i64(), $sSlot);
        $next->store($next->and_($next->add($sn, Value::int(Type::i64(), 1)), $mask), $sSlot);
        $next->br($head);
        $hit->ret($hit->load(Type::i64(), $jSlot));
        $miss->ret(Value::int(Type::i64(), -1));
    }

    /**
     * `__mir_array_copy(src) -> ptr` — unconditional value copy (PHP array
     * value semantics) of a unified array, preserving mode. Flat memcpy of
     * header + body (packed cap*8 / hashed cap*24), fresh rc=1, index duplicated.
     * Replaces `__mir_vec_copy` at the `$b = $a` / property-snapshot sites
     * under --array=unified (the vec-layout copy would read the wrong size
     * and miss the elements at the 56-byte unified header). Element values
     * stay shared (no per-element retain yet — Stage 3). NULL → NULL.
     */
    private function emitCopy(): void
    {
        $this->emitCopyBare();
        $fn = $this->module->func('__mir_array_copy', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $z = $fn->block('z');
        $go = $fn->block('go');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $go);
        $z->ret(Value::null());
        $copy = $go->call('__mir_array_copy_bare', Type::ptr(), [$arr]);
        // A VALUE copy owns its keys and elements: its release drops them
        // whatever the source does. Adopt by the buffer's element hint — what
        // the slots actually hold, the key every flavored release walks by —
        // and by the repr bits for an unstamped buffer. Adopting by the
        // caller's STATIC flavor instead took nothing on an `array`-declared
        // property of objects (repr mode, no repr bits) while the copy's
        // release dropped every object by its hint: `$_SESSION = $h->data;
        // $_SESSION = [];` freed what `$h->data` still held. The copies that
        // never adopted at all (`+`, `copy_deep`'s outer level) did the same.
        $byHint = $fn->block('adopt_hint');
        $byRepr = $fn->block('adopt_repr');
        $done = $fn->block('adopt_done');
        $hint = $this->elemHint($go, $copy);
        $go->brIf($go->icmp('ne', $hint, Value::int(Type::i64(), 0)), $byHint, $byRepr);
        $byHint->call('__mir_array_adopt_cell', Type::void(), [$copy]);
        $byHint->br($done);
        $byRepr->call('__mir_array_adopt', Type::void(), [$copy]);
        $byRepr->br($done);
        $done->ret($copy);
    }

    /**
     * `__mir_array_copy_bare(src) -> ptr` — the flat buffer copy alone: header
     * + body, fresh rc=1, index reset, and NO element adopt. A caller that
     * knows the release flavor the copy will get adopts by THAT flavor
     * (`__mir_array_adopt_<flavor>`, {@see EmitLlvmMemory::rcAdoptReg}), so
     * the two walk the same elements the same way — hint when the buffer is
     * stamped, the static flavor when it is not. NULL → NULL.
     */
    private function emitCopyBare(): void
    {
        $fn = $this->module->func('__mir_array_copy_bare', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $z = $fn->block('z');
        $go = $fn->block('go');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $go);
        $z->ret(Value::null());
        $cap = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $esz = $go->select($go->icmp('ne', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE),
            Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bytes = $go->add($go->mul($cap, $esz), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE));
        $copy = $go->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]);
        $go->call('memcpy', Type::ptr(), [$copy, $arr, $bytes]);
        $go->store(Value::int(Type::i64(), 1), $this->hdr($go, $copy, MemoryAbi::ARRAY_RC_OFFSET));
        $go->store(Value::int(Type::i64(), 0), $this->hdr($go, $copy, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $go->store(Value::null(), $this->hdr($go, $copy, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        // The copy holds the same entries at the same positions, so the source's
        // bucket index ((h32 << 32) | entry_index + 1 per slot) is valid for it verbatim:
        // duplicate it instead of leaving the copy to rebuild on its first lookup.
        $srcNb = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        // A PACKED source has no index: that word is its head gap.
        $srcBk = $go->select($this->isPackedIr($go, $flags), Value::null(),
            $go->load(Type::ptr(), $this->hdr($go, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET)));
        $hasIdx = $fn->block('copy_idx');
        $done = $fn->block('copy_done');
        $go->brIf($go->icmp('ne', $srcBk, Value::null()), $hasIdx, $done);
        $ibytes = $hasIdx->mul($srcNb, Value::int(Type::i64(), 8));
        $this->profBucket($hasIdx);
        $nbk = $this->poolAlloc($hasIdx, $ibytes);
        $hasIdx->call('memcpy', Type::ptr(), [$nbk, $srcBk, $ibytes]);
        $hasIdx->store($nbk, $this->hdr($hasIdx, $copy, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        $hasIdx->store($srcNb, $this->hdr($hasIdx, $copy, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $hasIdx->br($done);
        $done->ret($copy);
    }

    /**
     * `__mir_array_copy_deep[_<flavor>](arr, depth) -> ptr` — a value copy that
     * clones `depth` nested VEC levels. depth 0 is the flat copy (a
     * scalar/string/obj leaf element is correctly shared); depth>0 recurses into
     * each element (an inner vec) so `$x[0][] = …` on the copy can't reach the
     * caller's inner buffer. Used only for VEC arrays (the copy-on-entry
     * restricts to them). NULL→NULL.
     *
     * Ownership: the LEAF level adopts its elements by the owner's flavor
     * ({@see copyAdopting}) — the param releases the copy by its declared type,
     * so the copy must co-own by that same type, hint first. An intermediate
     * level is copied BARE: each of its words is replaced by a fresh inner copy
     * the outer one owns outright, and the source's inner buffers are left as
     * they were (the old adopt-then-`release_buf` pair assumed the adopt had
     * counted them, which an unstamped buffer did not).
     */
    private function emitCopyDeep(string $symbol, string $flavor): void
    {
        $fn = $this->module->func($symbol, Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $depth = $fn->param(Type::i64(), 'depth');
        $e = $fn->block('entry');
        $z = $fn->block('z');
        $go = $fn->block('go');
        $leaf = $fn->block('leaf');
        $inner = $fn->block('inner');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $ret = $fn->block('ret');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $go);
        $z->ret(Value::null());

        // Compact tombstones out of the source so the copy has no holes and the
        // per-element deep-copy walk visits only live entries.
        $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $copySlot = $go->alloca(Type::ptr(), 'copy');
        $iSlot = $go->alloca(Type::i64(), 'i');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->brIf($go->icmp('sle', $depth, Value::int(Type::i64(), 0)), $leaf, $inner);

        $leaf->ret($this->copyAdopting($leaf, $arr, $flavor));

        $inner->store($inner->call('__mir_array_copy_bare', Type::ptr(), [$arr]), $copySlot);
        $inner->br($head);

        $hc = $head->load(Type::ptr(), $copySlot);
        $len = $head->load(Type::i64(), $hc);   // logical length at offset 0
        $hi = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $hi, $len), $ret, $body);

        $bc = $body->load(Type::ptr(), $copySlot);
        $bi = $body->load(Type::i64(), $iSlot);
        $v = $body->call('__mir_array_value_at', Type::i64(), [$bc, $bi]);
        $vp = $body->inttoptr($v, Type::ptr());
        $v2 = $body->call($symbol, Type::ptr(), [$vp, $body->sub($depth, Value::int(Type::i64(), 1))]);
        $v2i = $body->ptrtoint($v2, Type::i64());
        $nc = $body->call('__mir_array_set_int', Type::ptr(), [$bc, $bi, $v2i]);
        $body->store($nc, $copySlot);
        $body->store($body->add($bi, Value::int(Type::i64(), 1)), $iSlot);
        $body->br($head);

        $ret->ret($ret->load(Type::ptr(), $copySlot));
    }

    /**
     * The owner flavors a merge / param copy is emitted for: the element
     * flavors `__mir_array_adopt_*` exists for, '' (buffer only) and 'repr'
     * (an erased owner, released by the repr bits).
     *
     * @return string[]
     */
    private static function ownerFlavors(): array
    {
        $out = ['repr', '', 'obj', 'str', 'cell'];
        foreach (self::nestedFlavors() as $n) { $out[] = $n; }
        return $out;
    }

    /**
     * A value copy of `$src` that co-owns its keys and elements the way an
     * owner of release flavor `$flavor` will drop them: the bare copy plus
     * `__mir_array_adopt_<flavor>` (hint first, the flavor when unstamped) —
     * {@see EmitLlvmMemory::arrayValueCopyIr}'s rule. 'repr' keeps
     * `__mir_array_copy`'s hint-or-repr adopt, which is an erased owner's.
     *
     * A buffer that describes itself by its ownership REPR alone (no hint —
     * a closure buffer's REPR_CLO) adopts by that repr, not by the owner's
     * static flavor: a `vec[cell]`-typed `$closures + [...]` adopted its raw
     * closure words as cells (a no-op) and the source's release then freed
     * them under the result.
     */
    private function copyAdopting(Block $b, Value $src, string $flavor): Value
    {
        if ($flavor === 'repr') { return $b->call('__mir_array_copy', Type::ptr(), [$src]); }
        $cp = $b->call('__mir_array_copy_bare', Type::ptr(), [$src]);
        $b->call('__mir_array_adopt_for_' . ($flavor === '' ? 'buf' : $flavor), Type::void(), [$cp]);
        return $cp;
    }

    /**
     * `__mir_array_adopt_for_<flavor>(arr)` — {@see copyAdopting}'s adopt:
     * the repr walk for a buffer that names no hint but a repr, the flavored
     * adopt (hint first, then the flavor) otherwise.
     */
    private function emitAdoptFor(string $flavor): void
    {
        $sfx = $flavor === '' ? 'buf' : $flavor;
        $fn = $this->module->func('__mir_array_adopt_for_' . $sfx, Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $rb = $fn->block('by_repr');
        $fb = $fn->block('by_flavor');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $flavor === '' ? $fb : $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $byRepr = $chk->and_(
            $chk->icmp('eq', $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK)), Value::int(Type::i64(), 0)),
            $chk->icmp('ne', $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)), Value::int(Type::i64(), 0)));
        $chk->brIf($byRepr, $rb, $fb);
        $rb->call('__mir_array_adopt', Type::void(), [$arr]);
        $rb->br($done);
        $fb->call('__mir_array_adopt_' . $sfx, Type::void(), [$arr]);
        $fb->br($done);
        $done->retVoid();
    }

    /**
     * Co-own one word of `$arr` copied into a buffer whose owner releases by
     * `$flavor` — the per-element step of `__mir_array_adopt_<flavor>`
     * ({@see emitRetainVariant}): the source's hint when stamped, the owner's
     * flavor when not. 'repr' is the erased owner's hint-or-repr.
     */
    private function emitRetainForOwner(FunctionDef $fn, Block $b, Value $v, Value $arr, string $flavor, string $tag): Block
    {
        if ($flavor === 'repr') { return $this->emitRetainByHintOrRepr($fn, $b, $v, $arr, $tag); }
        // A buffer-only owner drops nothing, so it co-owns nothing.
        if ($flavor === '') { return $b; }
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        // Hint first; a repr-only buffer (closures) by its repr; else the flavor.
        $reprOnly = $b->and_(
            $b->icmp('eq', $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK)), Value::int(Type::i64(), 0)),
            $b->icmp('ne', $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)), Value::int(Type::i64(), 0)));
        $rb = $fn->block('ro_repr_' . $tag);
        $fb = $fn->block('ro_flav_' . $tag);
        $jb = $fn->block('ro_join_' . $tag);
        $b->brIf($reprOnly, $rb, $fb);
        $rb->call('__mir_retain_by_repr', Type::void(), [$v, $rb->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK))]);
        $rb->br($jb);
        {
            $fb = $this->emitRetainValue($fn, $fb, $v, $flavor, 'ro' . $tag, $this->ownedElemHint($fb, $flags, $flavor));
        }
        $fb->br($jb);
        return $jb;
    }

    /**
     * `__mir_array_union(a, b) -> ptr` — PHP's array `+` operator: a copy of
     * `$a`, with every key of `$b` that `$a` does NOT already have appended in
     * `$b`'s order. The left side always wins; nothing is ever renumbered (that
     * is what separates `+` from array_merge).
     *
     * Emitted here rather than written in PHP because the operator is not
     * lexically gateable: `PreludeDemand` scans for `name(` tokens, and `$a + $b`
     * mentions no function, so a demand-gated prelude helper would never be
     * injected. A stdlib `.o` function is equally impossible — the bare-`array`
     * param's element erases there.
     *
     * The element VALUES are copied as raw 8-byte slots and co-owned through
     * `__mir_retain_by_repr` using the SOURCE array's repr bits, so a string /
     * object / nested-array element is retained exactly once for its new home.
     *
     * Two DIFFERENT element hints make the result a cell buffer (see below);
     * an unstamped side (hint 0) is still taken as it is.
     */
    /** One of `$b`'s raw words, boxed by `$b`'s hint when the union result is a
     *  cell buffer of a different origin ({@see emitArrayUnion}). */
    private function unionBoxB(Block $bl, Value $v, Value $hb, Value $boxSlot): Value
    {
        $boxed = $bl->call('__mir_box_by_repr', Type::i64(), [$v, $hb]);
        return $bl->select($bl->icmp('ne', $bl->load(Type::i64(), $boxSlot), Value::int(Type::i64(), 0)), $boxed, $v);
    }

    private function emitArrayUnion(string $symbol, string $flavor): void
    {
        $fn = $this->module->func($symbol, Type::ptr());
        $a = $fn->param(Type::ptr(), 'a');
        $b = $fn->param(Type::ptr(), 'b');
        $e = $fn->block('entry');
        $za = $fn->block('za');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $strk = $fn->block('strk');
        $intk = $fn->block('intk');
        $sset = $fn->block('sset');
        $iset = $fn->block('iset');
        $next = $fn->block('next');
        $ret = $fn->block('ret');

        // A null left side yields a copy of the right (and null+null → null).
        $e->brIf($e->icmp('eq', $a, Value::null()), $za, $go);
        $za->ret($this->copyAdopting($za, $b, $flavor));

        // live_len compacts tombstones out of BOTH sides first, so the walk sees
        // a clean 0..len range and the copy carries no holes.
        $na = $go->call('__mir_array_live_len', Type::i64(), [$a]);
        $res0 = $this->copyAdopting($go, $a, $flavor);
        $resSlot = $go->alloca(Type::ptr(), 'res');
        $go->store($res0, $resSlot);
        $nb = $go->call('__mir_array_live_len', Type::i64(), [$b]);
        $iSlot = $go->alloca(Type::i64(), 'i');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $boxSlot = $go->alloca(Type::i64(), 'boxb');
        $go->store(Value::int(Type::i64(), 0), $boxSlot);
        $prep = $fn->block('prep');
        $cellify = $fn->block('cellify');
        $go->brIf($go->icmp('eq', $b, Value::null()), $ret, $prep);
        $bflags = $prep->load(Type::i64(), $this->hdr($prep, $b, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $bhashed = $prep->icmp('ne', $this->hashedBit($prep, $bflags), Value::int(Type::i64(), 0));
        // Two sides of DIFFERENT element hints (a raw-string literal `+` a cell
        // one — php-cs-fixer's `$c + ['strategy' => …, 'x' => true]`) cannot
        // share one raw buffer: the result becomes a CELL buffer (the copy of
        // `$a` cellified in place) and each of `$b`'s raw words is boxed by
        // `$b`'s hint on the way in. Before, `$b`'s tagged bool sat under `$a`'s
        // STRING hint and a later COW retained it as a string.
        $cell = Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $zero = Value::int(Type::i64(), 0);
        $hb = $prep->and_($bflags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $ha = $prep->and_($prep->load(Type::i64(), $this->hdr($prep, $res0, MemoryAbi::ARRAY_FLAGS_OFFSET)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $mixed = $prep->and_(
            $prep->and_($prep->icmp('ne', $ha, $hb), $prep->icmp('ne', $ha, $zero)),
            $prep->icmp('ne', $hb, $zero));
        $prep->store($prep->zext($prep->and_($mixed, $prep->icmp('ne', $hb, $cell)), Type::i64()), $boxSlot);
        // An EMPTY `$a` describes nothing: the result is `$b`'s words verbatim,
        // so it takes `$b`'s hint and ownership repr with them. Left unstamped
        // (hint 0) it held `$b`'s cells under a claim of raw words, and a
        // concrete-element reader took each box for a pointer — php-cs-fixer's
        // `$elements += $newElements` in TokensAnalyzer::getClassyElements.
        $adopt = $fn->block('adopt');
        $afterAdopt = $fn->block('after_adopt');
        $prep->brIf($prep->and_($prep->icmp('eq', $na, $zero), $prep->icmp('ne', $hb, $zero)), $adopt, $afterAdopt);
        $adm = Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK | MemoryAbi::ARRAY_REPR_MASK);
        $rfp = $this->hdr($adopt, $res0, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $rfl = $adopt->load(Type::i64(), $rfp);
        $adopt->store($adopt->or_($adopt->and_($rfl, Value::int(Type::i64(), ~(MemoryAbi::ARRAY_ELEM_HINT_MASK | MemoryAbi::ARRAY_REPR_MASK))), $adopt->and_($bflags, $adm)), $rfp);
        // The result now describes `$b`'s words as they are: the "two different
        // hints" box flag computed above (an empty `$a` can carry a stale hint)
        // must not box them under a raw hint.
        $adopt->store($zero, $boxSlot);
        $adopt->br($head);
        $prep = $afterAdopt;
        $prep->brIf($prep->and_($mixed, $prep->icmp('ne', $ha, $cell)), $cellify, $head);
        $cellify->call('__mir_array_cellify_inplace', Type::void(), [$res0, $ha]);
        $cellify->br($head);

        $hi = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $hi, $nb), $ret, $body);

        $bi = $body->load(Type::i64(), $iSlot);
        // A PACKED source has implicit int keys; a HASHED one carries the kind
        // per entry — read only then: a packed slot is 8 bytes, so the entry
        // stride walks off the end of the buffer.
        $bkind = $fn->block('bkind');
        $body->brIf($bhashed, $bkind, $intk);
        $kind = $bkind->load(Type::i64(), $this->entryAddr($bkind, $b, $bi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $bkind->brIf($bkind->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $strk, $intk);

        // ── string key ──
        $sres = $strk->load(Type::ptr(), $resSlot);
        $sk = $strk->load(Type::i64(), $this->entryAddr($strk, $b, $bi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $skp = $strk->inttoptr($sk, Type::ptr());
        $shas = $strk->call('__mir_array_isset_str', Type::i64(),
            [$sres, $skp, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $strk->brIf($strk->icmp('ne', $shas, Value::int(Type::i64(), 0)), $next, $sset);
        $sv = $sset->call('__mir_array_value_at', Type::i64(), [$b, $bi]);
        $sset = $this->emitRetainForOwner($fn, $sset, $sv, $b, $flavor, 'us');
        $sv = $this->unionBoxB($sset, $sv, $hb, $boxSlot);
        $snew = $sset->call('__mir_array_set_str', Type::ptr(),
            [$sset->load(Type::ptr(), $resSlot), $skp, $sv,
             Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $sset->store($snew, $resSlot);
        $sset->br($next);

        // ── int key ──
        $ires = $intk->load(Type::ptr(), $resSlot);
        $ik = $intk->call('__mir_array_key_at', Type::i64(), [$b, $bi]);
        $ihas = $intk->call('__mir_array_isset_int', Type::i64(), [$ires, $ik]);
        $intk->brIf($intk->icmp('ne', $ihas, Value::int(Type::i64(), 0)), $next, $iset);
        $iv = $iset->call('__mir_array_value_at', Type::i64(), [$b, $bi]);
        $iset = $this->emitRetainForOwner($fn, $iset, $iv, $b, $flavor, 'ui');
        $iv = $this->unionBoxB($iset, $iv, $hb, $boxSlot);
        $inew = $iset->call('__mir_array_set_int', Type::ptr(),
            [$iset->load(Type::ptr(), $resSlot), $ik, $iv]);
        $iset->store($inew, $resSlot);
        $iset->br($next);

        $ni = $next->load(Type::i64(), $iSlot);
        $next->store($next->add($ni, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);

        $ret->ret($ret->load(Type::ptr(), $resSlot));
    }

    /**
     * `__mir_array_copy_cells(arr) -> ptr` — a value copy of a vec[cell] /
     * assoc[*,cell] whose elements are all NaN-boxed: flat-copies the outer, then
     * separates every boxed-ARRAY element (tag nibble 7) with a flat inner copy
     * so a nested `$x[$k][] = …` on a heterogeneous `[[1,2], "s"]` can't reach the
     * caller's inner buffer. Only valid for a cell-element array — a raw vec can't
     * be tag-inspected (a large/negative int could masquerade as a boxed ptr).
     * One inner level (a doubly-nested cell array still shares below it). NULL→NULL.
     */
    private function emitCopyCells(): void
    {
        $fn = $this->module->func('__mir_array_copy_cells', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $z = $fn->block('z');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $isarr = $fn->block('isarr');
        $doarr = $fn->block('doarr');
        $cont = $fn->block('cont');
        $ret = $fn->block('ret');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $go);
        $z->ret(Value::null());

        // Compact the source first (no holes in the copy / the cell walk).
        $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        // Its owner is a `vec[cell]` / `assoc[*,cell]` param, released by the
        // cell flavor: adopt by that ({@see copyAdopting}).
        $copy0 = $this->copyAdopting($go, $arr, 'cell');
        $copySlot = $go->alloca(Type::ptr(), 'copy');
        $go->store($copy0, $copySlot);
        $iSlot = $go->alloca(Type::i64(), 'i');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->br($head);

        $hc = $head->load(Type::ptr(), $copySlot);
        $len = $head->load(Type::i64(), $hc);
        $hi = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $hi, $len), $ret, $body);

        $bc = $body->load(Type::ptr(), $copySlot);
        $bi = $body->load(Type::i64(), $iSlot);
        $v = $body->call('__mir_array_value_at', Type::i64(), [$bc, $bi]);
        // A tagged cell has header bits above the double range; a raw scalar
        // falls through unchanged (shared — correct for int/string/obj cells).
        $body->brIf($body->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496)), $isarr, $cont);
        // nibble [48:52] == 7 → array payload.
        $nib = $isarr->and_($isarr->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isarr->brIf($isarr->icmp('eq', $nib, Value::int(Type::i64(), 7)), $doarr, $cont);
        $ip = $doarr->inttoptr($doarr->and_($v, Value::int(Type::i64(), 281474976710655)), Type::ptr());
        $icp = $doarr->call('__mir_array_copy', Type::ptr(), [$ip]);
        // The outer copy took a count on the ORIGINAL inner buffer when it
        // adopted its elements; the copy replaces it in that slot.
        $doarr->call('__mir_array_release_buf', Type::void(), [$ip]);
        // Re-box the fresh (non-null) copy as an ARRAY cell inline — the same
        // encoding as `__manticore_box_array`: (ptr & PAYLOAD_MASK) | ARRAY tag.
        // Inlined so `copy_cells` doesn't depend on that helper being emitted.
        $iv = $doarr->or_(
            $doarr->and_($doarr->ptrtoint($icp, Type::i64()), Value::int(Type::i64(), 281474976710655)),
            Value::int(Type::i64(), -2533274790395904),
        );
        // Written back at its POSITION, into the fresh copy's own slot. `set_int`
        // took the position for an INT KEY: on a string-keyed (hashed) array it
        // APPENDED a new entry holding another array, which this same walk then
        // visited — `clone` of an object whose `array` property held an array
        // under a string key (symfony OptionsResolver::$defaults) never returned.
        $bc2 = $doarr->load(Type::ptr(), $copySlot);
        $pk = $fn->block('cc_packed');
        $hs = $fn->block('cc_hashed');
        $cflags = $doarr->load(Type::i64(), $this->hdr($doarr, $bc2, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $doarr->brIf($doarr->icmp('ne', $this->hashedBit($doarr, $cflags), Value::int(Type::i64(), 0)), $hs, $pk);
        $pk->store($iv, $this->packedSlot($pk, $bc2, $bi));
        $pk->br($cont);
        $hs->store($iv, $this->entryAddr($hs, $bc2, $bi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $hs->br($cont);

        $cont->store($cont->add($cont->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $cont->br($head);

        $ret->ret($ret->load(Type::ptr(), $copySlot));
    }

    /** (flags & ARRAY_FLAG_HASHED) — the HASHED-mode bit isolated from the
     *  repr/tombstone bits sharing the flags word. Use this for every
     *  mode test (`!= 0` ⇒ HASHED, `== 0` ⇒ PACKED); a bare `flags != 0`
     *  would misread a PACKED array once repr bits are stamped. */
    private function hashedBit(Block $b, Value $flags): Value
    {
        return $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_FLAG_HASHED));
    }

    /** PACKED → 8, HASHED → 24 (element/entry stride). */
    private function elemSize(Block $b, Value $arr): Value
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        return $b->select(
            $b->icmp('ne', $this->hashedBit($b, $flags), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE),
            Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE),
        );
    }

    // ── small shared GEP/load helpers ─────────────────────────────

    private function hdr(\Codegen\Llvm\Block $b, Value $arr, int $off): Value
    {
        return $b->gep(Type::i8(), $arr, [Value::int(Type::i64(), $off)]);
    }

    /** Address of packed value slot i: data + HEADER + i*8. */
    private function packedSlot(\Codegen\Llvm\Block $b, Value $arr, Value $i): Value
    {
        $off = $b->add(
            $b->mul($i, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        return $b->gep(Type::i8(), $arr, [$off]);
    }

    /**
     * Effective probe hash for a linear scan: the call site's folded literal
     * hash when haveHash != 0, else the probe's own header cache at
     * {@see MemoryAbi::STRING_HASH_OFFSET} (0 = uncomputed → prefilter
     * disabled for this probe). Key must be nonnull (every string, heap or
     * .rodata or arena, carries a readable 32-byte header).
     */
    private function scanProbeHash(Block $b, Value $key, Value $hash, Value $haveHash): Value
    {
        $cached = StrHdr::hashValue($b, $key);
        return $b->select(
            $b->icmp('ne', $haveHash, Value::int(Type::i64(), 0)),
            $hash,
            $cached,
        );
    }

    /**
     * Linear-scan hash prefilter: in $b (entry key $tk already nonnull),
     * branch to $skip when both the effective probe hash and the entry key's
     * cached header hash are known (nonzero) and differ — the keys cannot be
     * equal, so $match's __mir_str_eq call is skipped. Either side 0 falls
     * through to $match: 0 is always "uncomputed", never a hash value worth
     * trusting (str_alloc zeroes the field in every path, literals bake a
     * compile-time FNV; a true FNV of 0 merely disables the filter).
     */
    private function hashPrefilter(Block $b, Value $tk, Value $effSlot, Block $match, Block $skip): void
    {
        $eff = $b->load(Type::i64(), $effSlot);
        $cached = StrHdr::hashValue($b, $tk);
        $known = $b->and_(
            $b->icmp('ne', $eff, Value::int(Type::i64(), 0)),
            $b->icmp('ne', $cached, Value::int(Type::i64(), 0)),
        );
        $mism = $b->and_($known, $b->icmp('ne', $cached, $eff));
        $b->brIf($mism, $skip, $match);
    }

    /** Byte offset of hashed entry i field: HEADER + i*24 + field. */
    private function entryAddr(\Codegen\Llvm\Block $b, Value $arr, Value $i, int $field): Value
    {
        $off = $b->add(
            $b->add(
                $b->mul($i, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)),
                Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
            ),
            Value::int(Type::i64(), $field),
        );
        return $b->gep(Type::i8(), $arr, [$off]);
    }

    /**
     * Small-object pool front end (see {@see MemoryAbi::POOL_GRAIN}). Array
     * buffers and bucket side-arrays are exactly the churn it exists for.
     * `Debug::$pool` off ⇒ the plain libc pair, so the A/B is one env var.
     *
     * ⚠ Alloc and free must be swapped TOGETHER: a pooled block handed to libc
     * `free()` aborts (it is mmap memory, not a malloc chunk).
     */
    private function poolAlloc(Block $b, Value $bytes): Value
    {
        if (!Debug::$pool) { return $b->call('malloc', Type::ptr(), [$bytes]); }
        return $b->call('__mir_pool_alloc', Type::ptr(), [$bytes]);
    }

    private function poolFree(Block $b, Value $ptr): void
    {
        $b->call(Debug::$pool ? '__mir_pool_free' : 'free', Type::void(), [$ptr]);
    }

    /** True when `$flags` is a PACKED buffer's — the one mode with a head gap. */
    private function isPackedIr(Block $b, Value $flags): Value
    {
        return $b->icmp('eq', $this->hashedBit($b, $flags), Value::int(Type::i64(), 0));
    }

    /**
     * The malloc block of a heap array: `ptr-8`, less the head gap a shifted
     * PACKED buffer carries in front of its tag ({@see
     * MemoryAbi::ARRAY_HEAD_GAP_OFFSET}). Every free of an array buffer takes
     * this, never a bare `ptr-8`.
     */
    private function blockBase(Block $b, Value $arr): Value
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $gap = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $g = $b->select($this->isPackedIr($b, $flags), $gap, Value::int(Type::i64(), 0));
        $off = $b->sub(Value::int(Type::i64(), MemoryAbi::RC_TAG_OFFSET),
            $b->mul($g, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)));
        return $b->gep(Type::i8(), $arr, [$off]);
    }

    /** Emit one optional allocator telemetry counter increment. */
    private function profCounter(Block $b, int $idx): void
    {
        if (!Debug::$profile && !Debug::$allocTrace) { return; }
        $b->call('__prof_bump', Type::void(), [Value::int(Type::i64(), $idx)]);
    }

    /** `bucket_alloc` (@__prof slot 22): hash index side-arrays, the one
     *  allocation an array pays that `arr_alloc_total` does not count. */
    private function profBucket(Block $b): void
    {
        $this->profCounter($b, 22);
    }

    /**
     * `__mir_alloc_array_tagged(size) -> ptr` — allocate `size + 8`, write
     * {@see MemoryAbi::ARRAY_TAG_MAGIC} at the base, return `base + 8`
     * (the data ptr). Mirror of `__mir_alloc_assoc_tagged` with the
     * array sentinel, so the rc helpers self-route on `ptr-8`.
     */
    private function emitAllocTagged(): void
    {
        $fn = $this->module->func('__mir_alloc_array_tagged', Type::ptr());
        $size = $fn->param(Type::i64(), 'size');
        $b = $fn->block('entry');
        $total = $b->add($size, Value::int(Type::i64(), 8));
        $base = $this->poolAlloc($b, $total);
        $b->store(Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_MAGIC), $base);
        if (Debug::$profile || Debug::$allocTrace) {
            $b->call('__prof_bump', Type::void(), [Value::int(Type::i64(), 14)]);
        }
        $data = $b->gep(Type::i8(), $base, [Value::int(Type::i64(), 8)]);
        if (Debug::$arrRcTrace) {
            // BIRTH. Without it the balance is blind to the one shape that
            // matters most: a buffer allocated, never retained by anyone, and
            // never released — it has no events at all, so it cannot be told
            // apart from a buffer that was never made. Every fresh array comes
            // through here (literal, copy, cow clone, packed→hashed promote).
            $nf = $this->module->anonString("[ARC] new arr=%p fn=%s\n");
            $nc = $b->call('__mir_bt_top', Type::ptr(), []);
            $b->call('dprintf', Type::i32(),
                [Value::int(Type::i32(), 2), $nf, $data, $nc], null, '(i32, ptr, ...)');
        }
        $b->ret($data);
    }

    /**
     * `__mir_array_alloc(cap) -> ptr` — allocate a PACKED array with
     * room for `cap` i64 value slots. Header zeroed, capacity set,
     * rc = 1, flags = 0 (PACKED). `cap < 0` is clamped to 0 (empty
     * stub; the first append grows it).
     */
    private function emitAlloc(): void
    {
        $fn = $this->module->func('__mir_array_alloc', Type::ptr());
        $capIn = $fn->param(Type::i64(), 'cap');
        $b = $fn->block('entry');
        $neg = $b->icmp('slt', $capIn, Value::int(Type::i64(), 0));
        $cap = $b->select($neg, Value::int(Type::i64(), 0), $capIn);
        if (Debug::$profile || Debug::$allocTrace) {
            $isEmpty = $b->icmp('eq', $capIn, Value::int(Type::i64(), 0));
            $bump = $fn->block('prof_empty');
            $cont = $fn->block('prof_cont');
            $b->brIf($isEmpty, $bump, $cont);
            $bump->call('__prof_bump', Type::void(), [Value::int(Type::i64(), 15)]);
            $bump->br($cont);
            $b = $cont;
        }
        $bytes = $b->add(
            $b->mul($cap, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $arr = $b->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]);
        $b->call('memset', Type::ptr(), [
            $arr,
            Value::int(Type::i32(), 0),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        ]);
        $b->store(
            $cap,
            $b->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_CAPACITY_OFFSET)]),
        );
        $b->store(
            Value::int(Type::i64(), 1),
            $b->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_RC_OFFSET)]),
        );
        $b->ret($arr);
    }

    /**
     * `__mir_array_retain[_obj|_str|_cell](arr)` — rc += 1. No-op on NULL.
     * Tag-guarded: a buffer carrying any sentinel other than
     * {@see MemoryAbi::ARRAY_TAG_MAGIC} at `ptr-8` is not a unified array →
     * bail before touching rc@24.
     *
     * The flavored variants additionally CO-OWN what the matching
     * {@see emitReleaseVariant} drops — hashed string keys always, element
     * values per `$valueFlavor`. Retain used to be buffer-only for every array
     * flavor while release dropped elements, so a second owner of a `Node[]`
     * (`return $this->stmts;` — the +1 borrow-return convention) dropped every
     * child on its release without ever having retained one: the tree's nodes
     * were freed under it. Retain must undo exactly what release does.
     */
    /**
     * Every nested-array value flavor, three levels of `arr` deep:
     * `arrstr` … `arrbuf`, then `arrarrstr` …, then `arrarrarrstr` ….
     * `vec[vec[string]]` needs the first, `vec[vec[vec[string]]]` the second.
     * Deeper than this the static flavor gives up and the plain `arr` repr walk
     * takes over — a leak, never a wrong free.
     *
     * @return string[]
     */
    private static function nestedFlavors(): array
    {
        $out = [];
        $cur = ['str', 'obj', 'cell', 'buf'];
        for ($lvl = 0; $lvl < 3; $lvl++) {
            $next = [];
            foreach ($cur as $c) { $next[] = 'arr' . $c; }
            foreach ($next as $n) { $out[] = $n; }
            $cur = $next;
        }
        return $out;
    }

    private function emitRetainVariant(string $symbol, string $valueFlavor, bool $bumpRc = true): void
    {
        $fn = $this->module->func($symbol, Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $entry = $fn->block('entry');
        $retainIdx = -1;
        if ($bumpRc) {
            if ($symbol === '__mir_array_retain') { $retainIdx = 43; }
            elseif ($symbol === '__mir_array_retain_buf') { $retainIdx = 44; }
            elseif ($symbol === '__mir_array_retain_obj') { $retainIdx = 45; }
            elseif ($symbol === '__mir_array_retain_str') { $retainIdx = 46; }
            elseif ($symbol === '__mir_array_retain_cell') { $retainIdx = 47; }
            $this->profCounter($entry, 31);
        }
        $cont = $fn->block('cont');
        $skipNull = $fn->block('skip_null');
        $bail = $fn->block('bail');
        $bump = $fn->block('bump');

        $entry->brIf($entry->icmp('eq', $arr, Value::null()), $skipNull, $cont);
        $skipNull->retVoid();

        $tag = $cont->load(Type::i64(), $cont->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::RC_TAG_OFFSET)]));
        $cont->brIf($cont->icmp('eq', $tag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_MAGIC)), $bump, $bail);
        $bail->retVoid();

        $rcAddr = $bump->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_RC_OFFSET)]);
        $cur = $bump->load(Type::i64(), $rcAddr);
        if (Debug::$verify || Debug::$refQuarantine) {
            $ok = $fn->block('rc_ok');
            $bad = $fn->block('rc_bad');
            $bump->brIf($bump->icmp('sle', $cur, Value::int(Type::i64(), 0)), $bad, $ok);
            $fmt = $this->module->anonString(
                "[VERIFY] array_retain: rc <= 0 (retaining freed buffer) arr=%p rc=%lld\n"
            );
            $bad->call('dprintf', Type::i32(), [Value::int(Type::i32(), 2), $fmt, $arr, $cur], null, '(i32, ptr, ...)');
            $bad->call('abort', Type::void(), []);
            $bad->unreachable();
            $bump = $ok;
            $rcAddr = $bump->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_RC_OFFSET)]);
        }
        // ADOPT skips this and only walks the keys / elements below: the caller
        // already holds the buffer's single reference (a fresh copy).
        if ($bumpRc) {
            $this->profCounter($bump, 33);
            if ($retainIdx >= 0) { $this->profCounter($bump, $retainIdx); }
            $bump->store($bump->add($cur, Value::int(Type::i64(), 1)), $rcAddr);
            if (Debug::$arrRcTrace) {
                $tlen = $bump->load(Type::i64(), $arr);
                $tf = $this->module->anonString("[ARC] ret %-18s arr=%p len=%lld rc=%lld fn=%s\n");
                $tn = $this->module->anonString($symbol);
                // …and WHO took it. Without the caller the trace can say a
                // buffer ended at rc 2 but never which of its owners kept
                // the reference — the whole question for the AST graph.
                $tcaller = $bump->call('__mir_bt_top', Type::ptr(), []);
                $bump->call('dprintf', Type::i32(),
                    [Value::int(Type::i32(), 2), $tf, $tn, $arr, $tlen,
                     $bump->add($cur, Value::int(Type::i64(), 1)), $tcaller], null, '(i32, ptr, ...)');
            }
        }

        // Buffer-only ownership ({@see Debug::$rcBufferOnly}): a retain is the
        // count and nothing else. ADOPT still walks — a fresh copy owns a ref
        // on each element it shares with its source.
        if ($bumpRc && Debug::$rcBufferOnly) {
            $bump->retVoid();
            return;
        }
        // ── co-own exactly what the matching release will drop ──
        $ret = $fn->block('rt_ret');
        $len = $bump->load(Type::i64(), $arr);
        $flags = $bump->load(Type::i64(), $this->hdr($bump, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $isH = $bump->icmp('ne', $this->hashedBit($bump, $flags), Value::int(Type::i64(), 0));
        $iSlot = $bump->alloca(Type::i64(), 'ri');
        $bump->store(Value::int(Type::i64(), 0), $iSlot);
        // 'repr' mode (the plain __mir_array_retain): co-own each boxed-cell
        // element iff the runtime repr bits are set — the mirror of the plain
        // release, so an erased cell-array's second owner co-owns exactly what
        // that owner's release will drop.
        $repr = ($valueFlavor === 'repr');
        $reprBits = $repr ? $bump->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)) : null;
        $hasCells = $repr ? $this->reprOrHintIr($bump, $flags) : null;
        // The ELEMENT HINT is what the slots ACTUALLY hold, stamped by every
        // builder; the flavor is only what the caller's static type claimed.
        // They disagree whenever a cell-element array reaches a concrete-element
        // consumer — `preg_grep($re, array_keys($assoc))`, `new C(array_values(
        // array_keys($m)))` against a `string[]` param — and the raw walk then
        // `inttoptr`s a NaN-tagged word past the `> 0xFFFF` guard and faults in
        // __mir_rc_retain_str. An unstamped array (hint 0) keeps the old path
        // exactly. Retain and release read the SAME nibble: one side alone is a
        // leak, the other a double free.
        $elemHint = $this->ownedElemHint($bump, $flags, $valueFlavor);
        // ADOPT owns a fresh copy's slots: a reference only the source holds
        // becomes its value there, as in the COW clone ({@see loadElemForCopy}).
        // A RETAIN shares the buffer itself and must leave every slot alone.
        $cellSlots = (!$bumpRc && $valueFlavor !== '') ? $this->cellHintIr($bump, $flags) : null;
        $hhead = $fn->block('rt_hhead');
        if ($valueFlavor === '') {
            $bump->brIf($isH, $hhead, $ret);
        } elseif ($repr) {
            $phead = $fn->block('rt_phead');
            $pbody = $fn->block('rt_pbody');
            $pgate = $fn->block('rt_pgate');
            $bump->brIf($isH, $hhead, $pgate);
            $pgate->brIf($hasCells, $phead, $ret);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $ret, $pbody);
            [$pbody, $pv] = $this->loadElemForCopy($fn, $pbody, $this->packedSlot($pbody, $arr, $pi), $cellSlots, 'arp');
            $pbody->call('__mir_elem_retain_auto', Type::void(), [$pv, $flags]);
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        } else {
            $phead = $fn->block('rt_phead');
            $pbody = $fn->block('rt_pbody');
            $bump->brIf($isH, $hhead, $phead);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $ret, $pbody);
            [$pbody, $pv] = $this->loadElemForCopy($fn, $pbody, $this->packedSlot($pbody, $arr, $pi), $cellSlots, 'acp');
            $pbody = $this->emitRetainValue($fn, $pbody, $pv, $valueFlavor, 'rtp', $elemHint);
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        }
        $hbody = $fn->block('rt_hbody');
        $hkey  = $fn->block('rt_hkey');
        $hval  = $fn->block('rt_hval');
        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $ret, $hbody);
        $kind = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        // A TOMBSTONE's value word is stale — the free walk skips it, so
        // co-owning it here is a count no release gives back (and, for an
        // element the unset already dropped, a count on freed memory).
        $hlive = $fn->block('rt_hlive');
        $hskip = $fn->block('rt_hskip');
        $hbody->brIf($hbody->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hskip, $hlive);
        $hskip->store($hskip->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hskip->br($hhead);
        $hlive->brIf($hlive->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hkey, $hval);
        $kp = $hkey->load(Type::ptr(), $this->entryAddr($hkey, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hkey->call('__mir_rc_retain_str', Type::void(), [$kp]);
        $hkey->br($hval);
        if ($repr) {
            $hadv = $fn->block('rt_hadv');
            $hvret = $fn->block('rt_hvret');
            $hval->brIf($hasCells, $hvret, $hadv);
            [$hvret, $vv] = $this->loadElemForCopy($fn, $hvret, $this->entryAddr($hvret, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $cellSlots, 'arh');
            $hvret->call('__mir_elem_retain_auto', Type::void(), [$vv, $flags]);
            $hvret->br($hadv);
            $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
            $hadv->br($hhead);
        } else {
            if ($valueFlavor !== '') {
                [$hval, $vv] = $this->loadElemForCopy($fn, $hval, $this->entryAddr($hval, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $cellSlots, 'ach');
                $hval = $this->emitRetainValue($fn, $hval, $vv, $valueFlavor, 'rth', $elemHint);
            }
            $hval->store($hval->add($hi, Value::int(Type::i64(), 1)), $iSlot);
            $hval->br($hhead);
        }

        $ret->retVoid();
    }

    /**
     * `__mir_array_release(arr)` — rc -= 1; free at zero. Scalar values
     * (drops only the HASHED string keys, which `__mir_array_set_str`
     * retained). `_obj` / `_str` variants additionally drop the element
     * VALUES. The codegen picks the variant by the array's static element
     * type (Stage 3); a wrong static kind can't corrupt — the value-flavor
     * only decides which rc helper runs on each slot, and the walk itself
     * is mode-driven (packed slots vs hashed entries) at runtime.
     */
    private function emitRelease(): void
    {
        $this->emitCellDrop();
        $this->emitCellRetain();
        $this->emitCellRcFast('__mir_cell_drop');
        $this->emitCellRcFast('__mir_cell_retain');
        $this->emitCellFloatFree();
        $this->emitDropByRepr();
        $this->emitRetainByRepr();
        $this->emitElemAutoOps();
        $this->emitReleaseVariant('__mir_array_release', 'repr');
        // Buffer-only: drop the buffer (+ hashed string keys) but NEVER the
        // element values, ignoring the repr bits. Used for a container passed
        // BY VALUE to a callee whose element discipline is unproven
        // (Ownership::elementSharedArgs) — the callee co-owns and
        // drops the shared element refs, so the caller must not (the parser
        // $args double-free).
        $this->emitReleaseVariant('__mir_array_release_buf', '');
        $this->emitReleaseVariant('__mir_array_release_obj', 'obj');
        $this->emitReleaseVariant('__mir_array_release_str', 'str');
        $this->emitReleaseVariant('__mir_array_release_cell', 'cell');
        // A NESTED array element. `discardReleaseFlavor` used to fall through
        // to the plain repr walk for one, so `$a = [f(), g()]` freed the outer
        // buffer and stranded both inner arrays — 32 MB per 200k iterations
        // with nothing but int literals inside ({@see tools/prof/packleak.php}).
        $this->emitReleaseVariant('__mir_array_release_arr', 'arr');
        foreach (self::nestedFlavors() as $in) {
            $this->emitReleaseVariant('__mir_array_release_' . $in, $in);
        }
        // ── PAIRWISE-SYMMETRIC variants: drop the elements on EVERY release,
        // not only at rc → 0. {@see emitRetainVariant} co-owns the elements on
        // every retain, so a retain/release pair around a buffer that does NOT
        // die leaves +1 on every element:
        //   rc=1 el=1 → retain → rc=2 el=2 → release(keep) → rc=1 el=2
        //                      → release(free) → free, el=1   LEAKED
        // These are emitted ONLY where the release is the proven partner of an
        // emitted retain of the SAME flavor ({@see EmitLlvmMemory::
        // collectOwnElemLocals}), which is what makes the extra drop legal:
        // element ownership is a property of the REFERENCE, not of the buffer.
        // Blanket-symmetric release is REFUTED — a buffer retained as `_buf` at
        // one site and released as `_str` at another then over-releases a LIVE
        // buffer (json / pdo / preg / unserialize / var_export went red).
        $this->emitReleaseVariant('__mir_array_release_ownel_obj', 'obj', true);
        $this->emitReleaseVariant('__mir_array_release_ownel_str', 'str', true);
        $this->emitReleaseVariant('__mir_array_release_ownel_cell', 'cell', true);
        $this->emitReleaseVariant('__mir_array_release_ownel_arr', 'arr', true);
        foreach (self::nestedFlavors() as $in) {
            $this->emitReleaseVariant('__mir_array_release_ownel_' . $in, $in, true);
        }
    }

    /**
     * `__mir_cell_drop(v)` — release the rc payload NaN-boxed into a cell
     * (heterogeneous / `mixed` array element). Dispatches on the 4-bit tag:
     *   tag 4 (string ptr)  → __mir_rc_release_str (self-guards null / immortal)
     *   tag 8 (object ptr)  → __mir_rc_release, but ONLY when the payload is a
     *                         real heap object: guarded on (a) payload > 0xFFFF
     *                         so a boxed enum ORDINAL (a tiny int, no header) is
     *                         never dereferenced, and (b) RC_TAG_MAGIC at ptr-8
     *                         so a #[Struct]/closure ptr (no rc header) is left
     *                         alone. Both are consistent with the retain side
     *                         ({@see EmitLlvm::retainCellPayload} co-owns exactly
     *                         string / obj / union), so drop is symmetric.
     * Arrays (tag 7) → __mir_array_release_cell: a nested array boxed into a cell
     * is always a cell-array (boxToCell rebuilds a concrete one to vec[cell] /
     * boxes an already-cell one by ptr), so release_cell recursively drops its
     * cell elements (via __mir_cell_drop) and frees the buffer at rc 0. It
     * self-guards on ARRAY_TAG_MAGIC. The retain side ({@see
     * EmitLlvm::retainCellPayload}) co-owns a BORROWED cell-array so this release
     * balances (a rebuilt concrete array is a fresh +1 the cell owns outright).
     * A reference (tag 9) → __mir_ref_release: the cell's count on the box
     * ({@see emitRefBoxRc}). Scalars are no-ops.
     */
    private function emitCellDrop(): void
    {
        $fn = $this->module->func('__mir_cell_drop_slow', Type::void());
        $fn->attrs = 'noinline';
        $v = $fn->param(Type::i64(), 'v');
        $entry = $fn->block('entry');
        $tagged = $fn->block('tagged');
        $chkobj = $fn->block('chkobj');
        $chkarr = $fn->block('chkarr');
        $doarr = $fn->block('doarr');
        $dostr = $fn->block('dostr');
        $doobj = $fn->block('doobj');
        $chkmagic = $fn->block('chkmagic');
        $dorel = $fn->block('dorel');
        $done = $fn->block('done');

        // istag: a tagged cell has header bits > 0xFFF0000000000000; a raw
        // double (finite / ±Inf / NaN) falls through as a scalar → skip.
        $istag = $entry->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $entry->brIf($istag, $tagged, $done);

        $nib = $tagged->and_($tagged->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $tagged->brIf($tagged->icmp('eq', $nib, Value::int(Type::i64(), 4)), $dostr, $chkobj);

        // tag 4: string payload.
        $sp = $dostr->inttoptr($dostr->and_($v, Value::int(Type::i64(), 281474976710655)), Type::ptr());
        $dostr->call('__mir_rc_release_s', Type::void(), [$sp]);
        $dostr->br($done);

        // tag 8: object payload (guarded).
        $chkobj->brIf($chkobj->icmp('eq', $nib, Value::int(Type::i64(), 8)), $doobj, $chkarr);
        $op = $doobj->and_($v, Value::int(Type::i64(), 281474976710655));
        $doobj->brIf($doobj->icmp('ugt', $op, Value::int(Type::i64(), 65535)), $chkmagic, $done);
        $opp = $chkmagic->inttoptr($op, Type::ptr());
        $hdr = $chkmagic->load(Type::i64(), $chkmagic->gep(Type::i8(), $opp, [Value::int(Type::i64(), -8)]));
        // Not an rc object: a closure env boxed as an object (its header is
        // CLOSURE_TAG_MAGIC@-32, rc@-8), which `__mir_closure_release` checks
        // for itself — anything else is left alone there.
        $doclo = $fn->block('doclo');
        // An enum case singleton (ENUM_TAG_MAGIC@-8) is immortal, and may be the first object of a
        // read-only section: nothing below -8 is mapped, so it never reaches the closure probes.
        $chkenum = $fn->block('chkenum');
        $chkmagic->brIf($chkmagic->icmp('eq', $hdr, Value::int(Type::i64(), MemoryAbi::RC_TAG_MAGIC)), $dorel, $chkenum);
        $chkenum->brIf($chkenum->icmp('eq', $hdr, Value::int(Type::i64(), MemoryAbi::ENUM_TAG_MAGIC)), $done, $doclo);
        // A Generator frame boxed as an object: its header is a string's
        // (GENERATOR_TAG_MAGIC@-24), so it counts and frees like one.
        $dogen = $fn->block('dogen');
        $docl2 = $fn->block('docl2');
        $gcap = $doclo->load(Type::i64(), $doclo->gep(Type::i8(), $opp, [Value::int(Type::i64(), -24)]));
        $doclo->brIf($doclo->icmp('eq', $gcap, Value::int(Type::i64(), MemoryAbi::GENERATOR_TAG_MAGIC)), $dogen, $docl2);
        $dogen->call('__mir_rc_release_str', Type::void(), [$opp]);
        $dogen->br($done);
        $docl2->call('__mir_closure_release', Type::void(), [$opp]);
        $docl2->br($done);
        $dorel->call('__mir_rc_release', Type::void(), [$opp]);
        $dorel->br($done);

        // tag 7: nested array → recursive cell release (self-guards ARRAY_MAGIC).
        $chkref = $fn->block('chkref');
        $doref = $fn->block('doref');
        $chkarr->brIf($chkarr->icmp('eq', $nib, Value::int(Type::i64(), 7)), $doarr, $chkref);
        $ap = $doarr->inttoptr($doarr->and_($v, Value::int(Type::i64(), 281474976710655)), Type::ptr());
        $doarr->call('__mir_array_release_cell', Type::void(), [$ap]);
        $doarr->br($done);

        // tag 9: a reference — this holder's count on the box (self-guards
        // REF_TAG_MAGIC, so a REF cell onto a non-box slot is left alone).
        $chkbig = $fn->block('chkbig');
        $chkref->brIf($chkref->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF)), $doref, $chkbig);
        $rp = $doref->inttoptr($doref->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $doref->call('__mir_ref_release', Type::void(), [$rp]);
        $doref->br($done);
        $this->bigintRcArm($fn, $chkbig, $v, $nib, $done, false);

        $done->retVoid();
    }

    /**
     * The array's ELEMENT HINT (`ARRAY_ELEM_HINT_*` at flags bits 4-6, stamped
     * by every literal, element store and native builder) — what the slots
     * ACTUALLY hold. It outranks the caller's static flavor on BOTH sides of a
     * co-own: a `string[]` buffer reaches a cell-flavored owner (the parser's
     * doc comments into `Program`'s bare `array` param) and a cell-flavored
     * walk sees raw pointers as untagged words and co-owns NOTHING, while the
     * `string[]` owner's release walks the same slots as strings — the strings
     * die under the second owner (the gen3 `Token::kind + 1` SIGBUS: a doc
     * comment freed, its block reused by a Token, the stale retain landing on
     * `kind`). Null for the flavors that have nothing to own ('') or ask the
     * repr bits instead ('repr').
     */
    private function ownedElemHint(Block $b, Value $flags, string $valueFlavor): ?Value
    {
        if ($valueFlavor === '' || $valueFlavor === 'repr') { return null; }
        return $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
    }

    /**
     * One element rc op dispatched by the runtime hint, falling through to
     * the static flavor's op only for an UNSTAMPED buffer (hint 0). The op
     * per hint: CELL → tag dispatch, STR → string rc, OBJ → object rc
     * (guarded), ARR → the flavor's nested op when the flavor is `arr*`,
     * else the repr-driven plain one; INT / FLOAT / BOOL own nothing.
     * `$cellOp` / `$strOp` / `$objOp` / `$arrOp` / `$staticOp` name the
     * helpers; `$staticOp` is what the flavor alone would have called.
     * Returns the continuation block.
     */
    private function emitElemOpByHint(FunctionDef $fn, Block $b, Value $v, Value $hint, string $tag,
        string $cellOp, string $strOp, string $objOp, string $arrOp, string $staticOp, bool $staticIsCell): Block
    {
        $join = $fn->block('eh_join_' . $tag);
        $cellB = $fn->block('eh_cell_' . $tag);
        $strB = $fn->block('eh_str_' . $tag);
        $objB = $fn->block('eh_obj_' . $tag);
        $arrB = $fn->block('eh_arr_' . $tag);
        $rawB = $fn->block('eh_raw_' . $tag);
        $b->switch_($hint, $join, [
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL), $cellB),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_STR), $strB),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ), $objB),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR), $arrB),
            new SwitchCase(Value::int(Type::i64(), 0), $rawB),
        ]);
        $cellB->call($cellOp, Type::void(), [$v]);
        $cellB->br($join);
        $this->emitGuardedPtrOp($fn, $strB, $v, $strOp, 'eh_s_' . $tag, $join);
        $this->emitGuardedPtrOp($fn, $objB, $v, $objOp, 'eh_o_' . $tag, $join);
        $this->emitGuardedPtrOp($fn, $arrB, $v, $arrOp, 'eh_a_' . $tag, $join);
        if ($staticIsCell) {
            $rawB->call($staticOp, Type::void(), [$v]);
            $rawB->br($join);
        } else {
            $this->emitGuardedPtrOp($fn, $rawB, $v, $staticOp, 'eh_r_' . $tag, $join);
        }
        return $join;
    }

    /** `op(inttoptr v)` when `v > 0xFFFF` — a slot whose hint says pointer
     *  can still hold a bare scalar sentinel, and an rc helper on a `1` reads
     *  its header at address -7. Branches to `$join` either way. */
    private function emitGuardedPtrOp(FunctionDef $fn, Block $b, Value $v, string $op, string $tag, Block $join): void
    {
        $doit = $fn->block($tag . '_do');
        $b->brIf($b->icmp('ugt', $v, Value::int(Type::i64(), 65535)), $doit, $join);
        $doit->call($op, Type::void(), [$doit->inttoptr($v, Type::ptr())]);
        $doit->br($join);
    }

    /**
     * Drop one rc value `v` (i64) as obj / str / cell. No-op for ''.
     *
     * `$isCell` (an i1, or null) is the array's ELEMENT-HINT answer to "are these
     * slots boxed cells?" — the runtime truth, which outranks the caller's
     * compile-time flavor. A `string[]` param is routinely handed a `vec[cell]`
     * (`array_values(array_keys($assoc))`), and the static flavor then walked
     * tagged words as raw `char*`. Returns the continuation block.
     */
    private function emitDropValue(FunctionDef $fn, Block $b, Value $v, string $flavor, string $tag, ?Value $hint = null): Block
    {
        if ($flavor === '') { return $b; }
        // The static flavor's own op. An ARRAY element — the member the
        // family was missing. Its drop is the repr-driven `__mir_array_release`,
        // which self-guards on the array tag and goes as deep as the element's
        // OWN bits describe it.
        // A nested array whose OWN element flavor the outer type knows —
        // `vec[vec[string]]` releases each element as `vecstr`, which the
        // repr-driven `arr` cannot: the inner buffer's producer stamps no
        // ownership repr, so the repr walk frees it and strands its strings.
        // NON-symmetric on purpose: the inner buffer is co-owned by a plain
        // BUFFER retain ({@see emitRetainValue}), so its elements are given
        // back exactly once, at rc -> 0.
        // `arr<rest>` where <rest> is the element's OWN suffix, at any depth:
        // `arrstr` releases each element as a vecstr, `arrarrstr` as a
        // vecarrstr. One rule, so a third level costs a name and not a branch.
        $name = '__mir_rc_release';
        if ($flavor === 'cell') { $name = '__mir_cell_drop'; }
        elseif ($flavor === 'str') { $name = '__mir_rc_release_str'; }
        elseif ($flavor === 'arr') { $name = '__mir_array_release'; }
        elseif (\str_starts_with($flavor, 'arr')) {
            $rest = \substr($flavor, 3);
            $name = $rest === '' ? '__mir_array_release' : '__mir_array_release_' . $rest;
        }
        if ($hint !== null) {
            $arrOp = \str_starts_with($flavor, 'arr') ? $name : '__mir_array_release';
            return $this->emitElemOpByHint($fn, $b, $v, $hint, $tag,
                '__mir_cell_drop', '__mir_rc_release_str', '__mir_rc_release', $arrOp, $name, $flavor === 'cell');
        }
        if ($flavor === 'cell') { $b->call($name, Type::void(), [$v]); return $b; }
        $b->call($name, Type::void(), [$b->inttoptr($v, Type::ptr())]);
        return $b;
    }

    /**
     * Co-own one rc value `v` (i64) as obj / str / cell — the mirror of
     * {@see emitDropValue}. No-op for ''.
     *
     * Guarded on `v > 0xFFFF`, exactly as {@see emitCellDrop} guards its object
     * payload: a slot whose STATIC element type says obj/string can still hold a
     * bare scalar at runtime (an erased `array<string,bool>` reaching an _obj
     * flavor), and an rc helper on a `1` reads its header at address -7. The
     * release side has always had the same exposure and simply never
     * dereferenced first; the retain does, so it must guard.
     */
    /**
     * One element `$v` of `$arr` gains an owner: by the buffer's ELEMENT HINT
     * (what the slots hold), by its repr bits for an unstamped buffer — the
     * order every release walks them in. Returns the continuation block.
     */
    private function emitRetainByHintOrRepr(FunctionDef $fn, Block $b, Value $v, Value $arr, string $tag): Block
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hint = $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $byHint = $fn->block('rh_hint_' . $tag);
        $byRepr = $fn->block('rh_repr_' . $tag);
        $join = $fn->block('rh_join_' . $tag);
        $b->brIf($b->icmp('ne', $hint, Value::int(Type::i64(), 0)), $byHint, $byRepr);
        $byHint = $this->emitRetainValue($fn, $byHint, $v, 'cell', 'rh' . $tag, $hint);
        $byHint->br($join);
        $byRepr->call('__mir_retain_by_repr', Type::void(),
            [$v, $byRepr->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK))]);
        $byRepr->br($join);
        return $join;
    }

    private function emitRetainValue(FunctionDef $fn, Block $b, Value $v, string $flavor, string $tag, ?Value $hint = null): Block
    {
        if ($flavor === '') { return $b; }
        $fnName = '__mir_rc_retain';
        if ($flavor === 'cell') { $fnName = '__mir_cell_retain'; }
        elseif ($flavor === 'str') { $fnName = '__mir_rc_retain_str'; }
        elseif ($flavor === 'arr') { $fnName = '__mir_array_retain'; }
        // The mirror of the arr* drop: co-own the nested BUFFER and nothing
        // below it. Its own elements are its own, given back when its rc
        // reaches zero — a deeper retain here would be a +1 per element per
        // retain against a release that only fires once.
        elseif (\str_starts_with($flavor, 'arr')) { $fnName = '__mir_array_retain_buf'; }
        if ($hint !== null) {
            $arrOp = \str_starts_with($flavor, 'arr') ? $fnName : '__mir_array_retain';
            return $this->emitElemOpByHint($fn, $b, $v, $hint, $tag,
                '__mir_cell_retain', '__mir_rc_retain_str', '__mir_rc_retain', $arrOp, $fnName, $flavor === 'cell');
        }
        if ($flavor === 'cell') { $b->call($fnName, Type::void(), [$v]); return $b; }
        $doit = $fn->block('rv_do_' . $tag);
        $skip = $fn->block('rv_skip_' . $tag);
        $b->brIf($b->icmp('ugt', $v, Value::int(Type::i64(), 65535)), $doit, $skip);
        $doit->call($fnName, Type::void(), [$doit->inttoptr($v, Type::ptr())]);
        $doit->br($skip);
        return $skip;
    }

    /**
     * `__mir_drop_by_repr(val, repr)` — drop one element by its runtime repr
     * code (the flags word's element-repr bits, masked but still shifted):
     * STR → string rc, OBJ → object rc (guarded), ARR → nested array release,
     * CELL → tag-dispatch drop. RAW / anything else → no-op. This is how the
     * plain repr-mode release drops an ERASED homogeneous array's elements
     * without a compile-time flavor guess.
     */
    private function emitDropByRepr(): void
    {
        $fn = $this->module->func('__mir_drop_by_repr', Type::void());
        $val = $fn->param(Type::i64(), 'val');
        $repr = $fn->param(Type::i64(), 'repr');
        $e = $fn->block('entry');
        $chkobj = $fn->block('chkobj');
        $chkarr = $fn->block('chkarr');
        $chkcell = $fn->block('chkcell');
        $dostr = $fn->block('dostr');
        $doobj = $fn->block('doobj');
        $doobjr = $fn->block('doobjr');
        $doarr = $fn->block('doarr');
        $docell = $fn->block('docell');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_STR)), $dostr, $chkobj);
        $dostr->call('__mir_rc_release_str', Type::void(), [$dostr->inttoptr($val, Type::ptr())]);
        $dostr->br($done);
        $chkobj->brIf($chkobj->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_OBJ)), $doobj, $chkarr);
        // A raw scalar sentinel (an erased obj slot holding a bare int) has no rc
        // header — guard before the deref, exactly as emitRetainValue does.
        $doobj->brIf($doobj->icmp('ugt', $val, Value::int(Type::i64(), 65535)), $doobjr, $done);
        $doobjr->call('__mir_rc_release', Type::void(), [$doobjr->inttoptr($val, Type::ptr())]);
        $doobjr->br($done);
        $chkarr->brIf($chkarr->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_ARR)), $doarr, $chkcell);
        // __mir_array_release self-guards ARRAY_TAG_MAGIC (safe on a non-array).
        $doarr->call('__mir_array_release', Type::void(), [$doarr->inttoptr($val, Type::ptr())]);
        $doarr->br($done);
        $chkclo = $fn->block('chkclo');
        $doclo = $fn->block('doclo');
        $chkcell->brIf($chkcell->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CELL)), $docell, $chkclo);
        $docell->call('__mir_cell_drop', Type::void(), [$val]);
        $docell->br($done);
        // CLO: a counted closure env; the helper leaves every other word alone.
        $chkclo->brIf($chkclo->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO)), $doclo, $done);
        $doclo->call('__mir_closure_release', Type::void(), [$doclo->inttoptr($val, Type::ptr())]);
        $doclo->br($done);
        $done->retVoid();
    }

    /**
     * i1: the buffer's flags stamp an element shape that owns something — repr
     * bits OR a hint other than the raw scalar ones (INT / FLOAT / BOOL words
     * own nothing, so an int list is not walked on retain, release or COW).
     */
    private function reprOrHintIr(Block $b, Value $flags): Value
    {
        $repr = $b->icmp('ne', $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)), Value::int(Type::i64(), 0));
        $hint = $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $owning = $b->and_(
            $b->icmp('ne', $hint, Value::int(Type::i64(), 0)),
            $b->icmp('ult', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT)));
        return $b->or_($repr, $owning);
    }

    /**
     * `__mir_elem_drop_auto(val, flags)` / `__mir_elem_retain_auto(val, flags)`
     * — one element's count, keyed the way EVERY op on the buffer keys it: by
     * the ELEMENT HINT (what the slots hold, stamped by every builder) and by
     * the repr bits only for an unstamped buffer. The repr-mode walks used the
     * repr bits alone while the flavored ones and a copy's adopt went by the
     * hint, so an `array`-declared property of strings was co-owned by one and
     * released by the other — its elements were never given back.
     */
    private function emitElemAutoOps(): void
    {
        foreach (['drop', 'retain'] as $op) {
            $fn = $this->module->func('__mir_elem_' . $op . '_auto', Type::void());
            $v = $fn->param(Type::i64(), 'val');
            $flags = $fn->param(Type::i64(), 'flags');
            $e = $fn->block('entry');
            $byHint = $fn->block('byhint');
            $byRepr = $fn->block('byrepr');
            $hint = $e->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $e->brIf($e->icmp('ne', $hint, Value::int(Type::i64(), 0)), $byHint, $byRepr);
            $after = $op === 'drop'
                ? $this->emitDropValue($fn, $byHint, $v, 'cell', 'ea', $hint)
                : $this->emitRetainValue($fn, $byHint, $v, 'cell', 'ea', $hint);
            $after->retVoid();
            $byRepr->call('__mir_' . $op . '_by_repr', Type::void(),
                [$v, $byRepr->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK))]);
            $byRepr->retVoid();
        }
    }
    /** `__mir_retain_by_repr(val, repr)` — co-own one element by its repr code,
     *  the exact mirror of {@see emitDropByRepr}. */
    private function emitRetainByRepr(): void
    {
        $fn = $this->module->func('__mir_retain_by_repr', Type::void());
        $val = $fn->param(Type::i64(), 'val');
        $repr = $fn->param(Type::i64(), 'repr');
        $e = $fn->block('entry');
        $chkobj = $fn->block('chkobj');
        $chkarr = $fn->block('chkarr');
        $chkcell = $fn->block('chkcell');
        $dostr = $fn->block('dostr');
        $doobj = $fn->block('doobj');
        $doobjr = $fn->block('doobjr');
        $doarr = $fn->block('doarr');
        $docell = $fn->block('docell');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_STR)), $dostr, $chkobj);
        $dostr->call('__mir_rc_retain_str', Type::void(), [$dostr->inttoptr($val, Type::ptr())]);
        $dostr->br($done);
        $chkobj->brIf($chkobj->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_OBJ)), $doobj, $chkarr);
        $doobj->brIf($doobj->icmp('ugt', $val, Value::int(Type::i64(), 65535)), $doobjr, $done);
        $doobjr->call('__mir_rc_retain', Type::void(), [$doobjr->inttoptr($val, Type::ptr())]);
        $doobjr->br($done);
        $chkarr->brIf($chkarr->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_ARR)), $doarr, $chkcell);
        $doarr->call('__mir_array_retain', Type::void(), [$doarr->inttoptr($val, Type::ptr())]);
        $doarr->br($done);
        $chkclo = $fn->block('chkclo');
        $doclo = $fn->block('doclo');
        $chkcell->brIf($chkcell->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CELL)), $docell, $chkclo);
        $docell->call('__mir_cell_retain', Type::void(), [$val]);
        $docell->br($done);
        // CLO: a counted closure env; the helper leaves every other word alone.
        $chkclo->brIf($chkclo->icmp('eq', $repr, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO)), $doclo, $done);
        $doclo->call('__mir_closure_retain', Type::void(), [$doclo->inttoptr($val, Type::ptr())]);
        $doclo->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_cell_own_alias(v) -> i64` — what `$b = $a` stores when `$a` is a
     * CELL local: a value the destination OWNS, so the `__mir_cell_drop` the
     * release half schedules for it is balanced whatever the tag turns out to
     * be at runtime.
     *
     * An ARRAY is COPIED (eagerly, {@see emitCowVariant}'s force-clone), not
     * retained. php's own model is rc + copy-on-write, and a retain here would
     * be that model — except that the source may be a borrowed `mixed`
     * parameter whose share was never counted, and the first COW through it
     * would then charge the caller's buffer for a reference it never took. The
     * copy gives the destination a fresh rc=1 buffer and touches the source's
     * count not at all. Every other rc'd payload (string, object) is retained,
     * and a scalar is handed back as it is. Cost: one clone per array alias
     * that php would COW lazily — the price of a count nobody was keeping.
     */
    private function emitCellOwnAlias(): void
    {
        $fn = $this->module->func('__mir_cell_own_alias', Type::i64());
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $arr = $fn->block('oa_arr');
        $other = $fn->block('oa_other');
        $istag = $e->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $nib = $e->and_($e->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isArr = $e->and_($istag, $e->icmp('eq', $nib, Value::int(Type::i64(), 7)));
        $e->brIf($isArr, $arr, $other);
        $ap = $arr->inttoptr($arr->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $cp = $arr->call('__mir_array_clone_cell', Type::ptr(), [$ap]);
        $ci = $arr->ptrtoint($cp, Type::i64());
        $arr->ret($arr->or_($arr->and_($ci, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)),
                            Value::int(Type::i64(), MemoryAbi::CELL_ARRAY_TAG_BITS)));
        $other->call('__mir_cell_retain', Type::void(), [$v]);
        $other->ret($v);
    }

    /**
     * `__mir_cell_retain(v)` — the exact mirror of {@see emitCellDrop}: co-own
     * the rc payload NaN-boxed into a cell, with the same tag dispatch and the
     * same guards (enum ordinal / #[Struct] / closure have no rc header and are
     * left alone). Used by the cow variants, which must retain precisely what
     * the matching release variant drops.
     */
    private function emitCellRetain(): void
    {
        $fn = $this->module->func('__mir_cell_retain_slow', Type::void());
        $fn->attrs = 'noinline';
        $v = $fn->param(Type::i64(), 'v');
        $entry = $fn->block('entry');
        $tagged = $fn->block('tagged');
        $chkobj = $fn->block('chkobj');
        $chkarr = $fn->block('chkarr');
        $doarr = $fn->block('doarr');
        $dostr = $fn->block('dostr');
        $doobj = $fn->block('doobj');
        $chkmagic = $fn->block('chkmagic');
        $doret = $fn->block('doret');
        $done = $fn->block('done');

        $istag = $entry->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $entry->brIf($istag, $tagged, $done);

        $nib = $tagged->and_($tagged->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $tagged->brIf($tagged->icmp('eq', $nib, Value::int(Type::i64(), 4)), $dostr, $chkobj);

        $sp = $dostr->inttoptr($dostr->and_($v, Value::int(Type::i64(), 281474976710655)), Type::ptr());
        $dostr->call('__mir_rc_retain_str', Type::void(), [$sp]);
        $dostr->br($done);

        $chkobj->brIf($chkobj->icmp('eq', $nib, Value::int(Type::i64(), 8)), $doobj, $chkarr);
        $op = $doobj->and_($v, Value::int(Type::i64(), 281474976710655));
        $doobj->brIf($doobj->icmp('ugt', $op, Value::int(Type::i64(), 65535)), $chkmagic, $done);
        $opp = $chkmagic->inttoptr($op, Type::ptr());
        $hdr = $chkmagic->load(Type::i64(), $chkmagic->gep(Type::i8(), $opp, [Value::int(Type::i64(), -8)]));
        $doclo = $fn->block('doclo');
        $chkenum = $fn->block('chkenum');
        $chkmagic->brIf($chkmagic->icmp('eq', $hdr, Value::int(Type::i64(), MemoryAbi::RC_TAG_MAGIC)), $doret, $chkenum);
        $chkenum->brIf($chkenum->icmp('eq', $hdr, Value::int(Type::i64(), MemoryAbi::ENUM_TAG_MAGIC)), $done, $doclo);
        $dogen = $fn->block('dogen');
        $docl2 = $fn->block('docl2');
        $gcap = $doclo->load(Type::i64(), $doclo->gep(Type::i8(), $opp, [Value::int(Type::i64(), -24)]));
        $doclo->brIf($doclo->icmp('eq', $gcap, Value::int(Type::i64(), MemoryAbi::GENERATOR_TAG_MAGIC)), $dogen, $docl2);
        $dogen->call('__mir_rc_retain_str', Type::void(), [$opp]);
        $dogen->br($done);
        $docl2->call('__mir_closure_retain', Type::void(), [$opp]);
        $docl2->br($done);
        $doret->call('__mir_rc_retain', Type::void(), [$opp]);
        $doret->br($done);

        $chkref = $fn->block('chkref');
        $doref = $fn->block('doref');
        $chkarr->brIf($chkarr->icmp('eq', $nib, Value::int(Type::i64(), 7)), $doarr, $chkref);
        $ap = $doarr->inttoptr($doarr->and_($v, Value::int(Type::i64(), 281474976710655)), Type::ptr());
        $doarr->call('__mir_array_retain', Type::void(), [$ap]);
        $doarr->br($done);

        $chkbig = $fn->block('chkbig');
        $chkref->brIf($chkref->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF)), $doref, $chkbig);
        $rp = $doref->inttoptr($doref->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $doref->call('__mir_ref_retain', Type::void(), [$rp]);
        $doref->br($done);
        $this->bigintRcArm($fn, $chkbig, $v, $nib, $done, true);

        $done->retVoid();
    }

    /**
     * `__mir_cell_float_free(v)` — free a BIGINT box that NOBODY owns: the count-0
     * box an array READ mints ({@see emitCkeyBoxInt}) once a read-only consumer
     * is done with it. A box something keeps has a count of 1 or more and is
     * left alone, as is every other cell — so it is safe on any borrowed operand.
     */
    private function emitCellFloatFree(): void
    {
        $fn = $this->module->func('__mir_cell_float_free', Type::void());
        $fn->attrs = 'alwaysinline';
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $big = $fn->block('big');
        $free = $fn->block('free');
        $done = $fn->block('done');
        $hdr = $e->lshr($v, Value::int(Type::i64(), 48));
        // header 0xFFF5: a tagged cell whose nibble is BIGINT.
        $e->brIf($e->icmp('eq', $hdr, Value::int(Type::i64(), 0xFFF0 | MemoryAbi::CELL_TAG_BIGINT)), $big, $done);
        $vp = $big->inttoptr($big->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $rcp = $big->gep(Type::i8(), $vp, [Value::int(Type::i64(), MemoryAbi::BIGINT_BOX_RC_OFFSET)]);
        $big->brIf($big->icmp('sle', $big->load(Type::i64(), $rcp), Value::int(Type::i64(), 0)), $free, $done);
        $free->call('free', Type::void(), [$rcp]);
        $free->br($done);
        $done->retVoid();
    }

    /**
     * Tag 5 — a counted BIGINT box ({@see MemoryAbi::CELL_TAG_BIGINT}): the
     * count sits just before the value the payload points at; the last drop
     * frees the box.
     */
    private function bigintRcArm(FunctionDef $fn, Block $chk, Value $v, Value $nib, Block $done, bool $retain): void
    {
        $go = $fn->block($retain ? 'bigret' : 'bigdrop');
        $chk->brIf($chk->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_BIGINT)), $go, $done);
        $vp = $go->inttoptr($go->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $rcp = $go->gep(Type::i8(), $vp, [Value::int(Type::i64(), MemoryAbi::BIGINT_BOX_RC_OFFSET)]);
        $rc = $go->load(Type::i64(), $rcp);
        if ($retain) {
            $go->store($go->add($rc, Value::int(Type::i64(), 1)), $rcp);
            $go->br($done);
            return;
        }
        $rc1 = $go->sub($rc, Value::int(Type::i64(), 1));
        $go->store($rc1, $rcp);
        $free = $fn->block('bigfree');
        $go->brIf($go->icmp('sle', $rc1, Value::int(Type::i64(), 0)), $free, $done);
        $free->call('free', Type::void(), [$rcp]);
        $free->br($done);
    }

    private function emitReleaseVariant(string $symbol, string $valueFlavor, bool $dropAlways = false): void
    {
        // Buffer-only ownership: an `_ownel_` name is the same release — the
        // retain it was paired with no longer takes element refs to give back.
        if (Debug::$rcBufferOnly) { $dropAlways = false; }
        $fn = $this->module->func($symbol, Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $entry = $fn->block('entry');
        $releaseIdx = -1;
        if ($symbol === '__mir_array_release') { $releaseIdx = 35; }
        elseif ($symbol === '__mir_array_release_buf') { $releaseIdx = 36; }
        elseif ($symbol === '__mir_array_release_obj') { $releaseIdx = 37; }
        elseif ($symbol === '__mir_array_release_str') { $releaseIdx = 38; }
        elseif ($symbol === '__mir_array_release_cell') { $releaseIdx = 39; }
        elseif ($symbol === '__mir_array_release_ownel_obj') { $releaseIdx = 40; }
        elseif ($symbol === '__mir_array_release_ownel_str') { $releaseIdx = 41; }
        elseif ($symbol === '__mir_array_release_ownel_cell') { $releaseIdx = 42; }
        $this->profCounter($entry, 32);
        $cont = $fn->block('cont');
        $skipNull = $fn->block('skip_null');
        $addrChk = $fn->block('addr_chk');
        $bail = $fn->block('bail');
        $dec = $fn->block('dec');
        $free = $fn->block('free');
        $keep = $dropAlways ? null : $fn->block('keep');

        $entry->brIf($entry->icmp('eq', $arr, Value::null()), $skipNull, $addrChk);
        $skipNull->retVoid();
        // A raw array buffer must be a real heap/static address. During
        // self-host lowering an erased empty-array default can transiently
        // appear as the small sentinel 0x20; never form arr-8 from such a
        // value. Valid allocations and compiler globals are far above this
        // range on the supported 64-bit targets.
        $ai = $addrChk->ptrtoint($arr, Type::i64());
        $addrChk->brIf($addrChk->icmp('ule', $ai, Value::int(Type::i64(), 65535)), $skipNull, $cont);

        $tag = $cont->load(Type::i64(), $cont->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::RC_TAG_OFFSET)]));
        $cont->brIf($cont->icmp('eq', $tag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_MAGIC)), $dec, $bail);
        $bail->retVoid();

        $rcAddr = $dec->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_RC_OFFSET)]);
        $cur = $dec->load(Type::i64(), $rcAddr);
        if (Debug::$verify || Debug::$refQuarantine) {
            $ok = $fn->block('rc_ok');
            $bad = $fn->block('rc_bad');
            $dec->brIf($dec->icmp('sle', $cur, Value::int(Type::i64(), 0)), $bad, $ok);
            $fmt = $this->module->anonString(
                "[VERIFY] array_release: rc <= 0 (double release / UAF) arr=%p rc=%lld\n"
            );
            $bad->call('dprintf', Type::i32(), [Value::int(Type::i32(), 2), $fmt, $arr, $cur], null, '(i32, ptr, ...)');
            $bad->call('abort', Type::void(), []);
            $bad->unreachable();
            $dec = $ok;
            $rcAddr = $dec->gep(Type::i8(), $arr, [Value::int(Type::i64(), MemoryAbi::ARRAY_RC_OFFSET)]);
            $cur = $dec->load(Type::i64(), $rcAddr);
        }
        $next = $dec->sub($cur, Value::int(Type::i64(), 1));
        $this->profCounter($dec, 34);
        if ($releaseIdx >= 0) { $this->profCounter($dec, $releaseIdx); }
        $dec->store($next, $rcAddr);
        if (Debug::$arrRcTrace) {
            // Per-BUFFER rc history. Every predicate on the token path has been
            // read, twice wrongly; what was never observed is the rc of ONE
            // buffer over its life. `len` identifies it (the token array is the
            // one whose length is the token count) and the flavor names which
            // release ran, so an unbalanced pair is read off directly instead of
            // inferred from a whole-program counter.
            $tlen = $dec->load(Type::i64(), $arr);
            $tf = $this->module->anonString("[ARC] rel %-18s arr=%p len=%lld rc=%lld fn=%s\n");
            $tn = $this->module->anonString($symbol);
            $tcaller = $dec->call('__mir_bt_top', Type::ptr(), []);
            $dec->call('dprintf', Type::i32(),
                [Value::int(Type::i32(), 2), $tf, $tn, $arr, $tlen, $next, $tcaller], null, '(i32, ptr, ...)');
        }
        // `$dec` dominates every block below, so the symmetric variants can use
        // this i1 again at the reclaim gate.
        $isZero = $dec->icmp('sle', $next, Value::int(Type::i64(), 0));
        if ($keep !== null) {
            $dec->brIf($isZero, $free, $keep);
            $keep->retVoid();
        } else {
            // SYMMETRIC: the element walk runs on every release (it undoes this
            // reference's retain); only the BUFFER reclaim stays at rc → 0.
            $dec->br($free);
        }

        // ── free path: drop elements (mode-driven), then free buffer ──
        $freeb = $fn->block('freeb');
        $len = $free->load(Type::i64(), $arr);
        $flags = $free->load(Type::i64(), $this->hdr($free, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $isH = $free->icmp('ne', $this->hashedBit($free, $flags), Value::int(Type::i64(), 0));
        $iSlot = $free->alloca(Type::i64(), 'di');
        $free->store(Value::int(Type::i64(), 0), $iSlot);

        // 'repr' mode (the plain __mir_array_release): the element repr is read
        // from the flags word at runtime — bits set ⇒ elements are boxed cells,
        // dropped by tag dispatch (__mir_cell_drop). Bits clear ⇒ raw scalars,
        // nothing to drop. This is how an ERASED array (typed vec[unknown] at
        // every static site) still frees its elements: the array records its own
        // repr, independent of which alias releases it.
        $repr = ($valueFlavor === 'repr');
        $reprBits = $repr ? $free->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)) : null;
        $hasCells = $repr ? $this->reprOrHintIr($free, $flags) : null;
        // The runtime element hint outranks the static flavor — the mirror of
        // the retain side, and it MUST stay the mirror.
        $elemHint = $this->ownedElemHint($free, $flags, $valueFlavor);

        $hhead = $fn->block('hhead');
        if ($valueFlavor === '') {
            // PACKED scalar: nothing to drop → straight to free. HASHED: drop keys.
            $free->brIf($isH, $hhead, $freeb);
        } elseif ($repr) {
            // PACKED: walk slots only when a repr is stamped. HASHED: always walk
            // keys; the per-value drop below is gated on the repr.
            $phead = $fn->block('phead');
            $pbody = $fn->block('pbody');
            $pgate = $fn->block('pgate');
            $free->brIf($isH, $hhead, $pgate);
            $pgate->brIf($hasCells, $phead, $freeb);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $freeb, $pbody);
            $pv = $pbody->load(Type::i64(), $this->packedSlot($pbody, $arr, $pi));
            $pbody->call('__mir_elem_drop_auto', Type::void(), [$pv, $flags]);
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        } else {
            // PACKED: drop each value. HASHED: drop keys + values.
            $phead = $fn->block('phead');
            $pbody = $fn->block('pbody');
            $free->brIf($isH, $hhead, $phead);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $freeb, $pbody);
            $pv = $pbody->load(Type::i64(), $this->packedSlot($pbody, $arr, $pi));
            $pbody = $this->emitDropValue($fn, $pbody, $pv, $valueFlavor, 'dp', $elemHint);
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        }

        // HASHED walk: drop string keys (always) + values (if flavor).
        // A TOMBSTONE (KIND_DELETED) entry is skipped entirely — its key/value
        // were abandoned at unset (the pre-existing Stage-3 leak), so dropping
        // them here would be a double-free (compaction may already have run) or
        // an rc drop of an overwritten slot.
        $hbody = $fn->block('hbody');
        $hlive = $fn->block('hlive');
        $hkey  = $fn->block('hkey');
        $hval  = $fn->block('hval');
        $hskip = $fn->block('hskip');
        $hadv  = $fn->block('hadv');
        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $freeb, $hbody);
        $kind = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hbody->brIf($hbody->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hskip, $hlive);
        $hskip->br($hadv);
        $hlive->brIf($hlive->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hkey, $hval);
        $kp = $hkey->load(Type::ptr(), $this->entryAddr($hkey, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hkey->call('__mir_rc_release_s', Type::void(), [$kp]);
        $hkey->br($hval);
        if ($repr) {
            $hvdrop = $fn->block('hvdrop');
            $hval->brIf($hasCells, $hvdrop, $hadv);
            $vv = $hvdrop->load(Type::i64(), $this->entryAddr($hvdrop, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
            $hvdrop->call('__mir_elem_drop_auto', Type::void(), [$vv, $flags]);
            $hvdrop->br($hadv);
        } else {
            if ($valueFlavor !== '') {
                $vv = $hval->load(Type::i64(), $this->entryAddr($hval, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
                $hval = $this->emitDropValue($fn, $hval, $vv, $valueFlavor, 'dh', $elemHint);
            }
            $hval->br($hadv);
        }
        $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hadv->br($hhead);

        // A symmetric variant reaches `freeb` on every release — the elements
        // are already dropped; the buffer itself dies only at rc → 0.
        if ($dropAlways) {
            $reclaim = $fn->block('reclaim');
            $stillLive = $fn->block('still_live');
            $freeb->brIf($isZero, $reclaim, $stillLive);
            $stillLive->retVoid();
            $freeb = $reclaim;
        }

        // Free the hashed bucket side-array if present. A PACKED buffer has none:
        // the same word is its head gap there.
        $bflags = $freeb->load(Type::i64(), $this->hdr($freeb, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $bptr = $freeb->select($this->isPackedIr($freeb, $bflags), Value::null(),
            $freeb->load(Type::ptr(), $this->hdr($freeb, $arr, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET)));
        $hasBuckets = $fn->block('has_buckets');
        $doFree = $fn->block('do_free');
        $freeb->brIf($freeb->icmp('ne', $bptr, Value::null()), $hasBuckets, $doFree);
        $this->poolFree($hasBuckets, $bptr);
        $this->profCounter($hasBuckets, 29);
        $hasBuckets->br($doFree);
        // Free the block (ptr-8 less the head gap), not the data ptr.
        $base = $this->blockBase($doFree, $arr);
        $this->profCounter($doFree, 26);
        if (Debug::$arrRcTrace) {
            // DEATH — the only point a heap buffer is actually reclaimed.
            // Inferring it from `a release that landed at rc <= 0` is not the
            // same statement: a symmetric variant reaches this block on every
            // release and returns early above unless the count really hit
            // zero, so the inference over-reports deaths in one direction and
            // misses the collector's frees in the other. With the line, ALIVE
            // in the balance means alive.
            $ff = $this->module->anonString("[ARC] free arr=%p fn=%s\n");
            $fc = $doFree->call('__mir_bt_top', Type::ptr(), []);
            $doFree->call('dprintf', Type::i32(),
                [Value::int(Type::i32(), 2), $ff, $arr, $fc], null, '(i32, ptr, ...)');
        }
        if (Debug::$refQuarantine) {
            $doFree->call('__mir_arrq_check', Type::void(), []);
            $poison = Value::int(Type::i64(), -2401053088876216593);
            $doFree->store($poison, $arr);
            $doFree->store($poison, $this->hdr($doFree, $arr, MemoryAbi::ARRAY_RC_OFFSET));
            $doFree->call('__mir_arrq_push', Type::void(), [$arr]);
        } else {
            $this->poolFree($doFree, $base);
        }
        $doFree->retVoid();
    }

    /**
     * `__mir_array_is_hashed(arr) -> i64` — 1 if HASHED, 0 if PACKED or
     * NULL. (Stage 1 uses only flags bit 0, so flags != 0 == HASHED.)
     */
    private function emitIsHashed(): void
    {
        $fn = $this->module->func('__mir_array_is_hashed', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $z = $fn->block('z');
        $chk = $fn->block('chk');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $z->ret(Value::int(Type::i64(), 0));
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $chk->ret($chk->zext($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), Type::i64()));
    }

    /**
     * `__mir_array_get_int(arr, idx) -> i64`. PACKED: bounds-checked
     * slot load. HASHED: linear scan for a KIND_INT entry with key==idx.
     * Miss / NULL / OOB → 0.
     *
     * Two bodies on purpose. The packed path is ~10 instructions and sits in
     * every `$a[$i]` loop; with the hashed scan (two allocas, a loop) in the
     * same function the inliner passed on it and every typed vec read paid a
     * CALL — 36% of a table-driven crc32. Alone it inlines at -O2.
     */
    private function emitGetInt(): void
    {
        $fn = $this->module->func('__mir_array_get_int', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $retzero = $fn->block('retzero');
        $chk = $fn->block('chk');
        $packed = $fn->block('packed');
        $pload = $fn->block('pload');
        $hashed = $fn->block('hashed');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $retzero, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);

        // PACKED: idx in [0,len) ?
        $oobLo = $packed->icmp('slt', $idx, Value::int(Type::i64(), 0));
        $oobHi = $packed->icmp('sge', $idx, $len);
        $packed->brIf($packed->or_($oobLo, $oobHi), $retzero, $pload);
        $pload->ret($pload->load(Type::i64(), $this->packedSlot($pload, $arr, $idx)));
        $hashed->ret($hashed->call('__mir_array_get_int_hashed', Type::i64(), [$arr, $idx, $len]));
        $retzero->ret(Value::int(Type::i64(), 0));
        $this->emitGetIntHashed();
    }

    /** The HASHED half of {@see emitGetInt}: index lookup, else a linear scan. */
    private function emitGetIntHashed(): void
    {
        $fn = $this->module->func('__mir_array_get_int_hashed', Type::i64());
        // Kept OUT of the packed body: inlined back in, the bottom-up inliner
        // put get_int at cost 260 against a 225 threshold and no caller got it.
        $fn->attrs = 'noinline';
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $len = $fn->param(Type::i64(), 'len');
        $doidx = $fn->block('entry');
        $retzero = $fn->block('retzero');
        $chkmiss = $fn->block('chkmiss');
        $idxhit = $fn->block('idxhit');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $iSlot = $doidx->alloca(Type::i64(), 'i');
        $rSlot = $doidx->alloca(Type::i64(), 'r');
        $doidx->store(Value::int(Type::i64(), 0), $iSlot);

        // HASHED index fast path: -2 → linear, -1 → miss, else hit.
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $idx, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $head, $chkmiss);
        $chkmiss->brIf($chkmiss->icmp('eq', $chkmiss->load(Type::i64(), $rSlot), Value::int(Type::i64(), -1)), $retzero, $idxhit);
        $ij = $idxhit->load(Type::i64(), $rSlot);
        $idxhit->ret($idxhit->load(Type::i64(), $this->entryAddr($idxhit, $arr, $ij, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET)));

        // HASHED linear scan for int key.
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $retzero, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $k = $kok->load(Type::i64(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $k, $idx), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($hit->load(Type::i64(), $this->entryAddr($hit, $arr, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET)));
        $retzero->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_get_str(arr, key) -> i64`. PACKED has no string keys
     * → 0. HASHED: linear strcmp scan. Miss / NULL → 0.
     */
    private function emitGetStr(): void
    {
        $fn = $this->module->func('__mir_array_get_str', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $retzero = $fn->block('retzero');
        $chk = $fn->block('chk');
        $gate = $fn->block('gate');
        $doidx = $fn->block('doidx');
        $chkmiss = $fn->block('chkmiss');
        $idxhit = $fn->block('idxhit');
        $preh = $fn->block('preh');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $hpre = $fn->block('hpre');
        $cmp = $fn->block('cmp');
        $next = $fn->block('next');
        $hit = $fn->block('hit');

        // A canonical int-string key reads the INT key, as `isset` / `??` do
        // ({@see emitLookupStr}); a miss there still probes the string spelling.
        $canonInt = $fn->block('canon_int');
        $canonHit = $fn->block('canon_hit');
        $fb = $fn->block('first_byte');
        $outSlot = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $retzero, $fb);
        $this->canonKeyProbe($fn, $fb, $key, $haveHash, $outSlot, $canonInt, $chk);
        $cmiss = Value::global(Type::ptr(), MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL);
        $ci = $canonInt->call('__mir_array_lookup_int', Type::ptr(), [$arr, $canonInt->load(Type::i64(), $outSlot)]);
        $canonInt->brIf($canonInt->icmp('ne', $ci, $cmiss), $canonHit, $chk);
        $canonHit->ret($canonHit->load(Type::i64(), $ci));
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $effSlot = $chk->alloca(Type::i64(), 'effh');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('eq', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $retzero, $gate);

        // Index fast path: a null key never matches; else find returns -2
        // (small map → linear scan), -1 (miss), or the entry index (hit).
        $gate->brIf($gate->icmp('eq', $key, Value::null()), $retzero, $doidx);
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key, Value::int(Type::i64(), 0), $hash, $haveHash]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $preh, $chkmiss);
        $chkmiss->brIf($chkmiss->icmp('eq', $chkmiss->load(Type::i64(), $rSlot), Value::int(Type::i64(), -1)), $retzero, $idxhit);
        $ij = $idxhit->load(Type::i64(), $rSlot);
        $idxhit->ret($idxhit->load(Type::i64(), $this->entryAddr($idxhit, $arr, $ij, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET)));

        $preh->store($this->scanProbeHash($preh, $key, $hash, $haveHash), $effSlot);
        $preh->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $retzero, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $hpre);
        $this->hashPrefilter($hpre, $tk, $effSlot, $cmp, $next);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($hit->load(Type::i64(), $this->entryAddr($hit, $arr, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET)));
        $retzero->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_alloc_hashed(cap) -> ptr` — allocate an array that is ALREADY
     * hashed, with room for `cap` entries. Header zeroed, capacity set, rc = 1,
     * flags = HASHED, no bucket index yet (built lazily, exactly as after a
     * promote).
     *
     * A literal whose keys are string CONSTANTS (`["id" => …, "name" => …]`)
     * knows its shape at compile time, but was built packed and then promoted by
     * its first `set_str` — a second allocation, a copy of everything inserted so
     * far, and a free, on every construction. Allocating hashed up front lands in
     * the identical end state with one allocation. {@see emitPromote} stays the
     * path for an array that only turns out to need hashing at runtime.
     */
    private function emitAllocHashed(): void
    {
        $fn = $this->module->func('__mir_array_alloc_hashed', Type::ptr());
        $capIn = $fn->param(Type::i64(), 'cap');
        $b = $fn->block('entry');
        // Match promote's floor of 4 so a small literal has the same headroom.
        $neg = $b->icmp('slt', $capIn, Value::int(Type::i64(), 4));
        $cap = $b->select($neg, Value::int(Type::i64(), 4), $capIn);
        $bytes = $b->add(
            $b->mul($cap, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $arr = $b->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]);
        $b->call('memset', Type::ptr(), [
            $arr,
            Value::int(Type::i32(), 0),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        ]);
        $b->store($cap, $this->hdr($b, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $b->store(Value::int(Type::i64(), 1), $this->hdr($b, $arr, MemoryAbi::ARRAY_RC_OFFSET));
        $b->store(
            Value::int(Type::i64(), MemoryAbi::ARRAY_FLAG_HASHED),
            $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET),
        );
        $b->ret($arr);
    }

    /**
     * `__mir_array_promote(arr) -> ptr` — PACKED → HASHED. Allocate a
     * fresh hashed buffer, copy each packed value v at index k as an
     * int-keyed entry {KIND_INT, k, v}, preserve len / rc / next_int,
     * free the old packed base, return the new buffer. Caller must hold
     * a non-shared (rc==1) PACKED buffer (set_str cows first).
     */
    private function emitPromote(): void
    {
        $fn = $this->module->func('__mir_array_promote', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $done = $fn->block('done');

        $len = $e->load(Type::i64(), $arr);
        $rc = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_RC_OFFSET));
        $min = Value::int(Type::i64(), 4);
        $newcap = $e->select($e->icmp('slt', $len, $min), $min, $len);
        $bytes = $e->add(
            $e->mul($newcap, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        // An arena PACKED source stays arena after promotion (still confined) —
        // allocate the hashed buffer from the arena and DON'T free the old
        // (arena-abandoned; bulk-freed at scope exit). Detect via the source tag.
        if (Debug::$arenaArrays) {
            $pa = $fn->block('promote_arena');
            $ph = $fn->block('promote_heap');
            $pd = $fn->block('promote_alloced');
            $nuSlot = $e->alloca(Type::ptr(), 'nu_slot');
            $ptag = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::RC_TAG_OFFSET));
            $e->brIf($e->icmp('eq', $ptag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_ARENA)), $pa, $ph);
            $pa->store($pa->call('__mir_alloc_array_tagged_arena', Type::ptr(), [$bytes]), $nuSlot);
            $pa->br($pd);
            $ph->store($ph->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]), $nuSlot);
            $ph->br($pd);
            $nu = $pd->load(Type::ptr(), $nuSlot);
            $e = $pd;
        } else {
            $nu = $e->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]);
        }
        $e->call('memset', Type::ptr(), [$nu, Value::int(Type::i32(), 0), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE)]);
        $e->store($len, $nu);
        $e->store($newcap, $this->hdr($e, $nu, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $e->store($len, $this->hdr($e, $nu, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $e->store($rc, $this->hdr($e, $nu, MemoryAbi::ARRAY_RC_OFFSET));
        // Carry the source's element-repr AND element-kind-hint bits across the
        // packed→hashed promote (OR them onto HASHED) — else a stamped erased
        // array loses its repr on the first string-keyed insert and its release
        // stops dropping, and a reader loses the shape it decodes by.
        $srcFlags = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        // …and the internal pointer: promotion keeps every entry at its index.
        $srcRepr = $e->and_($srcFlags, Value::int(Type::i64(),
            MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK | MemoryAbi::ARRAY_PTR_FIELD_MASK));
        $e->store($e->or_($srcRepr, Value::int(Type::i64(), MemoryAbi::ARRAY_FLAG_HASHED)), $this->hdr($e, $nu, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $iSlot = $e->alloca(Type::i64(), 'i');
        $e->store(Value::int(Type::i64(), 0), $iSlot);
        $e->br($head);

        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $done, $body);
        $pv = $body->load(Type::i64(), $this->packedSlot($body, $arr, $i));
        $body->store(Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), $this->entryAddr($body, $nu, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->store($i, $this->entryAddr($body, $nu, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $body->store($pv, $this->entryAddr($body, $nu, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $body->store($body->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $body->br($head);

        if (Debug::$arenaArrays) {
            // Never free() an arena base — the arena owns it. Skip on the
            // arena tag; the old buffer is abandoned until scope-exit reset.
            $skip = $fn->block('promote_skipfree');
            $dofree = $fn->block('promote_dofree');
            $dtag = $done->load(Type::i64(), $this->hdr($done, $arr, MemoryAbi::RC_TAG_OFFSET));
            $done->brIf($done->icmp('eq', $dtag, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_ARENA)), $skip, $dofree);
            $base = $this->blockBase($dofree, $arr);
            $this->profCounter($dofree, 26);
            $this->poolFree($dofree, $base);
            $dofree->br($skip);
            $skip->ret($nu);
            return;
        }
        $base = $this->blockBase($done, $arr);
        // `array_reclaim`: the packed buffer is freed HERE, not by a release —
        // uncounted, every sparse-key write read as one leaked array.
        $this->profCounter($done, 26);
        if (Debug::$arrRcTrace) {
            $ff = $this->module->anonString("[ARC] free arr=%p fn=%s\n");
            $fc = $done->call('__mir_bt_top', Type::ptr(), []);
            $done->call('dprintf', Type::i32(),
                [Value::int(Type::i32(), 2), $ff, $arr, $fc], null, '(i32, ptr, ...)');
        }
        if (Debug::$refQuarantine) {
            $done->call('__mir_arrq_check', Type::void(), []);
            $poison = Value::int(Type::i64(), -2401053088876216593);
            $done->store($poison, $arr);
            $done->store($poison, $this->hdr($done, $arr, MemoryAbi::ARRAY_RC_OFFSET));
            $done->call('__mir_arrq_push', Type::void(), [$arr]);
        } else {
            $this->poolFree($done, $base);
        }
        $done->ret($nu);
    }

    /**
     * `__mir_array_deimmortal(arr) -> ptr` — the immortal empty-array singleton
     * (rc saturated to {@see MemoryAbi::IMMORTAL_ARRAY_RC}) is never malloc'd, so
     * any in-place mutator that frees / reallocs / promotes it would corrupt a
     * value shared by every empty `[]` in the program (or abort in libmalloc).
     * The singleton is always empty, so "separating" it is just a fresh
     * `alloc(0)`; a constant literal (also immortal) is copied. Called at the entry of every
     * in-place mutator ({@see emitSetInt} / {@see emitSetStr} / {@see emitUnshift})
     * so their result — which the caller stores back into the slot — is a private
     * rc=1 buffer while the singleton stays pristine. Real arrays (rc far below
     * the sentinel) pass straight through. Emitted only under
     * {@see \Compile\Debug::$emptyArraySingleton}.
     *
     * A NULL arr also returns a fresh `alloc(0)` — an int-keyed nested auto-viv
     * `$a[0][1]=v` reads the missing `$a[0]` as null, and set_int would else
     * dereference null (crash at flags@32). set_str already auto-allocates from
     * null; this gives set_int / unshift the same null-safety.
     */
    private function emitDeimmortal(): void
    {
        $fn = $this->module->func('__mir_array_deimmortal', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $fresh = $fn->block('fresh');
        $keep = $fn->block('keep');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $fresh, $chk);
        $rc = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_RC_OFFSET));
        $imm = $fn->block('imm');
        $dup = $fn->block('dup');
        $chk->brIf(
            $chk->icmp('sgt', $rc, Value::int(Type::i64(), 1 << 61)),
            $imm,
            $keep,
        );
        // A CONSTANT literal is immortal too ({@see EmitLlvmArrays::immortalLitPtr})
        // and not empty: separating it is a copy, not a fresh empty buffer.
        $imm->brIf($imm->icmp('eq', $imm->load(Type::i64(), $arr), Value::int(Type::i64(), 0)), $fresh, $dup);
        $dup->ret($dup->call('__mir_array_copy', Type::ptr(), [$arr]));
        $fresh->ret($fresh->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]));
        $keep->ret($arr);
    }

    /**
     * `__mir_array_set_int(arr, idx, val) -> ptr`. PACKED: in-bounds
     * overwrite, or append-at-len with grow, or (sparse idx > len)
     * promote to HASHED then int-insert. HASHED: int-keyed insert.
     * Returns the (possibly relocated / promoted) buffer.
     */
    private function emitSetInt(): void
    {
        $fn = $this->module->func('__mir_array_set_int', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $val = $fn->param(Type::i64(), 'val');
        $e = $fn->block('entry');
        $packed = $fn->block('packed');
        $inb = $fn->block('inbounds');
        $atlen = $fn->block('at_len');
        $append = $fn->block('p_append');
        $grow = $fn->block('p_grow');
        $store = $fn->block('p_store');
        $sparse = $fn->block('sparse');
        $hashed = $fn->block('hashed');

        $arrSlot = $e->alloca(Type::ptr(), 'arr_slot');
        if (Debug::$emptyArraySingleton) { $arr = $e->call('__mir_array_deimmortal', Type::ptr(), [$arr]); }
        $e->store($arr, $arrSlot);
        // No index drop here: a PACKED array never carries an index, a HASHED
        // update keeps the entry set's shape, and the hashed append maintains
        // the index incrementally (index_add) — see emitHashedIntInsert.
        $flags = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $e->brIf($e->icmp('ne', $this->hashedBit($e, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);

        // PACKED
        $len = $packed->load(Type::i64(), $arr);
        // BOTH ends: a NEGATIVE index is a legal PHP key (`$a[-3] = x`), and a
        // bare `idx < len` is true for it — packedSlot would then store BEFORE
        // the buffer, over the header (len/cap/flags), and count() read garbage.
        // The read/isset/unset paths already test both ends; this one did not.
        // Out of range (either way) falls through to at_len → sparse → promote,
        // and the hashed path keys a negative index like any other int.
        $inRange = $packed->and_(
            $packed->icmp('sge', $idx, Value::int(Type::i64(), 0)),
            $packed->icmp('slt', $idx, $len),
        );
        $packed->brIf($inRange, $inb, $atlen);
        $inb->store($val, $this->packedSlot($inb, $arr, $idx));
        $inb->ret($arr);
        // idx >= len: append iff idx == len, else sparse-promote
        $atlen->brIf($atlen->icmp('eq', $idx, $len), $append, $sparse);
        // append: grow if full
        $cap = $append->load(Type::i64(), $this->hdr($append, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $append->brIf($append->icmp('sge', $len, $cap), $grow, $store);
        $double = $grow->mul($cap, Value::int(Type::i64(), 2));
        $newcap = $grow->select($grow->icmp('slt', $double, Value::int(Type::i64(), 4)), Value::int(Type::i64(), 4), $double);
        $newBytes = $grow->add($grow->mul($newcap, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE));
        $reloc = $grow->call('__mir_realloc_tagged', Type::ptr(), [$arr, $newBytes]);
        $grow->store($newcap, $this->hdr($grow, $reloc, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $grow->store($reloc, $arrSlot);
        $grow->br($store);
        $buf = $store->load(Type::ptr(), $arrSlot);
        $store->store($val, $this->packedSlot($store, $buf, $len));
        $nl = $store->add($len, Value::int(Type::i64(), 1));
        $store->store($nl, $buf);
        $store->store($nl, $this->hdr($store, $buf, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $store->ret($buf);
        // sparse: promote then int-insert via hashed path
        $prom = $sparse->call('__mir_array_promote', Type::ptr(), [$arr]);
        $sparse->store($prom, $arrSlot);
        $sparse->br($hashed);

        $this->emitHashedIntInsert($fn, $hashed, $arrSlot, $idx, $val);
    }

    /**
     * Shared HASHED int-keyed insert tail: update on key hit, else
     * append a {KIND_INT, idx, val} entry (grow on full). `arrSlot`
     * holds the current hashed buffer. Terminates the function.
     */
    private function emitHashedIntInsert(FunctionDef $fn, \Codegen\Llvm\Block $head0, Value $arrSlot, Value $idx, Value $val): void
    {
        $iSlot = $head0->alloca(Type::i64(), 'hi');
        $head0->store(Value::int(Type::i64(), 0), $iSlot);
        $head = $fn->block($this->host->rtFreshLabel('hi_head'));
        $body = $fn->block($this->host->rtFreshLabel('hi_body'));
        $kok = $fn->block($this->host->rtFreshLabel('hi_kok'));
        $upd = $fn->block($this->host->rtFreshLabel('hi_upd'));
        $next = $fn->block($this->host->rtFreshLabel('hi_next'));
        $app = $fn->block($this->host->rtFreshLabel('hi_app'));
        $grow = $fn->block($this->host->rtFreshLabel('hi_grow'));
        $store = $fn->block($this->host->rtFreshLabel('hi_store'));
        // Fast append (zend_hash_index_add_new style): a key at/above next_int is
        // guaranteed absent (next_int = 1 + the max int key ever inserted), so
        // skip the O(n) existence scan and append directly — this is what makes a
        // sparse-int build (array_filter, increasing-key fill) O(n) not O(n²). A
        // lower key may already exist → bucket-index locate (-2 small → linear
        // scan; -1 absent → append; hit → update in place, index untouched).
        $ihx = $fn->block($this->host->rtFreshLabel('hi_ihx'));
        $ihr = $fn->block($this->host->rtFreshLabel('hi_ihr'));
        $ihu = $fn->block($this->host->rtFreshLabel('hi_ihu'));
        $cur0 = $head0->load(Type::ptr(), $arrSlot);
        $ni0 = $head0->load(Type::i64(), $this->hdr($head0, $cur0, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $head0->brIf($head0->icmp('sge', $idx, $ni0), $app, $ihx);
        $rfH = $ihx->call('__mir_array_index_find', Type::i64(),
            [$cur0, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $idx,
             Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $ihx->brIf($ihx->icmp('eq', $rfH, Value::int(Type::i64(), -2)), $head, $ihr);
        $ihr->brIf($ihr->icmp('slt', $rfH, Value::int(Type::i64(), 0)), $app, $ihu);
        $ihu->store($val, $this->entryAddr($ihu, $cur0, $rfH, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $ihu->ret($cur0);

        $cur = $head->load(Type::ptr(), $arrSlot);
        $len = $head->load(Type::i64(), $cur);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $app, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $cur, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $k = $kok->load(Type::i64(), $this->entryAddr($kok, $cur, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $k, $idx), $upd, $next);
        $upd->store($val, $this->entryAddr($upd, $cur, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $upd->ret($cur);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);

        // append — reached from the linear-scan end ($head) AND the fast-append
        // early-out (head0, which bypasses $head), so load cur/len fresh from
        // arrSlot rather than reusing $head's SSA values (which don't dominate
        // the early-out edge).
        $acur = $app->load(Type::ptr(), $arrSlot);
        $alen = $app->load(Type::i64(), $acur);
        $cap = $app->load(Type::i64(), $this->hdr($app, $acur, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $this->emitAppendCompactGate($fn, $app, $grow, $store, $acur, $alen, $cap, 'hi');
        $double = $grow->mul($cap, Value::int(Type::i64(), 2));
        $newcap = $grow->select($grow->icmp('slt', $double, Value::int(Type::i64(), 4)), Value::int(Type::i64(), 4), $double);
        $newBytes = $grow->add($grow->mul($newcap, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE));
        $reloc = $grow->call('__mir_realloc_tagged', Type::ptr(), [$acur, $newBytes]);
        $grow->store($newcap, $this->hdr($grow, $reloc, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $grow->store($reloc, $arrSlot);
        $grow->br($store);
        $buf = $store->load(Type::ptr(), $arrSlot);
        $blen = $store->load(Type::i64(), $buf);
        $store->store(Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $store->store($idx, $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $store->store($val, $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $store->store($store->add($blen, Value::int(Type::i64(), 1)), $buf);
        // Maintain next_int = max(next_int, idx+1) so the fast-append early-out
        // above stays correct for the following inserts.
        $ni = $store->load(Type::i64(), $this->hdr($store, $buf, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $cand = $store->add($idx, Value::int(Type::i64(), 1));
        $newni = $store->select($store->icmp('sgt', $cand, $ni), $cand, $ni);
        $store->store($newni, $this->hdr($store, $buf, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        // Maintain the bucket index incrementally, like set_str's append (no-op
        // when no index is built; drops past load factor for a bigger rebuild).
        $store->call('__mir_array_index_add', Type::void(), [$buf, $blen]);
        $store->ret($buf);
    }

    /**
     * `__mir_array_set_str(arr, key, val) -> ptr`. PACKED is promoted to
     * HASHED first. HASHED: locate the key via the bucket index (O(1) on a
     * large map; linear scan below {@see INDEX_THRESHOLD}); update in place on
     * a hit (index stays valid — no drop), else append a {KIND_STRING, key,
     * val} entry (grow on full) and invalidate the index (shape changed),
     * co-owning the key (guarded retain — immortal keys no-op). Returns the
     * buffer.
     *
     * The index is dropped ONLY on append, not on every set — an update keeps
     * the entry set's shape, so 3M updates over a stable key set stay O(1)
     * each instead of an O(n) linear scan (the assoc hot-path fix).
     */
    private function emitSetStr(): void
    {
        $fn = $this->module->func('__mir_array_set_str', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $val = $fn->param(Type::i64(), 'val');
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $maybeProm = $fn->block('maybe_promote');
        $doProm = $fn->block('do_promote');
        $idxtry = $fn->block('s_idxtry');
        $idxchk = $fn->block('s_idxchk');
        $idxupd = $fn->block('s_idxupd');
        $preh = $fn->block('s_preh');
        $head = $fn->block('s_head');
        $body = $fn->block('s_body');
        $kok = $fn->block('s_kok');
        $hpre = $fn->block('s_hpre');
        $cmp = $fn->block('s_cmp');
        $upd = $fn->block('s_upd');
        $next = $fn->block('s_next');
        $app = $fn->block('s_app');
        $grow = $fn->block('s_grow');
        $store = $fn->block('s_store');

        $fresh = $fn->block('s_fresh');
        $chk = $fn->block('s_chk');
        $arrSlot = $e->alloca(Type::ptr(), 'arr_slot');
        $iSlot = $e->alloca(Type::i64(), 'i');
        $rSlot = $e->alloca(Type::i64(), 'r');
        $effSlot = $e->alloca(Type::i64(), 'effh');
        if (Debug::$emptyArraySingleton) { $arr = $e->call('__mir_array_deimmortal', Type::ptr(), [$arr]); }
        $e->store($arr, $arrSlot);
        $e->store(Value::int(Type::i64(), 0), $iSlot);
        // NULL-safe: a null arr (lazy dynprop bag) allocates a fresh packed
        // array first, so set_str doubles as the from-scratch builder.
        $sProbe = $fn->block('s_probe');
        $sCanon = $fn->block('s_canon_int');
        $sOut = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $fresh, $sProbe);
        $f = $fresh->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $fresh->store($f, $arrSlot);
        $fresh->br($sProbe);
        // php stores a canonical int-string key as the INT key (`$a["5"]` IS `$a[5]`);
        // the readers already probe it ({@see canonKeyProbe}), so the writer must agree.
        $this->canonKeyProbe($fn, $sProbe, $key, $haveHash, $sOut, $sCanon, $chk);
        $sa = $sCanon->load(Type::ptr(), $arrSlot);
        $sCanon->ret($sCanon->call('__mir_array_set_int', Type::ptr(), [$sa, $sCanon->load(Type::i64(), $sOut), $val]));
        $a0 = $chk->load(Type::ptr(), $arrSlot);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $a0, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $idxtry, $maybeProm);
        // PACKED → promote (rc==1 expected; set_str callers cow upstream)
        $maybeProm->br($doProm);
        $a1 = $doProm->load(Type::ptr(), $arrSlot);
        $prom = $doProm->call('__mir_array_promote', Type::ptr(), [$a1]);
        $doProm->store($prom, $arrSlot);
        $doProm->br($idxtry);

        // Index fast path: -2 (small map) → linear scan; -1 (miss) → append;
        // else (hit) → update the located entry in place, leaving the index
        // intact (no shape change). A null key can't match → straight to append.
        $cidx = $idxtry->load(Type::ptr(), $arrSlot);
        $idxtry->brIf($idxtry->icmp('eq', $key, Value::null()), $app, $idxchk);
        $rf = $idxchk->call('__mir_array_index_find', Type::i64(),
            [$cidx, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key, Value::int(Type::i64(), 0), $hash, $haveHash]);
        $idxchk->store($rf, $rSlot);
        $idxchk->brIf($idxchk->icmp('eq', $rf, Value::int(Type::i64(), -2)), $preh, $idxupd);
        $rv = $idxupd->load(Type::i64(), $rSlot);
        $idxupd->brIf($idxupd->icmp('eq', $rv, Value::int(Type::i64(), -1)), $app, $upd);

        $preh->store($this->scanProbeHash($preh, $key, $hash, $haveHash), $effSlot);
        $preh->br($head);
        $cur = $head->load(Type::ptr(), $arrSlot);
        $len = $head->load(Type::i64(), $cur);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $app, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $cur, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $cur, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $hpre);
        $this->hashPrefilter($hpre, $tk, $effSlot, $cmp, $next);
        // Linear-scan hit: stash the found index in rSlot and converge on $upd
        // (shared with the index-find hit path).
        $cmp->store($i, $rSlot);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $upd, $next);
        // Update in place at the located entry (rSlot: index-find hit OR linear
        // hit). No index drop — the entry set's shape is unchanged.
        $ucur = $upd->load(Type::ptr(), $arrSlot);
        $uidx = $upd->load(Type::i64(), $rSlot);
        $upd->store($val, $this->entryAddr($upd, $ucur, $uidx, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $upd->ret($ucur);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);

        // append a new string entry. Reached from head (linear-scan end),
        // idxupd (index miss), or idxtry (null key) — so load cur/len fresh
        // from arrSlot rather than reusing head's SSA values. The new entry is
        // added to the bucket index INCREMENTALLY after the store (index_add) —
        // a drop-on-every-append would rebuild O(n) per insert → O(n²) build.
        $acur = $app->load(Type::ptr(), $arrSlot);
        $alen = $app->load(Type::i64(), $acur);
        $cap = $app->load(Type::i64(), $this->hdr($app, $acur, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $this->emitAppendCompactGate($fn, $app, $grow, $store, $acur, $alen, $cap, 's');
        $double = $grow->mul($cap, Value::int(Type::i64(), 2));
        $newcap = $grow->select($grow->icmp('slt', $double, Value::int(Type::i64(), 4)), Value::int(Type::i64(), 4), $double);
        $newBytes = $grow->add($grow->mul($newcap, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE)), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE));
        $reloc = $grow->call('__mir_realloc_tagged', Type::ptr(), [$acur, $newBytes]);
        $grow->store($newcap, $this->hdr($grow, $reloc, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $grow->store($reloc, $arrSlot);
        $grow->br($store);
        $buf = $store->load(Type::ptr(), $arrSlot);
        $blen = $store->load(Type::i64(), $buf);
        $store->call('__mir_rc_retain_str', Type::void(), [$key]);
        $store->store(Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $store->store($key, $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $store->store($val, $this->entryAddr($store, $buf, $blen, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $store->store($store->add($blen, Value::int(Type::i64(), 1)), $buf);
        // Add the new entry to the bucket index incrementally (no-op if no index
        // is built yet; drops past load factor) — keeps a large build O(n).
        $store->call('__mir_array_index_add', Type::void(), [$buf, $blen]);
        $store->ret($buf);
    }

    /**
     * The append path's FULL-BUFFER decision: compact the tombstones away
     * instead of growing, when there are enough of them to be worth an O(n)
     * pass. Wires `$app` to `$grow` / `$store` and returns nothing.
     *
     * `unset($a[$k])` leaves a TOMBSTONE and the insert path never looked at
     * one, so re-inserting the SAME key appended a fresh entry every time and
     * the entry array grew without bound: `$m['hot'] = $i; unset($m['hot']);`
     * is 74.4 MB over 1M cycles where php is flat at 28, with `count($m)`
     * answering 1 the whole way. php does exactly this — it rehashes on resize
     * when the used count has run ahead of the live one.
     *
     * ⚠ Compaction MOVES entries, where a grow does not. A `foreach` that
     * inserts into the array it is walking would hold an index into the very
     * entries that move — but that shape now takes a SNAPSHOT copy up front
     * ({@see \Compile\Mir\Passes\EmitLlvmControl::foreachBodyMutatesBase}),
     * and it had to: a plain GROW already relocated the buffer under it, so it
     * SIGSEGVed with this gate switched off. {@see \Compile\Debug::$tombRatio}
     * is the knob; the default is measured, not guessed.
     */
    private function emitAppendCompactGate(
        FunctionDef $fn,
        \Codegen\Llvm\Block $app,
        \Codegen\Llvm\Block $grow,
        \Codegen\Llvm\Block $store,
        Value $acur,
        Value $alen,
        Value $cap,
        string $tag,
    ): void {
        $ratio = Debug::$tombRatio;
        if ($ratio < 0) {                       // knob off: always grow
            $app->brIf($app->icmp('sge', $alen, $cap), $grow, $store);
            return;
        }
        $tchk = $fn->block($this->host->rtFreshLabel($tag . '_tchk'));
        $comp = $fn->block($this->host->rtFreshLabel($tag . '_comp'));
        $app->brIf($app->icmp('sge', $alen, $cap), $tchk, $store);
        $fl = $tchk->load(Type::i64(), $this->hdr($tchk, $acur, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $tombRaw = $tchk->lshr($fl, Value::int(Type::i64(), MemoryAbi::ARRAY_TOMB_SHIFT));
        $tomb = $tchk->and_($tombRaw, Value::int(Type::i64(), MemoryAbi::ARRAY_TOMB_VALUE_MASK));
        if ($ratio === 0) {
            // Any hole at all is enough.
            $tchk->brIf($tchk->icmp('eq', $tomb, Value::int(Type::i64(), 0)), $grow, $comp);
        } else {
            // tomb * ratio >= len — holes are at least 1/ratio of the entries.
            $scaled = $tchk->mul($tomb, Value::int(Type::i64(), $ratio));
            $tchk->brIf($tchk->icmp('sge', $scaled, $alen), $comp, $grow);
        }
        $comp->call('__mir_array_compact', Type::void(), [$acur]);
        $comp->br($store);
    }

    /**
     * `__mir_array_append(arr, val) -> ptr` — `$a[] = val`. PACKED:
     * append at len (via set_int). HASHED: insert at the next implicit
     * int key. Returns the buffer.
     */
    private function emitAppend(): void
    {
        $fn = $this->module->func('__mir_array_append', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $val = $fn->param(Type::i64(), 'val');
        $e = $fn->block('entry');
        $packed = $fn->block('packed');
        $hashed = $fn->block('hashed');
        // Null-safe (and singleton-safe) like set_int/set_str: a nested append
        // `$a[k][] = v` reads the missing `$a[k]` as null, and the flags load
        // below would dereference it. deimmortal(null) returns a fresh empty.
        if (Debug::$emptyArraySingleton) { $arr = $e->call('__mir_array_deimmortal', Type::ptr(), [$arr]); }
        $flags = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $e->brIf($e->icmp('ne', $this->hashedBit($e, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);
        $len = $packed->load(Type::i64(), $arr);
        $packed->ret($packed->call('__mir_array_set_int', Type::ptr(), [$arr, $len, $val]));
        $ni = $hashed->load(Type::i64(), $this->hdr($hashed, $arr, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $hashed->store($hashed->add($ni, Value::int(Type::i64(), 1)), $this->hdr($hashed, $arr, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $hashed->ret($hashed->call('__mir_array_set_int', Type::ptr(), [$arr, $ni, $val]));
    }

    /**
     * `__mir_array_cow[_obj|_str|_cell](arr) -> ptr` — clone when shared
     * (rc > 1), drop the source rc, return the rc=1 clone; else return arr.
     * Flat memcpy of header + body (packed cap*8 or hashed cap*24).
     *
     * The clone then DEEP-RETAINS exactly what the matching
     * {@see emitReleaseVariant} will drop — hashed string KEYS always, and
     * element VALUES per `$valueFlavor`. Without that the two buffers shared
     * every key/value at +0 and both owners dropped them: a double release
     * that only ever corrupted the freelist somewhere far away (the string rc
     * path had no rc<=0 guard, so nothing named it). It surfaced the moment a
     * borrowed ASSOC return started being +1-retained, which is what makes a
     * `$t = $pool->all(); … $pool->intern(x)` pair two real owners.
     */
    private function emitCowVariant(string $symbol, string $valueFlavor, bool $dropSource = false, bool $forceClone = false): void
    {
        $fn = $this->module->func($symbol, Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $clone = $fn->block('clone');
        $keep = $fn->block('keep');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $keep, $chk);
        $rcAddr = $this->hdr($chk, $arr, MemoryAbi::ARRAY_RC_OFFSET);
        $rc = $chk->load(Type::i64(), $rcAddr);
        // `$forceClone`: an eager VALUE COPY (`$b = $a` on a cell-held array),
        // not a copy-on-write. It clones at any rc and — the whole point —
        // leaves the source's rc ALONE: the name being copied FROM may be a
        // borrowed parameter that never held a counted share, and the rc-1 a
        // COW charges "the caller's reference going away" would then be a
        // count stolen from whoever actually owns the buffer.
        if ($forceClone) {
            $chk->br($clone);
        } else {
            $chk->brIf($chk->icmp('sle', $rc, Value::int(Type::i64(), 1)), $keep, $clone);
        }

        $len = $clone->load(Type::i64(), $arr);
        $cap = $clone->load(Type::i64(), $this->hdr($clone, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $flags = $clone->load(Type::i64(), $this->hdr($clone, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $isH = $clone->icmp('ne', $this->hashedBit($clone, $flags), Value::int(Type::i64(), 0));
        $esz = $clone->select($isH,
            Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE),
            Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bytes = $clone->add($clone->mul($cap, $esz), Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE));
        $copy = $clone->call('__mir_alloc_array_tagged', Type::ptr(), [$bytes]);
        $clone->call('memcpy', Type::ptr(), [$copy, $arr, $bytes]);
        $clone->store(Value::int(Type::i64(), 1), $this->hdr($clone, $copy, MemoryAbi::ARRAY_RC_OFFSET));
        $clone->store(Value::int(Type::i64(), 0), $this->hdr($clone, $copy, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $clone->store(Value::null(), $this->hdr($clone, $copy, MemoryAbi::ARRAY_BUCKETS_PTR_OFFSET));
        // The source rc-1 is the caller's reference going away. `$dropSource`
        // routes it through the symmetric release instead, so the element refs
        // that reference held go back too — AFTER the clone's deep-retain below
        // (which is why it sits at `$ret`), and it can never free: this path only
        // runs at rc > 1, so the decrement lands at rc >= 1.
        if (!$dropSource && !$forceClone) {
            $clone->store($clone->sub($rc, Value::int(Type::i64(), 1)), $rcAddr);
            if (Debug::$arrRcTrace) {
                // A COW that copies drops the caller's reference to the SOURCE
                // without going through any release helper, so the balance saw
                // a retain with no partner and blamed whoever took it.
                $cf = $this->module->anonString("[ARC] rel cow-source     arr=%p len=%lld rc=%lld fn=%s\n");
                $cl = $clone->load(Type::i64(), $arr);
                $cc = $clone->call('__mir_bt_top', Type::ptr(), []);
                $clone->call('dprintf', Type::i32(),
                    [Value::int(Type::i32(), 2), $cf, $arr, $cl,
                     $clone->sub($rc, Value::int(Type::i64(), 1)), $cc], null, '(i32, ptr, ...)');
            }
        }

        // ── co-own everything the clone now shares with the source ──
        $ret = $fn->block('cow_ret');
        $iSlot = $clone->alloca(Type::i64(), 'ci');
        $clone->store(Value::int(Type::i64(), 0), $iSlot);
        // 'repr' mode (the plain __mir_array_cow): the clone shares each boxed
        // cell with the source, co-owned iff the runtime repr bits are set. The
        // flags word (incl. the repr bits) rode across in the memcpy above.
        $repr = ($valueFlavor === 'repr');
        $reprBits = $repr ? $clone->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)) : null;
        $hasCells = $repr ? $this->reprOrHintIr($clone, $flags) : null;
        // A reference only the source holds becomes its value in the clone
        // ({@see loadElemForCopy}).
        $cellSlots = $valueFlavor !== '' ? $this->cellHintIr($clone, $flags) : null;
        $hhead = $fn->block('cow_hhead');
        if ($valueFlavor === '') {
            // PACKED scalars share nothing rc'd → done. HASHED: retain keys.
            $clone->brIf($isH, $hhead, $ret);
        } elseif ($repr) {
            $phead = $fn->block('cow_phead');
            $pbody = $fn->block('cow_pbody');
            $pgate = $fn->block('cow_pgate');
            $clone->brIf($isH, $hhead, $pgate);
            $pgate->brIf($hasCells, $phead, $ret);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $ret, $pbody);
            [$pbody, $pv] = $this->loadElemForCopy($fn, $pbody, $this->packedSlot($pbody, $copy, $pi), $cellSlots, 'rp');
            $pbody->call('__mir_elem_retain_auto', Type::void(), [$pv, $flags]);
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        } else {
            $phead = $fn->block('cow_phead');
            $pbody = $fn->block('cow_pbody');
            $clone->brIf($isH, $hhead, $phead);
            $pi = $phead->load(Type::i64(), $iSlot);
            $phead->brIf($phead->icmp('sge', $pi, $len), $ret, $pbody);
            [$pbody, $pv] = $this->loadElemForCopy($fn, $pbody, $this->packedSlot($pbody, $copy, $pi), $cellSlots, 'cp');
            $pbody = $this->emitRetainValue($fn, $pbody, $pv, $valueFlavor, 'cowp', $this->ownedElemHint($pbody, $flags, $valueFlavor));
            $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
            $pbody->br($phead);
        }

        $hbody = $fn->block('cow_hbody');
        $hkey  = $fn->block('cow_hkey');
        $hval  = $fn->block('cow_hval');
        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $ret, $hbody);
        $kind = $hbody->load(Type::i64(), $this->entryAddr($hbody, $copy, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        // A TOMBSTONE's value word is stale — the free walk skips it, so
        // co-owning it here is a count no release gives back (and, for an
        // element the unset already dropped, a count on freed memory).
        $hlive = $fn->block('cow_hlive');
        $hskip = $fn->block('cow_hskip');
        $hbody->brIf($hbody->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hskip, $hlive);
        $hskip->store($hskip->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hskip->br($hhead);
        $hlive->brIf($hlive->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hkey, $hval);
        $kp = $hkey->load(Type::ptr(), $this->entryAddr($hkey, $copy, $hi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hkey->call('__mir_rc_retain_str', Type::void(), [$kp]);
        $hkey->br($hval);
        if ($repr) {
            $hadv = $fn->block('cow_hadv');
            $hvret = $fn->block('cow_hvret');
            $hval->brIf($hasCells, $hvret, $hadv);
            [$hvret, $vv] = $this->loadElemForCopy($fn, $hvret, $this->entryAddr($hvret, $copy, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $cellSlots, 'rh');
            $hvret->call('__mir_elem_retain_auto', Type::void(), [$vv, $flags]);
            $hvret->br($hadv);
            $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
            $hadv->br($hhead);
        } else {
            if ($valueFlavor !== '') {
                [$hval, $vv] = $this->loadElemForCopy($fn, $hval, $this->entryAddr($hval, $copy, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $cellSlots, 'ch');
                $hval = $this->emitRetainValue($fn, $hval, $vv, $valueFlavor, 'cowh', $this->ownedElemHint($hval, $flags, $valueFlavor));
            }
            $hval->store($hval->add($hi, Value::int(Type::i64(), 1)), $iSlot);
            $hval->br($hhead);
        }

        if ($dropSource) {
            $ret->call('__mir_array_release_ownel_' . $valueFlavor, Type::void(), [$arr]);
        }
        $ret->ret($copy);
        $keep->ret($arr);
    }

    /**
     * Load a fresh copy's element word at `$slot` (a COW clone, an adopt); a
     * REF element whose box only the source still holds (`__mir_ref_shared`
     * false) is replaced in the copy by the box's value — php's
     * `zend_array_dup` unwraps a reference of refcount 1 the same way.
     * Without it a reference that is gone (`$r = [&$a[0]]; unset($r);`, or
     * every by-ref spread) left the element a box both copies shared, and a
     * write to the copy wrote the original (#548). The copy then co-owns the
     * VALUE, not the box: the caller retains the answered word.
     * `$cellSlots` (i1, {@see cellHintIr}) gates the test: a REF word lives
     * only under a CELL hint (`__mir_array_ref_box*` cellifies the buffer
     * before promoting), and a raw int slot may hold the same bit pattern.
     * Null = the walk owns nothing, a plain load. Returns [continuation, word].
     *
     * (qualified: a docblock short name resolves without the file's `use`, and `Block` names several classes)
     * @return array{0: \Codegen\Llvm\Block, 1: \Codegen\Llvm\Value}
     */
    private function loadElemForCopy(FunctionDef $fn, Block $b, Value $slot, ?Value $cellSlots, string $tag): array
    {
        $v = $b->load(Type::i64(), $slot);
        if ($cellSlots === null) { return [$b, $v]; }
        $chk = $fn->block('cu_chk_' . $tag);
        $un = $fn->block('cu_un_' . $tag);
        $join = $fn->block('cu_join_' . $tag);
        $isRef = $b->and_($cellSlots, $b->icmp('eq',
            $b->and_($v, Value::int(Type::i64(), ~MemoryAbi::CELL_PAYLOAD_MASK)),
            Value::int(Type::i64(), MemoryAbi::CELL_REF_TAG_BITS)));
        $b->brIf($isRef, $chk, $join);
        $p = $chk->inttoptr($chk->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $chk->brIf($chk->call('__mir_ref_shared', Type::i1(), [$p]), $join, $un);
        $inner = $un->load(Type::i64(), $p);
        $un->store($inner, $slot);
        $un->br($join);
        $phi = $join->phi(Type::i64());
        $phi->addIncoming($v, $b);
        $phi->addIncoming($v, $chk);
        $phi->addIncoming($inner, $un);
        return [$join, $phi->value()];
    }

    /** The null word a vivified element of array `$arr` holds: CELL_NULL in a cell-hinted buffer, else 0. */
    private function vivifyNullIr(Block $b, Value $arr): Value
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        return $b->select($this->cellHintIr($b, $flags), Value::int(Type::i64(), MemoryAbi::CELL_NULL), Value::int(Type::i64(), 0));
    }

    /** i1: the buffer's element hint says its slots are cells. */
    private function cellHintIr(Block $b, Value $flags): Value
    {
        return $b->icmp('eq', $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
    }

    /**
     * `__mir_array_ref_slot(slotAddr, key) -> ptr` — the ADDRESS of an int-keyed
     * element's i64 value cell, for by-reference element access (`f($a[$k])`,
     * `$r = &$a[$k]`). `slotAddr` is the address of the i64 cell holding the
     * array pointer (a local's alloca or an object field): the array is
     * COW-detached and the private buffer stored back there, so writes through
     * the returned address are visible in the caller's array and don't clobber a
     * shared copy. A missing key is auto-vivified to 0 (PHP by-ref semantics);
     * set_int may relocate/promote the buffer, so the base is reloaded from
     * slotAddr before addressing. A NULL array / unreachable miss returns a
     * throwaway scratch cell (write discarded, non-crashing).
     */
    private function emitRefSlot(): void
    {
        $scratch = $this->module->globalInt('__mir_ref_scratch', Type::i64(), 0, 'linkonce_odr');
        $fn = $this->module->func('__mir_array_ref_slot', Type::ptr());
        $slotAddr = $fn->param(Type::ptr(), 'slotAddr');
        $key = $fn->param(Type::i64(), 'key');
        $e = $fn->block('entry');
        $live = $fn->block('live');
        $vivify = $fn->block('vivify');
        $locate = $fn->block('locate');
        $packed = $fn->block('packed');
        $hashed = $fn->block('hashed');
        $idxres = $fn->block('idxres');
        $idxhit = $fn->block('idxhit');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $miss = $fn->block('miss');

        // Load & COW the base; a null array degrades to the scratch cell.
        $b0i = $e->load(Type::i64(), $slotAddr);
        $b0 = $e->inttoptr($b0i, Type::ptr());
        $e->brIf($e->icmp('eq', $b0, Value::null()), $miss, $live);

        $cow = $live->call('__mir_array_cow', Type::ptr(), [$b0]);
        $live->store($live->ptrtoint($cow, Type::i64()), $slotAddr);
        $present = $live->call('__mir_array_isset_int', Type::i64(), [$cow, $key]);
        $live->brIf($live->icmp('eq', $present, Value::int(Type::i64(), 0)), $vivify, $locate);

        // Auto-vivify the absent key to null (may relocate / promote to hashed): a cell buffer's null is CELL_NULL, a raw
        // word 0 there decodes as float 0.0 (`f($m[5])` over an untyped by-ref param, #839).
        $sv = $vivify->call('__mir_array_set_int', Type::ptr(),
            [$cow, $key, $this->vivifyNullIr($vivify, $cow)]);
        $vivify->store($vivify->ptrtoint($sv, Type::i64()), $slotAddr);
        $vivify->br($locate);

        // Reload the (possibly relocated) base, then address by mode.
        $bi = $locate->load(Type::i64(), $slotAddr);
        $b = $locate->inttoptr($bi, Type::ptr());
        $flags = $locate->load(Type::i64(), $this->hdr($locate, $b, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $locate->brIf($locate->icmp('ne', $this->hashedBit($locate, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);

        $packed->ret($this->packedSlot($packed, $b, $key));

        // HASHED: bucket-index lookup first (-2 = small map → linear scan;
        // -1 can't normally happen — the key was just vivified — but a miss
        // safely degrades to the scratch cell). Large maps stop paying an
        // O(n) walk per reference.
        $len = $hashed->load(Type::i64(), $b);
        $iSlot = $hashed->alloca(Type::i64(), 'i');
        $hashed->store(Value::int(Type::i64(), 0), $iSlot);
        $rfI = $hashed->call('__mir_array_index_find', Type::i64(),
            [$b, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $key,
             Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $hashed->brIf($hashed->icmp('eq', $rfI, Value::int(Type::i64(), -2)), $head, $idxres);
        $idxres->brIf($idxres->icmp('slt', $rfI, Value::int(Type::i64(), 0)), $miss, $idxhit);
        $idxhit->ret($this->entryAddr($idxhit, $b, $rfI, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $miss, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $b, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $kk = $kok->load(Type::i64(), $this->entryAddr($kok, $b, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $kk, $key), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($this->entryAddr($hit, $b,
            $hit->load(Type::i64(), $iSlot), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));

        $miss->ret($scratch);
    }

    /**
     * `__mir_array_ref_slot_append(slotAddr, val) -> ptr` — `$r = &$a[]`: append
     * `val` (a null of the element channel's representation) and answer the
     * new element's address through {@see emitRefSlot}, which finds the key the
     * append just made. A null array is created first, as php does.
     */
    private function emitRefSlotAppend(): void
    {
        $fn = $this->module->func('__mir_array_ref_slot_append', Type::ptr());
        $slotAddr = $fn->param(Type::ptr(), 'slotAddr');
        $val = $fn->param(Type::i64(), 'val');
        $e = $fn->block('entry');
        $mk = $fn->block('mk');
        $have = $fn->block('have');
        $b0 = $e->inttoptr($e->load(Type::i64(), $slotAddr), Type::ptr());
        $e->brIf($e->icmp('eq', $b0, Value::null()), $mk, $have);
        $na = $mk->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $mk->store($mk->ptrtoint($na, Type::i64()), $slotAddr);
        $mk->br($have);
        $b1 = $have->inttoptr($have->load(Type::i64(), $slotAddr), Type::ptr());
        $cow = $have->call('__mir_array_cow', Type::ptr(), [$b1]);
        $flags = $have->load(Type::i64(), $this->hdr($have, $cow, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $isH = $have->icmp('ne', $this->hashedBit($have, $flags), Value::int(Type::i64(), 0));
        $len = $have->load(Type::i64(), $cow);
        $ni = $have->load(Type::i64(), $this->hdr($have, $cow, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $key = $have->select($isH, $ni, $len);
        $nb = $have->call('__mir_array_append', Type::ptr(), [$cow, $val]);
        $have->store($have->ptrtoint($nb, Type::i64()), $slotAddr);
        $have->ret($have->call('__mir_array_ref_slot', Type::ptr(), [$slotAddr, $key]));
    }

    /**
     * `__mir_array_ref_box_append(slotAddr) -> ptr` — `$r = &$a[]` as a BOX:
     * append a CELL null and promote the new element ({@see emitRefBox}), so
     * the reference survives the buffer's next relocation.
     */
    private function emitRefBoxAppend(): void
    {
        $fn = $this->module->func('__mir_array_ref_box_append', Type::ptr());
        $slotAddr = $fn->param(Type::ptr(), 'slotAddr');
        $e = $fn->block('entry');
        $mk = $fn->block('mk');
        $have = $fn->block('have');
        $b0 = $e->inttoptr($e->load(Type::i64(), $slotAddr), Type::ptr());
        $e->brIf($e->icmp('eq', $b0, Value::null()), $mk, $have);
        $na = $mk->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $mk->store($mk->ptrtoint($na, Type::i64()), $slotAddr);
        $mk->br($have);
        $b1 = $have->inttoptr($have->load(Type::i64(), $slotAddr), Type::ptr());
        $cow = $have->call('__mir_array_cow', Type::ptr(), [$b1]);
        $flags = $have->load(Type::i64(), $this->hdr($have, $cow, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $isH = $have->icmp('ne', $this->hashedBit($have, $flags), Value::int(Type::i64(), 0));
        $len = $have->load(Type::i64(), $cow);
        $ni = $have->load(Type::i64(), $this->hdr($have, $cow, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $key = $have->select($isH, $ni, $len);
        $nb = $have->call('__mir_array_append', Type::ptr(), [$cow, Value::int(Type::i64(), MemoryAbi::CELL_NULL)]);
        $have->store($have->ptrtoint($nb, Type::i64()), $slotAddr);
        $have->ret($have->call('__mir_array_ref_box', Type::ptr(), [$slotAddr, $key]));
    }

    /**
     * `__mir_array_ref_box(slotAddr, key) -> ptr` — the address of an int-keyed
     * element's reference BOX, promoting the element if it is not one yet.
     *
     * This is what a STORABLE reference to an element (`[&$a[$k]]`) needs and
     * {@see emitRefSlot} cannot give: ref_slot answers a pointer INTO the
     * array buffer, valid until the next insert relocates it — fine for the
     * short-lived alias `$r = &$a[$k]`, fatal for a reference kept in another
     * array. So the element is moved OFF the buffer into an 8-byte box, the
     * element slot is overwritten with `cell(REF, box)`, and the box is what
     * every later holder points at. An element that already holds a REF cell
     * answers its existing box, which is what makes two references to one
     * element share one storage, as php's do.
     *
     * ⚠ The element word must be a CELL (self-describing): the box is a cell
     * channel and every deref hands its contents to a cell consumer. The
     * emitter enforces that from the array's static element type and REFUSES
     * a raw-elemented array loudly; here, the one raw word that can still
     * arrive is the auto-vivify sentinel, so an absent key is created as
     * CELL_NULL up front rather than left for ref_slot to vivify as raw 0.
     */
    private function emitRefBox(): void
    {
        $this->emitRefBoxRc();
        $this->emitRefBoxVariant('__mir_array_ref_box', '__mir_array_isset_int', '__mir_array_set_int', '__mir_array_ref_slot', false);
        $this->emitRefBoxVariant('__mir_array_ref_box_str', '__mir_array_isset_str', '__mir_array_set_str', '__mir_array_ref_slot_str', true);
    }

    /**
     * The reference box's lifetime ({@see MemoryAbi::REF_TAG_MAGIC}):
     *   `__mir_ref_new(v) -> data`  a box holding `v`, rc 1 (the maker's count);
     *   `__mir_ref_retain(data)`    one more holder;
     *   `__mir_ref_unref(data) -> i1`  one holder less, true when it was the
     *                               LAST — the caller drops the value by the
     *                               flavor it knows, then `__mir_ref_free`;
     *   `__mir_ref_free(data)`      the box itself, value untouched;
     *   `__mir_ref_release(data)`   unref + drop the value as a CELL + free —
     *                               the REF-cell arm of `__mir_cell_drop`,
     *                               where the value is always a cell.
     *   `__mir_ref_take(data) -> i1`  a box without a holder (rc 0: a by-ref
     *                               function's own local, on its way to the
     *                               caller): freed, its value's count is the
     *                               taker's; false for anything else;
     *   `__mir_ref_keep(data)`      such a box gets its first holder.
     * retain / unref / release answer no-op on an address whose `data-8` is
     * not the magic: a REF cell or a by-ref capture may carry a property slot,
     * a static or a caller's slot, and those have no count to touch.
     *   `__mir_ref_is_box(p) -> i1`   that test alone.
     * ⚠ Every helper that reads `p-8` of an address that may NOT be a box is
     * `noinline`: inlined next to the caller's `alloca`, that read is an
     * out-of-bounds access LLVM is entitled to treat as UB, and -O2 folded the
     * caller's own receiver to null (`$t->set($x)` threw "on null").
     */
    private function emitRefBoxRc(): void
    {
        $i64 = Type::i64();
        $magic = Value::int($i64, MemoryAbi::REF_TAG_MAGIC);
        $rcOff = Value::int($i64, MemoryAbi::REF_RC_OFFSET);
        $hdrOff = Value::int($i64, MemoryAbi::REF_MAGIC_OFFSET);

        $fn = $this->module->func('__mir_ref_new', Type::ptr());
        $v = $fn->param($i64, 'v');
        $e = $fn->block('entry');
        if (Debug::$refQuarantine) { $e->call('__mir_refq_check', Type::void(), []); }
        $base = $this->poolAlloc($e, Value::int($i64, MemoryAbi::REF_BOX_BYTES));
        $e->store($magic, $base);
        $data = $e->gep(Type::i8(), $base, [Value::int($i64, 8)]);
        $e->store($v, $data);
        $e->store(Value::int($i64, 1), $e->gep(Type::i8(), $data, [$rcOff]));
        $e->ret($data);

        $fn = $this->module->func('__mir_ref_is_box', Type::i1());
        $fn->attrs = 'noinline';
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $no = $fn->block('no');
        $e->brIf($e->icmp('eq', $p, Value::null()), $no, $chk);
        $chk->ret($chk->icmp('eq', $chk->load($i64, $chk->gep(Type::i8(), $p, [$hdrOff])), $magic));
        $no->ret(Value::int(Type::i1(), 0));

        $fn = $this->module->func('__mir_ref_retain', Type::void());
        $fn->attrs = 'noinline';
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $inc = $fn->block('inc');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $p, Value::null()), $done, $chk);
        $chk->brIf($chk->icmp('eq', $chk->load($i64, $chk->gep(Type::i8(), $p, [$hdrOff])), $magic), $inc, $done);
        $rcp = $inc->gep(Type::i8(), $p, [$rcOff]);
        $inc->store($inc->add($inc->load($i64, $rcp), Value::int($i64, 1)), $rcp);
        $inc->br($done);
        $done->retVoid();

        // `__mir_ref_shared(p) -> i1`: does a binding other than this holder
        // still name the box? php keeps an element's reference through a copy
        // (`[...$refs]`) only then. A non-box address is someone else's
        // storage, so it is shared by definition.
        $fn = $this->module->func('__mir_ref_shared', Type::i1());
        $fn->attrs = 'noinline';
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $box = $fn->block('box');
        $yes = $fn->block('yes');
        $e->brIf($e->icmp('eq', $p, Value::null()), $yes, $chk);
        $chk->brIf($chk->icmp('eq', $chk->load($i64, $chk->gep(Type::i8(), $p, [$hdrOff])), $magic), $box, $yes);
        $box->ret($box->icmp('sgt', $box->load($i64, $box->gep(Type::i8(), $p, [$rcOff])), Value::int($i64, 1)));
        $yes->ret(Value::int(Type::i1(), 1));

        $fn = $this->module->func('__mir_ref_unref', Type::i1());
        $fn->attrs = 'noinline';
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $dec = $fn->block('dec');
        $no = $fn->block('no');
        $e->brIf($e->icmp('eq', $p, Value::null()), $no, $chk);
        $chk->brIf($chk->icmp('eq', $chk->load($i64, $chk->gep(Type::i8(), $p, [$hdrOff])), $magic), $dec, $no);
        $rcp = $dec->gep(Type::i8(), $p, [$rcOff]);
        $n = $dec->sub($dec->load($i64, $rcp), Value::int($i64, 1));
        $dec->store($n, $rcp);
        $dec->ret($dec->icmp('sle', $n, Value::int($i64, 0)));
        $no->ret(Value::int(Type::i1(), 0));

        $fn = $this->module->func('__mir_ref_free', Type::void());
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        // The magic goes first: a stale holder that still reaches this block
        // after its reuse must not read it as a live box.
        $b = $e->gep(Type::i8(), $p, [$hdrOff]);
        $e->store(Value::int($i64, 0), $b);
        if (Debug::$refQuarantine) {
            $e->call('__mir_refq_check', Type::void(), []);
            $poison = Value::int($i64, -2401053088876216593);
            $e->store($poison, $p);
            $e->store($poison, $e->gep(Type::i8(), $p, [$rcOff]));
            $e->call('__mir_refq_push', Type::void(), [$p]);
            $e->retVoid();
        } else {
            $this->poolFree($e, $b);
            $e->retVoid();
        }

        foreach (['__mir_ref_take', '__mir_ref_keep'] as $name) {
            $take = $name === '__mir_ref_take';
            $fn = $this->module->func($name, $take ? Type::i1() : Type::void());
            $fn->attrs = 'noinline';
            $p = $fn->param(Type::ptr(), 'p');
            $e = $fn->block('entry');
            $box = $fn->block('box');
            $free = $fn->block('free');
            $no = $fn->block('no');
            $e->brIf($e->call('__mir_ref_is_box', Type::i1(), [$p]), $box, $no);
            $rcp = $box->gep(Type::i8(), $p, [$rcOff]);
            $box->brIf($box->icmp('eq', $box->load($i64, $rcp), Value::int($i64, 0)), $free, $no);
            if ($take) {
                $free->call('__mir_ref_free', Type::void(), [$p]);
                $free->ret(Value::int(Type::i1(), 1));
                $no->ret(Value::int(Type::i1(), 0));
            } else {
                $free->store(Value::int($i64, 1), $rcp);
                $free->br($no);
                $no->retVoid();
            }
        }

        $fn = $this->module->func('__mir_ref_release', Type::void());
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $last = $fn->block('last');
        $done = $fn->block('done');
        $e->brIf($e->call('__mir_ref_unref', Type::i1(), [$p]), $last, $done);
        $last->call('__mir_cell_drop', Type::void(), [$last->load($i64, $p)]);
        $last->call('__mir_ref_free', Type::void(), [$p]);
        $last->br($done);
        $done->retVoid();

        if (Debug::$refQuarantine) { $this->emitRefQuarantine(); }
        $this->emitRefSlotHelpers();
    }

    /**
     * `MANTICORE_REF_QUARANTINE=1` bookkeeping: a ring of the last REFQ_SLOTS freed boxes. `__mir_refq_push(data)`
     * records one; `__mir_refq_check()` aborts, naming the box, when a recorded box no longer holds what
     * `__mir_ref_free` left (magic 0, value and rc poison) — a stale holder wrote into freed memory. Run at every
     * box alloc and free, so the abort lands within a few operations of the stray write.
     */
        private function emitRefQuarantine(): void
    {
        $poison = Value::int(Type::i64(), -2401053088876216593);
        // box: the magic word before the data is 0, the value and rc words are poison
        $this->emitQuarantineRing('__mir_refq', 'ref box', [[MemoryAbi::REF_MAGIC_OFFSET, Value::int(Type::i64(), 0)], [0, $poison], [MemoryAbi::REF_RC_OFFSET, $poison]]);
        // array: the len and rc words are poison; the tag stays, so a stale retain/release still runs and trips the check
        $this->emitQuarantineRing('__mir_arrq', 'array', [[0, $poison], [MemoryAbi::ARRAY_RC_OFFSET, $poison]]);
    }

    /**
     * One quarantine ring: `<p>_push(data)` records a freed block, `<p>_check()` aborts, naming it, when a
     * recorded block no longer holds the `[offset => expected word]` pairs `$words` that the free left.
     *
     * @param list<array{int, Value}> $words
     */
    private function emitQuarantineRing(string $p, string $what, array $words): void
    {
        $i64 = Type::i64();
        $slots = 256;
        $ringG = $this->module->globalInt($p . '_ring', $i64, 0, 'linkonce_odr');
        $cntG = $this->module->globalInt($p . '_n', $i64, 0, 'linkonce_odr');

        $fn = $this->module->func($p . '_push', Type::void());
        $ptr = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $mk = $fn->block('mk');
        $put = $fn->block('put');
        $ring0 = $e->load($i64, $ringG);
        $e->brIf($e->icmp('eq', $ring0, Value::int($i64, 0)), $mk, $put);
        $mem = $mk->call('malloc', Type::ptr(), [Value::int($i64, $slots * 8)]);
        $mk->call('memset', Type::ptr(), [$mem, Value::int(Type::i32(), 0), Value::int($i64, $slots * 8)]);
        $mk->store($mk->ptrtoint($mem, $i64), $ringG);
        $mk->br($put);
        $ring = $put->inttoptr($put->load($i64, $ringG), Type::ptr());
        $n = $put->load($i64, $cntG);
        $slot = $put->gep($i64, $ring, [$put->and_($n, Value::int($i64, $slots - 1))]);
        $put->store($put->ptrtoint($ptr, $i64), $slot);
        $put->store($put->add($n, Value::int($i64, 1)), $cntG);
        $put->retVoid();

        $fn = $this->module->func($p . '_check', Type::void());
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $chk = $fn->block('chk');
        $bad = $fn->block('bad');
        $next = $fn->block('next');
        $done = $fn->block('done');
        $ring0 = $e->load($i64, $ringG);
        $e->brIf($e->icmp('eq', $ring0, Value::int($i64, 0)), $done, $go);
        $ring = $go->inttoptr($go->load($i64, $ringG), Type::ptr());
        $iSlot = $go->alloca($i64, 'qi');
        $go->store(Value::int($i64, 0), $iSlot);
        $go->br($head);
        $i = $head->load($i64, $iSlot);
        $head->brIf($head->icmp('sge', $i, Value::int($i64, $slots)), $done, $body);
        $pw = $body->load($i64, $body->gep($i64, $ring, [$i]));
        $body->brIf($body->icmp('eq', $pw, Value::int($i64, 0)), $next, $chk);
        $dp = $chk->inttoptr($pw, Type::ptr());
        $got = [];
        $ok = null;
        foreach ($words as [$off, $want]) {
            $w = $chk->load($i64, $chk->gep(Type::i8(), $dp, [Value::int($i64, $off)]));
            $got[] = $w;
            $c = $chk->icmp('eq', $w, $want);
            $ok = $ok === null ? $c : $chk->and_($ok, $c);
        }
        $chk->brIf($ok, $next, $bad);
        $fmt = $this->module->anonString("[" . \strtoupper(\substr($p, 6, 4)) . "] freed " . $what . " %p modified after free: words=%llx %llx %llx\n");
        $got[] = $got[0];
        $bad->call('dprintf', Type::i32(), [Value::int(Type::i32(), 2), $fmt, $dp, $got[0], $got[1], $got[2] ?? $got[0]], null, '(i32, ptr, ...)');
        $bad->call('abort', Type::void(), []);
        $bad->unreachable();
        $next->store($next->add($i, Value::int($i64, 1)), $iSlot);
        $next->br($head);
        $done->retVoid();
    }

    /** i1: `$w` is a REF cell (tagged, nibble {@see MemoryAbi::CELL_TAG_REF}). */
    private function isRefCellIr(Block $b, Value $w): Value
    {
        $i64 = Type::i64();
        $nib = $b->and_($b->lshr($w, Value::int($i64, 48)), Value::int($i64, 15));
        return $b->and_($b->icmp('ugt', $w, Value::int($i64, -4503599627370496)),
                        $b->icmp('eq', $nib, Value::int($i64, MemoryAbi::CELL_TAG_REF)));
    }
    /**
     * A PROPERTY slot a `&` points at (`[&$o->p]`) is promoted IN PLACE, the
     * way an element is ({@see emitRefBoxVariant}): the slot's cell moves into
     * a box and the slot holds `cell(REF, box)`, the object owning one count.
     *   `__mir_ref_promote_slot(slot) -> data`  the box, made on the first `&`;
     *   `__mir_ref_slot_store(slot, v) -> i1`   write through a promoted slot
     *                                           (dropping what the box held);
     *                                           false = not promoted, store it;
     * `clone` and the class drop need nothing of their own: a cell slot's
     * count is taken and given back by tag (`__mir_cell_retain` /
     * `__mir_cell_drop`), and tag 9 is the box.
     */

    private function emitRefSlotHelpers(): void
    {
        $i64 = Type::i64();
        $mask = Value::int($i64, MemoryAbi::CELL_PAYLOAD_MASK);

        $fn = $this->module->func('__mir_ref_promote_slot', Type::ptr());
        $slot = $fn->param(Type::ptr(), 'slot');
        $e = $fn->block('entry');
        $have = $fn->block('have');
        $make = $fn->block('make');
        $w = $e->load($i64, $slot);
        $e->brIf($this->isRefCellIr($e, $w), $have, $make);
        $have->ret($have->inttoptr($have->and_($w, $mask), Type::ptr()));
        // The slot's count on its value moves into the box with it, and the
        // slot takes the box's first count instead.
        $box = $make->call('__mir_ref_new', Type::ptr(), [$w]);
        $bi = $make->ptrtoint($box, $i64);
        $make->store($make->or_($make->and_($bi, $mask), Value::int($i64, MemoryAbi::CELL_REF_TAG_BITS)), $slot);
        $make->ret($box);

        // `__mir_ref_fresh(v) -> data`: a box holding `v` (whose count the
        // caller already took for it) with NO holder yet — the consumer of the
        // REF cell or capture made from it takes the first count, exactly as it
        // takes one more on a box someone else already holds.
        $fn = $this->module->func('__mir_ref_fresh', Type::ptr());
        $v = $fn->param($i64, 'v');
        $e = $fn->block('entry');
        $box = $e->call('__mir_ref_new', Type::ptr(), [$v]);
        $e->store(Value::int($i64, 0), $e->gep(Type::i8(), $box, [Value::int($i64, MemoryAbi::REF_RC_OFFSET)]));
        $e->ret($box);

        // `__mir_ref_adopt(addr) -> data`: the box a STORED reference to a
        // by-ref parameter's address (a CELL slot) may share. An existing box
        // (the caller's local is a ref-cell target, a promoted property), or
        // the box a slot already holds as `cell(REF, box)` (a promoted element),
        // is shared: every reader of such storage decodes REF. Any other
        // address — a caller's plain or scratch slot, an unpromoted property,
        // an element, a static — is NEVER rewritten: its readers need not decode
        // REF. The reference gets a fresh box holding a COPY instead: heap-safe,
        // but a later write through that address is not seen by the holder
        // (docs/design/reference-cells.md, "A stored reference to a by-ref param").
        $fn = $this->module->func('__mir_ref_adopt', Type::ptr());
        $p = $fn->param(Type::ptr(), 'p');
        $e = $fn->block('entry');
        $isBox = $fn->block('isbox');
        $slot = $fn->block('slot');
        $shared = $fn->block('shared');
        $copy = $fn->block('copy');
        $e->brIf($e->call('__mir_ref_is_box', Type::i1(), [$p]), $isBox, $slot);
        $isBox->ret($p);
        $w = $slot->load($i64, $p);
        $slot->brIf($this->isRefCellIr($slot, $w), $shared, $copy);
        $shared->ret($shared->inttoptr($shared->and_($w, $mask), Type::ptr()));
        $copy->call('__mir_cell_retain', Type::void(), [$w]);
        $copy->ret($copy->call('__mir_ref_fresh', Type::ptr(), [$w]));
        $fn = $this->module->func('__mir_ref_slot_store', Type::i1());
        $slot = $fn->param(Type::ptr(), 'slot');
        $v = $fn->param($i64, 'v');
        $e = $fn->block('entry');
        $thru = $fn->block('thru');
        $no = $fn->block('no');
        $w = $e->load($i64, $slot);
        $e->brIf($this->isRefCellIr($e, $w), $thru, $no);
        $bp = $thru->inttoptr($thru->and_($w, $mask), Type::ptr());
        $old = $thru->load($i64, $bp);
        $thru->store($v, $bp);
        $thru->call('__mir_cell_drop', Type::void(), [$old]);
        $thru->ret(Value::int(Type::i1(), 1));
        $no->ret(Value::int(Type::i1(), 0));

    }

    private function emitRefBoxVariant(string $sym, string $issetFn, string $setFn, string $slotFn, bool $strKey): void
    {
        $fn = $this->module->func($sym, Type::ptr());
        $slotIn = $fn->param(Type::ptr(), 'slotAddr');
        $key = $fn->param($strKey ? Type::ptr() : Type::i64(), 'key');
        $e = $fn->block('entry');
        $live = $fn->block('rb_live');
        $create = $fn->block('rb_create');
        $locate = $fn->block('rb_locate');
        $have = $fn->block('rb_have');
        $make = $fn->block('rb_make');
        $done = $fn->block('rb_done');
        $none = $fn->block('rb_none');
        $viv = $fn->block('rb_viv');

        // The slot may hold the array pointer RAW (an `array`-typed local) or
        // NaN-BOXED (a `mixed` one — `$refs = $values` off an untyped param,
        // which is the deepclone witness). ref_slot reads its slot raw, so a
        // boxed word is unboxed into a scratch slot for the duration and
        // re-boxed on the way out, relocation included. The tag word itself is
        // the ARRAY tag: a boxed array cell is what a `mixed` slot holds.
        $w0 = $e->load(Type::i64(), $slotIn);
        $boxed = $e->icmp('ugt', $w0, Value::int(Type::i64(), -4503599627370496));
        $tmp = $e->alloca(Type::i64(), 'rb_tmp');
        $e->store($e->and_($w0, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), $tmp);
        $slotAddr = $e->select($boxed, $tmp, $slotIn);

        // A null slot becomes a fresh array, as php vivifies it (`$n = &$n[$k]` walking down a tree).
        // Another payload-less word is no container: ref_slot's own scratch answers it.
        $b0i = $e->load(Type::i64(), $slotAddr);
        $b0 = $e->inttoptr($b0i, Type::ptr());
        $e->brIf($e->icmp('eq', $b0, Value::null()), $none, $live);
        $isNull = $none->or_($none->icmp('eq', $w0, Value::int(Type::i64(), MemoryAbi::CELL_NULL)),
            $none->icmp('eq', $w0, Value::int(Type::i64(), 0)));
        $none->brIf($isNull, $viv, $locate);
        $na = $viv->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $viv->store($viv->ptrtoint($na, Type::i64()), $slotAddr);
        $viv->br($live);

        // Absent key → create it as CELL_NULL (php: the variable a reference
        // brought into being reads null), on a COW-detached buffer.
        // The string helpers take a (hash, haveHash) tail; 0,0 = compute it.
        // ⚠ Arity is not checked by the linker: a short call reads garbage
        // registers silently (tools/check_ir_arity.php is the detector).
        $z = Value::int(Type::i64(), 0);
        $issetArgs = $strKey ? [$b0, $key, $z, $z] : [$b0, $key];
        $cur = $live->inttoptr($live->load(Type::i64(), $slotAddr), Type::ptr());
        $issetArgs[0] = $cur;
        $present = $live->call($issetFn, Type::i64(), $issetArgs);
        $live->brIf($live->icmp('eq', $present, Value::int(Type::i64(), 0)), $create, $locate);
        $cow = $create->call('__mir_array_cow', Type::ptr(), [$create->inttoptr($create->load(Type::i64(), $slotAddr), Type::ptr())]);
        $nullCell = Value::int(Type::i64(), MemoryAbi::CELL_NULL);
        $setArgs = $strKey ? [$cow, $key, $nullCell, $z, $z] : [$cow, $key, $nullCell];
        $sv = $create->call($setFn, Type::ptr(), $setArgs);
        $create->store($create->ptrtoint($sv, Type::i64()), $slotAddr);
        $create->br($locate);

        // The element's address, then: already a box, or make one.
        $ep = $locate->call($slotFn, Type::ptr(), [$slotAddr, $key]);
        // The static CELL element is a claim, not a guarantee: a cell-typed
        // slot may hold a RAW-hinted buffer (`[$x, 2]` into an `array|int`
        // param), whose words are untagged. Cellify it (in place, after
        // ref_slot separated it) so the promoted word is a cell and the
        // REF cell sits under a CELL hint — else every hint-decoding reader
        // boxed the REF word as an int.
        $locate->call('__mir_elem_encode', Type::i64(), [
            $locate->inttoptr($locate->load(Type::i64(), $slotAddr), Type::ptr()),
            Value::int(Type::i64(), MemoryAbi::CELL_NULL),
        ]);
        $w = $locate->load(Type::i64(), $ep);
        $isTagged = $locate->icmp('ugt', $w, Value::int(Type::i64(), -4503599627370496));
        $nib = $locate->and_($locate->lshr($w, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isRef = $locate->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF));
        $locate->brIf($locate->and_($isTagged, $isRef), $have, $make);

        $haveBox = $have->inttoptr($have->and_($w, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $have->br($done);

        // The element slot is the box's first holder: rc 1 is its count, and
        // the array's element drop (`__mir_cell_drop`, tag 9) gives it back.
        $box = $make->call('__mir_ref_new', Type::ptr(), [$w]);
        $bi = $make->ptrtoint($box, Type::i64());
        $cell = $make->or_($make->and_($bi, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)),
                           Value::int(Type::i64(), MemoryAbi::CELL_REF_TAG_BITS));
        $make->store($cell, $ep);
        $make->br($done);

        // Write the (possibly relocated) base back in the caller's own
        // representation: raw where it was raw, re-boxed where it was boxed.
        $phi = $done->phi(Type::ptr());
        $phi->addIncoming($haveBox, $have);
        $phi->addIncoming($box, $make);
        $np = $done->load(Type::i64(), $slotAddr);
        $reboxed = $done->or_($done->and_($np, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)),
                              Value::int(Type::i64(), MemoryAbi::CELL_ARRAY_TAG_BITS));
        $done->store($done->select($boxed, $reboxed, $np), $slotIn);
        $done->ret($phi->value());
    }

    /**
     * `__mir_array_ref_slot_cell(slotAddr, key) -> ptr` — the CELL-keyed
     * analogue of {@see emitRefSlot} / {@see emitRefSlotStr}: the key is a
     * NaN-boxed cell (a `foreach ($a as $i => $_)` index over a cell array),
     * dispatched on its tag to the int or the string body. A key of any other
     * kind (null, bool, float) takes the int path with its unboxed payload — the
     * same coercion the cell-key get/set take.
     */
    private function emitRefSlotCell(): void
    {
        $fn = $this->module->func('__mir_array_ref_slot_cell', Type::ptr());
        $slotAddr = $fn->param(Type::ptr(), 'slotAddr');
        $key = $fn->param(Type::i64(), 'key');
        $e = $fn->block('entry');
        $isStr = $fn->block('isstr');
        $isInt = $fn->block('isint');
        $istag = $e->icmp('ugt', $key, Value::int(Type::i64(), -4503599627370496));
        $nib = $e->and_($e->lshr($key, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $e->brIf($e->and_($istag, $e->icmp('eq', $nib, Value::int(Type::i64(), 4))), $isStr, $isInt);
        $sp = $isStr->inttoptr($isStr->and_($key, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $isStr->ret($isStr->call('__mir_array_ref_slot_str', Type::ptr(), [$slotAddr, $sp]));
        $iv = $isInt->call('__mir_ckey_unbox_int', Type::i64(), [$key]);
        $isInt->ret($isInt->call('__mir_array_ref_slot', Type::ptr(), [$slotAddr, $iv]));
    }

    /**
     * `__mir_array_ref_slot_str(slotAddr, key) -> ptr` — the string-keyed analogue
     * of {@see emitRefSlot}. COW-detach the array at *slotAddr, auto-vivify the
     * string key to 0 if absent, then linear-scan the (always-HASHED) entries for
     * the KIND_STRING entry whose key `__mir_str_eq`s `key` and return its i64
     * value-cell address. NULL array / miss → a throwaway scratch cell.
     */
    private function emitRefSlotStr(): void
    {
        // Reference (not redefine) the scratch cell emitted by {@see emitRefSlot}.
        $scratch = Value::global(Type::ptr(), '__mir_ref_scratch');
        $fn = $this->module->func('__mir_array_ref_slot_str', Type::ptr());
        $slotAddr = $fn->param(Type::ptr(), 'slotAddr');
        $key = $fn->param(Type::ptr(), 'key');
        $e = $fn->block('entry');
        $live = $fn->block('live');
        $vivify = $fn->block('vivify');
        $locate = $fn->block('locate');
        $idxchk = $fn->block('idxchk');
        $idxres = $fn->block('idxres');
        $idxhit = $fn->block('idxhit');
        $preh = $fn->block('preh');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $hpre = $fn->block('hpre');
        $cmp = $fn->block('cmp');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $miss = $fn->block('miss');

        $b0i = $e->load(Type::i64(), $slotAddr);
        $b0 = $e->inttoptr($b0i, Type::ptr());
        // A canonical int-string key IS the int key (set_str / isset_str agree): the int slot body.
        $fbk = $fn->block('first_byte');
        $canonI = $fn->block('canon_int');
        $cOut = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $b0, Value::null()), $miss, $fbk);
        $this->canonKeyProbe($fn, $fbk, $key, Value::int(Type::i64(), 0), $cOut, $canonI, $live);
        $canonI->ret($canonI->call('__mir_array_ref_slot', Type::ptr(), [$slotAddr, $canonI->load(Type::i64(), $cOut)]));

        $cow = $live->call('__mir_array_cow', Type::ptr(), [$b0]);
        $live->store($live->ptrtoint($cow, Type::i64()), $slotAddr);
        $present = $live->call('__mir_array_isset_str', Type::i64(),
            [$cow, $key, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $live->brIf($live->icmp('eq', $present, Value::int(Type::i64(), 0)), $vivify, $locate);

        $sv = $vivify->call('__mir_array_set_str', Type::ptr(),
            [$cow, $key, $this->vivifyNullIr($vivify, $cow), Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $vivify->store($vivify->ptrtoint($sv, Type::i64()), $slotAddr);
        $vivify->br($locate);

        // Bucket-index lookup first (null key → straight to the linear scan,
        // matching the old behaviour); -2 = small map → hash-prefiltered scan.
        $bi = $locate->load(Type::i64(), $slotAddr);
        $b = $locate->inttoptr($bi, Type::ptr());
        $len = $locate->load(Type::i64(), $b);
        $iSlot = $locate->alloca(Type::i64(), 'i');
        $effSlot = $locate->alloca(Type::i64(), 'effh');
        $locate->store(Value::int(Type::i64(), 0), $iSlot);
        $locate->store(Value::int(Type::i64(), 0), $effSlot);
        $locate->brIf($locate->icmp('eq', $key, Value::null()), $head, $idxchk);
        $rfS = $idxchk->call('__mir_array_index_find', Type::i64(),
            [$b, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key,
             Value::int(Type::i64(), 0), Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $idxchk->brIf($idxchk->icmp('eq', $rfS, Value::int(Type::i64(), -2)), $preh, $idxres);
        $idxres->brIf($idxres->icmp('slt', $rfS, Value::int(Type::i64(), 0)), $miss, $idxhit);
        $idxhit->ret($this->entryAddr($idxhit, $b, $rfS, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $preh->store($this->scanProbeHash($preh, $key,
            Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)), $effSlot);
        $preh->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $miss, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $b, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $ek = $kok->load(Type::ptr(), $this->entryAddr($kok, $b, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $ek, Value::null()), $next, $hpre);
        $this->hashPrefilter($hpre, $ek, $effSlot, $cmp, $next);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$ek, $key]), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($this->entryAddr($hit, $b,
            $hit->load(Type::i64(), $iSlot), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));

        $miss->ret($scratch);
    }

    /**
     * `__mir_deref_cell(v) -> i64` — the ONE OWNER of "a stored REF cell is the
     * value it refers to", for the array runtime.
     *
     * A cell tagged {@see MemoryAbi::CELL_TAG_REF} is a pointer to the
     * reference's box; php has no rvalue spelling for the binding itself, so
     * every path that hands an element to the PROGRAM has to see through it.
     * The paths that do NOT are just as important and are listed here once,
     * because getting that half wrong is the same bug with the sign flipped:
     * retain/release, COW, the packed→hashed promote, the hashed insert and the
     * ref-slot address helpers all move or account for the STORED WORD, and a
     * reference stored in an array stays a reference when the array is copied —
     * `$b = $a` shares the binding in php, and our COW already reproduces that
     * only because it copies the cell RAW.
     *
     * It lives here rather than reusing `@__manticore_deref` because that body
     * is gated on `needsTagged` while this one ships with the ARRAY runtime: a
     * module with arrays and no tagged arithmetic would otherwise reference an
     * undefined symbol.
     */
    private function emitDerefCell(): void
    {
        $fn = $this->module->func('__mir_deref_cell', Type::i64());
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $box = $fn->block('dc_box');
        $plain = $fn->block('dc_plain');
        $isTagged = $e->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $nib = $e->and_($e->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isRef = $e->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF));
        $e->brIf($e->and_($isTagged, $isRef), $box, $plain);
        $bp = $box->inttoptr($box->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $box->ret($box->load(Type::i64(), $bp));
        $plain->ret($v);
    }

    /**
     * `__mir_array_value_at(arr, i) -> i64` — value at slot/entry i for
     * foreach. PACKED: packed slot; HASHED: entry value field.
     *
     * ⚠ A REF cell is DEREFERENCED here, and this is the one place that does it
     * for every full iteration. `__mir_array_value_at` is what foreach, implode,
     * in_array, the json walk, spread, var_dump and array_keys/values all read
     * their element through — the value counterpart of {@see emitLiveLen}'s
     * bound. Before this, an element holding `cell(REF, box)` came back as the
     * BOX ADDRESS: `foreach ([&$d] as $v)` printed a pointer, `in_array(7, …)`
     * answered false and the json walk SIGSEGVed, while the keyed read
     * (`$e[0]`, which derefs in EmitLlvmArrays) was right all along.
     *
     * It is deliberately NOT a call to `@__manticore_deref`: that body is gated
     * on `needsTagged`, and this one is emitted with the array runtime, so a
     * module with arrays and no tagged arithmetic would reference an undefined
     * symbol. Inlining also keeps the hot path to four ALU ops and a
     * well-predicted branch instead of a call per element.
     *
     * ⚠ UNCONDITIONAL on purpose. This body is shared across modules, so a
     * variant that depended on whether THIS module holds a reference would give
     * the linker two different bodies for one symbol — the same trap the deref
     * helper's own comment names.
     */
    private function emitValueAt(): void
    {
        $this->emitValueAtVariant('__mir_array_value_at', true);
        // The STORED word, a REF cell included — what a copy that keeps
        // references reads ({@see emitSpreadInto}).
        $this->emitValueAtVariant('__mir_array_raw_value_at', false);
    }

    private function emitValueAtVariant(string $name, bool $deref): void
    {
        $fn = $this->module->func($name, Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $i = $fn->param(Type::i64(), 'i');
        $e = $fn->block('entry');
        $packed = $fn->block('packed');
        $hashed = $fn->block('hashed');
        $chk = $fn->block('va_chk');
        $in = $fn->block('va_in');
        $out = $fn->block('va_out');
        // Past the allocation answers 0. The spread-argument paths read slot k
        // speculatively and select the default when the pack is shorter; on a
        // heap buffer that read was merely wasted, on an immortal literal (a
        // global, {@see EmitLlvmArrays::immortalLitPtr}) it is a load past the
        // object, which the optimizer is entitled to treat as unreachable — it
        // deleted the rest of the caller.
        $cap = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $e->brIf($e->icmp('ult', $i, $cap), $in, $out);
        $out->ret(Value::int(Type::i64(), 0));
        $flags = $in->load(Type::i64(), $this->hdr($in, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $in->brIf($in->icmp('ne', $this->hashedBit($in, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);
        $pv = $packed->load(Type::i64(), $this->packedSlot($packed, $arr, $i));
        $packed->br($chk);
        $hv = $hashed->load(Type::i64(), $this->entryAddr($hashed, $arr, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $hashed->br($chk);
        $phi = $chk->phi(Type::i64());
        $phi->addIncoming($pv, $packed);
        $phi->addIncoming($hv, $hashed);
        if (!$deref) {
            $chk->ret($phi->value());
            return;
        }
        // Only a CELL-hinted buffer can hold a REF cell (`__mir_elem_encode`
        // cellifies before a promote stores one). A raw-hinted word is a raw
        // value: a raw int with the bits 0xFFF9… is not a reference box.
        $cellb = $fn->block('va_cell');
        $rawb = $fn->block('va_raw');
        $hint = $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $chk->brIf($chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)), $cellb, $rawb);
        $cellb->ret($cellb->call('__mir_deref_cell', Type::i64(), [$phi->value()]));
        $rawb->ret($phi->value());
    }

    /**
     * `__mir_array_ptr_get(arr) -> i64` — php's internal pointer (the physical
     * entry index `current`/`key` read). Bits 36-63 of the flags word, stored
     * +1 so a zeroed header — and every array an older generation built —
     * reads as position 0. A null / non-array base reads 0.
     */
    private function emitPtrGet(): void
    {
        $fn = $this->module->func('__mir_array_ptr_get', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $z = $fn->block('z');
        $sub = $fn->block('sub');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $go);
        $z->ret(Value::int(Type::i64(), 0));
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $sh = $go->lshr($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_PTR_SHIFT));
        $raw = $go->and_($sh, Value::int(Type::i64(), MemoryAbi::ARRAY_PTR_VALUE_MASK));
        $go->brIf($go->icmp('eq', $raw, Value::int(Type::i64(), 0)), $z, $sub);
        $sub->ret($sub->sub($raw, Value::int(Type::i64(), 1)));
    }

    /**
     * `__mir_array_ptr_set(arr, pos) -> void` — store the internal pointer.
     * The caller has already separated the buffer (a pointer move is a WRITE:
     * php copies the position with the value, so two owners must not share a
     * cursor). A null base is a no-op. `pos` is clamped into the field; the
     * stored value is `pos + 1` so 0 stays the "start" encoding.
     */
    private function emitPtrSet(): void
    {
        $fn = $this->module->func('__mir_array_ptr_set', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $pos = $fn->param(Type::i64(), 'pos');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $go);
        $addr = $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $go->load(Type::i64(), $addr);
        $kept = $go->and_($flags, Value::int(Type::i64(), ~MemoryAbi::ARRAY_PTR_FIELD_MASK));
        $enc = $go->add($pos, Value::int(Type::i64(), 1));
        $clamped = $go->and_($enc, Value::int(Type::i64(), MemoryAbi::ARRAY_PTR_VALUE_MASK));
        $shifted = $go->shl($clamped, Value::int(Type::i64(), MemoryAbi::ARRAY_PTR_SHIFT));
        $go->store($go->or_($kept, $shifted), $addr);
        $go->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_array_ptr_seek(arr, delta) -> i64` — move the internal pointer by
     * `delta` and return the NEW position, or -1 when it has run off either
     * end (which is what makes `next`/`prev` return false). Past-the-end is
     * stored as the live length so a following `prev` steps back to the last
     * element, matching php.
     */
    private function emitPtrSeek(): void
    {
        $fn = $this->module->func('__mir_array_ptr_seek', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $delta = $fn->param(Type::i64(), 'delta');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $live = $fn->block('live');
        $neg = $fn->block('neg');
        $inb = $fn->block('inb');
        $past = $fn->block('past');
        $ok = $fn->block('ok');
        $off = $fn->block('off');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $off, $go);
        // live_len FIRST: it COMPACTS when the buffer carries tombstones, and
        // compaction renumbers the entries — reading the pointer before that
        // would hand back a position the compaction is about to invalidate.
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $cur = $go->call('__mir_array_ptr_get', Type::i64(), [$arr]);
        // An ALREADY-INVALID cursor (parked past the end, in either direction)
        // stays invalid: php's move_forward/move_backwards both fail from there,
        // so `prev()` after running off the end is false — NOT a step back onto
        // the last element. Only reset()/end() re-validate it.
        $go->brIf($go->icmp('sge', $cur, $len), $off, $live);
        $next = $live->add($cur, $delta);
        $live->brIf($live->icmp('slt', $next, Value::int(Type::i64(), 0)), $neg, $inb);
        // Off either END: php parks the pointer past-the-end, so a later next()
        // does NOT resume from the old position. Both directions park at len.
        $neg->call('__mir_array_ptr_set', Type::void(), [$arr, $len]);
        $neg->br($off);
        $inb->brIf($inb->icmp('sge', $next, $len), $past, $ok);
        $past->call('__mir_array_ptr_set', Type::void(), [$arr, $len]);
        $past->br($off);
        $ok->call('__mir_array_ptr_set', Type::void(), [$arr, $next]);
        $ok->ret($next);
        $off->ret(Value::int(Type::i64(), -1));
    }

    /**
     * `__mir_array_key_at(arr, i) -> i64` — key at slot/entry i for
     * foreach. PACKED: the implicit int index i. HASHED: the entry key
     * field (int value, or a string ptr reinterpreted as i64).
     */
    private function emitKeyAt(): void
    {
        $fn = $this->module->func('__mir_array_key_at', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $i = $fn->param(Type::i64(), 'i');
        $e = $fn->block('entry');
        $packed = $fn->block('packed');
        $hashed = $fn->block('hashed');
        $flags = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $e->brIf($e->icmp('ne', $this->hashedBit($e, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);
        $packed->ret($i);
        $hashed->ret($hashed->load(Type::i64(), $this->entryAddr($hashed, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET)));
    }

    /**
     * `__mir_array_key_cell_at(arr, i) -> i64` — like key_at, but the key is
     * returned NaN-boxed as a cell (PACKED/int key → box_int; HASHED string key
     * → box_ptr). foreach over a `mixed`/cell array needs a tagged key so a
     * downstream `$ks[] = $k` / echo dispatches by type (an int-keyed and a
     * string-keyed entry can't share a raw i64 carrier). Tag math is inlined
     * (PAYLOAD_MASK | tagBits), matching __manticore_box_int/box_ptr.
     */
    private function emitKeyCellAt(): void
    {
        $fn = $this->module->func('__mir_array_key_cell_at', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $i = $fn->param(Type::i64(), 'i');
        $e = $fn->block('entry');
        $packed = $fn->block('packed');
        $hashed = $fn->block('hashed');
        $hstr = $fn->block('hstr');
        $hint = $fn->block('hint');
        $mask = Value::int(Type::i64(), 281474976710655);
        $intTag = Value::int(Type::i64(), -4222124650659840);
        $ptrTag = Value::int(Type::i64(), -3377699720527872);
        $flags = $e->load(Type::i64(), $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $e->brIf($e->icmp('ne', $this->hashedBit($e, $flags), Value::int(Type::i64(), 0)), $hashed, $packed);
        $packed->ret($packed->or_($packed->and_($i, $mask), $intTag));
        $kind = $hashed->load(Type::i64(), $this->entryAddr($hashed, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hashed->brIf($hashed->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $hstr, $hint);
        $sk = $hstr->load(Type::i64(), $this->entryAddr($hstr, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hstr->ret($hstr->or_($hstr->and_($sk, $mask), $ptrTag));
        // A HASHED int key may be ANY i64 — box it overflow-aware so a key
        // past 2^47 rides a heap bigint (nibble 5) instead of masking to 48
        // bits and reading back as a truncated/-1 value. (The packed arm above
        // keeps the inline mask: a packed key is an index 0..len-1, always in
        // range.) The de-cellify side in `cellKeyRuntime` mirrors this via
        // `__mir_ckey_unbox_int`.
        $ik = $hint->load(Type::i64(), $this->entryAddr($hint, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hint->ret($hint->call('__mir_ckey_box_int', Type::i64(), [$ik]));
    }

    /**
     * `__mir_ckey_box_int(v) -> i64` / `__mir_ckey_unbox_int(v) -> i64` — the
     * overflow-aware int box/unbox used by the cell-KEY path, duplicated here
     * (rather than calling the `needsBoxInt`-gated `__manticore_box_int`)
     * because the array runtime is ALWAYS emitted and must not depend on a
     * gated helper. A key that fits signed-48 rides inline (tag 1); a larger
     * one is stored in a counted heap box and tagged nibble 5, exactly like the
     * general int box ({@see MemoryAbi::CELL_TAG_BIGINT}).
     */
    private function emitCkeyBoxInt(): void
    {
        $fn = $this->module->func('__mir_ckey_box_int', Type::i64());
        $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $e->raw('  %s = shl i64 %v, 16');
        $e->raw('  %se = ashr i64 %s, 16');
        $e->raw('  %fits = icmp eq i64 %se, %v');
        $e->raw('  br i1 %fits, label %inl, label %heap');
        $inl = $fn->block('inl');
        $inl->raw('  %m = and i64 %v, 281474976710655');
        $inl->raw('  %b = or i64 %m, -4222124650659840');
        $inl->raw('  ret i64 %b');
        $heap = $fn->block('heap');
        $heap->raw('  %p = call ptr @malloc(i64 ' . (string)MemoryAbi::BIGINT_BOX_SIZE . ')');
        // Count 0: both callers are READS (`key_cell_at`, `elem_decode`) that hand
        // out a borrow, so the box they mint has no owner yet — the first
        // consumer that keeps it retains it (0 → 1) and its drop frees it.
        $heap->raw('  store i64 0, ptr %p');
        $heap->raw('  %vp = getelementptr inbounds i8, ptr %p, i64 ' . (string)MemoryAbi::BIGINT_BOX_VALUE_OFFSET);
        $heap->raw('  store i64 %v, ptr %vp');
        $heap->raw('  %pi = ptrtoint ptr %vp to i64');
        $heap->raw('  %pm = and i64 %pi, 281474976710655');
        $heap->raw('  %pb = or i64 %pm, -3096224743817216');
        $heap->raw('  ret i64 %pb');
    }

    private function emitCkeyUnboxInt(): void
    {
        $fn = $this->module->func('__mir_ckey_unbox_int', Type::i64());
        $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $e->raw('  %sh = lshr i64 %v, 48');
        $e->raw('  %nib = and i64 %sh, 15');
        $e->raw('  %big = icmp eq i64 %nib, 5');
        $e->raw('  br i1 %big, label %fromheap, label %inl');
        $fh = $fn->block('fromheap');
        $fh->raw('  %pm = and i64 %v, 281474976710655');
        $fh->raw('  %hp = inttoptr i64 %pm to ptr');
        $fh->raw('  %hv = load i64, ptr %hp');
        $fh->raw('  ret i64 %hv');
        $inl = $fn->block('inl');
        $inl->raw('  %s2 = shl i64 %v, 16');
        $inl->raw('  %r = ashr i64 %s2, 16');
        $inl->raw('  ret i64 %r');
    }

    /**
     * `__mir_bag_set_str(bag, key, v) -> ptr` — a dynamic-property store. A
     * REF cell (`$o->{$k} = &$x`) replaces the binding; any other value
     * writes THROUGH a reference the property already holds, dropping what the
     * box held, as an element store does. Otherwise `__mir_array_set_str`.
     */
    private function emitBagSetStr(): void
    {
        $i64 = Type::i64();
        $fn = $this->module->func('__mir_bag_set_str', Type::ptr());
        $bag = $fn->param(Type::ptr(), 'bag');
        $key = $fn->param(Type::ptr(), 'key');
        $v = $fn->param($i64, 'v');
        $e = $fn->block('entry');
        $look = $fn->block('look');
        $hit = $fn->block('hit');
        $thru = $fn->block('thru');
        $set = $fn->block('set');
        $e->brIf($this->isRefCellIr($e, $v), $set, $look);
        $pos = $look->call('__mir_array_pos_str', $i64, [$bag, $key, Value::int($i64, 0), Value::int($i64, 0)]);
        $look->brIf($look->icmp('sge', $pos, Value::int($i64, 0)), $hit, $set);
        $w = $hit->call('__mir_array_raw_value_at', $i64, [$bag, $pos]);
        $hit->brIf($this->isRefCellIr($hit, $w), $thru, $set);
        $bp = $thru->inttoptr($thru->and_($w, Value::int($i64, MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $old = $thru->load($i64, $bp);
        $thru->store($v, $bp);
        $thru->call('__mir_cell_drop', Type::void(), [$old]);
        $thru->ret($bag);
        $set->ret($set->call('__mir_array_set_str', Type::ptr(),
            [$bag, $key, $v, Value::int($i64, 0), Value::int($i64, 0)]));

        // `__mir_bag_get_str(bag, key) -> i64` — a dynamic-property read: the
        // value, through a reference the property holds.
        $fn = $this->module->func('__mir_bag_get_str', $i64);
        $bag = $fn->param(Type::ptr(), 'bag');
        $key = $fn->param(Type::ptr(), 'key');
        $e = $fn->block('entry');
        $w = $e->call('__mir_array_get_str', $i64, [$bag, $key, Value::int($i64, 0), Value::int($i64, 0)]);
        $e->ret($e->call('__mir_deref_cell', $i64, [$w]));
    }

    /**
     * `__mir_array_spread_into(dst, src) -> ptr` — merge every entry of `src`
     * into `dst` with PHP array-spread key semantics (8.1+): STRING keys are
     * preserved (a later duplicate overwrites), INTEGER keys are renumbered
     * (appended). PACKED src is all-int → append; HASHED src dispatches per
     * entry KIND. Returns the (possibly relocated) dst buffer.
     */
    private function emitSpreadInto(): void
    {
        $fn = $this->module->func('__mir_array_spread_into', Type::ptr());
        $dst = $fn->param(Type::ptr(), 'dst');
        $src = $fn->param(Type::ptr(), 'src');
        $e = $fn->block('entry');
        $cond = $fn->block('sp_cond');
        $body = $fn->block('sp_body');
        $isStr = $fn->block('sp_isstr');
        $doStr = $fn->block('sp_str');
        $doInt = $fn->block('sp_int');
        $nextb = $fn->block('sp_next');
        $end = $fn->block('sp_end');
        $dSlot = $e->alloca(Type::ptr(), 'd');
        $iSlot = $e->alloca(Type::i64(), 'i');
        $vSlot = $e->alloca(Type::i64(), 'v');
        $e->store($dst, $dSlot);
        $e->store(Value::int(Type::i64(), 0), $iSlot);
        $prep = $fn->block('sp_prep');
        $adopt = $fn->block('sp_adopt');
        $e->brIf($e->icmp('eq', $src, Value::null()), $end, $prep);
        // An EMPTY, undescribed destination (an erased literal's buffer) takes
        // the source's words verbatim, so it takes the source's hint and
        // ownership repr with them — as `__mir_array_union` does for an empty
        // left side. Left at 0 it held them under no description and its
        // release dropped none of them.
        $dfp = $this->hdr($prep, $dst, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $dfl = $prep->load(Type::i64(), $dfp);
        $sfl = $prep->load(Type::i64(), $this->hdr($prep, $src, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hintM = Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $zero0 = Value::int(Type::i64(), 0);
        $undesc = $prep->and_(
            $prep->icmp('eq', $prep->and_($dfl, $hintM), $zero0),
            $prep->icmp('ne', $prep->and_($sfl, $hintM), $zero0));
        $prep->brIf($prep->and_($undesc, $prep->icmp('eq', $prep->load(Type::i64(), $dst), $zero0)), $adopt, $cond);
        $descM = MemoryAbi::ARRAY_ELEM_HINT_MASK | MemoryAbi::ARRAY_REPR_MASK;
        $adopt->store($adopt->or_($adopt->and_($dfl, Value::int(Type::i64(), ~$descM)),
            $adopt->and_($sfl, Value::int(Type::i64(), $descM))), $dfp);
        $adopt->br($cond);
        // live_len compacts out tombstones so the merge walks only live entries.
        $len = $cond->call('__mir_array_live_len', Type::i64(), [$src]);
        $i = $cond->load(Type::i64(), $iSlot);
        $cond->brIf($cond->icmp('sge', $i, $len), $end, $body);
        $iv = $body->load(Type::i64(), $iSlot);
        $val = $body->call('__mir_array_value_at', Type::i64(), [$src, $iv]);
        // A REF element another binding still names stays a REF in the copy, as
        // php's spread keeps it (`[...$refs]`); one only the source holds is the value.
        $raw = $body->call('__mir_array_raw_value_at', Type::i64(), [$src, $iv]);
        $nib = $body->and_($body->lshr($raw, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isRef = $body->and_($body->icmp('ugt', $raw, Value::int(Type::i64(), -4503599627370496)),
            $body->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF)));
        $isRef = $body->and_($isRef, $body->icmp('eq', $body->and_($sfl, $hintM),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)));
        $refChk = $fn->block('sp_refchk');
        $refJoin = $fn->block('sp_refjoin');
        $body->brIf($isRef, $refChk, $refJoin);
        $shared = $refChk->call('__mir_ref_shared', Type::i1(), [
            $refChk->inttoptr($refChk->and_($raw, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr())]);
        $kept = $refChk->select($shared, $raw, $val);
        $refChk->br($refJoin);
        $vphi = $refJoin->phi(Type::i64());
        $vphi->addIncoming($val, $body);
        $vphi->addIncoming($kept, $refChk);
        $body = $refJoin;
        $val = $vphi->value();
        // The destination is a buffer of its own and owns what lands in it
        // ({@see Debug::$rcBufferOnly}); the words were copied, not their
        // counts. The spread's result released every element it never took.
        $body = $this->emitRetainByHintOrRepr($fn, $body, $val, $src, 'sp');
        // Two DESCRIBED buffers whose hints disagree (an `obj` source spread
        // into a cell literal, a cell source into an `obj` one): a raw copy
        // would leave words the destination's hint misreads — its release then
        // drops nothing, or drops a raw pointer as a cell. The source word is
        // boxed by its own hint (the count it carries is the cell's, a wide
        // int becomes the destination's own box) and stored the way
        // `__mir_elem_encode` stores any cell, cellifying a raw destination.
        $body->store($val, $vSlot);
        $hd = $body->and_($body->load(Type::i64(), $this->hdr($body, $body->load(Type::ptr(), $dSlot), MemoryAbi::ARRAY_FLAGS_OFFSET)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $hs = $this->decodeHint($body, $src);
        $mism = $body->and_(
            $body->and_($body->icmp('ne', $hd, Value::int(Type::i64(), 0)), $body->icmp('ne', $hs, Value::int(Type::i64(), 0))),
            $body->icmp('ne', $hd, $hs));
        $conv = $fn->block('sp_conv');
        $put = $fn->block('sp_put');
        $body->brIf($mism, $conv, $put);
        $boxed = $conv->call('__mir_box_by_repr', Type::i64(), [$val, $hs]);
        $conv->store($conv->call('__mir_elem_encode', Type::i64(), [$conv->load(Type::ptr(), $dSlot), $boxed]), $vSlot);
        $conv->br($put);
        $body = $put;
        $val = $body->load(Type::i64(), $vSlot);
        $flags = $body->load(Type::i64(), $this->hdr($body, $src, MemoryAbi::ARRAY_FLAGS_OFFSET));
        // packed (flags==0) → implicit int key → renumber; hashed → check KIND
        $body->brIf($body->icmp('eq', $this->hashedBit($body, $flags), Value::int(Type::i64(), 0)), $doInt, $isStr);
        $kind = $isStr->load(Type::i64(), $this->entryAddr($isStr, $src, $iv, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $isStr->brIf($isStr->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $doStr, $doInt);
        $key = $doStr->load(Type::ptr(), $this->entryAddr($doStr, $src, $iv, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $d1 = $doStr->load(Type::ptr(), $dSlot);
        $ns = $doStr->call('__mir_array_set_str', Type::ptr(),
            [$d1, $key, $val, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $doStr->store($ns, $dSlot);
        $doStr->br($nextb);
        $d2 = $doInt->load(Type::ptr(), $dSlot);
        $na = $doInt->call('__mir_array_append', Type::ptr(), [$d2, $val]);
        $doInt->store($na, $dSlot);
        $doInt->br($nextb);
        $nextb->store($nextb->add($nextb->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $nextb->br($cond);
        $end->ret($end->load(Type::ptr(), $dSlot));
    }

    /**
     * `__mir_array_implode_int(sep, arr) -> ptr` — join RAW-int elements.
     * Two passes (digit-count sum for the exact allocation, then format), but
     * each element is loaded INLINE (packed slot / hashed value, mode selected
     * once) rather than through an out-of-line `__mir_array_value_at` CALL — the
     * old version paid FOUR calls per element (value_at ×2 + int_len + int_fmt),
     * making a vec[int] implode ~11× SLOWER than php (0.09×). Now 2 calls per
     * element (int_len + int_fmt), matching the fast json int path.
     */
    private function emitImplodeInt(): void
    {
        $fn = $this->module->func('__mir_array_implode_int', Type::ptr());
        $sep = $fn->param(Type::ptr(), 'sep');
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $empty = $fn->block('ii_empty');
        $init = $fn->block('ii_init');
        $sh = $fn->block('ii_sum_head');
        $sb = $fn->block('ii_sum_body');
        $al = $fn->block('ii_alloc');
        $ch = $fn->block('ii_cpy_head');
        $cb = $fn->block('ii_cpy_body');
        $csep = $fn->block('ii_cpy_sep');
        $cval = $fn->block('ii_cpy_val');
        $done = $fn->block('ii_done');

        // live_len compacts out tombstones (holes) first so the two passes see
        // a clean 0..len entry range.
        $len = $e->call('__mir_array_live_len', Type::i64(), [$arr]);
        // implode(sep, []) === "" — same empty guard as the string variant
        // (negative size math would route str_alloc to a wrapped tiny malloc).
        $e->brIf($e->icmp('sle', $len, Value::int(Type::i64(), 0)), $empty, $init);
        $eb = $empty->call('__mir_str_alloc', Type::ptr(), [Value::int(Type::i64(), 1)]);
        $empty->store(Value::int(Type::i8(), 0), $eb);
        $empty->ret($eb);

        // Element stride / bias chosen ONCE from the mode (PACKED 8B slot vs
        // HASHED 24B entry value) — the loop then loads each element inline.
        $flags = $init->load(Type::i64(), $this->hdr($init, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $ishash = $init->icmp('ne', $this->hashedBit($init, $flags), Value::int(Type::i64(), 0));
        $stride = $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bias = $init->add(
            $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $seplen = $init->call('__mir_strlen', Type::i64(), [$sep]);
        $accSlot = $init->alloca(Type::i64(), 'ii_acc');
        $iSlot = $init->alloca(Type::i64(), 'ii_i');
        $offSlot = $init->alloca(Type::i64(), 'ii_off');
        $init->store(Value::int(Type::i64(), 0), $accSlot);
        $init->store(Value::int(Type::i64(), 0), $iSlot);
        $init->br($sh);
        $i = $sh->load(Type::i64(), $iSlot);
        $sh->brIf($sh->icmp('sge', $i, $len), $al, $sb);
        $vaddr = $sb->gep(Type::i8(), $arr, [$sb->add($bias, $sb->mul($i, $stride))]);
        $v = $sb->load(Type::i64(), $vaddr);
        $n = $sb->call('__mir_int_len', Type::i64(), [$v]);
        $sb->store($sb->add($sb->load(Type::i64(), $accSlot), $n), $accSlot);
        $sb->store($sb->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $sb->br($sh);

        $acc = $al->load(Type::i64(), $accSlot);
        $seps = $al->mul($seplen, $al->sub($len, Value::int(Type::i64(), 1)));
        $total = $al->add($al->add($acc, $seps), Value::int(Type::i64(), 1));
        $buf = $al->call('__mir_str_alloc', Type::ptr(), [$total]);
        $al->store(Value::int(Type::i64(), 0), $iSlot);
        $al->store(Value::int(Type::i64(), 0), $offSlot);
        $al->br($ch);
        $i2 = $ch->load(Type::i64(), $iSlot);
        $ch->brIf($ch->icmp('sge', $i2, $len), $done, $cb);
        $cb->brIf($cb->icmp('eq', $i2, Value::int(Type::i64(), 0)), $cval, $csep);
        $off0 = $csep->load(Type::i64(), $offSlot);
        $dsts = $csep->gep(Type::i8(), $buf, [$off0]);
        $csep->call('memcpy', Type::ptr(), [$dsts, $sep, $seplen]);
        $csep->store($csep->add($off0, $seplen), $offSlot);
        $csep->br($cval);
        $vaddr2 = $cval->gep(Type::i8(), $arr, [$cval->add($bias, $cval->mul($i2, $stride))]);
        $v2 = $cval->load(Type::i64(), $vaddr2);
        $n2 = $cval->call('__mir_int_len', Type::i64(), [$v2]);
        $off1 = $cval->load(Type::i64(), $offSlot);
        $cval->call('__mir_int_fmt', Type::void(), [$buf, $off1, $v2]);
        $cval->store($cval->add($off1, $n2), $offSlot);
        $cval->store($cval->add($i2, Value::int(Type::i64(), 1)), $iSlot);
        $cval->br($ch);

        $offF = $done->load(Type::i64(), $offSlot);
        $done->store(Value::int(Type::i8(), 0), $done->gep(Type::i8(), $buf, [$offF]));
        $done->call('__mir_str_set_len', Type::void(), [$buf, $offF]);
        $done->ret($buf);
    }

    /**
     * `__mir_array_in_str(arr, needle) -> i1` — strict `in_array` of a string
     * over a string vec. One linear scan with the element loaded INLINE (packed
     * slot / hashed value, mode and the cell-payload mask chosen once) and the
     * compare done as pointer, header length, then bytes — no per-element
     * retain/release of the element, no `__mir_str_eq_ns` call chain. A null
     * element or needle matches only another null (the same word), as
     * `__mir_str_eq_ns` does.
     */
    private function emitInArrayStr(string $name = '__mir_array_in_str', bool $pos = false): void
    {
        $fn = $this->module->func($name, $pos ? Type::i64() : Type::i1());
        $arr = $fn->param(Type::ptr(), 'arr');
        $needle = $fn->param(Type::i64(), 'needle');
        $e = $fn->block('entry');
        $miss = $fn->block('ia_miss');
        $hit = $fn->block('ia_hit');
        $init = $fn->block('ia_init');
        $nl0 = $fn->block('ia_nl0');
        $nl1 = $fn->block('ia_nl1');
        $go = $fn->block('ia_go');
        $head = $fn->block('ia_head');
        $body = $fn->block('ia_body');
        $c1 = $fn->block('ia_c1');
        $c2 = $fn->block('ia_c2');
        $c3 = $fn->block('ia_c3');
        $next = $fn->block('ia_next');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $miss, $init);
        $miss->ret($pos ? Value::int(Type::i64(), -1) : Value::int(Type::i1(), 0));
        if (!$pos) { $hit->ret(Value::int(Type::i1(), 1)); }

        $len = $init->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $init->load(Type::i64(), $this->hdr($init, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $ishash = $init->icmp('ne', $this->hashedBit($init, $flags), Value::int(Type::i64(), 0));
        $stride = $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bias = $init->add(
            $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        // A cell-element buffer stores tagged words: the payload is the low 48
        // bits (what `__mir_elem_untag` strips); a raw buffer is used as is.
        $isCell = $init->icmp('eq', $this->elemHint($init, $arr), Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $mask = $init->select($isCell, Value::int(Type::i64(), 281474976710655), Value::int(Type::i64(), -1));
        $nlSlot = $init->alloca(Type::i64(), 'ia_nlen');
        $iSlot = $init->alloca(Type::i64(), 'ia_i');
        $init->store(Value::int(Type::i64(), 0), $iSlot);
        if ($pos) { $hit->ret($hit->load(Type::i64(), $iSlot)); }
        $init->brIf($init->icmp('eq', $needle, Value::int(Type::i64(), 0)), $nl0, $nl1);
        $nl0->store(Value::int(Type::i64(), 0), $nlSlot);
        $nl0->br($go);
        $np = $nl1->inttoptr($needle, Type::ptr());
        $nl1->store($nl1->call('__mir_strlen', Type::i64(), [$np]), $nlSlot);
        $nl1->br($go);
        $go->br($head);

        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $miss, $body);
        $slot = $body->gep(Type::i8(), $arr, [$body->add($bias, $body->mul($i, $stride))]);
        $p = $body->and_($body->load(Type::i64(), $slot), $mask);
        $body->brIf($body->icmp('eq', $p, $needle), $hit, $c1);
        $anyNull = $c1->or_(
            $c1->icmp('eq', $p, Value::int(Type::i64(), 0)),
            $c1->icmp('eq', $needle, Value::int(Type::i64(), 0)),
        );
        $c1->brIf($anyNull, $next, $c2);
        $pp = $c2->inttoptr($p, Type::ptr());
        $pl = $c2->call('__mir_strlen', Type::i64(), [$pp]);
        $nlen = $c2->load(Type::i64(), $nlSlot);
        $c2->brIf($c2->icmp('eq', $pl, $nlen), $c3, $next);
        $np2 = $c3->inttoptr($needle, Type::ptr());
        $pp3 = $c3->inttoptr($p, Type::ptr());
        $cmp = $c3->call('memcmp', Type::i32(), [$pp3, $np2, $c3->load(Type::i64(), $nlSlot)]);
        $c3->brIf($c3->icmp('eq', $cmp, Value::int(Type::i32(), 0)), $hit, $next);
        $next->store($next->add($next->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
    }

    /**
     * `__mir_array_implode_float(sep, arr, fallback) -> ptr` — join RAW-float
     * elements. A float whose `%.14G` form is plain digits — an integral or
     * `.5` value below 1e13, which is exactly what fits the 14 significant
     * digits — is written straight into the result: the integer part through
     * the shared int formatter, then `.5`. Anything else (fraction with other
     * digits, huge, non-finite, `-0`) goes through `__mir_float_to_str` and is
     * copied in, so the text is the one `echo` prints. A buffer that is not a
     * raw-float one (`fallback` is `__mir_array_implode_cell`) is joined there.
     *
     * The buffer holds `len * (seplen + 16) + 1` bytes — the widest fast-path
     * element is 16 — and a slow element regrows it to keep that bound for the
     * elements still to come, so the fast path never checks capacity.
     */
    private function emitImplodeFloat(): void
    {
        $fn = $this->module->func('__mir_array_implode_float', Type::ptr());
        $sep = $fn->param(Type::ptr(), 'sep');
        $arr = $fn->param(Type::ptr(), 'arr');
        $fb = $fn->param(Type::ptr(), 'fb');
        $e = $fn->block('entry');
        $empty = $fn->block('if_empty');
        $chk = $fn->block('if_chk');
        $fall = $fn->block('if_fall');
        $init = $fn->block('if_init');
        $head = $fn->block('if_head');
        $body = $fn->block('if_body');
        $fcheck = $fn->block('if_fcheck');
        $fast = $fn->block('if_fast');
        $fneg = $fn->block('if_fneg');
        $fdig = $fn->block('if_fdig');
        $fhalf = $fn->block('if_fhalf');
        $fdone = $fn->block('if_fdone');
        $slow = $fn->block('if_slow');
        $grow = $fn->block('if_grow');
        $scopy = $fn->block('if_scopy');
        $next = $fn->block('if_next');
        $done = $fn->block('if_done');

        $len = $e->call('__mir_array_live_len', Type::i64(), [$arr]);
        $e->brIf($e->icmp('sle', $len, Value::int(Type::i64(), 0)), $empty, $chk);
        $eb = $empty->call('__mir_str_alloc', Type::ptr(), [Value::int(Type::i64(), 1)]);
        $empty->store(Value::int(Type::i8(), 0), $eb);
        $empty->ret($eb);

        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hint = $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $chk->brIf($chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT)), $init, $fall);
        $fall->ret($fall->callIndirect($fb, Type::ptr(), [Type::ptr(), Type::ptr()], [$sep, $arr]));

        $ishash = $init->icmp('ne', $this->hashedBit($init, $flags), Value::int(Type::i64(), 0));
        $stride = $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bias = $init->add(
            $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $seplen = $init->call('__mir_strlen', Type::i64(), [$sep]);
        $per = $init->add($seplen, Value::int(Type::i64(), 16));
        $cap0 = $init->add($init->mul($len, $per), Value::int(Type::i64(), 1));
        $buf0 = $init->call('__mir_str_alloc', Type::ptr(), [$cap0]);
        $bufSlot = $init->alloca(Type::ptr(), 'if_buf');
        $capSlot = $init->alloca(Type::i64(), 'if_cap');
        $wSlot = $init->alloca(Type::i64(), 'if_w');
        $iSlot = $init->alloca(Type::i64(), 'if_i');
        $init->store($buf0, $bufSlot);
        $init->store($cap0, $capSlot);
        $init->store(Value::int(Type::i64(), 0), $wSlot);
        $init->store(Value::int(Type::i64(), 0), $iSlot);
        $init->br($head);

        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $done, $body);

        // The separator goes in first (not before element 0); capacity for it
        // is part of the per-element bound, so no check.
        $isFirst = $body->icmp('eq', $i, Value::int(Type::i64(), 0));
        $sepn = $body->select($isFirst, Value::int(Type::i64(), 0), $seplen);
        $w0 = $body->load(Type::i64(), $wSlot);
        $b0 = $body->load(Type::ptr(), $bufSlot);
        $body->call('memcpy', Type::ptr(), [$body->gep(Type::i8(), $b0, [$w0]), $sep, $sepn]);
        $w1 = $body->add($w0, $sepn);
        $body->store($w1, $wSlot);
        $word = $body->load(Type::i64(), $body->gep(Type::i8(), $arr, [$body->add($bias, $body->mul($i, $stride))]));
        $d = $body->bitcast($word, Type::f64());
        $isNeg = $body->icmp('slt', $word, Value::int(Type::i64(), 0));
        $a = $body->select($isNeg, $body->fsub(Value::float(Type::f64(), 0.0), $d), $d);
        // `olt` is false for NaN and for INF, which keeps both off the fast path
        // before the conversions below see them.
        $body->brIf($body->fcmp('olt', $a, Value::float(Type::f64(), 1.0e13)), $fcheck, $slow);

        $w2 = $fcheck->fmul($a, Value::float(Type::f64(), 2.0));
        $iw = $fcheck->fptosi($w2, Type::i64());
        $exact = $fcheck->fcmp('oeq', $fcheck->sitofp($iw, Type::f64()), $w2);
        // "-0" (and a negative that rounds to it) is not the digits "0".
        $negZero = $fcheck->and_($isNeg, $fcheck->icmp('eq', $iw, Value::int(Type::i64(), 0)));
        $okFast = $fcheck->and_($exact, $fcheck->icmp('eq', $negZero, Value::int(Type::i1(), 0)));
        $fcheck->brIf($okFast, $fast, $slow);

        $ip = $fast->ashr($iw, Value::int(Type::i64(), 1));
        $half = $fast->and_($iw, Value::int(Type::i64(), 1));
        $wf = $fast->load(Type::i64(), $wSlot);
        $bf = $fast->load(Type::ptr(), $bufSlot);
        $fast->brIf($isNeg, $fneg, $fdig);
        $fneg->store(Value::int(Type::i8(), 45), $fneg->gep(Type::i8(), $bf, [$wf]));
        $fneg->store($fneg->add($wf, Value::int(Type::i64(), 1)), $wSlot);
        $fneg->br($fdig);
        $wd = $fdig->load(Type::i64(), $wSlot);
        $nd = $fdig->call('__mir_int_len', Type::i64(), [$ip]);
        $fdig->call('__mir_int_fmt', Type::void(), [$bf, $wd, $ip]);
        $wd2 = $fdig->add($wd, $nd);
        $fdig->store($wd2, $wSlot);
        $fdig->brIf($fdig->icmp('ne', $half, Value::int(Type::i64(), 0)), $fhalf, $fdone);
        $dot = $fhalf->gep(Type::i8(), $bf, [$wd2]);
        $fhalf->store(Value::int(Type::i8(), 46), $dot);
        $fhalf->store(Value::int(Type::i8(), 53), $fhalf->gep(Type::i8(), $bf, [$fhalf->add($wd2, Value::int(Type::i64(), 1))]));
        $fhalf->store($fhalf->add($wd2, Value::int(Type::i64(), 2)), $wSlot);
        $fhalf->br($next);
        $fdone->br($next);

        $str = $slow->call('__mir_float_to_str', Type::ptr(), [$d]);
        $sl = $slow->call('__mir_strlen', Type::i64(), [$str]);
        $ws = $slow->load(Type::i64(), $wSlot);
        $cap = $slow->load(Type::i64(), $capSlot);
        $left = $slow->sub($slow->sub($len, $i), Value::int(Type::i64(), 1));
        $need = $slow->add(
            $slow->add($ws, $sl),
            $slow->add($slow->mul($left, $per), Value::int(Type::i64(), 1)),
        );
        $slow->brIf($slow->icmp('ugt', $need, $cap), $grow, $scopy);
        $nbuf = $grow->call('__mir_str_alloc', Type::ptr(), [$need]);
        $obuf = $grow->load(Type::ptr(), $bufSlot);
        $grow->call('memcpy', Type::ptr(), [$nbuf, $obuf, $ws]);
        $grow->call('__mir_rc_release_s', Type::void(), [$obuf]);
        $grow->store($nbuf, $bufSlot);
        $grow->store($need, $capSlot);
        $grow->br($scopy);
        $bs = $scopy->load(Type::ptr(), $bufSlot);
        $scopy->call('memcpy', Type::ptr(), [$scopy->gep(Type::i8(), $bs, [$ws]), $str, $sl]);
        $scopy->store($scopy->add($ws, $sl), $wSlot);
        $scopy->call('__mir_rc_release_s', Type::void(), [$str]);
        $scopy->br($next);

        $next->store($next->add($next->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);

        $wend = $done->load(Type::i64(), $wSlot);
        $bend = $done->load(Type::ptr(), $bufSlot);
        $done->store(Value::int(Type::i8(), 0), $done->gep(Type::i8(), $bend, [$wend]));
        $done->call('__mir_str_set_len', Type::void(), [$bend, $wend]);
        $done->ret($bend);
    }

    /**
     * `__mir_array_in_word(arr, needle, kind, isFloat) -> i1` — `in_array` of an
     * int / float / bool over a vec of the same kind. `kind` is the element
     * hint code the static type promises. A buffer carrying exactly that hint
     * is read raw (packed slot or hashed value, stride chosen once); any other
     * buffer — a cellified one — has each element unboxed by `kind` first, as a
     * foreach over the same type does. Integers and bools compare as words; a
     * float compares as a double, so `NAN` matches nothing and `0.0 == -0.0`.
     */
    private function emitInArrayWord(string $name = '__mir_array_in_word', bool $pos = false): void
    {
        $fn = $this->module->func($name, $pos ? Type::i64() : Type::i1());
        $arr = $fn->param(Type::ptr(), 'arr');
        $needle = $fn->param(Type::i64(), 'needle');
        $kind = $fn->param(Type::i64(), 'kind');
        $isF = $fn->param(Type::i64(), 'isf');
        $e = $fn->block('entry');
        $miss = $fn->block('iw_miss');
        $hit = $fn->block('iw_hit');
        $init = $fn->block('iw_init');
        $head = $fn->block('iw_head');
        $body = $fn->block('iw_body');
        $slow = $fn->block('iw_slow');
        $cmp = $fn->block('iw_cmp');
        $fcmp = $fn->block('iw_fcmp');
        $icmp = $fn->block('iw_icmp');
        $next = $fn->block('iw_next');
        $chunkSel = $fn->block('iw_chunk');
        $iHead = $fn->block('iw_ihead');
        $iBody = $fn->block('iw_ibody');
        $iNext = $fn->block('iw_inext');
        $fHead = $fn->block('iw_fhead');
        $fBody = $fn->block('iw_fbody');
        $fNext = $fn->block('iw_fnext');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $miss, $init);
        $miss->ret($pos ? Value::int(Type::i64(), -1) : Value::int(Type::i1(), 0));
        if (!$pos) { $hit->ret(Value::int(Type::i1(), 1)); }

        $len = $init->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $init->load(Type::i64(), $this->hdr($init, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $ishash = $init->icmp('ne', $this->hashedBit($init, $flags), Value::int(Type::i64(), 0));
        $stride = $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bias = $init->add(
            $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $hint = $init->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $raw = $init->icmp('eq', $hint, $kind);
        $nd = $init->bitcast($needle, Type::f64());
        $iSlot = $init->alloca(Type::i64(), 'iw_i');
        $init->store(Value::int(Type::i64(), 0), $iSlot);
        if ($pos) { $hit->ret($hit->load(Type::i64(), $iSlot)); }
        // A raw PACKED buffer is swept eight words at a time with no branch
        // inside the group, which LLVM turns into vector compares; only the
        // group result is tested. The tail (and every other buffer shape) takes
        // the one-element loop below.
        $packedRaw = $init->and_($raw, $init->icmp('eq', $ishash, Value::int(Type::i1(), 0)));
        $init->brIf($packedRaw, $chunkSel, $head);
        $chunkSel->brIf($chunkSel->icmp('ne', $isF, Value::int(Type::i64(), 0)), $fHead, $iHead);
        // (two typed passes, not a loop over `[[$iHead, …, false], …]` tuples: those bind cells)
        for ($g = 0; $g < 2; $g++) {
            $isFloat = $g === 1;
            $ch = $isFloat ? $fHead : $iHead;
            $cb = $isFloat ? $fBody : $iBody;
            $cn = $isFloat ? $fNext : $iNext;
            $ci = $ch->load(Type::i64(), $iSlot);
            $ni = $ch->add($ci, Value::int(Type::i64(), 8));
            $ch->brIf($ch->icmp('sgt', $ni, $len), $head, $cb);
            $any = null;
            for ($k = 0; $k < 8; $k++) {
                $slotK = $cb->gep(Type::i8(), $arr, [$cb->add(
                    Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
                    $cb->mul($cb->add($ci, Value::int(Type::i64(), $k)), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
                )]);
                $wk = $cb->load(Type::i64(), $slotK);
                $eqk = $isFloat
                    ? $cb->fcmp('oeq', $cb->bitcast($wk, Type::f64()), $nd)
                    : $cb->icmp('eq', $wk, $needle);
                $any = $any === null ? $eqk : $cb->or_($any, $eqk);
            }
            // A position search re-scans the matching group element-wise for its index.
            $cb->brIf($any, $pos ? $head : $hit, $cn);
            $cn->store($ni, $iSlot);
            $cn->br($ch);
        }
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $miss, $body);
        $w = $body->load(Type::i64(), $body->gep(Type::i8(), $arr, [$body->add($bias, $body->mul($i, $stride))]));
        $body->brIf($raw, $cmp, $slow);
        $u = $slow->call('__mir_elem_untag_kind', Type::i64(), [$arr, $w, $kind]);
        $slow->br($cmp);
        $phi = $cmp->phi(Type::i64());
        $phi->addIncoming($w, $body);
        $phi->addIncoming($u, $slow);
        $v = $phi->value();
        $cmp->brIf($cmp->icmp('ne', $isF, Value::int(Type::i64(), 0)), $fcmp, $icmp);
        $fcmp->brIf($fcmp->fcmp('oeq', $fcmp->bitcast($v, Type::f64()), $nd), $hit, $next);
        $icmp->brIf($icmp->icmp('eq', $v, $needle), $hit, $next);
        $next->store($next->add($next->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
    }

    /**
     * `__mir_array_pop(arr) -> i64` — remove & return the last element;
     * 0 on empty/NULL. Decrements len in place (no relocation). The
     * popped value's rc / a hashed key are not dropped yet (Stage 3).
     */
    private function emitPop(): void
    {
        $fn = $this->module->func('__mir_array_pop', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $go = $fn->block('go');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        // Compact first so "the last entry" is a live one, not a tombstone.
        $len = $chk->call('__mir_array_live_len', Type::i64(), [$arr]);
        $chk->brIf($chk->icmp('sle', $len, Value::int(Type::i64(), 0)), $z, $go);
        $nl = $go->sub($len, Value::int(Type::i64(), 1));
        // Surgical index repair (last entry: backshift only, nothing to sweep);
        // PACKED / no-index arrays no-op inside.
        $go->call('__mir_array_index_unset', Type::void(), [$arr, $nl]);
        $v = $go->call('__mir_array_value_at', Type::i64(), [$arr, $nl]);
        $go->store($nl, $arr);
        $go->ret($v);
        $z->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_shift(arr) -> i64` — remove & return element 0,
     * slide the tail down one slot/entry (memmove, mode stride), decr
     * len. 0 on empty/NULL. No relocation.
     */
    private function emitShift(): void
    {
        $fn = $this->module->func('__mir_array_shift', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $go = $fn->block('go');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        // Compact first so entry 0 is a live element and the memmove is clean.
        $len = $chk->call('__mir_array_live_len', Type::i64(), [$arr]);
        $chk->brIf($chk->icmp('sle', $len, Value::int(Type::i64(), 0)), $z, $go);
        // Surgical index repair for entry 0 (sweep shifts every survivor down
        // one); PACKED / no-index arrays no-op inside.
        $go->call('__mir_array_index_unset', Type::void(), [$arr, Value::int(Type::i64(), 0)]);
        $first = $go->call('__mir_array_value_at', Type::i64(), [$arr, Value::int(Type::i64(), 0)]);
        $esz = $this->elemSize($go, $arr);
        $tail = $go->sub($len, Value::int(Type::i64(), 1));
        $bytes = $go->mul($tail, $esz);
        $dst = $this->hdr($go, $arr, MemoryAbi::ARRAY_HEADER_SIZE);
        $src = $go->gep(Type::i8(), $arr, [$go->add(Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE), $esz)]);
        $go->call('memmove', Type::ptr(), [$dst, $src, $bytes]);
        $go->store($tail, $arr);
        // php renumbers the INTEGER keys from 0 (string keys stay) and rewinds
        // the internal pointer. A HASHED buffer kept its old int keys: after
        // `unset($a[0])`, `array_shift($a)` left keys 2..n where php has 0..n-2.
        // A PACKED buffer's keys are its positions already.
        $fp = $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $fl = $go->load(Type::i64(), $fp);
        $go->store($go->and_($fl, Value::int(Type::i64(), ~MemoryAbi::ARRAY_PTR_FIELD_MASK)), $fp);
        $rn = $fn->block('rn');
        $rh = $fn->block('rhead');
        $rb = $fn->block('rbody');
        $ri = $fn->block('rint');
        $rx = $fn->block('rnext');
        $rf = $fn->block('rfin');
        $out = $fn->block('out');
        $go->brIf($go->icmp('ne', $this->hashedBit($go, $fl), Value::int(Type::i64(), 0)), $rn, $out);
        $iSlot = $rn->alloca(Type::i64(), 'si');
        $kSlot = $rn->alloca(Type::i64(), 'sk');
        $rn->store(Value::int(Type::i64(), 0), $iSlot);
        $rn->store(Value::int(Type::i64(), 0), $kSlot);
        $rn->br($rh);
        $i = $rh->load(Type::i64(), $iSlot);
        $rh->brIf($rh->icmp('sge', $i, $tail), $rf, $rb);
        $kind = $rb->load(Type::i64(), $this->entryAddr($rb, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $rb->brIf($rb->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $ri, $rx);
        $k = $ri->load(Type::i64(), $kSlot);
        $ri->store($k, $this->entryAddr($ri, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $ri->store($ri->add($k, Value::int(Type::i64(), 1)), $kSlot);
        $ri->br($rx);
        $rx->store($rx->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $rx->br($rh);
        // The bucket index hashed the old int keys: drop it (rebuilt lazily).
        // A string-keyed map keeps the index the surgical repair above fixed.
        $kn = $rf->load(Type::i64(), $kSlot);
        $rf->store($kn, $this->hdr($rf, $arr, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $rd = $fn->block('rdrop');
        $rf->brIf($rf->icmp('ne', $kn, Value::int(Type::i64(), 0)), $rd, $out);
        $rd->call('__mir_array_index_drop', Type::void(), [$arr]);
        $rd->br($out);
        $out->ret($first);
        $z->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_shift_mv(arr, outp) -> i64` — `__mir_array_shift` that may
     * MOVE the array: the buffer the caller must store back lands in `*outp`.
     *
     * A uniquely owned heap PACKED buffer drops element 0 by writing its header
     * and tag one slot further on ({@see MemoryAbi::ARRAY_HEAD_GAP_OFFSET}), so
     * a drain loop is O(1) per shift instead of a memmove of the tail. Every
     * other buffer (hashed: its int keys renumber; arena; shared; empty) takes
     * the in-place shift and comes back unmoved.
     */
    private function emitShiftMv(): void
    {
        $i64 = Type::i64();
        $fn = $this->module->func('__mir_array_shift_mv', $i64);
        $arr = $fn->param(Type::ptr(), 'arr');
        $outp = $fn->param(Type::ptr(), 'outp');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $slide = $fn->block('slide');
        $old = $fn->block('old');
        $e->store($arr, $outp);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $old, $chk);
        $tag = $chk->load($i64, $this->hdr($chk, $arr, MemoryAbi::RC_TAG_OFFSET));
        $flags = $chk->load($i64, $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $rc = $chk->load($i64, $this->hdr($chk, $arr, MemoryAbi::ARRAY_RC_OFFSET));
        $len = $chk->load($i64, $arr);
        $ok = $chk->and_(
            $chk->and_($chk->icmp('eq', $tag, Value::int($i64, MemoryAbi::ARRAY_TAG_MAGIC)), $this->isPackedIr($chk, $flags)),
            $chk->and_($chk->icmp('eq', $rc, Value::int($i64, 1)), $chk->icmp('sgt', $len, Value::int($i64, 0))),
        );
        $chk->brIf($ok, $slide, $old);
        $old->ret($old->call('__mir_array_shift', $i64, [$arr]));

        // Every old word is read before the first store: the new header
        // overlaps the old one shifted by a slot, and its gap word lands on
        // element 0.
        $first = $slide->load($i64, $this->packedSlot($slide, $arr, Value::int($i64, 0)));
        $cap = $slide->load($i64, $this->hdr($slide, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $gap = $slide->load($i64, $this->hdr($slide, $arr, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $nl = $slide->sub($len, Value::int($i64, 1));
        $np = $this->hdr($slide, $arr, MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE);
        $slide->store(Value::int($i64, MemoryAbi::ARRAY_TAG_MAGIC), $arr);
        $slide->store($nl, $np);
        $slide->store($slide->sub($cap, Value::int($i64, 1)), $this->hdr($slide, $np, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $slide->store($nl, $this->hdr($slide, $np, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $slide->store($rc, $this->hdr($slide, $np, MemoryAbi::ARRAY_RC_OFFSET));
        // php rewinds the internal pointer.
        $slide->store($slide->and_($flags, Value::int($i64, ~MemoryAbi::ARRAY_PTR_FIELD_MASK)),
            $this->hdr($slide, $np, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $slide->store(Value::int($i64, 0), $this->hdr($slide, $np, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $slide->store($slide->add($gap, Value::int($i64, 1)), $this->hdr($slide, $np, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $slide->store($np, $outp);
        $slide->ret($first);
    }

    /** `__mir_array_shift_mv_cell(arr, outp) -> i64` — {@see emitShiftMv}, answering a cell ({@see emitTakeCell}). */
    private function emitShiftMvCell(): void
    {
        $fn = $this->module->func('__mir_array_shift_mv_cell', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $outp = $fn->param(Type::ptr(), 'outp');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $go = $fn->block('go');
        $z = $fn->block('z');
        $e->store($arr, $outp);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $len = $chk->call('__mir_array_live_len', Type::i64(), [$arr]);
        $chk->brIf($chk->icmp('sle', $len, Value::int(Type::i64(), 0)), $z, $go);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $repr = $go->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $v = $go->call('__mir_array_shift_mv', Type::i64(), [$arr, $outp]);
        $go->ret($go->call('__mir_box_by_repr', Type::i64(), [$v, $repr]));
        $z->ret(Value::int(Type::i64(), self::CELL_NULL));
    }

    /**
     * `__mir_array_shift_cell(arr) -> i64` / `__mir_array_pop_cell(arr)` — the
     * same removal, but the result is a self-describing CELL.
     *
     * The raw variants answer 0 on an empty array. PHP answers NULL, and the
     * difference is not cosmetic: symfony drains its token list with
     * `while (null !== $token = array_shift($this->parsed))`, and against an
     * erased element type the 0 compared unequal to null, so the loop ran one
     * extra time on an empty array and every command reported "Too many
     * arguments". The element is boxed by the array's own repr bits for the same
     * reason — an erased consumer cannot read a raw carrier.
     */
    private function emitTakeCell(string $name, string $inner): void
    {
        $fn = $this->module->func($name, Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $go = $fn->block('go');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $len = $chk->call('__mir_array_live_len', Type::i64(), [$arr]);
        $chk->brIf($chk->icmp('sle', $len, Value::int(Type::i64(), 0)), $z, $go);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $repr = $go->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $v = $go->call($inner, Type::i64(), [$arr]);
        $go->ret($go->call('__mir_box_by_repr', Type::i64(), [$v, $repr]));
        $z->ret(Value::int(Type::i64(), self::CELL_NULL));
    }

    /** The cell word of a double's bits: a denormal in (0xFFFF, 2^48) is or'ed with {@see MemoryAbi::FLOAT_DENORM_TAG}. */
    private function denormEncode(Block $b, Value $w): Value
    {
        $risky = $b->and_(
            $b->icmp('ugt', $w, Value::int(Type::i64(), MemoryAbi::FLOAT_DENORM_MIN_BITS)),
            $b->icmp('ult', $w, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK + 1)),
        );
        return $b->select($risky, $b->or_($w, Value::int(Type::i64(), MemoryAbi::FLOAT_DENORM_TAG)), $w);
    }

    /** The double's bits of a cell word; the inverse of {@see denormEncode}, identity on any other word. */
    private function denormDecode(Block $b, Value $w): Value
    {
        $lo = $b->and_($w, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK));
        $enc = $b->and_(
            $b->icmp('eq', $b->lshr($w, Value::int(Type::i64(), 48)), Value::int(Type::i64(), MemoryAbi::FLOAT_DENORM_TAG >> 48)),
            $b->icmp('ugt', $lo, Value::int(Type::i64(), MemoryAbi::FLOAT_DENORM_MIN_BITS)),
        );
        return $b->select($enc, $lo, $w);
    }

    /** NaN-box a raw pointer carrier under $tag, keeping a 0 pointer NULL. */
    private function tagPtr(Block $b, Value $val, int $tag): Value
    {
        return $b->select(
            $b->icmp('eq', $val, Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), self::CELL_NULL),
            $b->or_($val, Value::int(Type::i64(), $tag)),
        );
    }

    /**
     * `__mir_box_by_repr(val, hint) -> i64` — NaN-box one element by the
     * element-KIND hint its array stamped ({@see
     * MemoryAbi::ARRAY_ELEM_HINT_MASK}, masked but still shifted). TOTAL over
     * every stamped code, scalars included; hint 0 is a never-stamped buffer and
     * the carrier passes through untouched there, exactly as a CELL element
     * does. The hint is deliberately NOT the ownership repr — a concrete-element
     * array stamps shape without ever claiming its elements are droppable.
     */
    private function emitBoxByRepr(): void
    {
        $fn = $this->module->func('__mir_box_by_repr', Type::i64());
        $val = $fn->param(Type::i64(), 'val');
        $repr = $fn->param(Type::i64(), 'hint');
        $e = $fn->block('entry');
        $dostr = $fn->block('dostr');
        $doobj = $fn->block('doobj');
        $doarr = $fn->block('doarr');
        $doint = $fn->block('doint');
        $dofloat = $fn->block('dofloat');
        $dobool = $fn->block('dobool');
        $asis = $fn->block('asis');
        // Tagged inline rather than through __manticore_box_*: those live in the
        // tagged PRELUDE, which is demand-gated and need not be linked into a
        // module that only ever shifts an array. Hint 0 (never stamped) and
        // CELL (already a cell) both pass the carrier through.
        $e->switch_($repr, $asis, [
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_STR), $dostr),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ), $doobj),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR), $doarr),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT), $doint),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT), $dofloat),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_BOOL), $dobool),
        ]);
        $dostr->ret($this->tagPtr($dostr, $val, self::CELL_STR));
        $doobj->ret($this->tagPtr($doobj, $val, self::CELL_OBJ));
        $doarr->ret($this->tagPtr($doarr, $val, self::CELL_ARR));
        // The overflow-aware int box: a raw i64 past signed-48 rides a heap
        // bigint (nibble 5), exactly as __manticore_box_int does.
        $doint->ret($doint->call('__mir_ckey_box_int', Type::i64(), [$val]));
        // A raw double IS its own cell (canonical NaN-boxing) except a NaN,
        // which is canonicalized so it can never spell a tag.
        $fv = $dofloat->bitcast($val, Type::f64());
        $dofloat->ret($dofloat->select(
            $dofloat->fcmp('uno', $fv, $fv),
            Value::int(Type::i64(), 9221120237041090560),
            $this->denormEncode($dofloat, $val),
        ));
        $dobool->ret($dobool->or_(
            $dobool->and_($val, Value::int(Type::i64(), 1)),
            Value::int(Type::i64(), self::CELL_BOOL),
        ));
        $asis->ret($val);
    }

    /**
     * The base a shape guard loads its header from. The emitter hands the
     * static base word `inttoptr`'d, and a base that itself came out of a
     * CELL buffer (a foreach value under a `vec[array{…}]` claim) is a
     * NaN-boxed ARR word whenever the untag upstream missed it; the guard
     * strips the tag rather than trust the claim.
     */
    private function shapeBase(Block $b, Value $arr): Value
    {
        $ai = $b->ptrtoint($arr, Type::i64());
        return $b->inttoptr($b->and_($ai, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
    }

    /**
     * The hint an element READ decodes by: {@see elemHint}, except that a
     * buffer owning raw closure envs ({@see MemoryAbi::ARRAY_REPR_CLO}, no
     * hint) hands each word out as the OBJECT cell it is. An erased reader —
     * `array_values`' `foreach ($arr as $v) { $out[] = $v; }` — then co-owns
     * it by tag (`__mir_cell_retain` → `__mir_closure_retain`) instead of
     * copying an uncounted word the source gives back when it dies. Decode
     * only: the ownership walks never read this (an OBJ drop would release an
     * env through the object path).
     */
    private function decodeHint(Block $b, Value $arr): Value
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $desc = $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
        return $b->select($b->icmp('eq', $desc, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ),
            $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK)));
    }

    /** The element-kind hint of `$arr`'s flags word, still shifted. */
    private function elemHint(Block $b, Value $arr): Value
    {
        $flags = $b->load(Type::i64(), $this->hdr($b, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        return $b->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
    }

    /**
     * `__mir_elem_decode(arr, v) -> i64` — the word an element read hands a
     * consumer whose static type is CELL: `v` boxed by the buffer's own hint
     * ({@see emitBoxByRepr}). This is the read half of the element-channel
     * rule (docs/design/value-channels.md): a cell-typed channel may be
     * backed by a raw-hinted buffer (a `vec[string]` literal assigned to an
     * `array<string,mixed>` property, an array crossing a `mixed` slot), and
     * the hint, not the static type, says what the word is. Null-guarded: an
     * auto-vivifying base is genuinely null. ONLY paired with
     * {@see emitElemEncode} on the store side — a decode alone was withdrawn
     * twice (the sort family wrote decoded cells back into raw buffers).
     */
    private function emitElemDecode(): void
    {
        $fn = $this->module->func('__mir_elem_decode_slow', Type::i64());
        $fn->attrs = 'noinline';
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $dec = $fn->block('dec');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $dec);
        // A promoted element (cell(REF, box)) reads as its VALUE, like the
        // typed element read does: an erased foreach / var_dump over an array
        // holding `$r = &$a[$k]` printed the box address.
        $asis->ret($asis->call('__mir_deref_cell', Type::i64(), [$v]));
        $bd = $dec->call('__mir_box_by_repr', Type::i64(), [$v, $this->decodeHint($dec, $arr)]);
        $dec->ret($dec->call('__mir_deref_cell', Type::i64(), [$bd]));

        // `__mir_elem_decode_slot(arr, v)`: the word a slot GAVE UP, as the
        // cell the slot owned — a REF stays the REF, so the drop gives back the
        // slot's count on the box, never the referenced value (a borrow).
        $fn = $this->module->func('__mir_elem_decode_slot', Type::i64());
        $fn->attrs = 'noinline';
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $dec = $fn->block('dec');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $dec);
        $asis->ret($v);
        $dec->ret($dec->call('__mir_box_by_repr', Type::i64(), [$v, $this->decodeHint($dec, $arr)]));
    }

    /**
     * The inlined front of `__mir_elem_decode`: a CELL-hinted buffer already
     * holds the cell, so the word is the answer unless it is a reference box;
     * everything else (a raw hint to box by, a null base, a REF) takes the
     * out-of-line body. Most erased reads are this case, and the call was a
     * measurable share of php-cs-fixer (every `$this->__data[$i]`).
     */
    private function emitElemDecodeFast(): void
    {
        $fn = $this->module->func('__mir_elem_decode', Type::i64());
        $fn->attrs = 'alwaysinline';
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $cellp = $fn->block('cellp');
        $asis = $fn->block('asis');
        $slow = $fn->block('slow');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $slow, $chk);
        $hint = $chk->and_($chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $chk->brIf($chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)), $cellp, $slow);
        $istag = $cellp->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $nib = $cellp->and_($cellp->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isRef = $cellp->and_($istag, $cellp->icmp('eq', $nib, Value::int(Type::i64(), MemoryAbi::CELL_TAG_REF)));
        $cellp->brIf($isRef, $slow, $asis);
        $asis->ret($v);
        $slow->ret($slow->call('__mir_elem_decode_slow', Type::i64(), [$arr, $v]));
    }

    /**
     * The inlined front of `__mir_cell_retain` / `__mir_cell_drop`: only a
     * cell carrying a POINTER (string 4, array 7, object 8, reference 9) has a
     * count to touch; an int, a bool, null or a raw double is done here, and
     * those are most of the cells a program moves. The tag dispatch and its
     * guards stay out of line in the `_slow` body.
     */
    private function emitCellRcFast(string $name): void
    {
        $fn = $this->module->func($name, Type::void());
        $fn->attrs = 'alwaysinline';
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $slow = $fn->block('slow');
        $done = $fn->block('done');
        $e->brIf($e->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496)), $chk, $done);
        $nib = $chk->and_($chk->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        // bits 4, 5, 7, 8, 9 of 0x3B0: the tags whose payload carries a count
        // (5 = a counted BIGINT box).
        $bit = $chk->and_($chk->lshr(Value::int(Type::i64(), 0x3B0), $nib), Value::int(Type::i64(), 1));
        $chk->brIf($chk->icmp('ne', $bit, Value::int(Type::i64(), 0)), $slow, $done);
        $slow->call($name . '_slow', Type::void(), [$v]);
        $slow->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_array_cellify_inplace(arr, hint)` — rewrite every element of a
     * raw-hinted buffer as the cell its hint decodes to, then stamp the hint
     * CELL. The pointer does not move and no element is retained or released:
     * a raw string pointer becomes the same pointer under a tag, so the count
     * it carried is the count its cell carries. The OWNERSHIP repr is only
     * re-encoded, never introduced: an erased owner that stamped REPR_STR now
     * drops by tag (REPR_CELL); a concrete owner that never stamped a repr
     * keeps 0 — its typed release already routes a CELL hint to
     * `__mir_cell_drop`, and stamping a repr on a concrete source is what
     * the sort family's write-back cannot survive ({@see erasedReprCode}).
     */
    private function emitCellifyInplace(): void
    {
        $fn = $this->module->func('__mir_array_cellify_inplace', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $hint = $fn->param(Type::i64(), 'hint');
        $e = $fn->block('entry');
        $phead = $fn->block('phead');
        $pbody = $fn->block('pbody');
        $hhead = $fn->block('hhead');
        $hbody = $fn->block('hbody');
        $hlive = $fn->block('hlive');
        $hadv = $fn->block('hadv');
        $stamp = $fn->block('stamp');
        $len = $e->load(Type::i64(), $arr);
        $fp = $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $e->load(Type::i64(), $fp);
        // A buffer that OWNS raw closure envs (repr CLO, no hint) boxes each as
        // an OBJECT cell: its count moves into the cell, and `__mir_cell_drop`
        // gives it back through `__mir_closure_release`, which leaves a
        // non-env word alone. Unboxed, the env would sit under repr CELL as an
        // untagged word that no drop ever reaches.
        $isClo = $e->icmp('eq', $e->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO));
        $hint = $e->select($isClo, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ), $hint);
        $iSlot = $e->alloca(Type::i64(), 'ci');
        $e->store(Value::int(Type::i64(), 0), $iSlot);
        $e->brIf($e->icmp('ne', $this->hashedBit($e, $flags), Value::int(Type::i64(), 0)), $hhead, $phead);

        $pi = $phead->load(Type::i64(), $iSlot);
        $phead->brIf($phead->icmp('sge', $pi, $len), $stamp, $pbody);
        $ps = $this->packedSlot($pbody, $arr, $pi);
        $pv = $pbody->load(Type::i64(), $ps);
        $pbody->store($pbody->call('__mir_box_by_repr', Type::i64(), [$pv, $hint]), $ps);
        $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
        $pbody->br($phead);

        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $stamp, $hbody);
        $kind = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hbody->brIf($hbody->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hadv, $hlive);
        $va = $this->entryAddr($hlive, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET);
        $hv = $hlive->load(Type::i64(), $va);
        $hlive->store($hlive->call('__mir_box_by_repr', Type::i64(), [$hv, $hint]), $va);
        $hlive->br($hadv);
        $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hadv->br($hhead);

        $fl2 = $stamp->load(Type::i64(), $fp);
        $cleared = $stamp->and_($fl2, Value::int(Type::i64(), ~MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $hinted = $stamp->or_($cleared, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $repr = $stamp->and_($fl2, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK));
        $hasRepr = $stamp->icmp('ne', $repr, Value::int(Type::i64(), 0));
        $reprCleared = $stamp->and_($hinted, Value::int(Type::i64(), ~MemoryAbi::ARRAY_REPR_MASK));
        $reprCell = $stamp->or_($reprCleared, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CELL));
        $stamp->store($stamp->select($hasRepr, $reprCell, $hinted), $fp);
        $stamp->retVoid();
    }

    private function emitArrayHasRefs(): void
    {
        $i64 = Type::i64();
        $i1 = Type::i1();
        $zero = Value::int($i64, 0);
        $fn = $this->module->func('__mir_array_has_refs', $i1);
        $arr = $fn->param(Type::ptr(), 'arr');
        $entry = $fn->block('entry');
        $hint = $fn->block('hint');
        $scan = $fn->block('scan');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $next = $fn->block('next');
        $yes = $fn->block('yes');
        $no = $fn->block('no');
        $entry->brIf($entry->icmp('eq', $arr, Value::null()), $no, $hint);
        $flags = $hint->load($i64, $this->hdr($hint, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hint->brIf($this->cellHintIr($hint, $flags), $scan, $no);
        $len = $scan->call('__mir_array_live_len', $i64, [$arr]);
        $scan->br($head);
        $idx = $head->phi($i64);
        $idx->addIncoming($zero, $scan);
        $i = $idx->value();
        $head->brIf($head->icmp('slt', $i, $len), $body, $no);
        $word = $body->call('__mir_array_raw_value_at', $i64, [$arr, $i]);
        $body->brIf($this->isRefCellIr($body, $word), $yes, $next);
        $idx->addIncoming($next->add($i, Value::int($i64, 1)), $next);
        $next->br($head);
        $yes->ret(Value::int($i1, 1));
        $no->ret(Value::int($i1, 0));
    }

    /**
     * `__mir_array_reindex_inplace(arr)` — the values of a HASHED buffer
     * renumbered 0..n-1 as a PACKED buffer, in the same allocation (a packed
     * slot is 8 bytes, a hashed entry 24, so the forward copy never overtakes
     * an unread entry). Values keep their owner — nothing is retained or
     * released but the string KEYS, which die here. The caller has already
     * separated a shared buffer ({@see EmitLlvmBuiltins::biArrayReindex}).
     * php's sort family reindexes: `$cases[$index] = …; sort($cases)`.
     */
    private function emitArrayReindexInplace(): void
    {
        $fn = $this->module->func('__mir_array_reindex_inplace', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $skey = $fn->block('skey');
        $mv = $fn->block('mv');
        $fin = $fn->block('fin');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $go);
        $done->retVoid();
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $iSlot = $go->alloca(Type::i64(), 'ri');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $hashed = $go->icmp('ne', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0));
        $isList = $go->icmp('ne', $go->call('__mir_array_is_list', Type::i64(), [$arr]), Value::int(Type::i64(), 0));
        $go->brIf($go->and_($hashed, $go->xor_($isList, Value::int(Type::i1(), 1))), $head, $done);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $fin, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $skey, $mv);
        $kp = $skey->load(Type::ptr(), $this->entryAddr($skey, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $skey->call('__mir_rc_release_s', Type::void(), [$kp]);
        $skey->br($mv);
        $v = $mv->load(Type::i64(), $this->entryAddr($mv, $arr, $i, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $mv->store($v, $this->packedSlot($mv, $arr, $i));
        $mv->store($mv->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $mv->br($head);
        // Packed now: no bucket index, no hashed bit, next int key = len, the
        // internal pointer back at the start (php's sort resets it).
        $fin->call('__mir_array_index_drop', Type::void(), [$arr]);
        $fp = $this->hdr($fin, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $fl = $fin->load(Type::i64(), $fp);
        $keep = ~(MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_PTR_FIELD_MASK | MemoryAbi::ARRAY_TOMB_FIELD_MASK);
        $fin->store($fin->and_($fl, Value::int(Type::i64(), $keep)), $fp);
        $fin->store($len, $this->hdr($fin, $arr, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $fin->retVoid();
    }
    /**
     * `__mir_array_is_list(arr) -> i64` — php's array_is_list(): keys exactly
     * 0..n-1 in order. A PACKED buffer is one by construction; a HASHED one is
     * walked after live_len has compacted its tombstones. Reads keys only — no
     * element is touched, so nothing is retained (the stdlib body's foreach
     * co-owned every closure element it visited, and `sort()` of a hooks list
     * leaked them per call).
     */
    private function emitArrayIsList(): void
    {
        $fn = $this->module->func('__mir_array_is_list', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kint = $fn->block('kint');
        $next = $fn->block('next');
        $yes = $fn->block('yes');
        $no = $fn->block('no');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $yes, $go);
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $iSlot = $go->alloca(Type::i64(), 'il');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->brIf($go->icmp('eq', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0)), $yes, $head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $yes, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $kint, $no);
        $key = $kint->load(Type::i64(), $this->entryAddr($kint, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kint->brIf($kint->icmp('eq', $key, $i), $next, $no);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $yes->ret(Value::int(Type::i64(), 1));
        $no->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_pos_prefix(arr) -> i64` — how many leading entries carry an
     * INT key: the positional run of an unpacked argument array, ahead of its
     * named (string-keyed) entries.
     */
    private function emitArrayPosPrefix(): void
    {
        $fn = $this->module->func('__mir_array_pos_prefix', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $packed = $fn->block('packed');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $next = $fn->block('next');
        $done = $fn->block('done');
        $zero = $fn->block('zero');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $zero, $go);
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $iSlot = $go->alloca(Type::i64(), 'ip');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->brIf($go->icmp('eq', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0)), $packed, $head);
        $packed->ret($len);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $done, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $done, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $done->ret($done->load(Type::i64(), $iSlot));
        $zero->ret(Value::int(Type::i64(), 0));
    }

    /**
     * Co-own every element word of a freshly built PACKED list the way a value
     * copy does ({@see emitCopy}): by the buffer's element hint when stamped,
     * by its repr bits otherwise. The words were copied out of buffers that keep
     * their own reference, so the new buffer must add one. Returns the block
     * that continues after the adopt.
     */
    private function adoptFresh(FunctionDef $fn, Block $b, Value $dst, string $tag): Block
    {
        $byHint = $fn->block('af_hint_' . $tag);
        $byRepr = $fn->block('af_repr_' . $tag);
        $done = $fn->block('af_done_' . $tag);
        $hint = $this->elemHint($b, $dst);
        $scalar = $fn->block('af_scalar_' . $tag);
        $b->brIf($b->icmp('ne', $hint, Value::int(Type::i64(), 0)), $byHint, $byRepr);
        // A raw INT / FLOAT / BOOL list owns nothing: no walk.
        $byHint->brIf($byHint->icmp('uge', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT)), $done, $scalar);
        $scalar->call('__mir_array_adopt_cell', Type::void(), [$dst]);
        $scalar->br($done);
        $byRepr->call('__mir_array_adopt', Type::void(), [$dst]);
        $byRepr->br($done);
        return $done;
    }

    /**
     * `__mir_array_list_range(arr, from, to, rev) -> ptr` — a fresh PACKED list
     * of the values at positions [from, to) of a LIST (keys 0..n-1; the caller
     * asked `array_is_list`), in order, or reversed when `rev != 0`. The
     * source's ownership bits ride along and every word is adopted, so the
     * result frees independently of the source. A packed forward range is one
     * memcpy. `0 <= from <= to <= len` is the caller's contract.
     */
    private function emitListRange(): void
    {
        $fn = $this->module->func('__mir_array_list_range', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $from = $fn->param(Type::i64(), 'from');
        $to = $fn->param(Type::i64(), 'to');
        $rev = $fn->param(Type::i64(), 'rev');
        $e = $fn->block('entry');
        $empty = $fn->block('lr_empty');
        $go = $fn->block('lr_go');
        $none = $fn->block('lr_none');
        $some = $fn->block('lr_some');
        $cp = $fn->block('lr_memcpy');
        $init = $fn->block('lr_init');
        $head = $fn->block('lr_head');
        $body = $fn->block('lr_body');

        $e->brIf($e->icmp('eq', $arr, Value::null()), $empty, $go);
        $empty->ret($empty->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]));

        $n0 = $go->sub($to, $from);
        $n = $go->select($go->icmp('slt', $n0, Value::int(Type::i64(), 0)), Value::int(Type::i64(), 0), $n0);
        $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $dst = $go->call('__mir_array_alloc', Type::ptr(), [$n]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $ishash = $go->icmp('ne', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0));
        $own = Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $go->store($go->and_($flags, $own), $this->hdr($go, $dst, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $go->store($n, $this->hdr($go, $dst, MemoryAbi::ARRAY_LENGTH_OFFSET));
        $go->store($n, $this->hdr($go, $dst, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $iSlot = $go->alloca(Type::i64(), 'lr_i');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->brIf($go->icmp('eq', $n, Value::int(Type::i64(), 0)), $none, $some);
        $none->ret($dst);

        $fwdPacked = $some->and_(
            $some->icmp('eq', $rev, Value::int(Type::i64(), 0)),
            $some->icmp('eq', $ishash, Value::int(Type::i1(), 0)),
        );
        $some->brIf($fwdPacked, $cp, $init);

        $srcp = $cp->gep(Type::i8(), $arr, [$cp->add(
            $cp->mul($from, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE))]);
        $cp->call('memcpy', Type::ptr(), [
            $this->packedSlot($cp, $dst, Value::int(Type::i64(), 0)), $srcp,
            $cp->mul($n, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
        ]);
        $adopt = $this->adoptFresh($fn, $cp, $dst, 'a');
        $adopt->ret($dst);

        $stride = $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_SIZE), Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $bias = $init->add(
            $init->select($ishash, Value::int(Type::i64(), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), Value::int(Type::i64(), 0)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $isRev = $init->icmp('ne', $rev, Value::int(Type::i64(), 0));
        $init->br($head);

        $i = $head->load(Type::i64(), $iSlot);
        $adopt2 = $fn->block('lr_adopt2');
        $head->brIf($head->icmp('sge', $i, $n), $adopt2, $body);
        $srcIdx = $body->select($isRev,
            $body->sub($body->sub($to, Value::int(Type::i64(), 1)), $i),
            $body->add($from, $i));
        $w = $body->load(Type::i64(), $body->gep(Type::i8(), $arr, [$body->add($bias, $body->mul($srcIdx, $stride))]));
        $body->store($w, $this->packedSlot($body, $dst, $i));
        $body->store($body->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $body->br($head);
        $adopt3 = $this->adoptFresh($fn, $adopt2, $dst, 'b');
        $adopt3->ret($dst);
    }

    /**
     * i1: does an element hint `$h` satisfy the caller's `$want`? An exact
     * match, or (-2) any hint that describes its elements and is not a nested
     * array — what a cell / unknown static channel decodes.
     */
    private function hintFits(Block $b, Value $h, Value $want): Value
    {
        $exact = $b->icmp('eq', $h, $want);
        $any = $b->and_(
            $b->icmp('eq', $want, Value::int(Type::i64(), -2)),
            $b->and_(
                $b->icmp('ne', $h, Value::int(Type::i64(), 0)),
                $b->icmp('ne', $h, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR))));
        return $b->or_($exact, $any);
    }
    /**
     * `__mir_array_fastlist(arr, want) -> i1` — may `__mir_array_list_range`
     * copy this array? It is a list, and either empty or stamped with exactly
     * the element hint `want` the caller's static type implies (-1: none). A
     * buffer the static type does not describe (a closure list owned by its
     * repr bits, a cell buffer under a raw type) stays on the element loop.
     */
    private function emitFastList(): void
    {
        $fn = $this->module->func('__mir_array_fastlist', Type::i1());
        $arr = $fn->param(Type::ptr(), 'arr');
        $want = $fn->param(Type::i64(), 'want');
        $e = $fn->block('entry');
        $chk = $fn->block('fl_chk');
        $hintChk = $fn->block('fl_hint');
        $no = $fn->block('fl_no');
        $yes = $fn->block('fl_yes');
        $yes->ret(Value::int(Type::i1(), 1));
        $no->ret(Value::int(Type::i1(), 0));
        $e->brIf($e->icmp('eq', $arr, Value::null()), $yes, $chk);
        $isList = $chk->call('__mir_array_is_list', Type::i64(), [$arr]);
        $len = $chk->call('__mir_array_live_len', Type::i64(), [$arr]);
        $chk->brIf($chk->icmp('ne', $isList, Value::int(Type::i64(), 0)), $hintChk, $no);
        $h = $this->elemHint($hintChk, $arr);
        $ok = $hintChk->or_(
            $hintChk->icmp('eq', $len, Value::int(Type::i64(), 0)),
            $this->hintFits($hintChk, $h, $want));
        $hintChk->brIf($ok, $yes, $no);
    }
    /**
     * `__mir_array_fastcat(outer) -> i1` — may `__mir_array_list_cat` merge
     * these arrays? Every member (a raw pointer or a boxed array, the low 48
     * bits either way) is a PACKED list, and the non-empty ones agree on their
     * element hint and ownership repr, so the words can be copied verbatim.
     */
    private function emitFastCat(): void
    {
        $fn = $this->module->func('__mir_array_fastcat', Type::i1());
        $outer = $fn->param(Type::ptr(), 'outer');
        $want = $fn->param(Type::i64(), 'want');
        $e = $fn->block('entry');
        $go = $fn->block('fc_go');
        $head = $fn->block('fc_head');
        $body = $fn->block('fc_body');
        $mem = $fn->block('fc_mem');
        $nonEmpty = $fn->block('fc_ne');
        $first = $fn->block('fc_first');
        $cmp = $fn->block('fc_cmp');
        $next = $fn->block('fc_next');
        $yes = $fn->block('fc_yes');
        $no = $fn->block('fc_no');
        $yes->ret(Value::int(Type::i1(), 1));
        $no->ret(Value::int(Type::i1(), 0));

        $e->brIf($e->icmp('eq', $outer, Value::null()), $yes, $go);
        $len = $go->call('__mir_array_live_len', Type::i64(), [$outer]);
        $oflags = $go->load(Type::i64(), $this->hdr($go, $outer, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $iSlot = $go->alloca(Type::i64(), 'fc_i');
        $seenSlot = $go->alloca(Type::i64(), 'fc_seen');
        $bitsSlot = $go->alloca(Type::i64(), 'fc_bits');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->store(Value::int(Type::i64(), 0), $seenSlot);
        $go->store(Value::int(Type::i64(), 0), $bitsSlot);
        $go->brIf($go->icmp('ne', $this->hashedBit($go, $oflags), Value::int(Type::i64(), 0)), $no, $head);

        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $yes, $body);
        $w = $body->load(Type::i64(), $this->packedSlot($body, $outer, $i));
        $p = $body->and_($w, Value::int(Type::i64(), 281474976710655));
        $body->brIf($body->icmp('eq', $p, Value::int(Type::i64(), 0)), $next, $mem);
        $pp = $mem->inttoptr($p, Type::ptr());
        $pflags = $mem->load(Type::i64(), $this->hdr($mem, $pp, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $mem->brIf($mem->icmp('ne', $this->hashedBit($mem, $pflags), Value::int(Type::i64(), 0)), $no, $nonEmpty);
        $plen = $nonEmpty->call('__mir_array_live_len', Type::i64(), [$pp]);
        $nonEmpty->brIf($nonEmpty->icmp('eq', $plen, Value::int(Type::i64(), 0)), $next, $first);
        $bits = $first->and_($pflags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $seen = $first->load(Type::i64(), $seenSlot);
        $set = $fn->block('fc_set');
        // A member the static type does not describe (repr-only closures, a
        // cell buffer under a raw type) stays on the element loop, as in fastlist.
        $reprOnly = $first->xor_($this->hintFits($first, $first->and_($pflags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK)), $want), Value::int(Type::i1(), 1));
        $gate = $fn->block('fc_gate');
        $first->brIf($reprOnly, $no, $gate);
        $gate->brIf($gate->icmp('eq', $seen, Value::int(Type::i64(), 0)), $set, $cmp);
        $set->store($bits, $bitsSlot);
        $set->store(Value::int(Type::i64(), 1), $seenSlot);
        $set->br($next);
        $cmp->brIf($cmp->icmp('eq', $cmp->load(Type::i64(), $bitsSlot), $bits), $next, $no);
        $next->store($next->add($next->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
    }

    /**
     * `__mir_array_list_cat(outer) -> ptr` — the values of every member of
     * `outer`, concatenated into one fresh PACKED list (array_merge of lists).
     * Only valid after `__mir_array_fastcat(outer)` answered yes: one sizing
     * pass, one memcpy per member, one adopt of the result.
     */
    private function emitListCat(): void
    {
        $fn = $this->module->func('__mir_array_list_cat', Type::ptr());
        $outer = $fn->param(Type::ptr(), 'outer');
        $e = $fn->block('entry');
        $empty = $fn->block('lc_empty');
        $go = $fn->block('lc_go');
        $h1 = $fn->block('lc_h1');
        $b1 = $fn->block('lc_b1');
        $m1 = $fn->block('lc_m1');
        $n1 = $fn->block('lc_n1');
        $alloc = $fn->block('lc_alloc');
        $h2 = $fn->block('lc_h2');
        $b2 = $fn->block('lc_b2');
        $m2 = $fn->block('lc_m2');
        $n2 = $fn->block('lc_n2');
        $fin = $fn->block('lc_fin');
        $some = $fn->block('lc_some');

        $e->brIf($e->icmp('eq', $outer, Value::null()), $empty, $go);
        $empty->ret($empty->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]));

        $len = $go->call('__mir_array_live_len', Type::i64(), [$outer]);
        $iSlot = $go->alloca(Type::i64(), 'lc_i');
        $totSlot = $go->alloca(Type::i64(), 'lc_tot');
        $bitsSlot = $go->alloca(Type::i64(), 'lc_bits');
        $offSlot = $go->alloca(Type::i64(), 'lc_off');
        $go->store(Value::int(Type::i64(), 0), $iSlot);
        $go->store(Value::int(Type::i64(), 0), $totSlot);
        $go->store(Value::int(Type::i64(), 0), $bitsSlot);
        $go->store(Value::int(Type::i64(), 0), $offSlot);
        $go->br($h1);

        $i = $h1->load(Type::i64(), $iSlot);
        $h1->brIf($h1->icmp('sge', $i, $len), $alloc, $b1);
        $p = $b1->and_($b1->load(Type::i64(), $this->packedSlot($b1, $outer, $i)), Value::int(Type::i64(), 281474976710655));
        $b1->brIf($b1->icmp('eq', $p, Value::int(Type::i64(), 0)), $n1, $m1);
        $pp = $m1->inttoptr($p, Type::ptr());
        $plen = $m1->call('__mir_array_live_len', Type::i64(), [$pp]);
        $tot = $m1->load(Type::i64(), $totSlot);
        // The first non-empty member names the ownership bits of the result.
        $pbits = $m1->and_(
            $m1->load(Type::i64(), $this->hdr($m1, $pp, MemoryAbi::ARRAY_FLAGS_OFFSET)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $isFirst = $m1->and_(
            $m1->icmp('eq', $tot, Value::int(Type::i64(), 0)),
            $m1->icmp('sgt', $plen, Value::int(Type::i64(), 0)));
        $m1->store($m1->select($isFirst, $pbits, $m1->load(Type::i64(), $bitsSlot)), $bitsSlot);
        $m1->store($m1->add($tot, $plen), $totSlot);
        $m1->br($n1);
        $n1->store($n1->add($n1->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $n1->br($h1);

        $total = $alloc->load(Type::i64(), $totSlot);
        $dst = $alloc->call('__mir_array_alloc', Type::ptr(), [$total]);
        $alloc->store($alloc->load(Type::i64(), $bitsSlot), $this->hdr($alloc, $dst, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $alloc->store($total, $this->hdr($alloc, $dst, MemoryAbi::ARRAY_LENGTH_OFFSET));
        $alloc->store($total, $this->hdr($alloc, $dst, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $alloc->store(Value::int(Type::i64(), 0), $iSlot);
        $alloc->brIf($alloc->icmp('eq', $total, Value::int(Type::i64(), 0)), $fin, $h2);
        $fin->ret($dst);

        $j = $h2->load(Type::i64(), $iSlot);
        $h2->brIf($h2->icmp('sge', $j, $len), $some, $b2);
        $q = $b2->and_($b2->load(Type::i64(), $this->packedSlot($b2, $outer, $j)), Value::int(Type::i64(), 281474976710655));
        $b2->brIf($b2->icmp('eq', $q, Value::int(Type::i64(), 0)), $n2, $m2);
        $qp = $m2->inttoptr($q, Type::ptr());
        $qlen = $m2->load(Type::i64(), $qp);
        $off = $m2->load(Type::i64(), $offSlot);
        $m2->call('memcpy', Type::ptr(), [
            $this->packedSlot($m2, $dst, $off),
            $this->packedSlot($m2, $qp, Value::int(Type::i64(), 0)),
            $m2->mul($qlen, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
        ]);
        $m2->store($m2->add($off, $qlen), $offSlot);
        $m2->br($n2);
        $n2->store($n2->add($n2->load(Type::i64(), $iSlot), Value::int(Type::i64(), 1)), $iSlot);
        $n2->br($h2);

        $done = $this->adoptFresh($fn, $some, $dst, 'c');
        $done->ret($dst);
    }

    /**
     * `__mir_array_int_seq(from, step, n) -> ptr` — a fresh PACKED list of
     * `n` raw ints `from, from+step, …` stamped INT (range()'s integer shape:
     * one counted store loop instead of `n` appends).
     */
    private function emitIntSeq(): void
    {
        $fn = $this->module->func('__mir_array_int_seq', Type::ptr());
        $from = $fn->param(Type::i64(), 'from');
        $step = $fn->param(Type::i64(), 'step');
        $n = $fn->param(Type::i64(), 'n');
        $e = $fn->block('entry');
        $head = $fn->block('is_head');
        $body = $fn->block('is_body');
        $done = $fn->block('is_done');
        $cnt = $e->select($e->icmp('slt', $n, Value::int(Type::i64(), 0)), Value::int(Type::i64(), 0), $n);
        $dst = $e->call('__mir_array_alloc', Type::ptr(), [$cnt]);
        $e->store(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT), $this->hdr($e, $dst, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $e->store($cnt, $this->hdr($e, $dst, MemoryAbi::ARRAY_LENGTH_OFFSET));
        $e->store($cnt, $this->hdr($e, $dst, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $iSlot = $e->alloca(Type::i64(), 'is_i');
        $e->store(Value::int(Type::i64(), 0), $iSlot);
        $e->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $cnt), $done, $body);
        $body->store($body->add($from, $body->mul($i, $step)), $this->packedSlot($body, $dst, $i));
        $body->store($body->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $body->br($head);
        $done->ret($dst);
    }

    /**
     * `__mir_array_sort_words(arr) -> i1` — stable ascending sort, in place, of
     * a PACKED list of raw INT or raw STRING elements (php's default flag).
     * Returns 0, touching nothing, for any other shape (hashed, other hint, a
     * null string element) so the caller falls back to its generic merge sort.
     * Bottom-up merge sort over the element words with one scratch buffer; a
     * string pair compares through `__mir_str_cmp`, the same comparison the
     * generic body emits for `<=`. Words only move: no counts change.
     * The buffer must be exclusively owned (the caller separated it).
     */
    private function emitSortWords(): void
    {
        $this->module->declare('malloc', Type::ptr(), [Type::i64()]);
        $this->module->declare('free', Type::void(), [Type::ptr()]);
        $fn = $this->module->func('__mir_array_sort_words', Type::i1());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $yes = $fn->block('sw_yes');
        $no = $fn->block('sw_no');
        $go = $fn->block('sw_go');
        $kind = $fn->block('sw_kind');
        $small = $fn->block('sw_small');
        $scanH = $fn->block('sw_scan_head');
        $scanB = $fn->block('sw_scan_body');
        $scanNum = $fn->block('sw_scan_num');
        $setup = $fn->block('sw_setup');
        $wHead = $fn->block('sw_whead');
        $wBody = $fn->block('sw_wbody');
        $iHead = $fn->block('sw_ihead');
        $iBody = $fn->block('sw_ibody');
        $mHead = $fn->block('sw_mhead');
        $mBody = $fn->block('sw_mbody');
        $cInt = $fn->block('sw_cint');
        $cStr = $fn->block('sw_cstr');
        $cDone = $fn->block('sw_cdone');
        $takeL = $fn->block('sw_takel');
        $takeR = $fn->block('sw_taker');
        $mNext = $fn->block('sw_mnext');
        $tailL = $fn->block('sw_taill');
        $tailLB = $fn->block('sw_taillb');
        $tailR = $fn->block('sw_tailr');
        $tailRB = $fn->block('sw_tailrb');
        $iNext = $fn->block('sw_inext');
        $wNext = $fn->block('sw_wnext');
        $fin = $fn->block('sw_fin');
        $copyBack = $fn->block('sw_copyback');
        $done = $fn->block('sw_done');
        $yes->ret(Value::int(Type::i1(), 1));
        $no->ret(Value::int(Type::i1(), 0));

        $e->brIf($e->icmp('eq', $arr, Value::null()), $yes, $go);
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hint = $go->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $isInt = $go->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT));
        $isStr = $go->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_STR));
        // A cell list qualifies when every word is a STRING cell (checked below).
        $isCell = $go->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $okShape = $go->and_(
            $go->icmp('eq', $this->hashedBit($go, $flags), Value::int(Type::i64(), 0)),
            $go->or_($isInt, $go->or_($isStr, $isCell)));
        $iSlot = $go->alloca(Type::i64(), 'sw_i');
        $wSlot = $go->alloca(Type::i64(), 'sw_w');
        $lSlot = $go->alloca(Type::i64(), 'sw_l');
        $rSlot = $go->alloca(Type::i64(), 'sw_r');
        $kSlot = $go->alloca(Type::i64(), 'sw_k');
        $midSlot = $go->alloca(Type::i64(), 'sw_mid');
        $hiSlot = $go->alloca(Type::i64(), 'sw_hi');
        $srcSlot = $go->alloca(Type::ptr(), 'sw_src');
        $dstSlot = $go->alloca(Type::ptr(), 'sw_dst');
        $takeSlot = $go->alloca(Type::i64(), 'sw_take');
        $go->brIf($okShape, $kind, $no);
        $kind->brIf($kind->icmp('slt', $len, Value::int(Type::i64(), 2)), $yes, $small);
        // A string list must hold no null word (php orders null below "").
        $small->store(Value::int(Type::i64(), 0), $iSlot);
        $small->brIf($small->or_($isStr, $isCell), $scanH, $setup);
        $si = $scanH->load(Type::i64(), $iSlot);
        $scanH->brIf($scanH->icmp('sge', $si, $len), $setup, $scanB);
        $sw = $scanB->load(Type::i64(), $this->packedSlot($scanB, $arr, $si));
        $scanB->store($scanB->add($si, Value::int(Type::i64(), 1)), $iSlot);
        $notStrCell = $scanB->icmp('ne', $scanB->lshr($sw, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 65524));
        $bad = $scanB->select($isCell, $notStrCell, $scanB->icmp('eq', $sw, Value::int(Type::i64(), 0)));
        $scanB->brIf($bad, $no, $scanNum);
        // php compares two numeric strings as numbers, not bytes: a string whose
        // first byte can start a number (digit, whitespace, sign, dot) leaves the
        // byte merge to the generic path.
        $sstr = $scanNum->inttoptr($scanNum->select($isCell, $scanNum->and_($sw, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), $sw), Type::ptr());
        $ch = $scanNum->zext($scanNum->load(Type::i8(), $sstr), Type::i64());
        $numLike = $scanNum->or_(
            $scanNum->icmp('ult', $scanNum->sub($ch, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 10)),
            $scanNum->or_(
                $scanNum->icmp('ult', $scanNum->sub($ch, Value::int(Type::i64(), 9)), Value::int(Type::i64(), 5)),
                $scanNum->or_(
                    $scanNum->icmp('eq', $ch, Value::int(Type::i64(), 32)),
                    $scanNum->or_(
                        $scanNum->icmp('eq', $ch, Value::int(Type::i64(), 43)),
                        $scanNum->or_($scanNum->icmp('eq', $ch, Value::int(Type::i64(), 45)), $scanNum->icmp('eq', $ch, Value::int(Type::i64(), 46))),
                    ),
                ),
            ),
        );
        $scanNum->brIf($numLike, $no, $scanH);

        $data = $this->packedSlot($setup, $arr, Value::int(Type::i64(), 0));
        $tmp = $setup->call('malloc', Type::ptr(), [$setup->mul($len, Value::int(Type::i64(), 8))]);
        $setup->store($data, $srcSlot);
        $setup->store($tmp, $dstSlot);
        $setup->store(Value::int(Type::i64(), 1), $wSlot);
        $setup->br($wHead);

        $w = $wHead->load(Type::i64(), $wSlot);
        $wHead->brIf($wHead->icmp('sge', $w, $len), $fin, $wBody);
        $wBody->store(Value::int(Type::i64(), 0), $iSlot);
        $wBody->br($iHead);

        $i = $iHead->load(Type::i64(), $iSlot);
        $w2 = $iHead->load(Type::i64(), $wSlot);
        $iHead->brIf($iHead->icmp('sge', $i, $len), $wNext, $iBody);
        $mid0 = $iBody->add($i, $w2);
        $mid = $iBody->select($iBody->icmp('sgt', $mid0, $len), $len, $mid0);
        $hi0 = $iBody->add($i, $iBody->mul($w2, Value::int(Type::i64(), 2)));
        $hi = $iBody->select($iBody->icmp('sgt', $hi0, $len), $len, $hi0);
        $iBody->store($mid, $midSlot);
        $iBody->store($hi, $hiSlot);
        $iBody->store($i, $lSlot);
        $iBody->store($mid, $rSlot);
        $iBody->store($i, $kSlot);
        $iBody->br($mHead);

        $l = $mHead->load(Type::i64(), $lSlot);
        $r = $mHead->load(Type::i64(), $rSlot);
        $midV = $mHead->load(Type::i64(), $midSlot);
        $hiV = $mHead->load(Type::i64(), $hiSlot);
        $both = $mHead->and_($mHead->icmp('slt', $l, $midV), $mHead->icmp('slt', $r, $hiV));
        $mHead->brIf($both, $mBody, $tailL);
        $src = $mBody->load(Type::ptr(), $srcSlot);
        $lw = $mBody->load(Type::i64(), $mBody->gep(Type::i8(), $src, [$mBody->mul($l, Value::int(Type::i64(), 8))]));
        $rw = $mBody->load(Type::i64(), $mBody->gep(Type::i8(), $src, [$mBody->mul($r, Value::int(Type::i64(), 8))]));
        $mBody->brIf($isInt, $cInt, $cStr);
        $cInt->store($cInt->zext($cInt->icmp('sle', $lw, $rw), Type::i64()), $takeSlot);
        $cInt->br($cDone);
        $pm = Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK);
        $c = $cStr->call('__mir_str_cmp', Type::i64(), [$cStr->inttoptr($cStr->and_($lw, $pm), Type::ptr()), $cStr->inttoptr($cStr->and_($rw, $pm), Type::ptr())]);
        $cStr->store($cStr->zext($cStr->icmp('sle', $c, Value::int(Type::i64(), 0)), Type::i64()), $takeSlot);
        $cStr->br($cDone);
        $cDone->brIf($cDone->icmp('ne', $cDone->load(Type::i64(), $takeSlot), Value::int(Type::i64(), 0)), $takeL, $takeR);

        $dst = $takeL->load(Type::ptr(), $dstSlot);
        $k = $takeL->load(Type::i64(), $kSlot);
        $takeL->store($lw, $takeL->gep(Type::i8(), $dst, [$takeL->mul($k, Value::int(Type::i64(), 8))]));
        $takeL->store($takeL->add($l, Value::int(Type::i64(), 1)), $lSlot);
        $takeL->br($mNext);
        $dst2 = $takeR->load(Type::ptr(), $dstSlot);
        $k2 = $takeR->load(Type::i64(), $kSlot);
        $takeR->store($rw, $takeR->gep(Type::i8(), $dst2, [$takeR->mul($k2, Value::int(Type::i64(), 8))]));
        $takeR->store($takeR->add($r, Value::int(Type::i64(), 1)), $rSlot);
        $takeR->br($mNext);
        $mNext->store($mNext->add($mNext->load(Type::i64(), $kSlot), Value::int(Type::i64(), 1)), $kSlot);
        $mNext->br($mHead);

        // Tails: the rest of the left run, then the rest of the right run.
        $tl = $tailL->load(Type::i64(), $lSlot);
        $tailL->brIf($tailL->icmp('slt', $tl, $tailL->load(Type::i64(), $midSlot)), $tailLB, $tailR);
        $tsrc = $tailLB->load(Type::ptr(), $srcSlot);
        $tdst = $tailLB->load(Type::ptr(), $dstSlot);
        $tl2 = $tailLB->load(Type::i64(), $lSlot);
        $tk = $tailLB->load(Type::i64(), $kSlot);
        $tailLB->store(
            $tailLB->load(Type::i64(), $tailLB->gep(Type::i8(), $tsrc, [$tailLB->mul($tl2, Value::int(Type::i64(), 8))])),
            $tailLB->gep(Type::i8(), $tdst, [$tailLB->mul($tk, Value::int(Type::i64(), 8))]));
        $tailLB->store($tailLB->add($tl2, Value::int(Type::i64(), 1)), $lSlot);
        $tailLB->store($tailLB->add($tk, Value::int(Type::i64(), 1)), $kSlot);
        $tailLB->br($tailL);
        $tr = $tailR->load(Type::i64(), $rSlot);
        $tailR->brIf($tailR->icmp('slt', $tr, $tailR->load(Type::i64(), $hiSlot)), $tailRB, $iNext);
        $rsrc = $tailRB->load(Type::ptr(), $srcSlot);
        $rdst = $tailRB->load(Type::ptr(), $dstSlot);
        $tr2 = $tailRB->load(Type::i64(), $rSlot);
        $rk = $tailRB->load(Type::i64(), $kSlot);
        $tailRB->store(
            $tailRB->load(Type::i64(), $tailRB->gep(Type::i8(), $rsrc, [$tailRB->mul($tr2, Value::int(Type::i64(), 8))])),
            $tailRB->gep(Type::i8(), $rdst, [$tailRB->mul($rk, Value::int(Type::i64(), 8))]));
        $tailRB->store($tailRB->add($tr2, Value::int(Type::i64(), 1)), $rSlot);
        $tailRB->store($tailRB->add($rk, Value::int(Type::i64(), 1)), $kSlot);
        $tailRB->br($tailR);

        $iNext->store($iNext->add($iNext->load(Type::i64(), $iSlot), $iNext->mul($iNext->load(Type::i64(), $wSlot), Value::int(Type::i64(), 2))), $iSlot);
        $iNext->br($iHead);
        // Next pass: the runs just written become the source.
        $a = $wNext->load(Type::ptr(), $srcSlot);
        $b = $wNext->load(Type::ptr(), $dstSlot);
        $wNext->store($b, $srcSlot);
        $wNext->store($a, $dstSlot);
        $wNext->store($wNext->mul($wNext->load(Type::i64(), $wSlot), Value::int(Type::i64(), 2)), $wSlot);
        $wNext->br($wHead);

        $fs = $fin->load(Type::ptr(), $srcSlot);
        $fin->brIf($fin->icmp('eq', $fs, $data), $done, $copyBack);
        $copyBack->call('memcpy', Type::ptr(), [$data, $fs, $copyBack->mul($len, Value::int(Type::i64(), 8))]);
        $copyBack->br($done);
        $done->call('free', Type::void(), [$tmp]);
        $done->ret(Value::int(Type::i1(), 1));
    }
    /**
     * `__mir_array_sort_assoc(arr, mode) -> i1` — stable sort, in place, of a
     * HASHED array's entries by KEY (mode bit 0 clear) or by VALUE (bit 0 set),
     * descending when bit 1 is set: ksort / krsort / asort / arsort under php's
     * default flag. Entries move whole (kind, key, value words — no count
     * changes), then the bucket index is dropped (rebuilt lazily).
     *
     * Returns 0, touching nothing, unless every compared word is of one kind the
     * native compare equals php's for: all-int keys, all-string keys, a raw INT
     * or STR value buffer, or a CELL buffer of all int / all string cells. A
     * string that could be NUMERIC (first byte a digit, sign, dot or space)
     * bails too: php compares two numeric strings as numbers, not bytes.
     * The buffer must be exclusively owned (the caller separated it).
     */
    private function emitSortAssoc(): void
    {
        $this->module->declare('malloc', Type::ptr(), [Type::i64()]);
        $this->module->declare('free', Type::void(), [Type::ptr()]);
        $this->module->declare('memcpy', Type::ptr(), [Type::ptr(), Type::ptr(), Type::i64()]);
        $fn = $this->module->func('__mir_array_sort_assoc', Type::i1());
        $arr = $fn->param(Type::ptr(), 'arr');
        $mode = $fn->param(Type::i64(), 'mode');
        $e = $fn->block('entry');
        $yes = $fn->block('sa_yes');
        $no = $fn->block('sa_no');
        $go = $fn->block('sa_go');
        $chk = $fn->block('sa_chk');
        $prep = $fn->block('sa_prep');
        $scanH = $fn->block('sa_scan_head');
        $scanB = $fn->block('sa_scan_body');
        $scanS = $fn->block('sa_scan_str');
        $scanC = $fn->block('sa_scan_chr');
        $scanN = $fn->block('sa_scan_next');
        $setup = $fn->block('sa_setup');
        $wHead = $fn->block('sa_whead');
        $iHead = $fn->block('sa_ihead');
        $iBody = $fn->block('sa_ibody');
        $mHead = $fn->block('sa_mhead');
        $mBody = $fn->block('sa_mbody');
        $cInt = $fn->block('sa_cint');
        $cStr = $fn->block('sa_cstr');
        $cDone = $fn->block('sa_cdone');
        $takeL = $fn->block('sa_takel');
        $takeR = $fn->block('sa_taker');
        $mNext = $fn->block('sa_mnext');
        $tailL = $fn->block('sa_taill');
        $tailLB = $fn->block('sa_taillb');
        $tailR = $fn->block('sa_tailr');
        $tailRB = $fn->block('sa_tailrb');
        $iNext = $fn->block('sa_inext');
        $wNext = $fn->block('sa_wnext');
        $fin = $fn->block('sa_fin');
        $copyBack = $fn->block('sa_copyback');
        $done = $fn->block('sa_done');
        $yes->ret(Value::int(Type::i1(), 1));
        $no->ret(Value::int(Type::i1(), 0));
        $one = Value::int(Type::i1(), 1);

        $e->brIf($e->icmp('eq', $arr, Value::null()), $yes, $go);
        $len = $go->call('__mir_array_live_len', Type::i64(), [$arr]);
        $flags = $go->load(Type::i64(), $this->hdr($go, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $go->brIf($go->icmp('eq', $this->hashedBit($go, $flags), $this->saI64(0)), $no, $chk);
        $chk->brIf($chk->icmp('slt', $len, $this->saI64(2)), $yes, $prep);

        $byVal = $prep->icmp('ne', $prep->and_($mode, $this->saI64(1)), $this->saI64(0));
        $rev = $prep->icmp('ne', $prep->and_($mode, $this->saI64(2)), $this->saI64(0));
        $off = $prep->select($byVal, $this->saI64(MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $this->saI64(MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $hint = $prep->and_($flags, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $isCellH = $prep->icmp('eq', $hint, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $isIntH = $prep->icmp('eq', $hint, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_INT));
        $isStrH = $prep->icmp('eq', $hint, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_STR));
        $ent0 = $prep->gep(Type::i8(), $arr, [$this->saI64(MemoryAbi::ARRAY_HEADER_SIZE)]);
        $w0 = $prep->load(Type::i64(), $prep->gep(Type::i8(), $ent0, [$off]));
        $k0 = $prep->load(Type::i64(), $ent0);
        $tag0 = $prep->lshr($w0, $this->saI64(48));
        $cellInt = $prep->and_($byVal, $prep->and_($isCellH, $prep->icmp('eq', $tag0, $this->saI64(65521))));
        $cellStr = $prep->and_($byVal, $prep->and_($isCellH, $prep->icmp('eq', $tag0, $this->saI64(65524))));
        $ckStr = $prep->select(
            $byVal,
            $prep->or_($isStrH, $cellStr),
            $prep->icmp('eq', $k0, $this->saI64(MemoryAbi::ARRAY_KIND_STRING)),
        );
        $valOk = $prep->or_($isIntH, $prep->or_($isStrH, $prep->or_($cellInt, $cellStr)));
        $keyOk0 = $prep->or_(
            $prep->icmp('eq', $k0, $this->saI64(MemoryAbi::ARRAY_KIND_STRING)),
            $prep->icmp('eq', $k0, $this->saI64(MemoryAbi::ARRAY_KIND_INT)),
        );
        // A key sort moves the VALUES untouched: only scalar / string buffers, where a
        // moved word needs no ownership care (an array / object / cell value takes the
        // generic rebuild, which re-adopts each element).
        $scalarH = $prep->or_(
            $prep->or_($isIntH, $isStrH),
            $prep->or_(
                $prep->icmp('eq', $hint, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_FLOAT)),
                $prep->icmp('eq', $hint, $this->saI64(MemoryAbi::ARRAY_ELEM_HINT_BOOL)),
            ),
        );
        $ok0 = $prep->select($byVal, $valOk, $prep->and_($keyOk0, $scalarH));
        $iSlot = $prep->alloca(Type::i64(), 'sa_i');
        $wSlot = $prep->alloca(Type::i64(), 'sa_w');
        $lSlot = $prep->alloca(Type::i64(), 'sa_l');
        $rSlot = $prep->alloca(Type::i64(), 'sa_r');
        $kSlot = $prep->alloca(Type::i64(), 'sa_k');
        $midSlot = $prep->alloca(Type::i64(), 'sa_mid');
        $hiSlot = $prep->alloca(Type::i64(), 'sa_hi');
        $cSlot = $prep->alloca(Type::i64(), 'sa_c');
        $srcSlot = $prep->alloca(Type::ptr(), 'sa_src');
        $dstSlot = $prep->alloca(Type::ptr(), 'sa_dst');
        $prep->store($this->saI64(0), $iSlot);
        $prep->brIf($ok0, $scanH, $no);

        // Every entry must agree with the first on kind / cell tag; a string
        // must not look numeric.
        $si = $scanH->load(Type::i64(), $iSlot);
        $scanH->brIf($scanH->icmp('sge', $si, $len), $setup, $scanB);
        $sp = $scanB->gep(Type::i8(), $ent0, [$scanB->mul($si, $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE))]);
        $skw = $scanB->load(Type::i64(), $sp);
        $sw = $scanB->load(Type::i64(), $scanB->gep(Type::i8(), $sp, [$off]));
        $keyOk = $scanB->icmp('eq', $skw, $k0);
        $tagOk = $scanB->icmp('eq', $scanB->lshr($sw, $this->saI64(48)), $scanB->select($cellInt, $this->saI64(65521), $this->saI64(65524)));
        $rawOk = $scanB->select($isStrH, $scanB->icmp('ne', $sw, $this->saI64(0)), $one);
        $valElemOk = $scanB->select($isCellH, $tagOk, $rawOk);
        $elemOk = $scanB->select($byVal, $valElemOk, $keyOk);
        $scanB->brIf($elemOk, $scanS, $no);
        $scanS->brIf($ckStr, $scanC, $scanN);
        $sstr = $scanC->inttoptr($scanC->select($cellStr, $scanC->and_($sw, $this->saI64(MemoryAbi::CELL_PAYLOAD_MASK)), $sw), Type::ptr());
        $ch = $scanC->zext($scanC->load(Type::i8(), $sstr), Type::i64());
        $bad = $scanC->or_(
            $scanC->icmp('ult', $scanC->sub($ch, $this->saI64(48)), $this->saI64(10)),
            $scanC->or_(
                $scanC->icmp('ult', $scanC->sub($ch, $this->saI64(9)), $this->saI64(5)),
                $scanC->or_(
                    $scanC->icmp('eq', $ch, $this->saI64(32)),
                    $scanC->or_($scanC->icmp('eq', $ch, $this->saI64(43)), $scanC->or_($scanC->icmp('eq', $ch, $this->saI64(45)), $scanC->icmp('eq', $ch, $this->saI64(46)))),
                ),
            ),
        );
        $scanC->brIf($bad, $no, $scanN);
        $scanN->store($scanN->add($scanN->load(Type::i64(), $iSlot), $this->saI64(1)), $iSlot);
        $scanN->br($scanH);

        $tmp = $setup->call('malloc', Type::ptr(), [$setup->mul($len, $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE))]);
        $setup->store($ent0, $srcSlot);
        $setup->store($tmp, $dstSlot);
        $setup->store($this->saI64(1), $wSlot);
        $setup->br($wHead);

        $w = $wHead->load(Type::i64(), $wSlot);
        $wHead->store($this->saI64(0), $iSlot);
        $wHead->brIf($wHead->icmp('sge', $w, $len), $fin, $iHead);

        $i = $iHead->load(Type::i64(), $iSlot);
        $w2 = $iHead->load(Type::i64(), $wSlot);
        $iHead->brIf($iHead->icmp('sge', $i, $len), $wNext, $iBody);
        $mid0 = $iBody->add($i, $w2);
        $mid = $iBody->select($iBody->icmp('sgt', $mid0, $len), $len, $mid0);
        $hi0 = $iBody->add($i, $iBody->mul($w2, $this->saI64(2)));
        $hi = $iBody->select($iBody->icmp('sgt', $hi0, $len), $len, $hi0);
        $iBody->store($mid, $midSlot);
        $iBody->store($hi, $hiSlot);
        $iBody->store($i, $lSlot);
        $iBody->store($mid, $rSlot);
        $iBody->store($i, $kSlot);
        $iBody->br($mHead);

        $l = $mHead->load(Type::i64(), $lSlot);
        $r = $mHead->load(Type::i64(), $rSlot);
        $midV = $mHead->load(Type::i64(), $midSlot);
        $hiV = $mHead->load(Type::i64(), $hiSlot);
        $both = $mHead->and_($mHead->icmp('slt', $l, $midV), $mHead->icmp('slt', $r, $hiV));
        $mHead->brIf($both, $mBody, $tailL);
        $src = $mBody->load(Type::ptr(), $srcSlot);
        $lw = $mBody->load(Type::i64(), $mBody->gep(Type::i8(), $this->saEnt($mBody, $src, $l), [$off]));
        $rw = $mBody->load(Type::i64(), $mBody->gep(Type::i8(), $this->saEnt($mBody, $src, $r), [$off]));
        $nl = $this->saNorm($mBody, $lw, $cellInt, $cellStr);
        $nr = $this->saNorm($mBody, $rw, $cellInt, $cellStr);
        $mBody->brIf($ckStr, $cStr, $cInt);
        $gt = $cInt->zext($cInt->icmp('sgt', $nl, $nr), Type::i64());
        $lt = $cInt->zext($cInt->icmp('slt', $nl, $nr), Type::i64());
        $cInt->store($cInt->sub($gt, $lt), $cSlot);
        $cInt->br($cDone);
        $cs = $cStr->call('__mir_str_cmp', Type::i64(), [$cStr->inttoptr($nl, Type::ptr()), $cStr->inttoptr($nr, Type::ptr())]);
        $cStr->store($cs, $cSlot);
        $cStr->br($cDone);
        $cv = $cDone->load(Type::i64(), $cSlot);
        $takeLeft = $cDone->select($rev, $cDone->icmp('sge', $cv, $this->saI64(0)), $cDone->icmp('sle', $cv, $this->saI64(0)));
        $cDone->brIf($takeLeft, $takeL, $takeR);

        $dst = $takeL->load(Type::ptr(), $dstSlot);
        $k = $takeL->load(Type::i64(), $kSlot);
        $srcL = $takeL->load(Type::ptr(), $srcSlot);
        $takeL->call('memcpy', Type::ptr(), [$this->saEnt($takeL, $dst, $k), $this->saEnt($takeL, $srcL, $l), $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE)]);
        $takeL->store($takeL->add($l, $this->saI64(1)), $lSlot);
        $takeL->br($mNext);
        $dst2 = $takeR->load(Type::ptr(), $dstSlot);
        $k2 = $takeR->load(Type::i64(), $kSlot);
        $srcR = $takeR->load(Type::ptr(), $srcSlot);
        $takeR->call('memcpy', Type::ptr(), [$this->saEnt($takeR, $dst2, $k2), $this->saEnt($takeR, $srcR, $r), $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE)]);
        $takeR->store($takeR->add($r, $this->saI64(1)), $rSlot);
        $takeR->br($mNext);
        $mNext->store($mNext->add($mNext->load(Type::i64(), $kSlot), $this->saI64(1)), $kSlot);
        $mNext->br($mHead);

        // Tails: the rest of the left run, then the rest of the right run.
        $tl = $tailL->load(Type::i64(), $lSlot);
        $tailL->brIf($tailL->icmp('slt', $tl, $tailL->load(Type::i64(), $midSlot)), $tailLB, $tailR);
        $tsrc = $tailLB->load(Type::ptr(), $srcSlot);
        $tdst = $tailLB->load(Type::ptr(), $dstSlot);
        $tl2 = $tailLB->load(Type::i64(), $lSlot);
        $tk = $tailLB->load(Type::i64(), $kSlot);
        $tailLB->call('memcpy', Type::ptr(), [$this->saEnt($tailLB, $tdst, $tk), $this->saEnt($tailLB, $tsrc, $tl2), $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE)]);
        $tailLB->store($tailLB->add($tl2, $this->saI64(1)), $lSlot);
        $tailLB->store($tailLB->add($tk, $this->saI64(1)), $kSlot);
        $tailLB->br($tailL);
        $tr = $tailR->load(Type::i64(), $rSlot);
        $tailR->brIf($tailR->icmp('slt', $tr, $tailR->load(Type::i64(), $hiSlot)), $tailRB, $iNext);
        $rsrc = $tailRB->load(Type::ptr(), $srcSlot);
        $rdst = $tailRB->load(Type::ptr(), $dstSlot);
        $tr2 = $tailRB->load(Type::i64(), $rSlot);
        $rk = $tailRB->load(Type::i64(), $kSlot);
        $tailRB->call('memcpy', Type::ptr(), [$this->saEnt($tailRB, $rdst, $rk), $this->saEnt($tailRB, $rsrc, $tr2), $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE)]);
        $tailRB->store($tailRB->add($tr2, $this->saI64(1)), $rSlot);
        $tailRB->store($tailRB->add($rk, $this->saI64(1)), $kSlot);
        $tailRB->br($tailR);

        $iNext->store($iNext->add($iNext->load(Type::i64(), $iSlot), $iNext->mul($iNext->load(Type::i64(), $wSlot), $this->saI64(2))), $iSlot);
        $iNext->br($iHead);
        // Next pass: the runs just written become the source.
        $a = $wNext->load(Type::ptr(), $srcSlot);
        $b = $wNext->load(Type::ptr(), $dstSlot);
        $wNext->store($b, $srcSlot);
        $wNext->store($a, $dstSlot);
        $wNext->store($wNext->mul($wNext->load(Type::i64(), $wSlot), $this->saI64(2)), $wSlot);
        $wNext->br($wHead);

        $fs = $fin->load(Type::ptr(), $srcSlot);
        $fin->brIf($fin->icmp('eq', $fs, $ent0), $done, $copyBack);
        $copyBack->call('memcpy', Type::ptr(), [$ent0, $fs, $copyBack->mul($len, $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE))]);
        $copyBack->br($done);
        $done->call('free', Type::void(), [$tmp]);
        $done->call('__mir_array_index_drop', Type::void(), [$arr]);
        $done->ret(Value::int(Type::i1(), 1));
    }

    private function saI64(int $v): Value { return Value::int(Type::i64(), $v); }

    /** Address of entry `$idx` in the entry run at `$base`. */
    private function saEnt(Block $b, Value $base, Value $idx): Value
    {
        return $b->gep(Type::i8(), $base, [$b->mul($idx, $this->saI64(MemoryAbi::ARRAY_ENTRY_SIZE))]);
    }

    /** The word `$x` as the compare sees it: a cell int sign-extended, a cell string unmasked. */
    private function saNorm(Block $b, Value $x, Value $cellInt, Value $cellStr): Value
    {
        $asInt = $b->ashr($b->shl($x, $this->saI64(16)), $this->saI64(16));
        $asPtr = $b->and_($x, $this->saI64(MemoryAbi::CELL_PAYLOAD_MASK));
        return $b->select($cellInt, $asInt, $b->select($cellStr, $asPtr, $x));
    }

    /**
     * `__mir_array_conform(arr, kind)` — make a buffer honour a CONCRETE static
     * element claim again: when it is CELL-hinted (a by-ref callee with an
     * erased `array &$arr` rebuilt it as cells — the sort family) and `kind`
     * is a raw `ARRAY_ELEM_HINT_*` code, every cell is unboxed to that kind's
     * raw word in place and the hint becomes `kind`. Any other hint is left
     * alone. The mirror of {@see emitCellifyInplace}: no retain, no release
     * (a tagged pointer becomes the same pointer), and the ownership repr is
     * only re-encoded (REPR_CELL → the kind's own repr; scalars own nothing).
     * A cell of another kind than claimed (an int where a float was promised)
     * is converted where a conversion exists, else its payload is taken.
     */
    private function emitArrayConform(): void
    {
        $fn = $this->module->func('__mir_array_conform', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $kind = $fn->param(Type::i64(), 'kind');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $walk = $fn->block('walk');
        $phead = $fn->block('phead');
        $pbody = $fn->block('pbody');
        $hhead = $fn->block('hhead');
        $hbody = $fn->block('hbody');
        $hlive = $fn->block('hlive');
        $hadv = $fn->block('hadv');
        $stamp = $fn->block('stamp');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $chk);
        $done->retVoid();
        $fp = $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $chk->load(Type::i64(), $fp);
        $hint = $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $isCell = $chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $kindRaw = $chk->and_(
            $chk->icmp('ne', $kind, Value::int(Type::i64(), 0)),
            $chk->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)),
        );
        $chk->brIf($chk->and_($isCell, $kindRaw), $walk, $done);
        $len = $walk->load(Type::i64(), $arr);
        $iSlot = $walk->alloca(Type::i64(), 'cfi');
        $walk->store(Value::int(Type::i64(), 0), $iSlot);
        $walk->brIf($walk->icmp('ne', $this->hashedBit($walk, $flags), Value::int(Type::i64(), 0)), $hhead, $phead);

        $pi = $phead->load(Type::i64(), $iSlot);
        $phead->brIf($phead->icmp('sge', $pi, $len), $stamp, $pbody);
        $ps = $this->packedSlot($pbody, $arr, $pi);
        $pbody->store($pbody->call('__mir_cell_to_kind', Type::i64(), [$pbody->load(Type::i64(), $ps), $kind]), $ps);
        $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
        $pbody->br($phead);

        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $stamp, $hbody);
        $ek = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hbody->brIf($hbody->icmp('eq', $ek, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hadv, $hlive);
        $va = $this->entryAddr($hlive, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET);
        $hlive->store($hlive->call('__mir_cell_to_kind', Type::i64(), [$hlive->load(Type::i64(), $va), $kind]), $va);
        $hlive->br($hadv);
        $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hadv->br($hhead);

        $fl2 = $stamp->load(Type::i64(), $fp);
        $hinted = $stamp->or_($stamp->and_($fl2, Value::int(Type::i64(), ~MemoryAbi::ARRAY_ELEM_HINT_MASK)), $kind);
        $repr = $stamp->and_($fl2, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK));
        $hasRepr = $stamp->icmp('ne', $repr, Value::int(Type::i64(), 0));
        // STR=1<<4 → REPR_STR=1<<1, OBJ=2<<4 → 2<<1, ARR=3<<4 → 3<<1: the two
        // nibbles share their code, three bits apart; a scalar kind (5..7) owns
        // nothing, so its repr is 0.
        $shifted = $stamp->lshr($kind, Value::int(Type::i64(), 3));
        $isPtrKind = $stamp->icmp('ule', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR));
        $newRepr = $stamp->select($isPtrKind, $shifted, Value::int(Type::i64(), 0));
        $reprCleared = $stamp->and_($hinted, Value::int(Type::i64(), ~MemoryAbi::ARRAY_REPR_MASK));
        $withRepr = $stamp->or_($reprCleared, $newRepr);
        $stamp->store($stamp->select($hasRepr, $withRepr, $hinted), $fp);
        $stamp->retVoid();
    }

    /**
     * `__mir_array_conform_inner(arr, kind)` — {@see emitArrayConform} one level
     * down: every element of `arr` that is an ARRAY buffer is conformed to the
     * inner claim `kind`. `arr` itself must already speak raw words (conform it
     * to the ARR kind first). The nested half of a call binding: an erased or
     * cell-element `array<string, list<bool>>` built from boxed reads handed to
     * a `@param array<string, bool[]>` kept its inner buffers CELL-hinted, and
     * the callee read a boxed `false` raw — true.
     */
    /**
     * `__mir_claim_check(arr, kind, inner) -> i64` — does every element of `arr` meet a docblock element claim
     * (`kind`, an `ARRAY_ELEM_HINT_*` code; `inner` the nested claim of an ARR kind, 0 for none)? 0 when it does, else
     * the cell tag of the first element that does not (INT 1, BOOL 2, NULL 3, PTR 4, FLOAT 6, ARRAY 7, OBJ 8), which
     * the caller turns into php's TypeError. A buffer already hinted `kind` answers at once; an int meets a float
     * claim (php coerces it); a reference is seen through. Read-only: the buffer is the caller's.
     */
    private function emitClaimCheck(): void
    {
        $fn = $this->module->func('__mir_claim_check', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $kind = $fn->param(Type::i64(), 'kind');
        $inner = $fn->param(Type::i64(), 'inner');
        $i64 = static fn (int $v): Value => Value::int(Type::i64(), $v);
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $raw = $fn->block('raw');
        $walk = $fn->block('walk');
        $phead = $fn->block('phead');
        $pbody = $fn->block('pbody');
        $hhead = $fn->block('hhead');
        $hbody = $fn->block('hbody');
        $hlive = $fn->block('hlive');
        $hadv = $fn->block('hadv');
        $ok = $fn->block('ok');
        $ok->ret($i64(0));
        $e->brIf($e->icmp('eq', $arr, Value::null()), $ok, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $hint = $chk->and_($flags, $i64(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $len = $chk->load(Type::i64(), $arr);
        $same = $chk->and_($chk->icmp('eq', $hint, $kind), $chk->icmp('eq', $inner, $i64(0)));
        $done = $chk->or_($same, $chk->icmp('sle', $len, $i64(0)));
        $cellish = $chk->or_($chk->icmp('eq', $hint, $i64(0)), $chk->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_CELL)));
        $rawArr = $chk->and_($chk->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_ARR)), $chk->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_ARR)));
        $chkWalk = $fn->block('chk_walk');
        $chk->brIf($done, $ok, $chkWalk);
        $chkWalk->brIf($chkWalk->or_($cellish, $rawArr), $walk, $raw);
        // a typed buffer of another kind: its kind is every element's (an int meets a float claim, a scalar a string one)
        $coerces = $raw->and_($raw->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_FLOAT)), $raw->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_INT)));
        $numHint = $raw->or_($raw->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_INT)), $raw->or_(
            $raw->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_FLOAT)), $raw->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_BOOL))));
        $coerces = $raw->or_($coerces, $raw->and_($numHint, $raw->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_STR))));
        $rawBad = $fn->block('raw_bad');
        $raw->brIf($coerces, $ok, $rawBad);
        $rawBad->ret($this->claimTagOfHint($rawBad, $hint));

        $iSlot = $walk->alloca(Type::i64(), 'cci');
        $walk->store($i64(0), $iSlot);
        $walk->brIf($walk->icmp('ne', $this->hashedBit($walk, $flags), $i64(0)), $hhead, $phead);

        $pi = $phead->load(Type::i64(), $iSlot);
        $phead->brIf($phead->icmp('sge', $pi, $len), $ok, $pbody);
        $pw = $pbody->load(Type::i64(), $this->packedSlot($pbody, $arr, $pi));
        $pbody = $this->emitClaimCheckOne($fn, $pbody, $pw, $hint, $kind, $inner, 'p');
        $pbody->store($pbody->add($pi, $i64(1)), $iSlot);
        $pbody->br($phead);

        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $ok, $hbody);
        $ek = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hbody->brIf($hbody->icmp('eq', $ek, $i64(MemoryAbi::ARRAY_KIND_DELETED)), $hadv, $hlive);
        $hw = $hlive->load(Type::i64(), $this->entryAddr($hlive, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $hlive = $this->emitClaimCheckOne($fn, $hlive, $hw, $hint, $kind, $inner, 'h');
        $hlive->br($hadv);
        $hadv->store($hadv->add($hi, $i64(1)), $iSlot);
        $hadv->br($hhead);
    }

    /** The cell tag every element of a buffer hinted `$hint` carries ({@see emitClaimCheck}). */
    private function claimTagOfHint(Block $b, Value $hint): Value
    {
        $i64 = static fn (int $v): Value => Value::int(Type::i64(), $v);
        $t = $i64(MemoryAbi::CELL_TAG_PTR);
        foreach ([[MemoryAbi::ARRAY_ELEM_HINT_OBJ, MemoryAbi::CELL_TAG_OBJ], [MemoryAbi::ARRAY_ELEM_HINT_ARR, 7],
                [MemoryAbi::ARRAY_ELEM_HINT_INT, MemoryAbi::CELL_TAG_INT], [MemoryAbi::ARRAY_ELEM_HINT_FLOAT, 6],
                [MemoryAbi::ARRAY_ELEM_HINT_BOOL, 2]] as $m) {
            $t = $b->select($b->icmp('eq', $hint, $i64($m[0])), $i64($m[1]), $t);
        }
        return $t;
    }

    /** Check one element word against the claim; returns the continuation block (the bad path returns). */
    private function emitClaimCheckOne(FunctionDef $fn, Block $b, Value $w, Value $hint, Value $kind, Value $inner, string $tag): Block
    {
        $i64 = static fn (int $v): Value => Value::int(Type::i64(), $v);
        $deref = $fn->block('cc_ref_' . $tag);
        $judge = $fn->block('cc_judge_' . $tag);
        $bad = $fn->block('cc_bad_' . $tag);
        $judgeOk = $fn->block('cc_ok_' . $tag);
        $nest = $fn->block('cc_nest_' . $tag);
        $nestBad = $fn->block('cc_nestbad_' . $tag);
        $join = $fn->block('cc_join_' . $tag);
        // a raw nested-array buffer's word is the array itself; a cell carries its tag
        $isRawArr = $b->icmp('eq', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_ARR));
        $isTag = $b->icmp('ugt', $w, $i64(-4503599627370496));
        $nib = $b->and_($b->lshr($w, $i64(MemoryAbi::CELL_TAG_SHIFT)), $i64(MemoryAbi::CELL_TAG_MASK));
        // A buffer stamped CELL holds cells only (#776 was its last raw-word producer): there an untagged word is a
        // double, 0.0 and the denormals included. Only an unhinted buffer may still hold raw words; an untagged one
        // with clear top bits answers for itself there (tag 0, accepted).
        $rawW = $b->and_($b->icmp('eq', $b->lshr($w, $i64(48)), $i64(0)), $b->icmp('ne', $hint, $i64(MemoryAbi::ARRAY_ELEM_HINT_CELL)));
        $t0 = $b->select($isRawArr, $i64(7), $b->select($isTag, $nib, $b->select($rawW, $i64(0), $i64(6))));
        $b->brIf($b->icmp('eq', $t0, $i64(MemoryAbi::CELL_TAG_REF)), $deref, $judge);
        $rp = $deref->inttoptr($deref->and_($w, $i64(MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $rv = $deref->load(Type::i64(), $deref->gep(Type::i8(), $rp, [$i64(MemoryAbi::REF_VALUE_OFFSET)]));
        $rTag = $deref->icmp('ugt', $rv, $i64(-4503599627370496));
        $rNib = $deref->and_($deref->lshr($rv, $i64(MemoryAbi::CELL_TAG_SHIFT)), $i64(MemoryAbi::CELL_TAG_MASK));
        $rRaw = $deref->icmp('eq', $deref->lshr($rv, $i64(48)), $i64(0));
        $rt = $deref->select($rTag, $rNib, $deref->select($rRaw, $i64(0), $i64(6)));
        $deref->br($judge);
        $wPhi = $judge->phi(Type::i64());
        $wPhi->addIncoming($w, $b)->addIncoming($rv, $deref);
        $tPhi = $judge->phi(Type::i64());
        $tPhi->addIncoming($t0, $b)->addIncoming($rt, $deref);
        $t = $tPhi->value();
        $want = $this->claimTagOfHint($judge, $kind);
        $okTag = $judge->or_($judge->icmp('eq', $t, $want), $judge->icmp('eq', $t, $i64(0)));
        $intLike = $judge->or_($judge->icmp('eq', $t, $i64(MemoryAbi::CELL_TAG_INT)), $judge->icmp('eq', $t, $i64(MemoryAbi::CELL_TAG_BIGINT)));
        $okTag = $judge->or_($okTag, $judge->and_($intLike, $judge->or_(
            $judge->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_FLOAT)), $judge->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_INT)))));
        // a string claim takes any scalar, as a coercive `string` parameter does
        $scalar = $judge->or_($intLike, $judge->or_($judge->icmp('eq', $t, $i64(MemoryAbi::CELL_TAG_FLOAT)), $judge->icmp('eq', $t, $i64(MemoryAbi::CELL_TAG_BOOL))));
        $okTag = $judge->or_($okTag, $judge->and_($scalar, $judge->icmp('eq', $kind, $i64(MemoryAbi::ARRAY_ELEM_HINT_STR))));
        $badTag = $judge->select($judge->icmp('eq', $t, $i64(MemoryAbi::CELL_TAG_BIGINT)), $i64(MemoryAbi::CELL_TAG_INT), $t);
        $judge->brIf($okTag, $judgeOk, $bad);
        $bad->ret($badTag);
        $judgeOk->brIf($judgeOk->and_($judgeOk->icmp('eq', $t, $i64(7)), $judgeOk->icmp('ne', $inner, $i64(0))), $nest, $join);
        $np = $nest->inttoptr($nest->and_($wPhi->value(), $i64(MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $nr = $nest->call('__mir_claim_check', Type::i64(), [$np, $inner, $i64(0)]);
        $nest->brIf($nest->icmp('ne', $nr, $i64(0)), $nestBad, $join);
        $nestBad->ret($nr);
        return $join;
    }

    private function emitArrayConformInner(): void
    {
        $fn = $this->module->func('__mir_array_conform_inner', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $kind = $fn->param(Type::i64(), 'kind');
        $e = $fn->block('entry');
        $walk = $fn->block('walk');
        $phead = $fn->block('phead');
        $pbody = $fn->block('pbody');
        $hhead = $fn->block('hhead');
        $hbody = $fn->block('hbody');
        $hlive = $fn->block('hlive');
        $hadv = $fn->block('hadv');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $walk);
        $done->retVoid();
        $flags = $walk->load(Type::i64(), $this->hdr($walk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $walk->load(Type::i64(), $arr);
        $iSlot = $walk->alloca(Type::i64(), 'cii');
        $walk->store(Value::int(Type::i64(), 0), $iSlot);
        $walk->brIf($walk->icmp('ne', $this->hashedBit($walk, $flags), Value::int(Type::i64(), 0)), $hhead, $phead);

        $pi = $phead->load(Type::i64(), $iSlot);
        $phead->brIf($phead->icmp('sge', $pi, $len), $done, $pbody);
        $pw = $pbody->load(Type::i64(), $this->packedSlot($pbody, $arr, $pi));
        $pbody = $this->emitConformInnerOne($fn, $pbody, $pw, $kind, 'p');
        $pbody->store($pbody->add($pi, Value::int(Type::i64(), 1)), $iSlot);
        $pbody->br($phead);

        $hi = $hhead->load(Type::i64(), $iSlot);
        $hhead->brIf($hhead->icmp('sge', $hi, $len), $done, $hbody);
        $ek = $hbody->load(Type::i64(), $this->entryAddr($hbody, $arr, $hi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $hbody->brIf($hbody->icmp('eq', $ek, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED)), $hadv, $hlive);
        $hw = $hlive->load(Type::i64(), $this->entryAddr($hlive, $arr, $hi, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $hlive = $this->emitConformInnerOne($fn, $hlive, $hw, $kind, 'h');
        $hlive->br($hadv);
        $hadv->store($hadv->add($hi, Value::int(Type::i64(), 1)), $iSlot);
        $hadv->br($hhead);
    }

    /** Conform the element word `$w` when it is an array buffer; returns the
     *  continuation block. */
    private function emitConformInnerOne(FunctionDef $fn, Block $b, Value $w, Value $kind, string $tag): Block
    {
        $chk = $fn->block('ci_chk_' . $tag);
        $go = $fn->block('ci_go_' . $tag);
        $join = $fn->block('ci_join_' . $tag);
        $p = $b->and_($w, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK));
        $b->brIf($b->icmp('ugt', $p, Value::int(Type::i64(), 65535)), $chk, $join);
        $pp = $chk->inttoptr($p, Type::ptr());
        $t = $chk->load(Type::i64(), $chk->gep(Type::i8(), $pp, [Value::int(Type::i64(), MemoryAbi::RC_TAG_OFFSET)]));
        $chk->brIf($chk->icmp('eq', $t, Value::int(Type::i64(), MemoryAbi::ARRAY_TAG_MAGIC)), $go, $join);
        $go->call('__mir_array_conform', Type::void(), [$pp, $kind]);
        $go->br($join);
        return $join;
    }

    /**
     * `__mir_cell_to_kind(cell, kind) -> i64` — one cell as the raw word of a
     * concrete element kind ({@see emitArrayConform}). A pointer kind takes
     * the payload (a NULL cell → 0); INT unboxes (bigint-aware); FLOAT keeps a
     * double's bits and converts a tagged int; BOOL takes bit 0.
     */
    private function emitCellToKind(): void
    {
        $fn = $this->module->func('__mir_cell_to_kind', Type::i64());
        $cell = $fn->param(Type::i64(), 'cell');
        $kind = $fn->param(Type::i64(), 'kind');
        $e = $fn->block('entry');
        $ptrk = $fn->block('ptrk');
        $ptrNull = $fn->block('ptr_null');
        $ptrPay = $fn->block('ptr_pay');
        $intk = $fn->block('intk');
        $intTag = $fn->block('int_tag');
        $intRaw = $fn->block('int_raw');
        $floatk = $fn->block('floatk');
        $floatFromInt = $fn->block('float_from_int');
        $floatAsIs = $fn->block('float_asis');
        $boolk = $fn->block('boolk');
        $asis = $fn->block('asis');
        $mask = Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK);
        $istag = $e->icmp('ugt', $cell, Value::int(Type::i64(), -4503599627370496));
        $nib = $e->and_($e->lshr($cell, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $e->switch_($kind, $asis, [
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_STR), $ptrk),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ), $ptrk),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR), $ptrk),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT), $intk),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT), $floatk),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_BOOL), $boolk),
        ]);
        $asis->ret($cell);
        $isNull = $ptrk->and_($istag, $ptrk->icmp('eq', $nib, Value::int(Type::i64(), 3)));
        $ptrk->brIf($isNull, $ptrNull, $ptrPay);
        $ptrNull->ret(Value::int(Type::i64(), 0));
        $ptrPay->ret($ptrPay->select($istag, $ptrPay->and_($cell, $mask), $cell));
        $intk->brIf($istag, $intTag, $intRaw);
        $intTag->ret($intTag->call('__mir_ckey_unbox_int', Type::i64(), [$cell]));
        $intRaw->ret($cell);
        $isIntCell = $floatk->and_($istag, $floatk->or_(
            $floatk->icmp('eq', $nib, Value::int(Type::i64(), 1)),
            $floatk->icmp('eq', $nib, Value::int(Type::i64(), 5)),
        ));
        $floatk->brIf($isIntCell, $floatFromInt, $floatAsIs);
        $iv = $floatFromInt->call('__mir_ckey_unbox_int', Type::i64(), [$cell]);
        $floatFromInt->ret($floatFromInt->bitcast($floatFromInt->sitofp($iv, Type::f64()), Type::i64()));
        $floatAsIs->ret($this->denormDecode($floatAsIs, $cell));
        $boolk->ret($boolk->and_($cell, Value::int(Type::i64(), 1)));
    }

    /**
     * `__mir_elem_untag_kind(arr, v, kind) -> i64` — the scalar half of the
     * sound untag: an element read under a concrete INT/FLOAT/BOOL claim comes
     * back as that kind's raw word when the buffer is CELL-hinted
     * ({@see emitCellToKind}), widened when an INT buffer meets a FLOAT
     * claim, and untouched otherwise. Null-guarded like `__mir_elem_untag`.
     */
    private function emitElemUntagKind(): void
    {
        $fn = $this->module->func('__mir_elem_untag_kind', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $kind = $fn->param(Type::i64(), 'kind');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $chk = $fn->block('chk');
        $dec = $fn->block('dec');
        $raw = $fn->block('raw');
        $widen = $fn->block('widen');
        $arr = $this->shapeBase($e, $arr);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $chk);
        $asis->ret($v);
        $hint = $this->elemHint($chk, $arr);
        $isCell = $chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $chk->brIf($isCell, $dec, $raw);
        $dec->ret($dec->call('__mir_cell_to_kind', Type::i64(), [$v, $kind]));
        // The one raw mismatch {@see emitElemKindIs} admits: an INT buffer
        // under a FLOAT claim hands out the int's bits, which a `double`
        // consumer reads as a denormal — widen here, as php does.
        $intUnderFloat = $raw->and_(
            $raw->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT)),
            $raw->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT)),
        );
        $raw->brIf($intUnderFloat, $widen, $asis);
        $widen->ret($widen->bitcast($widen->sitofp($v, Type::f64()), Type::i64()));
    }

    /**
     * `__mir_elem_enum_ordinal(arr, v) -> i64` — the ENUM half of the sound
     * untag, and the mirror of {@see emitElemUntagKind} one kind over.
     *
     * An enum VALUE is an ordinal; an enum ELEMENT of a cell buffer is
     * `box_object(<Enum>__cases[ordinal])`, the per-case singleton
     * ({@see \Compile\Mir\Passes\EmitLlvmBuiltins::emitEnumSingletonPtr} is
     * the one owner of that direction). A shape read typed by the FIELD asks
     * for the ordinal, so stripping the tag like any other object pointer —
     * which is what an enum field got, it being `KIND_OBJ` — handed the
     * consumer the SINGLETON ADDRESS: `$m = ["k" => Suit::C]; $m["k"] ===
     * Suit::C` was false and `<Enum>__cases[<address>]` SIGBUS'd.
     *
     * The ordinal is at +16 of the singleton ({@see \Compile\Mir\Passes\
     * EmitLlvm::emitEnumCellSingletons}'s `{ MAGIC, desc, 0, ordinal }`).
     * A RAW-hinted buffer already holds the ordinal, so it passes through —
     * the same discrimination `__mir_elem_untag_kind` makes, by the hint and
     * not by the word. A NULL cell (a `?Suit` field) answers 0 rather than
     * dereferencing the payload, exactly as the `ptrk` arm does.
     */
    private function emitElemEnumOrdinal(): void
    {
        $fn = $this->module->func('__mir_elem_enum_ordinal', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $chk = $fn->block('chk');
        $dec = $fn->block('dec');
        $ord = $fn->block('ord');
        $zero = $fn->block('zero');
        $arr = $this->shapeBase($e, $arr);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $chk);
        $asis->ret($v);
        $hint = $this->elemHint($chk, $arr);
        $isCell = $chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $chk->brIf($isCell, $dec, $asis);
        $istag = $dec->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $nib = $dec->and_($dec->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $isObj = $dec->and_($istag, $dec->icmp('eq', $nib, Value::int(Type::i64(), 8)));
        $dec->brIf($isObj, $ord, $zero);
        $zero->ret(Value::int(Type::i64(), 0));
        $p = $ord->inttoptr($ord->and_($v, Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK)), Type::ptr());
        $ord->ret($ord->load(Type::i64(), $ord->gep(Type::i8(), $p, [Value::int(Type::i64(), 16)])));
    }

    /**
     * `__mir_elem_kind_is(arr, v, kind, nullok) -> i64` — 1 when the word `v`
     * read out of `arr` may be handed to a consumer that claims element kind
     * `kind` (an `ARRAY_ELEM_HINT_*` code), 0 when the claim is a lie. A shape
     * read's guard: the static type came from a docblock, the buffer's hint is
     * the fact. A RAW-hinted buffer is checked by the hint itself (its writer
     * typed every word the same way); a CELL buffer by the NaN-box nibble —
     * INT=1 BOOL=2 NULL=3 STR=4 BIGINT=5 FLOAT=untagged ARRAY=7 OBJECT=8
     * ({@see \Compile\MemoryAbi::CELL_TAG_REF}). An int passes a FLOAT claim
     * (php widens); NULL passes only with `nullok` (a `key?:`/`?T` field).
     */
    private function emitElemKindIs(): void
    {
        $fn = $this->module->func('__mir_elem_kind_is', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $v = $fn->param(Type::i64(), 'v');
        $kind = $fn->param(Type::i64(), 'kind');
        $nullOk = $fn->param(Type::i64(), 'nullok');
        $e = $fn->block('entry');
        $yes = $fn->block('yes');
        $chk = $fn->block('chk');
        $tagged = $fn->block('tagged');
        $raw = $fn->block('raw');
        $one = Value::int(Type::i64(), 1);
        $arr = $this->shapeBase($e, $arr);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $yes, $chk);
        $yes->ret($one);
        $hint = $this->elemHint($chk, $arr);
        $isCell = $chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $chk->brIf($isCell, $tagged, $raw);
        // A RAW hint is the writer's word on every element at once: it passes
        // when it IS the claim, when nothing stamped it (0 — an empty
        // literal, a fresh buffer), or when an INT buffer meets a FLOAT claim
        // (php widens; {@see emitElemUntagKind} converts). Anything else is a
        // homogeneous literal or a typed result under a docblock that lies —
        // `strlen($p[1])` over `[1, 2]` walked an int as a string pointer.
        $rawOk = $raw->or_($raw->icmp('eq', $hint, $kind),
            $raw->or_($raw->icmp('eq', $hint, Value::int(Type::i64(), 0)),
                $raw->and_(
                    $raw->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT)),
                    $raw->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT)),
                )));
        $raw->ret($raw->zext($rawOk, Type::i64()));
        $istag = $tagged->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496));
        $nib = $tagged->and_($tagged->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $nibInt = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 1)));
        $nibBool = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 2)));
        $nibNull = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 3)));
        $nibStr = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 4)));
        $nibBigInt = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 5)));
        $nibArr = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 7)));
        $nibObj = $tagged->and_($istag, $tagged->icmp('eq', $nib, Value::int(Type::i64(), 8)));
        $isInt = $tagged->or_($nibInt, $nibBigInt);
        $isFloat = $tagged->or_($tagged->xor_($istag, Value::int(Type::i1(), 1)), $isInt);
        $kindStr = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_STR));
        $kindObj = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_OBJ));
        $kindArr = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_ARR));
        $kindInt = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_INT));
        $kindFloat = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_FLOAT));
        $kindBool = $tagged->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_BOOL));
        $want = $tagged->select($kindStr, $nibStr,
            $tagged->select($kindObj, $nibObj,
            $tagged->select($kindArr, $nibArr,
            $tagged->select($kindInt, $isInt,
            $tagged->select($kindFloat, $isFloat,
            $tagged->select($kindBool, $nibBool,
                Value::int(Type::i1(), 1)))))));
        $nullPass = $tagged->and_($nibNull, $tagged->icmp('ne', $nullOk, Value::int(Type::i64(), 0)));
        $tagged->ret($tagged->zext($tagged->or_($want, $nullPass), Type::i64()));
    }

    /**
     * `__mir_elem_encode(arr, cell) -> i64` — the word a boxed value is STORED
     * as, and the buffer it lands in: the store half of the element-channel
     * rule, the mirror of {@see emitElemDecode}. A cell-typed writer makes the
     * buffer a CELL buffer — all of it, consistently:
     *   hint CELL          → the cell;
     *   hint 0 (unstamped) → the cell, hint stamped CELL (today's claim for a
     *                        boxed store, kept);
     *   any raw hint       → `__mir_array_cellify_inplace`, then the cell.
     * Never a raw payload into a raw buffer: that would make EVERY cell-typed
     * reader (cursor family, walkers, merges) decode by hint, where today only
     * the keyed read, foreach and the erased index-get do. A buffer is
     * raw-hinted exactly as long as no cell-typed store has touched it, and a
     * raw-typed alias of a cellified buffer reads it through the CELL-hint
     * untag that the concrete str/obj readers already carry. A REF cell
     * (nibble 9) is a cell like any other here.
     */
    private function emitElemEncode(): void
    {
        $fn = $this->module->func('__mir_elem_encode', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $cell = $fn->param(Type::i64(), 'cell');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $chk = $fn->block('chk');
        $h0 = $fn->block('h0');
        $mism = $fn->block('mism');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $chk);
        $asis->ret($cell);
        $fp = $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $chk->load(Type::i64(), $fp);
        $hint = $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $chk->switch_($hint, $mism, [
            new SwitchCase(Value::int(Type::i64(), 0), $h0),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL), $asis),
        ]);
        // Hint 0 is an empty or never-described buffer — except one that owns
        // raw closure envs (repr CLO): those are rewritten as the object cells
        // they are, or they would sit untagged under a CELL hint.
        $h0clo = $fn->block('h0clo');
        $h0plain = $fn->block('h0plain');
        $isClo = $h0->icmp('eq', $h0->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO));
        $h0->brIf($isClo, $h0clo, $h0plain);
        $h0clo->call('__mir_array_cellify_inplace', Type::void(), [$arr, Value::int(Type::i64(), 0)]);
        $h0clo->ret($cell);
        // The shared immortal empty array (and any immortal literal) is never
        // written: stamping CELL on the singleton made every later `[]` that was
        // cow-copied from it inherit a CELL hint, so an `int[]` built from `[]`
        // stored tagged words a raw reader then misread (`$w < 0` marker in
        // mb_ucfirst, a double free of the boxed word). The private copy the
        // writer is about to make gets its own stamp.
        $h0stamp = $fn->block('h0stamp');
        $h0plain->brIf(
            $h0plain->icmp('sgt', $h0plain->load(Type::i64(), $this->hdr($h0plain, $arr, MemoryAbi::ARRAY_RC_OFFSET)), Value::int(Type::i64(), 1 << 61)),
            $asis,
            $h0stamp,
        );
        $h0stamp->store($h0stamp->or_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)), $fp);
        $h0stamp->ret($cell);
        $mism->call('__mir_array_cellify_inplace', Type::void(), [$arr, $hint]);
        $mism->ret($cell);
    }

    /**
     * `__mir_array_cellified_copy(src) -> ptr` — an OWNED copy of `src` whose
     * elements are cells: the copy co-owns the elements by the buffer's hint,
     * then a raw-hinted buffer is cellified in place (an unstamped one is
     * empty). What a consumer with a CELL element contract takes from an array
     * that only its runtime hint describes — the `(object)` bag, a `...$mixed`
     * spread into a cell-valued literal.
     */
    private function emitCellifiedCopy(): void
    {
        $fn = $this->module->func('__mir_array_cellified_copy', Type::ptr());
        $src = $fn->param(Type::ptr(), 'src');
        $e = $fn->block('entry');
        $cellify = $fn->block('cellify');
        $done = $fn->block('done');
        $copy = $e->call('__mir_array_copy', Type::ptr(), [$src]);
        $hint = $this->elemHint($e, $copy);
        $e->switch_($hint, $cellify, [
            new SwitchCase(Value::int(Type::i64(), 0), $done),
            new SwitchCase(Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL), $done),
        ]);
        $cellify->call('__mir_array_cellify_inplace', Type::void(), [$copy, $hint]);
        $cellify->br($done);
        $done->ret($copy);
    }

    /**
     * `__mir_cell_to_bag(v, scalarKey) -> ptr` — the OWNED dynamic-property bag
     * `(object)$v` gives a runtime-classified value, php's rules per kind: an
     * ARRAY → a copy of it whose elements are cells (the bag is a cell channel,
     * so a raw-hinted buffer is cellified after the copy co-owns its elements;
     * the copy is what makes `$o->k = …` invisible to the source array); NULL
     * → an empty bag; any SCALAR → `['scalar' => $v]` (the key string is the
     * caller's interned literal — a runtime body has no string pool). An
     * OBJECT is not a bag question at all and never reaches here: the caller
     * dispatches tag 8 to the object itself first.
     */
    private function emitCellToBag(): void
    {
        $fn = $this->module->func('__mir_cell_to_bag', Type::ptr());
        $v = $fn->param(Type::i64(), 'v');
        $key = $fn->param(Type::ptr(), 'scalarKey');
        $e = $fn->block('entry');
        $tagged = $fn->block('tagged');
        $chkarr = $fn->block('chkarr');
        $doarr = $fn->block('doarr');
        $donull = $fn->block('donull');
        $scalar = $fn->block('scalar');
        $mask = Value::int(Type::i64(), MemoryAbi::CELL_PAYLOAD_MASK);
        // A raw double (no NaN-box) is a scalar.
        $e->brIf($e->icmp('ugt', $v, Value::int(Type::i64(), -4503599627370496)), $tagged, $scalar);
        $nib = $tagged->and_($tagged->lshr($v, Value::int(Type::i64(), 48)), Value::int(Type::i64(), 15));
        $tagged->brIf($tagged->icmp('eq', $nib, Value::int(Type::i64(), 3)), $donull, $chkarr);
        $chkarr->brIf($chkarr->icmp('eq', $nib, Value::int(Type::i64(), 7)), $doarr, $scalar);
        // ARRAY: a copy whose elements are cells ({@see emitCellifiedCopy}).
        $src = $doarr->inttoptr($doarr->and_($v, $mask), Type::ptr());
        $doarr->ret($doarr->call('__mir_array_cellified_copy', Type::ptr(), [$src]));
        // NULL: an empty bag.
        $empty = $donull->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $donull->store(Value::int(Type::i64(), 0), $empty);
        $donull->ret($empty);
        // SCALAR: `['scalar' => $v]`, a CELL buffer (the word is already a cell).
        $one = $scalar->call('__mir_array_alloc', Type::ptr(), [Value::int(Type::i64(), 0)]);
        $scalar->store(Value::int(Type::i64(), 0), $one);
        $bag = $scalar->call('__mir_array_set_str', Type::ptr(),
            [$one, $key, $v, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $fp = $this->hdr($scalar, $bag, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $scalar->store($scalar->or_($scalar->load(Type::i64(), $fp),
            Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CELL | MemoryAbi::ARRAY_ELEM_HINT_CELL)), $fp);
        $scalar->ret($bag);
    }

    /**
     * `__mir_elem_encode_raw(arr, raw, kind, convert) -> i64` — the word a RAW value of
     * static element-kind `kind` (an `ARRAY_ELEM_HINT_*` code, 0 for a word
     * with no describable shape) is stored as: boxed by that kind when the
     * buffer is already CELL-hinted, itself otherwise. `convert` != 0 (an ERASED
     * base, whose hint is its only description) also cellifies a raw buffer
     * holding another kind first. The raw-store mirror of
     * {@see emitElemEncode}: a raw store into a cell buffer used to land a
     * bare word among tagged ones (an erased `$rec['commands'] = array_filter(…)`
     * into a heterogeneous literal, a string into a `string[]` param that
     * arrived as cells).
     */
    private function emitElemEncodeRaw(): void
    {
        $fn = $this->module->func('__mir_elem_encode_raw', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $raw = $fn->param(Type::i64(), 'raw');
        $kind = $fn->param(Type::i64(), 'kind');
        $convert = $fn->param(Type::i64(), 'convert');
        $e = $fn->block('entry');
        $asis = $fn->block('asis');
        $chk = $fn->block('chk');
        $box = $fn->block('box');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $asis, $chk);
        $asis->ret($raw);
        $hint = $this->elemHint($chk, $arr);
        $isCell = $chk->icmp('eq', $hint, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL));
        $chk2 = $fn->block('chk2');
        $mism = $fn->block('mism');
        $chk->brIf($isCell, $box, $chk2);
        // A raw buffer described as another kind (`$a[] = 1` into a string-valued
        // array that arrived through a bare `array` param): stamping the new kind
        // would reread the old elements as it. Cellify them first, then box.
        $len = $chk2->load(Type::i64(), $arr);
        $differs = $chk2->and_(
            $chk2->and_($chk2->icmp('ne', $hint, Value::int(Type::i64(), 0)), $chk2->and_($chk2->icmp('ne', $kind, Value::int(Type::i64(), 0)), $chk2->icmp('ne', $convert, Value::int(Type::i64(), 0)))),
            $chk2->and_($chk2->icmp('ne', $hint, $kind), $chk2->icmp('ugt', $len, Value::int(Type::i64(), 0))));
        $chk2->brIf($differs, $mism, $asis);
        $mism->call('__mir_array_cellify_inplace', Type::void(), [$arr, $hint]);
        // A CELL-kind value is boxed already: only the buffer needed converting.
        $mism->brIf($mism->icmp('eq', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)), $asis, $box);
        $box->ret($box->call('__mir_box_by_repr', Type::i64(), [$raw, $kind]));
    }

    /**
     * `__mir_elem_stamp_raw(arr, hint, repr)` — the hint (and, when `repr` is
     * non-zero, the ownership repr) a raw store records on the buffer it just
     * wrote — UNLESS the buffer is CELL-hinted, in which case the value went in
     * boxed ({@see emitElemEncodeRaw}) and the buffer's description must not
     * change. `hint` 0 clears the hint, as a store of an undescribable word
     * always has.
     */
    private function emitElemStampRaw(): void
    {
        $fn = $this->module->func('__mir_elem_stamp_raw', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $hint = $fn->param(Type::i64(), 'hint');
        $repr = $fn->param(Type::i64(), 'repr');
        $e = $fn->block('entry');
        $done = $fn->block('done');
        $st = $fn->block('st');
        $fp = $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $e->load(Type::i64(), $fp);
        $cur = $e->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $e->brIf($e->icmp('eq', $cur, Value::int(Type::i64(), MemoryAbi::ARRAY_ELEM_HINT_CELL)), $done, $st);
        $done->retVoid();
        $hinted = $st->or_($st->and_($flags, Value::int(Type::i64(), ~MemoryAbi::ARRAY_ELEM_HINT_MASK)), $hint);
        $withRepr = $st->or_($st->and_($hinted, Value::int(Type::i64(), ~MemoryAbi::ARRAY_REPR_MASK)), $repr);
        $st->store($st->select($st->icmp('ne', $repr, Value::int(Type::i64(), 0)), $withRepr, $hinted), $fp);
        $st->retVoid();
    }

    /**
     * `__mir_array_clo_stamp(arr)` — after a closure-element store that took
     * its own count, claim {@see MemoryAbi::ARRAY_REPR_CLO} for the buffer,
     * but only when that claim is TRUE of every closure word in it: the buffer
     * already says CLO, or the value just stored is its only entry. A buffer
     * built by anything else (a builder copying closure words without counting
     * them, a described buffer) keeps its bits — its closures then leak, as
     * they always did, rather than being given back a count nobody took.
     */
    private function emitCloStamp(): void
    {
        $fn = $this->module->func('__mir_array_clo_stamp', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $st = $fn->block('st');
        $done = $fn->block('done');
        $fp = $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $flags = $e->load(Type::i64(), $fp);
        $desc = $e->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $e->brIf($e->icmp('eq', $desc, Value::int(Type::i64(), 0)), $chk, $done);
        $len = $chk->load(Type::i64(), $arr);
        $chk->brIf($chk->icmp('eq', $len, Value::int(Type::i64(), 1)), $st, $done);
        $st->store($st->or_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO)), $fp);
        $st->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_array_clo_drop(arr, old)` — the overwrite / `unset` drop of one
     * closure slot, taken only when the buffer OWNS its closure words (repr
     * CLO, no hint). `old` is the word the slot held; the release self-guards
     * on the closure magic, so a function-name string or an `[obj, 'm']`
     * array in a `callable` slot is left alone.
     */
    private function emitCloDrop(): void
    {
        $fn = $this->module->func('__mir_array_clo_drop', Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $old = $fn->param(Type::i64(), 'old');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $drop = $fn->block('drop');
        $done = $fn->block('done');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $desc = $chk->and_($flags, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $owns = $chk->icmp('eq', $desc, Value::int(Type::i64(), MemoryAbi::ARRAY_REPR_CLO));
        $chk->brIf($owns, $drop, $done);
        $drop->call('__mir_closure_release', Type::void(), [$drop->inttoptr($old, Type::ptr())]);
        $drop->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_array_unshift(arr, val) -> ptr` — prepend `val` (PACKED
     * list op): realloc to len+1, slide existing right one slot, store
     * val at index 0, bump len + next_int. Returns the relocated
     * buffer. HASHED unshift is not surfaced (a list operation); callers
     * use it on packed vecs only.
     */
    private function emitUnshift(): void
    {
        $i64 = Type::i64();
        $fn = $this->module->func('__mir_array_unshift', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $val = $fn->param(Type::i64(), 'val');
        $e = $fn->block('entry');
        if (Debug::$emptyArraySingleton) { $arr = $e->call('__mir_array_deimmortal', Type::ptr(), [$arr]); }
        $e->call('__mir_array_index_drop', Type::void(), [$arr]);
        // A uniquely owned heap PACKED buffer prepends into its head gap
        // ({@see MemoryAbi::ARRAY_HEAD_GAP_OFFSET}): the header moves back one
        // slot, O(1). Without a gap it is regrown WITH one — front slack of its
        // own length, back slack of half — so a run of prepends (or prepends
        // mixed with appends) pays one O(n) move per O(n) calls.
        $tag = $e->load($i64, $this->hdr($e, $arr, MemoryAbi::RC_TAG_OFFSET));
        $flags = $e->load($i64, $this->hdr($e, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $rc = $e->load($i64, $this->hdr($e, $arr, MemoryAbi::ARRAY_RC_OFFSET));
        $ulen = $e->load($i64, $arr);
        $own = $e->and_(
            $e->and_($e->icmp('eq', $tag, Value::int($i64, MemoryAbi::ARRAY_TAG_MAGIC)), $this->isPackedIr($e, $flags)),
            $e->icmp('eq', $rc, Value::int($i64, 1)),
        );
        $gchk = $fn->block('gap_chk');
        $slide = $fn->block('slide');
        $regrow = $fn->block('regrow');
        $b = $fn->block('plain');
        $e->brIf($own, $gchk, $b);
        $ucap = $gchk->load($i64, $this->hdr($gchk, $arr, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $gap = $gchk->load($i64, $this->hdr($gchk, $arr, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $gchk->brIf($gchk->icmp('sgt', $gap, Value::int($i64, 0)), $slide, $regrow);

        // Every old word is read (above) before the first store: the new header
        // overlaps the old one, and the new element 0 lands on the old gap word.
        $nl = $slide->add($ulen, Value::int($i64, 1));
        $np = $this->hdr($slide, $arr, -MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE);
        $slide->store(Value::int($i64, MemoryAbi::ARRAY_TAG_MAGIC), $this->hdr($slide, $np, MemoryAbi::RC_TAG_OFFSET));
        $slide->store($nl, $np);
        $slide->store($slide->add($ucap, Value::int($i64, 1)), $this->hdr($slide, $np, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $slide->store($nl, $this->hdr($slide, $np, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $slide->store($rc, $this->hdr($slide, $np, MemoryAbi::ARRAY_RC_OFFSET));
        $slide->store($flags, $this->hdr($slide, $np, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $slide->store(Value::int($i64, 0), $this->hdr($slide, $np, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $slide->store($slide->sub($gap, Value::int($i64, 1)), $this->hdr($slide, $np, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $slide->store($val, $this->hdr($slide, $np, MemoryAbi::ARRAY_HEADER_SIZE));
        $slide->ret($np);

        // Regrow (gap 0, so the realloc keeps the block start): block =
        // tag + g gap slots + header + cap slots, g = len + 4,
        // cap = (len+1) * 3/2 + 4. The data moves first — its new home is
        // past the new header, its old one under it.
        $g = $regrow->add($ulen, Value::int($i64, 4));
        $rl = $regrow->add($ulen, Value::int($i64, 1));
        $rcap = $regrow->add($regrow->add($rl, $regrow->lshr($rl, Value::int($i64, 1))), Value::int($i64, 4));
        $esz = Value::int($i64, MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE);
        $rbytes = $regrow->add($regrow->mul($regrow->add($g, $rcap), $esz), Value::int($i64, MemoryAbi::ARRAY_HEADER_SIZE));
        $rp = $regrow->call('__mir_realloc_tagged', Type::ptr(), [$arr, $rbytes]);
        $rnp = $regrow->gep(Type::i8(), $rp, [$regrow->mul($g, $esz)]);
        $regrow->call('memmove', Type::ptr(), [
            $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_HEADER_SIZE + MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE),
            $this->hdr($regrow, $rp, MemoryAbi::ARRAY_HEADER_SIZE),
            $regrow->mul($ulen, $esz),
        ]);
        $regrow->store(Value::int($i64, MemoryAbi::ARRAY_TAG_MAGIC), $this->hdr($regrow, $rnp, MemoryAbi::RC_TAG_OFFSET));
        $regrow->store($rl, $rnp);
        $regrow->store($rcap, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $regrow->store($rl, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $regrow->store($rc, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_RC_OFFSET));
        $regrow->store($flags, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $regrow->store(Value::int($i64, 0), $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_NBUCKETS_OFFSET));
        $regrow->store($g, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_HEAD_GAP_OFFSET));
        $regrow->store($val, $this->hdr($regrow, $rnp, MemoryAbi::ARRAY_HEADER_SIZE));
        $regrow->ret($rnp);

        $len = $b->load(Type::i64(), $arr);
        $newlen = $b->add($len, Value::int(Type::i64(), 1));
        $bytes = $b->add(
            $b->mul($newlen, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)),
            Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE),
        );
        $reloc = $b->call('__mir_realloc_tagged', Type::ptr(), [$arr, $bytes]);
        $b->store($newlen, $this->hdr($b, $reloc, MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $dst = $b->gep(Type::i8(), $reloc, [Value::int(Type::i64(), MemoryAbi::ARRAY_HEADER_SIZE + MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE)]);
        $src = $this->hdr($b, $reloc, MemoryAbi::ARRAY_HEADER_SIZE);
        $mvBytes = $b->mul($len, Value::int(Type::i64(), MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE));
        $b->call('memmove', Type::ptr(), [$dst, $src, $mvBytes]);
        $b->store($val, $this->hdr($b, $reloc, MemoryAbi::ARRAY_HEADER_SIZE));
        $b->store($newlen, $reloc);
        $b->store($newlen, $this->hdr($b, $reloc, MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $b->ret($reloc);
    }

    /**
     * `__mir_array_unshift_all(arr, vals) -> ptr` — prepend every element of
     * `vals`, keeping their order, in front of `arr`. This is
     * `array_unshift($a, ...$pack)`, whose pack is a runtime array and so has no
     * fixed argument count to expand against.
     *
     * Walks `vals` BACK TO FRONT calling `__mir_array_unshift`, so the pack's
     * first element ends up in front. That prepends into `arr`'s OWN buffer and
     * keeps its repr stamp, which is the whole reason this is here and not a
     * call-site rewrite to `[$pack…, ...$a]`: rebuilding the array gives the
     * result a FRESH stamp, and a bare-`array` property whose reads decode by
     * tag then reads its elements as denormals. Measured, not assumed — the
     * rewrite was written, tried against the oracle, and printed
     * `2.1250588003432E-314` for `$this->stack`.
     *
     * Each value gains a second owner (by the PACK's element hint, repr when
     * unstamped, as `__mir_array_union` does): the pack is a temporary that is
     * released after the call, while its elements now live in `arr`.
     */
    private function emitUnshiftAll(): void
    {
        $fn = $this->module->func('__mir_array_unshift_all', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $vals = $fn->param(Type::ptr(), 'vals');
        $e = $fn->block('entry');
        $go = $fn->block('go');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $ret = $fn->block('ret');

        $curSlot = $e->alloca(Type::ptr(), 'cur');
        $e->store($arr, $curSlot);
        $iSlot = $e->alloca(Type::i64(), 'i');
        $e->store(Value::int(Type::i64(), -1), $iSlot);
        // The null test comes BEFORE the header reads: an empty pack is a legal
        // `array_unshift($a, ...[])` and must not deref a null buffer.
        $e->brIf($e->icmp('eq', $vals, Value::null()), $ret, $go);

        // live_len compacts tombstones out so the walk sees a clean 0..len range.
        $n = $go->call('__mir_array_live_len', Type::i64(), [$vals]);
        $go->store($go->sub($n, Value::int(Type::i64(), 1)), $iSlot);
        $go->br($head);

        $hi = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('slt', $hi, Value::int(Type::i64(), 0)), $ret, $body);

        $bi = $body->load(Type::i64(), $iSlot);
        $v = $body->call('__mir_array_value_at', Type::i64(), [$vals, $bi]);
        $body = $this->emitRetainByHintOrRepr($fn, $body, $v, $vals, 'ua');
        $new = $body->call('__mir_array_unshift', Type::ptr(),
            [$body->load(Type::ptr(), $curSlot), $v]);
        $body->store($new, $curSlot);
        $body->store($body->sub($bi, Value::int(Type::i64(), 1)), $iSlot);
        $body->br($head);

        $ret->ret($ret->load(Type::ptr(), $curSlot));
    }

    /**
     * `__mir_array_implode(sep, arr) -> ptr` — join string-valued
     * elements with `sep`. Mirrors `__mir_implode` but fetches each
     * value via `__mir_array_value_at` (mode-agnostic). Two passes:
     * sum lengths, then copy with separators.
     */
    private function emitImplode(): void
    {
        $fn = $this->module->func('__mir_array_implode', Type::ptr());
        $fn->param(Type::ptr(), 'sep');
        $fn->param(Type::ptr(), 'arr');
        $e = $fn->block('entry');
        // live_len compacts out tombstones so both passes see a clean range.
        $e->raw('  %len = call i64 @__mir_array_live_len(ptr %arr)');
        // implode(sep, []) === "" — MUST short-circuit an empty array. The size
        // math in %alloc is `acc + seplen*(len-1) + 1`; for len==0 that is
        // `-seplen + 1`, which for a multi-char separator is NEGATIVE. str_alloc
        // then tests the size UNSIGNED, routing a negative size to the big path →
        // malloc(size+HEADER) of a wrapped tiny value → the returned data ptr is
        // PAST the allocation → OOB read/write (layout-flaky heap corruption).
        // The cell variant already guards this. str_alloc(1) is a valid len-0
        // buffer (cap 32, len n-1 = 0); NUL-terminate its data byte.
        $e->raw('  %isempty = icmp sle i64 %len, 0');
        $e->raw('  br i1 %isempty, label %empty, label %init');
        $empty = $fn->block('empty');
        $empty->raw('  %eb = call ptr @__mir_str_alloc(i64 1)');
        $empty->raw('  store i8 0, ptr %eb');
        $empty->raw('  ret ptr %eb');
        $init = $fn->block('init');
        // Header length (binary-safe, O(1)) NOT libc strlen: a manticore string
        // may carry no trailing NUL (str_set_len writes none), so libc strlen
        // over-reads into adjacent heap — and since the sizing pass and the copy
        // pass strlen independently, a str_alloc landing next door between them
        // yields el2 > el → the copy overruns the buffer. __mir_strlen reads
        // len@-16, identical across both passes.
        $init->raw('  %seplen = call i64 @__mir_strlen(ptr %sep)');
        // Element stride / bias chosen ONCE (PACKED 8B slot vs HASHED 24B entry
        // value); the loops then load each element ptr inline instead of an
        // out-of-line __mir_array_value_at CALL per element per pass.
        $iiFO = (string) MemoryAbi::ARRAY_FLAGS_OFFSET;
        $iiES = (string) MemoryAbi::ARRAY_ENTRY_SIZE;
        $iiVO = (string) MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET;
        $iiH  = (string) MemoryAbi::ARRAY_HEADER_SIZE;
        $init->raw('  %iflagp = getelementptr inbounds i8, ptr %arr, i64 ' . $iiFO);
        $init->raw('  %iflags = load i64, ptr %iflagp');
        $init->raw('  %iflagsh = and i64 %iflags, ' . (string) MemoryAbi::ARRAY_FLAG_HASHED);
        $init->raw('  %ihash = icmp ne i64 %iflagsh, 0');
        $init->raw('  %istride = select i1 %ihash, i64 ' . $iiES . ', i64 8');
        $init->raw('  %ibias0 = select i1 %ihash, i64 ' . $iiVO . ', i64 0');
        $init->raw('  %ibias = add i64 %ibias0, ' . $iiH);
        // The slots may be BOXED CELLS while the static type said
        // `string[]` — `array_keys()` answers cells. The array records
        // what it holds; mask each element to its payload when it does.
        // Masking a raw string pointer is the identity (every userspace
        // address fits 48 bits), so one select covers both worlds — and
        // unlike routing the whole join to the CELL variant it cannot
        // render a raw pointer as a denormal double when the stamp and
        // the contents disagree (measured on linux/arm64).
        $init->raw('  %ihintn = and i64 %iflags, ' . (string) MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $init->raw('  %ihintc = icmp eq i64 %ihintn, ' . (string) MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $init->raw('  %accp = alloca i64');
        $init->raw('  store i64 0, ptr %accp');
        $init->raw('  %ip = alloca i64');
        $init->raw('  store i64 0, ptr %ip');
        $init->raw('  br label %sumc');
        $sumc = $fn->block('sumc');
        $sumc->raw('  %i = load i64, ptr %ip');
        $sumc->raw('  %sd = icmp slt i64 %i, %len');
        $sumc->raw('  br i1 %sd, label %sumb, label %alloc');
        $sumb = $fn->block('sumb');
        $sumb->raw('  %iea0 = mul i64 %i, %istride');
        $sumb->raw('  %iea = add i64 %ibias, %iea0');
        $sumb->raw('  %eap = getelementptr inbounds i8, ptr %arr, i64 %iea');
        $sumb->raw('  %ev0 = load i64, ptr %eap');
        $sumb->raw('  %evp = and i64 %ev0, 281474976710655');
        $sumb->raw('  %ev = select i1 %ihintc, i64 %evp, i64 %ev0');
        $sumb->raw('  %es = inttoptr i64 %ev to ptr');
        $sumb->raw('  %el = call i64 @__mir_strlen(ptr %es)');
        $sumb->raw('  %a = load i64, ptr %accp');
        $sumb->raw('  %a2 = add i64 %a, %el');
        $sumb->raw('  store i64 %a2, ptr %accp');
        $sumb->raw('  %i2 = add i64 %i, 1');
        $sumb->raw('  store i64 %i2, ptr %ip');
        $sumb->raw('  br label %sumc');
        $alloc = $fn->block('alloc');
        $alloc->raw('  %acc = load i64, ptr %accp');
        $alloc->raw('  %lm1 = sub i64 %len, 1');
        $alloc->raw('  %sb = mul i64 %seplen, %lm1');
        $alloc->raw('  %t = add i64 %acc, %sb');
        $alloc->raw('  %sz = add i64 %t, 1');
        $alloc->raw('  %buf = call ptr @__mir_str_alloc(i64 %sz)');
        $alloc->raw('  store i8 0, ptr %buf');
        $alloc->raw('  store i64 0, ptr %ip');
        $alloc->raw('  %wp = alloca i64');
        $alloc->raw('  store i64 0, ptr %wp');
        $alloc->raw('  br label %cpc');
        $cpc = $fn->block('cpc');
        $cpc->raw('  %j = load i64, ptr %ip');
        $cpc->raw('  %cd = icmp slt i64 %j, %len');
        $cpc->raw('  br i1 %cd, label %cpb, label %fin');
        $cpb = $fn->block('cpb');
        $cpb->raw('  %first = icmp eq i64 %j, 0');
        $cpb->raw('  br i1 %first, label %nosep, label %dosep');
        $dosep = $fn->block('dosep');
        $dosep->raw('  %w0 = load i64, ptr %wp');
        $dosep->raw('  %dst0 = getelementptr inbounds i8, ptr %buf, i64 %w0');
        $dosep->raw('  call ptr @memcpy(ptr %dst0, ptr %sep, i64 %seplen)');
        $dosep->raw('  %w0b = add i64 %w0, %seplen');
        $dosep->raw('  store i64 %w0b, ptr %wp');
        $dosep->raw('  br label %nosep');
        $nosep = $fn->block('nosep');
        $nosep->raw('  %jea0 = mul i64 %j, %istride');
        $nosep->raw('  %jea = add i64 %ibias, %jea0');
        $nosep->raw('  %eap2 = getelementptr inbounds i8, ptr %arr, i64 %jea');
        $nosep->raw('  %ev20 = load i64, ptr %eap2');
        $nosep->raw('  %ev2p = and i64 %ev20, 281474976710655');
        $nosep->raw('  %ev2 = select i1 %ihintc, i64 %ev2p, i64 %ev20');
        $nosep->raw('  %es2 = inttoptr i64 %ev2 to ptr');
        $nosep->raw('  %el2 = call i64 @__mir_strlen(ptr %es2)');
        $nosep->raw('  %w1 = load i64, ptr %wp');
        $nosep->raw('  %dst1 = getelementptr inbounds i8, ptr %buf, i64 %w1');
        $nosep->raw('  call ptr @memcpy(ptr %dst1, ptr %es2, i64 %el2)');
        $nosep->raw('  %w2 = add i64 %w1, %el2');
        $nosep->raw('  store i64 %w2, ptr %wp');
        $nosep->raw('  %j2 = add i64 %j, 1');
        $nosep->raw('  store i64 %j2, ptr %ip');
        $nosep->raw('  br label %cpc');
        $fin = $fn->block('fin');
        $fin->raw('  %wf = load i64, ptr %wp');
        $fin->raw('  %nulp = getelementptr inbounds i8, ptr %buf, i64 %wf');
        $fin->raw('  store i8 0, ptr %nulp');
        $fin->raw('  ret ptr %buf');
    }

    /**
     * `__mir_array_isset_int(arr, idx) -> i64` — 1 if the key exists.
     * PACKED: 0 <= idx < len. HASHED: a KIND_INT entry with key==idx.
     */
    private function emitIssetInt(): void
    {
        $fn = $this->module->func('__mir_array_isset_int', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $packed = $fn->block('packed');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $doidx, $packed);
        $ok = $packed->and_(
            $packed->icmp('sge', $idx, Value::int(Type::i64(), 0)),
            $packed->icmp('slt', $idx, $len),
        );
        $packed->ret($packed->zext($ok, Type::i64()));
        // HASHED index fast path: -2 → linear, -1 → absent, else present.
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $idx, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $head, $classify);
        $classify->brIf($classify->icmp('sge', $classify->load(Type::i64(), $rSlot), Value::int(Type::i64(), 0)), $hit, $z);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $k = $kok->load(Type::i64(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $k, $idx), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret(Value::int(Type::i64(), 1));
        $z->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_isset_str(arr, key) -> i64` — 1 if a KIND_STRING
     * entry matches `key` (strcmp). PACKED has no string keys → 0.
     */
    private function emitIssetStr(): void
    {
        $fn = $this->module->func('__mir_array_isset_str', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $gate = $fn->block('gate');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $preh = $fn->block('preh');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $hpre = $fn->block('hpre');
        $cmp = $fn->block('cmp');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $z = $fn->block('z');
        $fbk = $fn->block('first_byte');
        $canonI = $fn->block('canon_int');
        $cOut = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $fbk);
        $this->canonKeyProbe($fn, $fbk, $key, $haveHash, $cOut, $canonI, $chk);
        $canonI->ret($canonI->call('__mir_array_isset_int', Type::i64(), [$arr, $canonI->load(Type::i64(), $cOut)]));
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $effSlot = $chk->alloca(Type::i64(), 'effh');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('eq', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $z, $gate);
        // A null key never matches; else index fast path (-2 → linear).
        $gate->brIf($gate->icmp('eq', $key, Value::null()), $z, $doidx);
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key, Value::int(Type::i64(), 0), $hash, $haveHash]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $preh, $classify);
        $classify->brIf($classify->icmp('sge', $classify->load(Type::i64(), $rSlot), Value::int(Type::i64(), 0)), $hit, $z);
        $preh->store($this->scanProbeHash($preh, $key, $hash, $haveHash), $effSlot);
        $preh->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $hpre);
        $this->hashPrefilter($hpre, $tk, $effSlot, $cmp, $next);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret(Value::int(Type::i64(), 1));
        $z->ret(Value::int(Type::i64(), 0));
    }

    /**
     * `__mir_array_lookup_int(arr, idx) -> ptr` — the ADDRESS of the stored
     * value word of int key `idx`, or {@see MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL}
     * (a word holding the boxed NULL) when the key is absent. One probe serves
     * `isset` and `??`: the caller loads the word and compares it with
     * {@see MemoryAbi::CELL_NULL}, which answers a miss and a present-NULL alike.
     * An address and not a value word, because every i64 is a valid raw int
     * element — no value sentinel exists. Read-only: never store through it.
     */
    private function emitLookupInt(): void
    {
        $miss = $this->module->globalInt(MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL, Type::i64(), MemoryAbi::CELL_NULL, 'linkonce_odr');
        $fn = $this->module->func('__mir_array_lookup_int', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $packed = $fn->block('packed');
        $pin = $fn->block('pin');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $ihit = $fn->block('ihit');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $doidx, $packed);
        $ok = $packed->and_(
            $packed->icmp('sge', $idx, Value::int(Type::i64(), 0)),
            $packed->icmp('slt', $idx, $len),
        );
        $packed->brIf($ok, $pin, $z);
        $pin->ret($this->packedSlot($pin, $arr, $idx));
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $idx, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $head, $classify);
        $classify->brIf($classify->icmp('sge', $classify->load(Type::i64(), $rSlot), Value::int(Type::i64(), 0)), $ihit, $z);
        $ij = $ihit->load(Type::i64(), $rSlot);
        $ihit->ret($this->entryAddr($ihit, $arr, $ij, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $k = $kok->load(Type::i64(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $k, $idx), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($this->entryAddr($hit, $arr, $hit->load(Type::i64(), $iSlot), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $z->ret($miss);
    }

    /**
     * The read side of php's key normalisation, shared by every string-keyed
     * reader and by unset: a dynamic string key that spells a canonical int
     * ("-?[1-9][0-9]*|0" within int range) addresses the INT key. Wires `from`
     * to `canonInt` (with the value in `outSlot`) when it does, else to `chk`.
     * A literal key was folded at lowering (haveHash != 0) and a key whose first
     * byte is not a digit or '-' bails after one load.
     */
    private function canonKeyProbe(FunctionDef $fn, Block $from, Value $key, Value $haveHash, Value $outSlot, Block $canonInt, Block $chk): void
    {
        $nn = $fn->block('key_nonnull');
        $nn2 = $fn->block('key_probe');
        $canon = $fn->block('canon');
        $from->brIf($from->icmp('eq', $key, Value::null()), $chk, $nn);
        $nn->brIf($nn->icmp('eq', $haveHash, Value::int(Type::i64(), 0)), $nn2, $chk);
        $b1 = $nn2->load(Type::i8(), $key);
        $d1 = $nn2->and_($nn2->icmp('uge', $b1, Value::int(Type::i8(), 48)), $nn2->icmp('ule', $b1, Value::int(Type::i8(), 57)));
        $m1 = $nn2->icmp('eq', $b1, Value::int(Type::i8(), 45));
        $nn2->brIf($nn2->or_($d1, $m1), $canon, $chk);
        $cr = $canon->call('__mir_str_canon_int', Type::i64(), [$key, $outSlot]);
        $canon->brIf($canon->icmp('ne', $cr, Value::int(Type::i64(), 0)), $canonInt, $chk);
    }

    /**
     * `__mir_array_lookup_str(arr, key, hash, haveHash) -> ptr` — the string-key
     * twin of {@see emitLookupInt}: the address of the value word, or the miss
     * word. PACKED has no string keys.
     */
    private function emitLookupStr(): void
    {
        $miss = Value::global(Type::ptr(), MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL);
        $fn = $this->module->func('__mir_array_lookup_str', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $gate = $fn->block('gate');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $ihit = $fn->block('ihit');
        $preh = $fn->block('preh');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $hpre = $fn->block('hpre');
        $cmp = $fn->block('cmp');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $z = $fn->block('z');
        $canonInt = $fn->block('canon_int');
        $fb = $fn->block('first_byte');
        $outSlot = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $fb);
        // php normalises a canonical decimal string key to an INT key, so
        // `$h['5']` finds `[5 => …]` (and a packed `$l['1']` finds `[1 => …]`).
        // A literal key was folded at lowering (haveHash != 0) and a key that
        // cannot start a number (first byte not a digit or '-') bails after one
        // load, so the common string probe pays a byte compare.
        $this->canonKeyProbe($fn, $fb, $key, $haveHash, $outSlot, $canonInt, $chk);
        $cv = $canonInt->load(Type::i64(), $outSlot);
        // A dynamic string key is stored un-normalised by set_str, so a miss on the
        // int side still falls through to the string probe: both spellings are found.
        $ci = $canonInt->call('__mir_array_lookup_int', Type::ptr(), [$arr, $cv]);
        $cihit = $fn->block('canon_hit');
        $canonInt->brIf($canonInt->icmp('ne', $ci, $miss), $cihit, $chk);
        $cihit->ret($ci);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $effSlot = $chk->alloca(Type::i64(), 'effh');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('eq', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $z, $gate);
        $gate->brIf($gate->icmp('eq', $key, Value::null()), $z, $doidx);
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key, Value::int(Type::i64(), 0), $hash, $haveHash]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $preh, $classify);
        $classify->brIf($classify->icmp('sge', $classify->load(Type::i64(), $rSlot), Value::int(Type::i64(), 0)), $ihit, $z);
        $ij = $ihit->load(Type::i64(), $rSlot);
        $ihit->ret($this->entryAddr($ihit, $arr, $ij, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $preh->store($this->scanProbeHash($preh, $key, $hash, $haveHash), $effSlot);
        $preh->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $hpre);
        $this->hashPrefilter($hpre, $tk, $effSlot, $cmp, $next);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($this->entryAddr($hit, $arr, $hit->load(Type::i64(), $iSlot), MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $z->ret($miss);
    }

    /**
     * `__mir_array_pos_int(arr, idx) -> i64` — the POSITION of int key `idx`
     * (what foreach walks: PACKED slot, HASHED entry index), -1 when absent.
     * A live by-ref foreach finds its element again after the body.
     */
    private function emitPosInt(): void
    {
        $fn = $this->module->func('__mir_array_pos_int', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $packed = $fn->block('packed');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $z = $fn->block('z');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $doidx, $packed);
        $ok = $packed->and_(
            $packed->icmp('sge', $idx, Value::int(Type::i64(), 0)),
            $packed->icmp('slt', $idx, $len),
        );
        $pin = $fn->block('pin');
        $packed->brIf($ok, $pin, $z);
        $pin->ret($idx);
        // HASHED index fast path: -2 → linear, -1 → absent, else present.
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT), Value::null(), $idx, Value::int(Type::i64(), 0), Value::int(Type::i64(), 0)]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $head, $classify);
        $classify->ret($classify->load(Type::i64(), $rSlot));
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_INT)), $next, $kok);
        $k = $kok->load(Type::i64(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->icmp('eq', $k, $idx), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($hit->load(Type::i64(), $iSlot));
        $z->ret(Value::int(Type::i64(), -1));
    }

    /**
     * `__mir_array_pos_str(arr, key, hash, haveHash) -> i64` — the position
     * of string key `key`, -1 when absent. PACKED has no string keys.
     */
    private function emitPosStr(): void
    {
        $fn = $this->module->func('__mir_array_pos_str', Type::i64());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $hash = $fn->param(Type::i64(), 'hash');
        $haveHash = $fn->param(Type::i64(), 'haveHash');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $gate = $fn->block('gate');
        $doidx = $fn->block('doidx');
        $classify = $fn->block('classify');
        $preh = $fn->block('preh');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $hpre = $fn->block('hpre');
        $cmp = $fn->block('cmp');
        $next = $fn->block('next');
        $hit = $fn->block('hit');
        $z = $fn->block('z');
        $fbk = $fn->block('first_byte');
        $canonI = $fn->block('canon_int');
        $cOut = $e->alloca(Type::i64(), 'canon_out');
        $e->brIf($e->icmp('eq', $arr, Value::null()), $z, $fbk);
        $this->canonKeyProbe($fn, $fbk, $key, $haveHash, $cOut, $canonI, $chk);
        $canonI->ret($canonI->call('__mir_array_pos_int', Type::i64(), [$arr, $canonI->load(Type::i64(), $cOut)]));
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $rSlot = $chk->alloca(Type::i64(), 'r');
        $effSlot = $chk->alloca(Type::i64(), 'effh');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('eq', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $z, $gate);
        // A null key never matches; else index fast path (-2 → linear).
        $gate->brIf($gate->icmp('eq', $key, Value::null()), $z, $doidx);
        $rf = $doidx->call('__mir_array_index_find', Type::i64(),
            [$arr, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING), $key, Value::int(Type::i64(), 0), $hash, $haveHash]);
        $doidx->store($rf, $rSlot);
        $doidx->brIf($doidx->icmp('eq', $rf, Value::int(Type::i64(), -2)), $preh, $classify);
        $classify->ret($classify->load(Type::i64(), $rSlot));
        $preh->store($this->scanProbeHash($preh, $key, $hash, $haveHash), $effSlot);
        $preh->br($head);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $z, $body);
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_STRING)), $next, $kok);
        $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $hpre);
        $this->hashPrefilter($hpre, $tk, $effSlot, $cmp, $next);
        $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $hit, $next);
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        $hit->ret($hit->load(Type::i64(), $iSlot));
        $z->ret(Value::int(Type::i64(), -1));
    }

    /**
     * `__mir_array_unset_str_at(arr, key) -> ptr` — {@see emitUnsetStr} for a base
     * the caller can write back. A canonical int-string key names an INT key, and
     * on a PACKED buffer that unset has to promote first ({@see emitUnsetAt}), which
     * relocates. A separate SYMBOL for the reason {@see emitUnsetAt} gives.
     */
    private function emitUnsetStrAt(): void
    {
        $fn = $this->module->func('__mir_array_unset_str_at', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $fn->param(Type::ptr(), 'key');
        $e = $fn->block('entry');
        $fb = $fn->block('first_byte');
        $canonInt = $fn->block('canon_int');
        $str = $fn->block('str');
        $done = $fn->block('done');
        $outSlot = $e->alloca(Type::i64(), 'canon_out');
        $nuSlot = $e->alloca(Type::ptr(), 'nu');
        $e->store($arr, $nuSlot);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $fb);
        $this->canonKeyProbe($fn, $fb, $key, Value::int(Type::i64(), 0), $outSlot, $canonInt, $str);
        $canonInt->store($canonInt->call('__mir_array_unset_at', Type::ptr(), [$arr, $canonInt->load(Type::i64(), $outSlot)]), $nuSlot);
        $canonInt->br($str);
        $str->call('__mir_array_unset_str', Type::void(), [$str->load(Type::ptr(), $nuSlot), $key]);
        $str->br($done);
        $done->ret($done->load(Type::ptr(), $nuSlot));
    }

    /**
     * `__mir_array_unset_str(arr, key) -> void` — delete the KIND_STRING
     * entry matching `key`: slide the tail entries down one, decr len.
     * No-op on PACKED / NULL / miss. Key rc not dropped yet (Stage 3).
     */
    private function emitUnsetStr(): void
    {
        $this->emitUnsetScan('__mir_array_unset_str', true);
    }

    /**
     * `__mir_array_unset_int(arr, idx) -> void` — delete the KIND_INT
     * entry with key==idx in a HASHED array. PACKED int unset is
     * deferred (would punch a hole / depack) — no-op, matching the dual
     * backend's vec-unset deferral.
     */
    private function emitUnsetInt(): void
    {
        $this->emitUnsetScan('__mir_array_unset_int', false);
    }

    /**
     * Shared HASHED delete: linear find (strcmp for str, == for int),
     * memmove the tail down one entry, decrement len. `$isStr` selects
     * the key kind / compare. Second param is `ptr key` (str) or
     * `i64 idx` (int).
     */
    private function emitUnsetScan(string $symbol, bool $isStr): void
    {
        $this->module->declare('memmove', Type::ptr(), [Type::ptr(), Type::ptr(), Type::i64()]);
        $fn = $this->module->func($symbol, Type::void());
        $arr = $fn->param(Type::ptr(), 'arr');
        $key = $isStr ? $fn->param(Type::ptr(), 'key') : $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $idxc = $fn->block('idxc');
        $idxr = $fn->block('idxr');
        $idxf = $fn->block('idxf');
        $head = $fn->block('head');
        $body = $fn->block('body');
        $kok = $fn->block('kind_ok');
        $next = $fn->block('next');
        $found = $fn->block('found');
        $done = $fn->block('done');
        if ($isStr) {
            // A canonical int-string key names the INT key ({@see canonKeyProbe}); a
            // string spelling an earlier un-normalised store left is removed below.
            $canonInt = $fn->block('canon_int');
            $fb = $fn->block('first_byte');
            $outSlot = $e->alloca(Type::i64(), 'canon_out');
            $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $fb);
            $this->canonKeyProbe($fn, $fb, $key, Value::int(Type::i64(), 0), $outSlot, $canonInt, $chk);
            $canonInt->call('__mir_array_unset_int', Type::void(), [$arr, $canonInt->load(Type::i64(), $outSlot)]);
            $canonInt->br($chk);
        } else {
            $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $chk);
        }
        // HASHED only (flags != 0); PACKED is a no-op.
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $len = $chk->load(Type::i64(), $arr);
        $iSlot = $chk->alloca(Type::i64(), 'i');
        $chk->store(Value::int(Type::i64(), 0), $iSlot);
        $chk->brIf($chk->icmp('eq', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $done, $idxc);
        // Index fast path: -2 (small map) → linear scan; -1 → miss (no-op);
        // else the entry index lands in iSlot and converges on $found.
        $rfU = $idxc->call('__mir_array_index_find', Type::i64(), [
            $arr,
            Value::int(Type::i64(), $isStr ? MemoryAbi::ARRAY_KIND_STRING : MemoryAbi::ARRAY_KIND_INT),
            $isStr ? $key : Value::null(),
            $isStr ? Value::int(Type::i64(), 0) : $key,
            Value::int(Type::i64(), 0), Value::int(Type::i64(), 0),
        ]);
        $idxc->brIf($idxc->icmp('eq', $rfU, Value::int(Type::i64(), -2)), $head, $idxr);
        $idxr->brIf($idxr->icmp('slt', $rfU, Value::int(Type::i64(), 0)), $done, $idxf);
        $idxf->store($rfU, $iSlot);
        $idxf->br($found);
        $i = $head->load(Type::i64(), $iSlot);
        $head->brIf($head->icmp('sge', $i, $len), $done, $body);
        $wantKind = $isStr ? MemoryAbi::ARRAY_KIND_STRING : MemoryAbi::ARRAY_KIND_INT;
        $kind = $body->load(Type::i64(), $this->entryAddr($body, $arr, $i, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $body->brIf($body->icmp('ne', $kind, Value::int(Type::i64(), $wantKind)), $next, $kok);
        if ($isStr) {
            $cmp = $fn->block('cmp');
            $tk = $kok->load(Type::ptr(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
            $kok->brIf($kok->or_($kok->icmp('eq', $tk, Value::null()), $kok->icmp('eq', $key, Value::null())), $next, $cmp);
            $cmp->brIf($cmp->call('__mir_str_eq', Type::i1(), [$tk, $key]), $found, $next);
        } else {
            $k = $kok->load(Type::i64(), $this->entryAddr($kok, $arr, $i, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
            $kok->brIf($kok->icmp('eq', $k, $key), $found, $next);
        }
        $next->store($next->add($i, Value::int(Type::i64(), 1)), $iSlot);
        $next->br($head);
        // TOMBSTONE deletion (O(1)): remove the key from the bucket index by
        // backshift (no O(nbuckets) sweep — no entry index shifts), mark the
        // entry KIND_DELETED, and bump the tombstone counter in the flags word
        // (bits 8+, preserving the HASHED bit). No memmove, no len change. The
        // holes are removed lazily by {@see emitCompact} on the next full
        // iteration; lookups skip a dead entry via its KIND. This turns an
        // interleaved unset/lookup churn from ~O(n) per op into O(1).
        //
        // The KEY's reference dies HERE, and it must: the free walk SKIPS
        // tombstones on purpose ({@see emitReleaseVariant} — dropping there
        // would double-free an entry a compaction already moved), so an unset
        // that drops nothing leaks one key string per call, forever. The drop
        // mirrors a live path exactly — it balances the retain in {@see
        // emitSetStr} — and the word is cleared afterwards so a later
        // compaction / index rebuild cannot see a pointer that is no longer
        // ours.
        //
        // ⛔ The VALUE is deliberately NOT dropped here, and this is not an
        // oversight: an element READ IS A BORROW in this compiler (`$keep =
        // $m["b"];` takes no reference of its own), so dropping at unset frees
        // a value a live local still points at. It is observable — php prints
        // `__destruct` at SHUTDOWN for `$keep = $m[$k]; unset($m[$k]);` and we
        // printed it at the unset. The value half only becomes sound once an
        // element read co-owns what it hands out; until then this is the
        // remaining tombstone leak (one value per unset), and it is the smaller
        // half — the key was leaked by EVERY unset, the value only by an unset
        // of an rc-managed element.
        $fi = $found->load(Type::i64(), $iSlot);
        $found->call('__mir_array_index_remove', Type::void(), [$arr, $fi]);
        if ($isStr) {
            $kp = $found->load(Type::ptr(), $this->entryAddr($found, $arr, $fi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
            $found->call('__mir_rc_release_s', Type::void(), [$kp]);
            $found->store(Value::null(), $this->entryAddr($found, $arr, $fi, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        }
        $found->store(Value::int(Type::i64(), MemoryAbi::ARRAY_KIND_DELETED),
            $this->entryAddr($found, $arr, $fi, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
        $fl = $found->load(Type::i64(), $this->hdr($found, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $found->store($found->add($fl, Value::int(Type::i64(), 256)),
            $this->hdr($found, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $found->br($done);
        $done->retVoid();
    }

    /**
     * `__mir_array_unset_at(arr, idx) -> ptr` — `unset($a[$i])` including on a
     * PACKED buffer, returning the (possibly relocated) array.
     *
     * A packed buffer has no per-slot key, so it cannot carry a hole, and the
     * void {@see emitUnsetInt} therefore did nothing at all: `unset($list[1])`
     * was a silent no-op. PHP leaves a HOLE and never reindexes, which IS the
     * hashed layout — so promote first, then take the ordinary tombstone
     * delete. Out-of-range indices promote nothing (an unset of an absent key
     * is a no-op in PHP too, and promoting there would cost a copy per miss).
     *
     * A separate SYMBOL from the void unset_int on purpose: the bundled stdlib
     * `.o` is compiled by the PREVIOUS generation's binary, so redefining the
     * existing symbol with a new return type would have one object calling a
     * void function through a ptr-returning declaration.
     */
    private function emitUnsetAt(): void
    {
        $fn = $this->module->func('__mir_array_unset_at', Type::ptr());
        $arr = $fn->param(Type::ptr(), 'arr');
        $idx = $fn->param(Type::i64(), 'idx');
        $e = $fn->block('entry');
        $chk = $fn->block('chk');
        $hashed = $fn->block('hashed');
        $rng = $fn->block('rng');
        $prom = $fn->block('prom');
        $done = $fn->block('done');
        $nuSlot = $e->alloca(Type::ptr(), 'nu');
        $e->store($arr, $nuSlot);
        $e->brIf($e->icmp('eq', $arr, Value::null()), $done, $chk);
        $flags = $chk->load(Type::i64(), $this->hdr($chk, $arr, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $chk->brIf($chk->icmp('ne', $this->hashedBit($chk, $flags), Value::int(Type::i64(), 0)), $hashed, $rng);
        $hashed->call('__mir_array_unset_int', Type::void(), [$arr, $idx]);
        $hashed->br($done);
        // PACKED: only a live index is worth the promote.
        $len = $rng->load(Type::i64(), $arr);
        $inRange = $rng->and_(
            $rng->icmp('sge', $idx, Value::int(Type::i64(), 0)),
            $rng->icmp('slt', $idx, $len),
        );
        $rng->brIf($inRange, $prom, $done);
        // The promote assumes sole ownership (it frees the packed base), so take
        // the copy-on-write first: a shared buffer must not be rewritten under
        // its other holders.
        $own = $prom->call('__mir_array_cow', Type::ptr(), [$arr]);
        $nu = $prom->call('__mir_array_promote', Type::ptr(), [$own]);
        $prom->store($nu, $nuSlot);
        $prom->call('__mir_array_unset_int', Type::void(), [$nu, $idx]);
        $prom->br($done);
        $done->ret($done->load(Type::ptr(), $nuSlot));
    }
}
