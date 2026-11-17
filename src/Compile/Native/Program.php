<?php

namespace Compile\Native;

use Compile\Mir\Module;
use Compile\Mir\NothrowSummary;

/** A whole native program: the reachable PHP functions, the runtime they call, `main`. */
final class Program
{
    /** @var array<string, Arm64\Inst[]> symbol → code */
    public array $functions = [];
    /** @var array<string, string> read-only data symbol → bytes */
    public array $data = [];
    /** @var array<string, int> zero-filled data symbol → size */
    public array $bss = [];
    public int $instCount = 0;

    public static function build(Module $module): self
    {
        $fns = Lower::reachable($module);
        $rt = new Runtime();
        $lower = new Lower($fns, $module);
        $lower->useExceptions(NothrowSummary::fromModule($module), $rt);
        /** @var LirFunc[] $lirs */
        $lirs = [];
        foreach ($fns as $fd) {
            $lirs[] = $lower->lowerFunction($fd);
        }
        return self::link($lirs, $rt, $lower->data, \getenv('NBE_EH_ASSERT') === '1');
    }

    /**
     * Runtime helpers, EhVerify, optimization, selection for lowered functions `$lirs`.
     * `$assert` (NBE_EH_ASSERT=1): trap when x28 is set after a call judged nothrow.
     * @param LirFunc[] $lirs
     * @param array<string, string> $data
     */
    public static function link(array $lirs, Runtime $rt, array $data, bool $assert = false): self
    {
        $p = new self();
        $exc = $assert || self::raises($lirs);
        $roots = Lower::runtimeRoots($lirs);
        if ($exc) {
            $roots[] = Runtime::UNCAUGHT;
        }
        foreach ($rt->functions($roots) as $rf) {
            $lirs[] = $rf;
        }
        EhVerify::check($lirs);
        if ($assert) {
            $leaves = EhVerify::leaves($lirs);
            foreach ($lirs as $lf) {
                EhVerify::assertNothrow($lf, $leaves);
            }
        }
        $isel = new Arm64\Isel();
        foreach ($lirs as $lf) {
            Optimize::run($lf);
            $p->functions[$lf->symbol] = $isel->select($lf, RangeScan::run($lf));
        }
        $p->functions['main'] = Arm64\Isel::mainStub($exc);
        $p->data = $data;
        foreach ($rt->data as $k => $v) {
            $p->data[$k] = $v;
        }
        $p->bss = $rt->bss;
        foreach ($p->functions as $insts) {
            foreach ($insts as $in) {
                $p->instCount += $in->op === 'label' ? 0 : 1;
            }
        }
        return $p;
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
