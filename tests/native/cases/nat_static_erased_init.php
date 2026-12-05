<?php
// A static initialised `[]` and filled by element stores takes the element they join to (was an erased element);
// array_pop / array_shift of one of its elements walks the static's current array.
function buf(int $op, int $h, mixed $v): mixed {
    static $data = [];
    if ($op === 0) { $data[$h] = []; return null; }
    if ($op === 1) { $data[$h][] = $v; return null; }
    if ($op === 2) { return count($data[$h]); }
    if ($op === 4) { return array_pop($data[$h]); }
    if ($op === 5) { return array_shift($data[$h]); }
    if ($op === 6) { $n = $h + 1; $data[$n] = $data[$h]; return $n; }
    return $data[$h][(int) $v];
}
buf(0, 7, null); buf(1, 7, 'x'); buf(1, 7, 2.5); buf(1, 7, [3]);
var_dump(buf(2, 7, null), buf(3, 7, 1), buf(3, 7, 0));
$c = buf(6, 7, null);
var_dump(buf(4, 7, null), buf(5, 7, null), buf(2, 7, null), buf(2, $c, null));
