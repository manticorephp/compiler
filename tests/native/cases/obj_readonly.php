<?php
// Readonly properties (second write, writes from outside the class, __clone reinit) and uninitialized typed reads.
final class Point
{
    public function __construct(public readonly int $x, public readonly int $y) {}

    public function moveX(int $d): void
    {
        $this->x = $this->x + $d;
    }

    public function __clone()
    {
        $this->y = 99;
    }
}

class Named
{
    public readonly string $name;
    public int $count;

    public function setName(string $n): void
    {
        $this->name = $n;
    }
}


$p = new Point(3, 4);
echo $p->x, ",", $p->y, "\n";
try {
    $p->x = 10;
} catch (\Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
try {
    $p->moveX(1);
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
$q = clone $p;
echo $q->x, ",", $q->y, "\n";
$n = new Named();
try {
    echo $n->name, "\n";
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    $n->name = "out";
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
$n->setName("alice");
echo $n->name, "\n";
try {
    $n->setName("bob");
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    echo $n->count;
} catch (\Error $e) {
    echo $e->getMessage(), "\n";
}
$n->count = 2;
echo $n->name, " ", $n->count, "\n";
var_dump($n);
