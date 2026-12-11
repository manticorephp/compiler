<?php

namespace Compile\Native;

/** A lowered function: blocks in layout order (index = position, `id` = label). */
final class LirFunc
{
    /** @var LirBlock[] */
    public array $blocks = [];
    public int $nextVreg = 0;
    public int $nextBlock = 0;
    private const MAX_BLOCKS = 300000;
    /** @var array<int, bool> vregs of class `float` (d registers); every other vreg is an X register */
    public array $fpr = [];
    /** 8-byte frame slots `fslot` addresses (a by-ref argument's copy), placed after the spill slots */
    public int $frameSlots = 0;
    /** @var array<int, true> vregs holding a cell word, marked at every def by Lower ({@see CellVerify}) */
    public array $cellVregs = [];
    /** @var array<int, string> block id → symbol of the callee whose inlined body starts there (an asm note) */
    public array $inlined = [];
    /** Source file of the function ('' = generated code: runtime helpers, drop fns) */
    public string $file = '';
    /**
     * @var array<int, array{string, int, int}> inline scope id (1-based) → [callee symbol, parent scope, call line]: the
     * bodies {@see Inline} copied in, for DWARF inlined frames and the crash trace (docs/design/native/debuginfo.md)
     */
    public array $scopes = [];
    /**
     * Parked ({@see Program::park}): the full body as {@see PartCache::encodeLir} text while `blocks` hold only the
     * skeleton the whole-program passes read; null once the body is live.
     */
    public ?string $parked = null;
    /** @var ?list<int> a parked body's skeleton ({@see Skel}) until the whole-program passes have read it; its `blocks` are empty */
    public ?array $skel = null;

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

    /**
     * One 0 per vreg: a pass's per-vreg counts and marks are lists indexed by vreg, not maps (a map lookup per operand
     * was most of the time of the passes that keep them).
     * @return list<int>
     */
    public function vregZeros(): array
    {
        /** @var list<int> $z */
        $z = [];
        $n = $this->nextVreg;
        for ($v = 0; $v < $n; $v++) {
            $z[] = 0;
        }
        return $z;
    }

    public function newBlock(): LirBlock
    {
        if ($this->nextBlock >= self::MAX_BLOCKS) {
            // a lowering that fans out (an arm per class x member) is a refusal naming where, not a compiler that eats the machine
            $at = '';
            if (\getenv('NBE_REJECT_TRACE') === '1') {
                $at = "\n" . (new \Exception())->getTraceAsString();
            }
            if (Lower::$attr) {
                // NBE_ATTR: where the blocks went
                $at .= "\n" . Lower::attrDump();
            }
            throw new \RuntimeException('native: ' . $this->name . ': lowering exceeds ' . (string)self::MAX_BLOCKS . ' blocks' . $at);
        }
        return new LirBlock($this->nextBlock++);
    }
}
