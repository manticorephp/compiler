<?php
// A stdlib function's Monomorphize clone keeps the call site's array type (the call-site element scan does not re-refine
// it from a narrower round), and a raw-element array stored into a `vec[cell]` local is boxed before a nested write.
$s = [['s' => 0, 'e' => 'q']]; $t = array_map(fn($i) => $i, $s); $s[0]['e'] = 'r'; var_dump($t[0]['e']);
$s = [['e' => 'q']]; $t = array_map(fn($i) => $i, $s); $s[0]['e'] = 'r'; var_dump($t[0]['e']);
$s = [['s' => 0, 'e' => 'q']]; $t = []; foreach ($s as $r) { $t[] = $r; }
$s = [['s' => 0, 'e' => 'q']]; $t = array_filter($s); $t[0]['e'] = 'r'; var_dump($s[0]['e'], $t[0]['e']);
