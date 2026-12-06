<?php
// array_pop of a one-element list literal holding an int local reads the element back as null (the write through it appends).
// issue: #818
final class F
{
    /** @var ?list<int> */
    public ?array $skel = null;
    public int $nextBlock = 0;
}
final class K
{
    public static function f(F $f): string
    {
        $s = $f->skel;
        if ($s === null) {
            return '';
        }
        $len = \count($s);
        $nb = $f->nextBlock;
        $first = -1;
        $p = 0;
        while ($p < $len) {
            $id = $s[$p] & 0xFFFFFFFF;
            $first = $first < 0 ? $id : $first;
            $p += 2 + $s[$p + 1];
        }
        /** @var list<int> $live */
        $live = [];
        for ($i = 0; $i < $nb; $i++) {
            $live[] = 0;
        }
        /** @var list<int> $work */
        $work = [$first];
        while ($work !== []) {
            $id = \array_pop($work);
            if ($live[$id] === 1) {
                continue;
            }
            $live[$id] = 1;
            if ($id === 0) {
                $work[] = 1;
            }
        }
        return \implode(',', $live);
    }
}
$f = new F();
$f->skel = [3 << 32, 1, 5, 1, 1, 3, 2, 1, 3];
$f->nextBlock = 3;
echo K::f($f), "\n";
