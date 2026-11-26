<?php
// implode of int / float arrays natively (ArrayRuntime::IMPLODE_N): digits in place, floats by ftoa_buf, hashed buffers
/** @return int[] */
function ints(): array { return [1, -2, 0, PHP_INT_MAX, PHP_INT_MIN, 1234567]; }
/** @return float[] */
function fls(): array { return [0.5, -1.25, 1e100, 1e14, 99999999999999.0, 0.1 + 0.2, -0.0, 1/3, 1e-5, 2000.5, INF, -INF]; }
$i = ints(); $f = fls();
echo implode(",", $i), "\n", implode(", ", $f), "\n", implode("", $i), "\n";
/** @var int[] $e */
$e = [];
echo "[", implode(",", $e), "]\n";
/** @var array<string, int> $h */
$h = ['a' => 5, 'b' => -6]; unset($h['a']); $h['c'] = 7;
echo implode("|", $h), "\n";
/** @var array<int, float> $hf */
$hf = [3 => 1.5, 1 => 2.5];
echo implode("|", $hf), " ", join("-", [7]), "\n";
$big = range(1, 3000); echo strlen(implode(",", $big)), " ", md5(implode(",", $big)), "\n";
$bf = array_map(fn($x) => $x / 7, range(1, 3000)); echo md5(implode(";", $bf)), "\n";
