<?php
function k(string $s): string { echo "key $s\n"; return $s; }
function cast(array $a, string $prefix, array $params, array $uses): array
{
    foreach ($params as $k => $v) {
        $a[$prefix . 'parameters'][$k] = $v;
    }
    foreach ($uses as $k => $v) {
        if ($k === 'cut') {
            $a[$prefix . 'use']['$' . $k] = strtoupper($v);
        } else {
            $a[$prefix . 'use']['$' . $k] = &$v;
        }
        unset($v);
    }
    $a[k('o')][k('i')] = 4;
    return $a;
}
echo json_encode(cast(['x' => 1], "\0~\0", ['p' => 1, 'q' => 'two'], ['cut' => 'c', 'ref' => 'r'])), "\n";
