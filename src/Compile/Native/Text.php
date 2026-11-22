<?php

namespace Compile\Native;

/**
 * Every function encoded once, in layout order: the text section's bytes, each function's offset and size,
 * the relocations (offsets from the section start) and the `loc` / `cfi` marks. Both object writers, the
 * DWARF and unwind builders and the crash table read it. {@see Program::link} streams each function in as it is
 * selected ({@see add}), so a program's machine code never sits in memory as `Inst` objects all at once.
 */
final class Text
{
    public string $bytes = '';
    /** @var array<string, int> symbol → offset */
    public array $off = [];
    /** @var array<string, int> symbol → size in bytes */
    public array $size = [];
    /** @var Reloc[] offsets from the start of the section */
    public array $relocs = [];
    /** @var array<string, array<int, array{int, Inst}>> symbol → marks, offsets from the function start */
    public array $marks = [];
    /** machine instructions added (labels and marks excluded) */
    public int $insts = 0;
    private ?CodeEncoder $enc = null;

    /** @param array<string, Inst[]> $functions */
    public static function encode(array $functions): self
    {
        $t = new self();
        foreach ($functions as $name => $insts) {
            $t->add((string)$name, $insts);
        }
        return $t;
    }

    /** Append function `$name`'s machine code. @param Inst[] $insts */
    public function add(string $name, array $insts): void
    {
        $enc = $this->enc ??= Target::encoder();
        try {
            $code = $enc->encode($insts);
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . ' (in function `' . $name . '`)');
        }
        $at = \strlen($this->bytes);
        $this->off[$name] = $at;
        $this->size[$name] = \strlen($code);
        foreach ($enc->relocs() as $rl) {
            $this->relocs[] = new Reloc($at + $rl->offset, $rl->sym, $rl->type);
        }
        $m = $enc->marks();
        if ($m !== []) {
            $this->marks[$name] = $m;
        }
        $this->bytes .= $code;
        foreach ($insts as $in) {
            $this->insts += $in->op === 'label' || $in->op === 'note' || $in->isMark() ? 0 : 1;
        }
    }
}
