<?php
// Objects in var_dump / print_r / var_export: visibility, inheritance, nesting, handles, uninitialized slots.
class Pt
{
    public int $x;
    protected float $y = 2.5;
    private string $tag = "p";
    public bool $on = true;
    public $loose;
    public ?Pt $next = null;

    public function __construct(int $x)
    {
        $this->x = $x;
    }
}

class Pt3 extends Pt
{
    private int $tag = 3;
    public array $list = [1, "two", 3.0];
}

class Lazy
{
    public int $set = 1;
    public int $unset;
    public string $s;
}

$a = new Pt(1);
$b = new Pt3(2);
$b->next = $a;
$b->loose = "mixed";
var_dump($a);
var_dump($b);
print_r($b);
echo "\n";
echo print_r($a, true), "\n";
var_export($b);
echo "\n";
var_export([$a, 7]);
echo "\n";
$l = new Lazy();
var_dump($l);
print_r($l);
echo "\n";
$l->unset = 5;
var_dump($l);
var_export($l);
echo "\n";
$t = new Pt(9);
unset($t);
$u = new Pt3(10);
var_dump($u);
var_dump([new Pt(11), 'k' => $a]);
var_dump((array)$a);
var_dump(count((array)$b));
