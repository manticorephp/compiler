<?php

namespace Compile\Native;

/**
 * One machine instruction over physical registers. Op table: docs/design/native/backend.md.
 * Two pseudo-ops emit no bytes and mark the offset they sit at (docs/design/native/debuginfo.md): `loc`
 * (imm = source line, r = [inline scope]) and `cfi` (sym = event kind, r / imm = its operands).
 */
final class Inst
{
    /** @param list<int> $r */
    public function __construct(
        public readonly string $op,
        public readonly array $r = [],
        public readonly int $imm = 0,
        public readonly string $sym = '',
    ) {
    }

    public function isMark(): bool
    {
        return $this->op === 'loc' || $this->op === 'cfi';
    }
}
