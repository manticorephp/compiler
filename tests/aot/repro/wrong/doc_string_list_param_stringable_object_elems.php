<?php
// A `@param string[]` list handed Stringable objects throws a TypeError at the call; php keeps the objects and coerces them where they are used.
// issue: #915
final class U {
    public function __construct(private string $s) {}
    public function __toString(): string { return $this->s; }
}
final class T {
    /** @param string[] $strings @return string[] */
    private function trim(array $strings): array {
        $r = [];
        foreach ($strings as $s) { $r[] = trim($s); }
        return $r;
    }
    public function go(string $x): array {
        return $this->trim(array_map(fn(string $p): U => new U($p), explode(',', $x)));
    }
}
echo implode('|', (new T)->go(' a, b ,c')), "\n";
