<?php
// A method reachable through a dynamic call must not turn its by-reference array parameter, and the caller's local,
// into cells: every call taking the map with its element type then rebuilt the whole map (quadratic).
final class F { public function __construct(public string $name) {} }
final class W {
    /** @param array<string, F> $byName */
    public static function grow(array &$byName, int $i): void { if ($i % 97 === 0) $byName["g$i"] = new F("g$i"); }
    /** @param array<string, F> $byName */
    public static function look(array $byName): int { return isset($byName['f1']) ? 1 : 0; }
    public static function walk(int $n): int {
        /** @var array<string, F> $byName */
        $byName = [];
        for ($i = 0; $i < $n; $i++) $byName["f$i"] = new F("f$i");
        $t = 0;
        for ($i = 0; $i < $n; $i++) { self::grow($byName, $i); $t += self::look($byName); }
        return $t + count($byName);
    }
}
$start = hrtime(true);
echo W::walk(12000), "\n";
echo (hrtime(true) - $start) < 1_500_000_000 ? "linear" : "quadratic", "\n";
if ($argc > 1) { (new ReflectionMethod(W::class, $argv[1]))->invoke(null, 1); }
