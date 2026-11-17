<?php

namespace Compile\Native\Arm64;

/** One arm64 machine instruction over physical registers. Op table: docs/design/native/backend.md. */
final class Inst
{
    /** @param int[] $r */
    public function __construct(
        public readonly string $op,
        public readonly array $r = [],
        public readonly int $imm = 0,
        public readonly string $sym = '',
    ) {
    }
}
