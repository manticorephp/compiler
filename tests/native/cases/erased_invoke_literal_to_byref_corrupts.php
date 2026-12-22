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
    $r = $f($v);
    echo "$k ret ", $r, " ", $v, "\n";
}
run('ref', function (&$x) { $x = 5; return 'closure'; });
run('val', function ($x) { return 'byval'; });
$known = function (&$x) { $x = 5; return 'known'; };
try { echo $known(2), "\n"; } catch (Error $e) { echo msg($e), "\n"; }
for ($i = 0; $i < 20000; $i++) { try { $known(mk() . $i); } catch (Error $e) {} }
echo "done\n";
