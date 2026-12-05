<?php
final class Names {
    /**
     * @param array<int, array{0: int, 1: int}> $segs
     * @param array<string, int> $seen
     * @param array<int, array{0: string, 1: int}> $out
     */
    private static function tag(string $t, array $segs, array &$seen, array &$out): void { $seen[$t] = 1; $out[] = [$t, \count($segs)]; }
    /** @return string[] */
    public static function scan(string $s): array {
        $seen = []; $out = []; $segs = [[1, 2]];
        foreach (\explode(',', $s) as $t) { self::tag($t, $segs, $seen, $out); }
        $r = [];
        foreach ($out as $o) { $r[] = $o[0] . $o[1]; }
        return $r;
    }
    public function run(string $m): string { return $this->$m(); }
    public function hi(): string { return 'hi'; }
}
$kind = 'tag';
echo $kind, ' ', \implode('|', Names::scan('a,b')), ' ', (new Names())->run('hi'), "\n";
$f = 'strtoupper';
echo $f('x'), "\n";
