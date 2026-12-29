<?php

namespace Compile\Native;

/**
 * Loop depth per block from the control flow, not from the layout: a cold arm laid out at the function's end that jumps back
 * into the body is no loop, though it branches backward ({@see Licm} reads layout spans and checks each one).
 * Tarjan's interval nesting: headers in descending preorder, each collapses the blocks that reach its back edges
 * (union-find), so every block is absorbed once. An entry into a loop past its header (irreducible) is left out of it.
 */
final class Loops
{
    /** @return list<int> block position → number of loops around it */
    public static function depths(LirFunc $f): array
    {
        $nb = \count($f->blocks);
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var list<int> $sa block → its first successor, -1 none */
        $sa = [];
        /** @var list<int> $sb block → its second successor, -1 none */
        $sb = [];
        /** @var list<int> $next edge → 1 + the next edge into the same block, 0 none */
        $next = [];
        /** @var list<int> $from edge → its source */
        $from = [];
        /** @var list<int> $head block → 1 + its first incoming edge, 0 none */
        $head = [];
        /** @var list<int> $pre block → preorder number, -1 unreachable */
        $pre = [];
        /** @var list<int> $last block → highest preorder number in its subtree */
        $last = [];
        /** @var list<int> $in block → header of the innermost loop around it (itself not counted), -1 none */
        $in = [];
        /** @var list<int> $uf */
        $uf = [];
        /** @var list<int> $depth */
        $depth = [];
        /** @var list<int> $turn successors already taken by the walk */
        $turn = [];
        for ($i = 0; $i < $nb; $i++) {
            $sa[] = -1;
            $sb[] = -1;
            $head[] = 0;
            $pre[] = -1;
            $last[] = -1;
            $in[] = -1;
            $uf[] = $i;
            $depth[] = 0;
            $turn[] = 0;
        }
        foreach ($f->blocks as $i => $b) {
            foreach ($b->successors() as $k => $id) {
                $s = $index[$id];
                if ($k === 0) {
                    $sa[$i] = $s;
                } else {
                    $sb[$i] = $s;
                }
                $next[] = $head[$s];
                $from[] = $i;
                $head[$s] = \count($from);
            }
        }
        /** @var list<int> $order preorder number → block */
        $order = [0];
        $pre[0] = 0;
        /** @var list<int> $stack */
        $stack = [0];
        $top = 0;
        while ($top >= 0) {
            $i = $stack[$top];
            $t = $turn[$i];
            if ($t < 2) {
                $turn[$i] = $t + 1;
                $s = $t === 0 ? $sa[$i] : $sb[$i];
                if ($s >= 0 && $pre[$s] < 0) {
                    $pre[$s] = \count($order);
                    $order[] = $s;
                    $top++;
                    if ($top < \count($stack)) {
                        $stack[$top] = $s;
                    } else {
                        $stack[] = $s;
                    }
                }
                continue;
            }
            $last[$i] = \count($order) - 1;
            $top--;
        }
        /** @var list<int> $work */
        $work = [];
        for ($n = \count($order) - 1; $n >= 0; $n--) {
            $h = $order[$n];
            $w = 0;
            for ($e = $head[$h]; $e > 0; $e = $next[$e - 1]) {
                $p = $from[$e - 1];
                if ($pre[$p] < $n || $pre[$p] > $last[$h]) {
                    continue;
                }
                $depth[$h] = 1;
                while ($uf[$p] !== $p) {
                    $uf[$p] = $uf[$uf[$p]];
                    $p = $uf[$p];
                }
                if ($p !== $h) {
                    $uf[$p] = $h;
                    $in[$p] = $h;
                    $work[$w++] = $p;
                }
            }
            while ($w > 0) {
                $x = $work[--$w];
                for ($e = $head[$x]; $e > 0; $e = $next[$e - 1]) {
                    $p = $from[$e - 1];
                    if ($pre[$p] < 0) {
                        continue;
                    }
                    while ($uf[$p] !== $p) {
                        $uf[$p] = $uf[$uf[$p]];
                        $p = $uf[$p];
                    }
                    if ($p !== $h && $pre[$p] > $n && $pre[$p] <= $last[$h]) {
                        $uf[$p] = $h;
                        $in[$p] = $h;
                        $work[$w++] = $p;
                    }
                }
            }
        }
        foreach ($order as $i) {
            if ($in[$i] >= 0) {
                $depth[$i] += $depth[$in[$i]];
            }
        }
        return $depth;
    }
}
