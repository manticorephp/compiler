<?php
function shl(int $a, int $b): int { return $a << $b; }
function shr(int $a, int $b): int { return $a >> $b; }
echo shl(1, 3), " ", shr(-64, 2), " ", shl(1, 70), " ", shr(-1, 99), "\n";
try { echo shl(1, -1), "\n"; } catch (ArithmeticError $e) { echo "shl: ", $e->getMessage(), "\n"; }
try { echo shr(8, -2), "\n"; } catch (ArithmeticError $e) { echo "shr: ", $e->getMessage(), "\n"; }
echo shr(5, -1), "\n";
