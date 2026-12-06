<?php
// Superset rule: where php warns and carries on, Manticore throws (issues #725, #726). php prints the warning
// and a value; this expected output is the decided TypeError, written by hand.
function add(mixed $s): mixed { return $s + 1; }
try { echo add("5 apples"), "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo add("apples"), "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
echo add("5"), "\n";
echo add(" 5"), "\n";
function show(mixed $v): void {
    try { echo $v, "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}
show([1, 2]);
show("ok");
try { $s = "x" . [1]; echo $s, "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
function cat(mixed $v): string { return "<" . $v . ">"; }
try { echo cat([3]), "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
function times(mixed $v): mixed { return $v * 2; }
try { echo times("3 eggs"), "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
