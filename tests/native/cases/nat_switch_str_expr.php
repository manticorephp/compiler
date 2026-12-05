<?php
final class K { public function __construct(public string $kind) {} }
function a(K $k): string { switch ($k->kind) { case 'x': return "X"; case 'y': case 'z': return "YZ"; default: return "?"; } }
function b(string $c): int { switch (strtolower($c)) { case 'int': return 1; case 'string': return 2; } return 0; }
function c(array $m): string { $r = ''; foreach ($m as $v) { switch ($v['k']) { case 'a': $r .= 'A'; break; default: $r .= '-'; } } return $r; }
echo a(new K('x')), a(new K('z')), a(new K('q')), b('INT'), b('String'), b('x'), c([['k' => 'a'], ['k' => 'b']]), "\n";
for ($i = 0; $i < 3; $i++) { echo b(str_repeat('INT', 1)); }
echo "\n";
