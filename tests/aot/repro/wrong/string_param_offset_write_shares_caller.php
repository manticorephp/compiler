<?php
// A string offset write on a by-value string parameter mutates the caller's string (the borrowed buffer is written in place).
// issue: #805
function b(string $s) { $s[0] = "x"; return $s; }
$own = str_repeat("ab", 2);
echo b($own), " ", $own, "\n";
