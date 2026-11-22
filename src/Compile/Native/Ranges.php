<?php

namespace Compile\Native;

/**
 * Exact live ranges per vreg (lifetime holes kept), built by one backward walk per
 * block over a block-level liveness fixpoint. Op i: uses at 2i, defs at 2i+1, ranges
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
        /** @var array<int, array<int, bool>> $use */
        $use = [];
        /** @var array<int, array<int, bool>> $def */
        $def = [];
        foreach ($f->blocks as $i => $b) {
            $u = [];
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
        // a worklist, not sweeps of every block until nothing changes: a block is redone only when a successor's
        // live-in grew (the self-compile's biggest bodies spent minutes re-copying unchanged sets)
        /** @var array<int, int[]> $succ */
        $succ = [];
        /** @var array<int, int[]> $pred */
        $pred = [];
        for ($i = 0; $i < $nb; $i++) {
            $succ[$i] = [];
            $pred[$i] = [];
        }
        foreach ($f->blocks as $i => $b) {
            foreach ($b->successors() as $sid) {
                $succ[$i][] = $index[$sid];
                $pred[$index[$sid]][] = $i;
            }
        }
        /** @var int[] $work */
        $work = [];
        /** @var array<int, bool> $queued */
        $queued = [];
        for ($i = 0; $i < $nb; $i++) {
            $work[] = $i;
            $queued[$i] = true;
        }
        while ($work !== []) {
            $i = \array_pop($work);
            unset($queued[$i]);
            $o = [];
            foreach ($succ[$i] as $si) {
                foreach ($in[$si] as $v => $_) {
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
                foreach ($pred[$i] as $pi) {
                    if (!isset($queued[$pi])) {
                        $queued[$pi] = true;
                        $work[] = $pi;
                    }
                }
            }
        }
        /** @var int[] $first op index of each block */
        $first = [];
        $p = 0;
        foreach ($f->blocks as $i => $b) {
            $first[$i] = $p;
            $p += \count($b->ops);
            foreach ($b->ops as $k => $op) {
                if ($op->isCall()) {
                    $lv->calls[] = 2 * ($first[$i] + $k);
                    $lv->callDst[2 * ($first[$i] + $k)] = $op->dst;
                }
            }
        }
        /** @var array<int, int[]> $rs reverse-built: head = last pair */
        $rs = [];
        for ($i = $nb - 1; $i >= 0; $i--) {
            $ops = $f->blocks[$i]->ops;
            $n = \count($ops);
            $from = 2 * $first[$i];
            $to = 2 * ($first[$i] + $n) - 1;
            foreach ($out[$i] as $v => $_) {
                self::add($rs, $v, $from, $to);
            }
            for ($k = $n - 1; $k >= 0; $k--) {
                $op = $ops[$k];
                $pos = $first[$i] + $k;
                if ($op->dst >= 0) {
                    $d = $op->dst;
                    $c = isset($rs[$d]) ? \count($rs[$d]) : 0;
                    if ($c > 0 && $rs[$d][$c - 2] === $from) {
                        $rs[$d][$c - 2] = 2 * $pos + 1;
                    } else {
                        self::add($rs, $d, 2 * $pos + 1, 2 * $pos + 1);
                    }
                }
                foreach ($op->srcs as $s) {
                    self::add($rs, $s, $from, 2 * $pos);
                }
            }
        }
        foreach ($rs as $v => $flat) {
            $asc = [];
            for ($j = \count($flat) - 2; $j >= 0; $j -= 2) {
                $asc[] = $flat[$j];
                $asc[] = $flat[$j + 1];
            }
            $lv->r[$v] = $asc;
            $lv->start[$v] = $asc[0];
            $lv->end[$v] = $asc[\count($asc) - 1];
        }
        return $lv;
    }

    /** @param array<int, int[]> $rs */
    private static function add(array &$rs, int $v, int $a, int $b): void
    {
        $c = isset($rs[$v]) ? \count($rs[$v]) : 0;
        if ($c > 0 && $rs[$v][$c - 2] <= $b + 1) {
            if ($a < $rs[$v][$c - 2]) {
                $rs[$v][$c - 2] = $a;
            }
            if ($b > $rs[$v][$c - 1]) {
                $rs[$v][$c - 1] = $b;
            }
            return;
        }
        $rs[$v][] = $a;
        $rs[$v][] = $b;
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
