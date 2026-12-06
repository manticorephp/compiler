<?php
// Enum cases are distinct objects: spl_object_id tells them apart, serialize back-references only a repeat.
enum Suit { case Hearts; case Spades; }
enum Code: string { case A = 'a'; case Bee = 'bee'; }
function id(mixed $v): int { return spl_object_id($v); }
var_dump(id(Suit::Hearts) === id(Suit::Spades), id(Suit::Hearts) === id(Suit::Hearts));
echo serialize([Suit::Hearts, Suit::Spades, Suit::Hearts]), "\n";
echo serialize(['s' => Code::A, 't' => Code::A, 'u' => Code::Bee]), "\n";
