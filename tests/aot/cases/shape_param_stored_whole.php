<?php
// A shape parameter stored whole into another array keeps the element type its holder reads.
final class T { public int $k = 0; }
final class R {
    /** @return array{0:int,1:int,2:int}|null */
    private static function op(int $q): ?array { if ($q > 3) { return [$q, $q, 1]; } if ($q < 0) { return null; } return [$q, $q, 0]; }
    public function run(): void {
        $second = self::op(5); $first = self::op(2);
        if ($second === null || $first === null) { return; }
        $this->fix($first, $second);
    }
    /**
     * @param array{0:int,1:int,2:int} $first
     * @param array{0:int,1:int,2:int} $second
     */
    private function fix(array $first, array $second): void {
        foreach ([[$first, $second], [$second, $first]] as [$o1, $o2]) {
            var_dump($o1[2] === 1, $o2[2] === 0, $o1[2], $o2[0] + 1);
        }
    }
}
(new R)->run();
