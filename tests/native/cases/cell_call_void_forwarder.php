<?php
final class Box
{
    public function count(): int { return 3; }
    public function getMessage(): string { return 'box'; }
}
final class Fwd
{
    /** @param mixed[] $args */
    public function __call(string $name, array $args): void { echo "call $name\n"; }
}
final class Mix
{
    /** @param mixed[] $args */
    public function __call(string $name, array $args): mixed { echo "mix $name\n"; return 'm'; }
}
function msg(mixed $o): string { return 'got ' . $o->getMessage(); }
function cnt(mixed $o): int { return $o->count() + 1; }
echo msg(new Box()), "\n";
echo msg(new Mix()), "\n";
var_dump(cnt(new Box()));
echo msg(new Fwd()), "\n";
var_dump(cnt(new Fwd()));
