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
        foreach ($lower->classFunctions() as $cf) {
            $lirs[] = $cf;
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
        $p->ptrData = $lower->ptrData;
        $p->relocs = $lower->relocs;
        $p->rwData = $lower->rwData;
        foreach ($p->functions as $insts) {
            foreach ($insts as $in) {
                $p->instCount += $in->op === 'label' ? 0 : 1;
            }
        }
        return $p;
    }
}
