<?php
// After ksort, an int key >= 2^48 read in foreach and passed to pack('P') prints as garbage through (string).
// issue: #820
/** @param int[] $ids */
function keys(array $ids): string
{
    /** @var array<int, string> $rows */
    $rows = [];
    foreach ($ids as $id) {
        $rows[$id] = 'v';
    }
    \ksort($rows);
    $bytes = '';
    $key = '';
    foreach ($rows as $id => $_) {
        $bytes .= \pack('P', $id);
        $key .= (string)$id . ',';
    }
    return $key . (string)\strlen($bytes);
}
echo keys([285000000000000, 5, 281474976710656]), "\n";
