<?php
// Where php warns on a read through a cell base, Manticore throws: a missing key, an offset on a scalar or null.
function show(mixed $v): string {
    if ($v === null) return "null";
    if (is_string($v)) return "'" . $v . "'";
    if (is_int($v)) return "int(" . $v . ")";
    return "other";
}
function rc(mixed $m, mixed $k): mixed { return $m[$k]; }
function tryRead(mixed $m, mixed $k): string {
    try { return show(rc($m, $k)); } catch (Throwable $e) { return get_class($e) . ": " . $e->getMessage(); }
}
$ints = [10, 20, 30]; $strs = ["a" => "x"];
echo tryRead($ints, 1), "\n", tryRead($ints, 9), "\n", tryRead($strs, "zz"), "\n", tryRead($strs, "a"), "\n";
echo tryRead(5, 0), "\n", tryRead(null, 1), "\n", tryRead(true, 0), "\n";
echo tryRead("hello", 1), "\n", tryRead("hello", -1), "\n";
