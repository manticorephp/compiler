<?php
// A `?array` param with an `array<K, V>|null` docblock that the body writes into stays null when the argument
// is omitted or null (the LLVM prologue copied it into an empty array, #827), and never writes the caller's array.
final class K {
    /** @param array<string, bool>|null $only */
    private function f(string $reason = 'other', ?array $only = null): string
    {
        if ($only !== null) { $only['zz'] = true; }
        return $reason . ':' . ($only === null ? 'null' : 'arr' . count($only));
    }
    public function g(): string
    {
        $o = ['a' => true];
        $r = $this->f('r1') . ' ' . $this->f('r2', $o) . ' ' . $this->f() . ' ' . $this->f('r3', null);
        return $r . ' caller:' . count($o);
    }
}
echo (new K())->g(), "\n";
/** @param array<string, int>|null $m @return array<string, int>|null */
function bump(?array $m = null): ?array { if ($m !== null) { $m['n'] = ($m['n'] ?? 0) + 1; } return $m; }
var_dump(bump(), bump(null), bump(['n' => 4]));
$keep = ['n' => 1];
$b = bump($keep);
echo $keep['n'], ' ', $b['n'], "\n";
