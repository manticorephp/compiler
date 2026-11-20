<?php
// A static initialised `[]` and filled by element stores takes the element they join to (was an erased element).
function buf(int $op, int $h, mixed $v): mixed {
    static $data = [];
    if ($op === 0) { $data[$h] = []; return null; }
    if ($op === 1) { $data[$h][] = $v; return null; }
    if ($op === 2) { return count($data[$h]); }
    return $data[$h][(int) $v];
}
buf(0, 7, null); buf(1, 7, 'x'); buf(1, 7, 2.5);
var_dump(buf(2, 7, null), buf(3, 7, 1), buf(3, 7, 0));
