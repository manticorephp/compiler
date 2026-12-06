<?php
// a local stored a typed list before a loop and a cell list in it (`$frontier = $mine; … $frontier = $next;`): the loop-head reads the front end typed from the first store read cells, decoded by the buffer hint
final class Sp {
    /** @var array<int, string[]> part => its own non-internal definitions in defOrder order */
    private array $partMine = [];
    /** @param string[] $defOrder @param array<string, int> $assign @param array<string, bool> $internal @param array<string, array<string, bool>> $defRefs */
    public function close(int $p, array $defOrder, array $assign, array $internal, array $defRefs): string
    {
        if ($p === 0) {
            $this->partMine = [];
            foreach ($defOrder as $s) {
                if (isset($internal[$s])) { continue; }
                $a = $assign[$s] ?? -1;
                if ($a >= 0) { $this->partMine[$a][] = $s; }
            }
        }
        /** @var string[] */
        $mine = $this->partMine[$p] ?? [];
        $refs = [];
        foreach ($mine as $s) { foreach ($defRefs[$s] as $r => $_) { $refs[$r] = true; } }
        $frontier = $mine;
        $o = '';
        for ($d = 0; $d < 2 && $frontier !== []; $d++) {
            $next = [];
            foreach ($frontier as $s) { foreach ($defRefs[$s] as $r => $_) { $o .= $r . ' '; $next[] = $r; } }
            $frontier = $next;
        }
        return $o . count($refs);
    }
}
$defOrder = ['a', 'b', 'c', 'd'];
$assign = ['a' => 0, 'b' => 1, 'c' => 0, 'd' => 1];
$defRefs = ['a' => ['b' => true], 'b' => ['c' => true], 'c' => ['d' => true], 'd' => ['a' => true]];
$sp = new Sp();
echo $sp->close(0, $defOrder, $assign, [], $defRefs), "\n", $sp->close(1, $defOrder, $assign, [], $defRefs), "\n";
