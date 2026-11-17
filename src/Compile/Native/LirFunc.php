<?php

namespace Compile\Native;

/** A lowered function: blocks in layout order (index = position, `id` = label). */
final class LirFunc
{
    /** @var LirBlock[] */
    public array $blocks = [];
    public int $nextVreg = 0;
    public int $nextBlock = 0;

    public function __construct(public readonly string $name, public readonly string $symbol)
    {
    }

    public function newVreg(): int
    {
        return $this->nextVreg++;
    }

    public function newBlock(): LirBlock
    {
        return new LirBlock($this->nextBlock++);
    }
}
