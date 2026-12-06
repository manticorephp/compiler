<?php
// `$conds = null` / `$conds = [...]` passed to a constructor (`new Arm($conds, …)`): the local is a cell local, so the null stays null (it was the empty array: a match default arm lost)
final class Arm { public function __construct(public ?array $conds, public string $body) {} }
final class AArm { public function __construct(public ?array $conds) {} }
function lower(array $arms): array
{
    $out = [];
    foreach ($arms as $arm) {
        $conds = null;
        if ($arm->conds !== null) {
            $conds = [];
            foreach ($arm->conds as $c) { $conds[] = $c . '!'; }
        }
        $out[] = new Arm($conds, 'b');
    }
    return $out;
}
$r = lower([new AArm(['x']), new AArm(null), new AArm([])]);
foreach ($r as $a) { var_dump($a->conds === null, $a->conds); }
