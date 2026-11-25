<?php
// a fresh arm of a borrowed conditional stored in a local (`$q = $on ? fn() => … : null`) lives past its statement
final class L {
    private int $base = 40;
    private function sw(callable $key, ?callable $nonObj, int $x): int {
        if ($x < 0) {
            return $nonObj === null ? -1 : $nonObj();
        }
        return $key($x);
    }
    public function read(bool $quietProp, int $x): int {
        $key = fn(int $k): int => $k + $this->base;
        $quiet = $quietProp ? fn(): int => $this->base + 2 : null;
        $pad = [1, 2, 3];
        return $this->sw($key, $quiet, $x) + \count($pad) - 3;
    }
}
function name(bool $on): string { $q = $on ? fn(): int => 2 : null; $z = [1, 2]; return $q === null ? 'none' : get_class($q) . $q(); }
$l = new L();
for ($i = 0; $i < 3; $i++) { echo $l->read(true, -1), ' ', $l->read(false, -1), ' ', $l->read(true, 2), ' ', name(true), ' ', name(false), "\n"; }
