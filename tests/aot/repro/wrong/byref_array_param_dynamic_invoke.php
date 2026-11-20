<?php
// A by-reference array parameter retyped by a dynamic-call trampoline reads its direct callers' buffer with the wrong element representation.
// issue: #773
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

    /** @param array<int, int[]> $rs */
    private static function add(array &$rs, int $v, int $a): void
    {
        $rs[$v][] = $a;
    }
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
