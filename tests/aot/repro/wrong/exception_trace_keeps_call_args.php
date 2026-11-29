<?php
// A caught exception's trace holds the call's arguments: a fresh object argument dies with the exception, not before.
// issue: #841
class D { function __destruct() { echo "d\n"; } }
function td(D $d): int { throw new \RuntimeException("x"); }
try { td(new D); } catch (\RuntimeException $e) {}
echo "caught\n";
$e = null;
echo "end\n";
