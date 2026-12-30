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
    /** @var string[] the C symbols its `#[Ffi\Weak]` bindings reference: ld64 wants `-U` for one no library has */
    public array $weak = [];
    /** @var array<string, string> NBE_EH_ASSERT messages, data symbol → bytes */
    public array $assertData = [];
    /** Names, files and inline scopes for the symbol table, DWARF and the crash trace (docs/design/native/debuginfo.md) */
    public Debug $debug;
    /** @var list<string> objects mode (docs/design/native/object-chunks.md): the chunk objects, linked after the program object in this order */
    public array $objectPaths = [];
    /** objects mode: every function of every object in link order, size and marks only: the crash table's input */
    public ?Text $index = null;
    /** @var array<string, bool> a library's object: the symbols other objects call ({@see MachO\ObjectWriter::writeObject}) */
    public array $exported = [];
    /** objects mode: the program object is one of several, its symbols private externals ({@see MachO\ObjectWriter::writeObject}) */
    public bool $shared = false;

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
     * Library-declared typed slots of {@see $tref} whose own representation is raw (int, float, string, bool, array, object,
     * `?string` / `?Foo`), `"Class::prop"`: raw until that object's slot is bound by reference. `?int`, `?array`, unions,
     * enums and `__` names stay cells. Set at the end of `trefLibrary`; empty without `NBE_RAW_SLOTS=1`.
     * @var array<string, true>
     */
    public static array $bindable = [];

    /** A reference box carries the source-list word ({@see RefRuntime::T_SRC_OFFSET}). */
    public static function typedBoxes(): bool
    {
        return self::$tref !== [] || NativeLib::general();
    }

    /**
     * By-ref functions that return a property or element slot by reference: the box they hand out is the slot's, which
     * holds a cell, so every caller reads it as one. Set by {@see Lower} (`trefScan`).
     * @var array<string, bool>
     */
    public static array $cellRet = [];
    /** NBE_TIME: microseconds spent in Lower (MIR → LIR, runtime roots, class functions) */
    private static int $lowerUs = 0;
    private static int $parkUs = 0;

    public static function build(Module $module): self
    {
        $bench = (string)\getenv('NBE_RA_BENCH');
        if ($bench !== '') {
            self::raBench($bench);
        }
        $bench = (string)\getenv('NBE_OPT_BENCH');
        if ($bench !== '') {
            self::optBench($bench);
        }
        ObjectRuntime::$poison = \getenv('NBE_POOL_POISON') === '1';
        ObjectRuntime::$pool = \getenv('NBE_OBJ_POOL') !== '0';
        self::$check = \getenv('NBE_CHECK') === '1';
        ClassTable::widenNarrowSlots($module);
        ClassTable::grantInitMaps($module);
        \Compile\Mir\DynPropBags::grant($module);
        MirFixups::run($module);
        Lower::eraseCallables($module);
        MirFixups::unknownReturns($module);
        foreach ($module->functions as $efd) {
            // (the erasure leaves `unknown` stores of erased closure values: cells)
            MirFixups::cellJoinedLocals($efd);
        }
        \Compile\Stats::line('native fixups');
        $fns = Lower::reachable($module);
        \Compile\Stats::line('native reachable: ' . (string)\count($fns) . ' functions');
        MemTrace::mark('reachable', 'fns=' . (string)\count($fns));
        self::$refCells = NativeLib::general() || $module->hasRefCells || self::refForms($fns) || Lower::dynRefUsed($fns);
        $dump = (string)\getenv('NBE_MIR');
        if ($dump !== '') {
            // debug: the final MIR of every reachable function whose name contains $dump (`|` separates several; debugging.md)
            foreach ($fns as $fd) {
                foreach (\explode('|', $dump) as $want) {
                    if ($want !== '' && \str_contains($fd->name, $want)) {
                        \fwrite(\STDERR, \Compile\Mir\Dump::fn($fd, \getenv('NBE_MIR_EFFECTS') === '1') . "\n");
                        break;
                    }
                }
            }
        }
        self::$unit = $module->sourceFile;
        $rt = new Runtime();
        foreach ($fns as $wfd) {
            if ($wfd->name === '__mc_weak_forget') {
                $rt->weakHook = Lower::symbol($wfd->name);
            }
        }
        if (NativeLib::$linked) {
            NativeLib::check($module);
        }
        $lower = new Lower($fns, $module);
        $lower->useExceptions($rt);
        $rt->shutdown = $lower->shutdownSym();
        $rt->exitUsed = Lower::$exitUsed;
        $lower->useTrace($module);
        if (NativeLib::$linked) {
            NativeLib::checkRuntime();
        }
        if (NativeLib::$building) {
            NativeLib::reach($fns, $module, new ClassTable($module));
        }
        /** @var array<string, bool> $exports a library's */
        $exports = NativeLib::$building ? \array_fill_keys(NativeLib::$roots, true) : [];
        /** @var LirFunc[] $lirs */
        $lirs = [];
        $tl = \hrtime(true);
        Lower::cellReturns($fns);
        $verify = \getenv('NBE_CELL_VERIFY') === '1';
        // `-j N`: the bodies but `__main` lowered and parked by forked workers, chunk by chunk ({@see lowerParallel});
        // `__main` comes first and is lowered here before the fork, as in the serial order (later bodies read what
        // its static initialisation decided)
        // (NBE_REFUSE_ALL too: each worker notes its chunks' refusals and lowers on; the parent unions them, {@see lowerWorker})
        $par = !NativeLib::$building && self::$jobs > 1 && \getenv('NBE_LOWER_PAR') !== '0' && self::lowerWorth($fns);
        \Compile\Stats::line('native lowering: jobs=' . (string)self::$jobs . ($par ? ' (forked)' : ' (in process)'));
        /** @var array<int, LirFunc> $byWorker */
        $byWorker = [];
        // each lowering chunk is an object of its own (docs/design/native/object-chunks.md); the rest is the program object's
        /** @var array<int, string> $posChunk position in `$fns` → its chunk's name */
        $posChunk = [];
        self::$chunkOf = [];
        if (self::$objects && !self::$keepInsts) {
            foreach (self::lowerChunks($fns) as $cn => $ids) {
                foreach ($ids as $i) {
                    $posChunk[$i] = (string)$cn;
                }
            }
        }
        foreach ($fns as $i => $fd) {
            if ($par && $fd->name !== '__main') {
                $par = false;
                $byWorker = self::lowerParallel($lower, $fns, $rt, $verify);
                \Compile\Stats::line('native lowering workers: ' . (string)\count($byWorker) . ' functions');
                MemTrace::mark('lowering workers answered');
            }
            if (isset(Lower::$refusals[$fd->name])) {
                continue;
            }
            if (NativeLib::$building) {
                if (!Lower::libraryOwns($fd)) {
                    continue;
                }
            }
            if (isset($byWorker[$i])) {
                $lower->releaseMir($fd);
                if (isset($posChunk[$i])) {
                    self::$chunkOf[$byWorker[$i]->symbol] = $posChunk[$i];
                }
                $lirs[] = $byWorker[$i];
                unset($byWorker[$i]);
                continue;
            }
            try {
                ClassTable::$open = NativeLib::$building;
                ClassTable::$in = $fd->name;
                if (NativeLib::$building) {
                    $lower->libraryGate($fd);
                }
                $lf = $lower->lowerFunction($fd);
                ClassTable::$open = false;
                if (NativeLib::$building) {
                    $lower->importCalls($lf);
                    if (isset($exports[$fd->name])) {
                        NativeLib::$abi[NativeLib::$bodies[$fd->name] ?? $fd->name] = NativeLib::abi($fd);
                    }
                }
                if ($verify) {
                    CellVerify::check($lf);
                }
            } catch (\RuntimeException | \LogicException $e) {
                // NBE_REFUSE_ALL: note the refusal, lower the next function (debugging.md)
                if (!Lower::refused($fd->name, ($e instanceof \LogicException ? 'native: ' . $fd->name . ': LogicException ' : '') . $e->getMessage())) {
                    throw $e;
                }
                continue;
            }
            if ($fd->name === '__main') {
                \Compile\Stats::line('native __main lowered: ' . (string)\count($lf->blocks) . ' blocks');
            }
            if ($fd->name !== '__main') {
                // (`__main` stays live: staticInits prepends to it)
                self::countCalls($lf);
                $tp = \hrtime(true);
                self::park($lf);
                self::$parkUs += \intdiv(\hrtime(true) - $tp, 1000);
            }
            $lower->releaseMir($fd);
            if (isset($posChunk[$i])) {
                self::$chunkOf[$lf->symbol] = $posChunk[$i];
            }
            if ($fd->name === '__main') {
                self::countCalls($lf);
            }
            $lirs[] = $lf;
        }
        MemTrace::mark('merged, before settle');
        $lower->settle($rt);
        MemTrace::mark('settled');
        MemTrace::census('lowered', $lirs);
        if (\Compile\Stats::reporting()) {
            $ops = 0;
            $cv = 0;
            $bytes = 0;
            $nb = 0;
            foreach ($lirs as $lf) {
                $cv += \count($lf->cellVregs);
                $nb += Skel::has($lf) ? Skel::blockCount($lf) : \count($lf->blocks);
                $ops += Inline::size($lf);
                $bytes += \strlen((string)$lf->parked);
            }
            \Compile\Stats::line('native lowered: ' . (string)\count($lirs) . ' functions, ' . (string)$ops . ' ops, ' . (string)$nb . ' blocks, ' . (string)$cv . ' cell vregs, '
                . (string)\intdiv($bytes, 1 << 20) . ' MB parked (park ' . (string)\intdiv(self::$parkUs, 1000) . ' ms)');
        }
        MemTrace::mark('stats block done');
        if (Lower::$refusals !== []) {
            \fwrite(\STDERR, Lower::refusalReport());
            if (\getenv('NBE_REFUSE_ALL') !== 'stub') {
                throw new \RuntimeException('native: ' . (string)\count(Lower::$refusals) . ' functions refused (NBE_REFUSE_ALL)');
            }
            // NBE_REFUSE_ALL=stub: a refused function traps when called (a program that never reaches it runs)
            foreach (Lower::$refusals as $rfn => $_) {
                if (!isset(Lower::$refusedExterns[$rfn])) {
                    $sb = new LirBuilder(Lower::symbol($rfn));
                    $sb->trap();
                    $sb->ret();
                    $lirs[] = $sb->f;
                }
            }
        }
        foreach (Lower::$dead as $name) {
            $sb = new LirBuilder(Lower::symbol($name));
            $sb->trap();
            $sb->ret();
            $lirs[] = $sb->f;
        }
        // the callable analysis holds MIR nodes (millions of objects) its rounds no longer read
        CallableFlow::reset();
        MemTrace::mark('lowering done, before static inits');
        if (NativeLib::$building) {
            return self::library($lower, $lirs, $rt, $module);
        }
        if (NativeLib::$linked) {
            $lower->linkLibraries($rt);
            $rt->functions(\array_keys(NativeLib::$rt));
        }
        $lower->staticInits($lirs);
        foreach ($lower->raisePartFunctions() as $rf) {
            $lirs[] = $rf;
        }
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
        MemTrace::mark('late functions made');
        Inline::$trace = \getenv('NBE_INLINE_TRACE') === '1';
        $knobs = \getenv('NBE_INLINE');
        if (\is_string($knobs) && $knobs !== '') {
            $k = \explode(',', $knobs);
            Inline::$always = (int)$k[0];
            Inline::$loopMax = (int)($k[1] ?? Inline::$loopMax);
            Inline::$single = (int)($k[2] ?? Inline::$single);
            Inline::$growPct = (int)($k[3] ?? Inline::$growPct);
            Inline::$growAdd = (int)($k[4] ?? Inline::$growAdd);
        }
        $rt->throwables = $lower->throwableNames();
        $rt->handlers = \implode(',', \array_keys($lower->handlers));
        $rt->messageOffset = $lower->messageOffset();
        $rt->messageCell = isset(self::$tref['Exception::message']) || isset(self::$tref['Error::message']);
        self::$lowerUs = \intdiv(\hrtime(true) - $tl, 1000);
        // every body is lowered: the MIR is garbage before optimization and selection grow the LIR
        MirFixups::$noted = [];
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
        /** @var string[] $weak */
        $weak = [];
        foreach ($lower->ffiLibs as $l => $_) {
            $l = (string)$l;
            if (Target::plain($l) !== $l) {
                $weak[] = Target::plain($l);
            } else {
                $libs[] = $l;
            }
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
        MemTrace::mark('MIR released');
        MemTrace::reach('lirs', $lirs);
        MemTrace::reach('data', [$data, $ptrData, $relocs, $rwData]);
        MemTrace::reach('rt', $rt);
        MemTrace::reach('module', $module);
        MemTrace::reach('names', $names);
        if (\getenv('NBE_MEM_REACH') === '1') {
            foreach (\get_declared_classes() as $cn) {
                if (!\str_starts_with($cn, 'Compile\\') && !\str_starts_with($cn, 'Manticore\\')) {
                    continue;
                }
                foreach ((new \ReflectionClass($cn))->getStaticProperties() as $pn => $pv) {
                    if (\is_array($pv) && \count($pv) > 1000 || \is_object($pv)) {
                        MemTrace::reach('static ' . $cn . '::' . $pn, $pv);
                    }
                }
            }
        }
        MemTrace::mark('after reach');
        $p = self::link($lirs, $rt, $data, \getenv('NBE_EH_ASSERT') === '1', $ptrData, $relocs, $rwData);
        $p->debug->names = $names;
        $p->debug->unit = $unit;
        $p->libs = $libs;
        $p->weak = $weak;
        MemTrace::mark('link done');
        $p->shared = NativeLib::$linked;
        self::emitObjects($p);
        MemTrace::mark('objects written');
        return $p;
    }

    /**
     * NBE_TIME: ms spent with k workers busy, per `$k` (a parallel loop's Gantt summary: the tail is the low-k time)
     * @param int[][] $ev [hrtime ns, workers busy] samples
     */
    private static function ganttLine(string $what, array $ev, int $end): void
    {
        if (\getenv('NBE_TIME') !== '1' || $ev === []) {
            return;
        }
        /** @var array<int, int> $at */
        $at = [];
        $prevT = $ev[0][0];
        $prevK = $ev[0][1];
        for ($i = 1, $n = \count($ev); $i < $n; $i++) {
            $at[$prevK] = ($at[$prevK] ?? 0) + $ev[$i][0] - $prevT;
            $prevT = $ev[$i][0];
            $prevK = $ev[$i][1];
        }
        $at[$prevK] = ($at[$prevK] ?? 0) + $end - $prevT;
        \ksort($at);
        $out = '';
        foreach ($at as $k => $ns) {
            $out .= ' ' . (string)$k . '=' . (string)\intdiv($ns, 1000000);
        }
        \fwrite(\STDERR, 'native ' . $what . ' gantt (workers busy=ms):' . $out . "\n");
    }
    /** Functions per lowering chunk at most: a bigger source group is split by name hash ({@see lowerChunks}) */
    private const CHUNK_FNS = 256;
    /** Lowered ops a function is reckoned at when deciding whether forked lowering pays ({@see PAR_MIN}) */
    private const OPS_PER_FN = 500;
    /** NBE_TIME: microseconds the `-j` lowering workers spent lowering (without parking), summed */
    private static int $lowerCpuUs = 0;

    /** @param \Compile\Mir\FunctionDef[] $fns */
    private static function lowerWorth(array $fns): bool
    {
        $env = \getenv('NBE_PAR_MIN');
        $min = \is_string($env) && $env !== '' ? (int)$env : self::PAR_MIN;
        return \count($fns) * self::OPS_PER_FN >= $min;
    }

    /**
     * The lowering chunks (docs/design/native/parallel.md §8): the functions but `__main` grouped by source file (a
     * file-less body — prelude, generated — by its class or namespace), a group past {@see CHUNK_FNS} split by the
     * hash of the function name. A chunk's members follow from the program's content alone, not from sizes or `-j`;
     * each lists its functions in lowering order. Keyed by the chunk's name (the group, `#<part>` when split): the
     * unit of an object of its own (docs/design/native/object-chunks.md).
     * @param \Compile\Mir\FunctionDef[] $fns
     * @return array<string, list<int>>
     */
    private static function lowerChunks(array $fns): array
    {
        /** @var array<string, list<int>> $groups */
        $groups = [];
        foreach ($fns as $i => $fd) {
            if ($fd->name === '__main' || isset(Lower::$refusals[$fd->name])) {
                continue;
            }
            $key = $fd->file;
            if ($key === '') {
                $cut = \strpos($fd->name, '__');
                $ns = \strrpos($fd->name, '\\');
                $key = '#' . ($cut !== false && $cut > 0 ? \substr($fd->name, 0, $cut) : ($ns !== false ? \substr($fd->name, 0, $ns) : ''));
            }
            $groups[$key][] = (int)$i;
        }
        /** @var array<string, list<int>> $out */
        $out = [];
        foreach ($groups as $gk => $ids) {
            $n = \count($ids);
            if ($n <= self::CHUNK_FNS) {
                $out[(string)$gk] = $ids;
                continue;
            }
            $k = \intdiv($n + self::CHUNK_FNS - 1, self::CHUNK_FNS);
            /** @var array<int, list<int>> $parts */
            $parts = [];
            foreach ($ids as $i) {
                $parts[\abs(\crc32($fns[$i]->name)) % $k][] = $i;
            }
            \ksort($parts);
            foreach ($parts as $pk => $p) {
                $out[(string)$gk . '#' . (string)$pk] = $p;
            }
        }
        return $out;
    }

    /**
     * Lowering in {@see $jobs} forked workers (docs/design/native/parallel.md §8). Each worker takes chunks
     * ({@see lowerChunks}) as they come, lowers and parks every body of one, and answers the parked bodies with their
     * skeletons ({@see Skel::wire}) and the generator resume bodies the chunk made; at the end it answers what it added
     * to the program-wide sets ({@see Lower::parDelta}), merged here. A body's LIR depends on the body and the tables
     * computed before the loop only, and the sets are ordered by key once lowering ends ({@see Lower::settle}), so the
     * program is the serial one for any `-j`. A worker that dies or throws (a refusal) makes this answer nothing: the
     * caller lowers everything in process and reports the error as `-j 1` does.
     * @param \Compile\Mir\FunctionDef[] $fns
     * @return array<int, LirFunc> position in `$fns` → its parked body
     */
    private static function lowerParallel(Lower $lower, array $fns, Runtime $rt, bool $verify): array
    {
        /** @var list<list<int>> $chunks largest first, for the dynamic schedule */
        $chunks = [];
        foreach (self::lowerChunks($fns) as $ids) {
            $chunks[] = $ids;
        }
        \usort($chunks, fn(array $a, array $b): int => \count($b) <=> \count($a));
        if ($chunks === []) {
            return [];
        }
        $n = \min(self::$jobs, \count($chunks));
        /** @var list<int> $jobFd */
        $jobFd = [];
        /** @var list<int> $resFd */
        $resFd = [];
        /** @var list<int> $pids */
        $pids = [];
        for ($w = 0; $w < $n; $w++) {
            $jp = Wire::pipe();
            $rp = Wire::pipe();
            if ($jp === [] || $rp === []) {
                break;
            }
            $pid = \pcntl_fork();
            if ($pid === 0) {
                Wire::close($jp[1]);
                Wire::close($rp[0]);
                foreach ($jobFd as $fd) {
                    Wire::close($fd);
                }
                foreach ($resFd as $fd) {
                    Wire::close($fd);
                }
                self::lowerWorker($lower, $fns, $chunks, $rt, $verify, $jp[0], $rp[1]);
                \Runtime\Libc\sys_exit_raw(0);
            }
            Wire::close($jp[0]);
            Wire::close($rp[1]);
            if ($pid < 0) {
                Wire::close($jp[1]);
                Wire::close($rp[0]);
                break;
            }
            $jobFd[] = $jp[1];
            $resFd[] = $rp[0];
            $pids[] = $pid;
        }
        $n = \count($pids);
        /** @var array<int, LirFunc> $out */
        $out = [];
        /** @var list<LirFunc> $resumes */
        $resumes = [];
        /** @var array<int, int> $busy worker → the chunk it lowers */
        $busy = [];
        $next = 0;
        $ok = $n > 0;
        $failMsg = '';
        $whyFail = 'the workers could not start';
        $left = \count($chunks);
        $mtSkel = 0;
        $mtParked = 0;
        $mtResumeOps = 0;
        /** @var list<array{0: int, 1: int}> $gev */
        $gev = [[\hrtime(true), 0]];
        $wtr = \getenv('NBE_CHUNK_TRACE') === '1' && \getenv('NBE_TIME') === '1';
        /** @var array<int, int> $gt0 */
        $gt0 = [];
        while ($ok && $left > 0) {
            for ($w = 0; $w < $n && $next < \count($chunks); $w++) {
                if (isset($busy[$w])) {
                    continue;
                }
                if (!Wire::send($jobFd[$w], Wire::pack(['C', (string)$next]))) {
                    $ok = false;
                    break;
                }
                $busy[$w] = $next;
                $gt0[$w] = \hrtime(true);
                $next++;
            }
            $gev[] = [\hrtime(true), \count($busy)];
            if (!$ok || $busy === []) {
                $ok = false;
                break;
            }
            /** @var list<int> $ws */
            $ws = [];
            /** @var list<int> $fds */
            $fds = [];
            foreach ($busy as $w => $_) {
                $ws[] = $w;
                $fds[] = $resFd[$w];
            }
            $w = $ws[Wire::ready($fds)];
            $cw = (int)$busy[$w];
            unset($busy[$w]);
            $res = Wire::recv($resFd[$w]);
            if ($wtr) {
                \fwrite(\STDERR, 'native lowering chunk ' . (string)$cw . ' (' . (string)\count($chunks[$cw]) . ' bodies, ' . $fns[$chunks[$cw][0]]->file . '): ' . (string)\intdiv(\hrtime(true) - $gt0[$w], 1000000) . " ms\n");
            }
            $gev[] = [\hrtime(true), \count($busy)];
            if ($res === null || !\str_starts_with($res, '1:R')) {
                // (a refusal only: an internal error falls back to the in-process lowering, which reports it with its trace)
                $failMsg = $res !== null && (Wire::unpack($res)[2] ?? '') === 'R' ? (string)(Wire::unpack($res)[1] ?? '') : '';
                $dst = 0;
                if ($res === null) {
                    \pcntl_waitpid($pids[$w], $dst);
                }
                $whyFail = $res === null ? 'a worker died lowering chunk ' . (string)$cw . ' (signal ' . (string)($dst & 127) . ', exit ' . (string)(($dst >> 8) & 255) . '; NBE_WORKER_TRACE=1 names its last body), starting with ' . \implode(', ', \array_map(fn(int $ci): string => $fns[$ci]->name, \array_slice($chunks[$cw], 0, 8))) . ' (' . (string)\count($chunks[$cw]) . ' bodies)' : (string)(Wire::unpack($res)[1] ?? '');
                if ($res !== null && \getenv('NBE_TIME') === '1') {
                    \fwrite(\STDERR, 'native: lowering worker failed (lowering in process): ' . (Wire::unpack($res)[1] ?? '') . "\n");
                }
                $ok = false;
                break;
            }
            $f = Wire::unpack($res);
            $skels = Skel::unwire($f[1], $w);
            if (MemTrace::on()) {
                $mtSkel += \strlen($f[1]);
                for ($mk = 0, $mn = (int)$f[4], $mat = 5; $mk < $mn; $mk++, $mat += 4) {
                    $mtParked += \strlen($f[$mat + 3]);
                }
                if ($left % 1500 === 0) {
                    MemTrace::mark('lowering results', 'left=' . (string)$left . ' skelWire=' . (string)($mtSkel >> 20) . 'MB parked=' . (string)($mtParked >> 20) . 'MB');
                }
            }
            self::$parkUs += (int)$f[2];
            self::$lowerCpuUs += (int)$f[3];
            $nf = (int)$f[4];
            $at = 5;
            for ($k = 0; $k < $nf; $k++) {
                $lf = new LirFunc($f[$at + 1], $f[$at + 2]);
                $lf->parked = $f[$at + 3];
                PartCache::parkedHead($lf->parked, $lf, true);
                $lf->skel = $skels[$k];
                $out[(int)$f[$at]] = $lf;
                $at += 4;
            }
            $nr = \count($f);
            for (; $at + 2 < $nr; $at += 3) {
                $g = new LirFunc($f[$at], $f[$at + 1]);
                PartCache::decodeLir($f[$at + 2], $g);
                if (MemTrace::on()) {
                    $mtResumeOps += Inline::size($g);
                }
                // parked like every other body: kept whole, a resume body is as big as its generator
                self::park($g);
                $resumes[] = $g;
            }
            $left--;
        }
        self::ganttLine('lowering', $gev, \hrtime(true));
        MemTrace::mark('lowering results received');
        /** @var list<string> $deltas */
        $deltas = [];
        for ($w = 0; $w < $n; $w++) {
            if ($ok && Wire::send($jobFd[$w], Wire::pack(['Q']))) {
                $d = Wire::recv($resFd[$w]);
                if ($d === null || !\str_starts_with($d, '1:D')) {
                    $ok = false;
                    $whyFail = $d === null ? 'a worker died answering its delta' : (string)(Wire::unpack($d)[1] ?? '');
                } else {
                    $deltas[] = $d;
                }
            }
            Wire::close($jobFd[$w]);
            Wire::close($resFd[$w]);
        }
        foreach ($pids as $pid) {
            $st = 0;
            \pcntl_waitpid($pid, $st);
        }
        if (!$ok && \str_starts_with($failMsg, 'native: ') && \getenv('NBE_REFUSE_ALL') === false) {
            // a worker REFUSED a body (a RuntimeException of the lowering, deterministic: a chunk's result depends on its
            // own bodies only): the build fails with it. Lowering everything again in process only to meet a refusal
            // took ~40 s of one core on symfony-app
            throw new \RuntimeException($failMsg);
        }
        if (!$ok && \getenv('NBE_REFUSE_ALL') !== false && \getenv('NBE_REFUSE_ALL') !== '') {
            // (a worker notes refusals and lowers on: one that still fails broke; lowering ~40k bodies in one process
            // instead took 13.7 GB on symfony-app)
            throw new \RuntimeException('native: a lowering worker failed under NBE_REFUSE_ALL: ' . $whyFail);
        }
        if (!$ok) {
            // a worker died or refused a body: everything is lowered in process (the same error, reported here)
            self::$parkUs = 0;
            self::$lowerCpuUs = 0;
            Skel::release([]);
            return [];
        }
        foreach ($deltas as $d) {
            $df = Wire::unpack($d);
            for ($k = 2; $k + 1 < \count($df); $k += 2) {
                // NBE_REFUSE_ALL: a worker's refusals (the parent's own, made before the fork, came first)
                Lower::$refusals[$df[$k]] ??= $df[$k + 1];
            }
            try {
                $lower->parMerge($df[1], $rt);
            } catch (\LogicException $e) {
                \fwrite(\STDERR, $e->getMessage() . "\n");
                throw $e;
            }
        }
        MemTrace::mark('deltas merged', 'resumes=' . (string)\count($resumes) . ' resumeOps=' . (string)$mtResumeOps);
        foreach ($resumes as $g) {
            $lower->genResumes[] = $g;
        }
        return $out;
    }

    /**
     * A `-j` lowering worker: per chunk `C <index>` its bodies lowered and parked, answered as `R`, skeletons, park
     * and lowering microseconds, then per body its position, name, symbol and parked form, then per generator resume
     * body its name, symbol and LIR; on `Q` its additions to the program-wide sets (`D`); a refusal or any other
     * error answers `X`.
     * @param \Compile\Mir\FunctionDef[] $fns
     * @param list<list<int>> $chunks
     */
    private static function lowerWorker(Lower $lower, array $fns, array $chunks, Runtime $rt, bool $verify, int $in, int $out): void
    {
        $lower->parFork($rt);
        $lower->genResumes = [];
        MemTrace::mark('lowering worker start');
        while (true) {
            $msg = Wire::recv($in);
            if ($msg === null) {
                return;
            }
            $f = Wire::unpack($msg);
            if ($f[0] === 'Q') {
                MemTrace::mark('lowering worker end');
                /** @var list<string> $dfields */
                $dfields = ['D', $lower->parDelta($rt)];
                foreach (Lower::$refusals as $rfn => $rmsg) {
                    $dfields[] = (string)$rfn;
                    $dfields[] = $rmsg;
                }
                Wire::send($out, Wire::pack($dfields));
                return;
            }
            try {
                /** @var list<LirFunc> $done */
                $done = [];
                /** @var list<string> $fields */
                $fields = [];
                $park = 0;
                $t0 = \hrtime(true);
                $wtrace = \getenv('NBE_WORKER_TRACE') === '1';
                Lower::$attr = $wtrace && \getenv('NBE_ATTR') === '1';
                foreach ($chunks[(int)$f[1]] as $i) {
                    if ($wtrace) {
                        // debug: the body a worker starts (the last one a dead worker printed is the one that killed it)
                        \fwrite(\STDERR, 'worker lowers [chunk ' . (string)$f[1] . '] (' . (string)\intdiv(\memory_get_peak_usage(true), 1048576) . 'M) ' . $fns[$i]->name . ' ' . $fns[$i]->file . "\n");
                    }
                    try {
                        $lf = $lower->lowerFunction($fns[$i]);
                    } catch (\RuntimeException | \LogicException $e) {
                        // NBE_REFUSE_ALL: noted (sent with the worker's delta), the chunk's next body lowered
                        if (!Lower::refused($fns[$i]->name, ($e instanceof \LogicException ? 'native: ' . $fns[$i]->name . ': LogicException ' : '') . $e->getMessage())) {
                            throw $e;
                        }
                        continue;
                    }
                    if ($wtrace) {
                        // debug: the size of the body just lowered (a body that costs GBs shows here, not only in the peak)
                        $nops = 0;
                        $hist = [];
                        foreach ($lf->blocks as $lb) {
                            $nops += \count($lb->ops);
                            foreach ($lb->ops as $lo) {
                                $hist[$lo->op] = ($hist[$lo->op] ?? 0) + 1;
                            }
                        }
                        \arsort($hist);
                        $top = '';
                        foreach (\array_slice($hist, 0, 6, true) as $hk => $hv) {
                            $top .= ' ' . (string)$hk . '=' . (string)$hv;
                        }
                        \fwrite(STDERR, 'worker lowered ' . $fns[$i]->name . ': ' . (string)\count($lf->blocks) . ' blocks, ' . (string)$nops . ' ops;' . $top . "\n");
                        if (Lower::$attr) {
                            $ad = Lower::attrDump();
                            if (\count($lf->blocks) >= 5000) {
                                \fwrite(STDERR, $ad);
                            }
                        }
                    }
                    if ($verify) {
                        CellVerify::check($lf);
                    }
                    self::countCalls($lf);
                    $tp = \hrtime(true);
                    self::park($lf);
                    $park += \hrtime(true) - $tp;
                    $done[] = $lf;
                    $fields[] = (string)$i;
                    $fields[] = $lf->name;
                    $fields[] = $lf->symbol;
                    $fields[] = (string)$lf->parked;
                }
                $all = \hrtime(true) - $t0;
                foreach ($lower->genResumes as $g) {
                    $fields[] = $g->name;
                    $fields[] = $g->symbol;
                    $fields[] = PartCache::encodeLir($g);
                }
                $lower->genResumes = [];
                $head = ['R', Skel::wire($done), (string)\intdiv($park, 1000), (string)\intdiv($all - $park, 1000), (string)\count($done)];
                $res = Wire::pack(\array_merge($head, $fields));
            } catch (\Throwable $e) {
                Wire::send($out, Wire::pack(['X', $e->getMessage(), $e instanceof \RuntimeException ? 'R' : 'L']));
                return;
            }
            if (!Wire::send($out, $res)) {
                return;
            }
        }
    }

    /**
     * NBE_COUNT=1: before each runtime-helper call of `$f`, add one to the word `nbe_cnt$<function>$<helper>`, read from
     * the running process (debugging.md). A measurement build only.
     */
    private static function countCalls(LirFunc $f): void
    {
        if (\getenv('NBE_COUNT') !== '1') {
            return;
        }
        foreach ($f->blocks as $blk) {
            $ops = [];
            foreach ($blk->ops as $op) {
                if ($op->op === 'call' && \str_starts_with($op->sym, '__nrt_')) {
                    $a = $f->newVreg();
                    $v = $f->newVreg();
                    $w = $f->newVreg();
                    $ops[] = (new LirOp('adr', $a, [], 0, false, 'nbe_cnt$' . $f->symbol . '$' . $op->sym))->at($op);
                    $ops[] = (new LirOp('ld', $v, [$a], 0))->at($op);
                    $ops[] = (new LirOp('addi', $w, [$v], 1, true))->at($op);
                    $ops[] = (new LirOp('st', -1, [$w, $a], 0))->at($op);
                }
                $ops[] = $op;
            }
            $blk->ops = $ops;
        }
    }

    /**
     * Park a lowered body until {@see link} reaches it in inline order: the full LIR is held as {@see PartCache::encodeLir}'s
     * binary form (~10 bytes an op, as small as the deflated text it replaced and ~10× cheaper to write and read), with
     * the skeleton the whole-program passes read before that ({@see Skel}: every call, `adr`, `setexc` / `takeexc` and
     * terminator, the op after each call and before each `chkexc`, so EhVerify's leaves / check / strip / tolerate and
     * the inliner's call graph, references, hot blocks see exactly what the full body has, and each block's full size).
     */
    private static function park(LirFunc $f): void
    {
        $f->parked = PartCache::encodeLir($f);
        Skel::park($f, true);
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
     * A library's object: its own functions, the literals and static cells they name. The runtime's helpers are generated
     * here to be inlined and judged only; the raise helpers and per-program functions are the linking program's.
     * @param LirFunc[] $lirs
     */
    private static function library(Lower $lower, array $lirs, Runtime $rt, Module $module): self
    {
        foreach ([...$lower->libraryClosures(), ...$lower->ccTrampolines()] as $f) {
            $lirs[] = $f;
        }
        foreach (Lower::runtimeRoots($lirs) as $s) {
            NativeLib::$rt[$s] = true;
        }
        $rt->functions(\array_keys(NativeLib::$rt));
        // (a helper inlined here may call these)
        foreach ([CellRuntime::TOSTR => $rt->needsTostr, CellRuntime::OCMP => $rt->needsOcmp, CellRuntime::CNAME => $rt->needsCname] as $s => $is) {
            if ($is) {
                NativeLib::$needs[$s] = true;
            }
        }
        $rt->setDropTargets(NativeLib::OPEN);
        $lower->libraryData($lirs, $rt);
        foreach (NativeLib::$imports as $n => $rec) {
            NativeLib::$leaving[Lower::symbol((string)$n)] = $rec[0] !== 'i';
        }
        foreach ([NativeLib::OPEN, CellRuntime::TOSTR, CellRuntime::OCMP] as $s) {
            NativeLib::$leaving[$s] = true;
        }
        /** @var string[] $libs */
        $libs = [];
        /** @var string[] $weak */
        $weak = [];
        foreach ($lower->ffiLibs as $l => $_) {
            $l = (string)$l;
            if (Target::plain($l) !== $l) {
                $weak[] = Target::plain($l);
            } else {
                $libs[] = $l;
            }
        }
        $names = $lower->debugNames();
        $lower->noteLayouts();
        $lower->noteNames();
        if (PrebuiltStdlib::$building) {
            NativeLib::$demand = $lower->libraryDemand($lirs, $rt->functions(\array_keys(NativeLib::$rt)));
        }
        // (what a library exports is its own, so a hash of it is too; the stdlib's table would hold all of it in every program)
        NativeLib::$crash = PrebuiltStdlib::$building ? [] : [CrashTrace::library(\substr(\sha1(\implode(' ', \array_keys(NativeLib::$abi))), 0, 16))->symbol => true];
        $p = self::link($lirs, $rt, $lower->data, false, $lower->ptrData, $lower->relocs, $lower->rwData);
        $p->debug->names = $names;
        $p->debug->unit = $module->sourceFile;
        $p->libs = $libs;
        $p->weak = $weak;
        foreach (NativeLib::$abi as $fn => $_) {
            $p->exported[Lower::symbol((string)$fn)] = true;
        }
        $p->exported += NativeLib::$crash;
        return $p;
    }

    /**
     * The helpers a library may inline: a body naming what only the whole program holds (drop functions, the weak
     * reference hook, a compiled function) stays the program's, called.
     * @param LirFunc[] $lirs
     * @return LirFunc[]
     */
    private static function openHelpers(array $lirs): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($lirs as $f) {
            $ok = true;
            foreach (\str_starts_with($f->symbol, '__nrt_') ? Skel::ops($f) : [] as $op) {
                if ($op->sym === NativeLib::OPEN || \str_starts_with($op->sym, 'php_')) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $out[] = $f;
            }
        }
        return $out;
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
        if (\getenv('NBE_COUNT') === '1') {
            // the counters {@see countCalls} named, one word each (a skeleton keeps every `adr`)
            foreach ($lirs as $lf) {
                foreach (Skel::has($lf) ? Skel::view($lf) : $lf->blocks as $blk) {
                    foreach ($blk->ops as $op) {
                        if ($op->op === 'adr' && \str_starts_with($op->sym, 'nbe_cnt$')) {
                            $rwData[$op->sym] = \pack('P', 0);
                        }
                    }
                }
            }
        }
        /** @var array<string, bool> $have */
        $have = [];
        foreach ($rt->functions(NativeLib::$building ? Lower::runtimeRoots($lirs) : \array_merge(Lower::runtimeRoots($lirs), \array_keys(NativeLib::$rt), [StdRuntime::START])) as $rf) {
            $lirs[] = $rf;
            $have[$rf->symbol] = true;
        }
        /** @var array<string, string> $ctData */
        $ctData = [];
        /** @var array<string, int> $ctBss */
        $ctBss = [];
        if (CrashTrace::$on && !NativeLib::$building) {
            foreach (CrashTrace::functions(isset($rt->bss[ObjectRuntime::BT]), $ctData, $ctBss) as $cf) {
                $lirs[] = $cf;
            }
        }
        \Compile\Stats::line('native link start');
        MemTrace::census('link start', $lirs);
        $leaves = EhVerify::leaves($lirs);
        \Compile\Stats::line('native eh leaves');
        MemTrace::mark('eh leaves', 'leaves=' . (string)\count($leaves));
        /** @var array<string, bool> $tolerant */
        $tolerant = [];
        $mtN = 0;
        foreach ($lirs as $lf) {
            if (++$mtN % 40000 === 0) {
                MemTrace::mark('eh strip at', (string)$mtN);
            }
            // a parked body: stripped on its skeleton; a cleanup function's over the skeleton as blocks for the
            // moment (tolerate inserts checks), kept compact again after
            $skel = Skel::has($lf);
            if ($skel && !self::cleanup($lf->symbol)) {
                Skel::strip($lf, $leaves);
                continue;
            }
            if ($skel) {
                $lf->blocks = Skel::view($lf);
            }
            if (self::cleanup($lf->symbol) && EhVerify::tolerate($lf, $leaves)) {
                $tolerant[$lf->symbol] = true;
            }
            EhVerify::strip($lf, $leaves);
            if ($skel) {
                Skel::park($lf, false);
            }
        }
        // what a parked body replays when its turn comes ({@see unpark})
        $leaves0 = $leaves;
        $exc = $assert || $rt->fibers || self::raises($lirs);
        if ($exc && !NativeLib::$building) {
            foreach ($rt->functions([Runtime::UNCAUGHT]) as $rf) {
                if (!isset($have[$rf->symbol])) {
                    $lirs[] = $rf;
                    $leaves[$rf->symbol] = false;
                }
            }
        }
        \Compile\Stats::line('native eh tolerate + strip');
        MemTrace::mark('eh strip');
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
        if (NativeLib::$building) {
            $lirs = self::openHelpers($lirs);
        }
        $inl = new Inline($lirs, $leaves, $relocs);
        \Compile\Stats::line('native inline built');
        MemTrace::mark('inline built');
        $time = \getenv('NBE_TIME') === '1';
        $cache = Inline::$trace ? null : PartCache::open();
        // objects mode (docs/design/native/object-chunks.md): every function selected, one object per lowering chunk;
        // a chunk whose functions' keys all match a cached object takes it, its functions final from the start
        self::$objOn = self::$objects && !self::$keepInsts && !NativeLib::$building;
        self::$wire = [];
        self::$exports = [];
        self::$members = [];
        self::$chunkHit = [];
        self::$chunkKey = [];
        self::$idSlot = self::$objOn ? BackendId::slot($data) : '';
        self::$idWire = [];
        /** @var array<string, list<string>> $pre chunk-cache hits: symbol → its bundle entry */
        $pre = self::$objOn && $cache !== null && self::$chunkOf !== [] ? self::chunkHits($lirs, $inl, $cache, $assert, $p) : [];
        \Compile\Stats::line('native chunk hits done');
        MemTrace::mark('chunk hits done');
        // the skeletons are read: each parked body is next read whole, from its text
        Skel::release($lirs);
        \Compile\Stats::line('native inline graph');
        MemTrace::mark('inline graph (skeletons released)');
        $inline = !isset(Optimize::$off['inline']);
        self::$openCache = $cache;
        self::$inl = $inl;
        self::$cur = $p;
        self::$inline = $inline;
        self::$leaves0 = $leaves0;
        self::$leaves = $leaves;
        self::$assertLeaves = $assert ? $leaves : null;
        self::$tolerant = $tolerant;
        self::$us = ['lower' => self::$lowerUs, 'park' => self::$parkUs, 'lowerw' => self::$lowerCpuUs, 'inline' => 0, 'opt' => 0, 'regalloc' => 0, 'isel' => 0, 'cache' => 0];
        Optimize::$time = $time;
        self::$cat = ['user' => 0, 'lib' => 0, 'rt' => 0];
        self::$keys = [];
        self::$sel = [];
        self::$put = [];
        self::$early = [];
        self::$refs = [];
        // (before the inline loop: a function no caller can inline is encoded as soon as it is selected)
        $p->text = self::$keepInsts ? null : new Text();
        $prof = (string)\getenv('NBE_PROFILE');
        self::$prof = [];
        self::$profOn = $prof !== '';
        $par = self::$jobs > 1 && $p->text !== null && !$assert && !Inline::$trace
            && self::parallelWorth($lirs, $inl);
        if ($par) {
            self::linkParallel($inl, $pre);
        } else {
            foreach ($pre as $sym => $e) {
                $lf = $inl->func((string)$sym);
                if ($lf !== null) {
                    self::preFinal($lf, $e, $inl, false);
                }
            }
            foreach ($inl->order() as $lf) {
                if (!isset($pre[$lf->symbol])) {
                    self::step($lf);
                }
            }
        }
        MemTrace::mark('inline loop done');
        if (\Compile\Stats::reporting()) {
            $ops = 0;
            foreach ($lirs as $lf) {
                foreach ($lf->blocks as $lb) {
                    $ops += \count($lb->ops);
                }
            }
            \Compile\Stats::line('native optimized: ' . (string)$ops . ' ops');
        }
        if (self::$objOn) {
            self::layoutObjects($p, $lirs, $pre, $inl, $cache !== null);
            MemTrace::mark('objects laid out');
            $lirs = [];
        }
        if ($inline && !self::$objOn) {
            $all = $lirs;
            $lirs = self::live($lirs, $relocs, self::$refs, NativeLib::$building ? \array_map(Lower::symbol(...), NativeLib::$roots) : \array_map(
                static fn(LirFunc $h): string => $h->symbol, NativeLib::$linked ? $rt->functions(\array_keys(NativeLib::$rt)) : []));
            self::$names = [];
            self::$refs = [];
            if ($cache !== null) {
                // a function inlined everywhere is never selected: its entry holds the optimized LIR alone
                /** @var array<string, bool> $kept */
                $kept = [];
                foreach ($lirs as $lf) {
                    $kept[$lf->symbol] = true;
                }
                foreach ($all as $lf) {
                    if (!isset($kept[$lf->symbol]) && isset(self::$put[$lf->symbol]) && !isset(self::$early[$lf->symbol])) {
                        self::queueEntry($lf, self::entryBlock($lf), null, self::$keys[$lf->symbol], $inl);
                    }
                    if (!isset($kept[$lf->symbol])) {
                        // inlined everywhere: its body is garbage now
                        $lf->blocks = [];
                    }
                }
                unset($all);
            }
        }
        if (NativeLib::$building) {
            // the runtime's helpers were here to be inlined
            $lirs = \array_values(\array_filter($lirs, static fn(LirFunc $lf): bool => \preg_match('/^(php|nrt_(drop|rebind)_clo|nrt_cc_php)_/', $lf->symbol) === 1));
            foreach (NativeLib::$crash as $s => $_) {
                $lirs[] = CrashTrace::library(\substr((string)$s, (int)\strrpos((string)$s, '_') + 1));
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
            if (!isset(self::$early[$lf->symbol]) && (self::$sel[$lf->symbol] ?? PartCache::UNSELECTED) === PartCache::UNSELECTED) {
                if (isset(self::$sel[$lf->symbol])) {
                    // selected now; its entry gains the machine code (same key, same budget range)
                    unset(self::$sel[$lf->symbol]);
                    self::$put[$lf->symbol] = true;
                }
                $todo[] = $lf;
            }
        }
        $t0 = \hrtime(true);
        /** @var array<string, string> $done symbol → machine code a worker selected, encoded */
        $done = self::$jobs > 1 && $p->text !== null ? self::selectParallel($todo, $p->text) : [];
        self::$us['isel'] += \intdiv(\hrtime(true) - $t0, 1000);
        unset($todo);
        // layout order: each function selected (or decoded) and streamed into the text, its LIR released after
        foreach ($lirs as $lf) {
            $sym = $lf->symbol;
            if ($p->text === null) {
                // --emit-asm: no cache, no workers, every function selected here
                $insts = self::select($lf);
                $lf->blocks = [];
                self::emitCode($p, $sym, $insts);
                continue;
            }
            if (isset(self::$sel[$sym])) {
                $t0 = \hrtime(true);
                $p->text->put($sym, $p->text->fromWire(self::$sel[$sym]));
                unset(self::$sel[$sym]);
                self::$us['cache'] += \intdiv(\hrtime(true) - $t0, 1000);
            } elseif (isset($done[$sym])) {
                $p->text->put($sym, $p->text->fromWire($done[$sym]));
                unset($done[$sym]);
            } elseif (isset(self::$early[$sym])) {
                $p->text->put($sym, self::$early[$sym]);
                unset(self::$early[$sym]);
            } else {
                $p->text->put($sym, self::code($lf, $p->text));
            }
            $lf->blocks = [];
        }
        unset($lirs);
        \Compile\Stats::line('native selected');
        if ($prof !== '') {
            $out = '';
            foreach (self::$prof as $sym => [$s0, $s1, $io, $sl, $ds]) {
                $out .= $sym . "\t" . (string)$s0 . "\t" . (string)$s1 . "\t" . (string)$io . "\t" . (string)$sl . "\t" . $ds . "\n";
            }
            \file_put_contents($prof, $out);
            self::$prof = [];
        }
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
            foreach (self::$us as $k => $v) {
                $line .= ' ' . $k . '=' . (string)$v;
            }
            foreach (self::$cat as $k => $v) {
                $line .= ' ' . $k . '=' . (string)$v;
            }
            \fwrite(\STDERR, $line . "\n");
        }
        $init = StdRuntime::START;
        if (NativeLib::$building) {
            $p->data = $data;
            $p->ptrData = $ptrData;
            $p->relocs = $relocs;
            $p->rwData = $rwData;
            $p->instCount = $p->text !== null ? $p->text->insts : 0;
            return $p;
        }
        self::emitCode($p, 'main', InstList::of(Target::$x64 ? X64\Isel::mainStub($exc, $init) : Arm64\Isel::mainStub($exc, $init)));
        if ($rt->fibers) {
            foreach (FiberRuntime::code() as $sym => $code) {
                self::emitCode($p, (string)$sym, InstList::of($code));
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
        if (self::$idSlot !== '') {
            $id = BackendId::digest($p);
            if ($id !== '') {
                $p->data[self::$idSlot] = Runtime::literal($id);
            }
            self::$idWire = [];
        }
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

    /** One function's machine code into the program: streamed into the text, or kept ({@see $keepInsts}). */
    private static function emitCode(self $p, string $sym, InstList $insts): void
    {
        $insts = self::relaxed($insts);
        if ($p->text !== null) {
            $p->text->add($sym, $insts);
        } else {
            $p->functions[$sym] = $insts->toArray();
        }
    }

    /** `$insts` with every arm64 branch in range ({@see Arm64\Encoder::relax}). */
    private static function relaxed(InstList $insts): InstList
    {
        return Target::$x64 ? $insts : Arm64\Encoder::relax($insts);
    }

    /** `-j N` (N > 1): processes that select the functions without a cache hit (cache.md §4) */
    public static int $jobs = 1;
    /** @var array<string, array{int, int, int, int, string}> NBE_PROFILE=<file>: symbol → lowered size, final size, inline+opt us, select us, deps */
    private static array $prof = [];
    private static bool $profOn = false;
    /** @var array<int, array{string, int, string, string}> cache entries to write, encoded: key, size (negative: a stub), LIR, machine code */
    private static array $pending = [];
    /** pid of the process writing the cache entries ({@see writeEntries}), 0 when none */
    private static int $writer = 0;

    // The inline loop's state ({@see step}), in this process and in each `-j` worker ({@see linkParallel}).
    private static ?Inline $inl = null;
    private static ?self $cur = null;
    private static bool $inline = true;
    /** @var array<string, bool> */
    private static array $leaves0 = [];
    /** @var array<string, bool> */
    private static array $leaves = [];
    /** @var ?array<string, bool> NBE_EH_ASSERT's leaves (null: off) */
    private static ?array $assertLeaves = null;
    /** @var array<string, bool> */
    private static array $tolerant = [];
    /** @var array<string, string> symbol → cache key */
    private static array $keys = [];
    /** @var array<string, string> symbol → machine code of a cache hit, encoded */
    private static array $sel = [];
    /** @var array<string, bool> symbols of misses whose entry is written once selected (or inlined everywhere) */
    private static array $put = [];
    /** @var array<string, CodePiece> symbol → machine code of a function selected as soon as it was optimized */
    private static array $early = [];
    /** @var array<string, string[]> symbol → the functions and data an early-selected function references ({@see live}) */
    private static array $refs = [];
    /** @var array<string, int> phase → microseconds (NBE_TIME=1) */
    private static array $us = [];

    /** NBE_TIME: `$us` microseconds more under `$k` (summed over the workers like the phase times) */
    public static function addUs(string $k, int $us): void
    {
        self::$us[$k] = (self::$us[$k] ?? 0) + $us;
    }

    /** @var array<string, int> category (user / lib / rt) → microseconds of inline + opt + regalloc + isel */
    private static array $cat = [];
    /** In a `-j` worker: an early-selected function's {@see PartCache::encodeStub} goes to the parent ({@see $stub}) */
    private static bool $worker = false;
    private static string $stub = '';
    /** The LIR text of the last cache hit {@see step} took */
    private static string $hitLir = '';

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
        foreach (self::$pending as [$key, $size, $lir, $insts]) {
            $cache->put($key, $size, $lir, $insts);
        }
        self::$pending = [];
        if ($pid === 0) {
            \Runtime\Libc\sys_exit_raw(0);
        }
    }

    /**
     * Queue `$lf`'s cache entry, encoded now so the function's LIR and machine code can be released: its entry block's
     * optimized ops (`$entry`'s: the range scan reorders them), machine code `$code` ({@see CodePiece::wire}; null: inlined everywhere, never selected).
     */
    private static function queueEntry(LirFunc $lf, LirBlock $entry, ?string $code, string $key, Inline $inl): void
    {
        /** @var LirOp[] $now */
        $now = [];
        if ($lf->blocks !== []) {
            $now = $lf->blocks[0]->ops;
            $lf->blocks[0]->ops = $entry->ops;
        }
        $size = Inline::size($lf);
        $full = $code === null || $inl->inlinable($lf->symbol, $size);
        self::$pending[] = [$key, $full ? $size : -$size, $full ? PartCache::encodeLir($lf) : PartCache::encodeStub($lf),
            $code ?? PartCache::UNSELECTED];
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
     * One function's machine code, selected and encoded ({@see select}); a miss with a cache key writes its entry: the
     * optimized LIR, taken before the range scan reorders the entry block's params, and the encoded piece, which a hit
     * places as it is ({@see Text::fromWire}: no decoding of instructions, no second encoding).
     */
    private static function code(LirFunc $lf, Text $text): CodePiece
    {
        $entry = self::entryBlock($lf);
        $sel = self::select($lf);
        try {
            $piece = $text->piece($lf->symbol, self::relaxed($sel));
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . (\str_starts_with($e->getMessage(), 'undefined label') ? self::danglingTargets($lf) . self::danglingInsts($sel) : ''));
        }
        if (self::$openCache !== null && isset(self::$put[$lf->symbol]) && self::$inl !== null) {
            self::queueEntry($lf, $entry, $piece->wire(), self::$keys[$lf->symbol], self::$inl);
        }
        return $piece;
    }

    /** Why a label is undefined at selection: the branches whose target block is not in the function. */
    private static function danglingTargets(LirFunc $lf): string
    {
        $ids = [];
        foreach ($lf->blocks as $b) {
            $ids[$b->id] = true;
        }
        $out = '';
        $n = 0;
        foreach ($lf->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ([$op->t1, $op->t2] as $t) {
                    if ($t >= 0 && !isset($ids[$t]) && $n++ < 4) {
                        $out .= ' [block ' . (string)$b->id . ' `' . $op->op . '` (' . self::lineOf($b, $op) . ') targets missing block ' . (string)$t . ']';
                    }
                }
            }
        }
        if ($out !== '') {
            foreach ($lf->blocks as $b) {
                foreach ($b->ops as $k => $op) {
                    if ($k < \count($b->ops) - 1 && \in_array($op->op, ['cbr', 'br', 'chkexc', 'ovf'], true)) {
                        // (a terminator before the block's last op: its targets are no successors, so pruning dropped them)
                        $out .= ' [mid-block ' . $op->op . ' in block ' . (string)$b->id . ' at op ' . (string)$k . ': ' . \implode(' ', \array_map(fn($o) => $o->op . ($o->sym !== '' ? ':' . $o->sym : ''), \array_slice($b->ops, \max(0, $k - 3), 7))) . ']';
                        break 2;
                    }
                }
            }
        }
        return $out . ' [' . (string)\count($lf->blocks) . ' blocks, nextBlock ' . (string)$lf->nextBlock . ']';
    }

    /** `line L, op K of N` for `$op` of `$b`: the nearest source line at or before it. */
    private static function lineOf(LirBlock $b, LirOp $op): string
    {
        $k = (int)\array_search($op, $b->ops, true);
        for ($j = $k; $j >= 0 && $b->ops[$j]->line === 0; $j--) {
        }
        return 'line ' . (string)($j >= 0 ? $b->ops[$j]->line : 0) . ', op ' . (string)$k . ' of ' . (string)\count($b->ops);
    }

    /** The selected code's branches to a label it never places (and the counts the relaxation started from). */
    private static function danglingInsts(InstList $l): string
    {
        $have = [];
        $c = $l->count();
        for ($i = 0; $i < $c; $i++) {
            if ($l->op[$i] === 'label') {
                $have[$l->sym[$i]] = true;
            }
        }
        $out = '';
        $n = 0;
        for ($i = 0; $i < $c; $i++) {
            if (\in_array($l->op[$i], ['bcond', 'cbz', 'cbnz', 'b', 'bl'], true) && $l->sym[$i] !== '' && $l->sym[$i][0] === '.' && !isset($have[$l->sym[$i]]) && $n++ < 4) {
                $out .= ' [selected inst ' . (string)$i . ' `' . $l->op[$i] . '` -> ' . $l->sym[$i] . ' unplaced]';
            }
        }
        return $out . ' [' . (string)$c . ' insts selected, ' . (string)\count($have) . ' labels]';
    }

    /** Range scan and selection of one function. */
    private static function select(LirFunc $lf): InstList
    {
        if (!isset(Optimize::$off['ifconv'])) {
            $lf = IfConvert::run($lf);
        }
        if (!isset(Optimize::$off['fuse'])) {
            $lf = Fuse::run($lf);
        }
        $dump = (string)\getenv('NBE_DUMP_LIR');
        if ($dump !== '' && \str_starts_with($dump, $lf->symbol . '=')) {
            // debug: the optimized LIR of one function as selection receives it, for NBE_RA_BENCH (debugging.md)
            \file_put_contents(\substr($dump, \strlen($lf->symbol) + 1), PartCache::encodeLir($lf));
        }
        $t0 = \hrtime(true);
        $ra = RangeScan::run($lf);
        $t1 = \hrtime(true);
        try {
            $insts = Target::$x64 ? (self::$xsel ??= new X64\Isel())->select($lf, $ra) : (self::$isel ??= new Arm64\Isel())->select($lf, $ra);
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . (\str_starts_with($e->getMessage(), 'undefined label') ? self::danglingTargets($lf) : '') . ' (in function `' . $lf->symbol . '`)');
        }
        self::$us['regalloc'] = (self::$us['regalloc'] ?? 0) + \intdiv($t1 - $t0, 1000);
        self::$us['ranges'] = (self::$us['ranges'] ?? 0) + \intdiv(RangeScan::$rangesNs, 1000);
        self::$us['isel'] = (self::$us['isel'] ?? 0) + \intdiv(\hrtime(true) - $t1, 1000);
        self::slow($lf, 'isel ' . (string)\intdiv(\hrtime(true) - $t1, 1000000) . ' ms (ranges ' . (string)\intdiv(RangeScan::$rangesNs, 1000000) . ' ms), regalloc', $t1 - $t0);
        if (isset(self::$prof[$lf->symbol])) {
            self::$prof[$lf->symbol][3] = \intdiv(\hrtime(true) - $t0, 1000);
        }
        $c = self::category($lf);
        self::$cat[$c] = (self::$cat[$c] ?? 0) + \intdiv(\hrtime(true) - $t0, 1000);
        return $insts;
    }

    /**
     * One function through the inline loop (in call-graph order, or in a `-j` worker once its {@see Inline::deps} are
     * final): unpark, the compile cache, inline, optimize; a function no caller can inline is selected at once.
     * Returns 'H' (a cache hit: its LIR refilled, its machine code in {@see $sel}), 'E' (selected, {@see $early}) or
     * 'I' (optimized, kept for its callers to copy).
     */
    private static function step(LirFunc $lf): string
    {
        $inl = self::$inl;
        $p = self::$cur;
        if ($inl === null || $p === null) {
            throw new \LogicException('native: inline loop without a link');
        }
        $cache = self::$openCache;
        $sym = $lf->symbol;
        $t0 = \hrtime(true);
        if (self::$profOn) {
            self::$prof[$sym] = [$inl->size0($sym), 0, 0, 0, \implode(',', $inl->deps($lf))];
        }
        if ($lf->parked !== null) {
            $al = self::$assertLeaves;
            self::unpark($lf, self::$leaves0, $al !== null && !isset(self::$tolerant[$sym]) ? $al : null, $p->assertData);
            self::$us['unpark'] = (self::$us['unpark'] ?? 0) + \intdiv(\hrtime(true) - $t0, 1000);
        }
        // every call that may leave an exception pending is checked (EhVerify) here, per function, once its body is whole:
        // the skeleton holds each call and the op after it, so this is the check the link start once ran over every skeleton
        EhVerify::check([$lf], self::$leaves);
        $takes = self::$inline && $inl->takes($lf);
        if ($cache !== null) {
            $k = $cache->key(PartCache::encodeLir($lf), ($takes ? 'T' : 'N') . $inl->calleeState($lf, self::$keys, $takes));
            self::$keys[$sym] = $k;
            $hit = $cache->get($k);
            // a stub replays only where no call site of this program could inline the body
            if ($hit !== null && $hit[0] < 0 && $inl->inlinable($sym, -$hit[0])) {
                $cache->hits--;
                $cache->misses++;
                $hit = null;
            }
            if ($hit !== null) {
                PartCache::decodeLir($hit[1], $lf);
                self::$sel[$sym] = $hit[2];
                self::$hitLir = $hit[1];
                $inl->done($lf, \abs($hit[0]));
                if (self::$objOn && $hit[2] === PartCache::UNSELECTED && $p->text !== null) {
                    // every function is selected in its object: an entry that was inlined everywhere gains its code now
                    self::$put[$sym] = true;
                    self::$sel[$sym] = self::code($lf, $p->text)->wire();
                    PartCache::decodeLir($hit[1], $lf);
                }
                self::$us['cache'] = (self::$us['cache'] ?? 0) + \intdiv(\hrtime(true) - $t0, 1000);
                return 'H';
            }
            self::$us['cache'] = (self::$us['cache'] ?? 0) + \intdiv(\hrtime(true) - $t0, 1000);
            $t0 = \hrtime(true);
            $tr = (string)\getenv('NBE_CACHE_TRACE');
            if ($tr !== '') {
                // debug: a miss's key input, one file per function (compare two compiles: debugging.md)
                \file_put_contents($tr . '/' . \str_replace('/', '_', $sym), PartCache::encodeLir($lf) . "\n--\n" . ($takes ? 'T' : 'N') . $inl->calleeState($lf, self::$keys, $takes));
            }
        }
        if (self::$inline && $inl->into($lf)) {
            EhVerify::check([$lf], self::$leaves);
        }
        $t1 = \hrtime(true);
        $pre = (string)\getenv('NBE_DUMP_PRE');
        if ($pre !== '' && \crc32($lf->symbol) % 8 === 0) {
            // debug: one function in eight as Optimize receives it, for NBE_OPT_BENCH (debugging.md)
            $t = PartCache::encodeLir($lf);
            \file_put_contents($pre . '.' . (string)\getmypid(), (string)\strlen($t) . "\n" . $t, \FILE_APPEND);
            $t1 = \hrtime(true);
        }
        Optimize::run($lf);
        $t2 = \hrtime(true);
        $inl->done($lf);
        if ($cache !== null) {
            self::$put[$sym] = true;
        }
        self::$us['inline'] = (self::$us['inline'] ?? 0) + \intdiv($t1 - $t0 + \hrtime(true) - $t2, 1000);
        self::$us['opt'] = (self::$us['opt'] ?? 0) + \intdiv($t2 - $t1, 1000);
        self::slow($lf, 'inline+opt', \hrtime(true) - $t0);
        $size = Inline::size($lf);
        if (self::$profOn) {
            self::$prof[$sym][1] = $size;
            self::$prof[$sym][2] = \intdiv(\hrtime(true) - $t0, 1000);
        }
        $c = self::category($lf);
        self::$cat[$c] = (self::$cat[$c] ?? 0) + \intdiv(\hrtime(true) - $t0, 1000);
        if ($p->text !== null && !$inl->inlinable($sym, $size)) {
            // no caller can inline it: selected now (selection depends on the function alone), its LIR released;
            // what it references is kept for the liveness walk
            if (self::$worker) {
                self::$stub = PartCache::encodeStub($lf);
            } elseif (!self::$objOn) {
                self::$refs[$sym] = self::references($lf);
            }
            if (self::$objOn) {
                self::$wire[$sym] = self::code($lf, $p->text)->wire();
            } else {
                self::$early[$sym] = self::code($lf, $p->text);
            }
            $lf->blocks = [];
            return 'E';
        }
        if (self::$objOn && $p->text !== null) {
            // objects mode: selected too (its object holds every function of its chunk), from a copy: selection
            // reorders the entry block, and callers copy the optimized body
            self::$snap = PartCache::encodeLir($lf);
            self::$wire[$sym] = self::code($lf, $p->text)->wire();
            PartCache::decodeLir(self::$snap, $lf);
        }
        return 'I';
    }

    /** Lowered ops below which {@see linkParallel} is not worth its forks (NBE_PAR_MIN overrides, for tests) */
    private const PAR_MIN = 200000;

    /** @param LirFunc[] $lirs */
    private static function parallelWorth(array $lirs, Inline $inl): bool
    {
        $env = \getenv('NBE_PAR_MIN');
        $min = \is_string($env) && $env !== '' ? (int)$env : self::PAR_MIN;
        $total = 0;
        foreach ($lirs as $lf) {
            $total += $inl->size0($lf->symbol);
            if ($total >= $min) {
                return true;
            }
        }
        return false;
    }

    /** @var array<int, array<string, bool>> {@see linkParallel}: worker (-1: this process) → final bodies it holds */
    private static array $has = [];
    /** @var array<string, int> {@see linkParallel}: symbol → final size */
    private static array $fsize = [];
    /** @var array<string, string> {@see linkParallel}: symbol → the LIR its callers copy (or a hit's), decoded when the loop ends */
    private static array $bodies = [];

    /**
     * The inline loop in {@see $jobs} forked workers (docs/design/native/parallel.md). A function is ready once its
     * {@see Inline::deps} are final; ready functions go, highest first (the longest chain of callers above them), in
     * batches to idle workers, with the final bodies of the deps the worker has not seen yet. A worker runs {@see step}
     * over each and answers per function: its final size, cache key, the LIR its callers copy (or a stub: scopes and
     * references), and the machine code of an early-selected function. Each function's result depends on its deps
     * alone, so the output is the same for any `-j` and any schedule. A worker that dies or throws leaves its batch to
     * this process, which runs it in process and so reports the same error.
     */
    /** @param array<string, list<string>> $pre chunk-cache hits ({@see chunkHits}): final from the start, never scheduled */
    private static function linkParallel(Inline $inl, array $pre = []): void
    {
        $order = $inl->order();
        $m = \count($order);
        /** @var array<string, int> $idx */
        $idx = [];
        foreach ($order as $i => $lf) {
            $idx[$lf->symbol] = $i;
        }
        /** @var array<int, list<int>> $callers */
        $callers = [];
        /** @var list<int> $pend */
        $pend = [];
        foreach ($order as $i => $lf) {
            $c = 0;
            if (!isset($pre[$lf->symbol])) {
                foreach ($inl->deps($lf) as $d) {
                    if (isset($pre[$d])) {
                        continue;
                    }
                    $callers[$idx[$d]][] = $i;
                    $c++;
                }
            }
            $pend[] = $c;
        }
        // priority: the lowered size of the longest chain of callers above (callers come later in the order)
        /** @var list<int> $height */
        $height = \array_fill(0, $m, 0);
        for ($i = $m - 1; $i >= 0; $i--) {
            $mx = 0;
            foreach ($callers[$i] ?? [] as $c) {
                if ($height[$c] > $mx) {
                    $mx = $height[$c];
                }
            }
            $height[$i] = $mx + $inl->size0($order[$i]->symbol) + 20;
        }
        $heap = new ReadyHeap($height);
        foreach ($pend as $i => $c) {
            if ($c === 0 && !isset($pre[$order[$i]->symbol])) {
                $heap->push($i);
            }
        }
        $n = self::$jobs;
        /** @var list<int> $jobFd parent → worker */
        $jobFd = [];
        /** @var list<int> $resFd worker → parent */
        $resFd = [];
        /** @var list<int> $pids */
        $pids = [];
        for ($w = 0; $w < $n; $w++) {
            $jp = Wire::pipe();
            $rp = Wire::pipe();
            if ($jp === [] || $rp === []) {
                break;
            }
            $pid = \pcntl_fork();
            if ($pid === 0) {
                Wire::close($jp[1]);
                Wire::close($rp[0]);
                foreach ($jobFd as $fd) {
                    Wire::close($fd);
                }
                foreach ($resFd as $fd) {
                    Wire::close($fd);
                }
                self::workerLoop($jp[0], $rp[1]);
                \Runtime\Libc\sys_exit_raw(0);
            }
            Wire::close($jp[0]);
            Wire::close($rp[1]);
            if ($pid < 0) {
                Wire::close($jp[1]);
                Wire::close($rp[0]);
                break;
            }
            $jobFd[] = $jp[1];
            $resFd[] = $rp[0];
            $pids[] = $pid;
        }
        $n = \count($pids);
        self::$has = [-1 => []];
        /** @var array<int, list<int>> $busy worker → the batch it runs */
        $busy = [];
        /** @var array<int, bool> $dead */
        $dead = [];
        self::$fsize = [];
        self::$bodies = [];
        foreach ($pre as $sym => $e) {
            $lf = $inl->func((string)$sym);
            if ($lf !== null) {
                self::preFinal($lf, $e, $inl, true);
            }
        }
        $done = \count($pre);
        $tw = \hrtime(true);
        /** @var list<array{0: int, 1: int}> $gev */
        $gev = [[$tw, 0]];
        while ($done < $m) {
            for ($w = 0; $w < $n; $w++) {
                if (isset($busy[$w]) || isset($dead[$w]) || $heap->empty()) {
                    continue;
                }
                $batch = self::batch($heap, $inl, $order);
                self::$has[$w] ??= [];
                if (Wire::send($jobFd[$w], self::job($batch, $order, $inl, $w))) {
                    $busy[$w] = $batch;
                } else {
                    $dead[$w] = true;
                    foreach ($batch as $i) {
                        $heap->push($i);
                    }
                }
            }
            $gev[] = [\hrtime(true), \count($busy)];
            if ($busy === []) {
                if ($heap->empty()) {
                    throw new \LogicException('native: parallel inline loop stalled with ' . (string)($m - $done) . ' functions left');
                }
                // no worker left: this process runs the rest
                $batch = self::batch($heap, $inl, $order);
                $res = self::runJob(self::job($batch, $order, $inl, -1), false);
            } else {
                /** @var list<int> $ws */
                $ws = [];
                /** @var list<int> $fds */
                $fds = [];
                foreach ($busy as $w => $_) {
                    $ws[] = $w;
                    $fds[] = $resFd[$w];
                }
                $w = $ws[Wire::ready($fds)];
                $batch = $busy[$w];
                unset($busy[$w]);
                $res = Wire::recv($resFd[$w]);
                if ($res === null || !\str_starts_with($res, '1:R')) {
                    // died or threw: its batch runs here (the same error, reported by this process)
                    $dead[$w] = true;
                    $res = self::runJob(self::job($batch, $order, $inl, -1), false);
                }
            }
            foreach (self::absorb($res) as $sym) {
                $done++;
                foreach ($callers[$idx[$sym]] ?? [] as $c) {
                    if (--$pend[$c] === 0) {
                        $heap->push($c);
                    }
                }
            }
        }
        self::ganttLine('inline loop', $gev, \hrtime(true));
        $cache = self::$openCache;
        for ($w = 0; $w < $n; $w++) {
            if (!isset($dead[$w]) && Wire::send($jobFd[$w], Wire::pack(['Q']))) {
                $counts = Wire::recv($resFd[$w]);
                if ($counts !== null && $cache !== null) {
                    $f = Wire::unpack($counts);
                    if (\count($f) === 5) {
                        $cache->hits += (int)$f[1];
                        $cache->misses += (int)$f[2];
                        $cache->bytesIn += (int)$f[3];
                        $cache->bytesOut += (int)$f[4];
                    }
                }
            }
            Wire::close($jobFd[$w]);
            Wire::close($resFd[$w]);
            $st = 0;
            \pcntl_waitpid($pids[$w], $st);
        }
        self::$us['loop wall'] = \intdiv(\hrtime(true) - $tw, 1000);
        // the bodies callers copied, and the hits: back as LIR for the liveness walk and selection
        $text = self::$bodies;
        self::$bodies = [];
        self::$has = [];
        if (self::$objOn) {
            // objects mode: no liveness walk, no selection after the loop; a body's header carries its debug scopes, and
            // the copyable bodies are what a chunk's cache entry exports ({@see writeChunk}); the final sizes stay
            foreach ($text as $sym => $t) {
                $lf = $inl->func((string)$sym);
                if ($lf !== null && !isset($pre[$sym])) {
                    $lf->parked = null;
                    PartCache::parkedHead($t, $lf);
                }
            }
            self::$exports = $text;
            return;
        }
        self::$fsize = [];
        foreach ($text as $sym => $t) {
            $lf = $inl->func((string)$sym);
            if ($lf !== null) {
                $lf->parked = null;
                PartCache::decodeLir($t, $lf);
            }
        }
    }

    /**
     * Ready functions for one worker: at least one, up to {@see BATCH_OPS} lowered ops or {@see BATCH_FNS} functions.
     * @param LirFunc[] $order
     * @return list<int>
     */
    private static function batch(ReadyHeap $heap, Inline $inl, array $order): array
    {
        /** @var list<int> $out */
        $out = [];
        $ops = 0;
        while (!$heap->empty() && $ops < self::BATCH_OPS && \count($out) < self::BATCH_FNS) {
            $i = $heap->pop();
            $out[] = $i;
            $ops += $inl->size0($order[$i]->symbol) + 20;
        }
        return $out;
    }

    private const BATCH_OPS = 4000;
    private const BATCH_FNS = 64;

    /**
     * A job message: for each dep of the batch the worker does not hold yet, its final size, cache key and (when a
     * caller may copy it) its LIR; then the batch's symbols.
     * @param list<int> $batch
     * @param LirFunc[] $order
     */
    private static function job(array $batch, array $order, Inline $inl, int $w): string
    {
        /** @var list<string> $f */
        $f = ['J'];
        /** @var list<string> $fns */
        $fns = [];
        $nd = 0;
        $deps = '';
        foreach ($batch as $i) {
            $lf = $order[$i];
            $fns[] = $lf->symbol;
            foreach ($inl->deps($lf) as $d) {
                if (isset(self::$has[$w][$d])) {
                    continue;
                }
                self::$has[$w][$d] = true;
                $sz = self::$fsize[$d];
                $deps .= Wire::pack([$d, (string)$sz, self::$keys[$d] ?? '', $inl->inlinable($d, $sz) ? (self::$bodies[$d] ?? '') : '']);
                $nd++;
            }
        }
        foreach ($fns as $s) {
            // a function of this batch is final in the worker once it ran
            self::$has[$w][$s] = true;
        }
        $f[] = (string)$nd;
        $f[] = $deps;
        foreach ($fns as $s) {
            $f[] = $s;
        }
        return Wire::pack($f);
    }

    /** A `-j` worker: runs jobs until the parent says quit, then writes its cache entries and answers its counts. */
    private static function workerLoop(int $in, int $out): void
    {
        self::$worker = true;
        self::$pending = [];
        self::$writer = 0;
        MemTrace::mark('inline worker start');
        while (true) {
            $msg = Wire::recv($in);
            if ($msg === null) {
                return;
            }
            if ($msg === Wire::pack(['Q'])) {
                MemTrace::mark('inline worker end');
                $cache = self::$openCache;
                if ($cache !== null) {
                    self::writeEntries($cache, false);
                    Wire::send($out, Wire::pack(['S', (string)$cache->hits, (string)$cache->misses, (string)$cache->bytesIn, (string)$cache->bytesOut]));
                } else {
                    Wire::send($out, Wire::pack(['S', '0', '0', '0', '0']));
                }
                return;
            }
            try {
                $res = self::runJob($msg, true);
            } catch (\Throwable $e) {
                // the parent runs this batch itself and reports the error
                Wire::send($out, Wire::pack(['X', $e->getMessage()]));
                return;
            }
            if (!Wire::send($out, $res)) {
                return;
            }
        }
    }

    /**
     * Run one job ({@see job}) through {@see step}; the answer per function: symbol, kind, final size, cache key,
     * LIR text (a hit's, a copyable body, or an early-selected function's stub), machine code (a hit's encoded
     * `Inst`s, an early function's {@see CodePiece::wire}), final size, and its NBE_PROFILE times. The phase times
     * of the job close the answer.
     */
    private static function runJob(string $msg, bool $inWorker): string
    {
        $inl = self::$inl;
        if ($inl === null) {
            throw new \LogicException('native: inline loop without a link');
        }
        $f = Wire::unpack($msg);
        $d = Wire::unpack($f[2]);
        for ($k = 0; $k + 3 < \count($d); $k += 4) {
            $g = $inl->func($d[$k]);
            if ($g === null) {
                continue;
            }
            if ($d[$k + 3] !== '') {
                $g->parked = null;
                PartCache::decodeLir($d[$k + 3], $g);
            }
            if ($d[$k + 2] !== '') {
                self::$keys[$d[$k]] = $d[$k + 2];
            }
            $inl->done($g, (int)$d[$k + 1]);
        }
        $us0 = self::$us;
        $cat0 = self::$cat;
        /** @var list<string> $out */
        $out = ['R'];
        for ($k = 3; $k < \count($f); $k++) {
            $lf = $inl->func($f[$k]);
            if ($lf === null) {
                throw new \LogicException('native: worker has no function ' . $f[$k]);
            }
            $sym = $lf->symbol;
            $kind = self::step($lf);
            $lir = '';
            $code = '';
            if ($kind === 'H') {
                $lir = self::$hitLir;
                $code = self::$sel[$sym];
                unset(self::$sel[$sym]);
                self::$hitLir = '';
            } elseif ($kind === 'E') {
                $lir = $inWorker ? self::$stub : PartCache::encodeStub($lf);
                self::$stub = '';
                if (self::$objOn) {
                    $code = self::$wire[$sym];
                    unset(self::$wire[$sym]);
                } else {
                    $code = self::$early[$sym]->wire();
                    unset(self::$early[$sym]);
                }
                unset(self::$refs[$sym]);
            } else {
                $lir = self::$snap !== '' ? self::$snap : PartCache::encodeLir($lf);
                $code = self::$wire[$sym] ?? '';
                unset(self::$wire[$sym]);
            }
            self::$snap = '';
            $size = $inl->finalSize($sym);
            $pr = self::$prof[$sym] ?? [0, 0, 0, 0, ''];
            unset(self::$prof[$sym]);
            \array_push($out, $sym, $kind, (string)$size, self::$keys[$sym] ?? '', $lir, $code, (string)$pr[1], (string)$pr[2], (string)$pr[3]);
        }
        $t = '';
        foreach (self::$us as $k => $v) {
            $t .= $k . '=' . (string)($v - ($us0[$k] ?? 0)) . ',';
        }
        foreach (self::$cat as $k => $v) {
            $t .= $k . '=' . (string)($v - ($cat0[$k] ?? 0)) . ',';
        }
        $out[] = $t;
        if (!$inWorker) {
            // ({@see absorb} adds the job's times back)
            self::$us = $us0;
            self::$cat = $cat0;
        }
        return Wire::pack($out);
    }

    /**
     * Take a worker's answer ({@see runJob}) into this process: keys, sizes, the hits' machine code, the early pieces
     * (their stubs decoded: scopes and references), the copyable bodies as text, the phase times.
     * @return list<string> the functions now final
     */
    private static function absorb(string $res): array
    {
        $inl = self::$inl;
        $p = self::$cur;
        if ($inl === null || $p === null || $p->text === null) {
            throw new \LogicException('native: inline loop without a link');
        }
        $f = Wire::unpack($res);
        /** @var list<string> $out */
        $out = [];
        $n = \count($f);
        for ($k = 1; $k + 9 < $n; $k += 9) {
            $sym = $f[$k];
            $kind = $f[$k + 1];
            self::$fsize[$sym] = (int)$f[$k + 2];
            if ($f[$k + 3] !== '') {
                self::$keys[$sym] = $f[$k + 3];
            }
            $lf = $inl->func($sym);
            if ($lf === null) {
                throw new \LogicException('native: worker answered for an unknown function ' . $sym);
            }
            if ($kind === 'H') {
                self::$sel[$sym] = $f[$k + 5];
                self::$bodies[$sym] = $f[$k + 4];
            } elseif ($kind === 'E' && self::$objOn) {
                // (objects mode: the code goes to its object as it is; of the stub only the header: the debug scopes)
                self::$wire[$sym] = $f[$k + 5];
                $lf->parked = null;
                PartCache::parkedHead($f[$k + 4], $lf);
            } elseif ($kind === 'E') {
                self::$early[$sym] = $p->text->fromWire($f[$k + 5]);
                $lf->parked = null;
                PartCache::decodeLir($f[$k + 4], $lf);
            } else {
                if (self::$openCache !== null) {
                    self::$put[$sym] = true;
                }
                self::$bodies[$sym] = $f[$k + 4];
                if ($f[$k + 5] !== '') {
                    self::$wire[$sym] = $f[$k + 5];
                }
            }
            if (self::$profOn) {
                self::$prof[$sym] = [$inl->size0($sym), (int)$f[$k + 6], (int)$f[$k + 7], (int)$f[$k + 8], \implode(',', $inl->deps($lf))];
            }
            $out[] = $sym;
        }
        foreach (\explode(',', $f[$n - 1]) as $kv) {
            $eq = \strpos($kv, '=');
            if ($eq === false) {
                continue;
            }
            $key = \substr($kv, 0, $eq);
            $v = (int)\substr($kv, $eq + 1);
            if (isset(self::$cat[$key])) {
                self::$cat[$key] += $v;
            } else {
                self::$us[$key] = (self::$us[$key] ?? 0) + $v;
            }
        }
        return $out;
    }

    // Objects mode (docs/design/native/object-chunks.md): one object per lowering chunk, the rest in the program object.
    /** Write one object per lowering chunk plus the program object; set by the driver (not under `--emit-asm`) */
    public static bool $objects = false;
    /** Path prefix of the chunk objects not linked from the cache: `<prefix><n>.o`, n in link order */
    public static string $objPrefix = '';
    /** Every chunk object at its prefix path, cached ones copied (a cross build: the link happens elsewhere) */
    public static bool $objCopy = false;
    /** objects mode in the link in progress */
    private static bool $objOn = false;
    /** The program's main source file (the DWARF unit name): part of a chunk object's key */
    private static string $unit = '';
    /** @var array<string, string> symbol → its lowering chunk's name; absent: the program object's */
    private static array $chunkOf = [];
    /** @var array<string, string> objects mode: symbol → machine code ({@see CodePiece::wire}) of a function of a chunk object */
    private static array $wire = [];
    /** @var array<string, string> objects mode: symbol → the optimized LIR its callers copy, for a chunk's cache entry */
    private static array $exports = [];
    /** @var array<string, list<string>> chunk name → its functions in layout order */
    private static array $members = [];
    /** @var array<string, string> chunk name → its cached object (a hit) */
    private static array $chunkHit = [];
    /** @var array<string, string> chunk name → its cache key */
    private static array $chunkKey = [];
    /** @var array<string, list<string>> symbol → its entry in a hit chunk's bundle ({@see chunkHits}) */
    private static array $hitEnt = [];
    /** The optimized LIR {@see step} copied before selecting a copyable function (objects mode), for its answer */
    private static string $snap = '';

    /**
     * Objects mode: the chunk-cache lookup. Each function's key = its LIR as lowered (the parked form, or the live body of
     * a generated function), whether the inliner takes it, and its callees' state ({@see Inline::chunkState}: their keys,
     * Merkle-style, and the whole-program bits the inliner reads), in call-graph order; a chunk's key = its name, its
     * functions' symbols and keys in layout order, the target and knobs ({@see PartCache::key}), the DWARF switch,
     * NBE_EH_ASSERT and the unit. A hit holds per function what its callers and the program object need (final size,
     * function cache key, the copyable body, code size, marks, scopes); a copyable body it lacks makes it a miss.
     * @param LirFunc[] $lirs
     * @return array<string, list<string>> symbol → bundle entry, for every function of a hit chunk
     */
    private static function chunkHits(array $lirs, Inline $inl, PartCache $cache, bool $assert, self $p): array
    {
        $t0 = \hrtime(true);
        /** @var array<string, string> $k */
        $k = [];
        foreach ($inl->order() as $lf) {
            $body = $lf->parked ?? PartCache::encodeLir($lf);
            $k[$lf->symbol] = \sha1($body . "\x1e" . ($inl->takes($lf) ? 'T' : 'N') . $inl->chunkState($lf, $k));
        }
        /** @var array<string, list<string>> $members */
        $members = [];
        foreach ($lirs as $lf) {
            if (isset(self::$chunkOf[$lf->symbol])) {
                $members[self::$chunkOf[$lf->symbol]][] = $lf->symbol;
            }
        }
        $ctx = "chunk\x1f" . (self::$idSlot !== '' ? 'id' : '') . (Debug::$machoDwarf ? 'dw' : '') . "\x1f" . ($assert ? 'assert' : '') . "\x1f" . self::$unit;
        /** @var array<string, list<string>> $out */
        $out = [];
        $hits = 0;
        /** @var list<string> $missed */
        $missed = [];
        foreach ($members as $cn => $syms) {
            $cn = (string)$cn;
            $in = $cn . "\n";
            foreach ($syms as $sym) {
                $in .= $sym . "\x1f" . $k[$sym] . "\n";
            }
            $ck = $cache->key($ctx, $in);
            self::$chunkKey[$cn] = $ck;
            $b = $cache->getChunk($ck);
            $f = $b === null ? [] : Wire::unpack($b);
            if (\count($f) !== self::BUNDLE_FIELDS * \count($syms) + ($assert ? 1 : 0)) {
                $missed[] = $cn;
                continue;
            }
            if ($assert) {
                // NBE_EH_ASSERT's message data the chunk's object references: a hit replays no body that would emit it (#834)
                $ea = Wire::unpack((string)\array_pop($f));
                for ($x = 0; $x + 1 < \count($ea); $x += 2) {
                    $p->assertData[$ea[$x]] = $ea[$x + 1];
                }
            }
            /** @var array<string, list<string>> $ent */
            $ent = [];
            $ok = true;
            foreach ($syms as $j => $sym) {
                /** @var list<string> $e */
                $e = [];
                for ($x = 0; $x < self::BUNDLE_FIELDS; $x++) {
                    $e[] = $f[$j * self::BUNDLE_FIELDS + $x];
                }
                if ($e[0] !== $sym || ($e[3] === '' && $inl->inlinable($sym, (int)$e[1]))) {
                    $ok = false;
                    break;
                }
                $ent[$sym] = $e;
            }
            if (!$ok) {
                $missed[] = $cn;
                continue;
            }
            $hits++;
            self::$chunkHit[$cn] = $cache->chunkObject($ck);
            foreach ($ent as $sym => $e) {
                $out[(string)$sym] = $e;
            }
        }
        self::$hitEnt = $out;
        $line = 'native chunk cache: ' . (string)$hits . ' of ' . (string)\count($members) . ' chunks hit, ' . (string)\count($out)
            . ' functions final (' . (string)\intdiv(\hrtime(true) - $t0, 1000000) . ' ms)'
            . ($hits > 0 && \count($missed) <= 8 ? ' missed: ' . \implode(', ', $missed) : '');
        \Compile\Stats::line($line);
        if (\getenv('NBE_TIME') === '1') {
            \fwrite(\STDERR, $line . "\n");
        }
        return $out;
    }

    /** The placeholder's data symbol while linking this compiler ({@see BackendId}), else '' */
    private static string $idSlot = '';
    /** @var array<string, string> with {@see $idSlot}: the program object's functions → machine code, encoded */
    private static array $idWire = [];

    /** Function `$sym`'s {@see BackendId::sum} after {@see layoutObjects}, '' when it is no function of the program */
    public static function codeSum(string $sym): string
    {
        if (isset(self::$hitEnt[$sym])) {
            return self::$hitEnt[$sym][9];
        }
        $w = self::$wire[$sym] ?? self::$idWire[$sym] ?? '';
        return $w === '' ? '' : BackendId::sum($w);
    }

    /** Fields of one function in a chunk's bundle: symbol, final size, function cache key, copyable LIR, code size, mark offsets, marks, scopes, instructions, {@see BackendId::sum} when the program is this compiler */
    private const BUNDLE_FIELDS = 10;

    /**
     * A function of a hit chunk made final without running {@see step}: its copyable body (decoded here, or kept as text
     * for the `-j` workers' jobs), final size, function cache key and debug scopes from the bundle.
     * @param list<string> $e
     */
    private static function preFinal(LirFunc $lf, array $e, Inline $inl, bool $par): void
    {
        $sym = $lf->symbol;
        $lf->parked = null;
        $size = (int)$e[1];
        if ($e[3] !== '' && $par) {
            self::$bodies[$sym] = $e[3];
        } elseif ($e[3] !== '') {
            PartCache::decodeLir($e[3], $lf);
        } else {
            $lf->blocks = [];
        }
        $lf->scopes = self::unscopes($e[7]);
        if ($e[2] !== '') {
            self::$keys[$sym] = $e[2];
        }
        if ($par) {
            self::$fsize[$sym] = $size;
        } else {
            $inl->done($lf, $size);
        }
    }

    /**
     * Objects mode, after the inline loop: debug files and scopes of every function; the program object's functions placed
     * in its text in layout order; a chunk function's code kept for its object ({@see emitObjects}) with, when cached, its
     * copyable body.
     * @param LirFunc[] $lirs
     * @param array<string, list<string>> $pre
     */
    private static function layoutObjects(self $p, array $lirs, array $pre, Inline $inl, bool $cached): void
    {
        $text = $p->text;
        if ($text === null) {
            throw new \LogicException('native: objects mode without a text');
        }
        foreach ($lirs as $lf) {
            $sym = $lf->symbol;
            if ($lf->file !== '') {
                $p->debug->files[$sym] = $lf->file;
            }
            if ($lf->scopes !== []) {
                $p->debug->scopes[$sym] = $lf->scopes;
            }
            $cn = self::$chunkOf[$sym] ?? null;
            if ($cn !== null) {
                self::$members[$cn][] = $sym;
            }
            if (isset($pre[$sym])) {
                $lf->blocks = [];
                continue;
            }
            $w = self::$wire[$sym] ?? self::$sel[$sym] ?? null;
            unset(self::$sel[$sym]);
            if ($w === null || $w === PartCache::UNSELECTED) {
                throw new \LogicException('native: objects mode: no machine code for ' . $sym);
            }
            if ($cn === null) {
                unset(self::$wire[$sym]);
                if (self::$idSlot !== '') {
                    self::$idWire[$sym] = $w;
                }
                $text->put($sym, $text->fromWire($w));
            } else {
                self::$wire[$sym] = $w;
                if ($cached && !isset(self::$exports[$sym]) && $lf->blocks !== [] && $inl->inlinable($sym, self::finalSize($sym, $inl))) {
                    self::$exports[$sym] = PartCache::encodeLir($lf);
                }
            }
            $lf->blocks = [];
        }
    }

    /** A function's final size: the `-j` loop's answer, or the inliner's (in process) */
    private static function finalSize(string $sym, Inline $inl): int
    {
        return self::$fsize[$sym] ?? $inl->finalSize($sym);
    }

    /**
     * Objects mode, once the program's debug names are known: write every chunk object that is not cached (in forked
     * writers under `-j`), and index every function of every object in link order — the program object's first, then the
     * chunks by name — for the crash table ({@see $index}).
     */
    private static function emitObjects(self $p): void
    {
        if (!self::$objOn) {
            return;
        }
        self::$objOn = false;
        $text = $p->text;
        if ($text === null) {
            return;
        }
        $p->shared = true;
        $index = new Text();
        $index->indexAll($text);
        $members = self::$members;
        \ksort($members, \SORT_STRING);
        $cache = self::$openCache;
        $prefix = self::$objPrefix !== '' ? self::$objPrefix : \sys_get_temp_dir() . '/nbe-obj-' . (string)\getmypid() . '-';
        /** @var list<array{string, string}> $todo chunk, object path */
        $todo = [];
        /** @var list<string> $paths */
        $paths = [];
        $n = 0;
        foreach ($members as $cn => $syms) {
            $cn = (string)$cn;
            $own = $prefix . (string)$n . '.o';
            $n++;
            if (isset(self::$chunkHit[$cn])) {
                $path = self::$chunkHit[$cn];
                if (self::$objCopy) {
                    if (!@\copy($path, $own)) {
                        throw new \RuntimeException('cannot write ' . $own);
                    }
                    $path = $own;
                }
                foreach ($syms as $sym) {
                    $e = self::$hitEnt[$sym];
                    $index->index($sym, (int)$e[4], $e[5], $e[6]);
                    $p->instCount += (int)$e[8];
                }
            } else {
                $path = $cache !== null && isset(self::$chunkKey[$cn]) && !self::$objCopy ? $cache->chunkObject(self::$chunkKey[$cn]) : $own;
                foreach ($syms as $sym) {
                    $w = Wire::unpack(self::$wire[$sym]);
                    $index->index($sym, \strlen($w[0]), $w[3], $w[4]);
                    $p->instCount += (int)$w[5];
                }
                $todo[] = [$cn, $path];
            }
            $paths[] = $path;
        }
        MemTrace::mark('chunks indexed', 'todo=' . (string)\count($todo));
        self::writeChunks($p, $todo, $members);
        $p->objectPaths = $paths;
        $p->index = $index;
        self::$wire = [];
        self::$exports = [];
        self::$members = [];
        self::$hitEnt = [];
        self::$fsize = [];
    }

    /**
     * Write the chunk objects `$todo` (chunk, path): in up to {@see $jobs} forked writers, largest first to the least
     * loaded; a chunk a writer did not write (it failed) is written here, which reports the error.
     * @param list<array{string, string}> $todo
     * @param array<string, list<string>> $members
     */
    private static function writeChunks(self $p, array $todo, array $members): void
    {
        foreach ($todo as [$cn, $path]) {
            if (!isset(self::$chunkKey[$cn]) || self::$openCache === null || $path !== self::$openCache->chunkObject(self::$chunkKey[$cn])) {
                // (a stale file at a prefix path must not pass for a written one)
                @\unlink($path);
            }
        }
        $n = \min(self::$jobs, \count($todo));
        if ($n >= 2) {
            /** @var array<int, int> $size */
            $size = [];
            foreach ($todo as $i => [$cn, $_p]) {
                $sz = 0;
                foreach ($members[$cn] as $sym) {
                    $sz += \strlen(self::$wire[$sym]);
                }
                $size[$i] = $sz;
            }
            \arsort($size);
            /** @var array<int, list<int>> $share */
            $share = [];
            /** @var list<int> $load */
            $load = \array_fill(0, $n, 0);
            foreach ($size as $i => $sz) {
                $w = 0;
                for ($j = 1; $j < $n; $j++) {
                    if ($load[$j] < $load[$w]) {
                        $w = $j;
                    }
                }
                $share[$w][] = $i;
                $load[$w] += $sz;
            }
            /** @var list<int> $pids */
            $pids = [];
            for ($w = 0; $w < $n; $w++) {
                $pid = \pcntl_fork();
                if ($pid === 0) {
                    try {
                        foreach ($share[$w] ?? [] as $i) {
                            self::writeChunk($p, $todo[$i][0], $members[$todo[$i][0]], $todo[$i][1]);
                        }
                    } catch (\Throwable $e) {
                        // the parent writes what is missing and reports the error itself
                    }
                    \Runtime\Libc\sys_exit_raw(0);
                }
                if ($pid > 0) {
                    $pids[] = $pid;
                }
            }
            foreach ($pids as $pid) {
                $st = 0;
                \pcntl_waitpid($pid, $st);
            }
        }
        foreach ($todo as [$cn, $path]) {
            if (!\is_file($path)) {
                self::writeChunk($p, $cn, $members[$cn], $path);
            }
        }
    }

    /**
     * One chunk object from its functions' code, and with the cache on its bundle ({@see chunkHits}) beside the object in
     * the cache directory.
     * @param list<string> $syms
     */
    private static function writeChunk(self $p, string $cn, array $syms, string $path): void
    {
        $t = new Text();
        foreach ($syms as $sym) {
            $t->put($sym, $t->fromWire(self::$wire[$sym]));
        }
        $tmp = $path . '.tmp' . (string)\getmypid();
        if (Target::$linux) {
            Elf\ObjectWriter::writeObject($tmp, [], [], [], [], [], [], $p->debug, $t, true);
        } else {
            MachO\ObjectWriter::writeObject($tmp, [], [], [], [], [], [], $p->debug, $t, true);
        }
        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);
            throw new \RuntimeException('cannot write ' . $path);
        }
        $cache = self::$openCache;
        $inl = self::$inl;
        $ck = self::$chunkKey[$cn] ?? '';
        if ($cache === null || $inl === null || $ck === '') {
            return;
        }
        $obj = $cache->chunkObject($ck);
        if ($obj !== $path) {
            $ot = $obj . '.tmp' . (string)\getmypid();
            if (!@\copy($path, $ot) || !@\rename($ot, $obj)) {
                @\unlink($ot);
                return;
            }
        }
        /** @var list<string> $f */
        $f = [];
        foreach ($syms as $sym) {
            $w = Wire::unpack(self::$wire[$sym]);
            $fs = self::finalSize($sym, $inl);
            \array_push($f, $sym, (string)$fs, self::$keys[$sym] ?? '', $inl->inlinable($sym, $fs) ? (self::$exports[$sym] ?? '') : '',
                (string)\strlen($w[0]), $w[3], $w[4], self::scopesText($p->debug->scopes[$sym] ?? []), $w[5],
                self::$idSlot !== '' ? BackendId::sum(self::$wire[$sym]) : '');
        }
        if (self::$assertLeaves !== null) {
            /** @var list<string> $ea */
            $ea = [];
            foreach ($p->assertData as $k => $v) {
                \array_push($ea, (string)$k, $v);
            }
            $f[] = Wire::pack($ea);
        }
        $cache->putChunk($ck, Wire::pack($f));
    }

    /** @param array<int, array{string, int, int}> $sc */
    private static function scopesText(array $sc): string
    {
        $s = '';
        foreach ($sc as $id => [$callee, $parent, $line]) {
            $s .= ($s === '' ? '' : "\x1b") . (string)$id . "\x1c" . $callee . "\x1c" . (string)$parent . "\x1c" . (string)$line;
        }
        return $s;
    }

    /** @return array<int, array{string, int, int}> */
    private static function unscopes(string $s): array
    {
        /** @var array<int, array{string, int, int}> $out */
        $out = [];
        if ($s === '') {
            return $out;
        }
        foreach (\explode("\x1b", $s) as $e) {
            $p = \explode("\x1c", $e);
            $out[(int)$p[0]] = [$p[1], (int)$p[2], (int)$p[3]];
        }
        return $out;
    }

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

    /**
     * Selection of `$todo` by {@see $jobs} forked workers, the functions dealt largest first to the least loaded
     * worker. Each writes its machine code to a file the parent reads back; selection depends on the function alone,
     * so the bytes do not depend on who selected them. A function a worker did not return (it failed) is left to
     * the caller, which selects it in process and so reports the same error.
     * @param LirFunc[] $todo
     * @return array<string, string> symbol → machine code, {@see CodePiece::wire}
     */
    private static function selectParallel(array $todo, Text $text): array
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
                /** @var list<string> $res */
                $res = [];
                try {
                    foreach ($share[$w] ?? [] as $i) {
                        $lf = $todo[$i];
                        $res[] = $lf->symbol;
                        $res[] = self::code($lf, $text)->wire();
                        $lf->blocks = [];
                    }
                    if (self::$openCache !== null) {
                        self::writeEntries(self::$openCache, false);
                    }
                } catch (\Throwable $e) {
                    // the parent selects what is missing and reports the error itself
                }
                \file_put_contents($base . (string)$w, $res === [] ? '' : Wire::pack($res));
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
            $f = Wire::unpack($res);
            for ($k = 0; $k + 1 < \count($f); $k += 2) {
                $out[$f[$k]] = $f[$k + 1];
            }
        }
        return $out;
    }

    /** NBE_RA_BENCH=<file>: time the range scan of one NBE_DUMP_LIR body, print, exit (debugging.md) */
    /**
     * NBE_OPT_BENCH=<prefix>: the bodies NBE_DUMP_PRE wrote (`<prefix>.*`) through Optimize (per pass), range scan and
     * arm64 selection, timed; prints the times, ns per op, and a digest of every optimized body and its instructions
     * (two compilers that agree on it produce the same code for those bodies), then exits.
     */
    private static function optBench(string $prefix): void
    {
        /** @var list<string> $bodies */
        $bodies = [];
        foreach ((array)\glob($prefix . '.*') as $file) {
            $t = (string)\file_get_contents((string)$file);
            $p = 0;
            $n = \strlen($t);
            while ($p < $n) {
                $nl = (int)\strpos($t, "\n", $p);
                $len = (int)\substr($t, $p, $nl - $p);
                $bodies[] = \substr($t, $nl + 1, $len);
                $p = $nl + 1 + $len;
            }
        }
        Optimize::$time = true;
        self::$us = [];
        // the codec alone, every body decoded first and then encoded (no pass between them)
        /** @var list<LirFunc> $all */
        $all = [];
        $t0 = \hrtime(true);
        foreach ($bodies as $body) {
            $h = \explode("\x1f", \substr($body, 0, (int)\strpos($body, "\x1e")));
            $lf = new LirFunc($h[0], $h[1]);
            PartCache::decodeLir($body, $lf);
            $all[] = $lf;
        }
        $t1 = \hrtime(true);
        foreach ($all as $lf) {
            PartCache::encodeLir($lf);
        }
        self::addUs('codec.decode', \intdiv($t1 - $t0, 1000));
        self::addUs('codec.encode', \intdiv(\hrtime(true) - $t1, 1000));
        $all = [];
        $ops = 0;
        $dig = '';
        $isel = new Arm64\Isel();
        foreach ($bodies as $body) {
            $h = \explode("\x1f", \substr($body, 0, (int)\strpos($body, "\x1e")));
            $lf = new LirFunc($h[0], $h[1]);
            $t0 = \hrtime(true);
            PartCache::decodeLir($body, $lf);
            self::addUs('decode', \intdiv(\hrtime(true) - $t0, 1000));
            $ops += Inline::size($lf);
            // what parking a lowered body costs: its encoding and its skeleton (over a second copy: the skeleton drops the blocks)
            $t0 = \hrtime(true);
            PartCache::encodeLir($lf);
            $t1 = \hrtime(true);
            self::addUs('park.encode', \intdiv($t1 - $t0, 1000));
            PartCache::encodeLir($lf);
            self::addUs('park.encode2', \intdiv(\hrtime(true) - $t1, 1000));
            $sk = new LirFunc($h[0], $h[1]);
            PartCache::decodeLir($body, $sk);
            $t0 = \hrtime(true);
            Skel::park($sk, true);
            self::addUs('park.skel', \intdiv(\hrtime(true) - $t0, 1000));
            Optimize::run($lf);
            $dig = \md5($dig . PartCache::encodeLir($lf));
            $t0 = \hrtime(true);
            $lf = Fuse::run(IfConvert::run($lf));
            $t1 = \hrtime(true);
            self::addUs('ifconv', \intdiv($t1 - $t0, 1000));
            $t0 = $t1;
            $ra = RangeScan::run($lf);
            $t1 = \hrtime(true);
            $insts = $isel->select($lf, $ra);
            $t2 = \hrtime(true);
            self::addUs('ranges', \intdiv(RangeScan::$rangesNs, 1000));
            self::addUs('scan', \intdiv($t1 - $t0 - RangeScan::$rangesNs, 1000));
            self::addUs('isel', \intdiv($t2 - $t1, 1000));
            $dig = \md5($dig . \implode(',', $insts->op) . \implode(',', $insts->r) . \implode(',', $insts->imm) . \implode(',', $insts->sym));
        }
        $total = 0;
        $line = 'opt bench: ' . (string)\count($bodies) . ' functions, ' . (string)$ops . " ops\n";
        foreach (self::$us as $k => $v) {
            $total += $k === 'decode' ? 0 : $v;
            $line .= \sprintf("  %-14s %8d ms %7d ns/op\n", $k, \intdiv($v, 1000), $ops > 0 ? \intdiv($v * 1000, $ops) : 0);
        }
        \fwrite(\STDERR, $line . '  total (no decode) ' . (string)\intdiv($total, 1000) . ' ms, digest ' . $dig . "\n");
        exit(0);
    }

    private static function raBench(string $file): void
    {
        $t = (string)\file_get_contents($file);
        $h = \explode("\x1f", \substr($t, 0, (int)\strpos($t, "\x1e")));
        $lf = new LirFunc($h[0], $h[1]);
        PartCache::decodeLir($t, $lf);
        RangeScan::rematConsts($lf);
        $t0 = \hrtime(true);
        $rg = Ranges::compute($lf);
        $t1 = \hrtime(true);
        $hl = Ranges::compute($lf, 0);
        $t2 = \hrtime(true);
        $diff = 0;
        foreach ($rg->start as $v => $sv) {
            if ($sv !== $hl->start[$v] || $rg->end[$v] !== $hl->end[$v]) {
                $diff++;
            }
        }
        $lf2 = new LirFunc($h[0], $h[1]);
        PartCache::decodeLir($t, $lf2);
        $t3 = \hrtime(true);
        $ra = RangeScan::run($lf2);
        $t4 = \hrtime(true);
        \fwrite(\STDERR, 'ra bench ' . $lf->symbol . ': ' . (string)\count($lf->blocks) . ' blocks, ' . (string)$lf->nextVreg . ' vregs (after remat), '
            . (string)\count($rg->seg) . ' segment ints; exact ranges ' . (string)\intdiv($t1 - $t0, 1000000) . ' ms, hulls ' . (string)\intdiv($t2 - $t1, 1000000)
            . ' ms (' . (string)$diff . ' differ), scan ' . (string)\intdiv($t4 - $t3, 1000000) . ' ms, ' . (string)$ra->nSlots . " slots\n");
        // the long-lived vregs (spanning over half the body) by their defining op
        $span = 0;
        foreach ($rg->end as $e) {
            $span = $e > $span ? $e : $span;
        }
        /** @var array<string, int> $by */
        $by = [];
        foreach ($lf->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst >= 0 && $rg->start[$op->dst] >= 0 && 2 * ($rg->end[$op->dst] - $rg->start[$op->dst]) > $span) {
                    $k = $op->op . ($op->op === 'call' ? ' ' . $op->sym : '');
                    $by[$k] = ($by[$k] ?? 0) + 1;
                }
            }
        }
        // the long-lived constants: their def's block, their uses, values
        /** @var array<int, int> $bpos vreg → index of its def's block */
        $bpos = [];
        /** @var array<int, int> $uses */
        $uses = [];
        /** @var array<string, int> $imms */
        $imms = [];
        foreach ($lf->blocks as $bi => $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $uses[$s] = ($uses[$s] ?? 0) + 1;
                }
                if ($op->op === 'const' && $rg->start[$op->dst] >= 0 && 2 * ($rg->end[$op->dst] - $rg->start[$op->dst]) > $span) {
                    $bpos[$op->dst] = $bi;
                    $imms[(string)$op->imm] = ($imms[(string)$op->imm] ?? 0) + 1;
                }
            }
        }
        $entry = 0;
        $one = 0;
        foreach ($bpos as $v => $bi) {
            $entry += $bi === 0 ? 1 : 0;
            $one += ($uses[$v] ?? 0) === 1 ? 1 : 0;
        }
        \arsort($imms);
        $vals = '';
        $nv = 0;
        foreach ($imms as $iv => $ic) {
            $vals .= ' ' . (string)$iv . 'x' . (string)$ic;
            if (++$nv >= 8) {
                break;
            }
        }
        \fwrite(\STDERR, '  long-lived consts: ' . (string)\count($bpos) . ', in the entry block ' . (string)$entry . ', single use ' . (string)$one
            . ', values' . $vals . "\n");
        \arsort($by);
        $n = 0;
        foreach ($by as $k => $c) {
            \fwrite(\STDERR, '  long-lived defs: ' . (string)$c . ' x ' . (string)$k . "\n");
            if (++$n >= 15) {
                break;
            }
        }
        exit(0);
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
     * @param array<string, string[]> $refs
     * @param string[] $roots what a library exports; what the linked libraries call
     * @return LirFunc[]
     */
    private static function live(array $lirs, array $relocs, array $refs = [], array $roots = []): array
    {
        /** @var array<string, LirFunc> $by */
        $by = [];
        foreach ($lirs as $lf) {
            $by[$lf->symbol] = $lf;
        }
        /** @var string[] $work */
        $work = [Lower::symbol('__main'), Runtime::FLUSH, Runtime::UNCAUGHT, CrashTrace::INIT, StdRuntime::START];
        foreach ($roots as $s) {
            $work[] = $s;
        }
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

    /** @var array<string, string> {@see references}' shared names, for one link */
    private static array $names = [];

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
        // (one string per name program-wide: the function's own decoded copies are kept until the liveness walk)
        /** @var string[] $names */
        $names = [];
        foreach ($out as $s => $_) {
            $s = (string)$s;
            $names[] = self::$names[$s] ??= $s;
        }
        return $names;
    }

    /**
     * Does any function set or test the pending-exception register? Then `main` guards x28 and
     * `__nrt_uncaught` is linked. Raise sites are lowered into the user functions, never a helper alone.
     * @param LirFunc[] $lirs
     */
    private static function raises(array $lirs): bool
    {
        foreach ($lirs as $f) {
            foreach (Skel::view($f) as $b) {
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
