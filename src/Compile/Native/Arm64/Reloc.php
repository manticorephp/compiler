<?php

namespace Compile\Native\Arm64;

/** A relocation against a symbol, at a byte offset inside one function's code. */
final class Reloc
{
    public const BRANCH26 = 2;
    public const PAGE21 = 3;
    public const PAGEOFF12 = 4;

    public function __construct(
        public readonly int $offset,
        public readonly string $sym,
        public readonly int $type,
    ) {
    }
}
