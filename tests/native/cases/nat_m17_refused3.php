<?php
// m17 refusals, third part: enum arrays into erased slots / parameters / statics, `unset($o->$n)` and a REF rebinding
// of a dynamic property, `new` of an interface / enum, enum property writes, a method answering another class
// through an erased receiver, isset of `$GLOBALS[...]`, `(!$x) instanceof C`, a `?string` parameter of a clone.
enum Suit { case Hearts; case Spades; }
final class Box { public static array $all = []; public array $items = []; }
Box::$all = ['k' => [Suit::Spades]];
var_dump(Box::$all['k'][0]);
$b = new Box();
$local = [Suit::Hearts, Suit::Spades];
$b->items = ['k' => $local];
var_dump($b->items['k'][1]);
var_dump(array_values($local)[1]);
echo json_encode([[Suit::Hearts], [Suit::Spades]] === [[Suit::Hearts], [Suit::Spades]]), "\n";

$o = new stdClass(); $n = 'm'; $y = 1; $o->{$n} = &$y; $o->m = 6; $z = 0; $o->{$n} = &$z; $o->m = 8;
var_dump($y, $z);
unset($o->{$n});
var_dump(isset($o->m));

interface I {}
enum E { case X; }
foreach (['I', 'E'] as $c) {
    try { if ($c === 'I') { new I(); } else { new E(); } } catch (Error $e) { echo $e->getMessage(), "\n"; }
}
try { $e = E::X; $e->name = 'Y'; } catch (Error $e) { echo $e->getMessage(), "\n"; }

final class Cnt implements Countable { public function count(): int { return 3; } }
final class Other { public function count() { return '7'; } }
function cnt(mixed $c): int { return $c->count(); }
echo cnt(new Cnt()), cnt(new Other()), "\n";

$GLOBALS['tmp'] = 1;
echo isset($GLOBALS['tmp']) ? 'set' : 'unset', ' ', isset($GLOBALS['nope']) ? 'set' : 'unset', "\n";
class C {}
$x = 0;
var_dump(!$x instanceof C);

function look(array $tags, ?string $fallback): string { return $fallback ?? 'none:' . count($tags); }
echo look([1, 2], null), ' ', look([3], 'x'), "\n";
