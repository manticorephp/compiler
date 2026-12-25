<?php

namespace Compile\Native;

/**
 * LIR inliner (docs/design/native/inliner.md): one bottom-up sweep over the program's call graph.
 * {@see order} lists the functions callees first (Tarjan SCCs); `Program::link` inlines into each
 * function the call sites whose callee is already final, then optimizes it once.
 */
final class Inline
{
    /** @var array<string, LirFunc> symbol → function */
    private array $bySym = [];
    /** @var array<string, int> symbol → its SCC id (Tarjan) */
    private array $scc = [];
    /** @var array<string, bool> symbol → member of a non-trivial SCC, or calls itself */
    private array $recursive = [];
    /** @var LirFunc[] callees first */
    private array $order = [];
    /** @var array<string, int> */
    private array $index = [];
    /** @var array<string, int> */
    private array $low = [];
    /** @var string[] */
    private array $stack = [];
    /** @var array<string, bool> */
    private array $onStack = [];
    private int $counter = 0;
    private int $sccCount = 0;

    /**
     * @param LirFunc[] $fns
     * @param array<string, bool> $leaves EhVerify::leaves over the whole program
     * @param array<string, array<int, string>> $relocs data symbol → offset → symbol stored there
     */
    public function __construct(array $fns, array $leaves = [], array $relocs = [])
    {
        $this->leaves = $leaves;
        foreach ($fns as $f) {
            $this->bySym[$f->symbol] = $f;
            /** @var array<string, bool> $cs */
            $cs = [];
            // (the ops but terminators, which call nothing: no transient skeleton blocks)
            foreach (Skel::ops($f) as $op) {
                foreach (self::callees($op) as $w) {
                    $cs[$w] = true;
                }
                if ($op->isCall() || $op->op === 'adr') {
                    foreach ($op->op === 'calli' ? self::callees($op) : [$op->sym] as $s) {
                        $this->refs[$s] = ($this->refs[$s] ?? 0) + 1;
                        if ($op->isCall()) {
                            $this->maxArgs[$s] = \max($this->maxArgs[$s] ?? 0, \count($op->srcs));
                        }
                    }
                }
            }
            /** @var list<string> $cl */
            $cl = [];
            foreach ($cs as $w => $_) {
                $cl[] = (string)$w;
            }
            $this->calls[$f->symbol] = $cl;
        }
        foreach ($relocs as $at) {
            foreach ($at as $s) {
                $this->refs[$s] = ($this->refs[$s] ?? 0) + 1;
            }
        }
        $this->hotFns($relocs);
        foreach ($fns as $f) {
            if (!isset($this->index[$f->symbol])) {
                $this->strong($f->symbol);
            }
        }
        foreach ($fns as $f) {
            $this->size0[$f->symbol] = self::size($f);
            $sc = $this->scc[$f->symbol];
            /** @var array<string, bool> $ds */
            $ds = [];
            foreach ($this->calls[$f->symbol] as $w) {
                if (isset($this->bySym[$w]) && $this->scc[$w] !== $sc && !self::outlined($w)) {
                    $ds[$w] = true;
                }
            }
            /** @var string[] $dl */
            $dl = [];
            foreach ($ds as $w => $_) {
                $dl[] = (string)$w;
            }
            $this->deps[$f->symbol] = $dl;
        }
        $this->calls = [];
    }

    /** @var array<string, list<string>> symbol → the functions it may call, first use first (the constructor's call graph) */
    private array $calls = [];

    /** @var array<string, int> symbol → size as lowered ({@see size} before optimization) */
    private array $size0 = [];

    /** `$sym`'s size as lowered: the scheduling estimate of its cost (`Program::linkParallel`). */
    public function size0(string $sym): int
    {
        return $this->size0[$sym] ?? 0;
    }

    /** `$sym`'s size once final ({@see done}), 0 before. */
    public function finalSize(string $sym): int
    {
        return $this->size[$sym] ?? 0;
    }

    public function func(string $sym): ?LirFunc
    {
        return $this->bySym[$sym] ?? null;
    }

    /**
     * The program functions `$f` calls that {@see into} could copy, outside its own SCC (a member never copies another,
     * {@see isRecursive}): what must be final before `$f` is optimized. Each function's result depends on them alone,
     * so `Program::linkParallel` may optimize any functions whose deps are final, in any order and process.
     * @return string[]
     */
    public function deps(LirFunc $f): array
    {
        return $this->deps[$f->symbol] ?? [];
    }

    /** @var array<string, string[]> symbol → {@see deps}, taken from the skeletons by the constructor */
    private array $deps = [];

    /** @return LirFunc[] every function, callees before callers (an SCC's members together) */
    public function order(): array
    {
        return $this->order;
    }

    public function isRecursive(string $sym): bool
    {
        return $this->recursive[$sym] ?? false;
    }

    /**
     * Program functions `$op` may call: its `call` symbol, or a `calli`'s target list.
     * @return string[]
     */
    public static function callees(LirOp $op): array
    {
        if (!$op->isCall() || $op->sym === '') {
            return [];
        }
        return $op->op === 'calli' ? \explode(',', $op->sym) : [$op->sym];
    }

    private function strong(string $v): void
    {
        $this->index[$v] = $this->counter;
        $this->low[$v] = $this->counter;
        $this->counter++;
        $this->stack[] = $v;
        $this->onStack[$v] = true;
        foreach ($this->calls[$v] as $w) {
            // an outlined slow half is never inlined, so a cycle through it (release → slow → drop fn →
            // release) makes nothing recursive: the fast half above it still inlines
            if (!isset($this->bySym[$w]) || self::outlined($w)) {
                continue;
            }
            if ($w === $v) {
                $this->recursive[$v] = true;
            }
            if (!isset($this->index[$w])) {
                $this->strong($w);
                $this->low[$v] = \min($this->low[$v], $this->low[$w]);
            } elseif ($this->onStack[$w] ?? false) {
                $this->low[$v] = \min($this->low[$v], $this->index[$w]);
            }
        }
        if ($this->low[$v] !== $this->index[$v]) {
            return;
        }
        /** @var string[] $members */
        $members = [];
        do {
            $w = \array_pop($this->stack);
            $this->onStack[$w] = false;
            $this->scc[$w] = $this->sccCount;
            $members[] = $w;
        } while ($w !== $v);
        $this->sccCount++;
        foreach ($members as $m) {
            if (\count($members) > 1) {
                $this->recursive[$m] = true;
            }
            $this->order[] = $this->bySym[$m];
        }
    }

    /** Never inlined: the entry and the uncaught handler run once, from `main`. */
    private const NEVER = ['php___main' => true, Runtime::UNCAUGHT => true, Runtime::CHECK_FAIL => true];
    /** ponytail: fixed thresholds (inliner.md §4), tuned once; NBE_INLINE overrides for measurement only */
    public static int $always = 8;
    public static int $loopPer = 16;
    public static int $loopMax = 48;
    public static int $single = 120;
    public static int $callerMax = 3000;
    /** A caller grows by at most this percentage of its own size plus {@see $growAdd} (one function's budget, independent of the rest of the program) */
    public static int $growPct = 40;
    public static int $growAdd = 100;
    public static int $maxFrameSlots = 128;
    /** NBE_INLINE_TRACE=1: one stderr line per considered site */
    public static bool $trace = false;

    /** @var array<string, bool> symbol → final (optimized), may be copied */
    private array $final = [];
    /** @var array<string, int> symbol → size of the final body */
    private array $size = [];
    /** @var array<string, array<int, int>> symbol → ret block id → EhVerify state */
    private array $rets = [];
    /** @var array<string, array<int, bool>> symbol → hot block ids */
    private array $hot = [];
    /** @var array<string, int> symbol → references (call sites, calli lists, adr, data relocations) */
    private array $refs = [];
    /** @var array<string, bool> */
    private array $leaves;

    /** @var array<string, bool> functions that run on a hot path ({@see hotFns}) */
    private array $hotFn = [];
    /** @var array<string, array<int, int>> callee → vreg → number of defs */
    private array $defs = [];
    /** @var array<int, LirBlock[]> block id → the inlined blocks laid out after it (one {@see into}) */
    private array $after = [];
    /** @var LirBlock[] inlined cold blocks, laid out last */
    private array $cold = [];

    /**
     * A helper written as the fast path of a split pair, inlined at every hot site whatever its size: the pooled
     * object allocator (pop, header, zeroed props, handle; refill outlined), past the loop tier with its handle take.
     */
    public static function fastPath(string $sym): bool
    {
        return \str_starts_with($sym, ObjectRuntime::NEW_POOLED);
    }
    /** A call to a raise site's out-of-line Throwable builder (`nrt_raise_<id>`): the block is cold, as a `setexc` one. */
    private static function raises(LirOp $op): bool
    {
        return $op->op === 'call' && \str_starts_with($op->sym, 'nrt_raise');
    }

    /** A helper's slow path, split out of its inlinable fast path on purpose (inliner.md §3.3): kept a call. */
    public static function outlined(string $sym): bool
    {
        return $sym === ObjectRuntime::RELEASE_SLOW || $sym === CycleRuntime::ROOT || $sym === CycleRuntime::DYING || $sym === ArrayRuntime::DTOR || $sym === ObjectRuntime::REFILL || $sym === ObjectRuntime::QUAR
            || \str_starts_with($sym, RefRuntime::FREE);
    }

    /**
     * Functions reachable from `__main` through calls in hot blocks, or through a data symbol a hot block takes
     * the address of (a descriptor's drop fn, a method table). The rest (a raise site's constructor, its class
     * defaults, the drop fn of a class only a raise site instantiates) runs only on a cold path and takes no
     * inlining: compile time and size for nothing. A drop-fn `calli` (every drop fn, from the release slow
     * path) does not make them hot: the `new` that takes the class's descriptor does.
     * Empty when `__main` is not in the program (the unit test).
     * @param array<string, array<int, string>> $relocs
     */
    private function hotFns(array $relocs): void
    {
        if (!isset($this->bySym['php___main'])) {
            return;
        }
        /** @var string[] $work */
        $work = ['php___main'];
        while (\count($work) > 0) {
            $sym = \array_pop($work);
            if (isset($this->hotFn[$sym]) || !isset($this->bySym[$sym])) {
                continue;
            }
            $this->hotFn[$sym] = true;
            $g = $this->bySym[$sym];
            $gb = Skel::view($g);
            $hot = self::hotBlocksOf($gb);
            foreach ($gb as $b) {
                if (!isset($hot[$b->id])) {
                    continue;
                }
                foreach ($b->ops as $op) {
                    if ($op->op === 'adr') {
                        $work[] = $op->sym;
                        foreach ($relocs[$op->sym] ?? [] as $c) {
                            $work[] = $c;
                        }
                        continue;
                    }
                    $list = $op->op === 'calli' && \str_contains($op->sym, ',');
                    foreach (self::callees($op) as $c) {
                        if (!$list || !\str_starts_with($c, 'nrt_drop_')) {
                            $work[] = $c;
                        }
                    }
                }
            }
        }
    }

    /** Ops that count toward a body's size: everything but `param` and terminators. */
    public static function size(LirFunc $f): int
    {
        $n = 0;
        if ($f->parked !== null) {
            return Skel::size($f);
        }
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op !== 'param' && !$op->isTerminator() && !$op->isTraceBook()) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * Blocks reachable from the entry without a `chkexc` landing edge and without passing a block that
     * holds `setexc` / `takeexc` (raise sites, pads): the rest is cold.
     * @return array<int, bool> block id → hot
     */
    public static function hotBlocks(LirFunc $f): array
    {
        return self::hotBlocksOf(Skel::view($f));
    }

    /**
     * {@see hotBlocks} over blocks already in hand.
     * @param list<LirBlock> $blocks
     * @return array<int, bool>
     */
    public static function hotBlocksOf(array $blocks): array
    {
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($blocks as $b) {
            $byId[$b->id] = $b;
        }
        /** @var array<int, bool> $hot */
        $hot = [];
        /** @var int[] $work */
        $work = [$blocks[0]->id];
        while (\count($work) > 0) {
            $id = \array_pop($work);
            if (isset($hot[$id])) {
                continue;
            }
            $b = $byId[$id];
            foreach ($b->ops as $op) {
                if ($op->op === 'setexc' || $op->op === 'takeexc' || self::raises($op)) {
                    continue 2;
                }
            }
            $hot[$id] = true;
            $n = \count($b->ops);
            $t = $n > 0 ? $b->ops[$n - 1] : null;
            if ($t !== null && $t->op === 'chkexc') {
                $work[] = $t->t2;
                continue;
            }
            foreach ($b->successors() as $s) {
                $work[] = $s;
            }
        }
        return $hot;
    }

    /** @var array<string, int> symbol → {@see hotSize} */
    private array $hotSz = [];

    /**
     * Ops of `$sym`'s final body outside its raise paths: a block is cold when it raises (`setexc` / `takeexc`), traps,
     * or every successor is cold — a throw site's message and constructor before its `setexc` included, which
     * {@see hotBlocks} (reachability up to the raise) still counts. The cost a copy adds to a loop.
     */
    private function hotSize(string $sym): int
    {
        if (isset($this->hotSz[$sym])) {
            return $this->hotSz[$sym];
        }
        $blocks = Skel::view($this->bySym[$sym]);
        $cold = self::coldBlocks($blocks);
        $n = 0;
        foreach ($blocks as $b) {
            if (!isset($cold[$b->id])) {
                foreach ($b->ops as $op) {
                    if ($op->op !== 'param' && !$op->isTerminator() && !$op->isTraceBook()) {
                        $n++;
                    }
                }
            }
        }
        return $this->hotSz[$sym] = $n;
    }

    /**
     * The raise paths of `$blocks`: a block is cold when it raises (`setexc` / `takeexc`), traps, or every successor is
     * cold (a throw site's message and constructor before its `setexc` included).
     * @param list<LirBlock> $blocks
     * @return array<int, bool> block id → cold
     */
    public static function coldBlocks(array $blocks): array
    {
        /** @var array<int, bool> $cold */
        $cold = [];
        foreach ($blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'setexc' || $op->op === 'takeexc' || $op->op === 'trap' || self::raises($op)) {
                    $cold[$b->id] = true;
                    break;
                }
            }
        }
        do {
            $more = false;
            for ($i = \count($blocks) - 1; $i >= 0; $i--) {
                $b = $blocks[$i];
                if (isset($cold[$b->id])) {
                    continue;
                }
                $succ = $b->successors();
                if ($succ === []) {
                    continue;
                }
                foreach ($succ as $s) {
                    if (!isset($cold[$s])) {
                        continue 2;
                    }
                }
                $cold[$b->id] = true;
                $more = true;
            }
        } while ($more);
        return $cold;
    }

    /**
     * Loop depth per block: the layout loops (back edges from hot blocks, as Licm finds them) around it.
     * @param array<int, bool> $hot
     * @return array<int, int> block id → depth
     */
    public static function depths(LirFunc $f, array $hot): array
    {
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int> $delta position → +1 at a loop's head, -1 after its tail */
        $delta = [];
        foreach ($f->blocks as $j => $b) {
            if (!isset($hot[$b->id])) {
                continue;
            }
            foreach ($b->successors() as $s) {
                if ($index[$s] <= $j) {
                    $delta[$index[$s]] = ($delta[$index[$s]] ?? 0) + 1;
                    $delta[$j + 1] = ($delta[$j + 1] ?? 0) - 1;
                }
            }
        }
        /** @var array<int, int> $out */
        $out = [];
        $d = 0;
        foreach ($f->blocks as $i => $b) {
            $d += $delta[$i] ?? 0;
            $out[$b->id] = $d;
        }
        return $out;
    }


    /** Whether {@see into} considers `$f` at all. */
    public function takes(LirFunc $f): bool
    {
        // ponytail: runtime helpers take no inlining (compile time; their callers inline them); add if a helper loop shows hot
        return !\str_starts_with($f->symbol, '__nrt_') && ($this->hotFn === [] || isset($this->hotFn[$f->symbol]));
    }

    /**
     * Everything outside `$f` that {@see into} reads, for the compile cache (cache.md §2): per callee, sorted, its
     * cache key once final (else `~` in the program, `?` absent), whether it has one reference, is recursive, a leaf.
     * A callee in `$f`'s own SCC is never copied and reads `~` whether done or not, so the state does not depend on
     * the order the SCC's members are optimized in.
     * A function {@see into} does not consider (`$full` false) gets the leaf bits alone: a caller that inlines it
     * reads its ret states ({@see EhVerify::retStates}), which follow them.
     * @param array<string, string> $keys symbol → cache key of the functions done so far
     */
    public function calleeState(LirFunc $f, array $keys, bool $full): string
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach (self::callees($op) as $c) {
                    $seen[$c] = true;
                }
            }
        }
        \ksort($seen);
        $out = '';
        foreach ($seen as $c => $_) {
            $c = (string)$c;
            if (!$full) {
                $out .= $c . (($this->leaves[$c] ?? false) ? ':l' : '') . "\n";
                continue;
            }
            $st = isset($this->final[$c]) && $this->scc[$c] !== $this->scc[$f->symbol] ? ($keys[$c] ?? '!') : (isset($this->bySym[$c]) ? '~' : '?');
            $out .= $c . ':' . $st . (($this->refs[$c] ?? 0) === 1 ? '1' : '') . ($this->isRecursive($c) ? 'r' : '')
                . (($this->leaves[$c] ?? false) ? 'l' : '') . "\n";
        }
        return $out;
    }


    /**
     * Objects mode's key input for `$f` beyond its own LIR (docs/design/native/object-chunks.md), before anything is
     * optimized: per callee, sorted, its key (`$keys`, callees first in {@see order}) when {@see into} may copy it — in
     * the program, outside `$f`'s SCC, not outlined — else `~` in the program, `?` absent; whether it has one reference,
     * is recursive, leaves. Read from the skeleton: before {@see Skel::release}.
     * @param array<string, string> $keys
     */
    public function chunkState(LirFunc $f, array $keys): string
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach (Skel::ops($f) as $op) {
            foreach (self::callees($op) as $c) {
                $seen[$c] = true;
            }
        }
        \ksort($seen);
        $out = '';
        foreach ($seen as $c => $_) {
            $c = (string)$c;
            $st = isset($this->bySym[$c]) ? ($this->scc[$c] !== $this->scc[$f->symbol] && !self::outlined($c) ? ($keys[$c] ?? '!') : '~') : '?';
            $out .= $c . ':' . $st . (($this->refs[$c] ?? 0) === 1 ? '1' : '') . ($this->isRecursive($c) ? 'r' : '')
                . (($this->leaves[$c] ?? false) ? 'l' : '') . "\n";
        }
        return $out;
    }

    /**
     * Mark `$f` final once optimized: a copy carries this body. Its ret states and hot blocks are computed
     * on its first inlining.
     */
    public function done(LirFunc $f, int $size = -1): void
    {
        $this->final[$f->symbol] = true;
        $this->size[$f->symbol] = $size >= 0 ? $size : self::size($f);
    }

    /** @var array<string, int> symbol → most arguments any call site passes it (a copied site passes as many) */
    private array $maxArgs = [];

    /**
     * Whether a call site of this program could pick `$sym` with a final body of `$size` ops: no tier of {@see into}
     * admits a body larger than the `single` / loop caps or than the `always` tier at the widest site. The compile
     * cache keeps only a stub of a body that cannot be inlined, and reuses a stub only where this still holds
     * (cache.md §2).
     */
    public function inlinable(string $sym, int $size): bool
    {
        return self::fastPath($sym) || $size <= \max(self::$single, self::$loopMax, self::$always + 2 + ($this->maxArgs[$sym] ?? 0));
    }

    /**
     * Inline into `$f` the calls the heuristics pick (inliner.md §4). Callees are final; a copied body's
     * own calls are not reconsidered. Returns whether anything changed.
     */
    public function into(LirFunc $f): bool
    {
        if (!$this->takes($f)) {
            return false;
        }
        $any = false;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $k => $op) {
                if ($op->op === 'calli' && $op->sym !== '' && !\str_contains($op->sym, ',') && isset($this->bySym[$op->sym])) {
                    // one possible target (inliner.md §3.4): a direct call, so it can inline
                    // (a typed loop, not array_slice: its prelude body answers a cell-keyed array, which re-keys `LirOp::$srcs`)
                    /** @var list<int> $args */
                    $args = [];
                    for ($i = 1; $i < \count($op->srcs); $i++) {
                        $args[] = $op->srcs[$i];
                    }
                    $op = (new LirOp('call', $op->dst, $args, 0, false, $op->sym))->at($op);
                    $b->ops[$k] = $op;
                }
                if ($op->op === 'call' && isset($this->final[$op->sym])) {
                    $any = true;
                }
            }
        }
        if (!$any) {
            return false;
        }
        $orig = self::size($f);
        $cap = \min(self::$callerMax, \max(2 * $orig, $orig + 300), $orig + \intdiv(self::$growPct * $orig, 100) + self::$growAdd);
        $cur = $orig;
        $hot = self::hotBlocks($f);
        $depth = self::depths($f, $hot);
        /** @var array<int, array{int, int, int, int}> $sites depth, size, block position, op index */
        $sites = [];
        foreach ($f->blocks as $bi => $b) {
            if (!isset($hot[$b->id])) {
                continue;
            }
            foreach ($b->ops as $k => $op) {
                if ($op->op !== 'call' || $op->hasImm || !isset($this->final[$op->sym]) || isset(self::NEVER[$op->sym])
                        || $op->sym === $f->symbol || $this->isRecursive($op->sym) || self::outlined($op->sym)) {
                    continue;
                }
                $sz = $this->size[$op->sym];
                $dp = $depth[$b->id];
                $ok = self::fastPath($op->sym) || $sz - (2 + \count($op->srcs)) <= self::$always
                    || ($dp >= 1 && $sz <= \min(self::$loopPer * $dp, self::$loopMax))
                    || ($dp >= 1 && ($this->refs[$op->sym] ?? 0) === 1 && $sz <= self::$single);
                if (!$ok && $dp >= 1 && $sz <= self::$single) {
                    // a small body behind its raise paths (an overflow / division check's throw): the loop tier by what
                    // runs; the cold part, laid out last, counts a quarter against the caller's growth
                    $hs = $this->hotSize($op->sym);
                    if ($hs <= \min(self::$loopPer * $dp, self::$loopMax)) {
                        $ok = true;
                        $sz = $hs + \intdiv($sz - $hs, 4);
                    }
                }
                if (self::$trace) {
                    \fwrite(\STDERR, 'inline: ' . $f->symbol . ' <- ' . $op->sym . ' depth ' . (string)$dp . ' size ' . (string)$sz
                        . ' refs ' . (string)($this->refs[$op->sym] ?? 0) . ($ok ? ' candidate' : ' no') . "\n");
                }
                if ($ok) {
                    $sites[] = [$dp, $sz, $bi, $k];
                }
            }
        }
        \usort($sites, static fn(array $a, array $b): int => $a[0] !== $b[0] ? $b[0] <=> $a[0] : $a[1] <=> $b[1]);
        /** @var array<int, int[]> $chosen block position → op indexes */
        $chosen = [];
        $slots = $f->frameSlots;
        foreach ($sites as [$dp, $sz, $bi, $k]) {
            $sym = $f->blocks[$bi]->ops[$k]->sym;
            $grow = $sz - 1;
            $fs = $this->bySym[$sym]->frameSlots;
            if ($cur + $grow > $cap || $slots + $fs > self::$maxFrameSlots) {
                continue;
            }
            $cur += $grow;
            $slots += $fs;
            $chosen[$bi][] = $k;
        }
        if ($chosen === []) {
            return false;
        }
        /** @var array<int, LirBlock> $at */
        $at = [];
        foreach ($chosen as $bi => $_) {
            $at[$bi] = $f->blocks[$bi];
        }
        $this->after = [];
        $this->cold = [];
        foreach ($chosen as $bi => $ks) {
            // one pass over the block: each site splits off the ops up to it, the rest moves on
            \sort($ks);
            $ops = $at[$bi]->ops;
            $cur = $at[$bi];
            $start = 0;
            foreach ($ks as $k) {
                /** @var list<LirOp> $pre */
                $pre = [];
                for ($i = $start; $i < $k; $i++) {
                    $pre[] = $ops[$i];
                }
                $cur->ops = $pre;
                $cur = $this->inlineAt($f, $cur, $ops[$k], $ops[$k + 1] ?? null);
                $start = $k + 1;
            }
            /** @var list<LirOp> $rest */
            $rest = [];
            for ($i = $start; $i < \count($ops); $i++) {
                $rest[] = $ops[$i];
            }
            $cur->ops = $rest;
        }
        /** @var LirBlock[] $out */
        $out = [];
        foreach ($f->blocks as $fb) {
            /** @var LirBlock[] $stack */
            $stack = [$fb];
            while (\count($stack) > 0) {
                $nb = \array_pop($stack);
                $out[] = $nb;
                $next = $this->after[$nb->id] ?? [];
                for ($i = \count($next) - 1; $i >= 0; $i--) {
                    $stack[] = $next[$i];
                }
            }
        }
        foreach ($this->cold as $cb) {
            $out[] = $cb;
        }
        $f->blocks = $out;
        return true;
    }

    /** @var array<string, bool> symbol → {@see callsNothing} of its final body */
    private array $quiet = [];

    /** No call and no raise in `$g`: no trace is ever taken while it runs. */
    private static function callsNothing(LirFunc $g): bool
    {
        foreach ($g->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->isCall() || $op->op === 'setexc') {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Drops the callee's name and the call line stored right before a call ({@see LowerExceptions::traceCall}), at the end of `$b`:
     * the call is replaced by a body no trace can see, and the next call writes both again. A line marked `btk` stays.
     */
    private static function dropCallTrace(LirBlock $b): void
    {
        $n = \count($b->ops);
        if ($n === 0 || $b->ops[$n - 1]->op !== 'st' || ($b->ops[$n - 1]->sym !== 'btl' && $b->ops[$n - 1]->sym !== 'btk')) {
            return;
        }
        $line = $b->ops[$n - 1];
        // name store, the line's constant, line store
        $at = $n >= 3 && $b->ops[$n - 3]->op === 'st' && $b->ops[$n - 3]->sym === 'btc' ? $n - 3 : -1;
        /** @var list<LirOp> $kept */
        $kept = [];
        foreach ($b->ops as $i => $op) {
            if ($i !== $at && ($i !== $n - 1 || $line->sym === 'btk')) {
                $kept[] = $op;
            }
        }
        $b->ops = $kept;
    }

    /**
     * `$b` (holding the ops before the call) goes on into a copy of `$call`'s callee (inliner.md §2.2); `$next` is the op
     * after the call. Returns the empty continuation block, which the caller fills with the ops after the call.
     */
    private function inlineAt(LirFunc $f, LirBlock $b, LirOp $call, ?LirOp $next): LirBlock
    {
        $g = $this->bySym[$call->sym];
        $quiet = $this->quiet[$g->symbol] ??= self::callsNothing($g);
        if ($quiet) {
            self::dropCallTrace($b);
        }
        $ov = $f->nextVreg;
        $f->nextVreg += $g->nextVreg;
        $ob = $f->nextBlock;
        $f->nextBlock += $g->nextBlock;
        $os = $f->frameSlots;
        $f->frameSlots += $g->frameSlots;
        foreach ($g->fpr as $v => $_) {
            $f->fpr[$v + $ov] = true;
        }
        foreach ($g->cellVregs as $v => $_) {
            $f->cellVregs[$v + $ov] = true;
        }
        foreach ($g->inlined as $id => $s) {
            $f->inlined[$id + $ob] = $s;
        }
        // inline scopes (debuginfo.md): the callee's body is scope $sc under the call's, its own scopes follow. A
        // callee without a source file (runtime helper, prelude) has no lines of its own: its ops take the call line
        $sc = \count($f->scopes) + 1;
        $f->scopes[$sc] = [$g->symbol, $call->scope, $call->line];
        foreach ($g->scopes as $k => [$cs, $cp, $cl]) {
            $f->scopes[$k + $sc] = [$cs, $cp === 0 ? $sc : $cp + $sc, $cl];
        }
        $fileless = $g->file === '';
        $j = $f->newBlock();
        /** @var int[] $xa */
        $xa = [];
        /** @var int[] $fa */
        $fa = [];
        foreach ($call->srcs as $s) {
            if (isset($f->fpr[$s])) {
                $fa[] = $s;
            } else {
                $xa[] = $s;
            }
        }
        if (!isset($this->defs[$g->symbol])) {
            /** @var array<int, int> $dc */
            $dc = [];
            foreach ($g->blocks as $gb) {
                foreach ($gb->ops as $op) {
                    if ($op->dst >= 0) {
                        $dc[$op->dst] = ($dc[$op->dst] ?? 0) + 1;
                    }
                }
            }
            $this->defs[$g->symbol] = $dc;
        }
        $defs = $this->defs[$g->symbol];
        /** @var array<int, int> $map callee param vreg → the caller's arg vreg (renamed, no copy) */
        $map = [];
        foreach ($g->blocks as $gb) {
            foreach ($gb->ops as $op) {
                if ($op->op !== 'param') {
                    continue;
                }
                $a = isset($g->fpr[$op->dst]) ? $fa[$op->imm] : $xa[$op->imm];
                if ($defs[$op->dst] === 1) {
                    $map[$op->dst] = $a;
                } else {
                    $b->ops[] = (new LirOp('mov', $op->dst + $ov, [$a]))->at($call);
                }
            }
        }
        $land = -1;
        $cont = -1;
        if ($next !== null && $next->op === 'chkexc') {
            $land = $next->t1;
            $cont = $next->t2;
        }
        $entry = $g->blocks[0]->id + $ob;
        $b->ops[] = (new LirOp('br', -1, [], 0, false, '', '', $entry))->at($call);
        $f->inlined[$entry] = $g->symbol;
        $rets = $this->rets[$g->symbol] ??= EhVerify::retStates($g, $this->leaves);
        $ghot = $this->hot[$g->symbol] ??= self::hotBlocks($g);
        $d = $call->dst;
        // the call site's shadow-stack entry (its line store, LowerExceptions::traceCall): the callee's own name store
        // (`btn`, LowerExceptions::traceEntry) writes there, not through its address computed from the depth word
        $ent = -1;
        for ($i = \count($b->ops) - 1; $i >= 0; $i--) {
            if ($b->ops[$i]->op === 'st' && ($b->ops[$i]->sym === 'btl' || $b->ops[$i]->sym === 'btk')) {
                $ent = $b->ops[$i]->srcs[1];
                break;
            }
        }
        /** @var LirBlock[] $hotBlocks */
        $hotBlocks = [];
        /** @var LirBlock[] $coldBlocks */
        $coldBlocks = [];
        foreach ($g->blocks as $gb) {
            $nb = new LirBlock($gb->id + $ob);
            foreach ($gb->ops as $op) {
                if ($op->op === 'param') {
                    continue;
                }
                $line = $fileless && $op->scope === 0 ? $call->line : $op->line;
                $scope = $op->scope === 0 ? $sc : $op->scope + $sc;
                if ($op->op === 'ret') {
                    if ($d >= 0 && \count($op->srcs) > 0) {
                        $m = new LirOp('mov', $d, [$map[$op->srcs[0]] ?? $op->srcs[0] + $ov]);
                        $m->line = $line;
                        $m->scope = $scope;
                        $nb->ops[] = $m;
                    }
                    $st = $rets[$gb->id] ?? EhVerify::MAYBE;
                    $to = $land < 0 || $st === EhVerify::MAYBE ? $j->id : ($st === EhVerify::CLEAR ? $cont : $land);
                    $nb->ops[] = new LirOp('br', -1, [], 0, false, '', '', $to);
                    continue;
                }
                /** @var int[] $srcs */
                $srcs = [];
                foreach ($op->srcs as $s) {
                    $srcs[] = $map[$s] ?? $s + $ov;
                }
                $sym = $op->sym;
                if ($op->op === 'st' && $sym === 'btn' && $quiet) {
                    continue;
                }
                if ($op->op === 'st' && $sym === 'btn') {
                    // (a copy is no callee's own store any more: a later inlining of this caller leaves it alone)
                    $sym = 'bt';
                    if ($ent >= 0) {
                        $srcs[1] = $ent;
                    }
                }
                $c = new LirOp($op->op, $op->dst >= 0 ? ($map[$op->dst] ?? $op->dst + $ov) : -1, $srcs,
                    $op->op === 'fslot' ? $op->imm + $os : $op->imm, $op->hasImm, $sym, $op->cond,
                    $op->t1 >= 0 ? $op->t1 + $ob : -1, $op->t2 >= 0 ? $op->t2 + $ob : -1);
                $c->line = $line;
                $c->scope = $scope;
                $nb->ops[] = $c;
            }
            if (isset($ghot[$gb->id])) {
                $hotBlocks[] = $nb;
            } else {
                $coldBlocks[] = $nb;
            }
        }
        $hotBlocks[] = $j;
        $this->after[$b->id] = $hotBlocks;
        foreach ($coldBlocks as $cb) {
            $this->cold[] = $cb;
        }
        return $j;
    }
}
