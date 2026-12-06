<?php
// A cell argument into an array parameter: the payload held until after the call (it was dropped before), and into
// a parameter the front end narrowed to a typed-element array (int[], string[]: ArrayRuntime::TYPED), via a thunk.
final class P
{
    public function __construct(public string $n) {}
}
/** @param int[] $xs */
function isum(array $xs): int { $s = 0; foreach ($xs as $x) { $s += $x; } return $s; }
/** @param string[] $xs */
function cat(array $xs): string { return implode("+", $xs); }
/** @param float[] $xs */
function fsum(array $xs): float { $s = 0.0; foreach ($xs as $x) { $s += $x; } return $s; }
/** @param P[] $ps */
function names(array $ps): string { $o = ""; foreach ($ps as $p) { $o .= $p->n; } return $o; }
function mixedOf(int $i): mixed
{
    if ($i === 0) {
        return [1, 2, 3];
    }
    if ($i === 1) {
        return ["a", "b"];
    }
    if ($i === 2) {
        return [1.5, 2.5];
    }
    return [new P("x"), new P("y")];
}
echo isum(mixedOf(0)), " ", cat(mixedOf(1)), " ", fsum(mixedOf(2)), " ", names(mixedOf(3)), "\n";
echo cat(mixedOf(0)), "\n";
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += isum(mixedOf(0)) + strlen(cat(mixedOf(1))) + strlen(names(mixedOf(3)));
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += isum(mixedOf(0)) + strlen(cat(mixedOf(1))) + strlen(names(mixedOf(3)));
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
function tot(array $xs): int { $s = 0; foreach ($xs as $x) { $s += $x; } return $s; }
function joinS(array $xs): string { return implode("+", $xs); }
function m2(int $i): mixed { if ($i === 0) { return [1, 2, 3]; } return ["4", 5]; }
echo tot([1, 2]), " ", joinS(["a", "b"]), "\n";
$f = [$GLOBALS['argv'][9] ?? 'tot'][0];
$g = [$GLOBALS['argv'][9] ?? 'joinS'][0];
echo $f(m2(0)), " ", $f(m2(1)), " ", $g(m2(1)), "\n";
