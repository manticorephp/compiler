<?php
// a cell receiver's arm whose method takes an enum array (`@param Ev[]`) handed a string: php's TypeError on that arm
enum Ev { case A; case B; }
final class Watch {
    /** @param Ev[] $events */
    public function modify(array $events, mixed $data = null): void { echo count($events), ' ', $events[0]->name, "\n"; }
}
function pick(int $k): DateTimeImmutable|false|Watch {
    return $k === 0 ? DateTimeImmutable::createFromFormat('d/m/Y', '01/11/2028') : ($k === 1 ? new Watch() : false);
}
$w = pick(0)->modify('last day of this month');
echo $w->format('Y-m-d'), "\n";
pick(1)->modify([Ev::B]);
try {
    pick(1)->modify('tomorrow');
} catch (TypeError $e) {
    echo preg_replace('~ called in .*~', '', $e->getMessage()), "\n";
}
