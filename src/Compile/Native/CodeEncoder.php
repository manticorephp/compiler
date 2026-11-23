<?php

namespace Compile\Native;

/** One target's machine-code encoder: a function's {@see InstList} → bytes plus its relocations and marks. */
interface CodeEncoder
{
    public function encode(InstList $insts): string;

    /** @return list<int> byte offsets of the last {@see encode}'s relocations */
    public function relocOff(): array;

    /** @return list<string> their target symbols */
    public function relocSym(): array;

    /** @return list<int> their types ({@see Reloc}) */
    public function relocType(): array;

    /** @return list<int> byte offsets of the last {@see encode}'s `loc` / `cfi` marks */
    public function markOff(): array;

    /** @return list<Inst> the marks */
    public function markIn(): array;
}
