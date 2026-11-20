<?php
// A by-reference array parameter fed a cell-element argument (a dynamic-call
// trampoline's `$a[0]`, an element of a `mixed[]`) beside a direct caller that
// passes a concrete nested array: every caller's buffer agrees with the param.
final class Ranges
{
    /** @return array<int, int[]> */
    public static function build(): array
    {
        /** @var array<int, int[]> $rs */
        $rs = [];
        self::add($rs, 1, 10);
        self::add($rs, 1, 20);
        self::add($rs, 2, 30);
        return $rs;
    }

    /** @param mixed[] $box */
    public static function viaBox(array $box): void
    {
        self::add($box[0], 3, 40);
        var_dump($box[0]);
    }

    /** @param array<int, int[]> $rs */
    private static function add(array &$rs, int $v, int $a): void
    {
        $rs[$v][] = $a;
    }
}

final class Acc
{
    /** @var array<int, int[]> */
    public array $rs = [];

    public function fill(): void
    {
        /** @var array<int, int[]> $rs */
        $rs = [];
        $this->add($rs, 1, 15);
        $this->add($rs, 1, 25);
        $this->rs = $rs;
    }

    /** @param mixed[] $box */
    public function viaBox(array $box): void
    {
        $this->add($box[0], 3, 45);
        var_dump($box[0]);
    }

    /** @param array<int, int[]> $rs */
    public function add(array &$rs, int $v, int $a): void
    {
        $rs[$v][] = $a;
    }
}

/** @param array<int, string[]> $rs */
function addName(array &$rs, int $v, string $a): void
{
    $rs[$v][] = $a;
}

/** @return array<int, string[]> */
function names(): array
{
    /** @var array<int, string[]> $rs */
    $rs = [];
    addName($rs, 1, 'a');
    addName($rs, 1, 'b');
    return $rs;
}

/** @param mixed[] $box */
function namesViaBox(array $box): void
{
    addName($box[0], 7, 'z');
    var_dump($box[0]);
}

final class Greeter
{
    public function hi(): string
    {
        return "hi\n";
    }
}

$m = 'h' . 'i';
echo (new Greeter())->$m();
foreach (Ranges::build() as $v => $r) {
    echo $v, ': ', \implode(',', $r), "\n";
}
Ranges::viaBox([[3 => [1]], 'x']);
$o = new Acc();
$o->fill();
foreach ($o->rs as $v => $r) {
    echo $v, ': ', \implode(',', $r), "\n";
}
$o->viaBox([[3 => [5]], 'x']);
foreach (names() as $v => $r) {
    echo $v, ': ', \implode(',', $r), "\n";
}
namesViaBox([[7 => ['y']], 1]);
