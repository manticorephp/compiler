<?php

namespace Compile\Native;

/** A function's register allocation ({@see RangeScan}): each vreg has a register of its class or a frame slot. */
final class Alloc
{
    /** @var array<int, int> vreg → physical register (its class is the vreg's) */
    public array $reg = [];
    /** @var array<int, int> vreg → spill slot index */
    public array $slot = [];
    public int $nSlots = 0;
    /** @var int[] callee-saved X registers handed out, ascending */
    public array $usedCallee = [];
    /** @var int[] callee-saved d registers handed out, ascending */
    public array $usedCalleeF = [];
}
