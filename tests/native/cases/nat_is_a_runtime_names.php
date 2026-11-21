<?php
// @nbe-openssl
// is_a of a class-name string against a literal target (no `new` of it anywhere), and an enum against a run-time interface name.
class Aaa {}
class Mmm extends Aaa {}
foreach (['Aaa', 'Mmm'] as $c) {
    echo $c, ' ', is_a($c, 'aaa', true) ? 'y' : 'n', ' ', is_a($c, 'Mmm', true) ? 'y' : 'n', "\n";
}
enum Suit: string { case Hearts = 'h'; }
enum Pure { case A; }
foreach (['UnitEnum', 'BackedEnum'] as $name) {
    echo $name, ' ', Suit::Hearts instanceof $name ? 'y' : 'n', ' ', is_a(Pure::A, $name) ? 'y' : 'n', "\n";
}
