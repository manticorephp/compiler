<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Block;
use Compile\Mir\Concat;
use Compile\Mir\CondOwn;
use Compile\Mir\Continue_;
use Compile\Mir\DoWhile_;
use Compile\Mir\Flow\Forward;
use Compile\Mir\Flow\MixedSlots;
use Compile\Mir\Flow\OwnLattice;
use Compile\Mir\For_;
use Compile\Mir\Foreach_;
use Compile\Mir\FunctionDef;
use Compile\Mir\If_;
use Compile\Mir\IncDec;
use Compile\Mir\LoadLocal;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\Ownership;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\StoreLocal;
use Compile\Mir\Switch_;
use Compile\Mir\TryCatch_;
use Compile\Mir\Type;
use Compile\Mir\Unset_;
use Compile\Mir\VecCopyOnAssign;
use Compile\Mir\Walk;

/**
 * Ownership of rc LOCALS per program point — the one decider of when a local
 * holds a count ({@see InsertMemoryOps} keeps only the arena track).
 *
 * A {@see Forward} walk over {@see OwnLattice}: every managed local is Empty,
 * Borrow(k), Scalar, MixDead or Own(k) at each point — k a release class (the
 * flavor plus the slot type a drop releases by) — and a store takes the state
 * {@see Ownership::classifyStored} answers for its value, read against the
 * SLOT's representation. The plan is written down as ops the emitter executes:
 *
 *  - `drop` of the OLD value on a store reached by Own ({@see StoreLocal::$ownOld},
 *    run after the new value is computed), before an `unset`, at every return
 *    ({@see Return_::$ownDrops}, after the value and any finally) and on the
 *    fall-through end; an owned returned local MOVES ({@see Return_::$ownMove});
 *  - `own_retain` where Borrow(k) meets Own(k) at a join, on the borrowed edge;
 *    where no edge has a statement position (a catch entry, a loop exit, a
 *    switch dispatch, an expression arm) the name is FORCED instead: every
 *    borrowed store / binding / param of it takes its +1 on the spot;
 *  - `own_retain` before a self-append of a borrowed string (the append
 *    consumes the old reference) and after an array alias of another local (a
 *    borrow of a buffer its owner may drop first);
 *  - a local handed to a container that takes NO count of it (an element /
 *    property store or array literal {@see Ownership::containerStoreRetains}
 *    refuses) MOVES there: the local holds a borrow of the container's
 *    reference from then on ({@see Ownership::containerMoves});
 *  - an array local handed to an object-producing call whose callee may keep
 *    it with its element refs is released buffer-only
 *    ({@see Ownership::elementSharedArgs}: its class is `vecbuf` / `assocbuf`);
 *  - where two representations meet at a join (a loop re-binding a name at
 *    another element kind), the name is MixDead past it — nothing may read it —
 *    and each owned side is dropped on its edge; a read of it, or an edge with
 *    no place for the drop, is reported through {@see Verify};
 *  - the foreach binding's co-ownership and its drop of the value / key the
 *    slot still holds ({@see Foreach_::$ownCoOwn}, `$ownDropValue`, `$ownDropKey`);
 *  - one `own_local` (`own_local_b` when some source borrows) registration per
 *    name — the release class the emitter's remaining per-name questions
 *    (foreach retain depth, MIXED flag slot, an array base's release type,
 *    element-owning releases) read.
 *
 * PHP locals are function-scoped, so a break / continue / goto edge needs only
 * compensation; the previous value is dropped at the next overwrite or exit.
 * Names reachable through a reference (`&`, `static`, a by-ref capture or
 * foreach) are left to their storage; a MIXED slot ({@see MixedSlots})
 * releases through its representation flag.
 */
final class OwnershipFlow implements Pass
{
    public const NAME = 'ownership-flow';

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [SpillFreshBases::NAME]; }

    private ?Ownership $own = null;
    /** @var array<string, \Compile\Mir\ClassDef> */
    private array $classes = [];
    /** @var array<string, \Compile\Mir\EnumDef> */
    private array $enums = [];
    /** @var array<string, bool> */
    private array $closureFns = [];
    /** @var array<string, string> fn → one '0'/'1' per param: a by-ref `array` param (native: an untyped arg handed there is an array) */
    private array $arrRefMasks = [];
    /** @var string[] */
    private array $errors = [];

    private ?MixedSlots $mixedSlots = null;

    // ── per function ───────────────────────────────────────────────
    private string $fnName = '';
    private ?Node $fnBody = null;
    /** `MANTICORE_OWN_TRACE`, read once per run. */
    private string $traceWant = '';
    /** False for a function {@see \Compile\Debug::$ownFlowOnly} leaves out: it
     *  keeps its registrations and every retain the conventions need, and gets
     *  no drop (a leak, never a free). */
    private bool $releases = true;
    private bool $trace = false;
    /** @var array<string, bool> */
    private array $excluded = [];
    /** @var array<string, bool> names this function's flow could not settle: left unowned, a leak and never a free */
    private array $leaked = [];
    /** The function was lowered again with {@see $leaked} excluded. */
    private bool $retry = false;
    /** @var array<string, Type> */
    private array $mixedHere = [];
    /** @var array<string, bool> */
    private array $mutatedVecs = [];
    /** @var array<string, bool> */
    private array $erasedPropNames = [];
    /** @var array<string, bool> array locals released buffer-only ({@see Ownership::elementSharedArgs}) */
    private array $shared = [];
    /** @var array<string, bool> locals every non-null store of which is an erased-array call
     *  ({@see Ownership::erasedArrayCall}): they own at the `erasedarr` class */
    private array $erasedNames = [];

    /** @var array<string, int> "name#class" → release class id */
    private array $keyId = [];
    /** @var array<int, string> class id → flavor (the InsertMemoryOps vocabulary) */
    private array $keyFlavor = [];
    /** @var array<int, Type> class id → the slot type it releases by */
    private array $keyType = [];
    /** @var array<int, string> class id → the local it belongs to */
    private array $keyOwner = [];
    /** @var array<int, string> class id → its class string */
    private array $keyClass = [];
    /** @var array<string, int> name → first release class seen */
    private array $firstKey = [];
    /** @var array<string, int> name → first OWNED release class seen */
    private array $firstOwnKey = [];
    /** @var array<string, int> name → release class of a co-owning foreach */
    private array $feKeyOf = [];

    /** @var array<int, bool> statement ids that sit in a statement list */
    private array $inList = [];
    /** @var array<int, MemoryOp_[]> */
    private array $insBefore = [];
    /** @var array<int, MemoryOp_[]> */
    private array $insAfter = [];
    /** @var array<int, MemoryOp_[]> Block id → ops appended */
    private array $insEnd = [];
    /** @var array<int, MemoryOp_[]> Block id → ops prepended */
    private array $insStart = [];
    /** @var array<int, MemoryOp_[]> If_ id → ops for its (new) else */
    private array $insElse = [];
    /** @var array<string, bool> dedupe of edge fixes */
    private array $placed = [];
    /** @var array<int, bool> ops this function inserted for compensation */
    private array $inserted = [];

    /** @var array<int, StoreLocal> */
    private array $storeById = [];
    /** @var array<int, Unset_> */
    private array $unsetById = [];
    /** @var array<int, Foreach_> */
    private array $feById = [];
    /** @var array<string, int> managed name → the release class it registers */
    private array $regKey = [];
    /** The function reads locals by runtime name ({@see scan}). */
    private bool $dynNames = false;
    /** @var array<int, bool> array local-to-local alias stores that take a +1 */
    private array $aliasRetain = [];
    /** @var array<int, LoadLocal> container-store LoadLocal id → the node */
    private array $moveLoad = [];
    /** @var array<int, bool> container-store LoadLocal id → it sits in a loop */
    private array $moveLoop = [];
    /** The function jumps by `goto` (a label may be re-reached). */
    private bool $hasGoto = false;
    /** The statement-list member {@see scan} is inside. */
    private ?Node $curStmt = null;
    /** @var array<int, LoadLocal> by-ref argument LoadLocal id → the node */
    private array $refArgLoad = [];

    public function run(Module $module): Module
    {
        $this->classes = $module->classes;
        $this->enums = $module->enums;
        $this->closureFns = [];
        foreach ($module->closureCaptures as $name => $unused) { $this->closureFns[$name] = true; }
        $this->own = new Ownership(\Compile\Mir\OwnershipContext::fromModule($module));
        $this->errors = [];
        $refMasks = [];
        $refVariadic = [];
        $this->arrRefMasks = [];
        // One '0'/'1' per param, a STRING: a map of nested bool arrays handed to
        // the constructor below is typed `vec[vec[…]]` by the previous compiler
        // generation, which then read every mask as all-by-ref — and the
        // compiler it built released borrowed captures at exit.
        foreach ($module->functions as $fn) {
            $mask = '';
            $tail = false;
            foreach ($fn->params as $p) {
                $mask .= $p->byRef ? '1' : '0';
                $tail = $p->variadic && $p->byRef;
            }
            $refMasks[$fn->name] = $mask;
            $refVariadic[$fn->name] = $tail;
            $am = '';
            foreach ($fn->params as $p) {
                $am .= $p->byRef && $p->arrayHinted ? '1' : '0';
            }
            $this->arrRefMasks[$fn->name] = $am;
        }
        $this->mixedSlots = new MixedSlots($this->own, $this->enums, $this->classes, $refMasks,
            $refVariadic, $module->closureCaptures);
        $want = \getenv('MANTICORE_OWN_TRACE');
        $this->traceWant = $want === false ? '' : $want;
        foreach ($module->functions as $fn) {
            $this->leaked = [];
            $this->retry = false;
            $this->lowerFunction($fn);
            if ($this->retry) {
                $this->retry = false;
                $this->lowerFunction($fn);
            }
            $this->markBoxBack($fn);
        }
        foreach ($this->errors as $e) { $module->ownFlowErrors[] = $e; }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    /** {@see \Compile\Debug::$ownFlowOnly} */
    private static function bisectAdmits(string $fn): bool
    {
        $spec = \Compile\Debug::$ownFlowOnly;
        if ($spec === '') { return true; }
        $neg = \str_starts_with($spec, '!');
        if ($neg) { $spec = \substr($spec, 1); }
        $hit = false;
        foreach (\explode(',', $spec) as $part) {
            if ($part !== '' && \str_contains($fn, $part)) { $hit = true; }
        }
        return $neg ? !$hit : $hit;
    }

    private function lowerFunction(FunctionDef $fn): void
    {
        $this->fnName = $fn->name;
        $this->own->fnName = $fn->name;
        $this->fnBody = $fn->body;
        $this->releases = self::bisectAdmits($fn->name);
        $this->trace = $this->traceWant !== '' && \str_contains($fn->name, $this->traceWant);
        $this->excluded = $this->leaked;
        $this->mixedHere = $this->mixedSlots->verdict($fn);
        $this->shared = [];
        $this->mutatedVecs = VecCopyOnAssign::mutatedLocals($fn->body);
        $this->erasedPropNames = [];
        $this->keyId = [];
        $this->keyFlavor = [];
        $this->keyType = [];
        $this->keyOwner = [];
        $this->keyClass = [];
        $this->firstKey = [];
        $this->firstOwnKey = [];
        $this->feKeyOf = [];
        $this->storeById = [];
        $this->unsetById = [];
        $this->feById = [];
        $this->regKey = [];
        $this->aliasRetain = [];
        $this->moveLoad = [];
        $this->dynNames = false;
        $this->inserted = [];
        $this->insName = [];
        $this->insKey = [];
        $this->insDrop = [];
        $this->skipLoad = [];
        $this->madeElse = [];

        foreach ($fn->params as $p) {
            if ($p->byRef) { $this->excluded[$p->name] = true; }
        }
        // One walk for the per-node facts that need nothing but the node:
        // element-shared args, reference-reachable names, erased-array stores,
        // statement-list membership.
        $this->inList = [];
        $this->erasedParams = [];
        $this->erasedCand = [];
        $this->erasedVeto = [];
        $this->erasedConcrete = [];
        $this->erasedAliasOf = [];
        foreach ($fn->params as $p) {
            $this->erasedVeto[$p->name] = true;
            if (!$p->byRef && !$p->variadic && $p->arrayHinted && $p->type->kind === Type::KIND_UNKNOWN) {
                $this->erasedParams[$p->name] = true;
            }
        }
        $this->prescan($fn->body);
        $this->erasedNames = $this->erasedArrayLocals();

        $lat = new OwnLattice();
        $this->curStmt = null;
        $this->refArgLoad = [];
        $this->scan($fn->body, $lat);
        $this->keyRefArgs($lat);
        $this->refineFromLoads($fn->body);
        $this->decideMoves($fn->body, $lat);

        // Param entry: a by-value param arrives BORROWED; a prologue-copied
        // array is the frame's own; a `mixed` param written through as an
        // array must take its own share before the first write, or the
        // copy-on-write behind it sees the caller's rc 1 and writes through.
        $isClosure = isset($this->closureFns[$fn->name]);
        $mutatedAny = VecCopyOnAssign::mutatedLocalsAnyType($fn->body);
        /** @var array<string, int> $entry */
        $entry = [];
        /** @var array<string, int> $entryRetain name → class */
        $entryRetain = [];
        /** @var array<string, int> $genParams name → class */
        $genParams = [];
        $fn->ownGenParams = [];
        $fn->ownEntryCopied = [];
        foreach ($fn->params as $p) {
            if ($p->byRef || isset($this->excluded[$p->name])) { continue; }
            $ks = $this->keyString($p->type);
            // A bare `array` param the prologue copies (a closure's, whose uniform
            // ABI erases it) holds the frame's own copy: owned under the erased
            // class, or every `unset($a[$k]); return $a;` caster leaked the copy.
            if ($ks === '' && $isClosure && isset($this->erasedParams[$p->name]) && !$fn->isGenerator
                && VecCopyOnAssign::paramCopiedOnEntry($fn, $p, $isClosure)) {
                $k = $this->intern($p->name, Ownership::ERASED_ARR, $p->type);
                $entry[$p->name] = $k;
                $fn->ownEntryCopied[$p->name] = true;
                $this->noteOwnKey($p->name, $k);
                continue;
            }
            // A generator's frame outlives its creator, and a fresh literal the
            // caller drops right after the call would be gone by the first resume.
            if ($ks === '' && $fn->isGenerator && isset($this->erasedParams[$p->name]) && !isset($this->mixedHere[$p->name])) {
                $k = $this->intern($p->name, Ownership::ERASED_ARR, $p->type);
                $entry[$p->name] = $k;
                $this->noteOwnKey($p->name, $k);
                $genParams[$p->name] = $k;
                continue;
            }
            if ($ks === '' && $p->type->kind === Type::KIND_UNKNOWN && !$p->arrayHinted && !$p->variadic && !$fn->isGenerator
                && \Manticore\CompileArgs::$backend === 'native' && $this->wholeToArrRef($fn->body, $p->name)) {
                // natively an untyped name handed whole to a by-ref `array` param is that array (the callee's box class);
                // the callee's write releases what the slot held, so the borrowed value takes the frame's own count
                // first (the by-ref-argument retain below), and the frame releases what it ends with
                $k = $this->intern($p->name, Ownership::ERASED_ARR, $p->type);
                $entry[$p->name] = OwnLattice::borrow($k);
                continue;
            }
            if ($ks === '' && $p->type->kind === Type::KIND_UNKNOWN && $fn->isGenerator && !$p->variadic && \Manticore\CompileArgs::$backend === 'native'
                && isset($mutatedAny[$p->name]) && !isset($this->mixedHere[$p->name])) {
                // a generator's untyped capture it element-writes (`unset($body[$i])` of a `use ($body)`): the frame's own
                // count (the creator takes it, the body gives it back), as a typed param's
                $k = $this->intern($p->name, Ownership::ERASED_ARR, $p->type);
                $entry[$p->name] = $k;
                $this->noteOwnKey($p->name, $k);
                $genParams[$p->name] = $k;
                continue;
            }
            if ($ks === '') { continue; }
            $k = $this->intern($p->name, $ks, $p->type);
            // A generator's frame outlives the call that made it, so it owns
            // its params: the creator takes the +1 and the body gives it back.
            if ($fn->isGenerator && !isset($this->mixedHere[$p->name])) {
                $entry[$p->name] = $k;
                $this->noteOwnKey($p->name, $k);
                $genParams[$p->name] = $k;
                continue;
            }
            if ($p->type->kind !== Type::KIND_CELL && VecCopyOnAssign::paramCopiedOnEntry($fn, $p, $isClosure)) {
                $entry[$p->name] = $k;
                $fn->ownEntryCopied[$p->name] = true;
                $this->noteOwnKey($p->name, $k);
                continue;
            }
            // A string param written by offset (`$s[0] = 'x'`) owns a +1 too: the
            // write separates a shared buffer, and a borrowed one (rc 1 in the
            // caller) was written in place — the caller's string changed (#805).
            if (!$p->variadic && ($p->type->kind === Type::KIND_CELL || $p->type->kind === Type::KIND_STRING)
                && isset($mutatedAny[$p->name])) {
                $entry[$p->name] = $k;
                $entryRetain[$p->name] = $k;
                continue;
            }
            $entry[$p->name] = OwnLattice::borrow($k);
        }
        foreach ($this->firstKey as $name => $k0) {
            $k = $k0;
            if (isset($this->feKeyOf[$name])) {
                $k = $this->feKeyOf[$name];
            } elseif (isset($this->firstOwnKey[$name])) {
                $k = $this->firstOwnKey[$name];
            }
            $this->regKey[$name] = $k;
        }
        if (\count($this->regKey) === 0) { return; }
        // A bare `array` param names no release class of its own type, yet it
        // arrives holding the CALLER's raw array. Absent from the entry it read
        // as EMPTY, the identity of the join, so a store that owns on one path
        // (`if (…) { $magic = []; }`) made the name Own past the join and the
        // exit drop released the caller's array on the path that never stored.
        // It is a Borrow of the array class its own stores give the slot.
        // A closure's CAPTURE is the same: an untyped param holding the env's
        // word, and a by-ref-suspect call on it (an unresolved receiver,
        // {@see MixedSlots::byRefArgs}) made it Own from an EMPTY start — the
        // body then dropped the env's array on every call.
        foreach ($fn->params as $p) {
            if (isset($entry[$p->name]) || $p->byRef || $p->variadic) { continue; }
            if (!isset($this->erasedParams[$p->name]) && $p->type->kind !== Type::KIND_UNKNOWN) { continue; }
            if (isset($this->excluded[$p->name]) || isset($this->mixedHere[$p->name])) { continue; }
            $rk = $this->regKey[$p->name] ?? 0;
            if ($rk === 0) { continue; }
            $cls = $this->keyClass[$rk];
            // An untyped param the body binds to ONE class (a capture's reads)
            // arrives holding that class; a bare `array` param an array — also when a merge box-back
            // re-tags it a cell (`extract($c)` over a param named `c`): the else edge boxes the CALLER's
            // array without a count, and an Empty start made the join Own, so the exit dropped it.
            if (isset($this->erasedParams[$p->name])
                ? (!\str_starts_with($cls, 'arr') && $cls !== Ownership::ERASED_ARR && $cls !== 'cell')
                : !$this->singleClass($p->name, $rk)) { continue; }
            $entry[$p->name] = OwnLattice::borrow($rk);
        }
        // The emitter retains a co-owning binding at the NAME's registered
        // class; a loop whose element class is another one binds a borrow.
        // An ITERATOR step hands the loop a +1 whatever the name's class is
        // (a generator's `current`, a `current()` call), and the emitter
        // retains / drops it at the LOOP's class ({@see Foreach_::$ownBind}):
        // bound as a borrow, a name two such loops share at two classes kept
        // one reference per iteration of the second.
        foreach ($lat->feValName as $id => $name) {
            $st = $lat->feValState[$id];
            if ($st > 0 && ($this->regKey[$name] ?? 0) !== $st) {
                if (isset($this->feById[$id]) && $this->feById[$id]->array->type->kind === Type::KIND_OBJ) { continue; }
                $lat->feValState[$id] = OwnLattice::borrow($st);
            }
        }
        foreach ($lat->feKeyName as $id => $name) {
            $st = $lat->feKeyState[$id];
            if ($st > 0 && ($this->regKey[$name] ?? 0) !== $st) {
                $lat->feKeyState[$id] = OwnLattice::borrow($st);
            }
        }

        $body = $fn->body;

        /** @var array<string, bool> $force */
        $force = [];
        $final = null;
        /** @var array<string, string> $stuck name → the edge no mismatch drop fits */
        $stuck = [];
        /** @var array<string, int> $deadRead read past a mismatch — seen before the drops */
        $deadRead = [];
        /** @var array<string, string> $mismatch */
        $mismatch = [];
        /** @var array<string, bool> $unsettled names the last round's compensation still left unsettled */
        $unsettled = [];
        for ($round = 0; $round < 256; $round++) {
            $this->resetPlan();
            $stuck = [];
            $l1 = $this->runFlow($body, $lat, $entry, $force);
            if ($l1 === null) { return; }
            $deadRead = $l1->deadRead;
            $mismatch = $l1->mismatch;
            $newForce = false;
            $n = \count($l1->fixKind);
            for ($i = 0; $i < $n; $i++) {
                $name = $l1->fixName[$i];
                $op = $l1->fixOp[$i];
                if ($this->trace) {
                    \error_log('OWNFLOW ' . $this->fnName . ': FIX ' . $op . ' ' . $name . ' on ' . $l1->fixKind[$i]
                        . ' at line ' . (string)$l1->fixAt[$i]->line . ' pred line ' . (string)$l1->fixPred[$i]->line . ' class ' . OwnLattice::show($l1->fixKey[$i]));
                }
                if ($op === 'own_retain' && isset($force[$name])) { continue; }
                if ($this->placeFix($op, $l1->fixKind[$i], $l1->fixAt[$i], $l1->fixPred[$i],
                        $l1->fixNoPred[$i], $name, $l1->fixKey[$i])) {
                    continue;
                }
                if ($op === 'own_retain') {
                    $force[$name] = true;
                    $newForce = true;
                } else {
                    $stuck[$name] = $l1->fixKind[$i] . ' (line ' . (string)$l1->fixAt[$i]->line . ')';
                }
            }
            // A borrowed by-ref argument takes its reference before its statement.
            foreach ($l1->refArgIn as $lid => $x) {
                if (!OwnLattice::isBorrow($x)) { continue; }
                $name = $l1->refArgName[$lid];
                if (isset($force[$name])) { continue; }
                $n = $n + 1;
                $at = $l1->refArgAt[$lid];
                if ($this->placeFix('own_retain', 'refarg', $at, $at, false, $name, OwnLattice::borrowKey($x))) {
                    continue;
                }
                $force[$name] = true;
                $newForce = true;
            }
            if ($newForce) {
                // The ops this round planned were never applied: forget them.
                $this->inserted = [];
                continue;
            }
            if (\count($l1->conflicts) === 0 && $n === 0) {
                $final = $l1;
                break;
            }
            $this->applyInsertions($body);
            $l2 = $this->runFlow($body, $lat, $entry, $force);
            if ($l2 === null) { return; }
            $bad = false;
            $unsettled = [];
            foreach ($l2->conflicts as $name => $unused) {
                $force[$name] = true;
                $unsettled[$name] = true;
                $bad = true;
            }
            foreach ($l2->doubleRetain as $name => $unused) {
                $force[$name] = true;
                $unsettled[$name] = true;
                $bad = true;
            }
            foreach ($l2->refArgIn as $lid => $x) {
                if (!OwnLattice::isBorrow($x)) { continue; }
                $force[$l2->refArgName[$lid]] = true;
                $unsettled[$l2->refArgName[$lid]] = true;
                $bad = true;
            }
            if (!$bad) {
                $final = $l2;
                break;
            }
            $this->removeInserted($body);
            $this->inserted = [];
        }
        if ($final === null) {
            // The same edge drops come back every round (a drop placed on an edge
            // that one path reaches with the name still unset): no placement
            // settles it. Leave those names unowned, as for a stuck join below —
            // the value leaks, nothing is freed twice.
            if (\count($unsettled) > 0 && \count($this->leaked) === 0) {
                foreach ($unsettled as $name => $unused) { $this->leaked[$name] = true; }
                if ($this->trace) { \error_log('OWNFLOW ' . $fn->name . ': LEAK (no convergence) ' . \implode(',', \array_keys($this->leaked))); }
                if (\Compile\Stats::$on) { \Compile\Stats::bump('own.flow.leaked', \count($this->leaked)); }
                $this->removeInserted($body);
                $this->inserted = [];
                $this->retry = true;
                return;
            }
            $this->errors[] = 'ownflow: ' . $fn->name . ': compensation did not converge';
            return;
        }
        // A join of an owned array with a word of unknown ownership (an untyped
        // callee's result) has no drop that is right on both edges. Leave the name
        // unowned: the value leaks, nothing is ever freed twice.
        // A symbol-table reader (`compact` by a runtime name, `extract`,
        // `get_defined_vars`) can read any local, so a mismatch is a read past it.
        $dynMismatch = $this->dynNames ? $mismatch : [];
        if ((\count($stuck) > 0 || \count($deadRead) > 0 || \count($dynMismatch) > 0) && \count($this->leaked) === 0) {
            foreach ($stuck as $name => $unused) { $this->leaked[$name] = true; }
            foreach ($deadRead as $name => $unused) { $this->leaked[$name] = true; }
            foreach ($dynMismatch as $name => $unused) { $this->leaked[$name] = true; }
            if ($this->trace) { \error_log('OWNFLOW ' . $fn->name . ': LEAK ' . \implode(',', \array_keys($this->leaked))); }
            if (\Compile\Stats::$on) { \Compile\Stats::bump('own.flow.leaked', \count($this->leaked)); }
            $this->removeInserted($body);
            $this->inserted = [];
            $this->retry = true;
            return;
        }
        foreach ($stuck as $name => $kind) {
            $what = $mismatch[$name] ?? '?';
            $this->errors[] = 'ownflow: flavor mismatch at a join in ' . $fn->name . ': $' . $name
                . ' (' . $what . ' — ' . $this->describe($what) . '), and its ' . $kind
                . ' edge has no place for the drop';
        }
        foreach ($deadRead as $name => $line) {
            $what = $mismatch[$name] ?? '?';
            $this->errors[] = 'ownflow: $' . $name . ' read at line ' . (string)$line . ' in ' . $fn->name
                . ' past a representation mismatch (' . $this->describe($what) . '): the name is live there';
        }
        // A symbol-table reader (`compact` by a runtime name, `extract`,
        // `get_defined_vars`) can read any local: no name is provably dead.
        if ($this->dynNames) {
            foreach ($mismatch as $name => $what) {
                if (isset($deadRead[$name])) { continue; }
                $this->errors[] = 'ownflow: $' . $name . ' in ' . $fn->name . ' meets a representation mismatch ('
                    . $this->describe($what) . ') in a function that reads locals by runtime name';
            }
        }
        if (\Compile\Stats::$on) { \Compile\Stats::bump('own.flow.mismatch', \count($mismatch)); }
        foreach ($mismatch as $name => $what) {
            $this->say(0, $name, OwnLattice::MIXDEAD, 'mismatch ' . $this->describe($what));
        }
        $this->resetPlan();
        if (!$this->releases) {
            // Bisect: keep every retain (a self-append or a copy-on-write
            // downstream relies on the +1), lose every drop.
            $keep = [];
            foreach ($this->inserted as $id => $unused) {
                if (!$this->insDrop[$id]) { $keep[$id] = true; }
            }
            foreach ($keep as $id => $unused) { unset($this->inserted[$id]); }
            $this->removeInserted($body);
            $this->inserted = $keep;
        }
        if ($this->releases) {
            $this->unwindOps = [];
            $this->recordOwnLive($final);
            foreach ($genParams as $name => $k) { $fn->ownGenParams[$name] = $this->dropOp($name, $k); }
            if ($fn->name !== '__main') { $this->recordLeafDrops($final, $fn); }
            $this->unwindOps = [];
        }
        $this->finish($fn, $final, $force, $entry, $entryRetain);
    }

    /**
     * Every call reached gets the locals Own just before it runs, by flavor
     * ({@see \Compile\Mir\Call::$ownLive}) — what an unwind through it drops.
     */
    private function recordOwnLive(OwnLattice $l): void
    {
        foreach ($l->callAt as $id => $call) {
            $own = $l->callOwn[$id];
            if ($own === []) { continue; }
            $live = $this->unwindDrops($own, '');
            $ck = $call->kind;
            if ($ck === Node::KIND_CALL) {
                self::asCall($call)->ownLive = $live;
            } elseif ($ck === Node::KIND_METHOD_CALL) {
                self::asMethodCall($call)->ownLive = $live;
            } elseif ($ck === Node::KIND_STATIC_CALL) {
                self::asStaticCall($call)->ownLive = $live;
            } elseif ($ck === Node::KIND_NEW_OBJ) {
                self::asNewObj($call)->ownLive = $live;
            } elseif ($ck === Node::KIND_YIELD) {
                self::asYield($call)->ownLive = $live;
            } else {
                self::asInvoke($call)->ownLive = $live;
            }
        }
        foreach ($this->feById as $id => $fe) {
            $fe->ownLive = isset($l->feOwn[$id]) && $fe->array->type->kind === Type::KIND_OBJ
                ? $this->unwindDrops($l->feOwn[$id], '') : [];
        }
        foreach ($l->catchAt as $id => $tc) {
            self::asTry($tc)->ownCatch = $this->unwindDrops($l->catchOwn[$id], '');
        }
        foreach ($l->finAt as $id => $tc) {
            self::asTry($tc)->ownFinally = $this->unwindDrops($l->finOwn[$id], '');
        }
    }

    /**
     * The `drop` of every Own name of `$own` but `$moved` — what an unwind
     * leaving the frame at that point releases, in the state's order.
     *
     * @param array<string, int> $own
     * @return array<string, MemoryOp_>
     */
    private function unwindDrops(array $own, string $moved): array
    {
        /** @var array<string, MemoryOp_> $live */
        $live = [];
        foreach ($own as $name => $k) {
            if ($k <= 0 || $name === $moved) { continue; }
            $live[$name] = $this->unwindOp($name, $k);
        }
        return $live;
    }

    private static function asTry(Node $n): TryCatch_ { return $n; }

    /** @var array<string, MemoryOp_> one unwind `drop` per name and class, per function */
    private array $unwindOps = [];

    /** The unwind `drop` of `$name` at class `$k`, shared by every site that drops it. */
    private function unwindOp(string $name, int $k): MemoryOp_
    {
        $key = $name . '#' . (string)$k;
        if (!isset($this->unwindOps[$key])) { $this->unwindOps[$key] = $this->dropOp($name, $k); }
        return $this->unwindOps[$key];
    }

    /** @var array<string, bool> {@see namesIn} scratch */
    private array $leafNames = [];

    /**
     * Per leaf statement, the Own names at its entry that no node of it names:
     * nothing inside can change what their slots hold, so a raise anywhere in
     * it may drop them ({@see FunctionDef::$ownStmtNodes}). Equal sets share
     * one run of drops.
     */
    private function recordLeafDrops(OwnLattice $l, FunctionDef $fn): void
    {
        $fn->ownStmtNodes = [];
        $fn->ownStmtStart = [];
        $fn->ownStmtEnd = [];
        $fn->ownStmtDrops = [];
        /** @var array<string, int> $keyStart */
        $keyStart = [];
        /** @var array<string, int> $keyEnd */
        $keyEnd = [];
        foreach ($l->leafAt as $id => $st) {
            $own = $l->leafOwn[$id];
            if ($own === []) { continue; }
            $this->leafNames = [];
            $this->namesIn($l, $st);
            $key = '';
            foreach ($own as $name => $k) {
                if (isset($this->leafNames[$name])) { continue; }
                $key .= $name . '=' . (string)$k . ';';
            }
            if ($key === '') { continue; }
            if (!isset($keyStart[$key])) {
                $keyStart[$key] = \count($fn->ownStmtDrops);
                foreach ($own as $name => $k) {
                    if (isset($this->leafNames[$name])) { continue; }
                    $fn->ownStmtDrops[] = $this->unwindOp($name, $k);
                }
                $keyEnd[$key] = \count($fn->ownStmtDrops);
            }
            $fn->ownStmtNodes[] = $st;
            $fn->ownStmtStart[] = $keyStart[$key];
            $fn->ownStmtEnd[] = $keyEnd[$key];
        }
        $this->leafNames = [];
    }

    /** Every local the flow sees `$n`'s subtree read, write, move, unset or compensate. */
    private function namesIn(OwnLattice $l, Node $n): void
    {
        $id = \spl_object_id($n);
        if (isset($l->loadName[$id])) { $this->leafNames[$l->loadName[$id]] = true; }
        if (isset($l->storeName[$id])) { $this->leafNames[$l->storeName[$id]] = true; }
        if (isset($l->moveName[$id])) { $this->leafNames[$l->moveName[$id]] = true; }
        if (isset($l->shareName[$id])) { $this->leafNames[$l->shareName[$id]] = true; }
        if (isset($l->refArgName[$id])) { $this->leafNames[$l->refArgName[$id]] = true; }
        if (isset($l->opName[$id])) { $this->leafNames[$l->opName[$id]] = true; }
        if (isset($l->unsetNames[$id])) {
            foreach ($l->unsetNames[$id] as $un) { $this->leafNames[$un] = true; }
        }
        foreach (Walk::children($n) as $c) { $this->namesIn($l, $c); }
    }
    private function describe(string $what): string
    {
        $out = [];
        foreach (\explode(' vs ', $what) as $part) {
            if (\str_starts_with($part, 'Own:')) {
                $k = (int)\substr($part, 4);
                $out[] = $this->keyClass[$k] ?? '?';
            } else {
                $out[] = \strtolower($part);
            }
        }
        return \implode(' vs ', $out);
    }

    /**
     * @param array<string, int> $entry
     * @param array<string, bool> $force
     */
    private function runFlow(Block $body, OwnLattice $proto, array $entry, array $force): ?OwnLattice
    {
        $l = $this->cloneLattice($proto);
        $l->force = $force;
        foreach ($entry as $n => $s) {
            $l->entryState[$n] = (OwnLattice::isBorrow($s) && isset($force[$n]))
                ? OwnLattice::borrowKey($s) : $s;
        }
        foreach ($this->inserted as $id => $unused) {
            $l->opName[$id] = $this->insName[$id];
            $l->opKey[$id] = $this->insKey[$id];
            $l->opDrop[$id] = $this->insDrop[$id];
        }
        $fw = new Forward($l);
        try {
            $fw->run($body);
        } catch (\LogicException $e) {
            $this->errors[] = 'ownflow: ' . $this->fnName . ': ' . $e->getMessage();
            return null;
        }
        return $l;
    }

    /** A fresh lattice carrying the precomputed per-node effects of `$p`. */
    private function cloneLattice(OwnLattice $p): OwnLattice
    {
        $l = new OwnLattice();
        $l->storeName = $p->storeName;
        $l->storeState = $p->storeState;
        $l->storeKey = $p->storeKey;
        $l->storeMode = $p->storeMode;
        $l->unsetNames = $p->unsetNames;
        $l->feValName = $p->feValName;
        $l->feItName = $p->feItName;
        $l->feItKey = $p->feItKey;
        $l->feValState = $p->feValState;
        $l->feValKey = $p->feValKey;
        $l->feKeyName = $p->feKeyName;
        $l->feKeyState = $p->feKeyState;
        $l->feKeyKey = $p->feKeyKey;
        $l->loadName = $p->loadName;
        $l->moveName = $p->moveName;
        $l->shareName = $p->shareName;
        $l->refArgName = $p->refArgName;
        $l->refArgAt = $p->refArgAt;
        $l->refArgKey = $p->refArgKey;
        foreach ($this->keyClass as $k => $cls) {
            if ($cls === 'cell' || $cls === 'mix') { $l->cellish[$k] = true; }
        }
        return $l;
    }

    // ── release classes ────────────────────────────────────────────

    /** The release class of a slot of this type, or '' when it is not rc. */
    private function keyString(Type $t): string
    {
        if ($t->kind === Type::KIND_UNKNOWN) { return ''; }
        $c = $this->own->flavorOf($t);
        if ($c <= 0) { return ''; }
        if ($t->kind === Type::KIND_ARRAY) {
            $el = $t->element;
            if ($el === null || $el->kind !== Type::KIND_ARRAY) { return 'arr'; }
            $name = 'arr';
            $cur = $el;
            while ($cur !== null && $cur->kind === Type::KIND_ARRAY) {
                $name = $name . ':arr';
                $cur = $cur->element;
            }
            // A scalar or cell innermost element is released by the erased repr walk too
            // (`[[]]` beside `[[1]]` is ONE slot); the slot type keeps the general side.
            return $name . ':' . ($cur === null ? '?' : (Ownership::isNonRcScalarKind($cur->kind) || $cur->kind === Type::KIND_CELL ? Type::KIND_UNKNOWN : $cur->kind));
        }
        // A Generator frame is an object word like any other: the rc helpers
        // self-route on the header (`__mir_rc_retain` / `__mir_rc_release` take
        // the string path off the object magic), so `$it = new X(); if (…) $it
        // = gen();` is ONE class, not a string beside an object.
        if ($c === Ownership::GEN) { return 'obj'; }
        return Ownership::flavorName($c);
    }

    private function flavorFor(string $name, string $ks, Type $t): string
    {
        if ($ks === Ownership::ERASED_ARR && isset($this->shared[$name])) { return Ownership::ERASED_BUF; }
        if (\str_starts_with($ks, 'arr')) {
            if (isset($this->shared[$name])) { return $t->isAssoc() ? 'assocbuf' : 'vecbuf'; }
            return $t->isAssoc() ? 'assoc' : 'vec';
        }
        return $ks;
    }

    /**
     * The locals that own an erased-array call result ({@see Ownership::erasedArrayCall}).
     * Every ERASED store to the name is such a call, `null`, or an alias of
     * another erased array — a by-value bare-`array` param or another such
     * local, which then takes its own +1 ({@see erasedAliasSource}). A concrete
     * array store joins the same release class; any other typed store (a
     * string, a cell box-back) keeps its own. Nothing else binds the name (a
     * param, a foreach, a catch), and an erased word of unknown origin vetoes
     * it: that is never dropped.
     *
     * @return array<string, bool>
     */
    private function erasedArrayLocals(): array
    {
        $cand = $this->erasedCand;
        $veto = $this->erasedVeto;
        $aliasOf = $this->erasedAliasOf;
        // An alias of an erased array beside a concrete array store joins the
        // one release class: left out, the alias is a scalar word and the
        // concrete side an owned array, which no join can reconcile.
        foreach ($aliasOf as $name => $unused) {
            if (isset($this->erasedConcrete[$name])) { $cand[$name] = true; }
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($aliasOf as $name => $srcs) {
                if (isset($veto[$name])) { continue; }
                foreach ($srcs as $src) {
                    if (isset($this->erasedParams[$src])) { continue; }
                    if (isset($cand[$src]) && !isset($veto[$src]) && !isset($this->excluded[$src])) { continue; }
                    $veto[$name] = true;
                    $changed = true;
                    break;
                }
            }
        }
        $out = [];
        foreach ($cand as $name => $unused) {
            if (!isset($veto[$name]) && !isset($this->excluded[$name])) { $out[$name] = true; }
        }
        return $out;
    }

    /** @var array<string, bool> by-value bare-`array` params of the function */
    private array $erasedParams = [];
    /** @var array<string, bool> {@see scanErased}: names an erased-array call stores */
    private array $erasedCand = [];
    /** @var array<string, bool> {@see scanErased}: names an erased word of unknown origin binds */
    private array $erasedVeto = [];
    /** @var array<string, string[]> {@see scanErased}: name → the locals it aliases */
    private array $erasedAliasOf = [];
    /** @var array<string, bool> {@see scanErased}: names a concrete array is stored to */
    private array $erasedConcrete = [];

    /** The erased array local `$v` aliases for an erased-array local, or '' when
     *  `$v` is no such alias. */
    private function erasedAliasSource(Node $v, string $name): string
    {
        if ($v->kind !== Node::KIND_LOAD_LOCAL || $v->type->kind !== Type::KIND_UNKNOWN) { return ''; }
        $src = self::asLoadLocal($v)->name;
        if ($src === $name) { return ''; }
        return (isset($this->erasedParams[$src]) || isset($this->erasedNames[$src])) ? $src : '';
    }

    private function scanErased(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STORE_LOCAL) {
            $sl = self::asStoreLocal($n);
            $v = $sl->value;
            if (InsertMemoryOps::slotStoredType($sl)->isArray()) { $this->erasedConcrete[$sl->name] = true; }
            if ($this->own->erasedArrayCall($v)) {
                $this->erasedCand[$sl->name] = true;
            } elseif ($v->kind === Node::KIND_LOAD_LOCAL && $v->type->kind === Type::KIND_UNKNOWN
                && self::asLoadLocal($v)->name !== $sl->name) {
                $this->erasedAliasOf[$sl->name][] = self::asLoadLocal($v)->name;
            } elseif (InsertMemoryOps::slotStoredType($sl)->kind === Type::KIND_UNKNOWN
                && $v->kind !== Node::KIND_NULL_CONST && $v->type->kind !== Type::KIND_NULL) {
                // An erased word of unknown origin: never owned.
                $this->erasedVeto[$sl->name] = true;
            }
        } elseif ($k === Node::KIND_FOREACH) {
            $fe = self::asForeach($n);
            $this->erasedVeto[$fe->valueVar] = true;
            if ($fe->keyVar !== null) { $this->erasedVeto[$fe->keyVar] = true; }
        } elseif ($k === Node::KIND_TRY_CATCH) {
            foreach (self::asTryCatch($n)->catches as $c) {
                if ($c->var !== null) { $this->erasedVeto[$c->var] = true; }
            }
        }
    }

    /**
     * A local a container store takes WITHOUT a count ({@see Ownership::containerMoves})
     * MOVES there only when nothing reads the name afterwards: no other read of
     * it at all, not in a loop (the store is re-reached), no `goto`, no
     * symbol-table reader. Otherwise the container takes its own +1 — an
     * `own_share` taken on the very read the store consumes
     * ({@see LoadLocal::$ownShare}), valid in a loop header and under a rebind
     * alike — and the local stays Own: php's `$a[] = $x; unset($a); echo $x->p;`
     * must still read a live object.
     */
    private function decideMoves(Block $body, OwnLattice $lat): void
    {
        $this->moveLoop = [];
        $this->hasGoto = false;
        if (\count($lat->moveName) === 0) { return; }
        $this->locateMoves($body, 0, $lat);
        /** @var array<string, int> $reads */
        $reads = [];
        foreach ($lat->loadName as $nm) { $reads[$nm] = ($reads[$nm] ?? 0) + 1; }
        foreach ($lat->moveName as $id => $nm) {
            $dead = !$this->dynNames && !$this->hasGoto && ($reads[$nm] ?? 0) <= 1
                && !($this->moveLoop[$id] ?? true);
            if ($dead) { continue; }
            unset($lat->moveName[$id]);
            $lat->shareName[$id] = $nm;
        }
    }

    private function locateMoves(Node $n, int $loop, OwnLattice $lat): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_GOTO) { $this->hasGoto = true; }
        if ($k === Node::KIND_LOAD_LOCAL) {
            $id = \spl_object_id($n);
            if (isset($lat->moveName[$id])) { $this->moveLoop[$id] = $loop > 0; }
            return;
        }
        $inner = $k === Node::KIND_WHILE || $k === Node::KIND_FOR || $k === Node::KIND_DOWHILE
            || $k === Node::KIND_FOREACH;
        foreach (Walk::children($n) as $c) { $this->locateMoves($c, $inner ? $loop + 1 : $loop, $lat); }
    }

    private function prescan(Node $n): void
    {
        foreach ($this->own->elementSharedArgs($n) as $name) { $this->shared[$name] = true; }
        $this->collectExcluded($n);
        $this->scanErased($n);
        $this->indexLists($n);
        foreach (Walk::children($n) as $c) { $this->prescan($c); }
    }

    private function intern(string $name, string $ks, Type $t): int
    {
        if (isset($this->mixedHere[$name])) {
            $raw = $this->mixedHere[$name];
            $ks = 'mix';
            $t = $raw;
        }
        $key = $name . '#' . $ks;
        if (isset($this->keyId[$key])) {
            $k = $this->keyId[$key];
            if ($ks !== 'mix' && !isset($this->erasedPropNames[$name])
                && ($this->refinesElement($this->keyType[$k], $t) || $this->widensInnermost($this->keyType[$k], $t))) {
                $this->keyType[$k] = $t;
                $this->keyFlavor[$k] = $this->flavorFor($name, $ks, $t);
            }
            return $k;
        }
        $k = \count($this->keyFlavor) + 1;
        $this->keyId[$key] = $k;
        if ($ks === 'mix') {
            $rawKs = $this->keyString($t);
            $this->keyFlavor[$k] = 'mix' . $this->flavorFor($name, $rawKs, $t);
        } else {
            $this->keyFlavor[$k] = $this->flavorFor($name, $ks, $t);
        }
        $this->keyType[$k] = $t;
        $this->keyOwner[$k] = $name;
        $this->keyClass[$k] = $ks;
        if (!isset($this->firstKey[$name])) { $this->firstKey[$name] = $k; }
        return $k;
    }

    /** Is `$k` the only release class interned for `$name`? */
    private function singleClass(string $name, int $k): bool
    {
        foreach ($this->keyOwner as $kk => $owner) {
            if ($owner === $name && $kk !== $k) { return false; }
        }
        return true;
    }

    private function noteOwnKey(string $name, int $k): void
    {
        if (!isset($this->firstOwnKey[$name])) { $this->firstOwnKey[$name] = $k; }
    }

    /** A nested array typed down to a scalar, met by the same nesting typed down to
     *  an erased element: the erased type releases both (its repr walk frees a scalar
     *  array's buffer and a cell array by its own bits), the specific one would drop an
     *  erased element by a shape it does not have. */
    private function widensInnermost(Type $old, Type $new): bool
    {
        if (!$old->isArray() || !$new->isArray()) { return false; }
        $o = $old->element;
        $n = $new->element;
        if ($o === null || $n === null || $o->kind !== Type::KIND_ARRAY || $n->kind !== Type::KIND_ARRAY) { return false; }
        while ($o !== null && $o->kind === Type::KIND_ARRAY && $n !== null && $n->kind === Type::KIND_ARRAY) {
            $o = $o->element;
            $n = $n->element;
        }
        if ($o === null || $n === null) { return false; }
        return (Ownership::isNonRcScalarKind($o->kind) || $o->kind === Type::KIND_CELL) && $n->kind === Type::KIND_UNKNOWN;
    }

    /** `vec[unknown]` deepened to a concrete obj / string element — the one
     *  upgrade {@see InsertMemoryOps::refinesElement} accepts. */
    private function refinesElement(Type $old, Type $new): bool
    {
        if (!\Compile\Debug::$rcElemType) { return false; }
        if (!$old->isArray() || !$new->isArray()) { return false; }
        $oe = $old->element;
        $ne = $new->element;
        if ($oe === null || $ne === null) { return false; }
        if ($oe->kind !== Type::KIND_UNKNOWN) { return false; }
        return $ne->kind === Type::KIND_OBJ || $ne->kind === Type::KIND_STRING;
    }

    // ── the scan: per-node effects ─────────────────────────────────

    /**
     * Names this pass leaves alone: bound to other storage or reachable
     * through a reference — `static`, either side of `$r = &$x`, a `&f()` /
     * `&$a[k]` binding, a reference cell's root, a by-ref capture, a by-ref
     * foreach variable, an `++`/`--` target. A write through the alias reaches
     * the slot without a StoreLocal the flow could see.
     */
    private function collectExcluded(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STATIC_LOCAL_DECL) {
            $this->excluded[self::asStaticLocalDecl($n)->name] = true;
        } elseif ($k === Node::KIND_REF_ALIAS) {
            $ra = self::asRefAlias($n);
            $this->excluded[$ra->target] = true;
            $this->excluded[$ra->source] = true;
        } elseif ($k === Node::KIND_REF_BIND) {
            $this->excluded[self::asRefBind($n)->target] = true;
        } elseif ($k === Node::KIND_REF_ADDR) {
            $this->excluded[self::asRefAddr($n)->target] = true;
        } elseif ($k === Node::KIND_REF_CELL) {
            $src = self::asRefCell($n)->refSource;
            if ($src->kind === Node::KIND_LOAD_LOCAL) { $this->excluded[self::asLoadLocal($src)->name] = true; }
        } elseif ($k === Node::KIND_CLOSURE) {
            $cl = self::asClosure($n);
            $i = 0;
            foreach ($cl->captures as $cap) {
                if (($cl->captureByRef[$i] ?? false) && $cap->kind === Node::KIND_LOAD_LOCAL) {
                    $this->excluded[self::asLoadLocal($cap)->name] = true;
                }
                $i = $i + 1;
            }
        } elseif ($k === Node::KIND_FOREACH) {
            $fe = self::asForeach($n);
            if ($fe->byRef) { $this->excluded[$fe->valueVar] = true; }
        } elseif ($k === Node::KIND_INCDEC) {
            $this->excluded[self::asIncDec($n)->name] = true;
        }
    }

    private function scan(Node $n, OwnLattice $lat): void
    {
        $outerStmt = $this->curStmt;
        if (isset($this->inList[\spl_object_id($n)])) { $this->curStmt = $n; }
        $k = $n->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_INVOKE) {
            $this->scanRefArgs($n, $lat);
        }
        if ($k === Node::KIND_STORE_LOCAL) {
            $sl = self::asStoreLocal($n);
            $this->storeById[\spl_object_id($sl)] = $sl;
            $this->scanStore($sl, $lat);
        } elseif ($k === Node::KIND_FOREACH) {
            $fe = self::asForeach($n);
            $this->feById[\spl_object_id($fe)] = $fe;
            $this->scanForeach($fe, $lat);
        } elseif ($k === Node::KIND_LOAD_LOCAL) {
            $ll = self::asLoadLocal($n);
            $lid = \spl_object_id($ll);
            // EVERY read, whatever it is typed: a mismatch is allowed only where
            // the name is dead, and a read of any type past it says it is not.
            if (!isset($this->skipLoad[$lid]) && !isset($this->excluded[$ll->name])) {
                $lat->loadName[$lid] = $ll->name;
            }
        } elseif ($k === Node::KIND_CALL) {
            $cf = \strtolower(\ltrim(self::asCall($n)->function, '\\'));
            if ($cf === 'compact' || $cf === 'extract' || $cf === 'get_defined_vars') { $this->dynNames = true; }
        } elseif ($k === Node::KIND_MEMORY_OP) {
            $mt = self::asMemoryOp($n)->target;
            if ($mt !== null) { $this->skipLoad[\spl_object_id($mt)] = true; }
        } elseif ($k === Node::KIND_UNSET) {
            $this->unsetById[\spl_object_id($n)] = self::asUnset($n);
            foreach (self::asUnset($n)->targets as $t) { $this->skipLoad[\spl_object_id($t)] = true; }
            $names = [];
            foreach (self::asUnset($n)->targets as $t) {
                if ($t->kind !== Node::KIND_LOAD_LOCAL) { continue; }
                $nm = self::asLoadLocal($t)->name;
                if (!isset($this->excluded[$nm])) { $names[] = $nm; }
            }
            if (\count($names) > 0) { $lat->unsetNames[\spl_object_id($n)] = $names; }
        } elseif ($k === Node::KIND_STORE_ELEMENT || $k === Node::KIND_STORE_PROPERTY || $k === Node::KIND_ARRAY_LIT) {
            foreach ($this->own->containerMoves($n) as $ll) {
                if (isset($this->excluded[$ll->name])) { continue; }
                $lat->moveName[\spl_object_id($ll)] = $ll->name;
                $this->moveLoad[\spl_object_id($ll)] = $ll;
            }
        }
        foreach (Walk::children($n) as $c) { $this->scan($c, $lat); }
        $this->curStmt = $outerStmt;
    }

    /**
     * A local a by-ref parameter receives: the callee may store a new value
     * through the reference and give the old one back
     * ({@see EmitLlvmLocals::refParamOverwriteIr}), so the local OWNS what it
     * holds from the call on. A borrowed one takes its own reference before the
     * statement ({@see OwnLattice::$refArgIn}); an empty one (an out-parameter's
     * null start) owns whatever the callee left.
     *
     * `byRefArgs($call, false)`: user callees only. The by-ref arguments of the
     * builtins that walk an array in place (`sort`, `next`, …) are left OUTSIDE
     * the flow: their local keeps the state it had before the call, and the
     * emitter's builtin path owns whatever the call does to the slot.
     */
    private function scanRefArgs(Node $call, OwnLattice $lat): void
    {
        if ($this->curStmt === null) { return; }
        foreach ($this->mixedSlots->byRefArgs($call, false) as $a) {
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $ll = self::asLoadLocal($a);
            if (isset($this->excluded[$ll->name])) { continue; }
            $lid = \spl_object_id($ll);
            if ($this->trace) {
                \error_log('OWNFLOW ' . $this->fnName . ': REFARG ' . $ll->name . ' line ' . (string)$call->line
                    . ' ' . $call->kind . ($call->kind === Node::KIND_CALL ? ' ' . self::asCall($call)->function : ''));
            }
            $lat->refArgName[$lid] = $ll->name;
            $lat->refArgAt[$lid] = $this->curStmt;
            $this->refArgLoad[$lid] = $ll;
        }
    }

    /** The class an empty by-ref argument owns after the call. */
    private function keyRefArgs(OwnLattice $lat): void
    {
        foreach ($this->refArgLoad as $lid => $ll) {
            $name = $ll->name;
            $k = $this->firstOwnKey[$name] ?? $this->firstKey[$name] ?? 0;
            // The callee writes a CELL scratch back into a cell slot, whatever
            // raw kind a foreach binding gave the name first.
            if ($ll->type->kind === Type::KIND_CELL && !isset($this->mixedHere[$name])) {
                $k = $this->intern($name, 'cell', $ll->type);
            }
            if ($k === 0 && !isset($this->mixedHere[$name])) {
                $ks = $this->keyString($ll->type);
                if ($ks !== '') { $k = $this->intern($name, $ks, $ll->type); }
            }
            $lat->refArgKey[$lid] = $k;
        }
    }

    private function scanStore(StoreLocal $sl, OwnLattice $lat): void
    {
        $name = $sl->name;
        if (isset($this->excluded[$name])) { return; }
        $id = \spl_object_id($sl);
        $v = $sl->value;
        // `$x = $x` on one plain CELL slot emits nothing ({@see
        // EmitLlvmLocals::emitStoreLocal}): the word, and whoever owns it, stay.
        if ($v->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($v)->name === $name
            && $v->type->kind === Type::KIND_CELL && $sl->type->kind === Type::KIND_CELL
            && !isset($this->mixedHere[$name])) {
            $this->skipLoad[\spl_object_id($v)] = true;
            $sl->ownRelabel = true;
            return;
        }
        $slotT = InsertMemoryOps::slotStoredType($sl);
        $boxed = $slotT->kind === Type::KIND_CELL;
        if ($slotT->kind === Type::KIND_UNKNOWN && $this->own->erasedArrayPropRead($v)) {
            $slotT = Type::vec(Type::unknown());
            $this->erasedPropNames[$name] = true;
        }
        if (isset($this->erasedNames[$name]) && $slotT->kind === Type::KIND_UNKNOWN
            && ($this->own->erasedArrayCall($v) || $this->erasedAliasSource($v, $name) !== '')) {
            $key = $this->intern($name, Ownership::ERASED_ARR, Type::unknown());
            $lat->storeName[$id] = $name;
            $lat->storeKey[$id] = $key;
            $lat->storeState[$id] = $key;
            $lat->storeMode[$id] = OwnLattice::PLAIN;
            // An alias of another erased array takes its own +1 after the store.
            if ($v->kind === Node::KIND_LOAD_LOCAL) { $this->aliasRetain[$id] = true; }
            $this->noteOwnKey($name, $key);
            return;
        }
        $ks = $this->keyString($slotT);
        // A concrete array bound to a name that also owns erased-array results
        // shares their release class: one slot, one raw array word, split by tag.
        if (isset($this->erasedNames[$name]) && \str_starts_with($ks, 'arr')) {
            $ks = Ownership::ERASED_ARR;
            $slotT = Type::unknown();
        }
        $isMixed = isset($this->mixedHere[$name]);
        if ($ks === '') {
            $nullish = $v->kind === Node::KIND_NULL_CONST || $v->type->kind === Type::KIND_NULL
                || $slotT->kind === Type::KIND_NULL || $slotT->kind === Type::KIND_VOID;
            // An erased word (a bare-`array` param) stored beside an owned CELL
            // in the same name: it meets that cell as a Borrow of its class,
            // not as a scalar (as for a foreach element, {@see scanForeach}).
            if (!$nullish && !$isMixed && $slotT->kind === Type::KIND_UNKNOWN
                && self::storesCell($this->fnBody ?? $sl, $name)) {
                $ck = $this->intern($name, 'cell', Type::cell());
                $lat->storeName[$id] = $name;
                $lat->storeKey[$id] = $ck;
                $lat->storeState[$id] = OwnLattice::borrow($ck);
                $lat->storeMode[$id] = OwnLattice::PLAIN;
                return;
            }
            // A MIXED slot's release reads its representation flag, which
            // this store sets to "not a raw rc pointer": nothing to avoid.
            $st = ($nullish || $isMixed) ? OwnLattice::EMPTY : OwnLattice::SCALAR;
            $lat->storeName[$id] = $name;
            $lat->storeState[$id] = $st;
            $lat->storeKey[$id] = 0;
            $lat->storeMode[$id] = OwnLattice::PLAIN;
            return;
        }
        $key = $this->intern($name, $ks, $slotT);
        $lat->storeName[$id] = $name;
        $lat->storeKey[$id] = $key;
        $lat->storeState[$id] = OwnLattice::EMPTY;
        if ($boxed && $v->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($v)->name === $name
            && $v->type->kind !== Type::KIND_CELL) {
            $lat->storeMode[$id] = OwnLattice::SELF_MOVE;
            // The merge box-back InferTypes plants to reconcile a slot's
            // representation reads the name to re-tag it, not to use it.
            $this->skipLoad[\spl_object_id($v)] = true;
            return;
        }
        if ($v->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($v)->name === $name
            && Ownership::forwardCellifies($sl->type, $v->type)) {
            $lat->storeMode[$id] = OwnLattice::SELF_REBUILD;
            $this->skipLoad[\spl_object_id($v)] = true;
            $this->noteOwnKey($name, $key);
            return;
        }
        if ($v->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($v)->name === $name) {
            $lat->storeMode[$id] = OwnLattice::SELF_COPY;
            $this->skipLoad[\spl_object_id($v)] = true;
            return;
        }
        if (!$boxed && self::isSelfAppend($sl)) {
            $lat->storeMode[$id] = OwnLattice::SELF_APPEND;
            $this->noteOwnKey($name, $key);
            return;
        }
        $lat->storeMode[$id] = OwnLattice::PLAIN;
        // An erased-array call result boxed into a cell slot: the box tags the
        // same buffer, so the call's +1 is the cell's.
        if ($boxed && $this->own->erasedArrayCall($v)) {
            $lat->storeState[$id] = $key;
            $this->noteOwnKey($name, $key);
            return;
        }
        $c = $this->own->classifyStored($v);
        // Natively a cell local's store always takes its own count of a borrowed
        // value, boxed from a raw payload or a cell already ({@see
        // \Compile\Native\LowerCells::storeCell}); a literal the arena backs is
        // the one borrow it boxes as is, and so is the block of a `yield from`
        // (its value is the inner generator's return word).
        if ($c !== Ownership::NONE && $boxed && $v->type->kind !== Type::KIND_UNKNOWN
            && !CondOwn::isConditional($v) && $v->kind !== Node::KIND_ARRAY_LIT && $v->kind !== Node::KIND_NEW_OBJ && $v->kind !== Node::KIND_CONCAT
            && ($v->type->kind !== Type::KIND_CELL || ($v->kind !== Node::KIND_BLOCK && $this->own->cellBoxRetains($v)))
            && \Manticore\CompileArgs::$backend === 'native') {
            $lat->storeState[$id] = $key;
            $this->noteOwnKey($name, $key);
            return;
        }
        // TWIN-DRIFT (empty-class union conditional): the store side says
        // owned, but the emitter's arm retain follows the TEMP side — own only
        // what both sides agree was retained.
        if ($c > 0 && CondOwn::isConditional($v) && !$this->own->condOwnedTemp($v)) {
            $c = Ownership::BORROW;
        }
        // A property / static-property read co-owns on the box-back arm too
        // ({@see EmitLlvmLocals::emitStoreLocal} retains its payload before the box).
        $ownedByRetain = \Compile\Debug::$rcElemReadOwns && $v->kind === Node::KIND_ARRAY_ACCESS;
        $ownedCopy = !$boxed && VecCopyOnAssign::copies($v, $name, $this->mutatedVecs);
        if (!$boxed && $v->kind === Node::KIND_LOAD_LOCAL
            && InsertMemoryOps::arrayAliasCoOwns($v->type, $sl->type, $this->enums, $this->classes)) {
            $ownedCopy = true;
        }
        // The merge box-back arm of the emitter returns before the retain an
        // element read owns by: such a store borrows.
        // A CELL element read is no box-back: the general arm co-owns it.
        if (($c > 0 || $ownedCopy)
            && !($ownedByRetain && $boxed && !Ownership::cellElemReadCoOwns($v))) {
            $lat->storeState[$id] = $key;
            $this->noteOwnKey($name, $key);
            return;
        }
        // `$b = $a` between array locals that neither copies nor co-owns: a
        // borrow of ANOTHER LOCAL's buffer dies the moment that local drops
        // it (overwrite, unset, exit). php's array is a value, so the
        // destination takes its own count — retained after the store at the
        // depth its drop gives back.
        if ($c === Ownership::BORROW && !$boxed && $v->kind === Node::KIND_LOAD_LOCAL
            && self::asLoadLocal($v)->name !== $name
            && (\str_starts_with($ks, 'arr') || $ks === Ownership::ERASED_ARR)) {
            $lat->storeState[$id] = $key;
            $this->aliasRetain[$id] = true;
            $this->noteOwnKey($name, $key);
            return;
        }
        // A non-rc word boxed into a CELL slot is empty for a cell drop only:
        // a raw class another path leaves in the same slot meets it as a
        // mismatch, not as the identity (a foreach's owned array, then an int).
        $lat->storeState[$id] = ($c === Ownership::NONE && $boxed)
            ? OwnLattice::CELLNIL
            : OwnLattice::stateOf($c === Ownership::NONE ? Ownership::NONE : Ownership::BORROW, $key);
    }

    /** `$s = $s . …` on a string slot — the emitter's in-place append, which
     *  CONSUMES the old reference. */
    public static function isSelfAppend(StoreLocal $sl): bool
    {
        $v = $sl->value;
        if ($v->kind !== Node::KIND_CONCAT || $v->type->kind !== Type::KIND_STRING) { return false; }
        $leaf = $v;
        while ($leaf->kind === Node::KIND_CONCAT) { $leaf = self::asConcat($leaf)->left; }
        return $leaf->kind === Node::KIND_LOAD_LOCAL
            && $leaf->type->kind === Type::KIND_STRING
            && self::asLoadLocal($leaf)->name === $sl->name;
    }

    /** Names the hidden iterator locals {@see scanForeach} creates, per run. */
    private int $itSeq = 0;

    private function scanForeach(Foreach_ $fe, OwnLattice $lat): void
    {
        $id = \spl_object_id($fe);
        $val = $fe->valueVar;
        if (!$fe->byRef && !isset($this->excluded[$val])) {
            $feOn = \Compile\Debug::$feOnly === '' || \str_contains($this->fnName, \Compile\Debug::$feOnly);
            $et = $feOn ? InsertMemoryOps::foreachValueSlotType($fe, $this->enums, $this->classes) : null;
            if ($et !== null && $this->keyString($et) !== '') {
                $k = $this->intern($val, $this->keyString($et), $et);
                $lat->feValName[$id] = $val;
                $lat->feValState[$id] = $k;
                $lat->feValKey[$id] = $k;
                if (!isset($this->feKeyOf[$val])) { $this->feKeyOf[$val] = $k; }
                $this->noteOwnKey($val, $k);
            } else {
                $et = $fe->array->type->element ?? Type::unknown();
                // An erased element bound to a name the function keeps a CELL
                // anywhere (a merge box-back re-tags it there): the slot holds that borrowed
                // word as a cell, and the owned cell another path leaves meets
                // it as a Borrow of the same class, not as a scalar.
                if ($et->kind === Type::KIND_UNKNOWN && self::storesCell($this->fnBody ?? $fe->body, $val)) { $et = Type::cell(); }
                $this->bindBorrow($lat, $id, $val, $et, true);
            }
        }
        // The iterator `getIterator()` hands the loop is the loop's own +1,
        // held in a hidden local: the emitter gives it back where the loop
        // ends and clears the slot, and as an Own name every other way out —
        // an exception, a generator destroyed mid-loop — drops it too (a
        // cleared slot drops nothing).
        if ($fe->iterAggregate && $fe->array->type->kind === Type::KIND_OBJ) {
            $it = Type::obj($fe->iterClass === '' ? 'Iterator' : $fe->iterClass);
            if ($this->keyString($it) === 'obj') {
                if ($fe->iterName === '') {
                    $fe->iterName = '@io.' . (string)$this->itSeq;
                    $this->itSeq = $this->itSeq + 1;
                }
                $k = $this->intern($fe->iterName, 'obj', $it);
                $lat->feItName[$id] = $fe->iterName;
                $lat->feItKey[$id] = $k;
                $this->noteOwnKey($fe->iterName, $k);
            }
        }
        $key = $fe->keyVar;
        if ($key !== null && !isset($this->excluded[$key])) {
            $at = $fe->array->type;
            // a vec (no key type) hands out int keys, as {@see InferNodes::inferForeach} types them
            $kt = $at->isArray() ? ($at->key ?? Type::int_()) : Type::cell();
            // A string-keyed array hands its keys out as cells too (an int key
            // is a canonicalised numeric string, {@see InferNodes::inferForeach}).
            if ($kt->kind === Type::KIND_UNKNOWN || $kt->kind === Type::KIND_STRING) { $kt = Type::cell(); }
            // An erased-element vec may be hashed at run time, so InferNodes::
            // inferForeach hands its key out as a cell whatever key it records.
            if ($at->isVec() && ($at->element === null || $at->element->kind === Type::KIND_CELL
                || $at->element->kind === Type::KIND_UNKNOWN)) { $kt = Type::cell(); }
            // A generator's frame owns its key and drops it at the next yield:
            // the loop's key var takes a +1 of its own, as its value var does.
            // So does one bound from an iterator step that answers a cell (a
            // Generator iterator, an interface classified at run time): `key()`
            // is +1 on every arm, as `current()` is
            // ({@see InsertMemoryOps::foreachValueSlotType}).
            $ic = $fe->iterClass;
            // A concrete Iterator CLASS answers `key()` under the method return
            // convention too: a +1 of whatever it returns. Bound as a borrow, the
            // key ArrayIterator hands out (a header name) leaked once per step.
            $kct = $fe->iterKeyType;
            $classStep = $at->kind === Type::KIND_OBJ && $ic !== '' && isset($this->classes[$ic])
                && $ic !== 'Generator' && $kct !== null && $this->keyString($kct) !== '';
            if ($classStep) { $kt = $kct; }
            if ($at->kind === Type::KIND_OBJ
                && (($at->class ?? '') === 'Generator' || $ic === 'Generator' || ($ic !== '' && !isset($this->classes[$ic])) || $classStep)
                && !isset($this->mixedHere[$key]) && $this->keyString($kt) !== '') {
                $k = $this->intern($key, $this->keyString($kt), $kt);
                $lat->feKeyName[$id] = $key;
                $lat->feKeyState[$id] = $k;
                $lat->feKeyKey[$id] = $k;
                if (!isset($this->feKeyOf[$key])) { $this->feKeyOf[$key] = $k; }
                $this->noteOwnKey($key, $k);
            } else {
                $this->bindBorrow($lat, $id, $key, $kt, false);
            }
        }
    }

    /** Does a store under `$n` put a cell into local `$name`? */
    private static function storesCell(Node $n, string $name): bool
    {
        if ($n instanceof StoreLocal && $n->name === $name
            && InsertMemoryOps::slotStoredType($n)->kind === Type::KIND_CELL) { return true; }
        foreach (Walk::children($n) as $c) {
            if (self::storesCell($c, $name)) { return true; }
        }
        return false;
    }

    private function bindBorrow(OwnLattice $lat, int $id, string $name, Type $t, bool $value): void
    {
        $ks = $this->keyString($t);
        $st = OwnLattice::EMPTY;
        $k = 0;
        if ($ks === '') {
            $sk = $t->kind;
            if ($sk === Type::KIND_NULL || $sk === Type::KIND_VOID || isset($this->mixedHere[$name])) {
                $st = OwnLattice::EMPTY;
            } else {
                $st = OwnLattice::SCALAR;
            }
        } else {
            $k = $this->intern($name, $ks, $t);
            $st = OwnLattice::borrow($k);
        }
        if ($value) {
            $lat->feValName[$id] = $name;
            $lat->feValState[$id] = $st;
            $lat->feValKey[$id] = $k;
        } else {
            $lat->feKeyName[$id] = $name;
            $lat->feKeyState[$id] = $st;
            $lat->feKeyKey[$id] = $k;
        }
    }

    /** A LOAD carries the refined element type `$a = []` never had. */
    private function refineFromLoads(Node $n): void
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL && $n->type->isArray()) {
            $name = self::asLoadLocal($n)->name;
            if (!isset($this->erasedPropNames[$name]) && !isset($this->mixedHere[$name])) {
                $ks = $this->keyString($n->type);
                if ($ks !== '' && isset($this->keyId[$name . '#' . $ks])) {
                    $k = $this->keyId[$name . '#' . $ks];
                    if ($this->refinesElement($this->keyType[$k], $n->type)) {
                        $this->keyType[$k] = $n->type;
                        $this->keyFlavor[$k] = $this->flavorFor($name, $ks, $n->type);
                    }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->refineFromLoads($c); }
    }

    // ── placement ──────────────────────────────────────────────────

    /** @var array<int, string> inserted op id → name */
    private array $insName = [];
    /** @var array<int, int> inserted op id → class */
    private array $insKey = [];
    /** @var array<int, bool> inserted op id → it is a `drop` */
    private array $insDrop = [];
    /** @var array<int, bool> LoadLocal ids that are not reads: Unset_ targets, op targets, box-back sources */
    private array $skipLoad = [];

    private function resetPlan(): void
    {
        $this->insBefore = [];
        $this->insAfter = [];
        $this->insEnd = [];
        $this->insStart = [];
        $this->insElse = [];
        $this->placed = [];
    }

    private function indexLists(Node $n): void
    {
        if ($n->kind === Node::KIND_BLOCK) {
            foreach (self::asBlock($n)->stmts as $s) { $this->inList[\spl_object_id($s)] = true; }
        } elseif ($n->kind === Node::KIND_TRY_CATCH) {
            $tc = self::asTryCatch($n);
            foreach ($tc->tryBody as $s) { $this->inList[\spl_object_id($s)] = true; }
            foreach ($tc->catches as $c) {
                foreach ($c->body as $s) { $this->inList[\spl_object_id($s)] = true; }
            }
            foreach ($tc->finallyBody as $s) { $this->inList[\spl_object_id($s)] = true; }
        } elseif ($n->kind === Node::KIND_SWITCH) {
            foreach (self::asSwitch($n)->arms as $arm) {
                foreach ($arm->body as $s) { $this->inList[\spl_object_id($s)] = true; }
            }
        }
    }

    private function compOp(string $op, string $name, int $k): MemoryOp_
    {
        $mo = new MemoryOp_($op, $this->keyFlavor[$k], new LoadLocal($name, $this->keyType[$k]), Type::void());
        $id = \spl_object_id($mo);
        $this->insName[$id] = $name;
        $this->insKey[$id] = $k;
        $this->insDrop[$id] = $op === 'drop';
        return $mo;
    }

    private function dropOp(string $name, int $k): MemoryOp_
    {
        return new MemoryOp_('drop', $this->keyFlavor[$k], new LoadLocal($name, $this->keyType[$k]), Type::void());
    }

    /**
     * Put a compensation retain of `$name` on the edge `$kind` / `$at` /
     * `$pred`. False when the edge has no statement position of its own —
     * the caller then forces the name.
     */
    private function placeFix(string $op, string $kind, Node $at, Node $pred, bool $noPred, string $name, int $k): bool
    {
        $pid = \spl_object_id($pred);
        $aid = \spl_object_id($at);
        if ($kind === 'if-then' || $kind === 'if-else') {
            if ($at->kind !== Node::KIND_IF) { return false; }
            $if = self::asIf($at);
            if ($kind === 'if-else' && $if->else === null) {
                return $this->plan($op, 'else', $aid, $name, $k);
            }
            if ($pred->kind === Node::KIND_BLOCK) { return $this->plan($op, 'end', $pid, $name, $k); }
            return isset($this->inList[$pid]) && $this->plan($op, 'after', $pid, $name, $k);
        }
        if ($kind === 'loop-back' || $kind === 'loop-body') {
            if ($noPred) { return false; }
            if ($pred->kind === Node::KIND_BLOCK) { return $this->plan($op, 'end', $pid, $name, $k); }
            if (isset($this->inList[$pid])) { return $this->plan($op, 'after', $pid, $name, $k); }
            // The back edge starts after a for's step / a do-while's condition,
            // an expression. When that expression leaves the name alone, the
            // same state leaves the body's end and every `continue` that lands
            // there — put the op on each of those instead.
            if ($kind !== 'loop-back' || $this->storesName($pred, $name)) { return false; }
            $body = null;
            if ($at->kind === Node::KIND_FOR) { $body = self::asFor($at)->body; }
            if ($at->kind === Node::KIND_DOWHILE) { $body = self::asDoWhile($at)->body; }
            if ($body === null) { return false; }
            $this->plan($op, 'end', \spl_object_id($body), $name, $k);
            /** @var Node[] $conts */
            $conts = [];
            $this->continuesOf($body, 0, $conts);
            foreach ($conts as $c) {
                $cid = \spl_object_id($c);
                if (!isset($this->inList[$cid])) { return false; }
                $this->plan($op, 'before', $cid, $name, $k);
            }
            return true;
        }
        if ($kind === 'loop-entry') {
            if (!isset($this->inList[$aid])) { return false; }
            if ($at->kind === Node::KIND_FOR) {
                $init = self::asFor($at)->init;
                if ($init !== null && $this->storesName($init, $name)) { return false; }
            } elseif ($at->kind === Node::KIND_FOREACH) {
                if ($this->storesName(self::asForeach($at)->array, $name)) { return false; }
            }
            return $this->plan($op, 'before', $aid, $name, $k);
        }
        if ($kind === 'break' || $kind === 'continue' || $kind === 'goto') {
            if ($pid !== $aid || !isset($this->inList[$aid])) { return false; }
            return $this->plan($op, 'before', $aid, $name, $k);
        }
        if ($kind === 'refarg') {
            return isset($this->inList[$aid]) && $this->plan($op, 'before', $aid, $name, $k);
        }
        if ($kind === 'fallthrough') {
            if ($at->kind !== Node::KIND_LABEL || !isset($this->inList[$aid])) { return false; }
            return $this->plan($op, 'before', $aid, $name, $k);
        }
        if ($kind === 'finally') {
            if ($noPred || $pid === $aid || !isset($this->inList[$pid])) { return false; }
            $pk = $pred->kind;
            if ($pk === Node::KIND_BREAK || $pk === Node::KIND_CONTINUE
                || $pk === Node::KIND_GOTO || $pk === Node::KIND_RETURN) {
                return $this->plan($op, 'before', $pid, $name, $k);
            }
            return $this->plan($op, 'after', $pid, $name, $k);
        }
        return false;
    }

    private function plan(string $op0, string $where, int $id, string $name, int $k): bool
    {
        $dk = $op0 . '#' . $where . '#' . (string)$id . '#' . $name;
        if (isset($this->placed[$dk])) { return true; }
        $this->placed[$dk] = true;
        $op = $this->compOp($op0, $name, $k);
        $this->inserted[\spl_object_id($op)] = true;
        if ($where === 'before') {
            $this->insBefore[$id][] = $op;
        } elseif ($where === 'after') {
            $this->insAfter[$id][] = $op;
        } elseif ($where === 'end') {
            $this->insEnd[$id][] = $op;
        } else {
            $this->insElse[$id][] = $op;
        }
        return true;
    }

    /**
     * The `continue`s under `$n` that land on the loop `$n` is the body of:
     * `$depth` loops / switches in between, so its level is `$depth + 1`.
     *
     * @param Node[] $out
     */
    private function continuesOf(Node $n, int $depth, array &$out): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_CONTINUE) {
            if (self::asContinue($n)->level === $depth + 1) { $out[] = $n; }
            return;
        }
        $inner = $k === Node::KIND_WHILE || $k === Node::KIND_FOR || $k === Node::KIND_DOWHILE
            || $k === Node::KIND_FOREACH || $k === Node::KIND_SWITCH;
        foreach (Walk::children($n) as $c) { $this->continuesOf($c, $inner ? $depth + 1 : $depth, $out); }
    }

    private function storesName(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && self::asStoreLocal($n)->name === $name) { return true; }
        foreach (Walk::children($n) as $c) {
            if ($this->storesName($c, $name)) { return true; }
        }
        return false;
    }

    // ── rewriting statement lists ──────────────────────────────────

    private function applyInsertions(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_BLOCK) {
            $b = self::asBlock($n);
            $id = \spl_object_id($b);
            $list = $this->spliceList($b->stmts);
            if (isset($this->insStart[$id])) { $list = \array_merge($this->insStart[$id], $list); }
            if (isset($this->insEnd[$id])) {
                foreach ($this->insEnd[$id] as $op) { $list[] = $op; }
            }
            $b->stmts = $list;
        } elseif ($k === Node::KIND_TRY_CATCH) {
            $tc = self::asTryCatch($n);
            $tc->tryBody = $this->spliceList($tc->tryBody);
            foreach ($tc->catches as $c) {
                $c->body = $this->spliceList($c->body);
            }
            $tc->finallyBody = $this->spliceList($tc->finallyBody);
        } elseif ($k === Node::KIND_SWITCH) {
            foreach (self::asSwitch($n)->arms as $arm) { $arm->body = $this->spliceList($arm->body); }
        } elseif ($k === Node::KIND_IF) {
            $if = self::asIf($n);
            $id = \spl_object_id($if);
            if (isset($this->insElse[$id])) {
                $else = $if->else;
                if ($else === null) {
                    $if->else = new Block($this->insElse[$id], Type::void());
                    $this->madeElse[$id] = true;
                } else {
                    foreach ($this->insElse[$id] as $op) { $else->stmts[] = $op; }
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            if ($c->kind === Node::KIND_MEMORY_OP) { continue; }
            $this->applyInsertions($c);
        }
    }

    /**
     * @param Node[] $stmts
     * @return Node[]
     */
    private function spliceList(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            $id = \spl_object_id($s);
            if (isset($this->insBefore[$id])) {
                foreach ($this->insBefore[$id] as $op) { $out[] = $op; }
            }
            $out[] = $s;
            if (isset($this->insAfter[$id])) {
                foreach ($this->insAfter[$id] as $op) { $out[] = $op; }
            }
        }
        return $out;
    }

    private function removeInserted(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_BLOCK) {
            $b = self::asBlock($n);
            $b->stmts = $this->filterList($b->stmts);
        } elseif ($k === Node::KIND_TRY_CATCH) {
            $tc = self::asTryCatch($n);
            $tc->tryBody = $this->filterList($tc->tryBody);
            foreach ($tc->catches as $c) { $c->body = $this->filterList($c->body); }
            $tc->finallyBody = $this->filterList($tc->finallyBody);
        } elseif ($k === Node::KIND_SWITCH) {
            foreach (self::asSwitch($n)->arms as $arm) { $arm->body = $this->filterList($arm->body); }
        }
        foreach (Walk::children($n) as $c) { $this->removeInserted($c); }
        if ($k === Node::KIND_IF) {
            $if = self::asIf($n);
            $else = $if->else;
            if ($else !== null && \count($else->stmts) === 0 && isset($this->madeElse[\spl_object_id($if)])) {
                $if->else = null;
            }
        }
    }

    /** @var array<int, bool> If_ ids whose else this pass created */
    private array $madeElse = [];

    /**
     * @param Node[] $stmts
     * @return Node[]
     */
    private function filterList(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            if (isset($this->inserted[\spl_object_id($s)])) { continue; }
            $out[] = $s;
        }
        return $out;
    }

    // ── the final plan ─────────────────────────────────────────────

    /**
     * @param array<string, bool> $force
     * @param array<string, int> $entry
     * @param array<string, int> $entryRetain
     */
    private function finish(FunctionDef $fn, OwnLattice $l, array $force, array $entry, array $entryRetain): void
    {
        $body = $fn->body;
        $bodyId = \spl_object_id($body);
        $rel = $this->releases;
        $closureAbi = isset($this->closureFns[$fn->name]) || TrampolineSynth::isSynthReturn($fn->name);
        $erasedArray = Ownership::erasedArrayReturn($fn);

        // Stores: drop what an overwrite takes off an OWNED slot; a borrowed
        // accumulator takes its own +1 before the in-place append consumes it;
        // a forced name's borrowed store takes one after.
        foreach ($l->storeIn as $id => $x) {
            $sl = $this->storeById[$id] ?? null;
            if ($sl === null) { continue; }
            $name = $sl->name;
            $mode = $l->storeMode[$id];
            $k = $l->storeKey[$id];
            if ($mode === OwnLattice::SELF_APPEND) {
                if (OwnLattice::isBorrow($x)) { $sl->ownOld = $this->plainRetain($name, $k); }
                $this->say($sl->line, $name, $x, 'self-append');
                continue;
            }
            // A box of an OWNED array may rebuild it into a fresh cell array:
            // the copy takes the slot's count and the old buffer is released —
            // the emitter runs this drop only when the payload moved.
            if ($mode === OwnLattice::SELF_MOVE) {
                if ($x > 0 && $rel && $sl->value->type->kind === Type::KIND_ARRAY) {
                    $sl->ownOld = $this->dropOp($name, $x);
                }
                continue;
            }
            if ($mode === OwnLattice::SELF_REBUILD) {
                if ($x > 0 && $rel) { $sl->ownOld = $this->dropOp($name, $x); }
                $this->say($sl->line, $name, $x, 'self-rebuild');
                continue;
            }
            if ($mode === OwnLattice::SELF_COPY) {
                if ($x > 0 && $rel && isset($l->cellish[$x])) { $sl->ownOld = $this->dropOp($name, $x); }
                $this->say($sl->line, $name, $x, 'self-copy');
                continue;
            }
            if ($x > 0 && $rel) { $sl->ownOld = $this->dropOp($name, $x); }
            if ((OwnLattice::isBorrow($l->storeState[$id]) && isset($force[$name]))
                || isset($this->aliasRetain[$id])) {
                $sl->ownNew = $this->plainRetain($name, $k);
            }
            $this->say($sl->line, $name, $x, 'store');
        }

        // A container store the local stays live past takes its own +1 for the
        // container, on the read it consumes.
        foreach ($l->shareKey as $id => $k) {
            $ll = $this->moveLoad[$id] ?? null;
            if ($ll === null) { continue; }
            $ll->ownShare = new MemoryOp_('own_share', $this->keyFlavor[$k],
                new LoadLocal($ll->name, $this->keyType[$k]), Type::void());
            $this->say($ll->line, $ll->name, $k, 'shared with a container');
        }

        foreach ($l->unsetIn as $id => $in) {
            $u = $this->unsetById[$id] ?? null;
            if ($u === null) { continue; }
            foreach ($l->unsetNames[$id] as $name) {
                $x = $in[$name] ?? OwnLattice::EMPTY;
                if ($x > 0 && $rel) {
                    $this->insBefore[$id][] = $this->dropOp($name, $x);
                    $this->say($u->line, $name, $x, 'unset');
                }
            }
        }

        foreach ($this->feById as $id => $fe) {
            $fe->ownCoOwn = isset($l->feValName[$id]) && $l->feValState[$id] > 0
                && (($this->regKey[$fe->valueVar] ?? 0) === $l->feValState[$id] || $fe->array->type->kind === Type::KIND_OBJ);
            $fe->ownBind = $fe->ownCoOwn ? $this->dropOp($fe->valueVar, $l->feValState[$id]) : null;
            if (isset($l->feValIn[$id])) {
                $x = $l->feValIn[$id];
                if ($x > 0 && $rel) { $fe->ownDropValue = $this->dropOp($fe->valueVar, $x); }
                $this->say($fe->line, $fe->valueVar, $x, 'foreach value');
                if (OwnLattice::isBorrow($l->feValState[$id]) && isset($force[$fe->valueVar])) {
                    $this->insStart[\spl_object_id($fe->body)][] = $this->plainRetain($fe->valueVar, $l->feValKey[$id]);
                }
            }
            $fe->ownDropIter = null;
            if (isset($l->feItIn[$id]) && $l->feItIn[$id] > 0 && $rel) {
                $fe->ownDropIter = $this->dropOp($fe->iterName, $l->feItIn[$id]);
            }
            $kv = $fe->keyVar;
            $fe->ownKey = $kv !== null && isset($l->feKeyName[$id]) && $l->feKeyState[$id] > 0;
            if ($kv !== null && isset($l->feKeyIn[$id])) {
                $x = $l->feKeyIn[$id];
                if ($x > 0 && $rel) { $fe->ownDropKey = $this->dropOp($kv, $x); }
                $this->say($fe->line, $kv, $x, 'foreach key');
                if (OwnLattice::isBorrow($l->feKeyState[$id]) && isset($force[$kv])) {
                    $this->insStart[\spl_object_id($fe->body)][] = $this->plainRetain($kv, $l->feKeyKey[$id]);
                }
            }
        }


        /** @var MemoryOp_[] $tail */
        $tail = [];
        $n = \count($l->retAt);
        for ($i = 0; $i < $n; $i++) {
            $at = $l->retAt[$i];
            $out = $l->retOut[$i];
            if (\spl_object_id($at) === $bodyId) {
                // php destroys the objects the global scope holds alone in REVERSE order of
                // declaration (zend_call_destructors); every other local follows in order.
                $objDrops = [];
                $restDrops = [];
                foreach ($out as $name => $x) {
                    if ($x > 0 && $rel) {
                        $op = $this->dropOp($name, $x);
                        if ($fn->name === '__main' && $op->flavor === 'obj') { $objDrops[] = $op; } else { $restDrops[] = $op; }
                        $this->say(0, $name, $x, 'fall-through');
                    }
                }
                foreach (\array_reverse($objDrops) as $op) { $tail[] = $op; }
                foreach ($restDrops as $op) { $tail[] = $op; }
                continue;
            }
            if ($at->kind !== Node::KIND_RETURN) { continue; }
            $r = self::asReturn($at);
            $drops = [];
            foreach ($out as $name => $x) {
                if ($x > 0 && $rel) {
                    $drops[] = $this->dropOp($name, $x);
                    $this->say($r->line, $name, $x, 'return');
                }
            }
            $r->ownDrops = $drops;
            $v0 = $r->value;
            $r->ownArms = $v0 === null ? [] : $this->own->returnArmLocals($v0, $fn->returnType, $closureAbi,
                $erasedArray, $fn->isGenerator);
            // Only an OWNED returned local moves; any other state — a borrow,
            // a raw word, a mixed slot — takes the +1 a borrowed return owes.
            $v = $r->value;
            if ($v !== null && $v->kind === Node::KIND_LOAD_LOCAL) {
                $rn = self::asLoadLocal($v)->name;
                $rs = $out[$rn] ?? OwnLattice::EMPTY;
                $r->ownMove = $rs > 0;
                $this->say($r->line, $rn, $rs, $rs > 0 ? 'return moves' : 'return retains');
            }
        }

        // `throw $e` hands `@__mir_thrown` a +1. An owned local whose throw
        // leaves the function MOVES its reference there — nothing after the
        // throw in this frame reads or drops it. Under a `try` / `finally` of
        // this function the local lives on in the handler, so it keeps its own
        // and the throw retains.
        /** @var array<int, bool> $inTry */
        $inTry = [];
        $this->throwsInTry($body, false, $inTry);
        $n = \count($l->thrAt);
        for ($i = 0; $i < $n; $i++) {
            $at = $l->thrAt[$i];
            if ($at->kind !== Node::KIND_THROW) { continue; }
            $t = self::asThrow($at);
            $moved = '';
            $v = $t->value;
            if (!isset($inTry[\spl_object_id($at)]) && $v->kind === Node::KIND_LOAD_LOCAL) {
                $tn = self::asLoadLocal($v)->name;
                $ts = $l->thrOut[$i][$tn] ?? OwnLattice::EMPTY;
                $t->ownMove = $ts > 0;
                if ($ts > 0) { $moved = $tn; }
                $this->say($t->line, $tn, $ts, $ts > 0 ? 'throw moves' : 'throw retains');
            }
            // The last visit is the converged one.
            if ($rel) { $t->ownLive = $this->unwindDrops($l->thrOut[$i], $moved); }
        }

        /** @var MemoryOp_[] $head */
        $head = [];
        foreach ($entryRetain as $name => $k) { $head[] = $this->plainRetain($name, $k); }
        foreach ($entry as $name => $s) {
            if (OwnLattice::isBorrow($s) && isset($force[$name])) {
                $head[] = $this->plainRetain($name, OwnLattice::borrowKey($s));
            }
        }

        $this->applyInsertions($body);

        // Fall-through drops before the trailing `arena_leave`: after the bulk
        // free an arena header is freed memory.
        $stmts = $body->stmts;
        $cut = \count($stmts);
        while ($cut > 0) {
            $s = $stmts[$cut - 1];
            if ($s->kind !== Node::KIND_MEMORY_OP) { break; }
            $op = self::asMemoryOp($s)->op;
            if ($op !== 'arena_leave') { break; }
            $cut = $cut - 1;
        }
        $list = $head;
        for ($i = 0; $i < $cut; $i++) { $list[] = $stmts[$i]; }
        foreach ($tail as $op) { $list[] = $op; }
        $cnt = \count($stmts);
        for ($i = $cut; $i < $cnt; $i++) { $list[] = $stmts[$i]; }
        // `own_local_b`: a name some source of which borrows — never proven to
        // hold element refs of its own ({@see EmitLlvmMemory::collectOwnElemLocals}).
        /** @var array<string, bool> $borrowed */
        $borrowed = [];
        foreach ($entry as $name => $s) {
            if (OwnLattice::isBorrow($s)) { $borrowed[$name] = true; }
        }
        foreach ($l->storeName as $id => $name) {
            if (OwnLattice::isBorrow($l->storeState[$id])) { $borrowed[$name] = true; }
        }
        foreach ($l->feValName as $id => $name) {
            if ($l->feValState[$id] <= 0) { $borrowed[$name] = true; }
        }
        foreach ($l->feKeyName as $id => $name) {
            if ($l->feKeyState[$id] <= 0) { $borrowed[$name] = true; }
        }
        foreach ($this->regKey as $name => $k) {
            $list[] = new MemoryOp_(isset($borrowed[$name]) ? 'own_local_b' : 'own_local', $this->keyFlavor[$k],
                new LoadLocal($name, $this->keyType[$k]), Type::void());
        }
        $body->stmts = $list;
        if (\Compile\Stats::$on) {
            \Compile\Stats::bump('own.flow.managed', \count($this->regKey));
            \Compile\Stats::bump('own.flow.forced', \count($force));
            \Compile\Stats::bump('own.flow.compensations', \count($this->inserted));
            \Compile\Stats::bump('own.flow.moves', \count($l->moveName));
            \Compile\Stats::bump('own.flow.containerShares', \count($l->shareKey));
            \Compile\Stats::bump('own.flow.shared', \count($this->shared));
        }
    }

    private function plainRetain(string $name, int $k): MemoryOp_
    {
        return new MemoryOp_('own_retain', $this->keyFlavor[$k], new LoadLocal($name, $this->keyType[$k]), Type::void());
    }

    private function say(int $line, string $name, int $x, string $what): void
    {
        if (!$this->trace) { return; }
        \error_log('OWNFLOW ' . $this->fnName . ': STATE ' . (string)$line . ' ' . $name . '='
            . OwnLattice::show($x) . ($x > 0 ? '(' . ($this->keyClass[$x] ?? '?') . ')' : '') . ' ' . $what);
    }

    /**
     * The `throw`s a handler of this function catches or a `finally` of it
     * runs after: every one in a try body, and in a catch arm of a try with a
     * `finally`.
     * @param array<int, bool> $out
     */
    private function throwsInTry(Node $n, bool $inTry, array &$out): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_THROW && $inTry) { $out[\spl_object_id($n)] = true; }
        if ($k === Node::KIND_TRY_CATCH) {
            $tc = self::asTryCatch($n);
            foreach ($tc->tryBody as $s) { $this->throwsInTry($s, true, $out); }
            foreach ($tc->catches as $c) {
                foreach ($c->body as $s) { $this->throwsInTry($s, $inTry || $tc->hasFinally, $out); }
            }
            foreach ($tc->finallyBody as $s) { $this->throwsInTry($s, $inTry, $out); }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->throwsInTry($c, $inTry, $out); }
    }

    // ── typed reads (a base-Node field read resolves by offset natively) ──

    /** Plan the boxes: place the sink boxes ({@see MaterializeBoxes::sinks}), then
     *  {@see \Compile\Mir\Box_::$owned} on every materialized box, {@see \Compile\Mir\Box_::$retain}
     *  on every sink box, and {@see StoreLocal::$boxBack} on every store that boxes a
     *  typed value into a cell slot, from this function's `own_local` registrations. */
    private function markBoxBack(FunctionDef $fn): void
    {
        /** @var array<string, true> $owned */
        $owned = [];
        $this->collectOwnedNames($fn->body, $owned);
        MaterializeBoxes::sinks($fn, $this->classes);
        $this->markBoxBackIn($fn, $fn->body, $owned);
    }

    /** @param array<string, true> $owned */
    private function collectOwnedNames(Node $n, array &$owned): void
    {
        if ($n->kind === Node::KIND_MEMORY_OP) {
            $mo = self::asMemoryOp($n);
            if (($mo->op === 'own_local' || $mo->op === 'own_local_b')
                && $mo->target !== null && $mo->target->kind === Node::KIND_LOAD_LOCAL) {
                $owned[self::asLoadLocal($mo->target)->name] = true;
            }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->collectOwnedNames($c, $owned); }
    }

    /** @param array<string, true> $owned */
    private function markBoxBackIn(FunctionDef $fn, Node $n, array $owned): void
    {
        if ($n->kind === Node::KIND_BOX) {
            // A sink keeps the cell: it co-owns a borrowed payload (a scalar operand box answers '').
            $b = self::asBox($n);
            $b->owned = Ownership::boxMints($b);
            $b->retain = $this->own->storeRetainFlavor($b->value, null);
        }
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $sl = self::asStoreLocal($n);
            $v = $sl->value;
            if ($sl->type->kind === Type::KIND_CELL && $v->type->kind !== Type::KIND_CELL) {
                $selfBox = $v->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($v)->name === $sl->name;
                $f = 0;
                if (!$selfBox && isset($owned[$sl->name])) { $f = $f | StoreLocal::BOX_REBIND; }
                if (\Compile\Mir\AliasOwn::coOwns($v)) { $f = $f | StoreLocal::BOX_COOWNS; }
                if ($selfBox && $v->type->kind === Type::KIND_ARRAY && $sl->ownOld !== null) {
                    $f = $f | StoreLocal::BOX_SELF_DROP;
                }
                $sl->boxBack = $f;
            }
        }
        foreach (Walk::children($n) as $c) { $this->markBoxBackIn($fn, $c, $owned); }
        if ($n->kind === Node::KIND_RETURN) {
            // A return hands the caller the +1 {@see Ownership::returnRetain} names: none for a moved local.
            $r = self::asReturn($n);
            if ($r->value !== null && $r->value->kind === Node::KIND_BOX) {
                $b = self::asBox($r->value);
                $v = $b->value;
                $moved = $r->ownMove && $v->kind === Node::KIND_LOAD_LOCAL && isset($owned[self::asLoadLocal($v)->name]);
                if ($this->own->returnRetain($v, $fn->returnType, false, false, $moved) !== Ownership::RET_CELL_PAYLOAD) { $b->retain = ''; }
            }
        }
        if (($n->kind === Node::KIND_TERNARY || $n->kind === Node::KIND_MATCH) && !$this->own->condOwnedTemp($n)) {
            // An arm of a conditional that is no owned temp hands out what it read, no +1.
            /** @var Node[] $arms */
            $arms = [];
            if ($n->kind === Node::KIND_TERNARY) {
                $arms = Walk::children($n);
            } else {
                foreach (self::asMatch($n)->arms as $ma) { $arms[] = $ma->body; }
            }
            foreach ($arms as $x) {
                if ($x->kind === Node::KIND_BOX) { self::asBox($x)->retain = ''; }
            }
        }
    }

    private static function asStoreLocal(Node $n): StoreLocal { return $n; }
    private static function asBox(Node $n): \Compile\Mir\Box_ { return $n; }
    private static function asMatch(Node $n): \Compile\Mir\Match_ { return $n; }
    private static function asLoadLocal(Node $n): LoadLocal { return $n; }
    private static function asForeach(Node $n): Foreach_ { return $n; }
    private static function asUnset(Node $n): Unset_ { return $n; }
    private static function asTryCatch(Node $n): TryCatch_ { return $n; }
    private static function asSwitch(Node $n): Switch_ { return $n; }
    private static function asBlock(Node $n): Block { return $n; }
    private static function asIf(Node $n): If_ { return $n; }
    private static function asFor(Node $n): For_ { return $n; }
    private static function asCall(Node $n): \Compile\Mir\Call { return $n; }

    /** Is `$name` an argument, whole, of a free call's by-ref `array` param anywhere under `$n`? */
    private function wholeToArrRef(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_CALL) {
            $c = self::asCall($n);
            $fname = $c->function;
            $mp = \strpos($fname, '$mono$');
            if ($mp !== false) { $fname = \substr($fname, 0, $mp); }
            $am = $this->arrRefMasks[$fname] ?? '';
            foreach ($c->args as $i => $a) {
                if ($i < \strlen($am) && $am[$i] === '1' && $a->kind === Node::KIND_LOAD_LOCAL && self::asLoadLocal($a)->name === $name) { return true; }
            }
        }
        foreach (Walk::children($n) as $ch) {
            if ($this->wholeToArrRef($ch, $name)) { return true; }
        }
        return false;
    }
    private static function asMethodCall(Node $n): \Compile\Mir\MethodCall_ { return $n; }
    private static function asStaticCall(Node $n): \Compile\Mir\StaticCall_ { return $n; }
    private static function asNewObj(Node $n): \Compile\Mir\NewObj { return $n; }
    private static function asInvoke(Node $n): \Compile\Mir\Invoke_ { return $n; }
    private static function asYield(Node $n): \Compile\Mir\Yield_ { return $n; }
    private static function asDoWhile(Node $n): DoWhile_ { return $n; }
    private static function asWhile(Node $n): \Compile\Mir\While_ { return $n; }
    private static function asContinue(Node $n): Continue_ { return $n; }
    private static function asReturn(Node $n): Return_ { return $n; }
    private static function asThrow(Node $n): \Compile\Mir\Throw_ { return $n; }
    private static function asConcat(Node $n): Concat { return $n; }
    private static function asMemoryOp(Node $n): MemoryOp_ { return $n; }
    private static function asIncDec(Node $n): IncDec { return $n; }
    private static function asStaticLocalDecl(Node $n): \Compile\Mir\StaticLocalDecl_ { return $n; }
    private static function asRefAlias(Node $n): \Compile\Mir\RefAlias_ { return $n; }
    private static function asRefBind(Node $n): \Compile\Mir\RefBind_ { return $n; }
    private static function asRefAddr(Node $n): \Compile\Mir\RefAddr_ { return $n; }
    private static function asRefCell(Node $n): \Compile\Mir\RefCell_ { return $n; }
    private static function asClosure(Node $n): \Compile\Mir\Closure_ { return $n; }
}
