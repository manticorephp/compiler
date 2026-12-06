<?php

namespace Compile\Native;

/** A function's register allocation ({@see RangeScan}): each vreg has a register of its class or a frame slot. */
final class Alloc
{
    /** @var list<int> vreg → physical register (its class is the vreg's), -1 none */
    public array $reg = [];
    /** @var list<int> vreg → spill slot index, -1 none */
    public array $slot = [];
    public int $nSlots = 0;
    /** @var array<int, list<int>> call op position (in block order) → vregs held in a caller-saved register across it, saved to
     *  their slot before the call and reloaded after ({@see RangeScan::split}); one holding no register (evicted) is skipped */
    public array $save = [];
    /** @var int[] callee-saved X registers handed out, ascending */
    public array $usedCallee = [];
    /** @var int[] callee-saved d registers handed out, ascending */
    public array $usedCalleeF = [];
}
