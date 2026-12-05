<?php
// Floats / strings into int sinks (parameter, property, return): php's coercion; NaN, INF, out of range and non-numeric strings raise php's TypeError; a fractional value php only deprecates throws (our rule) with php's deprecation text.
class A { public int $p = 0; }
function f(int $x) { return $x; }
function rf(float $v): int { return $v; }
function rs(string $v): int { return $v; }
function pf(A $a, float $v) { $a->p = $v; return $a->p; }
function ps(A $a, string $v) { $a->p = $v; return $a->p; }
function ff(float $v) { return f($v); }
function fs(string $v) { return f($v); }
function fc($v) { return f($v); }
function pc(A $a, $v) { $a->p = $v; return $a->p; }
function rc($v): int { return $v; }
function msg(Throwable $e): string { return get_class($e) . ': ' . explode(', called in', $e->getMessage())[0]; }
$a = new A;
foreach ([2.5, NAN, INF, -1e20, 3.0, -2.0] as $fv) {
    echo var_export($fv, true), "\n";
    try { echo ' rf ', rf($fv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' pf ', pf($a, $fv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' ff ', ff($fv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
}
foreach (["2.5", "1e20", "3", " 4", "x", "9223372036854775808", "1e3", "-7.0"] as $sv) {
    echo var_export($sv, true), "\n";
    try { echo ' rs ', rs($sv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' ps ', ps($a, $sv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' fs ', fs($sv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
}
foreach ([2.5, "2.5", NAN, "1e20", 4.0, "5", true] as $cv) {
    echo var_export($cv, true), "\n";
    try { echo ' rc ', rc($cv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' pc ', pc($a, $cv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
    try { echo ' fc ', fc($cv), "\n"; } catch (Throwable $e) { echo msg($e), "\n"; }
}
