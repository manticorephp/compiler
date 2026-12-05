<?php
// Element writes through an object read from an erased `T|null` list (a cell receiver), that object stored into a
// typed list, a scalar read off a call's array result, is_a narrowing its subject.
final class T
{
    public int $slot = -1;
    /** @var array<int, int> */
    public array $sel = [];
    public function __construct(public string $name) {}
}
/**
 * @param array<int, T|null> $q
 * @return array<int, T|null>
 */
function compact_list(array $q): array
{
    /** @var array<int, T|null> $live */
    $live = [];
    foreach ($q as $s) {
        if ($s === null) { continue; }
        if ($s->slot >= 0) { $s->slot = count($live); } else { $s->sel[7] = count($live); }
        $live[] = $s;
    }
    return $live;
}
$a = new T('a');
$a->slot = 5;
$b = new T('b');
$out = compact_list([null, $a, null, $b]);
echo count($out), ' ', $a->slot, ' ', $b->sel[7], ' ', $out[1]->name, "\n";
/** @return array<string, int> */
function stats(): array { return ['fires' => 3, 'parked' => 1]; }
echo stats()['fires'] + stats()['parked'], "\n";
class PE extends RuntimeException { public string $sqlstate = '08001'; }
function lost(Throwable $e): bool { return is_a($e, 'PE') && strncmp($e->sqlstate, '08', 2) === 0; }
var_dump(lost(new PE('x')), lost(new LogicException('y')));
