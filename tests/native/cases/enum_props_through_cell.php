<?php
// `name` / `value` of an enum case held in a cell (an enum without methods is no class of the table)
enum Suit: string { case Hearts = 'H'; case Spades = 'S'; }
enum Level: int { case Low = 1; case High = 10; }
enum Plain { case A; case B; }
function pick(int $i): mixed { return [Suit::Hearts, Level::High, Plain::B, Suit::Spades][$i]; }
for ($i = 0; $i < 4; $i++) { $x = pick($i); echo $x->name, ' '; var_dump($x instanceof BackedEnum ? $x->value : null); }
class P { public $name = 'pp'; }
function g(): mixed { return new P(); }
echo g()->name, "\n";
