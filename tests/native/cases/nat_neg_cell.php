<?php
final class LO {
    /** @var array<int, int> */
    public array $kv = [3 => 5, 4 => 7, 5 => 9000];
    private function c(int $v): ?int { return $this->kv[$v] ?? null; }
    private static function small(int $c): bool { return $c >= -4095 && $c <= 4095; }
    private function mk(string $o, int $imm): string { return "$o:$imm"; }
    public function op(string $o, int $a, int $b): string {
        $isAdd = $o === 'add';
        $ca = $this->c($a);
        $cb = $this->c($b);
        switch ($o) {
            case 'add':
            case 'sub':
                if ($cb !== null && self::small($cb)) {
                    return $this->mk('addi', $isAdd ? $cb : -$cb) . "\n";
                }
                break;
            case 'neg':
                if ($ca !== null && \is_int(-$ca)) {
                    return $this->mk('const', -$ca) . "\n";
                }
                break;
            case 'bnot':
                if ($ca !== null) {
                    return $this->mk('const', ~$ca) . "\n";
                }
                break;
        }
        return "none\n";
    }
}
$l = new LO();
echo $l->op('add', 1, 3), $l->op('sub', 1, 4), $l->op('sub', 1, 9), $l->op('sub', 1, 5), $l->op('neg', 3, 0), $l->op('bnot', 4, 0), $l->op('bnot', 8, 0);
