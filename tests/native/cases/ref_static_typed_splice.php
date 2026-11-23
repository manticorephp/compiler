<?php
// array_splice on a typed-element static (`string[]`, `int[]`) by reference: the CELL-hinted buffer the callee leaves is converted back, so a typed read is not a cell word
final class Pr {
    /** @var string[] */
    private static array $stack = [];
    /** @var int[] */
    private static array $starts = [];
    /** @var array<string, string[]> */
    private array $decl = [];
    public static function push(string $n): void { self::$stack[] = $n; self::$starts[] = \hrtime(true) > 0 ? 7 : 0; }
    public static function pop(string $n): void
    {
        $at = \count(self::$stack) - 1;
        while ($at >= 0 && self::$stack[$at] !== $n) { $at--; }
        if ($at >= 0) { \array_splice(self::$stack, $at, 1); \array_splice(self::$starts, $at, 1); }
    }
    public static function top(): string
    {
        $top = \count(self::$stack) - 1;
        return $top < 0 ? 'none' : self::$stack[$top] . ' ' . (string)self::$starts[$top] . ' ' . (string)\strlen(self::$stack[$top]);
    }
    public function add(string $l, string $p, int $pos): void
    {
        $this->decl[$l] ??= [];
        $at = \min($pos, \count($this->decl[$l]));
        \array_splice($this->decl[$l], $at, 0, [$p]);
    }
    public function first(string $l): string { foreach ($this->decl[$l] as $p) { return $p . '/' . \strlen($p); } return '-'; }
}
Pr::push('a'); Pr::push('bb'); Pr::push('ccc'); Pr::pop('bb'); echo Pr::top(), "\n"; Pr::pop('ccc'); echo Pr::top(), "\n";
$x = new Pr(); $x->add('f', 'one', 9); $x->add('f', 'zero', 0); $x->add('g', 'two', 0); echo $x->first('f'), ' ', $x->first('g'), "\n";
