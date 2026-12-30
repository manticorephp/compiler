<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\Call;
use Compile\Mir\Div;
use Compile\Mir\FloatConst;
use Compile\Mir\IntConst;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Mod;
use Compile\Mir\Node;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\Type;

/**
 * Error-return exceptions in {@see Lower} (docs/design/native/exceptions.md). Every call that may
 * leave an exception pending is followed by `chkexc pad, continue` ({@see Program::link} strips the
 * check after calls the LIR fixpoint proves nothrow). A pad takes the pending Throwable, releases
 * the fresh temps the expression holds, undoes the resetting loops it leaves, then either enters the
 * innermost handler of this frame or drops the plan's owned locals, leaves the arena and returns.
 * Raise sites (division by zero, a missing array key, …) build the prelude Throwable through a
 * per-class helper `nrt_new_<id>(msg)` and jump to the same pads.
 */
trait LowerExceptions
{
    private ?Runtime $rt = null;
    /** @var array<string, int> pad key → block id */
    private array $padIds = [];
    /** @var array<string, int[]> key → [block id, its parameter vregs…] of a shared message raise ({@see raiseOut}) */
    private array $outIds = [];
    /** @var array<string, int[]> "class|pad|line|frame|fresh" → [block id, message vreg] of a shared raise ({@see raise}) */
    private array $raiseIds = [];
    /** @var LirBlock[] pads, laid out after the body */
    private array $padList = [];
    /** @var int[] fresh temps held while later operands run (vregs), innermost last */
    private array $tmpV = [];
    /** @var string[] their value class: s a o, n (an object under construction) */
    private array $tmpK = [];
    /** @var int[] handler landing block ids (the landing reads the exception from {@see $hExc}) */
    private array $hLanding = [];
    /** @var int[] the vreg each handler's landing reads the exception from */
    private array $hExc = [];
    /** @var int[] loop depth at each handler's try */
    private array $hLoops = [];
    /** @var int[] per enclosing loop: arena mark block (-1 = no reset) */
    private array $loopCur = [];
    /** @var int[] */
    private array $loopUsed = [];
    /** @var int[] an owned foreach copy released when the loop is left (-1 = none) */
    private array $loopArr = [];
    /** @var int[] finally depth at loop entry */
    private array $loopFin = [];
    /** @var TryCatch_[] open trys with a finally, innermost last */
    private array $finTry = [];
    /** @var int[] their pending flag vreg */
    private array $finPf = [];
    /** @var int[] their pending value vreg */
    private array $finPv = [];
    /** @var int[] handler depth at their try */
    private array $finH = [];
    /** @var int[] canonical finally bodies being lowered: pending flag vregs */
    private array $pendPf = [];
    /** @var int[] */
    private array $pendPv = [];
    /** @var int[] handler depth when each was entered: a throw at that depth chains under it */
    private array $pendH = [];
    /** @var array<string, MemoryOp_> drop set of the leaf statement being lowered (raise sites) */
    private array $stmtLive = [];
    /** @var array<int, int> spl_object_id of a leaf statement → its index in FunctionDef::$ownStmtNodes */
    private array $stmtIdx = [];
    /** @var int caught exception vreg of the catch arm being lowered */
    private int $caught = -1;
    /** @var array<string, bool> classes a raise site builds */
    private array $raiseUsed = [];
    /** @var array<string, bool> `class|shape` of the message-building raise helpers the sites call ({@see raiseParts}) */
    private array $raisePartsUsed = [];
    /** @var int while a pad is lowered: the vreg holding its exception; a release that throws there chains under it */
    private int $mergeX = -1;
    /** … and this compile's own code does: a program linking a library may leave it to the library's */
    private bool $btOwn = false;
    /** The program queries a trace (`Module::$needsBacktrace`): every call site writes the shadow stack. */
    private bool $bt = false;
    /** @var array<string, string> callee symbol → php's frame name (`f`, `C->m`, `C::m`) */
    private array $btNames = [];
    /** @var array<string, bool> callee symbol → it writes its own frame name into its caller's entry ({@see traceEntry}): a call site stores line and file only */
    private array $btSelf = [];
    /** This frame's shadow-stack entry address and depth + 1 (-1 when not traced) */
    private int $btEnt = -1;
    private int $btD = -1;
    private int $btD1 = -1;
    /** The entry's `depth := btD1` ({@see traceEntry}); {@see traceExit} drops it from a body without calls */
    private ?LirOp $btStore = null;
    /** @var list<LirOp> the entry's file, stored once at entry for every call site ({@see traceCall}); dropped by {@see traceExit} when the frame makes no named call */
    private array $btFile = [];
    /** @var list<LirOp> this frame's calls to named program functions ({@see traceCall}) */
    private array $btCalls = [];
    /** The builtin a raise site sits in (`intdiv`): its frame heads the trace ({@see captureSite}). */
    private string $raiseFrame = '';
    /** A dynamic call's hop (a thunk, `__nat_call_dyn` / `_arr`): no frame of its own, its target's name goes into the caller's entry */
    private bool $btPass = false;
    /** Source line of the node being lowered (call sites, `new` of a Throwable, raise sites) */
    private int $curLine = 0;
    private string $srcFile = '';

    public function useExceptions(Runtime $rt): void
    {
        $this->rt = $rt;
        if (NativeLib::$building) {
            // a class of the program linking the library may have either; its releases may run what forgets weak references
            $this->hasDtors = true;
            $rt->weakHook = NativeLib::OPEN;
        }
        $rt->hasToString = NativeLib::$building || $this->hasToString();
        $rt->dtorsThrow = $this->hasDtors;
        ObjectRuntime::$closureId = $this->ct->closureId;
        $both = $this->ct->has('Exception') && $this->ct->has('Error');
        ObjectRuntime::$excFileOff = $both ? $this->ct->classes['Exception']->propertyOffset('file') : -1;
        ObjectRuntime::$excLineOff = $both ? $this->ct->classes['Exception']->propertyOffset('line') : -1;
        ObjectRuntime::$excArgsOff = $both ? $this->ct->classes['Exception']->propertyOffset('traceArgs') : -1;
        foreach (['TypeError', 'DivisionByZeroError', 'Error'] as $c) {
            if ($this->ct->has($c)) {
                $rt->raiseSyms[$c] = $this->raiseSym($c);
            }
        }
    }

    private function resetExceptions(): void
    {
        $this->btEnt = -1;
        $this->btD = -1;
        $this->btD1 = -1;
        $this->btStore = null;
        $this->btFile = [];
        $this->btCalls = [];
        $this->btPass = false;
        $this->curLine = 0;
        $this->padIds = [];
        $this->padTails = [];
        // a refusal thrown out of a pad (NBE_REFUSE_ALL) leaves this set: the next function would merge into its vreg
        $this->mergeX = -1;
        $this->refGiven = 0;
        $this->padX = -1;
        $this->siteIds = [];
        $this->outIds = [];
        $this->raiseIds = [];
        $this->padList = [];
        $this->tmpV = [];
        $this->tmpK = [];
        $this->hLanding = [];
        $this->hExc = [];
        $this->hLoops = [];
        $this->loopCur = [];
        $this->loopUsed = [];
        $this->loopArr = [];
        $this->loopFin = [];
        $this->finTry = [];
        $this->labels = [];
        $this->labelDepth = null;
        $this->labelFin = null;
        $this->finPf = [];
        $this->finPv = [];
        $this->finH = [];
        $this->pendPf = [];
        $this->pendPv = [];
        $this->pendH = [];
        $this->stmtLive = [];
        $this->caught = -1;
        $this->stmtIdx = [];
        foreach ($this->fd->ownStmtNodes as $i => $s) {
            $this->stmtIdx[\spl_object_id($s)] = $i;
        }
    }

    /** @var array<string, int> live-drop signature → the block of its shared frame-leaving tail ({@see padTail}) */
    private array $padTails = [];
    private int $padX = -1;

    /**
     * What a pad of the frame itself (no handler) does last: drop `$live`, leave the frame with `$x` raised. It depends
     * on the drop set alone, so the pads of every site with that set (they differ in the temps they hold) branch to
     * one copy: a pad per call site, each repeating the release code of every live local, grew with
     * sites x locals (DeepClone::reconstruct: 500k blocks).
     * @param array<string, MemoryOp_> $live
     */
    private function padTail(array $live, int $x): void
    {
        $drops = $this->fn === '__main' && $this->hasDtors ? [] : $live;
        // a `__fb_N` spill temp exists at its own statements only (php frees live temporaries first): dropped here, so
        // the tail's key is the user locals alone and one copy serves every site that holds them
        foreach ($drops as $name => $op) {
            if (\str_starts_with((string)$name, '__fb_')) {
                $this->memoryOpNoZero($op);
                unset($drops[$name]);
            }
        }
        $key = (string)$this->refGiven . '|';
        foreach ($drops as $name => $op) {
            $key .= $name . '#' . (string)\spl_object_id($op) . ',';
        }
        if (isset($this->padTails[$key])) {
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->padTails[$key]));
            return;
        }
        $t = $this->f->newBlock();
        $this->padTails[$key] = $t->id;
        $this->start($t);
        $this->holdFrameArgs($x);
        // `__main`'s locals are the globals: an uncaught exception leaves them to the shutdown sweep that
        // follows the fatal line (php's order), unless nothing has a destructor to order
        foreach ($drops as $op) {
            $this->memoryOpNoZero($op);
        }
        $this->refExit();
        if ($this->fn !== '__main') {
            $this->leaveArena();
        }
        $this->emit(new LirOp('setexc', -1, [$x]));
        $this->emit(new LirOp('ret'));
    }

    /** Is a call to runtime helper `$sym` followed by a check? Read off the helper's own LIR. */
    private function helperRunsCode(string $sym): bool
    {
        return $sym === 'nrt_carr' || $sym === 'nrt_oview' || $sym === 'nrt_hview' || ($this->rt !== null && $this->rt->runsCode($sym));
    }

    private function helperMayThrow(string $sym): bool
    {
        // (the object views release arrays whose elements' destructors may throw: LowerObjects::oviewFunction)
        return $sym === 'nrt_carr' || $sym === 'nrt_oview' || $sym === 'nrt_hview' || ($this->rt !== null && $this->rt->mayThrow($sym));
    }

    /**
     * The drop set a raise inside leaf statement `$n` owes ({@see \Compile\Mir\FunctionDef::$ownStmtNodes}),
     * or null when `$n` is not one.
     * @return ?array<string, MemoryOp_>
     */
    private function leafLive(Node $n): ?array
    {
        $si = $this->stmtIdx[\spl_object_id($n)] ?? -1;
        if ($si < 0) {
            return null;
        }
        $fd = $this->fd;
        /** @var array<string, MemoryOp_> $out */
        $out = [];
        for ($i = $fd->ownStmtStart[$si]; $i < $fd->ownStmtEnd[$si]; $i++) {
            $op = $fd->ownStmtDrops[$i];
            $t = $op->target;
            if ($t instanceof \Compile\Mir\LoadLocal) {
                $out[$t->name] = $op;
            }
        }
        return $out;
    }

    private function pushTmp(int $v, string $k): void
    {
        $this->tmpV[] = $v;
        $this->tmpK[] = $k;
    }

    /** Stop holding the temps pushed since `$mark` (their consumer takes over). */
    private function truncTmp(int $mark): void
    {
        $this->tmpV = \array_slice($this->tmpV, 0, $mark);
        $this->tmpK = \array_slice($this->tmpK, 0, $mark);
    }

    /** Stop holding `$v` alone: it is being released. */
    private function unholdTmp(int $v): void
    {
        $vs = [];
        $ks = [];
        foreach ($this->tmpV as $i => $held) {
            if ($held !== $v) {
                $vs[] = $held;
                $ks[] = $this->tmpK[$i];
            }
        }
        $this->tmpV = $vs;
        $this->tmpK = $ks;
    }

    /** Hold `$v` while later operands run when it is a fresh temp of `$n` (string, array, object). */
    private function holdIfFresh(Node $n, int $v): bool
    {
        $k = self::kind($n->type);
        if (($k === 's' && $this->freshStr($n)) || ($k === 'a' && $this->freshArr($n)) || ($k === 'o' && $this->freshObj($n))) {
            $this->pushTmp($v, $k);
            return true;
        }
        return false;
    }

    private function pushLoop(int $cur, int $used, int $arr): void
    {
        $this->loopCur[] = $cur;
        $this->loopUsed[] = $used;
        $this->loopArr[] = $arr;
        $this->loopFin[] = \count($this->finTry);
    }

    private function popLoop(): void
    {
        \array_pop($this->loopCur);
        \array_pop($this->loopUsed);
        \array_pop($this->loopArr);
        \array_pop($this->loopFin);
    }

    /**
     * After a may-throw call: `chkexc pad, cont`. `$live`: the plan's drops if the frame is left.
     * @param array<string, MemoryOp_> $live
     */
    private function checkExc(array $live = []): void
    {
        $cont = $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $this->sitePad($this->pad($live)), $cont->id));
        $this->start($cont);
    }

    /** @var array<string, bool> symbols of internal bodies (prelude, stdlib): a Throwable they build carries line 0 */
    private array $internalSyms = [];
    /** @var array<string, int> "pad|line" → its site-fix block */
    private array $siteIds = [];

    /**
     * A user frame's exceptional edge out of a call to an internal body: php reports a Throwable built there at
     * the user call site, so the edge passes {@see ObjectRuntime::EXC_SITE} with this line before the pad.
     * Cold code only; the hot path is the same `chkexc`.
     */
    private function sitePad(int $pad): int
    {
        if ($this->f->file === '' || $this->curLine <= 0) {
            return $pad;
        }
        $sym = '';
        for ($i = \count($this->cur->ops) - 1; $i >= 0; $i--) {
            $op = $this->cur->ops[$i];
            if ($op->op === 'call' || $op->op === 'calli') {
                // an indirect call: its first target (a dynamic call's dispatcher `__nat_call_dyn`, `F$t` thunks)
                $sym = $op->op === 'calli' ? \explode(',', $op->sym)[0] : $op->sym;
                break;
            }
        }
        if ($this->internalSyms === []) {
            $this->internalSyms['@'] = true;
            foreach ($this->callees as $name => $fd) {
                if ($fd->isPrelude || StdlibSource::owns((string)$name) || (NativeLib::$from[(string)$name] ?? ' ') === PrebuiltStdlib::path() || isset(self::$dynHelpers[(string)$name]) || isset(self::$cellHelpers[(string)$name])) {
                    $this->internalSyms[self::symbol((string)$name)] = true;
                }
            }
        }
        if ((!isset($this->internalSyms[$sym]) && !\str_starts_with($sym, 'php_' . NativeLib::PREFIX)) || !$this->ct->has('Exception') || !$this->ct->has('Error')) {
            return $pad;
        }
        $ex = $this->ct->classes['Exception'];
        $er = $this->ct->classes['Error'];
        if ($ex->propertyOffset('file') !== $er->propertyOffset('file') || $ex->propertyOffset('line') !== $er->propertyOffset('line')) {
            return $pad;
        }
        $key = (string)$pad . '|' . (string)$this->curLine;
        if (isset($this->siteIds[$key])) {
            return $this->siteIds[$key];
        }
        $b = $this->f->newBlock();
        $this->siteIds[$key] = $b->id;
        $saved = $this->cur;
        $n0 = \count($this->f->blocks);
        $this->f->blocks[] = $b;
        $this->cur = $b;
        $x = $this->f->newVreg();
        $this->emit(new LirOp('takeexc', $x));
        // (the helper tells a Throwable from the exit / destroy markers)
        $this->call(ObjectRuntime::EXC_SITE, [$x, $this->kInt($this->curLine), $this->fileLit()], '');
        $this->emit(new LirOp('setexc', -1, [$x]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
        $this->takeColdBlocks($n0);
        $this->cur = $saved;
        return $b->id;
    }

    /**
     * Inside a pad, after a release that may throw (a destructor): the new exception takes the pad's `$x`
     * as its deepest `previous` and becomes `$x` (php's zend_objects_destroy_object); the drops go on.
     */
    private function mergeExc(int $x): void
    {
        $m = $this->f->newBlock();
        $cont = $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $m->id, $cont->id));
        $this->start($m);
        $n = $this->f->newVreg();
        $this->emit(new LirOp('takeexc', $n));
        $this->emit(new LirOp('call', $x, [$n, $x], 0, false, ObjectRuntime::MERGE));
        $this->goOn($cont);
    }

    /**
     * After a call that only links Throwables (`__mc_finally_chain`, {@see ObjectRuntime::MERGE}): the slot it
     * overwrites is an empty `previous` and the older one stays held, so nothing it releases can be destroyed;
     * the fixpoint cannot see that, `chkexc c, c` satisfies {@see EhVerify::check}.
     */
    private function goOn(LirBlock $cont): void
    {
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $cont->id, $cont->id));
        $this->start($cont);
    }

    /**
     * The block an exceptional edge from here enters with the exception pending in x28: it releases
     * the held temps, leaves the loops between here and the target, then branches to the innermost
     * handler's landing, or drops `$live`, leaves the arena and returns. Deduplicated by content.
     * @param array<string, MemoryOp_> $live
     */
    private function pad(array $live): int
    {
        $nh = \count($this->hLanding);
        $toLoop = $nh > 0 ? $this->hLoops[$nh - 1] : 0;
        $key = ($nh > 0 ? 'h' . (string)$this->hLanding[$nh - 1] : 'r' . (string)$this->refGiven) . '|';
        foreach ($this->tmpV as $i => $v) {
            $key .= $this->tmpK[$i] . (string)$v . ',';
        }
        foreach ($this->owes as $i => $_) {
            $key .= 'o' . (string)$i . ':' . $this->postName[$i] . ':' . (string)$this->postSlot[$i] . ':' . (string)$this->postSrc[$i] . ',';
        }
        $key .= '|' . (string)$toLoop . '-' . (string)\count($this->loopCur) . '|';
        /** @var int[] $chain pending finally entries a throw from here chains under it */
        $chain = [];
        for ($j = \count($this->pendPf) - 1; $j >= 0 && $this->pendH[$j] === $nh; $j--) {
            $chain[] = $j;
            $key .= 'p' . (string)$this->pendPf[$j];
        }
        if ($nh === 0) {
            foreach ($live as $name => $op) {
                $key .= $name . '#' . (string)\spl_object_id($op) . ',';
            }
        }
        if (isset($this->padIds[$key])) {
            return $this->padIds[$key];
        }
        $b = $this->f->newBlock();
        $this->padIds[$key] = $b->id;
        $saved = $this->cur;
        $n0 = \count($this->f->blocks);
        $this->f->blocks[] = $b;
        $this->cur = $b;
        $x = $nh > 0 ? $this->hExc[$nh - 1] : ($this->padX >= 0 ? $this->padX : ($this->padX = $this->f->newVreg()));
        $this->emit(new LirOp('takeexc', $x));
        $savedMerge = $this->mergeX;
        $this->mergeX = $x;
        foreach (\array_reverse(\array_keys($this->owes)) as $i) {
            $this->dropOwed($i);
        }
        for ($i = \count($this->tmpV) - 1; $i >= 0; $i--) {
            $this->releaseKind($this->tmpK[$i], $this->tmpV[$i]);
        }
        $this->leaveLoops($toLoop);
        foreach ($chain as $j) {
            $this->chainPending($x, $this->pendPf[$j], $this->pendPv[$j]);
        }
        if ($nh > 0) {
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->hLanding[$nh - 1]));
        } else {
            $this->padTail($live, $x);
        }
        $this->mergeX = $savedMerge;
        $this->takeColdBlocks($n0);
        $this->cur = $saved;
        return $b->id;
    }

    /**
     * The blocks a pad appended past `$n0` move, in order, to the cold list. Popped off the tail: swapping the whole
     * block list out and back copied and released it per pad, quadratic in a long function's pads.
     */
    private function takeColdBlocks(int $n0): void
    {
        /** @var LirBlock[] $tail */
        $tail = [];
        while (\count($this->f->blocks) > $n0) {
            $tail[] = \array_pop($this->f->blocks);
        }
        for ($i = \count($tail) - 1; $i >= 0; $i--) {
            $this->padList[] = $tail[$i];
        }
    }

    /**
     * An exception `$x` leaving a user function holds the frame's by-value object / array / mixed arguments, as php's
     * trace frame does (#841): each is retained into the Throwable's `traceArgs`, so a fresh argument the caller drops
     * on its exceptional edge lives as long as the exception. Cold code only (the pad), nothing on the hot path.
     * ponytail: the catching frame and those above it hold nothing (they are alive while it runs), nor do internal
     * (prelude / stdlib) frames; hold them too if a case outlives its catching frame.
     */
    private function holdFrameArgs(int $x): void
    {
        // (a thunk is no php frame: its `__env` is the callee, maybe dropped by the body it called)
        if ($this->fd->isPrelude || $this->fd->isGenerator || isset(self::$thunks[$this->fd->name]) || StdlibSource::owns($this->fn) || isset(self::$dynHelpers[$this->fn]) || isset(self::$cellHelpers[$this->fn])
            || !$this->ct->has('Exception') || !$this->ct->has('Error')) {
            return;
        }
        $off = $this->ct->classes['Exception']->propertyOffset('traceArgs');
        if ($off < 0 || $off !== $this->ct->classes['Error']->propertyOffset('traceArgs')) {
            return;
        }
        /** @var array<int, array{0: int, 1: string}> $args */
        $args = [];
        $caps = \count(self::closureCaps($this->fd) ?? []);
        foreach ($this->fd->params as $pi => $p) {
            if ($pi < $caps) {
                // a capture is no argument: the env alone holds it
                continue;
            }
            $k = $this->localKind[$p->name] ?? '';
            if ($p->name !== 'this' && !$p->byRef && !$this->isRef($p->name) && isset($this->locals[$p->name]) && ($k === 'o' || $k === 'a' || $k === 'c')) {
                $args[] = [$this->locals[$p->name], $k];
            }
        }
        // one shared helper call per argument: the Throwable test (not the exit or generator / fiber destroy marker), the
        // retain, the box and the append inline were ~12 instructions an argument plus 8 per pad
        foreach ($args as [$v, $k]) {
            $this->call(ObjectRuntime::HOLD . $k, [$x, $v], '');
        }
    }

    /**
     * A throw out of a canonical finally body while an exception is pending there: the pending one
     * becomes `$x`'s innermost `previous` (`__mc_finally_chain`, php's zend_exception_set_previous).
     */
    private function chainPending(int $x, int $pf, int $pv): void
    {
        if (!isset($this->callees['__mc_finally_chain'])) {
            $this->reject('finally chaining (__mc_finally_chain not compiled)', '');
        }
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$pf], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($yes);
        $this->genChainSkip($pv, $no);
        $this->emit(new LirOp('call', -1, [$x, $pv], 0, false, self::symbol('__mc_finally_chain')));
        $this->goOn($this->f->newBlock());
        $this->objRelease($pv);
        $this->emit(new LirOp('const', $pf, [], 0));
        $this->emit(new LirOp('const', $pv, [], 0));
        $this->start($no);
    }

    /** Release the owned foreach copies and restore the arena of every loop from depth `$to` outward-in. */
    private function leaveLoops(int $to): void
    {
        for ($i = \count($this->loopCur) - 1; $i >= $to; $i--) {
            if ($this->loopArr[$i] >= 0) {
                $this->arrRelease($this->loopArr[$i]);
            }
            if ($this->loopCur[$i] >= 0) {
                $this->call(Runtime::ARENA_RESTORE, [$this->loopCur[$i], $this->loopUsed[$i]], '');
            }
        }
    }

    private function releaseKind(string $k, int $v): void
    {
        if ($k === 's') {
            $this->release($v);
        } elseif ($k === 'a') {
            $this->arrRelease($v);
        } elseif ($k === 'c') {
            $this->cellDrop($v);
        } elseif ($k === 'n') {
            // An object whose constructor threw: php never runs its destructor.
            $this->call(ObjectRuntime::DTOR_UNREG, [$v], '');
            $w = $this->ldw($v, MemoryAbi::OBJECT_RC_WORD_OFFSET);
            $w2 = $this->f->newVreg();
            $this->emit(new LirOp('orri', $w2, [$w], MemoryAbi::DTOR_CALLED_MASK));
            $this->emit(new LirOp('st', -1, [$w2, $v], MemoryAbi::OBJECT_RC_WORD_OFFSET));
            $this->objRelease($v);
        } else {
            $this->objRelease($v);
        }
    }

    /** Pads after the body (cold). */
    private function emitPads(): void
    {
        foreach ($this->padList as $b) {
            $this->f->blocks[] = $b;
        }
        $this->padList = [];
        $this->outIds = [];
        $this->raiseIds = [];
        $this->padIds = [];
        $this->padTails = [];
        $this->padX = -1;
    }

    // ── raising ───────────────────────────────────────────────────────

    /**
     * Raise `new $class($msg)` (`$msg` a string vreg, released after when `$fresh`): the exception
     * goes into x28 and the block ends with the branch to this site's pad.
     */
    private function raise(string $class, int $msg, bool $fresh): void
    {
        if (!$this->ct->has($class)) {
            $this->reject('raise of ' . $class, '');
        }
        $this->raiseUsed[$class] = true;
        $this->usedClasses[$class] = true;
        $pad = $this->pad($this->stmtLive);
        // a site is the message's move and a branch: the call, the release and the pad are one block per key
        $key = $class . '|' . (string)$pad . '|' . (string)$this->curLine . '|' . $this->raiseFrame . '|' . ($fresh ? '1' : '0');
        if (!isset($this->raiseIds[$key])) {
            $b = $this->f->newBlock();
            $p = $this->f->newVreg();
            $this->raiseIds[$key] = [$b->id, $p];
            $saved = $this->enterCold($b);
            $this->raiseCall($class, $p, $fresh, $pad);
            $this->cur = $saved;
        }
        [$bid, $p] = $this->raiseIds[$key];
        $this->emit(new LirOp('mov', $p, [$msg]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $bid));
    }

    /**
     * The shared body of {@see raise}: `nrt_raise_<id>(msg, line, file[, depth])` builds the Throwable, stamps where and
     * leaves it pending (or the exception its constructor threw); then the message's release and the pad.
     */
    private function raiseCall(string $class, int $msg, bool $fresh, int $pad): void
    {
        $args = [$msg, $this->kInt($this->f->file === '' ? 0 : $this->curLine), $this->fileLit()];
        if ($this->btEnt >= 0) {
            if ($this->raiseFrame !== '' && !$this->btPass) {
                // raised inside a builtin (intdiv): php's trace starts with the builtin's own frame, called from this line
                $this->emit(new LirOp('st', -1, [$this->lit($this->raiseFrame), $this->btEnt], 0));
                $this->emit(new LirOp('st', -1, [$this->kInt($this->curLine), $this->btEnt], 8));
                $this->emit(new LirOp('st', -1, [$this->fileLit(), $this->btEnt], 16));
                $args[] = $this->btD1;
            } else {
                // (a cell helper's own entry, written by its caller, names a frame php does not have: the frames above it; the
                // method-name lookup's raise is the site's, whose call has no frame yet)
                $args[] = $this->btHelper() || $this->fn === self::MRES ? $this->aluK('addi', $this->btD, -1) : $this->btD;
            }
        }
        $this->emit(new LirOp('call', -1, $args, 0, false, $this->raiseHelperSym($class, $this->btEnt >= 0)));
        $go = $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $go->id, $go->id));
        $this->start($go);
        if ($fresh) {
            $this->release($msg);
        }
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
    }

    /** `nrt_raisep_<shape>_<id>` (with a trace: takes the depth) / `nrt_raisepn_<shape>_<id>` ({@see raisePartFunctions}). */
    private function raisePartsSym(string $class, string $shape, bool $trace): string
    {
        return ($trace ? 'nrt_raisep_' : 'nrt_raisepn_') . $shape . '_' . (string)$this->ct->classId($class);
    }

    /**
     * `nrt_raisep[n]_<shape>_<id>(part..., line, file[, depth])`: the message of {@see raiseParts} built (`s` a borrowed
     * string, `v` a cell's value name, `n` a class id's name) and handed to `nrt_raise[n]_<id>`. Built before the
     * runtime's functions are chosen: its calls are runtime roots.
     * @return LirFunc[]
     */
    public function raisePartFunctions(): array
    {
        \ksort($this->raisePartsUsed);
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($this->raisePartsUsed as $cs => $_) {
            [$c, $shape] = \explode('|', $cs, 2);
            foreach ($this->bt ? [false, true] : [false] as $trace) {
                $b = new LirBuilder($this->raisePartsSym($c, $shape, $trace));
                /** @var int[] $p */
                $p = [];
                for ($i = 0; $i < \strlen($shape); $i++) {
                    $p[] = $b->param();
                }
                $line = $b->param();
                $file = $b->param();
                $depth = $trace ? $b->param() : -1;
                $m = -1;
                $own = false;
                foreach ($p as $i => $v) {
                    $k = $shape[$i];
                    $s = $k === 'v' ? $b->call(CellRuntime::VALNAME, [$v, $b->k(CellRuntime::K_CELL)]) : ($k === 'n' ? $b->call(CellRuntime::CNAME, [$v]) : $v);
                    if ($m < 0) {
                        $m = $s;
                        continue;
                    }
                    $next = $b->call(Runtime::CONCAT, [$m, $s]);
                    if ($own) {
                        $b->call(Runtime::RELEASE, [$m], false);
                    }
                    $m = $next;
                    $own = true;
                }
                $b->call($this->raiseHelperSym($c, $trace), $trace ? [$m, $line, $file, $depth] : [$m, $line, $file], false);
                // (pending either way: the raised Throwable, or the one its constructor threw)
                $go = $b->block();
                $b->chkexc($go, $go);
                $b->at($go);
                if ($own) {
                    $b->call(Runtime::RELEASE, [$m], false);
                }
                $b->ret();
                $out[] = $b->f;
            }
        }
        return $out;
    }

    /** `nrt_raise_<id>` (with a trace: takes the depth) / `nrt_raisen_<id>` ({@see raiseFunctions}). */
    private function raiseHelperSym(string $class, bool $trace): string
    {
        return ($trace ? 'nrt_raise_' : 'nrt_raisen_') . (string)$this->ct->classId($class);
    }

    /**
     * Raise php's Error `$head` + the class name of `$cid` + `$tail` (+ `$nm` when >= 0), cold; lowering goes on in
     * a dead block. The message build and the throw are one block per (pad, line): a class or name switch has a site
     * per arm, and each then costs the moves of its parts and a branch.
     */
    private function raiseOut(int $cid, int $head, int $tail, int $nm = -1): void
    {
        $parts = [[$head, 's'], [$cid, 'n'], [$tail, 's']];
        if ($nm >= 0) {
            $parts[] = [$nm, 's'];
        }
        $this->raiseParts('Error', $parts);
        $this->start($this->f->newBlock());
    }

    /** Raise `$class`(`$head` + php's value name of cell `$cv` + `$tail`), as {@see raiseParts}. */
    private function raiseVal(string $class, string $head, int $cv, string $tail): void
    {
        $this->raiseParts($class, [[$this->lit($head), 's'], [$cv, 'v'], [$this->lit($tail), 's']]);
    }

    /**
     * Raise `$class` with the message the parts concatenate: `s` a string (borrowed), `v` a cell's value name
     * (`int`, `true`, `C`), `n` a class id's name. The build and the throw are one block per (pad, line, shape): a class
     * or name switch has a site per arm, and each then costs the moves of its parts and a branch.
     * @param array<int, array{0: int, 1: string}> $parts
     */
    private function raiseParts(string $class, array $parts): void
    {
        $shape = '';
        foreach ($parts as [$_, $k]) {
            $shape .= $k;
        }
        // (what {@see raise} reads besides the message: the pad's state, the line, the builtin's frame)
        $key = $class . '|' . (string)$this->pad($this->stmtLive) . '|' . (string)$this->curLine . '|' . $this->raiseFrame . '|' . $shape;
        if (!isset($this->outIds[$key])) {
            $b = $this->f->newBlock();
            $p = [];
            foreach ($parts as $_) {
                $p[] = $this->f->newVreg();
            }
            $ids = $p;
            \array_unshift($ids, $b->id);
            $this->outIds[$key] = $ids;
            $saved = $this->enterCold($b);
            if ($this->raiseFrame === '' && $this->ct->has($class)) {
                // the message built and the Throwable raised by one shared helper per (class, shape): the site passes the parts
                if (\str_contains($shape, 'n') && $this->rt !== null) {
                    $this->rt->needsCname = true;
                }
                $this->raiseUsed[$class] = true;
                $this->usedClasses[$class] = true;
                $this->raisePartsUsed[$class . '|' . $shape] = true;
                $pad = $this->pad($this->stmtLive);
                $args = \array_merge($p, [$this->kInt($this->f->file === '' ? 0 : $this->curLine), $this->fileLit()]);
                if ($this->btEnt >= 0) {
                    $args[] = $this->btHelper() || $this->fn === self::MRES ? $this->aluK('addi', $this->btD, -1) : $this->btD;
                }
                $this->emit(new LirOp('call', -1, $args, 0, false, $this->raisePartsSym($class, $shape, $this->btEnt >= 0)));
                $go = $this->f->newBlock();
                $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $go->id, $go->id));
                $this->start($go);
                $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
                $this->cur = $saved;
                $ids = $this->outIds[$key];
                foreach ($parts as $i => [$v, $_]) {
                    $this->emit(new LirOp('mov', $ids[$i + 1], [$v]));
                }
                $this->emit(new LirOp('br', -1, [], 0, false, '', '', $ids[0]));
                return;
            }
            $m = -1;
            $own = false;
            foreach ($parts as $i => [$_, $k]) {
                if ($k === 'n' && $this->rt !== null) {
                    $this->rt->needsCname = true;
                }
                // (both names are immortal strings)
                $s = $k === 'v' ? $this->call(CellRuntime::VALNAME, [$p[$i], $this->kInt(CellRuntime::K_CELL)], 's')
                    : ($k === 'n' ? $this->call(CellRuntime::CNAME, [$p[$i]], 's') : $p[$i]);
                if ($m < 0) {
                    $m = $s;
                    continue;
                }
                $next = $this->call(Runtime::CONCAT, [$m, $s], 's');
                if ($own) {
                    $this->release($m);
                }
                $m = $next;
                $own = true;
            }
            $this->raise($class, $m, $own);
            $this->cur = $saved;
        }
        $ids = $this->outIds[$key];
        foreach ($parts as $i => [$v, $_]) {
            $this->emit(new LirOp('mov', $ids[$i + 1], [$v]));
        }
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $ids[0]));
    }

    /**
     * `if (a cond b) raise $class($text)` (`$b` an immediate when `$hasImm`): the raise sits in a cold
     * block after the body, execution goes on in a fresh one.
     */
    private function raiseIf(string $cond, int $a, int $b, bool $hasImm, string $class, string $text): void
    {
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, $hasImm ? [$a] : [$a, $b], $hasImm ? $b : 0, $hasImm, '', $cond, $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $this->raise($class, $this->lit($text), false);
        $this->cur = $saved;
        $this->start($ok);
    }

    /** Lower into cold block `$b` (laid out with the pads); returns the block to go back to. */
    private function enterCold(LirBlock $b): LirBlock
    {
        $saved = $this->cur;
        $this->padList[] = $b;
        $this->cur = $b;
        return $saved;
    }

    private function raiseSym(string $class): string
    {
        return 'nrt_new_' . (string)$this->ct->classId($class);
    }

    /**
     * Prelude Throwables a node may raise, for {@see Lower::reachable}: their constructors and
     * defaults must be compiled.
     * @return string[]
     */
    private static function raiseClasses(Node $n, ClassTable $ct): array
    {
        if (($n instanceof \Compile\Mir\Add || $n instanceof \Compile\Mir\Sub || $n instanceof \Compile\Mir\Mul || $n instanceof \Compile\Mir\Neg
                || $n instanceof \Compile\Mir\IncDec) && $n->type->kind === Type::KIND_INT
            || $n instanceof Call && $n->function === 'abs' && ($n->type->kind === Type::KIND_INT || $n->type->kind === Type::KIND_CELL)) {
            $more = $n instanceof Mod ? [] : ['ArithmeticError'];
            return $more;
        }
        if ($n instanceof Mod && !self::safeDivisor($n->right)) {
            return ['DivisionByZeroError'];
        }
        if ($n instanceof Div) {
            return $n->type->kind === Type::KIND_INT ? ['DivisionByZeroError', 'ArithmeticError'] : ['DivisionByZeroError'];
        }
        if ($n instanceof Call && $n->function === '__mc_int_div') {
            return ['DivisionByZeroError'];
        }
        if ($n instanceof Call && $n->function === 'intdiv') {
            return ['DivisionByZeroError', 'ArithmeticError'];
        }
        if ($n instanceof \Compile\Mir\BitOp && ($n->op === 'shl' || $n->op === 'shr')
            && !($n->right instanceof IntConst && $n->right->value >= 0)) {
            return ['ArithmeticError'];
        }
        if ($n instanceof Call && $n->function === 'str_repeat') {
            return ['ValueError', 'TypeError'];
        }
        if ($n instanceof ArrayAccess_ || $n instanceof Call && $n->function === '__str_byte_at' && \count($n->args) === 3) {
            return ['OutOfBoundsException'];
        }
        if ($n instanceof Call) {
            // a null string / cell argument into a non-nullable parameter (LowerBuiltins::nullArgChecks)
            foreach ($n->args as $x) {
                $xk = $x->type->kind;
                if ($xk === Type::KIND_STRING || $xk === Type::KIND_CELL) {
                    return ['TypeError'];
                }
            }
        }
        if ($n instanceof \Compile\Mir\StoreElement && $n->array->type->kind === Type::KIND_STRING) {
            return ['OutOfBoundsException', 'Error'];
        }
        if ($n instanceof \Compile\Mir\Foreach_ && $n->array->type->kind === Type::KIND_CELL) {
            return ['TypeError'];
        }
        if ($n instanceof \Compile\Mir\Clone_) {
            return ['Error'];
        }
        if (($n instanceof ArrayAccess_ || $n instanceof \Compile\Mir\StoreElement) && self::enumOf($n->index->type) !== null) {
            return ['TypeError'];
        }
        if (($n instanceof PropertyAccess_ || $n instanceof \Compile\Mir\StoreProperty || $n instanceof \Compile\Mir\MethodCall_)
            && !($n->object instanceof \Compile\Mir\LoadLocal && $n->object->name === 'this')
            && self::kind($n->object->type) === 'o') {
            // the receiver's null test ({@see LowerObjects::nullGuard})
            return ['Error'];
        }
        if ($n instanceof \Compile\Mir\StoreProperty) {
            for ($k = $n->object->type->class ?? ''; $k !== '' && $ct->has($k); $k = $ct->classes[$k]->parent) {
                if ($ct->classes[$k]->propertyReadonly[$n->property] ?? false) {
                    return ['Error'];
                }
            }
        }
        if ($n instanceof \Compile\Mir\StaticCall_ && $n->method === 'from' && self::enumBuiltin($n)) {
            return ['ValueError'];
        }
        if ($n instanceof PropertyAccess_) {
            $c = $n->object->type->class ?? '';
            return $ct->has($c) && $ct->classes[$c]->initChecked($n->property) ? ['Error'] : [];
        }
        return [];
    }

    private static function safeDivisor(Node $r): bool
    {
        return ($r instanceof IntConst && $r->value !== 0 && $r->value !== -1) || ($r instanceof FloatConst && $r->value != 0.0);
    }

    /**
     * `nrt_new_<id>(msg) → obj` per raised class: what `new C(msg)` does (block, defaults, the
     * constructor with code 0 and no previous). The caller owns the result's +1.
     * @return LirFunc[]
     */
    public function raiseFunctions(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($this->rt === null ? [] : $this->rt->raisedClasses as $c => $_) {
            $this->raiseUsed[$c] = true;
            $this->usedClasses[$c] = true;
        }
        foreach ($this->raiseUsed as $c => $_) {
            $cd = $this->ct->classes[$c];
            $b = new LirBuilder($this->raiseSym($c));
            $msg = $b->param();
            $new = ObjectRuntime::newSym($cd->instanceSize());
            $desc = $b->adr($this->ct->descSym($c));
            $p = $b->call($new, $new === ObjectRuntime::NEW ? [$b->k($cd->instanceSize()), $desc] : [$desc]);
            if (isset($this->callees[$c . '____mc_defaults'])) {
                $b->call(self::symbol($c . '____mc_defaults'), [$p], false);
            }
            $ctor = $this->ct->methodFn($c, '__construct');
            if ($ctor === '' || !isset($this->callees[$ctor])) {
                throw new \RuntimeException('native: raise of ' . $c . ': no compiled constructor');
            }
            $b->call(self::symbol($ctor), [$p, $msg, $b->k(0), $b->k(0)], false);
            $b->ret($p);
            $out[] = $b->f;
            foreach ($this->bt ? [false, true] : [false] as $trace) {
                $out[] = $this->raiseHelper($c, $trace);
            }
        }
        return $out;
    }

    /**
     * `nrt_raise[n]_<id>(msg, line, file[, depth])`: a raise site's Throwable built, its line and file stamped, with a
     * trace the frames from `depth` down captured, and left pending; when its constructor throws, that one is.
     */
    private function raiseHelper(string $c, bool $trace): LirFunc
    {
        $cd = $this->ct->classes[$c];
        $b = new LirBuilder($this->raiseHelperSym($c, $trace));
        $msg = $b->param();
        $line = $b->param();
        $file = $b->param();
        $depth = $trace ? $b->param() : -1;
        $w = -1;
        $dw = -1;
        if ($trace) {
            // the constructor (a traced frame) names itself into the entry below the depth word: past the captured ones
            $dw = $b->adr(ObjectRuntime::BT_DEPTH);
            $w = $b->ld($dw, 0);
            $b->emit(new LirOp('st', -1, [$b->addi($depth, 1), $dw], 0, false, 'bt'));
        }
        $e = $b->call($this->raiseSym($c), [$msg]);
        $ok = $b->block();
        $thrown = $b->block();
        $b->chkexc($thrown, $ok);
        $b->at($ok);
        if ($trace) {
            $b->emit(new LirOp('st', -1, [$w, $dw], 0, false, 'bt'));
        }
        $b->st($line, $e, $cd->propertyOffset('line'));
        $b->st($file, $e, $cd->propertyOffset('file'));
        if ($trace) {
            $b->call(ObjectRuntime::BT_CAPTURE, [$e, $depth, $b->k($cd->propertyOffset('traceNames')), $b->k($cd->propertyOffset('traceLines')),
                $b->k($cd->propertyOffset('traceFiles'))], false);
            // (a fiber's capture may throw: that one leaves instead, as the inline raise's check did)
            $go = $b->block();
            $b->chkexc($thrown, $go);
            $b->at($go);
        }
        $b->setexc($e);
        $b->ret();
        $b->at($thrown);
        if ($trace) {
            // (also the capture's exit: the word already holds $w there)
            $b->emit(new LirOp('st', -1, [$w, $dw], 0, false, 'bt'));
        }
        $b->ret();
        return $b->f;
    }

    /** Class id → name of every instantiated Throwable, for `__nrt_uncaught`. @return array<int, string> */
    public function throwableNames(): array
    {
        /** @var array<int, string> $out */
        $out = [];
        foreach ($this->usedClasses as $c => $_) {
            if ($this->ct->isA($c, 'Throwable')) {
                $out[$this->ct->classId($c)] = $this->ct->classes[$c]->display();
            }
        }
        return $out;
    }

    public function messageOffset(): int
    {
        return $this->ct->has('Exception') ? $this->ct->classes['Exception']->propertyOffset('message') : -1;
    }

    // ── line / file / trace ───────────────────────────────────────────

    /**
     * Shadow stack for traces (only when the program queries one, as on the LLVM path): `nrt_bt` holds
     * {name, line} entries, `nrt_bt_depth` the index the next callee gets. A frame reads its index at entry and,
     * when it makes calls, stores the index + 1 into the depth word there and its own index back before each `ret`
     * (an exceptional exit is a `ret` too), so the word reads the index + 1 for every callee, one reached through a
     * runtime helper included. Each call site writes the callee's name and the call line into the frame's entry.
     * An inlined callee keeps its frame (its rets became branches, its stores stay). ponytail: entries index modulo NBE_BT_CAP; a deeper
     * recursion keeps the innermost frames only.
     */
    public function useTrace(\Compile\Mir\Module $m): void
    {
        $this->srcFile = $m->sourceFile;
        // (a library's code always keeps it: so does what a program linking one needs of the runtime, its own code when it asks)
        $this->bt = $m->needsBacktrace || NativeLib::general();
        $this->btOwn = $m->needsBacktrace || NativeLib::$building;
        // an entry: {name, line, file} (32 bytes), and with frame objects {…, $this, the name it was stored beside} (64)
        ObjectRuntime::$btShift = NativeLib::general() ? 6 : (!$this->bt ? 4 : (\Compile\Debug::$btObjects ? 6 : 5));
        if (!$this->bt) {
            return;
        }
        /** @var array<string, string[]> $lsb `C__m` → its late-static-binding clones `C__m__lsb…` */
        $lsb = [];
        foreach ($this->callees as $name => $fd) {
            $name = (string)$name;
            if (isset(self::$dynHelpers[$name]) || $name === self::MRES || $name === self::MMSG || $name === self::MMISS || $name === self::MMAGIC) {
                continue;
            }
            // php's name: a specialisation (`array_map$mono$…`) is its base's, a closure `C::{closure:C::m():7}`
            $p = \strpos($name, '$');
            $base = $p === false ? $name : \substr($name, 0, $p);
            $disp = $this->fnDisplay($this->callees[$base] ?? $fd);
            $this->btNames[self::symbol($name)] = \str_contains($disp, '$') ? $base : $disp;
            for ($p = \strpos($name, '__lsb'); $p !== false; $p = \strpos($name, '__lsb', $p + 1)) {
                $lsb[\substr($name, 0, $p)][] = $name;
            }
            // a body lowered with its own frame writes its name once at entry instead of every call site writing it
            // (a generator's call reaches its creator, which has no frame; a hop has none either)
            // A leaf keeps the call-site store: naming itself would cost it the depth load and both entry addresses, about
            // five instructions per call more than the caller's store into an entry it already holds (hot small callees)
            if (!$fd->isGenerator && $name !== '__main' && $this->btNames[self::symbol($name)] !== '' && !$this->btPassName($name)
                && !$this->leafBody($fd->body)) {
                $this->btSelf[self::symbol($name)] = true;
            }
        }
        $this->classBtNames($lsb);
        foreach (NativeLib::$forwards as $name => $body) {
            // (a library's body is the frame, the declaration calling it none)
            $this->btNames[self::symbol($body)] = $this->btNames[self::symbol((string)$name)] ?? '';
        }
    }

    /** @param array<string, string[]> $lsb */
    private function classBtNames(array $lsb): void
    {
        foreach ($this->ct->classes as $c => $cd) {
            foreach ($cd->methodMeta as $mn => $mm) {
                $h = $this->ct->resolve($c, $mn);
                if ($h === '' || !$this->ct->has($h)) {
                    continue;
                }
                $disp = \ltrim($this->ct->classes[$h]->display(), '\\') . ($mm->isStatic ? '::' : '->') . $mn;
                // by name, not a scan of every callee per method (classes × methods × functions: minutes on src/)
                $base = $h . '__' . $mn;
                if (isset($this->callees[$base])) {
                    $this->btNames[self::symbol($base)] = $disp;
                }
                foreach ($lsb[$base] ?? [] as $name) {
                    $this->btNames[self::symbol($name)] = $disp;
                }
            }
        }
    }

    /** No call of a compiled function (a builtin's is none), method call, closure invocation or `new` anywhere in `$n`. */
    private function leafBody(Node $n): bool
    {
        /** @var list<Node> $work */
        $work = [$n];
        while ($work !== []) {
            $x = \array_pop($work);
            if (($x instanceof Call && isset($this->callees[$x->function])) || $x instanceof \Compile\Mir\MethodCall_ || $x instanceof \Compile\Mir\StaticCall_ || $x instanceof \Compile\Mir\Invoke_
                || $x instanceof \Compile\Mir\NewObj || $x instanceof \Compile\Mir\NewDynObj) {
                return false;
            }
            $live = $x instanceof \Compile\Mir\If_ ? self::backendTruth($x->cond) : null;
            if ($live !== null) {
                // (an arm the backend knows dead is not lowered)
                $arm = $live ? $x->then : $x->else;
                if ($arm !== null) {
                    $work[] = $arm;
                }
                continue;
            }
            foreach (\Compile\Mir\Walk::children($x) as $c) {
                $work[] = $c;
            }
        }
        return true;
    }

    /** At function entry, after the params: this frame's index and entry address. */
    private function traceEntry(): void
    {
        if (!$this->bt) {
            return;
        }
        $this->rt->bss[ObjectRuntime::BT] = (1 << ObjectRuntime::$btShift) * ObjectRuntime::BT_CAP;
        $this->rt->bss[ObjectRuntime::BT_DEPTH] = 8;
        if (!$this->btOwn) {
            return;
        }
        // (marked: {@see Dce} drops it from a body that keeps no trace)
        $this->btD = $this->f->newVreg();
        $this->emit(new LirOp('ld', $this->btD, [$this->adrSym(ObjectRuntime::BT_DEPTH)], 0, false, 'bt'));
        $n = $this->fd->name;
        $this->btPass = $this->btPassName($n);
        $self = $this->genPhase === 0 && isset($this->btSelf[self::symbol($n)]);
        if ($self && $this->btPass) {
            throw new \LogicException('native: ' . $n . ': a hop marked as naming its own frame');
        }
        $i = $this->f->newVreg();
        if ($this->btPass || $this->genPhase === 1) {
            // the caller's entry (its line stays): php shows no frame for the hop
            $this->emit(new LirOp('addi', $i, [$this->btD], -1, true));
            $this->emit(new LirOp('andi', $i, [$i], ObjectRuntime::BT_CAP - 1));
            $o = $this->f->newVreg();
            $this->emit(new LirOp('lsli', $o, [$i], ObjectRuntime::$btShift));
            $this->btEnt = $this->alu('add', $this->adrSym(ObjectRuntime::BT), $o);
            $this->btD1 = $this->btD;
            if ($this->btPass) {
                return;
            }
            // a generator body resumed: its php name into the resuming frame's entry (the line of the resume site stays)
            $base = $n;
            $this->emit(new LirOp('st', -1, [$this->lit($this->btNames[self::symbol($base)] ?? $base), $this->btEnt], 0));
            $i = $this->f->newVreg();
        }
        $this->emit(new LirOp('andi', $i, [$this->btD], ObjectRuntime::BT_CAP - 1));
        $o = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $o, [$i], ObjectRuntime::$btShift));
        $this->btEnt = $this->alu('add', $this->adrSym(ObjectRuntime::BT), $o);
        $this->btD1 = $this->f->newVreg();
        $this->emit(new LirOp('addi', $this->btD1, [$this->btD], 1, true));
        $this->btStore = new LirOp('st', -1, [$this->btD1, $this->adrSym(ObjectRuntime::BT_DEPTH)], 0, false, 'bt');
        $this->emit($this->btStore);
        // the file of every call this frame makes: only its own code writes this entry's file word (a callee names
        // itself into it, a hop writes the name only), so one store here stands for one per call site. An internal body
        // has none (`\0`), a method of a prelude/native class too (\Fiber: its FunctionDef is not isPrelude)
        $fv = $this->f->newVreg();
        $this->btFile = [new LirOp('adr', $fv, [], MemoryAbi::STRING_HEADER_SIZE, false, $this->litSym($this->f->file === '' ? "\0" : $this->fileName())),
            new LirOp('st', -1, [$fv, $this->btEnt], 16)];
        $this->emit($this->btFile[0]);
        $this->emit($this->btFile[1]);
        $disp = $this->btNames[self::symbol($this->fd->name)] ?? '';
        $obj = ObjectRuntime::$btShift === 6 && $this->genPhase === 0 && $disp !== '' && ($this->fd->params[0]->name ?? '') === 'this'
            && ($this->localKind['this'] ?? '') === 'o';
        if ($self || $obj) {
            // this frame's name into the entry naming it (the caller's, ours less one entry, wrapped): one store here,
            // none at the call sites ({@see traceCall}); exact where a virtual call site would have written its first
            // target's. Inlined, the store takes the call site's entry instead ({@see Inline::inlineAt}).
            // `debug_backtrace`'s `object`: this method's `$this` beside it, with the name it is valid beside
            $jo = $this->aluK('andi', $this->aluK('addi', $o, -(1 << ObjectRuntime::$btShift)), (ObjectRuntime::BT_CAP - 1) << ObjectRuntime::$btShift);
            $pe = $this->alu('add', $this->adrSym(ObjectRuntime::BT), $jo);
            $nm = $this->lit($disp);
            $this->emit(new LirOp('st', -1, [$nm, $pe], 0, false, $self ? 'btn' : ''));
            if ($obj) {
                $this->emit(new LirOp('st', -1, [$this->local('this'), $pe], 24));
                $this->emit(new LirOp('st', -1, [$nm, $pe], 32));
            }
        }
    }

    /** Is the function being lowered one php has no frame for, whose caller's entry already names the callee it stands for? */
    private function btHelper(): bool
    {
        return isset(self::$cellHelpers[$this->fn]) || \str_starts_with($this->fn, NativeLib::PREFIX);
    }

    /** A dynamic call's hop: no frame of its own ({@see $btPass}) */
    private function btPassName(string $n): bool
    {
        // a generator's resume steps (`foreach`, Generator methods) and a fiber's entry steps are hops too
        return isset(self::$thunks[$n]) || \str_starts_with($n, NativeLib::PREFIX) || isset(NativeLib::$forwards[$n]) || isset(self::$dynHelpers[$n]) || isset(self::$cellHelpers[$n]) || $n === self::DYN || $n === self::DYN_ARR || $n === self::DYN_ARR_REF || $n === '__nat_call_meth' || $n === self::MRES || $n === self::MMAGIC || $n === Routes::TRAV_ITER || $n === Routes::ITER_OF
            || \str_starts_with($n, '__nat_gen_') || \str_starts_with($n, 'Generator__')
            || $n === 'Fiber__enter' || $n === 'Fiber__natRun' || $n === 'Fiber__natCall' || $n === '__nat_fib_run';
    }

    /** Before a call to a program function: its frame name and our line into our entry, the depth past us. */
    private function traceCall(LirOp $op): void
    {
        $sym = $op->op === 'calli' ? \explode(',', $op->sym)[0] : $op->sym;
        if ($this->btEnt >= 0 && $this->btPass) {
            // a hop: the target's name only, and the depth back to the caller's for every call (an indirect one too)
            if (isset($this->btNames[$sym]) && ($op->op === 'calli' || !isset($this->btSelf[$sym]))) {
                $this->cur->ops[] = new LirOp('st', -1, [$this->lit($this->btNames[$sym]), $this->btEnt], 0);
            }
            return;
        }
        $out = NativeLib::$building && \str_starts_with($sym, self::symbol(NativeLib::PREFIX));
        if ($this->btEnt < 0 || (!$out && !isset($this->btNames[$sym]))) {
            return;
        }
        // (an adapter, a hop of the program's, names what it calls)
        if (!$out && ($op->op === 'calli' || !isset($this->btSelf[$sym]))) {
            $this->cur->ops[] = new LirOp('st', -1, [$this->lit($this->btNames[$sym]), $this->btEnt], 0, false, 'btc');
        }
        // (marked: an inlined callee's own name store moves to this entry, and one that calls nothing drops both, {@see Inline::inlineAt})
        $this->cur->ops[] = new LirOp('st', -1, [$this->kInt($this->curLine), $this->btEnt], 8, false, 'btl');
        $this->btCalls[] = $op;
    }

    /**
     * After the body, the depth word's protocol (callees read index + 1 from it; every frame leaves it as it found it):
     * a frame with a named call outside its raise paths keeps the entry store `depth := index + 1` ({@see traceEntry})
     * and stores its index back before every `ret`. One whose named calls all sit on raise paths (a throw's
     * constructor: a small callee inlined into a loop) drops the entry store and brackets each such call instead
     * (index + 1 before, index after), so its hot path only reads the word: an entry store and a ret store per inlined
     * copy chain every iteration through the word. A call to a runtime helper that may run program code counts as a named
     * call here (that code names its frame into the entry below the word's index: ours, never our caller's). A frame
     * without either stores nothing.
     */
    private function traceExit(): void
    {
        $st = $this->btStore;
        if ($st === null) {
            return;
        }
        /** @var array<int, bool> $isCall object ids of the named calls, then of the bracketed ones */
        $isCall = [];
        foreach ($this->btCalls as $c) {
            $isCall[\spl_object_id($c)] = true;
        }
        /** @var array<int, bool> $named object ids of the named calls (a bracketed one also stores the file) */
        $named = $isCall;
        foreach ($this->f->blocks as $b) {
            foreach ($b->ops as $op) {
                // a runtime helper that may run program code (a destructor, `__toString`; not a raise: Runtime::runsCode): that
                // code's frame takes the depth word's index and names itself into the entry below it, which must be ours
                if ($op->op === 'call' && !isset($isCall[\spl_object_id($op)]) && $this->helperRunsCode($op->sym)) {
                    $isCall[\spl_object_id($op)] = true;
                }
            }
        }
        if (\count($isCall) > \count($named)) {
            // a destructor such a helper runs reports the line last stored here: an inlined callee's line store stays (`btk`)
            foreach ($this->f->blocks as $b) {
                foreach ($b->ops as $k => $op) {
                    if ($op->op === 'st' && $op->sym === 'btl') {
                        $b->ops[$k] = (new LirOp('st', -1, $op->srcs, $op->imm, false, 'btk'))->at($op);
                    }
                }
            }
        }
        $hot = false;
        if ($isCall !== []) {
            $cold = Inline::coldBlocks($this->f->blocks);
            foreach ($this->f->blocks as $b) {
                if (isset($cold[$b->id])) {
                    continue;
                }
                foreach ($b->ops as $op) {
                    if ($op->isCall() && isset($isCall[\spl_object_id($op)])) {
                        $hot = true;
                        break 2;
                    }
                }
            }
        }
        if ($hot) {
            $isCall = [];
        }
        if ((!$hot || $this->btCalls === []) && $this->btFile !== []) {
            // no named call on the hot path (none at all, or raise paths only): the file goes beside each bracketed named call
            foreach ($this->f->blocks as $b) {
                $k = \array_search($this->btFile[1], $b->ops, true);
                if ($k !== false) {
                    if (($b->ops[(int)$k - 1] ?? null) !== $this->btFile[0]) {
                        throw new \LogicException('native: ' . $this->fn . ': the frame file store lost its address');
                    }
                    \array_splice($b->ops, (int)$k - 1, 2);
                    break;
                }
            }
        }
        /** @var array<int, bool> $after blocks that start with the index stored back: both edges of a bracketed call's `chkexc` */
        $after = [];
        foreach ($this->f->blocks as $b) {
            /** @var list<LirOp> $out */
            $out = [];
            $ops = $b->ops;
            foreach ($ops as $k => $op) {
                if ($op === $st) {
                    if ($hot) {
                        $out[] = $op;
                    }
                    continue;
                }
                $br = isset($isCall[\spl_object_id($op)]);
                if ($br) {
                    $a = $this->f->newVreg();
                    $out[] = new LirOp('adr', $a, [], 0, false, ObjectRuntime::BT_DEPTH);
                    $out[] = new LirOp('st', -1, [$this->btD1, $a], 0, false, 'bt');
                    if (isset($named[\spl_object_id($op)])) {
                        $fv = $this->f->newVreg();
                        $out[] = new LirOp('adr', $fv, [], $this->btFile[0]->imm, false, $this->btFile[0]->sym);
                        $out[] = new LirOp('st', -1, [$fv, $this->btEnt], 16);
                    }
                }
                if ($hot && $op->op === 'ret') {
                    $a = $this->f->newVreg();
                    $out[] = new LirOp('adr', $a, [], 0, false, ObjectRuntime::BT_DEPTH);
                    $out[] = new LirOp('st', -1, [$this->btD, $a], 0, false, 'bt');
                }
                $out[] = $op;
                if ($br) {
                    $next = $ops[$k + 1] ?? null;
                    if ($next !== null && $next->op === 'chkexc') {
                        // (the call's `chkexc` must follow it: EhVerify) on both edges; a shared landing pad storing the
                        // index again is harmless, the word holds it between bracketed calls anyway
                        $after[$next->t1] = true;
                        $after[$next->t2] = true;
                    } else {
                        $a = $this->f->newVreg();
                        $out[] = new LirOp('adr', $a, [], 0, false, ObjectRuntime::BT_DEPTH);
                        $out[] = new LirOp('st', -1, [$this->btD, $a], 0, false, 'bt');
                    }
                }
            }
            $b->ops = $out;
        }
        foreach ($this->f->blocks as $b) {
            if (isset($after[$b->id])) {
                $a = $this->f->newVreg();
                /** @var list<LirOp> $out */
                $out = [new LirOp('adr', $a, [], 0, false, ObjectRuntime::BT_DEPTH), new LirOp('st', -1, [$this->btD, $a], 0, false, 'bt')];
                foreach ($b->ops as $op) {
                    $out[] = $op;
                }
                $b->ops = $out;
            }
        }
    }

    private function fileLit(): int
    {
        return $this->lit($this->fileName());
    }

    /** The file a frame of this function reports (a prelude body: none). */
    private function fileName(): string
    {
        return $this->fd->isPrelude ? "\0" : ($this->fd->file !== '' ? $this->fd->file : $this->srcFile);
    }

    /**
     * A Throwable built here (`new`, a raise site) records where: `line` / `file` (php does it at construction;
     * two stores), and with a trace the frames above this one.
     */
    private function captureSite(string $class, int $e): void
    {
        $cd = $this->ct->classes[$class];
        // an internal body's Throwable: line 0, the marker the user call site's exceptional edge replaces ({@see sitePad});
        // the file stays the program's until then (a trace taken inside, `debug_backtrace`, prints its frames with it)
        $this->emit(new LirOp('st', -1, [$this->kInt($this->f->file === '' ? 0 : $this->curLine), $e], $cd->propertyOffset('line')));
        $this->emit(new LirOp('st', -1, [$this->fileLit(), $e], $cd->propertyOffset('file')));
        if ($this->btEnt >= 0 && $this->raiseFrame !== '' && !$this->btPass) {
            // raised inside a builtin (intdiv): php's trace starts with the builtin's own frame, called from this line
            $this->emit(new LirOp('st', -1, [$this->lit($this->raiseFrame), $this->btEnt], 0));
            $this->emit(new LirOp('st', -1, [$this->kInt($this->curLine), $this->btEnt], 8));
            $this->emit(new LirOp('st', -1, [$this->fileLit(), $this->btEnt], 16));
            $this->call(ObjectRuntime::BT_CAPTURE, [$e, $this->btD1, $this->kInt($cd->propertyOffset('traceNames')),
                $this->kInt($cd->propertyOffset('traceLines')), $this->kInt($cd->propertyOffset('traceFiles'))], '');
        } elseif ($this->btEnt >= 0) {
            // (a cell helper's own entry, written by its caller, names a frame php does not have: the frames above it)
            $this->call(ObjectRuntime::BT_CAPTURE, [$e, $this->btHelper() ? $this->aluK('addi', $this->btD, -1) : $this->btD, $this->kInt($cd->propertyOffset('traceNames')),
                $this->kInt($cd->propertyOffset('traceLines')), $this->kInt($cd->propertyOffset('traceFiles'))], '');
        }
    }

    // ── set_exception_handler ─────────────────────────────────────────

    /** @var array<string, bool> symbols installed as exception handlers */
    public array $handlers = [];

    /**
     * The function a handler argument names: a string literal, possibly boxed into the `mixed` parameter.
     * '' when it is anything else (a closure, a variable: callables are not lowered yet).
     */
    private static function handlerName(Node $a): string
    {
        while (!($a instanceof \Compile\Mir\StringConst)) {
            $c = $a->children();
            if (\count($c) !== 1 || $c[0] === null) {
                return '';
            }
            $a = $c[0];
        }
        return \ltrim($a->value, '\\');
    }

    /**
     * `set_exception_handler('f')` pushes `f` on the runtime's handler stack, `restore_exception_handler()`
     * pops it; `__nrt_uncaught` hands an uncaught Throwable to the top one ({@see Runtime::uncaught}).
     * The previous handler php returns is the PHP stack's top (null without the dispatcher).
     */
    private function exceptionHandler(\Compile\Mir\Call $n): int
    {
        $cells = isset($this->callees[self::XH_DISPATCH]);
        if ($n->function === 'restore_exception_handler') {
            $this->call(Runtime::XH_RESTORE, [], '');
            if ($cells) {
                $this->userCall($this->synth(self::XH_STACK, [new \Compile\Mir\IntConst(2, Type::int_()), new \Compile\Mir\NullConst(Type::null_())], Type::cell(), $n));
            }
            return $this->kInt(1);
        }
        // php answers the previous handler: the PHP stack's top before the push
        $prev = $cells ? $this->userCall($this->synth(self::XH_STACK, [new \Compile\Mir\IntConst(0, Type::int_()), new \Compile\Mir\NullConst(Type::null_())], Type::cell(), $n)) : -1;
        $fn = \count($n->args) === 1 ? self::handlerName($n->args[0]) : '';
        if ($fn !== '' && !isset($this->callees[$fn]) && $cells) {
            // a builtin's name (symfony's `set_exception_handler('is_int')` probe of the previous handler): a callable string
            // on the PHP stack, as a closure is
            $fn = '';
        }
        if ($fn === '' && \count($n->args) === 1 && $cells) {
            // a closure / callable array: kept on the PHP stack, called by the dispatcher the native stack holds
            $this->userCall($this->synth(self::XH_STACK, [new \Compile\Mir\IntConst(1, Type::int_()), $n->args[0]], Type::cell(), $n));
            $fn = self::XH_DISPATCH;
        } elseif ($cells) {
            // the name as given: what get_exception_handler() answers
            $h = \count($n->args) === 1 && $n->args[0] instanceof \Compile\Mir\StringConst ? $n->args[0] : new \Compile\Mir\NullConst(Type::null_());
            $this->userCall($this->synth(self::XH_STACK, [new \Compile\Mir\IntConst(1, Type::int_()), $h], Type::cell(), $n));
        }
        if ($fn === '' || !isset($this->callees[$fn])) {
            $this->reject('set_exception_handler with a callable other than a function name', '');
        }
        $sym = self::symbol($fn);
        $this->handlers[$sym] = true;
        $this->call(Runtime::XH_SET, [$this->adrSym($sym)], '');
        if ($prev >= 0) {
            return $prev;
        }
        $d = $this->kInt(MemoryAbi::CELL_NULL);
        $this->f->cellVregs[$d] = true;
        return $d;
    }

    // ── throw / try ───────────────────────────────────────────────────

    /**
     * `throw v`: the Throwable's +1 goes into x28 — a fresh object hands its own, an owned local
     * leaving the frame moves (`ownMove`), anything else is retained. Ends the block.
     */
    private function throwStmt(Throw_ $n): void
    {
        $v = $n->value;
        if (self::kind($v->type) === 'c') {
            $this->throwCell($n);
            return;
        }
        if (self::kind($v->type) !== 'o') {
            $this->rejectNode($n);
        }
        $e = $this->expr($v);
        $moved = $n->ownMove && $v instanceof \Compile\Mir\LoadLocal;
        if (!$moved && !$this->freshObj($v)) {
            $this->call(ObjectRuntime::RETAIN, [$e], '');
        }
        $this->emit(new LirOp('setexc', -1, [$e]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($n->ownLive)));
    }

    /**
     * `throw $c` of a cell (`new $cls(...)`, an erased element): the object it holds when that is a Throwable, else
     * php's Error ("Can only throw objects" / "Cannot throw objects that do not implement Throwable").
     */
    private function throwCell(Throw_ $n): void
    {
        $v = $n->value;
        $c = $this->cellOf($v);
        $own = $this->cellOwned($v);
        $mark = \count($this->tmpV);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $notObj = $this->f->newBlock();
        $isObj = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $notObj->id, $isObj->id));
        $saved = $this->enterCold($notObj);
        $this->raise('Error', $this->lit('Can only throw objects'), false);
        $this->cur = $saved;
        $this->start($isObj);
        $ok = $this->instanceOfCell(new \Compile\Mir\Instanceof_(new \Compile\Mir\LoadLocal($this->bindCellRecv($c), Type::cell()), 'Throwable'));
        $bad = $this->f->newBlock();
        $good = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$ok], 0, true, '', 'eq', $bad->id, $good->id));
        $saved = $this->enterCold($bad);
        $this->raise('Error', $this->lit('Cannot throw objects that do not implement Throwable'), false);
        $this->cur = $saved;
        $this->start($good);
        $this->truncTmp($mark);
        $e = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $moved = $n->ownMove && $v instanceof \Compile\Mir\LoadLocal;
        if (!$moved && !$own) {
            $this->call(ObjectRuntime::RETAIN, [$e], '');
        }
        $this->emit(new LirOp('setexc', -1, [$e]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($n->ownLive)));
    }

    /** The exit marker ({@see Runtime::EXIT_OBJ}): a pending "exception" no catch takes and no finally runs for. */
    private function exitPass(int $exc, int $pad): void
    {
        if (!self::$exitUsed || $this->rt === null) {
            return;
        }
        $this->rt->exitUsed = true;
        $this->exitData();
        $out = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$exc, $this->adrSym(Runtime::EXIT_OBJ)], 0, false, '', 'eq', $out->id, $go->id));
        $this->start($out);
        $this->emit(new LirOp('setexc', -1, [$exc]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
        $this->start($go);
    }

    /**
     * `exit($status)` / `die`: a string is printed (status 0), an int is the status; the exit marker is raised, so the
     * frames unwind dropping their locals (php 8's unwind_exit: no catch, no finally), and the uncaught path runs
     * the shutdown functions, the destructors of what is left and exits ({@see Runtime::uncaught}).
     */
    private function exitCall(Call $n): int
    {
        if ($this->rt === null) {
            $this->reject('exit without the exception runtime', '');
        }
        $this->rt->exitUsed = true;
        $this->exitData();
        $code = $this->kInt(0);
        if (\count($n->args) === 1) {
            $a = $n->args[0];
            $k = self::kind($a->type);
            if ($k === 's') {
                $this->echo($a);
            } elseif ($k === 'i' && $a->type->kind === Type::KIND_INT) {
                $code = $this->expr($a);
            } elseif (isset($this->callees[self::EXIT_ARG])) {
                $code = $this->userCall($this->synth(self::EXIT_ARG, [$a], Type::int_(), $n));
            } else {
                $this->rejectNode($a);
            }
        }
        $this->emit(new LirOp('st', -1, [$code, $this->adrSym(Runtime::EXIT_CODE)], 0));
        $this->emit(new LirOp('setexc', -1, [$this->adrSym(Runtime::EXIT_OBJ)]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($n->ownLive !== [] ? $n->ownLive : $this->stmtLive)));
        $this->start($this->f->newBlock());
        return $this->kInt(0);
    }

    /** The exit marker: a static object of a class id no class has (past `Closure`'s), never released; the status word. */
    private function exitData(): void
    {
        if (isset($this->rwData[Runtime::EXIT_OBJ])) {
            return;
        }
        $this->rwData[Runtime::EXIT_CODE] = \pack('P', 0);
        $this->ptrData['nrt_exit_desc'] = \pack('P', $this->ct->closureId + 1) . \str_repeat("\0", ClassTable::descriptorSize() - 8 + 40);
        $this->rwData[Runtime::EXIT_OBJ] = \pack('P', 0) . \pack('P', 1 << 40) . \pack('P', 0);
        $this->relocs[Runtime::EXIT_OBJ] = [MemoryAbi::OBJECT_DESCRIPTOR_OFFSET => 'nrt_exit_desc'];
    }

    /** The shutdown drain's symbol, '' when the program registers no shutdown function. */
    public function shutdownSym(): string
    {
        return isset($this->callees[self::SHUTDOWN]) ? self::symbol(self::SHUTDOWN) : '';
    }

    /** exit()'s argument of another class than string / int (prelude/native): printed when a string, the status. */
    public const EXIT_ARG = '__nat_exit_arg';
    /** The shutdown queue's drain (prelude/native/shutdown.php). */
    public const SHUTDOWN = '__nat_shutdown';

    private function pushHandler(int $landing, int $exc): void
    {
        $this->hLanding[] = $landing;
        $this->hExc[] = $exc;
        $this->hLoops[] = \count($this->loopCur);
    }

    private function popHandler(): void
    {
        \array_pop($this->hLanding);
        \array_pop($this->hExc);
        \array_pop($this->hLoops);
    }

    /**
     * try / catch / finally (§3.3, §3.4). The try body's exceptional edges enter `landing` with the
     * Throwable in `exc`; it dispatches on the class id to the first matching arm, else re-raises
     * outward (through the finally, when there is one). The finally body is lowered once
     * (canonical) and reached on every exit; a pending exception is re-raised after it.
     */
    private function tryCatch(TryCatch_ $n): void
    {
        $fin = $n->hasFinally;
        $pf = -1;
        $pv = -1;
        $finB = null;
        $finLanding = null;
        $finExc = -1;
        if ($fin) {
            $pf = $this->kInt(0);
            $pv = $this->kInt(0);
            $finB = $this->f->newBlock();
            $finLanding = $this->f->newBlock();
            $finExc = $this->f->newVreg();
            $this->finTry[] = $n;
            $this->finPf[] = $pf;
            $this->finPv[] = $pv;
            $this->finH[] = \count($this->hLanding);
            $this->pushHandler($finLanding->id, $finExc);
        }
        $join = $this->f->newBlock();
        $after = $fin && $finB !== null ? $finB : $join;
        $hasCatch = \count($n->catches) > 0;
        $landing = $this->f->newBlock();
        $exc = $this->f->newVreg();
        if ($hasCatch) {
            $this->pushHandler($landing->id, $exc);
        }
        foreach ($n->tryBody as $s) {
            $this->stmt($s);
        }
        if (!$this->cur->terminated()) {
            $this->br($after);
        }
        if ($hasCatch) {
            $this->popHandler();
            $this->f->blocks[] = $landing;
            $this->cur = $landing;
            $this->exitPass($exc, $this->pad($n->ownCatch));
            $this->genPass($exc, $this->pad($n->ownCatch));
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$exc], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            foreach ($n->catches as $c) {
                if (!$this->catchLive($c->types)) {
                    // only classes nothing declares: never matches, its body is never lowered (its variable is of no class)
                    continue;
                }
                $arm = $this->f->newBlock();
                $next = $this->f->newBlock();
                if (NativeLib::$building) {
                    $this->importCatch($c->types, $exc, $arm, $next);
                } else {
                    $this->classTest($c->types, $cid, $arm, $next);
                }
                $this->start($arm);
                $savedCaught = $this->caught;
                $this->caught = $exc;
                foreach ($c->body as $s) {
                    $this->stmt($s);
                }
                $this->caught = $savedCaught;
                if (!$this->cur->terminated()) {
                    $this->br($after);
                }
                $this->f->blocks[] = $next;
                $this->cur = $next;
            }
            $this->emit(new LirOp('setexc', -1, [$exc]));
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($n->ownCatch)));
        }
        if ($fin && $finB !== null && $finLanding !== null) {
            $this->popHandler();
            \array_pop($this->finTry);
            \array_pop($this->finPf);
            \array_pop($this->finPv);
            \array_pop($this->finH);
            $this->f->blocks[] = $finLanding;
            $this->cur = $finLanding;
            $this->exitPass($finExc, $this->pad($n->ownFinally));
            $this->emit(new LirOp('mov', $pv, [$finExc]));
            $this->emit(new LirOp('const', $pf, [], 1));
            $this->start($finB);
            $this->pendPf[] = $pf;
            $this->pendPv[] = $pv;
            $this->pendH[] = \count($this->hLanding);
            foreach ($n->finallyBody as $s) {
                $this->stmt($s);
            }
            \array_pop($this->pendPf);
            \array_pop($this->pendPv);
            \array_pop($this->pendH);
            if (!$this->cur->terminated()) {
                $rethrow = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$pf], 0, true, '', 'ne', $rethrow->id, $join->id));
                $this->f->blocks[] = $rethrow;
                $this->cur = $rethrow;
                $this->emit(new LirOp('setexc', -1, [$pv]));
                $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($n->ownFinally)));
            }
        }
        $this->f->blocks[] = $join;
        $this->cur = $join;
    }

    /** @param string[] $types a catch's classes: does any exist in this program? */
    private function catchLive(array $types): bool
    {
        foreach ($types as $t) {
            $t = \ltrim($t, '\\');
            if ($t === 'Throwable' || $this->ct->has($t) || $this->ct->isInterface($t)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Branch to `$yes` when class id `$cid` is one a catch of `$types` accepts: all for `Throwable`
     * (a class nothing declares adds none), as {@see cidIn}.
     * @param string[] $types
     */
    private function classTest(array $types, int $cid, LirBlock $yes, LirBlock $no): void
    {
        /** @var array<int, bool> $set */
        $set = [];
        foreach ($types as $t) {
            $t = \ltrim($t, '\\');
            if ($t === 'Throwable') {
                $this->br($yes);
                return;
            }
            if (!$this->ct->has($t) && !$this->ct->isInterface($t)) {
                // a class nothing declares (an uninstalled package's exception): php's catch never matches it
                continue;
            }
            foreach ($this->ct->idsOf($t) as $id) {
                $set[$id] = true;
            }
        }
        $this->cidIn($cid, \array_keys($set), $yes, $no, $types);
    }

    /**
     * A `return` / `break` / `continue` leaving open finally bodies: a pending exception of a canonical
     * finally being left is discarded (`return` only), then the finally bodies from the innermost down to
     * depth `$to` are inlined, each lowered with the handlers and finallys outside its own try.
     */
    private function leaveFinallys(int $to, bool $discard): void
    {
        if ($discard) {
            foreach ($this->pendPf as $i => $pf) {
                $this->objRelease($this->pendPv[$i]);
                $this->emit(new LirOp('const', $pf, [], 0));
                $this->emit(new LirOp('const', $this->pendPv[$i], [], 0));
            }
        }
        for ($i = \count($this->finTry) - 1; $i >= $to; $i--) {
            $t = $this->finTry[$i];
            /** @var int[] $hl */
            $hl = $this->hLanding;
            /** @var int[] $he */
            $he = $this->hExc;
            /** @var int[] $ho */
            $ho = $this->hLoops;
            /** @var TryCatch_[] $ft */
            $ft = $this->finTry;
            /** @var int[] $fp */
            $fp = $this->finPf;
            /** @var int[] $fv */
            $fv = $this->finPv;
            /** @var int[] $fh */
            $fh = $this->finH;
            $h = $this->finH[$i];
            $this->hLanding = \array_slice($hl, 0, $h);
            $this->hExc = \array_slice($he, 0, $h);
            $this->hLoops = \array_slice($ho, 0, $h);
            $this->finTry = \array_slice($ft, 0, $i);
            $this->finPf = \array_slice($fp, 0, $i);
            $this->finPv = \array_slice($fv, 0, $i);
            $this->finH = \array_slice($fh, 0, $i);
            // a label inside the finally body is a block per inlined copy (a goto stays inside its copy)
            $savedLabels = $this->labels;
            foreach ($t->finallyBody as $s) {
                foreach (self::labelFinDepths($s, 0) as $ln => $_) {
                    unset($this->labels[$ln]);
                }
            }
            foreach ($t->finallyBody as $s) {
                if ($this->cur->terminated()) {
                    break;
                }
                $this->stmt($s);
            }
            $this->labels = $savedLabels;
            $this->hLanding = $hl;
            $this->hExc = $he;
            $this->hLoops = $ho;
            $this->finTry = $ft;
            $this->finPf = $fp;
            $this->finPv = $fv;
            $this->finH = $fh;
        }
    }
}
