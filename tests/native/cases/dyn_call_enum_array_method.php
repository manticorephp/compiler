<?php
// A dynamic call reaches a method returning an enum array; an enum array boxes into a cell
enum Suit: string { case Hearts = 'H'; case Spades = 'S'; case Clubs = 'C'; }
final class Deck
{
    /** @return Suit[] */
    public function suits(): array { return [Suit::Spades, Suit::Hearts]; }
    /** @return array<string, Suit> */
    public static function byName(): array { return ['c' => Suit::Clubs, 'h' => Suit::Hearts]; }
}
$d = new Deck();
$m = 'suits';
foreach ($d->$m() as $s) { echo $s->name, ' ', $s->value, "\n"; }
$r = call_user_func([$d, 'suits']);
var_dump($r[1] === Suit::Hearts, count($r));
foreach (call_user_func('Deck::byName') as $k => $s) { echo $k, '=', $s->name, "\n"; }
var_dump(Suit::cases());
