<?php
// @native
// `==` / `<=>` of objects whose property a reference is taken to: the value in the reference counts
class W { public float $f = 1.5; public int $n = 2; public ?string $s = null; public array $xs = [1]; public mixed $m = 'm'; }
$a = new W; $b = new W; $f = &$b->f; $s = &$b->s; $xs = &$b->xs; $m = &$b->m;
echo json_encode([$a == $b, $b == $a, $a <=> $b]); $f = 2.5; echo json_encode([$a == $b, $a <=> $b, $b <=> $a]); $f = 1.5;
$s = 'x'; echo json_encode([$a == $b, $a <=> $b]); $a->s = 'x'; echo json_encode($a == $b); $xs[] = 2; echo json_encode($a == $b);
$c = clone $b; echo json_encode([$c == $b, $c <=> $b]); unset($xs, $m); $a->xs = [1, 2]; $a->m = 5; echo json_encode([$a == $b, $a > $b]), "\n";
