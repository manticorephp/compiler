<?php

namespace Compile\Native;

/**
 * Relocation types against a symbol, at a byte offset inside one function's code: the encoder's, which the object
 * writers map through {@see Target::machoReloc} / {@see Target::elfReloc}.
 */
final class Reloc
{
    public const BRANCH26 = 2;
    public const PAGE21 = 3;
    public const PAGEOFF12 = 4;
    /** x86_64 `call rel32` */
    public const X64_BRANCH = 10;
    /** x86_64 rip-relative disp32 (`lea r, [rip + sym]`) */
    public const X64_PCREL = 11;
    /** An arm64 PAGE21 / PAGEOFF12 against `sym + addend` carries the addend above the type: `type | addend << ADDEND_SHIFT` */
    public const ADDEND_SHIFT = 4;
    public const TYPE_MASK = 15;
    /** The largest addend folded into a PAGE21 / PAGEOFF12 (Text keeps the type word below bit 63; Mach-O's r_symbolnum is 24 bits) */
    public const MAX_ADDEND = 4095;
}
