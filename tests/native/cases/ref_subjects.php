<?php
// References over non-local subjects and cell arrays: element writes through a cell reference, by-ref foreach over a
// property / cell local, in_array / max / min over cell arrays, element references of a by-ref pack.

class Bag
{
    public $items = [1, 2, 3];
    /** @var array<int, mixed> */
    public array $keep = [];

    public function bind(mixed &...$vars): void
    {
        for ($i = 0; $i < count($vars); $i++) {
            $this->keep[$i] = &$vars[$i];
        }
    }

    public function fill(string $tag): void
    {
        foreach ($this->keep as $i => &$v) {
            $v = $tag . $i;
        }
    }
}

function writeThrough(): void
{
    $b = new Bag();
    $r = &$b->items;
    $r[] = 4;
    $r[0] = 10;
    unset($r[1]);
    var_dump($b->items);
    $m = [1, "a" => [2]];
    $q = &$m;
    $q["n"] = "x";
    var_dump($m);
}

function propForeach(): void
{
    $b = new Bag();
    foreach ($b->items as $k => &$v) {
        $v = $v * 2 + $k;
    }
    unset($v);
    var_dump($b->items);
}

function cellForeach(): void
{
    $x = 5;
    $ls = [&$x, "s", [1]];
    foreach ($ls as $k => &$v) {
        if ($k === 1) {
            unset($ls[2]);
        }
        $v = is_int($v) ? $v + 1 : "<$v>";
    }
    unset($v);
    var_dump($x);
    unset($x);
    var_dump($ls);
}

function walkers(): void
{
    $d = 7;
    $e = [&$d, 11, "z"];
    var_dump(in_array(7, $e), in_array("7", $e), in_array("7", $e, true), in_array(12, $e));
    $f = [&$d, 3.5, 11];
    var_dump(max($f), min($f));
    $d = 20;
    var_dump(max($f), in_array(20, $e, true));
    try {
        max([]);
    } catch (ValueError $ex) {
        echo $ex->getMessage(), "\n";
    }
}

function packs(): void
{
    $b = new Bag();
    $x = 1;
    $y = "two";
    $b->bind($x, $y);
    $b->fill("t");
    var_dump($x, $y);
    $s = "abc";
    foreach ([2, 0] as $k => $i) {
        echo $s[$k], $s[$i];
    }
    echo "\n";
}

function loop(): void
{
    $m0 = memory_get_peak_usage();
    $sum = 0;
    for ($k = 0; $k < 200000; $k++) {
        $b = new Bag();
        foreach ($b->items as &$v) {
            $v += $k;
        }
        unset($v);
        $r = &$b->items;
        $r[] = $k;
        $x = $k;
        $y = "v";
        $b->bind($x, $y);
        $b->fill("p");
        $e = [&$x, 1];
        $sum += max($b->items) + (in_array($x, $e) ? 1 : 0) + strlen($y);
        unset($r);
    }
    echo $sum, "\n";
    echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grew\n";
}

writeThrough();
propForeach();
cellForeach();
walkers();
packs();
loop();
