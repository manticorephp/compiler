<?php
// A by-reference array method parameter in a module with a dynamic method call: the method gets no
// dead invoke trampoline, so its parameter keeps the direct caller's nested int buffer.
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
