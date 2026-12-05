<?php
// a typed list read out of a cell row (`$r[2]` a `?string[]` the row holds as a cell-hinted array) walks as strings
final class C {
    /** @var array<string, bool> */
    public array $used = ['A' => true, 'C' => true, 'D' => true];
    /** @return ?string[] */
    private function targets(int $t): ?array {
        if ($t === 0) { return null; }
        $cs = \array_merge(['A', 'B'], ['C', 'D']);
        return \array_values(\array_filter($cs, fn(string $c): bool => isset($this->used[$c])));
    }
    /** @return array<int, array{int, int, ?string[]}> */
    private function rows(): array {
        /** @var array<int, array{int, int, ?string[]}> $rows */
        $rows = [];
        foreach ([1, 0, 2] as $off) {
            $tg = $this->targets($off);
            if ($tg === null) { $rows[] = [$off, 5, null]; } elseif ($tg !== []) { $rows[] = [$off, 7, $tg]; }
        }
        return $rows;
    }
    public function run(): void {
        $ix = ['A' => 1, 'C' => 2, 'D' => 3];
        foreach ($this->rows() as $r) {
            if ($r[2] === null) { echo "any\n"; continue; }
            foreach ($r[2] as $tc) { if (isset($ix[$tc])) { echo $tc, $ix[$tc], "\n"; } }
        }
    }
}
(new C)->run();
