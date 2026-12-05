<?php
function isDigit($c): bool { $b = \is_int($c) ? $c : \ord($c); return $b >= 0x30 && $b <= 0x39; }
function up($s): string { return strtoupper($s) . strlen($s); }
echo isDigit('5') ? 'y' : 'n', isDigit(65) ? 'y' : 'n', isDigit('a') ? 'y' : 'n', up('ab'), up(12), "\n";
