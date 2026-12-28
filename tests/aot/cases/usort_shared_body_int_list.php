<?php
// An int[] sorted by a usort body shared with other element types reads back as ints.
final class R {
    public function __construct(private array $types) {}
    public function fix(array $annotations): string {
        $doc = '';
        foreach ($this->types as $type) {
            /** @var string[] $keys comparable */
            $keys = [];
            /** @var string[] $vals raw */
            $vals = [];
            $pattern = '/\*\s*@' . $type . '\s+(?P<comparableContent>.+)/';
            foreach ($annotations as $raw) {
                $key = preg_replace($pattern, '\1', strtolower(trim($raw)));
                $at = array_search($key, $keys, true);
                if ($at === false) { $keys[] = $key; $vals[] = $raw; } else { $vals[$at] = $raw; }
            }
            /** @var int[] $order indexes */
            $order = array_keys($keys);
            usort($order, static fn(int $x, int $y): int => strcmp($keys[$x], $keys[$y]));
            if ($order === array_keys($keys)) { continue; }
            $lines = [];
            foreach ($annotations as $l) { $lines[] = $l; }
            $pop = count($order) - 1;
            for ($x = count($annotations) - 1; $x >= 0; --$x) {
                $rep = [];
                if ($pop >= 0) { $rep[] = $vals[$order[$pop]]; --$pop; }
                array_splice($lines, $x, 1, $rep);
            }
            $doc = implode('', $lines);
        }
        return $doc;
    }
}
$r = new R(['covers']);
echo $r->fix([" * @covers \\Foo\\Bar::baz\n", " * @covers ::strlen\n", " * @covers foo\n", " * @covers footrait\n", " * @covers \\Foo::\n"]);
$a = ['b','a']; usort($a, static fn(string $x, string $y): int => strcmp($x, $y)); echo implode($a), "\n";
$m = [[2], [1]]; usort($m, static fn(array $x, array $y): int => $x[0] <=> $y[0]); echo $m[0][0], "\n";
function g(array &$q): void { usort($q, static fn($x, $y): int => $x <=> $y); }
$z = [3, 'a', 1.5]; g($z); echo count($z), "\n";
final class E { public function __construct(public int $from) {} }
final class H { /** @var E[] */ public array $ed = []; public function s(array $ed): array { \usort($ed, static fn(E $a, E $b): int => $a->from <=> $b->from); return $ed; } }
echo (new H)->s([new E(2), new E(1)])[0]->from, "\n";
function k(array $syms): array { $keys = array_keys($syms); usort($keys, static function (int $a, int $b) use ($syms): int { return $syms[$a] <=> $syms[$b]; }); return $keys; }
echo implode(',', k([5,4,3])), "\n";
function w(mixed $m): array { $x = (array)$m; usort($x, static fn($a, $b) => $a <=> $b); return $x; }
echo implode(',', w([3,1,2])), "\n";
function fl(array $flags, array $flat): string { usort($flags, static fn(string $x, string $y): int => strlen($x) <=> strlen($y)); $order = array_keys($flat); usort($order, static function (int $x, int $y) use ($flat): int { return $flat[$x] <=> $flat[$y]; }); return $flags[0] . implode($order) . $order[0]; }
echo fl(['bb','a'], ['z','a']), "\n";
