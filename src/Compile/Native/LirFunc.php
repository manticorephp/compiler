<?php

namespace Compile\Native;

/** A lowered function: blocks in layout order (index = position, `id` = label). */
final class LirFunc
{
    /** @var LirBlock[] */
    public array $blocks = [];
    public int $nextVreg = 0;
    public int $nextBlock = 0;
    /** @var array<int, bool> vregs of class `float` (d registers); every other vreg is an X register */
    public array $fpr = [];
    /** 8-byte frame slots `fslot` addresses (a by-ref argument's copy), placed after the spill slots */
    public int $frameSlots = 0;
    /** @var array<int, true> vregs holding a cell word, marked at every def by Lower ({@see CellVerify}) */
    public array $cellVregs = [];
    /** @var array<int, string> block id → symbol of the callee whose inlined body starts there (an asm note) */
    public array $inlined = [];

    public function __construct(public readonly string $name, public readonly string $symbol)
    {
    }

    public function newVreg(): int
    {
        return $this->nextVreg++;
    }

    public function newFvreg(): int
    {
        $v = $this->nextVreg++;
        $this->fpr[$v] = true;
        return $v;
    }

    public function newBlock(): LirBlock
    {
        return new LirBlock($this->nextBlock++);
    }
}
