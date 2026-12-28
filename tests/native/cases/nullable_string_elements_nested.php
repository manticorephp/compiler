<?php
/** @return array<int,?string> */
function a(string $b): array { /** @var array<int,?string> */ $row = []; for ($i = 0; $i < 2; $i++) { if ($b[$i] === '-') { $row[] = null; continue; } $row[] = substr($b, $i, 1); } return $row; }
class R { /** @var array<int,array<int,?string>> */ public array $rows = []; }
$r = new R; $r->rows[] = a('x-');
$v = $r->rows[0][1];
var_dump($v);
var_dump($v === null);
var_dump($r->rows[0]);
