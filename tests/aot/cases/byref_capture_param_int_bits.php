<?php
// A by-value int parameter captured by reference: its box holds a raw word, whatever the int's bits look like.
function inc(int $v): int { $c = function () use (&$v): void { $v++; }; $c(); return $v; }
foreach ([0xFFF1, 0xFFF9, 0xFFFA, 0xFFFB, 0xFFFC, 0xFFFD, 0xFFFE, 0xFFFF] as $t) {
    echo inc(($t << 48) | 0x1000), "\n";
}
function app(string $v): string { $c = function () use (&$v): void { $v .= "!"; }; $c(); return $v; }
for ($i = 0; $i < 3; $i++) { echo app("s" . $i), "\n"; }
