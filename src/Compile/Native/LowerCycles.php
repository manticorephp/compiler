<?php

namespace Compile\Native;

use Compile\Mir\Type;

/**
 * The cycle collector's per-program data (docs/design/native/cycles.md): which classes and closure literals can lie
 * on a cycle, and the edge table each one's descriptor points at ({@see ClassTable::ccAt}). Trait of {@see Lower}.
 */
trait LowerCycles
{
    /** @var ?array<string, bool> cycle-capable nodes: class names and `#<closure id>` */
    private ?array $ccCyc = null;

    /**
     * Edge rows of a class's slots, as its drop releases them: `[offset, code, targets]`, targets null = any object,
     * else the classes a value there can be.
     * @return array<int, array{int, int, ?string[]}>
     */
    private function ccClassRows(string $c): array
    {
        $cd = $this->ct->classes[$c];
        /** @var array<int, array{int, int, ?string[]}> $rows */
        $rows = [];
        foreach ($cd->propertyNames as $prop) {
            if ($prop === '__mcbuf') {
                // a native element buffer (NbufRuntime) owned by the object: its cells when its kind is CELL; a Map / Set
                // table (HmapRuntime): each live entry's key and value
                if ($this->ct->isA($c, 'SplFixedArray') || $this->ct->isA($c, 'Manticore\\Ds\\Vec')) {
                    $rows[] = [$cd->propertyOffset($prop), CycleRuntime::E_NBUF, null];
                } elseif ($this->ct->isA($c, 'Manticore\\Ds\\Map') || $this->ct->isA($c, 'Manticore\\Ds\\Set')) {
                    $rows[] = [$cd->propertyOffset($prop), CycleRuntime::E_HMAP, null];
                }
                continue;
            }
            $bound = $this->isBindable($c, $prop);
            $fl = $this->slotFlavor($c, $prop);
            $off = $cd->propertyOffset($prop);
            $n = \count($rows);
            if ($fl === 'obj') {
                $t = $this->ccTargets($bound ? $this->rawType($c, $prop) : $this->slotType($c, $prop));
                if ($t !== []) {
                    $rows[] = [$off, CycleRuntime::E_OBJ, $t];
                }
            } elseif ($fl === 'cell') {
                $rows[] = [$off, CycleRuntime::E_CELL, null];
            } elseif ((\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) && !\str_contains($fl, 'buf')) {
                // the drop walks the elements by the buffer's run-time hint, not the static element type: any object
                $rows[] = [$off, CycleRuntime::E_ARR, null];
            } elseif ($bound && \str_contains($fl, 'buf')) {
                // a buffer of scalars has no edge, but a write through a reference may leave cells in the box
                $rows[] = [$off, CycleRuntime::E_NONE, null];
            }
            // a scalar or string slot needs no row: its box cannot reach an object
            if ($bound && \count($rows) > $n) {
                $bit = $cd->initMapBit($prop);
                $at = 8 * $cd->boundMapAt($bit) + $bit % \Compile\MemoryAbi::INIT_MAP_WORD_BITS;
                $rows[$n][1] = $rows[$n][1] | CycleRuntime::BOUND_FLAG | ($at << 16);
            }
        }
        if ($cd->hasBag) {
            $rows[] = [$cd->bagOffset(), CycleRuntime::E_ARR, null];
        }
        return $rows;
    }

    /**
     * Edge rows of closure literal `$id`'s captures (by value: the word; by reference: the box).
     * @return array<int, array{int, int, ?string[]}>
     */
    private function ccClosureRows(int $id): array
    {
        /** @var array<int, array{int, int, ?string[]}> $rows */
        $rows = [];
        foreach (self::$cloCaps[$id] as $i => $t) {
            $off = \Compile\MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i;
            $k = self::kind($t);
            if ($this->cloRef($id, $i)) {
                $rel = $this->boxRelFor($t, $k);
                $code = [RefRuntime::REL . '_o' => CycleRuntime::E_BOX_O, RefRuntime::REL . '_c' => CycleRuntime::E_BOX_C,
                    RefRuntime::REL . '_a' => CycleRuntime::E_BOX_A][$rel ?? ''] ?? 0;
                if ($code !== 0) {
                    $rows[] = [$off, $code, null];
                }
            } elseif ($k === 'o' && self::enumOf($t) === null) {
                $tg = $this->ccTargets($t);
                if ($tg !== []) {
                    $rows[] = [$off, CycleRuntime::E_OBJ, $tg];
                }
            } elseif ($k === 'c') {
                $rows[] = [$off, CycleRuntime::E_CELL, null];
            } elseif ($k === 'a') {
                $rows[] = [$off, CycleRuntime::E_ARR, null];
            }
            if (\getenv('NBE_CC_TRACE') === '1') {
                \fwrite(\STDERR, 'cc: #' . (string)$id . ' capture ' . (string)$i . ' ' . $t->toString() . ' kind ' . $k
                    . ($this->cloRef($id, $i) ? ' by-ref' : '') . "\n");
            }
        }
        return $rows;
    }

    /**
     * The instantiated classes an object of type `$t` can be (null: any object).
     * @return ?string[]
     */
    private function ccTargets(Type $t): ?array
    {
        $cs = NativeLib::$building ? null : $this->ct->concreteOf($t);
        if ($cs === null) {
            return null;
        }
        return \array_values(\array_filter($cs, fn(string $c): bool => isset($this->usedClasses[$c])));
    }

    /**
     * Which classes and closure literals can lie on a heap cycle the collector follows: Tarjan over the graph of
     * their edge rows (a typed edge reaches its classes, an untyped one reaches every node through ANY).
     * @return array<string, bool>
     */
    private function ccCyclic(): array
    {
        if ($this->ccCyc !== null) {
            return $this->ccCyc;
        }
        /** @var string[] $names node 1.. → class name or `#id` */
        $names = [''];
        /** @var array<string, int> $ix */
        $ix = [];
        foreach ($this->usedClasses as $c => $_) {
            $ix[$c] = \count($names);
            $names[] = $c;
        }
        foreach ($this->usedClosures as $id => $_) {
            $ix['#' . (string)$id] = \count($names);
            $names[] = '#' . (string)$id;
        }
        $n = \count($names);
        /** @var array<int, int[]> $adj */
        $adj = [\range(1, $n - 1)];
        /** @var array<int, bool> $self */
        $self = [];
        for ($v = 1; $v < $n; $v++) {
            $adj[$v] = [];
            $rows = \str_starts_with($names[$v], '#') ? $this->ccClosureRows((int)\substr($names[$v], 1)) : $this->ccClassRows($names[$v]);
            foreach ($rows as $r) {
                if ($r[2] === null) {
                    $adj[$v][] = 0;
                    continue;
                }
                foreach ($r[2] as $tc) {
                    if (isset($ix[$tc])) {
                        $adj[$v][] = $ix[$tc];
                        if ($ix[$tc] === $v) {
                            $self[$v] = true;
                        }
                    }
                }
            }
        }
        /** @var int[] $index */
        $index = \array_fill(0, $n, -1);
        /** @var int[] $low */
        $low = \array_fill(0, $n, 0);
        /** @var bool[] $on */
        $on = \array_fill(0, $n, false);
        /** @var int[] $comp */
        $comp = \array_fill(0, $n, -1);
        /** @var int[] $size */
        $size = [];
        /** @var int[] $stack */
        $stack = [];
        $next = 0;
        for ($root = 0; $root < $n; $root++) {
            if ($index[$root] !== -1) {
                continue;
            }
            /** @var int[] $work */
            $work = [$root];
            /** @var int[] $pos */
            $pos = [0];
            $index[$root] = $next;
            $low[$root] = $next;
            $next++;
            $stack[] = $root;
            $on[$root] = true;
            while ($work !== []) {
                $top = \count($work) - 1;
                $v = $work[$top];
                $i = $pos[$top];
                if ($i < \count($adj[$v])) {
                    $pos[$top] = $i + 1;
                    $w = $adj[$v][$i];
                    if ($index[$w] === -1) {
                        $index[$w] = $next;
                        $low[$w] = $next;
                        $next++;
                        $stack[] = $w;
                        $on[$w] = true;
                        $work[] = $w;
                        $pos[] = 0;
                    } elseif ($on[$w] && $index[$w] < $low[$v]) {
                        $low[$v] = $index[$w];
                    }
                    continue;
                }
                \array_pop($work);
                \array_pop($pos);
                if ($work !== []) {
                    $u = $work[\count($work) - 1];
                    if ($low[$v] < $low[$u]) {
                        $low[$u] = $low[$v];
                    }
                }
                if ($low[$v] === $index[$v]) {
                    $k = \count($size);
                    $m = 0;
                    do {
                        $w = \array_pop($stack);
                        $on[$w] = false;
                        $comp[$w] = $k;
                        $m++;
                    } while ($w !== $v);
                    $size[] = $m;
                }
            }
        }
        /** @var array<string, bool> $out */
        $out = [];
        for ($v = 1; $v < $n; $v++) {
            if ($size[$comp[$v]] > 1 || isset($self[$v])) {
                $out[$names[$v]] = true;
            }
        }
        if (\getenv('NBE_CC_TRACE') === '1') {
            // debug: every node, the nodes its edge rows reach (0 = any object), and the verdict
            for ($v = 1; $v < $n; $v++) {
                $to = [];
                foreach ($adj[$v] as $w) {
                    $to[] = $w === 0 ? '*' : $names[$w];
                }
                \fwrite(\STDERR, 'cc: ' . $names[$v] . ' -> [' . \implode(',', $to) . ']' . (isset($out[$names[$v]]) ? ' cyclic' : '') . "\n");
            }
        }
        return $this->ccCyc = $out;
    }

    /**
     * The edge table of node `$key` (a class name or `#id`) as a data symbol, '' for none: `[n, has_dtor, (offset,
     * code)…]` — rows only for a cycle-capable node, the table at all only when it has rows or a destructor.
     * @param array<int, array{int, int, ?string[]}> $rows
     */
    private function ccTable(string $key, string $sym, array $rows, bool $dtor): string
    {
        if (!NativeLib::$building && !isset($this->ccCyclic()[$key])) {
            $rows = [];
        }
        if ($rows === [] && !$dtor) {
            return '';
        }
        $bytes = \pack('P', \count($rows)) . \pack('P', $dtor ? 1 : 0);
        foreach ($rows as $r) {
            $bytes .= \pack('P', $r[0]) . \pack('P', $r[1]);
        }
        $this->data[$sym] = $bytes;
        return $sym;
    }
}
