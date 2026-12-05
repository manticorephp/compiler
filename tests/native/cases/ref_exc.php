<?php
function boom(int &$x): void { $x = 5; throw new Exception("b"); }
function sboom(string &$s): void { $s = "set" . "!"; throw new Exception("s"); }
function &cell(): string { static $c = "c"; return $c; }
function &mk(int $i): string { $x = str_repeat("s", 40) . $i; return $x; }
function boxed(int $i): int {
    $r = &mk($i);
    $r .= "!";
    $c = &cell();
    $c = "v" . $i;
    if ($i % 2 === 0) { throw new Exception("e"); }
    return strlen($r);
}
$x = 1;
try { boom($x); } catch (Exception $e) { echo $x, " ", $e->getMessage(), "\n"; }
$s = "old";
try { sboom($s); } catch (Exception $e) { echo $s, "\n"; }
$n = 0;
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    try { $n += boxed($i); } catch (Exception $e) { $n += 2; }
}
echo $n, " ", cell(), "\n";
echo memory_get_peak_usage() - $m0 < 3000000 ? "flat" : "leak", "\n";
