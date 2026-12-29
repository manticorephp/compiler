<?php
// isset / empty / ?? of a hooked property on a mixed receiver, when an unhooked class keeps the same name at the same
// offset with the same slot class: the two never share an arm (the hook answers, not its backing slot).
class Plain { public string $message = 'plain'; }
class Bare { public string $message; }
final class Hooked
{
    public string $message { get => $this->m[$this->i]; set(mixed $v) { throw new Error('read only'); } }
    /** @var array<int, string> */
    private array $m = ['first', 'second'];
    public int $i = 0;
}
/** @return mixed */
function pick(int $k) { return match ($k) { 0 => new Plain(), 1 => new Bare(), 2 => new Hooked(), default => false }; }
for ($k = 0; $k < 4; $k++) {
    $w = pick($k);
    var_dump(isset($w->message), empty($w->message), $w->message ?? 'none');
}
