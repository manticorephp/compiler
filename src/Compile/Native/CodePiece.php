<?php

namespace Compile\Native;

/**
 * One function's machine code as {@see Text::piece} encoded it, until {@see Text::put} places it in layout order:
 * the relocations and marks already in {@see Text}'s compact form (offsets from the function start).
 */
final class CodePiece
{
    /**
     * @param list<int> $relocAt offset from the function start | type << {@see Text::TYPE_SHIFT}
     * @param list<string> $relocSym
     * @param list<int> $markOff
     * @param list<Inst> $markIn
     */
    public function __construct(
        public readonly string $bytes,
        public readonly array $relocAt,
        public readonly array $relocSym,
        public readonly array $markOff,
        public readonly array $markIn,
        public readonly int $insts,
    ) {
    }
}
