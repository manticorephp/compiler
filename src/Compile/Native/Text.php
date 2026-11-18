<?php

namespace Compile\Native;

/**
 * Every function encoded once, in layout order: the text section's bytes, each function's offset and size,
 * the relocations (offsets from the section start) and the `loc` / `cfi` marks. Both object writers, the
 * DWARF and unwind builders and the crash table read it.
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

    /** @param array<string, Inst[]> $functions */
    public static function encode(array $functions): self
    {
        $t = new self();
        $enc = Target::encoder();
        foreach ($functions as $name => $insts) {
            try {
                $code = $enc->encode($insts);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (in function `' . $name . '`)');
            }
            $at = \strlen($t->bytes);
            $t->off[$name] = $at;
            $t->size[$name] = \strlen($code);
            foreach ($enc->relocs() as $rl) {
                $t->relocs[] = new Reloc($at + $rl->offset, $rl->sym, $rl->type);
            }
            $m = $enc->marks();
            if ($m !== []) {
                $t->marks[$name] = $m;
            }
            $t->bytes .= $code;
        }
        return $t;
    }
}
