<?php
// php's *RECURSION* markers in var_dump / print_r; enums in the printers; var_export of a cycle throws.
enum Suit: string
{
    case Hearts = 'H';
    case Spades = 'S';
}

enum Level: int
{
    case Low = 1;
    case High = 10;
}

enum Flag
{
    case On;
}

class Node1
{
    public $self;
    public int $x = 1;
    public ?Node1 $o = null;
    public Suit $suit = Suit::Spades;
}

$a = new Node1();
$a->self = $a;
$b = new Node1();
$a->o = $b;
$b->o = $a;
var_dump($a);
print_r($a);
echo "\n";
var_dump(Suit::Hearts, Level::High, Flag::On);
print_r(Suit::Hearts);
echo "\n";
print_r(Level::Low);
echo "\n";
print_r(Flag::On);
echo "\n";
var_export(Suit::Spades);
echo "\n";
var_dump((array)Level::High);
$c = new Node1();
var_export($c);
echo "\n";
try {
    var_export($a);
} catch (\Error $e) {
    echo "\n", get_class($e), ": ", $e->getMessage(), "\n";
}
var_dump($c);
