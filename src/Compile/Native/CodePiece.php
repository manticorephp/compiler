<?php

namespace Compile\Native;

/**
 * One function's machine code as {@see Text::piece} encoded it, until {@see Text::put} places it in layout order:
 * the relocations and marks already in {@see Text}'s compact form (offsets from the function start).
 */
final class CodePiece
{
    /**
     * @param list<int> $relocOff
     * @param list<string> $relocSym
     * @param list<int> $relocType
     * @param list<int> $markOff
     * @param list<Inst> $markIn
     */
    public function __construct(
        public readonly string $bytes,
        public readonly array $relocOff,
        public readonly array $relocSym,
        public readonly array $relocType,
        public readonly array $markOff,
        public readonly array $markIn,
        public readonly int $insts,
    ) {
    }
}
