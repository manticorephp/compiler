<?php

namespace Compile\Native;

/**
 * Exact live ranges per vreg (lifetime holes kept), built vreg by vreg: the blocks it is live out of
 * (walked back from its uses), then its events replayed last to first. Op i: uses at 2i, defs at 2i+1, ranges
 * inclusive — a value dying at op i and one born there share a register.
 * `crosses(v)`: live both before and after some call op (and not that call's own result).
 */
final class Ranges
{
    /** @var array<int, int[]> vreg → [s0, e0, s1, e1, …] ascending */
    public array $r = [];
    /** @var array<int, int> */
    public array $start = [];
    /** @var array<int, int> */
    public array $end = [];
    /** @var int[] use position (2i) of every call op, ascending */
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
        // bodies. Every op touching a vreg is noted once (2·pos a use, 2·pos+1 a def), with its block.
        /** @var array<int, int[]> $occ vreg → its events, ascending */
        $occ = [];
        /** @var array<int, int[]> $occB vreg → the block of each event */
        $occB = [];
        /** @var array<int, int[]> $up vreg → blocks that use it before any def of their own (live on entry) */
        $up = [];
        /** @var array<int, array<int, bool>> $defB vreg → blocks that define it */
        $defB = [];
        /** @var int[] $first op index of each block */
        $first = [];
        $p = 0;
        foreach ($f->blocks as $i => $b) {
            $first[$i] = $p;
            /** @var array<int, bool> $d */
            $d = [];
            /** @var array<int, bool> $u */
            $u = [];
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $s) {
                    $occ[$s][] = 2 * $p;
                    $occB[$s][] = $i;
                    if (!isset($d[$s]) && !isset($u[$s])) {
                        $u[$s] = true;
                        $up[$s][] = $i;
                    }
                }
                if ($op->dst >= 0) {
                    $occ[$op->dst][] = 2 * $p + 1;
                    $occB[$op->dst][] = $i;
                    $d[$op->dst] = true;
                    $defB[$op->dst][$i] = true;
                }
                if ($op->isCall()) {
                    $lv->calls[] = 2 * $p;
                    $lv->callDst[2 * $p] = $op->dst;
                }
                $p++;
            }
        }
        $first[$nb] = $p;
        // each vreg's events are dropped once its ranges are built: the peak is one of the two, not both
        foreach (\array_keys($occ) as $v) {
            $ev = $occ[$v];
            $ob = $occB[$v];
            unset($occ[$v], $occB[$v]);
            // live-out blocks: predecessors of a block it is live into, walked back until a def
            /** @var array<int, bool> $in */
            $in = [];
            /** @var array<int, bool> $out */
            $out = [];
            /** @var int[] $work */
            $work = [];
            foreach ($up[$v] ?? [] as $i) {
                $in[$i] = true;
                $work[] = $i;
            }
            $defs = $defB[$v] ?? [];
            unset($defB[$v], $up[$v]);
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
            foreach ($ob as $i) {
                $bs[$i] = true;
            }
            \krsort($bs);
            // the same events in the same order as a backward walk of the whole function: blocks last to first,
            // in each its live-out span, then its ops last to first (an op's def before its uses)
            /** @var int[] $rs reverse-built: head = last pair */
            $rs = [];
            $j = \count($ev) - 1;
            foreach ($bs as $i => $_) {
                $from = 2 * $first[$i];
                if (isset($out[$i])) {
                    self::add($rs, $from, 2 * $first[$i + 1] - 1);
                }
                while ($j >= 0 && $ob[$j] === $i) {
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
            $asc = [];
            for ($k = \count($rs) - 2; $k >= 0; $k -= 2) {
                $asc[] = $rs[$k];
                $asc[] = $rs[$k + 1];
            }
            $lv->r[$v] = $asc;
            $lv->start[$v] = $asc[0];
            $lv->end[$v] = $asc[\count($asc) - 1];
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

    public function overlaps(int $a, int $b): bool
    {
        $x = $this->r[$a];
        $y = $this->r[$b];
        $nx = \count($x);
        $ny = \count($y);
        $i = 0;
        $j = 0;
        while ($i < $nx && $j < $ny) {
            if ($x[$i + 1] < $y[$j]) {
                $i = self::skipTo($x, $i + 2, $nx, $y[$j]);
            } elseif ($y[$j + 1] < $x[$i]) {
                $j = self::skipTo($y, $j + 2, $ny, $x[$i]);
            } else {
                return true;
            }
        }
        return false;
    }

    /**
     * The first segment at or after `$from` (an even index) of `$r` that ends at or after `$p`, by binary search: a
     * long-lived vreg of a big function has thousands of segments, and the linear walk made allocation quadratic.
     * @param int[] $r
     */
    private static function skipTo(array $r, int $from, int $n, int $p): int
    {
        $lo = $from >> 1;
        $hi = $n >> 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($r[2 * $mid + 1] < $p) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return 2 * $lo;
    }

    public function crosses(int $v): bool
    {
        $x = $this->r[$v];
        $n = \count($x);
        $nc = \count($this->calls);
        for ($i = 0; $i < $n; $i += 2) {
            $lo = 0;
            $hi = $nc;
            while ($lo < $hi) {
                $mid = ($lo + $hi) >> 1;
                if ($this->calls[$mid] < $x[$i]) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            for ($c = $lo; $c < $nc && $this->calls[$c] < $x[$i + 1]; $c++) {
                if ($this->callDst[$this->calls[$c]] !== $v) {
                    return true;
                }
            }
        }
        return false;
    }
}
