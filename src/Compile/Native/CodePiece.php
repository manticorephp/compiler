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

    /** As one string for a `-j` worker's parent ({@see Text::fromWire}). */
    public function wire(): string
    {
        $marks = '';
        foreach ($this->markIn as $i => $in) {
            $marks .= ($i > 0 ? "\x1b" : '') . $in->op . "\x1f" . \implode(',', $in->r) . "\x1f" . (string)$in->imm . "\x1f" . $in->sym;
        }
        /** @var list<string> $ra */
        $ra = [];
        foreach ($this->relocAt as $o) {
            $ra[] = (string)$o;
        }
        /** @var list<string> $mo */
        $mo = [];
        foreach ($this->markOff as $o) {
            $mo[] = (string)$o;
        }
        return Wire::pack([$this->bytes, \implode(',', $ra), \implode("\x1b", $this->relocSym), \implode(',', $mo), $marks, (string)$this->insts]);
    }
}
