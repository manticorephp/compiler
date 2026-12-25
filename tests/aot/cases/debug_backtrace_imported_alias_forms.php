<?php
// The alias of debug_backtrace imported fully qualified, as the second name of one `use function`: the only trace query.
namespace App;
use function strlen, \debug_backtrace as bt;
function f(): string { $o = []; foreach (bt() as $x) { $o[] = $x['line']; } return implode(' ', $o); }
function g(): string { return f(); }
echo g(), ' ', strlen('abc'), "\n";
