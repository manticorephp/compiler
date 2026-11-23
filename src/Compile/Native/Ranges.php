<?php

namespace Compile\Native;

/**
 * Exact live ranges per vreg (lifetime holes kept), built vreg by vreg: the blocks it is live out of
 * (walked back from its uses), then its events replayed last to first. Op i: uses at 2i, defs at 2i+1, ranges
 * inclusive — a value dying at op i and one born there share a register.
 * `crosses(v)`: live both before and after some call op (and not that call's own result).
 * Flat int lists indexed by vreg (docs/design/native/compact-ir.md): no array per vreg, in the events nor in the result.
 */
final class Ranges
{
    /** @var list<int> every vreg's segments `[s0, e0, s1, e1, …]` ascending, vreg after vreg ({@see $at}) */
    public array $seg = [];
    /** @var list<int> vreg → index of its first segment in {@see $seg}, -1 = no range (the vreg never occurs) */
    public array $at = [];
    /** @var list<int> vreg → index past its last segment */
    public array $to = [];
    /** @var list<int> vreg → first position (-1: no range) */
    public array $start = [];
    /** @var list<int> vreg → last position */
    public array $end = [];
    /** @var list<int> use position (2i) of every call op, ascending */
    public array $calls = [];
    /** @var array<int, int> call use position → dst vreg (-1 none) */
    public array $callDst = [];

    public static function compute(LirFunc $f): self
    {
        $lv = new self();
        $nb = \count($f->blocks);
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int[]> $pred */
        $pred = [];
        for ($i = 0; $i < $nb; $i++) {
            $pred[$i] = [];
        }
        foreach ($f->blocks as $i => $b) {
            foreach ($b->successors() as $sid) {
                $pred[$index[$sid]][] = $i;
            }
        }
        // Per vreg, not per block: block live sets are vregs × blocks, gigabytes for the self-compile's biggest
        // bodies. Every op touching a vreg is one event (2·pos a use, 2·pos+1 a def) with its block, in flat lists
        // grouped by vreg (counted, then filled: an array per vreg was most of a big body's allocation peak).
        $nv = 0;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $nv = $s >= $nv ? $s + 1 : $nv;
                }
                $nv = $op->dst >= $nv ? $op->dst + 1 : $nv;
            }
        }
        /** @var list<int> $cnt vreg → its events, then (prefix sums) the next free slot of its group */
        $cnt = [];
        for ($v = 0; $v <= $nv; $v++) {
            $cnt[] = 0;
        }
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $cnt[$s]++;
                }
                if ($op->dst >= 0) {
                    $cnt[$op->dst]++;
                }
            }
        }
        /** @var list<int> $gat vreg → index of its first event */
        $gat = [];
        $sum = 0;
        for ($v = 0; $v <= $nv; $v++) {
            $gat[] = $sum;
            $sum += $cnt[$v];
            $cnt[$v] = $gat[$v];
        }
        /** @var list<int> $ev */
        $ev = [];
        /** @var list<int> $evB the block of each event */
        $evB = [];
        for ($k = 0; $k < $sum; $k++) {
            $ev[] = 0;
            $evB[] = 0;
        }
        /** @var int[] $first op index of each block */
        $first = [];
        $p = 0;
        foreach ($f->blocks as $i => $b) {
            $first[$i] = $p;
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $k = $cnt[$s]++;
                    $ev[$k] = 2 * $p;
                    $evB[$k] = $i;
                }
                if ($op->dst >= 0) {
                    $k = $cnt[$op->dst]++;
                    $ev[$k] = 2 * $p + 1;
                    $evB[$k] = $i;
                }
                if ($op->isCall()) {
                    $lv->calls[] = 2 * $p;
                    $lv->callDst[2 * $p] = $op->dst;
                }
                $p++;
            }
        }
        $first[$nb] = $p;
        unset($cnt);
        for ($v = 0; $v < $nv; $v++) {
            $lv->at[] = -1;
            $lv->to[] = -1;
            $lv->start[] = -1;
            $lv->end[] = -1;
        }
        for ($v = 0; $v < $nv; $v++) {
            $g0 = $gat[$v];
            $g1 = $gat[$v + 1];
            if ($g0 === $g1) {
                continue;
            }
            // live on entry: a block whose first event of this vreg is a use (an op's uses come before its def);
            // the blocks that define it
            /** @var array<int, bool> $in */
            $in = [];
            /** @var array<int, bool> $defs */
            $defs = [];
            /** @var int[] $work */
            $work = [];
            $last = -1;
            for ($k = $g0; $k < $g1; $k++) {
                $i = $evB[$k];
                if (($ev[$k] & 1) === 1) {
                    $defs[$i] = true;
                } elseif ($i !== $last && !isset($in[$i])) {
                    $in[$i] = true;
                    $work[] = $i;
                }
                $last = $i;
            }
            // live-out blocks: predecessors of a block it is live into, walked back until a def
            /** @var array<int, bool> $out */
            $out = [];
            while ($work !== []) {
                $i = \array_pop($work);
                foreach ($pred[$i] as $q) {
                    $out[$q] = true;
                    if (!isset($in[$q]) && !isset($defs[$q])) {
                        $in[$q] = true;
                        $work[] = $q;
                    }
                }
            }
            $bs = $out;
            for ($k = $g0; $k < $g1; $k++) {
                $bs[$evB[$k]] = true;
            }
            \krsort($bs);
            // the same events in the same order as a backward walk of the whole function: blocks last to first,
            // in each its live-out span, then its ops last to first (an op's def before its uses)
            /** @var int[] $rs reverse-built: head = last pair */
            $rs = [];
            $j = $g1 - 1;
            foreach ($bs as $i => $_) {
                $from = 2 * $first[$i];
                if (isset($out[$i])) {
                    self::add($rs, $from, 2 * $first[$i + 1] - 1);
                }
                while ($j >= $g0 && $evB[$j] === $i) {
                    $e = $ev[$j];
                    if (($e & 1) === 1) {
                        $c = \count($rs);
                        if ($c > 0 && $rs[$c - 2] === $from) {
                            $rs[$c - 2] = $e;
                        } else {
                            self::add($rs, $e, $e);
                        }
                    } else {
                        self::add($rs, $from, $e);
                    }
                    $j--;
                }
            }
            $lv->at[$v] = \count($lv->seg);
            for ($k = \count($rs) - 2; $k >= 0; $k -= 2) {
                $lv->seg[] = $rs[$k];
                $lv->seg[] = $rs[$k + 1];
            }
            $lv->to[$v] = \count($lv->seg);
            $lv->start[$v] = $rs[\count($rs) - 2];
            $lv->end[$v] = $rs[1];
        }
        return $lv;
    }

    /** @param int[] $rs */
    private static function add(array &$rs, int $a, int $b): void
    {
        $c = \count($rs);
        if ($c > 0 && $rs[$c - 2] <= $b + 1) {
            if ($a < $rs[$c - 2]) {
                $rs[$c - 2] = $a;
            }
            if ($b > $rs[$c - 1]) {
                $rs[$c - 1] = $b;
            }
            return;
        }
        $rs[] = $a;
        $rs[] = $b;
    }

    /** @return list<int> the vregs that have a range, ascending */
    public function vregs(): array
    {
        /** @var list<int> $out */
        $out = [];
        foreach ($this->start as $v => $s) {
            if ($s >= 0) {
                $out[] = $v;
            }
        }
        return $out;
    }

    public function overlaps(int $a, int $b): bool
    {
        $i = $this->at[$a];
        $nx = $this->to[$a];
        $j = $this->at[$b];
        $ny = $this->to[$b];
        while ($i < $nx && $j < $ny) {
            if ($this->seg[$i + 1] < $this->seg[$j]) {
                $i = $this->skipTo($i + 2, $nx, $this->seg[$j]);
            } elseif ($this->seg[$j + 1] < $this->seg[$i]) {
                $j = $this->skipTo($j + 2, $ny, $this->seg[$i]);
            } else {
                return true;
            }
        }
        return false;
    }

    /**
     * The first segment in `[$from, $n)` (even indices of {@see $seg}) that ends at or after `$p`, by binary search: a
     * long-lived vreg of a big function has thousands of segments, and the linear walk made allocation quadratic.
     */
    private function skipTo(int $from, int $n, int $p): int
    {
        $lo = $from >> 1;
        $hi = $n >> 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->seg[2 * $mid + 1] < $p) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return 2 * $lo;
    }

    public function crosses(int $v): bool
    {
        $n = $this->to[$v];
        $nc = \count($this->calls);
        for ($i = $this->at[$v]; $i < $n; $i += 2) {
            $lo = 0;
            $hi = $nc;
            while ($lo < $hi) {
                $mid = ($lo + $hi) >> 1;
                if ($this->calls[$mid] < $this->seg[$i]) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            for ($c = $lo; $c < $nc && $this->calls[$c] < $this->seg[$i + 1]; $c++) {
                if ($this->callDst[$this->calls[$c]] !== $v) {
                    return true;
                }
            }
        }
        return false;
    }
}
