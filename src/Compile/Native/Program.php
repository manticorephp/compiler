<?php

namespace Compile\Native;

use Compile\Mir\Module;

/** A whole native program: the reachable PHP functions, the runtime they call, `main`. */
final class Program
{
    /** @var array<string, Arm64\Inst[]> symbol → code */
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
    /** @var array<string, string> NBE_EH_ASSERT messages, data symbol → bytes */
    public array $assertData = [];

    public static function build(Module $module): self
    {
        ClassTable::grantInitMaps($module);
        $fns = Lower::reachable($module);
        $rt = new Runtime();
        $lower = new Lower($fns, $module);
        $lower->useExceptions($rt);
        /** @var LirFunc[] $lirs */
        $lirs = [];
        foreach ($fns as $fd) {
            $lf = $lower->lowerFunction($fd);
            CellVerify::check($lf);
            $lirs[] = $lf;
        }
        $lower->staticInits($lirs);
        $rt->functions(Lower::runtimeRoots($lirs));
        foreach ($lower->raiseFunctions() as $rf) {
            $lirs[] = $rf;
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
        $rt->throwables = $lower->throwableNames();
        $rt->messageOffset = $lower->messageOffset();
        return self::link($lirs, $rt, $lower->data, \getenv('NBE_EH_ASSERT') === '1', $lower->ptrData, $lower->relocs, $lower->rwData);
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
        $isel = new Arm64\Isel();
        foreach ($lirs as $lf) {
            Optimize::run($lf);
            $p->functions[$lf->symbol] = $isel->select($lf, RangeScan::run($lf));
        }
        $p->functions['main'] = Arm64\Isel::mainStub($exc);
        $p->data = $data + $p->assertData;
        foreach ($rt->data as $k => $v) {
            $p->data[$k] = $v;
        }
        $p->bss = $rt->bss;
        $p->ptrData = $ptrData;
        $p->relocs = $relocs;
        $p->rwData = $rwData;
        foreach ($p->functions as $insts) {
            foreach ($insts as $in) {
                $p->instCount += $in->op === 'label' ? 0 : 1;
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
