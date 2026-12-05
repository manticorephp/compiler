<?php
/** @return array<string, bool> */
function typed(string $k): array { return [$k => true]; }
function loose(string $k) { return [$k => true, 'z' => true]; }
/** @return array<string, bool> */
function collect(int $n): array {
    $names = [];
    for ($i = 0; $i < $n; $i++) { $names = $names + typed('t' . $i); $names = $names + loose('l' . $i); }
    return $names;
}
echo \implode(',', \array_keys(collect(3))), "\n";
/** @param array<int, mixed> $c */
function cells(array $c): array { return $c + [5 => 'x']; }
echo \json_encode(cells([1, 'a'] + [0 => 9, 2 => true])), "\n";
