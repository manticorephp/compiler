<?php
// max()/min() of a spread pack, in a method reached only through `new $c` (the stdlib demand must carry the spread helper)
class Widths
{
    /** @param string[] $v */
    public function widest(array $v): int { return max(...array_map(strlen(...), $v)); }
    /** @param int[] $v */
    public function least(array $v): int { return min(...$v); }
}
$c = $argv[1] ?? 'Widths';
$o = new $c;
echo $o->widest(['ab', 'cde', 'f']), "\n";
echo $o->least([4, 2, 9]), "\n";
