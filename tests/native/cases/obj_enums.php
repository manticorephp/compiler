<?php
enum Suit: string { case Hearts = 'H'; case Spades = 'S'; const Wild = self::Spades;
  public function color(): string { return match($this) { Suit::Hearts => 'Red', Suit::Spades => 'Black' }; }
  public function label(): string { return ucfirst(strtolower($this->name)); }
  public static function fromChar(string $c): self { return self::from($c); } }
enum Pure { case A; case B; case C; }
interface HasArea { public function area(): int; }
enum Shape: int implements HasArea { case Sq = 4; case Tri = 3; public function area(): int { return $this->value * 2; } }
function pick(Pure $p): string { return match($p) { Pure::A => 'a', Pure::B, Pure::C => 'bc' }; }
echo Suit::Hearts->color(), Suit::Spades->color(), "\n";
echo pick(Pure::A), pick(Pure::C), "\n";
echo Shape::Sq->area(), " ", Shape::from(3)->name, "\n";
var_dump(Shape::tryFrom(5));
var_dump(Shape::tryFrom(4));
var_dump(Shape::Sq instanceof HasArea, Shape::Sq instanceof UnitEnum, Pure::A instanceof BackedEnum);
try { Shape::from(9); } catch (\ValueError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$all = Pure::cases();
echo count($all), " ", $all[2]->name, "\n";
$m = [Suit::Hearts->value => 1];
echo $m['H'], "\n";
$x = Pure::B;
$y = Pure::B;
var_dump($x === $y, $x == Pure::A, $x !== Pure::C);
echo Suit::Wild->name, Suit::fromChar('H')->name, "\n";
function back(Pure $p): Pure { return $p === Pure::A ? Pure::B : Pure::A; }
echo back(Pure::A)->name, "\n";
foreach (Shape::cases() as $s) { echo $s->name, '=', $s->value, ' '; }
echo "\n";
class Card
{
    public function __construct(public Suit $suit, public int $rank) {}
    public function show(): string { return $this->rank . $this->suit->value; }
}
$c = new Card(Suit::Spades, 7);
echo $c->show(), " ", $c->suit->name, "\n";
$c->suit = Suit::Hearts;
echo $c->show(), "\n";
var_dump($c);
function unhandled(Pure $p): string { return match($p) { Pure::A => 'a' }; }
try { echo unhandled(Pure::B); } catch (\UnhandledMatchError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { echo match(2.5) { 1.0 => 'x' }; } catch (\UnhandledMatchError $e) { echo $e->getMessage(), "\n"; }
try { echo match('a long string value here') { 'x' => 1 }; } catch (\UnhandledMatchError $e) { echo $e->getMessage(), "\n"; }
$k = 3;
echo match(true) { $k < 2 => 'small', $k < 5 => 'mid', default => 'big' }, "\n";
echo match($k) { 1, 2 => 'one-two', 3 => 'three', default => 'other' }, "\n";
$sw = 'b';
switch ($sw) { case 'a': echo "A\n"; break; case 'b': echo "B"; case 'c': echo "C\n"; break; default: echo "D\n"; }
for ($i = 0; $i < 3; $i++) { switch ($i) { case 0: echo "zero "; break; case 1: echo "one "; continue 2; default: echo "two "; break 2; } echo "| "; }
echo "\n";
