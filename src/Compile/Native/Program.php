<?php

namespace Compile\Native;

use Compile\Mir\Module;

/** A whole native program: the reachable PHP functions, the runtime they call, `main`. */
final class Program
{
    /** @var array<string, Inst[]> symbol → code; only under {@see $keepInsts} (`--emit-asm`), else the code is in {@see $text} */
    public array $functions = [];
    /** Every function's machine code, encoded as it was selected (none under {@see $keepInsts}) */
    public ?Text $text = null;
    /** Keep each function's `Inst[]` in {@see $functions} (the assembly text writer reads them) instead of streaming them into {@see $text} */
    public static bool $keepInsts = false;
    /** @var array<string, string> read-only data symbol → bytes */
    public array $data = [];
    /** @var array<string, int> zero-filled data symbol → size */
    public array $bss = [];
    /** @var array<string, string> pointer-bearing read-only data symbol → bytes (__DATA,__const) */
    public array $ptrData = [];
    /** @var array<string, string> initialised writable data symbol → bytes (__DATA,__data) */
    public array $rwData = [];
    /** @var array<string, array<int, string>> data symbol → byte offset → symbol whose address is stored there */
    public array $relocs = [];
    public int $instCount = 0;
    /** @var string[] the system libraries the program's FFI bindings name (`-l<name>` at the link) */
    public array $libs = [];
    /** @var array<string, string> NBE_EH_ASSERT messages, data symbol → bytes */
    public array $assertData = [];
    /** Names, files and inline scopes for the symbol table, DWARF and the crash trace (docs/design/native/debuginfo.md) */
    public Debug $debug;

    public function __construct()
    {
        $this->debug = new Debug();
    }

    /** NBE_CHECK=1: runtime asserts (rc underflow, double free, use of a freed object or string, foreach index past the live length; debugging.md) */
    public static bool $check = false;
    /**
     * The program holds REF cells (references-m6-plan M6.6: `[&$x]`, `$a[k] = &$x`, `$r = &$a[k]`, a non-scoped by-ref
     * foreach): cell element reads deref, cell element stores store through, the copy walk unwraps an rc-1 reference.
     * Per program, so a program without them pays nothing; the stdlib is lowered with the program, so its bodies follow.
     */
    public static bool $refCells = false;
    /**
     * Typed properties a reference is taken to (references-m6-plan §10), `"Class::prop"` for every class sharing the
     * slot → its source record symbol ('' until emitted): their slots hold cells (a REF cell once referenced), and the
     * program's reference boxes carry type sources. Set by {@see Lower} (`trefScan`).
     * @var array<string, string>
     */
    public static array $tref = [];

    /**
     * By-ref functions that return a property or element slot by reference: the box they hand out is the slot's, which
     * holds a cell, so every caller reads it as one. Set by {@see Lower} (`trefScan`).
     * @var array<string, bool>
     */
    public static array $cellRet = [];
    /** NBE_TIME: microseconds spent in Lower (MIR → LIR, runtime roots, class functions) */
    private static int $lowerUs = 0;

    public static function build(Module $module): self
    {
        ObjectRuntime::$poison = \getenv('NBE_POOL_POISON') === '1';
        self::$check = \getenv('NBE_CHECK') === '1';
        ClassTable::widenNarrowSlots($module);
        ClassTable::grantInitMaps($module);
        \Compile\Mir\DynPropBags::grant($module);
        MirFixups::run($module);
        Lower::eraseCallables($module);
        $fns = Lower::reachable($module);
        self::$refCells = $module->hasRefCells || self::refForms($fns) || Lower::dynRefUsed($fns);
        $dump = (string)\getenv('NBE_MIR');
        if ($dump !== '') {
            // debug: the final MIR of every reachable function whose name contains $dump (`|` separates several; debugging.md)
            foreach ($fns as $fd) {
                foreach (\explode('|', $dump) as $want) {
                    if ($want !== '' && \str_contains($fd->name, $want)) {
                        \fwrite(\STDERR, \Compile\Mir\Dump::fn($fd) . "\n");
                        break;
                    }
                }
            }
        }
        $rt = new Runtime();
        $lower = new Lower($fns, $module);
        $lower->useExceptions($rt);
        $rt->shutdown = $lower->shutdownSym();
        $rt->exitUsed = Lower::$exitUsed;
        $lower->useTrace($module);
        /** @var LirFunc[] $lirs */
        $lirs = [];
        $tl = \hrtime(true);
        foreach ($fns as $fd) {
            if (isset(Lower::$refusals[$fd->name])) {
                continue;
            }
            try {
                $lf = $lower->lowerFunction($fd);
                CellVerify::check($lf);
            } catch (\RuntimeException | \LogicException $e) {
                // NBE_REFUSE_ALL: note the refusal, lower the next function (debugging.md)
                if (!Lower::refused($fd->name, ($e instanceof \LogicException ? 'native: ' . $fd->name . ': LogicException ' : '') . $e->getMessage())) {
                    throw $e;
                }
                continue;
            }
            if ($fd->name !== '__main') {
                // (`__main` stays live: staticInits prepends to it)
                self::park($lf);
            }
            $lower->releaseMir($fd);
            $lirs[] = $lf;
        }
        if (\Compile\Stats::reporting()) {
            $ops = 0;
            $cv = 0;
            $bytes = 0;
            $nb = 0;
            foreach ($lirs as $lf) {
                $cv += \count($lf->cellVregs);
                $nb += \count($lf->blocks);
                $ops += Inline::size($lf);
                $bytes += \strlen((string)$lf->parked);
            }
            \Compile\Stats::line('native lowered: ' . (string)\count($lirs) . ' functions, ' . (string)$ops . ' ops, ' . (string)$nb . ' blocks, ' . (string)$cv . ' cell vregs, '
                . (string)\intdiv($bytes, 1 << 20) . ' MB parked');
        }
        if (Lower::$refusals !== []) {
            \fwrite(\STDERR, Lower::refusalReport());
            throw new \RuntimeException('native: ' . (string)\count(Lower::$refusals) . ' functions refused (NBE_REFUSE_ALL)');
        }
        foreach (Lower::$dead as $name) {
            $sb = new LirBuilder(Lower::symbol($name));
            $sb->trap();
            $sb->ret();
            $lirs[] = $sb->f;
        }
        $lower->staticInits($lirs);
        $rt->functions(Lower::runtimeRoots($lirs));
        foreach ($lower->raiseFunctions() as $rf) {
            $lirs[] = $rf;
        }
        foreach ($lower->lateFunctions() as $lf) {
            $lirs[] = $lf;
        }
        foreach ($lower->ccTrampolines() as $lf) {
            $lirs[] = $lf;
        }
        /** @var string[] $drops */
        $drops = [];
        foreach ($lower->classFunctions() as $cf) {
            $lirs[] = $cf;
            $drops[] = $cf->symbol;
        }
        $rt->setDropTargets(\implode(',', $drops));
        // the helpers the late functions (generator resume bodies, raise / class functions) reach set their needs too
        $rt->functions(Lower::runtimeRoots($lirs));
        if ($rt->needsCname) {
            $lirs[] = $lower->cnameFunction();
        }
        if ($rt->needsOcmp) {
            $lirs[] = $lower->ocmpFunction();
            $lirs[] = $lower->ocmpGuardFunction();
        }
        if ($rt->needsTostr) {
            $lirs[] = $lower->tostrFunction();
        }
        Inline::$trace = \getenv('NBE_INLINE_TRACE') === '1';
        $knobs = \getenv('NBE_INLINE');
        if (\is_string($knobs) && $knobs !== '') {
            $k = \explode(',', $knobs);
            Inline::$always = (int)$k[0];
            Inline::$loopMax = (int)($k[1] ?? Inline::$loopMax);
            Inline::$single = (int)($k[2] ?? Inline::$single);
        }
        $rt->throwables = $lower->throwableNames();
        $rt->handlers = \implode(',', \array_keys($lower->handlers));
        $rt->messageOffset = $lower->messageOffset();
        self::$lowerUs = \intdiv(\hrtime(true) - $tl, 1000);
        // every body is lowered: the MIR is garbage before optimization and selection grow the LIR
        $void = \Compile\Mir\Type::void();
        foreach ($module->functions as $fd) {
            $fd->body = new \Compile\Mir\Block([], $void);
            $fd->ownStmtNodes = [];
            $fd->ownStmtDrops = [];
        }
        $fns = [];
        // what the program needs of the lowering, taken now: the lowering (its class table, callees, per-function state)
        // and the front end's function and class tables are garbage before optimization and selection grow the LIR
        $names = $lower->debugNames();
        /** @var string[] $libs */
        $libs = [];
        foreach ($lower->ffiLibs as $l => $_) {
            $libs[] = (string)$l;
        }
        $data = $lower->data;
        $ptrData = $lower->ptrData;
        $relocs = $lower->relocs;
        $rwData = $lower->rwData;
        unset($lower);
        $unit = $module->sourceFile;
        $module->functions = [];
        $module->classes = [];
        \Compile\Stats::line('native MIR released');
        $p = self::link($lirs, $rt, $data, \getenv('NBE_EH_ASSERT') === '1', $ptrData, $relocs, $rwData);
        $p->debug->names = $names;
        $p->debug->unit = $unit;
        $p->libs = $libs;
        return $p;
    }

    /**
     * Park a lowered body until {@see link} reaches it in inline order: the full LIR is held as {@see PartCache::encodeLir}
     * text (a tenth of the objects' memory), the blocks keep the skeleton the whole-program passes read before that —
     * every call, `adr`, `setexc` / `takeexc` and terminator, the op after each call and before each `chkexc` (so
     * EhVerify's leaves / check / strip / tolerate and the inliner's call graph, references, hot blocks see exactly
     * what the full body has), each block's full size in {@see LirBlock::$w}.
     */
    private static function park(LirFunc $f): void
    {
        $f->parked = PartCache::encodeLir($f);
        foreach ($f->blocks as $b) {
            $ops = $b->ops;
            $n = \count($ops);
            /** @var list<LirOp> $keep */
            $keep = [];
            $h = 0;
            $w = 0;
            for ($i = 0; $i < $n; $i++) {
                $o = $ops[$i];
                $term = $o->isTerminator();
                if ($o->op !== 'param' && !$term) {
                    $w++;
                }
                if ($term || $o->isCall() || $o->op === 'adr' || $o->op === 'setexc' || $o->op === 'takeexc'
                    || ($i + 1 < $n && $ops[$i + 1]->op === 'chkexc') || ($i > 0 && $ops[$i - 1]->isCall())) {
                    $so = self::skelOp($o);
                    $keep[] = $so;
                    $h = ($h * 31337 + \spl_object_id($so)) % 2147483647;
                }
            }
            // blocks of the same shape share one list, found by a hash of its (shared) ops' identities — a key string
            // per shape cost as much as the lists; a store into one (EhVerify::strip) separates it. (Compared op by op:
            // `===` on two arrays compares the arrays.)
            if (!isset(self::$skelLists[$h])) {
                self::$skelLists[$h] = $keep;
            } else {
                $nk = \count($keep);
                $same = \count(self::$skelLists[$h]) === $nk;
                for ($j = 0; $same && $j < $nk; $j++) {
                    $same = self::$skelLists[$h][$j] === $keep[$j];
                }
                if ($same) {
                    $keep = self::$skelLists[$h];
                }
            }
            $b->ops = $keep;
            $b->w = $w;
        }
    }

    /** @var array<string, LirOp> the shared skeleton ops but terminators ({@see skelOp}), for one link */
    private static array $skel = [];
    /** @var array<int, LirOp> the shared skeleton terminators by {@see skelOp}'s packed key, for one link */
    private static array $skelTerm = [];
    /** @var array<int, list<LirOp>> the shared skeleton op lists by {@see park}'s hash, for one link */
    private static array $skelLists = [];
    /** A terminator's op, packed into its sharing key */
    private const TERMS = ['br' => 1, 'cbr' => 2, 'ret' => 3, 'trap' => 4, 'chkexc' => 5, 'ovf' => 6];
    /** A terminator's condition, packed into its sharing key */
    private const CONDS = ['' => 0, 'eq' => 1, 'ne' => 2, 'hs' => 3, 'lo' => 4, 'mi' => 5, 'pl' => 6, 'vs' => 7, 'vc' => 8,
        'hi' => 9, 'ls' => 10, 'ge' => 11, 'lt' => 12, 'gt' => 13, 'le' => 14];

    /**
     * `$o` as the skeleton keeps it: what the passes over a parked body read — a call's symbol, argument count and
     * variadic start, an `adr`'s symbol, a `setexc`'s cond, any op's name, a terminator's targets — and nothing per
     * site, so one shared op stands for every call of a helper with as many arguments (most of the program's ops),
     * and one for every `br` to the same block id.
     */
    private static function skelOp(LirOp $o): LirOp
    {
        if ($o->isTerminator()) {
            // (an int key: a terminator's targets are nearly unique per block, so a key string each was as big as the op)
            $t = self::TERMS[$o->op];
            $c = self::CONDS[$o->cond] ?? -1;
            if ($c < 0 || $o->t1 + 1 >= (1 << 26) || $o->t2 + 1 >= (1 << 26)) {
                return new LirOp($o->op, -1, [], 0, false, '', $o->cond, $o->t1, $o->t2);
            }
            $tk = $t | ($c << 3) | (($o->t1 + 1) << 8) | (($o->t2 + 1) << 34);
            if (!isset(self::$skelTerm[$tk])) {
                self::$skelTerm[$tk] = new LirOp($o->op, -1, [], 0, false, '', $o->cond, $o->t1, $o->t2);
            }
            return self::$skelTerm[$tk];
        }
        $k = $o->op . "\x1f" . $o->sym . "\x1f" . $o->cond . "\x1f" . (string)($o->isCall() ? \count($o->srcs) : 0)
            . "\x1f" . ($o->hasImm ? (string)$o->imm : '');
        if (!isset(self::$skel[$k])) {
            $n = $o->isCall() ? \count($o->srcs) : 0;
            /** @var list<int> $srcs */
            $srcs = [];
            for ($i = 0; $i < $n; $i++) {
                $srcs[] = 0;
            }
            self::$skel[$k] = new LirOp($o->op, -1, $srcs, $o->hasImm ? $o->imm : 0, $o->hasImm, $o->sym, $o->cond);
        }
        return self::$skel[$k];
    }

    /**
     * The full body of parked `$f` back, with what {@see link} did to its skeleton replayed: tolerate (a cleanup
     * function) and strip over `$leaves0` (the answer they read), then NBE_EH_ASSERT's checks over `$assert`.
     * @param array<string, bool> $leaves0
     * @param ?array<string, bool> $assert
     * @param array<string, string> $data
     */
    private static function unpark(LirFunc $f, array $leaves0, ?array $assert, array &$data): void
    {
        $s = (string)$f->parked;
        $f->parked = null;
        PartCache::decodeLir($s, $f);
        if (self::cleanup($f->symbol)) {
            EhVerify::tolerate($f, $leaves0);
        }
        EhVerify::strip($f, $leaves0);
        if ($assert !== null) {
            EhVerify::assertNothrow($f, $assert, $data);
        }
    }

    /**
     * Does any of `$fns` store a reference into an element ({@see $refCells}) beyond what `Module::$hasRefCells` says?
     * @param \Compile\Mir\FunctionDef[] $fns
     */
    private static function refForms(array $fns): bool
    {
        /** @var \Compile\Mir\Node[] $stack */
        $stack = [];
        foreach ($fns as $fd) {
            if ($fd->isGenerator && $fd->returnsByRef) {
                // a by-ref generator yields REF cells
                return true;
            }
            $stack[] = $fd->body;
        }
        while ($stack !== []) {
            $n = \array_pop($stack);
            if ($n instanceof \Compile\Mir\RefCell_ || ($n instanceof \Compile\Mir\Foreach_ && $n->bindRef)
                || ($n instanceof \Compile\Mir\RefAddr_ && !($n->lvalue instanceof \Compile\Mir\StaticProp_))) {
                return true;
            }
            foreach ($n->children() as $c) {
                $stack[] = $c;
            }
        }
        return false;
    }

    /**
     * Runtime helpers, EhVerify, optimization, selection for lowered functions `$lirs`.
     * `$assert` (NBE_EH_ASSERT=1): trap when x28 is set after a call judged nothrow.
     * @param LirFunc[] $lirs
     * @param array<string, string> $data
     * @param array<string, string> $ptrData
     * @param array<string, array<int, string>> $relocs
     * @param array<string, string> $rwData
     */
    public static function link(array $lirs, Runtime $rt, array $data, bool $assert = false, array $ptrData = [], array $relocs = [], array $rwData = []): self
    {
        $p = new self();
        /** @var array<string, bool> $have */
        $have = [];
        foreach ($rt->functions(\array_merge(Lower::runtimeRoots($lirs), [StdRuntime::START])) as $rf) {
            $lirs[] = $rf;
            $have[$rf->symbol] = true;
        }
        /** @var array<string, string> $ctData */
        $ctData = [];
        /** @var array<string, int> $ctBss */
        $ctBss = [];
        if (CrashTrace::$on) {
            foreach (CrashTrace::functions(isset($rt->bss[ObjectRuntime::BT]), $ctData, $ctBss) as $cf) {
                $lirs[] = $cf;
            }
        }
        $leaves = EhVerify::leaves($lirs);
        /** @var array<string, bool> $tolerant */
        $tolerant = [];
        foreach ($lirs as $lf) {
            if (self::cleanup($lf->symbol) && EhVerify::tolerate($lf, $leaves)) {
                $tolerant[$lf->symbol] = true;
            }
            EhVerify::strip($lf, $leaves);
        }
        // what a parked body replays when its turn comes ({@see unpark})
        $leaves0 = $leaves;
        $exc = $assert || $rt->fibers || self::raises($lirs);
        if ($exc) {
            foreach ($rt->functions([Runtime::UNCAUGHT]) as $rf) {
                if (!isset($have[$rf->symbol])) {
                    $lirs[] = $rf;
                    $leaves[$rf->symbol] = false;
                }
            }
        }
        EhVerify::check($lirs);
        if ($assert) {
            foreach ($lirs as $lf) {
                if (!isset($tolerant[$lf->symbol]) && $lf->parked === null) {
                    EhVerify::assertNothrow($lf, $leaves, $p->assertData);
                }
            }
        }
        foreach ($lirs as $lf) {
            // before inlining drops the callees: an inlined frame names its own file (none for a stdlib body)
            if ($lf->file !== '') {
                $p->debug->files[$lf->symbol] = $lf->file;
            }
        }
        $inl = new Inline($lirs, $leaves, $relocs);
        self::$skel = [];
        self::$skelTerm = [];
        self::$skelLists = [];
        $inline = !isset(Optimize::$off['inline']);
        $time = \getenv('NBE_TIME') === '1';
        /** @var array<string, int> $us phase → microseconds (NBE_TIME=1) */
        $us = ['lower' => self::$lowerUs, 'inline' => 0, 'opt' => 0, 'regalloc' => 0, 'isel' => 0, 'cache' => 0];
        /** @var array<string, int> $cat category (user / lib / rt) → microseconds of inline + opt + regalloc + isel */
        $cat = ['user' => 0, 'lib' => 0, 'rt' => 0];
        $cache = Inline::$trace ? null : PartCache::open();
        self::$openCache = $cache;
        /** @var array<string, string> $keys symbol → cache key */
        $keys = [];
        /** @var array<string, string> $sel symbol → machine code of a cache hit, encoded */
        $sel = [];
        /** @var array<string, int[]> $put symbol → [budget spent, lo, hi] of a miss, whose entry is written after selection */
        $put = [];
        /** @var array<string, int[]> $budgets the same, of a hit */
        $budgets = [];
        /** @var array<string, CodePiece> $early symbol → machine code of a function selected as soon as it was optimized */
        $early = [];
        /** @var array<string, string[]> $refs symbol → the functions and data an early-selected function references ({@see live}) */
        $refs = [];
        // (before the inline loop: a function no caller can inline is encoded as soon as it is selected)
        $p->text = self::$keepInsts ? null : new Text();
        foreach ($inl->order() as $lf) {
            $t0 = \hrtime(true);
            if ($lf->parked !== null) {
                self::unpark($lf, $leaves0, $assert && !isset($tolerant[$lf->symbol]) ? $leaves : null, $p->assertData);
            }
            $takes = $inline && $inl->takes($lf);
            if ($cache !== null) {
                $k = $cache->key(PartCache::encodeLir($lf), ($takes ? 'T' : 'N') . $inl->calleeState($lf, $keys, $takes));
                $keys[$lf->symbol] = $k;
                $hit = $cache->get($k);
                // a stub replays only where no call site of this program could inline the body
                if ($hit !== null && $hit[3] < 0 && $inl->inlinable($lf->symbol, -$hit[3])) {
                    $cache->hits--;
                    $cache->misses++;
                    $hit = null;
                }
                if ($hit !== null && (!$takes || $inl->charge($hit[0], $hit[1], $hit[2]))) {
                    PartCache::decodeLir($hit[4], $lf);
                    $sel[$lf->symbol] = $hit[5];
                    $budgets[$lf->symbol] = [$hit[0], $hit[1], $hit[2]];
                    $inl->done($lf, \abs($hit[3]));
                    $us['cache'] += \intdiv(\hrtime(true) - $t0, 1000);
                    continue;
                }
                $us['cache'] += \intdiv(\hrtime(true) - $t0, 1000);
                $t0 = \hrtime(true);
            }
            if ($inline && $inl->into($lf)) {
                EhVerify::check([$lf], $leaves);
            }
            $t1 = \hrtime(true);
            Optimize::run($lf);
            $t2 = \hrtime(true);
            $inl->done($lf);
            if ($cache !== null) {
                $put[$lf->symbol] = $inline ? [$inl->grown, $inl->lo, $inl->hi] : [0, 0, \PHP_INT_MAX];
            }
            $us['inline'] += \intdiv($t1 - $t0 + \hrtime(true) - $t2, 1000);
            $us['opt'] += \intdiv($t2 - $t1, 1000);
            if ($time) {
                self::slow($lf, 'inline+opt', \hrtime(true) - $t0);
            }
            $cat[self::category($lf)] += \intdiv(\hrtime(true) - $t0, 1000);
            if ($p->text !== null && self::$jobs <= 1 && !$inl->inlinable($lf->symbol, Inline::size($lf))) {
                // no caller can inline it: selected now (selection depends on the function alone), its LIR released;
                // what it references is kept for the liveness walk
                $refs[$lf->symbol] = self::references($lf);
                $early[$lf->symbol] = $p->text->piece($lf->symbol, self::relaxed(self::select($lf, $inl, $cache, $keys, $put, $us, $cat)));
                $lf->blocks = [];
            }
        }
        if (\Compile\Stats::reporting()) {
            $ops = 0;
            foreach ($lirs as $lf) {
                foreach ($lf->blocks as $lb) {
                    $ops += \count($lb->ops);
                }
            }
            \Compile\Stats::line('native optimized: ' . (string)$ops . ' ops');
        }
        if ($inline) {
            $all = $lirs;
            $lirs = self::live($lirs, $relocs, $refs);
            if ($cache !== null) {
                // a function inlined everywhere is never selected: its entry holds the optimized LIR alone
                /** @var array<string, bool> $kept */
                $kept = [];
                foreach ($lirs as $lf) {
                    $kept[$lf->symbol] = true;
                }
                foreach ($all as $lf) {
                    if (!isset($kept[$lf->symbol]) && isset($put[$lf->symbol]) && !isset($early[$lf->symbol])) {
                        self::queueEntry($lf, self::entryBlock($lf), null, $keys[$lf->symbol], $put[$lf->symbol], $inl);
                    }
                    if (!isset($kept[$lf->symbol])) {
                        // inlined everywhere: its body is garbage now
                        $lf->blocks = [];
                    }
                }
                unset($all);
            }
        }
        /** @var LirFunc[] $todo the functions to select: no cache hit, or a hit that holds no machine code */
        $todo = [];
        foreach ($lirs as $lf) {
            if ($lf->file !== '') {
                $p->debug->files[$lf->symbol] = $lf->file;
            }
            if ($lf->scopes !== []) {
                $p->debug->scopes[$lf->symbol] = $lf->scopes;
            }
            if (!isset($early[$lf->symbol]) && ($sel[$lf->symbol] ?? PartCache::UNSELECTED) === PartCache::UNSELECTED) {
                if (isset($sel[$lf->symbol])) {
                    // selected now; its entry gains the machine code (same key, same budget range)
                    unset($sel[$lf->symbol]);
                    $put[$lf->symbol] = $budgets[$lf->symbol];
                }
                $todo[] = $lf;
            }
        }
        $t0 = \hrtime(true);
        /** @var array<string, string> $done symbol → machine code a worker selected, encoded */
        $done = self::$jobs > 1 ? self::selectParallel($todo, $inl, $cache, $keys, $put) : [];
        $us['isel'] += \intdiv(\hrtime(true) - $t0, 1000);
        unset($todo);
        // layout order: each function selected (or decoded) and streamed into the text, its LIR released after
        foreach ($lirs as $lf) {
            $sym = $lf->symbol;
            if (isset($sel[$sym])) {
                $t0 = \hrtime(true);
                $insts = PartCache::decodeInsts($sel[$sym]);
                unset($sel[$sym]);
                $us['cache'] += \intdiv(\hrtime(true) - $t0, 1000);
            } elseif (isset($done[$sym])) {
                $insts = PartCache::decodeInsts($done[$sym]);
                unset($done[$sym]);
            } elseif (isset($early[$sym]) && $p->text !== null) {
                $p->text->put($sym, $early[$sym]);
                unset($early[$sym]);
                continue;
            } else {
                $insts = self::select($lf, $inl, $cache, $keys, $put, $us, $cat);
            }
            $lf->blocks = [];
            self::emitCode($p, $sym, $insts);
        }
        unset($lirs);
        \Compile\Stats::line('native selected');
        if ($cache !== null) {
            self::writeEntries($cache, \count(self::$pending) > 16);
        }
        if ($cache !== null) {
            $line = 'native cache: ' . (string)$cache->hits . ' hits, ' . (string)$cache->misses . ' misses, '
                . (string)\intdiv($cache->bytesIn, 1024) . ' KB read, ' . (string)\intdiv($cache->bytesOut, 1024) . ' KB written';
            \Compile\Stats::line($line);
            if ($time) {
                \fwrite(\STDERR, $line . "\n");
            }
        }
        if ($time) {
            $line = 'native time (us):';
            foreach ($us as $k => $v) {
                $line .= ' ' . $k . '=' . (string)$v;
            }
            foreach ($cat as $k => $v) {
                $line .= ' ' . $k . '=' . (string)$v;
            }
            \fwrite(\STDERR, $line . "\n");
        }
        $init = StdRuntime::START;
        self::emitCode($p, 'main', Target::$x64 ? X64\Isel::mainStub($exc, $init) : Arm64\Isel::mainStub($exc, $init));
        if ($rt->fibers) {
            foreach (FiberRuntime::code() as $sym => $code) {
                self::emitCode($p, (string)$sym, $code);
            }
        }
        $p->data = $data + $p->assertData;
        foreach ($rt->data as $k => $v) {
            $p->data[$k] = $v;
        }
        $p->bss = $rt->bss + $ctBss;
        foreach ($ctData as $k => $v) {
            $p->data[$k] = $v;
        }
        $p->ptrData = $ptrData;
        $p->relocs = $relocs;
        $p->rwData = $rwData;
        if ($p->text !== null) {
            $p->instCount = $p->text->insts;
        } else {
            foreach ($p->functions as $insts) {
                foreach ($insts as $in) {
                    $p->instCount += $in->op === 'label' || $in->op === 'note' || $in->isMark() ? 0 : 1;
                }
            }
        }
        return $p;
    }

    /** One function's machine code into the program: streamed into the text, or kept ({@see $keepInsts}). @param Inst[] $insts */
    private static function emitCode(self $p, string $sym, array $insts): void
    {
        $insts = self::relaxed($insts);
        if ($p->text !== null) {
            $p->text->add($sym, $insts);
        } else {
            $p->functions[$sym] = $insts;
        }
    }

    /** `$insts` with every arm64 branch in range ({@see Arm64\Encoder::relax}). @param Inst[] $insts @return Inst[] */
    private static function relaxed(array $insts): array
    {
        return Target::$x64 ? $insts : Arm64\Encoder::relax($insts);
    }

    /** `-j N` (N > 1): processes that select the functions without a cache hit (cache.md §4) */
    public static int $jobs = 1;
    /** @var array<int, array{string, int[], int, string, string}> cache entries to write, encoded: key, budget, size (negative: a stub), LIR, machine code */
    private static array $pending = [];
    /** pid of the process writing the cache entries ({@see writeEntries}), 0 when none */
    private static int $writer = 0;

    /**
     * Write the pending cache entries. `$detach` (more than a handful): in a forked process, which encodes and
     * writes them while this one writes the object and links; {@see finish} waits for it, so a compile that
     * returned left a complete cache. Otherwise (and in `-j` workers, already parallel) in this process.
     */
    private static function writeEntries(PartCache $cache, bool $detach): void
    {
        if (self::$pending === []) {
            return;
        }
        $pid = $detach ? \pcntl_fork() : -1;
        if ($pid > 0) {
            self::$writer = $pid;
            self::$pending = [];
            return;
        }
        foreach (self::$pending as [$key, $budget, $size, $lir, $insts]) {
            $cache->put($key, $budget, $size, $lir, $insts);
        }
        self::$pending = [];
        if ($pid === 0) {
            \Runtime\Libc\sys_exit_raw(0);
        }
    }

    /**
     * Queue `$lf`'s cache entry, encoded now so the function's LIR and machine code can be released: its entry block's
     * optimized ops (`$entry`'s: the range scan reorders them), machine code `$insts` (null: inlined everywhere, never selected).
     * @param ?Inst[] $insts
     * @param int[] $budget
     */
    private static function queueEntry(LirFunc $lf, LirBlock $entry, ?array $insts, string $key, array $budget, Inline $inl): void
    {
        /** @var LirOp[] $now */
        $now = [];
        if ($lf->blocks !== []) {
            $now = $lf->blocks[0]->ops;
            $lf->blocks[0]->ops = $entry->ops;
        }
        $size = Inline::size($lf);
        $full = $insts === null || $inl->inlinable($lf->symbol, $size);
        self::$pending[] = [$key, $budget, $full ? $size : -$size, $full ? PartCache::encodeLir($lf) : PartCache::encodeStub($lf),
            $insts === null ? PartCache::UNSELECTED : PartCache::encodeInsts($insts)];
        if ($lf->blocks !== []) {
            $lf->blocks[0]->ops = $now;
        }
        if (\count(self::$pending) >= self::FLUSH_ENTRIES && self::$openCache !== null) {
            // a big program's queue of encoded entries is itself gigabytes: written as it fills
            self::writeEntries(self::$openCache, false);
        }
    }

    /**
     * A copy of the entry block's ops (none for a released body), held in a block: an array would travel as a method
     * parameter, which takes every call site's element type and erased `LirBlock::$ops` ({@see LirBlock::$ops}). (Not
     * `$lf->blocks[0]->ops ?? []` either: the front end types that chain a cell.)
     */
    private static function entryBlock(LirFunc $lf): LirBlock
    {
        $b = new LirBlock(0);
        if ($lf->blocks !== []) {
            $b->ops = $lf->blocks[0]->ops;
        }
        return $b;
    }

    /** Queued cache entries past which {@see queueEntry} writes them at once */
    private const FLUSH_ENTRIES = 1024;
    /** The compile cache of the link in progress ({@see queueEntry}) */
    private static ?PartCache $openCache = null;

    /** Wait for the cache writer of the last compile ({@see writeEntries}). */
    public static function finish(): void
    {
        if (self::$writer > 0) {
            $st = 0;
            \pcntl_waitpid(self::$writer, $st);
            self::$writer = 0;
        }
    }
    private static ?Arm64\Isel $isel = null;
    private static ?X64\Isel $xsel = null;

    /**
     * Range scan and selection of one function; a miss with a cache key writes its entry (the optimized LIR, encoded
     * before the range scan reorders the entry block's params, and the machine code).
     * @param array<string, string> $keys
     * @param array<string, int[]> $put
     * @param array<string, int> $us
     * @param array<string, int> $cat
     * @return Inst[]
     */
    private static function select(LirFunc $lf, Inline $inl, ?PartCache $cache, array $keys, array $put, array &$us, array &$cat): array
    {
        // the range scan moves the entry block's params to its front: the entry keeps the ops as optimized
        $entry = self::entryBlock($lf);
        $t0 = \hrtime(true);
        $ra = RangeScan::run($lf);
        $t1 = \hrtime(true);
        try {
            $insts = Target::$x64 ? (self::$xsel ??= new X64\Isel())->select($lf, $ra) : (self::$isel ??= new Arm64\Isel())->select($lf, $ra);
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . ' (in function `' . $lf->symbol . '`)');
        }
        $us['regalloc'] += \intdiv($t1 - $t0, 1000);
        $us['isel'] += \intdiv(\hrtime(true) - $t1, 1000);
        self::slow($lf, 'regalloc ' . (string)\intdiv($t1 - $t0, 1000000) . ' ms, isel', \hrtime(true) - $t1);
        $cat[self::category($lf)] += \intdiv(\hrtime(true) - $t0, 1000);
        if ($cache !== null && isset($put[$lf->symbol])) {
            self::queueEntry($lf, $entry, $insts, $keys[$lf->symbol], $put[$lf->symbol], $inl);
        }
        return $insts;
    }

    /**
     * Selection of `$todo` by {@see $jobs} forked workers, the functions dealt largest first to the least loaded
     * worker. Each writes its machine code to a file the parent reads back; selection depends on the function alone,
     * so the bytes do not depend on who selected them. A function a worker did not return (it failed) is left to
     * the caller, which selects it in process and so reports the same error.
     * @param LirFunc[] $todo
     * @param array<string, string> $keys
     * @param array<string, int[]> $put
     * @return array<string, string> symbol → machine code, encoded
     */
    /** NBE_TIME: a function whose phase took over a second, with its size (a huge body is a compile-time and memory hazard) */
    private static function slow(LirFunc $lf, string $what, int $ns): void
    {
        if ($ns < 1000000000 || \getenv('NBE_TIME') !== '1') {
            return;
        }
        $ops = 0;
        foreach ($lf->blocks as $b) {
            $ops += \count($b->ops);
        }
        \fwrite(\STDERR, 'native slow: ' . $lf->symbol . ' ' . $what . ' ' . (string)\intdiv($ns, 1000000) . ' ms (' . (string)$ops . ' ops, '
            . (string)\count($lf->blocks) . ' blocks, ' . (string)$lf->nextVreg . " vregs)\n");
    }

    private static function selectParallel(array $todo, Inline $inl, ?PartCache $cache, array $keys, array $put): array
    {
        /** @var array<string, string> $out */
        $out = [];
        /** @var array<int, int> $size index in $todo → op count */
        $size = [];
        $total = 0;
        foreach ($todo as $i => $lf) {
            $size[$i] = Inline::size($lf);
            $total += $size[$i];
        }
        $n = \min(self::$jobs, \count($todo));
        // ponytail: fixed cutoff. Measured (cache.md §4): -j 4 gains from ~60k machine instructions, is neutral at ~37k,
        // and below ~20k the fork of the compiler costs more than the selection it spreads
        if ($n < 2 || $total < 20000) {
            return $out;
        }
        \arsort($size);
        /** @var array<int, int[]> $share worker → indexes in $todo */
        $share = [];
        /** @var int[] $load */
        $load = \array_fill(0, $n, 0);
        foreach ($size as $i => $sz) {
            $w = 0;
            for ($j = 1; $j < $n; $j++) {
                if ($load[$j] < $load[$w]) {
                    $w = $j;
                }
            }
            $share[$w][] = $i;
            $load[$w] += $sz + 20;
        }
        $base = \sys_get_temp_dir() . '/nbe-sel-' . (string)\getmypid() . '-';
        /** @var array<int, int> $pids worker → pid */
        $pids = [];
        for ($w = 0; $w < $n; $w++) {
            $pid = \pcntl_fork();
            if ($pid === 0) {
                // the parent writes what it queued before the fork; this worker writes what it selects
                self::$pending = [];
                $res = '';
                /** @var array<string, int> $us */
                $us = ['regalloc' => 0, 'isel' => 0];
                /** @var array<string, int> $cat */
                $cat = ['user' => 0, 'lib' => 0, 'rt' => 0];
                try {
                    foreach ($share[$w] ?? [] as $i) {
                        $lf = $todo[$i];
                        $res .= $lf->symbol . "\x1d" . PartCache::encodeInsts(self::select($lf, $inl, $cache, $keys, $put, $us, $cat)) . "\x1e";
                        $lf->blocks = [];
                    }
                    if ($cache !== null) {
                        self::writeEntries($cache, false);
                    }
                } catch (\Throwable $e) {
                    // the parent selects what is missing and reports the error itself
                }
                \file_put_contents($base . (string)$w, $res);
                \Runtime\Libc\sys_exit_raw(0);
            }
            $pids[$w] = $pid;
        }
        foreach ($pids as $w => $pid) {
            $st = 0;
            if ($pid > 0) {
                \pcntl_waitpid($pid, $st);
            }
            $f = $base . (string)$w;
            $res = @\file_get_contents($f);
            @\unlink($f);
            if (!\is_string($res) || $res === '') {
                continue;
            }
            foreach (\explode("\x1e", \substr($res, 0, -1)) as $rec) {
                $cut = \strpos($rec, "\x1d");
                if ($cut !== false) {
                    $out[\substr($rec, 0, $cut)] = \substr($rec, $cut + 1);
                }
            }
        }
        return $out;
    }

    /** NBE_TIME's split: generated runtime helpers, stdlib / prelude / other generated code, the program's own functions */
    private static function category(LirFunc $lf): string
    {
        if (\str_starts_with($lf->symbol, '__nrt_') || \str_starts_with($lf->symbol, 'nrt_')) {
            return 'rt';
        }
        return $lf->file === '' ? 'lib' : 'user';
    }

    /**
     * Runtime helpers and drop fns release what they hold and carry on: a destructor that throws inside one
     * leaves the exception pending while the rest is still freed ({@see EhVerify::tolerate}). A raise helper
     * `nrt_new_*` too: its constructor stores into a fresh object, whose old slots hold nothing to destroy.
     */
    private static function cleanup(string $sym): bool
    {
        return \str_starts_with($sym, '__nrt_') || \str_starts_with($sym, 'nrt_drop_') || \str_starts_with($sym, 'nrt_new_')
            || $sym === 'nrt_oview' || $sym === 'nrt_hview' || $sym === 'nrt_carr';
    }

    /**
     * The functions still referenced once inlining is done (inliner.md §2.6): reachable from `main`'s callees
     * and every data relocation (descriptors, drop fns, shape tables) through `call` / `calli` / `adr` symbols.
     * Layout order is kept.
     * @param LirFunc[] $lirs
     * @param array<string, array<int, string>> $relocs
     * @return LirFunc[]
     */
    private static function live(array $lirs, array $relocs, array $refs = []): array
    {
        /** @var array<string, LirFunc> $by */
        $by = [];
        foreach ($lirs as $lf) {
            $by[$lf->symbol] = $lf;
        }
        /** @var string[] $work */
        $work = [Lower::symbol('__main'), Runtime::FLUSH, Runtime::UNCAUGHT, CrashTrace::INIT, StdRuntime::START];
        foreach ($relocs as $at) {
            foreach ($at as $s) {
                $work[] = $s;
            }
        }
        /** @var array<string, bool> $live */
        $live = [];
        while (\count($work) > 0) {
            $s = \array_pop($work);
            if (isset($live[$s]) || !isset($by[$s])) {
                continue;
            }
            $live[$s] = true;
            foreach ($refs[$s] ?? [] as $r) {
                $work[] = $r;
            }
            foreach ($by[$s]->blocks as $b) {
                foreach ($b->ops as $op) {
                    if ($op->op === 'adr') {
                        $work[] = $op->sym;
                    } else {
                        foreach (Inline::callees($op) as $c) {
                            $work[] = $c;
                        }
                    }
                }
            }
        }
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($lirs as $lf) {
            if (isset($live[$lf->symbol])) {
                $out[] = $lf;
            }
        }
        return $out;
    }

    /** The functions and data `$lf` names ({@see live}). @return string[] */
    private static function references(LirFunc $lf): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        foreach ($lf->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'adr') {
                    $out[$op->sym] = true;
                } else {
                    foreach (Inline::callees($op) as $c) {
                        $out[$c] = true;
                    }
                }
            }
        }
        return \array_keys($out);
    }

    /**
     * Does any function set or test the pending-exception register? Then `main` guards x28 and
     * `__nrt_uncaught` is linked. Raise sites are lowered into the user functions, never a helper alone.
     * @param LirFunc[] $lirs
     */
    private static function raises(array $lirs): bool
    {
        foreach ($lirs as $f) {
            foreach ($f->blocks as $b) {
                foreach ($b->ops as $op) {
                    if ($op->op === 'chkexc' || $op->op === 'setexc') {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
