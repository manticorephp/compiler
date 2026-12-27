<?php
class A { public array $l = ['a', 'b', 'c']; public static array $s = [1, 2]; public int $i = 3;
  function own(string $n): void { foreach ($this->$n as $k => &$v) { if ($k === 1) { continue; } $v .= '+'; } $v = 'left'; }
  function nest(string $n, string $m): int { $c = 0; foreach ($this->$n as &$a) { foreach ($this->$m as &$b) { $c++; if ($c === 2) { continue 2; } if ($c === 6) { break 2; } $b .= $c; } $a .= 'o'; } unset($a, $b); return $c; } }
$a = new A; $a->own('l'); var_dump($a->l); echo $a->nest('l', 'l'), json_encode($a), "\n";
function st(string $n): void { foreach (A::${$n} as &$v) { $v *= 2; } } st('s'); echo json_encode(A::$s), "\n";
function app(A $o, string $n): void { $c = 0; foreach ($o->$n as $k => &$v) { if ($c++ < 2) { $o->$n[] = "n$c"; } $v .= '.'; } } app($a, 'l'); echo json_encode($a), "\n";
function other(A $o, string $n): void { foreach ($o->$n as &$v) { $o = new A; $v .= '#'; } echo json_encode($o), "\n"; } other($a, 'l'); echo json_encode($a), "\n";
$s = new stdClass; $s->dyn = ['x' => ['y' => 1]]; $k = 'dyn'; foreach ($s->$k as &$row) { $row['y']++; $row['z'] = 0; } unset($row); echo json_encode($s), "\n";
foreach ($s->$k['x'] as $kk => &$cell) { $cell = "$kk!"; } unset($cell); echo json_encode($s), "\n";
$dyn = 'nope'; foreach ((array)($s->$dyn ?? []) as &$z) { echo 'never'; } echo "end\n";
