<?php

namespace Compile\Native;

/** One target's machine-code encoder: a function's {@see Inst} list → bytes plus its relocations. */
interface CodeEncoder
{
    /** @param Inst[] $insts */
    public function encode(array $insts): string;

    /** @return Reloc[] relocations of the last {@see encode} */
    public function relocs(): array;

    /** @return array<int, array{int, Inst}> the `loc` / `cfi` marks of the last {@see encode}: byte offset, mark */
    public function marks(): array;
}
