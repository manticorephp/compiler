<?php
// #[\Deprecated] notices before calls, #[\NoDiscard] warnings for discarded results.
#[\Deprecated]
function old(): int { return 1; }
class L {
    #[\Deprecated(since: '2.0')]
    public static function make(): static { return new static(); }
    #[\Deprecated('use b()')]
    public function a(): int { return 2; }
    #[\NoDiscard]
    public function keep(): int { return 3; }
}
#[\NoDiscard]
function bulk(): int { return 4; }
echo old(), "\n";
$l = L::make();
echo $l->a(), "\n";
$l->keep();
$x = $l->keep();
bulk();
(void)bulk();
echo $x + bulk(), "\n";
