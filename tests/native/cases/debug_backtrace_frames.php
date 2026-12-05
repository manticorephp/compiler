<?php
// debug_backtrace(): php's frames (function, line, class, type) from the calling frame outward, and its limit
function depth(): int { return count(debug_backtrace()); }
class C { function m() { return debug_backtrace(); } static function s() { return (new C)->m(); } }
echo depth(), "\n";
function w() { return depth(); }
echo w(), "\n";
foreach (C::s() as $f) { echo $f['function'], ' ', $f['line'], ' ', $f['class'] ?? '-', ' ', $f['type'] ?? '-', ' ', basename($f['file']), "\n"; }
echo count(debug_backtrace()), "\n";
function lim() { return count(debug_backtrace(0, 1)); }
function lim2() { return lim(); }
echo lim2(), "\n";
