<?php

namespace Compile\Native;

/**
 * Live intervals over the layout order. Non-SSA, so each vreg gets ONE hull
 * [start, end] covering every def, use and block boundary it is live across.
 * Op i: uses at 2i, defs at 2i+1 — a value dying at op i and one born there
 * may share a register; two values read by the same op may not.
 * ponytail: hull, not a range list — a loop-carried temp pins its register
 * over the whole loop; split ranges when register pressure matters.
 */
final class Liveness
{
    /** @var array<int, int> */
    public array $start = [];
    /** @var array<int, int> */
    public array $end = [];
    /** @var int[] use position of every op that calls out (bl), ascending */
    public array $calls = [];

    public static function compute(LirFunc $f): self
    {
        $lv = new self();
        $nb = \count($f->blocks);
        /** @var array<int, int> $index block id → layout index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, array<int, bool>> $use */
        $use = [];
        /** @var array<int, array<int, bool>> $def */
        $def = [];
        foreach ($f->blocks as $i => $b) {
            /** @var array<int, bool> $u */
            $u = [];
            /** @var array<int, bool> $d */
            $d = [];
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    if (!isset($d[$s])) {
                        $u[$s] = true;
                    }
                }
                if ($op->dst >= 0) {
                    $d[$op->dst] = true;
                }
            }
            $use[$i] = $u;
            $def[$i] = $d;
        }
        /** @var array<int, array<int, bool>> $in */
        $in = [];
        /** @var array<int, array<int, bool>> $out */
        $out = [];
        for ($i = 0; $i < $nb; $i++) {
            $in[$i] = $use[$i];
            $out[$i] = [];
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            for ($i = $nb - 1; $i >= 0; $i--) {
                /** @var array<int, bool> $o */
                $o = [];
                foreach ($f->blocks[$i]->successors() as $sid) {
                    foreach ($in[$index[$sid]] as $v => $_) {
                        $o[$v] = true;
                    }
                }
                $out[$i] = $o;
                $n = $use[$i];
                foreach ($o as $v => $_) {
                    if (!isset($def[$i][$v])) {
                        $n[$v] = true;
                    }
                }
                if (\count($n) !== \count($in[$i])) {
                    $in[$i] = $n;
                    $changed = true;
                }
            }
        }
        $p = 0;
        foreach ($f->blocks as $i => $b) {
            $from = 2 * $p;
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $lv->extend($s, 2 * $p);
                }
                if ($op->dst >= 0) {
                    $lv->extend($op->dst, 2 * $p + 1);
                }
                if ($op->isCall()) {
                    $lv->calls[] = 2 * $p;
                }
                $p++;
            }
            $to = 2 * $p - 1;
            foreach ($in[$i] as $v => $_) {
                $lv->extend($v, $from);
            }
            foreach ($out[$i] as $v => $_) {
                $lv->extend($v, $to);
            }
        }
        return $lv;
    }

    private function extend(int $v, int $pos): void
    {
        if (!isset($this->start[$v])) {
            $this->start[$v] = $pos;
            $this->end[$v] = $pos;
            return;
        }
        if ($pos < $this->start[$v]) {
            $this->start[$v] = $pos;
        }
        if ($pos > $this->end[$v]) {
            $this->end[$v] = $pos;
        }
    }

    /** Live across a bl: born before the call, still needed after it. */
    public function crossesCall(int $v): bool
    {
        $s = $this->start[$v];
        $e = $this->end[$v];
        foreach ($this->calls as $c) {
            if ($c > $s) {
                return $e > $c + 1;
            }
        }
        return false;
    }
}
