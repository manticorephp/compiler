<?php
/** @return array<string, bool> */
function defaults(): array { echo "(computed)"; return ['x' => true]; }
/** @param ?array<string, bool> $leaves */
function check(string $k, ?array $leaves = null): string {
    $leaves ??= defaults();
    return isset($leaves[$k]) ? 'y' : 'n';
}
echo check('x'), check('x', []), check('x', ['x' => true]), "\n";
/** @param ?int[] $xs */
function total(?array $xs): int { if ($xs === null) { return -1; } $s = 0; foreach ($xs as $x) { $s += $x; } return $s; }
echo total(null), ' ', total([]), ' ', total([1, 2]), "\n";
