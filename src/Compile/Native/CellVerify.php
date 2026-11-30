<?php

namespace Compile\Native;

/**
 * The cell soundness net (docs/design/native/cells.md §2.5): a vreg Lower marked as a cell may be
 * defined only by a producer that yields a truthful tag — a `param` / `call` / `calli` of kind `c`, a
 * `ld` from a cell slot, the box (`orr` of a payload and a header; `fbits` of a plain finite double, whose own
 * bits are its cell word: the inline float box of C6), an encoded `const`, or a `mov`
 * from another cell vreg. Run after Lower, before Optimize; a violation fails the compile.
 */
final class CellVerify
{
    private const PRODUCERS = ['param' => true, 'const' => true, 'call' => true, 'calli' => true, 'ld' => true,
        'orr' => true, 'mov' => true, 'fbits' => true];

    public static function check(LirFunc $f): void
    {
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst < 0 || !isset($f->cellVregs[$op->dst])) {
                    continue;
                }
                $bad = !isset(self::PRODUCERS[$op->op])
                    || ($op->op === 'mov' && !isset($f->cellVregs[$op->srcs[0]]));
                if ($bad) {
                    $from = '';
                    if ($op->op === 'mov') {
                        // (the non-cell source's own definition: what to look for in Lower)
                        foreach ($f->blocks as $sb) {
                            foreach ($sb->ops as $so) {
                                if ($so->dst === $op->srcs[0]) {
                                    $from = ' (from v' . (string)$so->dst . ' = `' . $so->op . ($so->sym !== '' ? ' ' . $so->sym : '') . '`)';
                                    break 2;
                                }
                            }
                        }
                    }
                    throw new \RuntimeException('native: ' . $f->name . ': cell v' . (string)$op->dst
                        . ' defined by `' . $op->op . '`, not a cell producer' . $from . ' at line ' . (string)$op->line);
                }
            }
        }
    }
}
