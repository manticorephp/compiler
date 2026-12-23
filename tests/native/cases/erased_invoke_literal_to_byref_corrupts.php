<?php
// A literal passed to a by-reference parameter through an erased callable corrupts the closure's return value instead of throwing "could not be passed by reference"
function mk(): string { return 'A'; }
function msg(Error $e): string { return preg_replace('/\{closure[^}]*\}/', '{closure}', $e->getMessage()); }
function run(string $k, mixed $f): void
{
    $v = 'v';
    // a call result is passed as a copy (php: a Notice)
    try { $r = @$f(mk()); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f(1); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f($v . 'x'); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f(['a']); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f(new stdClass()); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    $n = 1;
    $u = null;
    $o = new stdClass();
    try { $r = $f($n++); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f(--$n); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f($n ? $v : 'b'); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f($u ?? $v); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f($u ??= $v); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    try { $r = $f(clone $o); echo "$k ret ", $r, "\n"; } catch (Error $e) { echo "$k ", msg($e), "\n"; }
    $r = $f($v);
    echo "$k ret ", $r, " ", $v, "\n";
}
run('ref', function (&$x) { $x = 5; return 'closure'; });
run('val', function ($x) { return 'byval'; });
$known = function (&$x) { $x = 5; return 'known'; };
try { echo $known(2), "\n"; } catch (Error $e) { echo msg($e), "\n"; }
for ($i = 0; $i < 20000; $i++) { try { $known(mk() . $i); } catch (Error $e) {} }
// the temporaries of a refused call are given back
function refused(mixed $f, Closure $k, int $i): void
{
    try { $f(mk() . $i, 1); } catch (Error $e) {}
    try { $f(['a' . $i], 1); } catch (Error $e) {}
    try { $k(mk() . $i . 'z'); } catch (Error $e) {}
    try { $k(['z' . $i]); } catch (Error $e) {}
}
$two = function ($a, &$b) {};
for ($i = 0; $i < 1000; $i++) { refused($two, $known, $i); }
$before = memory_get_usage();
for ($i = 0; $i < 100000; $i++) { refused($two, $known, $i); }
echo memory_get_usage() - $before < 4000000 ? "flat\n" : "grows " . (memory_get_usage() - $before) . "\n";
echo "done\n";
// a source ternary is a value
function cond(mixed $f, bool $c): void
{
    try { $f($c && !$c); echo "no error\n"; } catch (Error $e) { echo msg($e), "\n"; }
}
cond(function (&$v) {}, true);
