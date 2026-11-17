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
    public int $instCount = 0;

    public static function build(Module $module): self
    {
        $p = new self();
        $fns = Lower::reachable($module);
        $lower = new Lower($fns, $module);
        /** @var LirFunc[] $lirs */
        $lirs = [];
        foreach ($fns as $fd) {
            $lirs[] = $lower->lowerFunction($fd);
        }
        $rt = new Runtime();
        foreach ($rt->functions(Lower::runtimeRoots($lirs)) as $rf) {
            $lirs[] = $rf;
        }
        $isel = new Arm64\Isel();
        foreach ($lirs as $lf) {
            Optimize::run($lf);
            $p->functions[$lf->symbol] = $isel->select($lf, RangeScan::run($lf));
        }
        $p->functions['main'] = Arm64\Isel::mainStub();
        $p->data = $lower->data;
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
}
