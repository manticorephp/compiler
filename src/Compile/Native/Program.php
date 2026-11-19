<?php

namespace Compile\Native;

use Compile\Mir\Module;

/** A whole native program: the reachable PHP functions, the runtime they call, `main`. */
final class Program
{
    /** @var array<string, Inst[]> symbol → code */
    public array $functions = [];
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

    public static function build(Module $module): self
    {
        ObjectRuntime::$poison = \getenv('NBE_POOL_POISON') === '1';
        self::$check = \getenv('NBE_CHECK') === '1';
        ClassTable::grantInitMaps($module);
        Lower::eraseCallables($module);
        $fns = Lower::reachable($module);
        $dump = (string)\getenv('NBE_MIR');
        if ($dump !== '') {
            // debug: the final MIR of every reachable function whose name contains $dump (debugging.md)
            foreach ($fns as $fd) {
                if (\str_contains($fd->name, $dump)) {
                    \fwrite(\STDERR, \Compile\Mir\Dump::fn($fd) . "\n");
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
        foreach ($fns as $fd) {
            $lf = $lower->lowerFunction($fd);
            CellVerify::check($lf);
            $lirs[] = $lf;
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
        /** @var string[] $drops */
        $drops = [];
        foreach ($lower->classFunctions() as $cf) {
            $lirs[] = $cf;
            $drops[] = $cf->symbol;
        }
        $rt->setDropTargets(\implode(',', $drops));
        if ($rt->needsCname) {
            $lirs[] = $lower->cnameFunction();
        }
        if ($rt->needsOcmp) {
            $lirs[] = $lower->ocmpFunction();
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
        $p = self::link($lirs, $rt, $lower->data, \getenv('NBE_EH_ASSERT') === '1', $lower->ptrData, $lower->relocs, $lower->rwData);
        $p->debug->names = $lower->debugNames();
        $p->debug->unit = $module->sourceFile;
        foreach ($lower->ffiLibs as $l => $_) {
            $p->libs[] = (string)$l;
        }
        return $p;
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
        foreach ($rt->functions(Lower::runtimeRoots($lirs)) as $rf) {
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
        $exc = $assert || self::raises($lirs);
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
                if (!isset($tolerant[$lf->symbol])) {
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
        $inline = !isset(Optimize::$off['inline']);
        $time = \getenv('NBE_TIME') === '1';
        /** @var array<string, int> $us phase → microseconds (NBE_TIME=1) */
        $us = ['inline' => 0, 'opt' => 0, 'regalloc' => 0, 'isel' => 0];
        foreach ($inl->order() as $lf) {
            $t0 = \hrtime(true);
            if ($inline && $inl->into($lf)) {
                EhVerify::check([$lf], $leaves);
            }
            $t1 = \hrtime(true);
            Optimize::run($lf);
            $t2 = \hrtime(true);
            $inl->done($lf);
            $us['inline'] += \intdiv($t1 - $t0 + \hrtime(true) - $t2, 1000);
            $us['opt'] += \intdiv($t2 - $t1, 1000);
        }
        if ($inline) {
            $lirs = self::live($lirs, $relocs);
        }
        $x64 = Target::$x64;
        $isel = new Arm64\Isel();
        $xsel = new X64\Isel();
        foreach ($lirs as $lf) {
            if ($lf->file !== '') {
                $p->debug->files[$lf->symbol] = $lf->file;
            }
            if ($lf->scopes !== []) {
                $p->debug->scopes[$lf->symbol] = $lf->scopes;
            }
            $t0 = \hrtime(true);
            $ra = RangeScan::run($lf);
            $t1 = \hrtime(true);
            try {
                $p->functions[$lf->symbol] = $x64 ? $xsel->select($lf, $ra) : $isel->select($lf, $ra);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (in function `' . $lf->symbol . '`)');
            }
            $us['regalloc'] += \intdiv($t1 - $t0, 1000);
            $us['isel'] += \intdiv(\hrtime(true) - $t1, 1000);
        }
        if ($time) {
            $line = 'native time (us):';
            foreach ($us as $k => $v) {
                $line .= ' ' . $k . '=' . (string)$v;
            }
            \fwrite(\STDERR, $line . "\n");
        }
        $init = CrashTrace::$on ? CrashTrace::INIT : '';
        $p->functions['main'] = $x64 ? X64\Isel::mainStub($exc, $init) : Arm64\Isel::mainStub($exc, $init);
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
        foreach ($p->functions as $insts) {
            foreach ($insts as $in) {
                $p->instCount += $in->op === 'label' || $in->op === 'note' || $in->isMark() ? 0 : 1;
            }
        }
        return $p;
    }

    /**
     * Runtime helpers and drop fns release what they hold and carry on: a destructor that throws inside one
     * leaves the exception pending while the rest is still freed ({@see EhVerify::tolerate}). A raise helper
     * `nrt_new_*` too: its constructor stores into a fresh object, whose old slots hold nothing to destroy.
     */
    private static function cleanup(string $sym): bool
    {
        return \str_starts_with($sym, '__nrt_') || \str_starts_with($sym, 'nrt_drop_') || \str_starts_with($sym, 'nrt_new_');
    }

    /**
     * The functions still referenced once inlining is done (inliner.md §2.6): reachable from `main`'s callees
     * and every data relocation (descriptors, drop fns, shape tables) through `call` / `calli` / `adr` symbols.
     * Layout order is kept.
     * @param LirFunc[] $lirs
     * @param array<string, array<int, string>> $relocs
     * @return LirFunc[]
     */
    private static function live(array $lirs, array $relocs): array
    {
        /** @var array<string, LirFunc> $by */
        $by = [];
        foreach ($lirs as $lf) {
            $by[$lf->symbol] = $lf;
        }
        /** @var string[] $work */
        $work = [Lower::symbol('__main'), Runtime::FLUSH, Runtime::UNCAUGHT, CrashTrace::INIT];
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
