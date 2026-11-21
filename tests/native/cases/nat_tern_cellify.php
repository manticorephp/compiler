<?php
/** @param int[] $ints @param array<int, mixed> $mixed @return array<int, mixed> */
function pick(bool $c, array $ints, array $mixed): array { return $c ? $ints : $mixed; }
$r = pick(true, [1, 2, 3], ["a", 1.5]);
var_dump($r);
$r2 = pick(false, [1], ["x", null]);
var_dump($r2);
/** @param string[] $s */
function pk2(bool $c, array $s): array { $x = $c ? $s : [1, "a", null]; return $x; }
var_dump(pk2(true, ["q"]), pk2(false, []));
