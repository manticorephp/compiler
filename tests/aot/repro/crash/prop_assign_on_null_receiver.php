<?php
// Assigning a property on a null receiver crashes (SIGSEGV / trap) instead of throwing php's Error.
// issue: #845
final class P { public string $l = ''; }
function f(bool $b): ?P { return $b ? new P() : null; }
$o = f(false);
try {
    $o->l = 'z';
} catch (\Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$bad = null;
try {
    $bad->l = 'z';
} catch (\Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
echo "done\n";
