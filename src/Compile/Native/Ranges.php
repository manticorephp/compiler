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
    /** Hulls only ({@see hulls}): no segments; {@see crosses} reads the hull */
    public bool $coarse = false;

    /**
     * `$coarseAbove`: past this many vregs with a range, only each vreg's hull (start, end) is computed ({@see hulls}),
     * which is all the coarse scan reads ({@see $coarse}).
     */
    public static function compute(LirFunc $f, int $coarseAbove = \PHP_INT_MAX): self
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
        $ranged = 0;
        for ($v = 0; $v < $nv; $v++) {
            $ranged += $gat[$v + 1] > $gat[$v] ? 1 : 0;
        }
        if ($ranged > $coarseAbove) {
            $lv->coarse = true;
            self::hulls($lv, $nb, $pred, $nv, $gat, $ev, $evB, $first);
            return $lv;
        }
        // per block, stamped with the vreg being walked (lists, not a map per vreg): live into it, defines it there,
        // live out of it, in the vreg's block set
        /** @var list<int> $inAt */
        $inAt = [];
        /** @var list<int> $defAt */
        $defAt = [];
        /** @var list<int> $outAt */
        $outAt = [];
        /** @var list<int> $bsAt */
        $bsAt = [];
        for ($i = 0; $i < $nb; $i++) {
            $inAt[] = -1;
            $defAt[] = -1;
            $outAt[] = -1;
            $bsAt[] = -1;
        }
        for ($v = 0; $v < $nv; $v++) {
            $g0 = $gat[$v];
            $g1 = $gat[$v + 1];
            if ($g0 === $g1) {
                continue;
            }
            // most vregs: one def, then only uses, all in one block (events ascend by position, blocks with it) — live
            // into no block and out of none, so the walk below would answer one segment, def to last use
            $e0 = $ev[$g0];
            if (($e0 & 1) === 1 && $evB[$g0] === $evB[$g1 - 1]) {
                $one = true;
                for ($k = $g0 + 1; $k < $g1; $k++) {
                    if (($ev[$k] & 1) === 1) {
                        $one = false;
                        break;
                    }
                }
                if ($one) {
                    $e1 = $ev[$g1 - 1];
                    $lv->at[$v] = \count($lv->seg);
                    $lv->seg[] = $e0;
                    $lv->seg[] = $e1;
                    $lv->to[$v] = \count($lv->seg);
                    $lv->start[$v] = $e0;
                    $lv->end[$v] = $e1;
                    continue;
                }
            }
            // live on entry: a block whose first event of this vreg is a use (an op's uses come before its def);
            // the blocks that define it
            /** @var int[] $work */
            $work = [];
            $last = -1;
            for ($k = $g0; $k < $g1; $k++) {
                $i = $evB[$k];
                if (($ev[$k] & 1) === 1) {
                    $defAt[$i] = $v;
                } elseif ($i !== $last && $inAt[$i] !== $v) {
                    $inAt[$i] = $v;
                    $work[] = $i;
                }
                $last = $i;
            }
            // live-out blocks: predecessors of a block it is live into, walked back until a def
            /** @var list<int> $bl the blocks it is live out of or has events in */
            $bl = [];
            while ($work !== []) {
                $i = \array_pop($work);
                foreach ($pred[$i] as $q) {
                    if ($outAt[$q] !== $v) {
                        $outAt[$q] = $v;
                        $bsAt[$q] = $v;
                        $bl[] = $q;
                    }
                    if ($inAt[$q] !== $v && $defAt[$q] !== $v) {
                        $inAt[$q] = $v;
                        $work[] = $q;
                    }
                }
            }
            for ($k = $g0; $k < $g1; $k++) {
                $i = $evB[$k];
                if ($bsAt[$i] !== $v) {
                    $bsAt[$i] = $v;
                    $bl[] = $i;
                }
            }
            $nbl = \count($bl);
            if ($nbl > 16) {
                $lo = $bl[0];
                $hi = $lo;
                foreach ($bl as $i) {
                    $lo = $i < $lo ? $i : $lo;
                    $hi = $i > $hi ? $i : $hi;
                }
                if ($hi - $lo <= 32 * $nbl) {
                    // a dense set (a value live across a stretch of the body): its blocks read off the stamps in order
                    /** @var list<int> $bl */
                    $bl = [];
                    for ($i = $lo; $i <= $hi; $i++) {
                        if ($bsAt[$i] === $v) {
                            $bl[] = $i;
                        }
                    }
                } else {
                    $bl = self::sorted($bl);
                }
            } else {
                // (most vregs live in a block or two: an insertion sort, not a call into the sort per vreg)
                for ($q = 1; $q < $nbl; $q++) {
                    $x = $bl[$q];
                    $y = $q - 1;
                    while ($y >= 0 && $bl[$y] > $x) {
                        $bl[$y + 1] = $bl[$y];
                        $y--;
                    }
                    $bl[$y + 1] = $x;
                }
            }
            // the same events in the same order as a backward walk of the whole function: blocks last to first,
            // in each its live-out span, then its ops last to first (an op's def before its uses)
            /** @var int[] $rs reverse-built: head = last pair */
            $rs = [];
            $j = $g1 - 1;
            for ($q = \count($bl) - 1; $q >= 0; $q--) {
                $i = $bl[$q];
                $from = 2 * $first[$i];
                if ($outAt[$i] === $v) {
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

    /** Blocks one vreg's walk may visit before it joins the batched walk ({@see hulls}) */
    private const WALK_CAP = 4096;
    /** Vregs per batched walk: one bit each in an int */
    private const BATCH = 62;

    /**
     * The hull of every vreg's exact live range — the same live-out blocks as {@see compute}, without the segments.
     * A vreg's walk back from its uses stops at its defs; one that visits more than {@see WALK_CAP} blocks (a value live
     * across most of a giant body) joins a batch, whose up to {@see BATCH} vregs walk together as bits of one int per
     * block: the per-vreg walk crossed the same 100 k+ blocks once per such vreg (minutes on the self-compile's biggest
     * bodies). Start: the lowest live-out or event block — its start when the vreg is live into it, else its first def.
     * End: the highest — its end when live out, else its last event.
     * @param array<int, int[]> $pred
     * @param list<int> $gat
     * @param list<int> $ev
     * @param list<int> $evB
     * @param int[] $first
     */
    private static function hulls(self $lv, int $nb, array $pred, int $nv, array $gat, array $ev, array $evB, array $first): void
    {
        /** @var list<int> $inS */
        $inS = [];
        /** @var list<int> $defS */
        $defS = [];
        /** @var list<int> $outS */
        $outS = [];
        for ($i = 0; $i < $nb; $i++) {
            $inS[] = 0;
            $defS[] = 0;
            $outS[] = 0;
        }
        /** @var list<int> $long */
        $long = [];
        for ($v = 0; $v < $nv; $v++) {
            $g0 = $gat[$v];
            $g1 = $gat[$v + 1];
            if ($g0 === $g1) {
                continue;
            }
            $stamp = $v + 1;
            /** @var list<int> $work */
            $work = [];
            $last = -1;
            for ($k = $g0; $k < $g1; $k++) {
                $i = $evB[$k];
                if (($ev[$k] & 1) === 1) {
                    $defS[$i] = $stamp;
                } elseif ($i !== $last && $inS[$i] !== $stamp) {
                    $inS[$i] = $stamp;
                    $work[] = $i;
                }
                $last = $i;
            }
            $lo = \PHP_INT_MAX;
            $hi = -1;
            $steps = 0;
            while ($work !== [] && $steps <= self::WALK_CAP) {
                $i = \array_pop($work);
                $steps++;
                foreach ($pred[$i] as $q) {
                    if ($outS[$q] !== $stamp) {
                        $outS[$q] = $stamp;
                        $lo = $q < $lo ? $q : $lo;
                        $hi = $q > $hi ? $q : $hi;
                    }
                    if ($inS[$q] !== $stamp && $defS[$q] !== $stamp) {
                        $inS[$q] = $stamp;
                        $work[] = $q;
                    }
                }
            }
            if ($work !== []) {
                $long[] = $v;
                continue;
            }
            self::hull($lv, $v, $lo, $hi, $gat, $ev, $evB, $first);
        }
        $nl = \count($long);
        if ($nl === 0) {
            return;
        }
        /** @var list<int> $inM */
        $inM = [];
        /** @var list<int> $defM */
        $defM = [];
        /** @var list<int> $outM */
        $outM = [];
        /** @var list<int> $pend bits live into the block not yet passed to its predecessors */
        $pend = [];
        for ($i = 0; $i < $nb; $i++) {
            $inM[] = 0;
            $defM[] = 0;
            $outM[] = 0;
            $pend[] = 0;
        }
        for ($c = 0; $c < $nl; $c += self::BATCH) {
            $n = $nl - $c < self::BATCH ? $nl - $c : self::BATCH;
            /** @var list<int> $touched every block whose masks this batch set */
            $touched = [];
            /** @var list<int> $work */
            $work = [];
            for ($j = 0; $j < $n; $j++) {
                $v = $long[$c + $j];
                $bit = 1 << $j;
                $last = -1;
                for ($k = $gat[$v]; $k < $gat[$v + 1]; $k++) {
                    $i = $evB[$k];
                    if ($inM[$i] === 0 && $defM[$i] === 0 && $outM[$i] === 0) {
                        $touched[] = $i;
                    }
                    if (($ev[$k] & 1) === 1) {
                        $defM[$i] |= $bit;
                    } elseif ($i !== $last && ($inM[$i] & $bit) === 0) {
                        $inM[$i] |= $bit;
                        if ($pend[$i] === 0) {
                            $work[] = $i;
                        }
                        $pend[$i] |= $bit;
                    }
                    $last = $i;
                }
            }
            while ($work !== []) {
                $i = \array_pop($work);
                $m = $pend[$i];
                $pend[$i] = 0;
                foreach ($pred[$i] as $q) {
                    if ($inM[$q] === 0 && $defM[$q] === 0 && $outM[$q] === 0) {
                        $touched[] = $q;
                    }
                    $outM[$q] |= $m;
                    $ni = $m & ~$defM[$q] & ~$inM[$q];
                    if ($ni !== 0) {
                        $inM[$q] |= $ni;
                        if ($pend[$q] === 0) {
                            $work[] = $q;
                        }
                        $pend[$q] |= $ni;
                    }
                }
            }
            // each vreg's lowest and highest live-out block: one pass up and one down, a bit settled once
            if (\count($touched) * 4 >= $nb) {
                // most blocks touched: a scan in block order beats sorting them (a touched block has a mask set)
                $touched = [];
                for ($i = 0; $i < $nb; $i++) {
                    if (($inM[$i] | $defM[$i] | $outM[$i]) !== 0) {
                        $touched[] = $i;
                    }
                }
            } else {
                \sort($touched);
            }
            /** @var list<int> $lo */
            $lo = [];
            /** @var list<int> $hi */
            $hi = [];
            for ($j = 0; $j < $n; $j++) {
                $lo[] = \PHP_INT_MAX;
                $hi[] = -1;
            }
            $seen = 0;
            $all = $n === 63 ? -1 : (1 << $n) - 1;
            foreach ($touched as $i) {
                $nw = $outM[$i] & ~$seen;
                if ($nw !== 0) {
                    for ($j = 0; $j < $n; $j++) {
                        if (($nw >> $j & 1) === 1) {
                            $lo[$j] = $i;
                        }
                    }
                    $seen |= $nw;
                    if ($seen === $all) {
                        break;
                    }
                }
            }
            $seen = 0;
            for ($t = \count($touched) - 1; $t >= 0; $t--) {
                $i = $touched[$t];
                $nw = $outM[$i] & ~$seen;
                if ($nw !== 0) {
                    for ($j = 0; $j < $n; $j++) {
                        if (($nw >> $j & 1) === 1) {
                            $hi[$j] = $i;
                        }
                    }
                    $seen |= $nw;
                    if ($seen === $all) {
                        break;
                    }
                }
            }
            for ($j = 0; $j < $n; $j++) {
                self::hull($lv, $long[$c + $j], $lo[$j], $hi[$j], $gat, $ev, $evB, $first);
            }
            foreach ($touched as $i) {
                $inM[$i] = 0;
                $defM[$i] = 0;
                $outM[$i] = 0;
                $pend[$i] = 0;
            }
        }
    }

    /**
     * `$v`'s start and end from its events and its lowest / highest live-out block (`$lo` > `$hi`: none).
     * @param list<int> $gat
     * @param list<int> $ev
     * @param list<int> $evB
     * @param int[] $first
     */
    private static function hull(self $lv, int $v, int $lo, int $hi, array $gat, array $ev, array $evB, array $first): void
    {
        $g0 = $gat[$v];
        $g1 = $gat[$v + 1];
        $fb = $evB[$g0];
        $lb = $evB[$g1 - 1];
        if ($lo < $fb) {
            $lv->start[$v] = 2 * $first[$lo];
        } else {
            $lv->start[$v] = ($ev[$g0] & 1) === 0 ? 2 * $first[$fb] : $ev[$g0];
        }
        if ($hi >= $lb) {
            $lv->end[$v] = 2 * $first[$hi + 1] - 1;
        } else {
            $lv->end[$v] = $ev[$g1 - 1];
        }
    }

    /** {@see crosses} over the hull: a call strictly inside it that does not define the vreg. */
    private function hullCrosses(int $v): bool
    {
        $s = $this->start[$v];
        $e = $this->end[$v];
        $nc = \count($this->calls);
        $lo = 0;
        $hi = $nc;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->calls[$mid] < $s) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        for ($c = $lo; $c < $nc && $this->calls[$c] < $e; $c++) {
            if ($this->callDst[$this->calls[$c]] !== $v) {
                return true;
            }
        }
        return false;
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

    /**
     * `$a` ascending, by a bottom-up merge sort over typed lists (`sort` takes cells in this program).
     * @param list<int> $a
     * @return list<int>
     */
    private static function sorted(array $a): array
    {
        $n = \count($a);
        /** @var list<int> $b */
        $b = [];
        for ($i = 0; $i < $n; $i++) {
            $b[] = 0;
        }
        for ($w = 1; $w < $n; $w *= 2) {
            for ($lo = 0; $lo < $n; $lo += 2 * $w) {
                $mid = \min($lo + $w, $n);
                $hi = \min($lo + 2 * $w, $n);
                $l = $lo;
                $r = $mid;
                for ($k = $lo; $k < $hi; $k++) {
                    if ($l < $mid && ($r >= $hi || $a[$l] <= $a[$r])) {
                        $b[$k] = $a[$l++];
                    } else {
                        $b[$k] = $a[$r++];
                    }
                }
            }
            $t = $a;
            $a = $b;
            $b = $t;
            // (else `$t` shares the buffer `$b` is written next, and every write would copy it)
            $t = [];
        }
        return $a;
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

    /**
     * The use positions of the calls `$v` is live across ({@see crosses}; exact ranges only).
     * @return list<int>
     */
    public function crossedCalls(int $v): array
    {
        /** @var list<int> $out */
        $out = [];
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
                    $out[] = $this->calls[$c];
                }
            }
        }
        return $out;
    }

    public function crosses(int $v): bool
    {
        if ($this->coarse) {
            return $this->hullCrosses($v);
        }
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
