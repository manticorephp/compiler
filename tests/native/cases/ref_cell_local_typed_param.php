<?php
// a cell-element local by reference into a specialization typed for objects (`uksort$mono$p0_vec_obj_Ty`, the property erased later): converted for the call, boxed back after
final class Ty { public function __construct(public string $n) {} }
final class Fd { /** @var array<int, Ty> */ public array $claim = []; }
function order(Fd $f, array $strict): string
{
    $order = $f->claim;
    uksort($order, static fn (int $x, int $y): int => (int)isset($strict[$y]) <=> (int)isset($strict[$x]) ?: $x <=> $y);
    $s = '';
    foreach ($order as $k => $t) { $s .= $k . $t->n . ' '; }
    return $s;
}
$f = new Fd();
$f->claim = [2 => new Ty('b'), 0 => new Ty('a'), 1 => new Ty('c')];
echo order($f, [1 => true]), "\n";
function ml(int $n): array { $o = []; for ($i = 0; $i < $n; $i++) { $o[$i] = $i < 99 ? new Ty("m" . $i) : "s"; } return $o; }
$f->claim = ml(3);
echo order($f, []), "\n";
