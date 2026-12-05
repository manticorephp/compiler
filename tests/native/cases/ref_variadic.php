<?php
// by-ref variadics (&...$xs), spreads into by-ref parameters, by-ref thunks, by-ref args through cell receivers
function incAll(int &...$xs): void
{
    foreach ($xs as &$x) {
        $x++;
    }
}
$a = 1; $b = 10;
incAll($a, $b);
incAll($a);
echo "pack $a $b\n";

function addTo(&$acc, $d)
{
    $acc += $d;
}
$arr = [5, 3];
addTo(...$arr);
echo "spread ", implode(",", $arr), "\n";

function setBoth(string &$p, string &$q): void
{
    $p .= "!";
    $q = "q";
}
$ss = ["a", "b"];
setBoth(...$ss);
echo "spread2 ", implode(",", $ss), "\n";


class Acc
{
    public function bump(int &$n, int $by = 1): void { $n += $by; }
}
$o = new Acc();
$nums = [1, 2];
$o->bump(...$nums);
echo "method spread ", implode(",", $nums), "\n";

function grab(mixed $obj): void
{
    $k = 4;
    $obj->bump($k, 3);
    echo "cell recv $k\n";
}
grab($o);

// a by-ref function called through a callable: php warns, here it raises
$name = implode("", ["add", "To"]);
try {
    call_user_func($name, 1, 2);
    echo "called\n";
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
function shout(string $s): string { return strtoupper($s); }
$byVal = implode("", ["sh", "out"]);
echo call_user_func($byVal, "ok"), "\n";
usort($nums, fn(int $x, int $y): int => $y <=> $x);
echo implode(",", $nums), "\n";

$base = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $p = $i; $q = $i;
    incAll($p, $q);
    $sp = [$i, 1];
    addTo(...$sp);
}
echo "$p $q ", $sp[0], "\n";
echo memory_get_peak_usage() - $base < 1000000 ? "flat\n" : "grows\n";
