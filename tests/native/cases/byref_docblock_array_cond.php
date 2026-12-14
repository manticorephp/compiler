<?php
class CB {
    /** @param array<string, string[]> $used */
    public function resolve(mixed $value, ?string $fmt = null, ?array &$used = null): mixed {
        if (\is_array($value)) { $r = []; foreach ($value as $k => $v) { $r[$k] = $this->resolve($v, $fmt, $used); } return $r; }
        if (\is_string($value) && \str_contains($value, '%')) { $used['E'][] = $value; }
        return $value;
    }
}
class Ext {
    private function valid(string $ip): bool { return $ip !== ''; }
    private function make(CB $c, ?array $ips = null): string {
        $out = '';
        if ($ips) {
            foreach ($ips as $ip) {
                $c->resolve($ip, null, $usedEnvs);
                if (!$usedEnvs && !$this->valid($ip)) { throw new \LogicException('bad'); }
                $out .= $usedEnvs ? 'U' : 'p';
                $usedEnvs = null;
            }
        }
        return $out;
    }
    public function other(CB $c): int { $u = []; $c->resolve('%z%', null, $u); return count($u); }
    public function run(): string { echo $this->other(new CB), "\n"; return $this->make(new CB, ['a', '%b%']); }
}
$arr = ["x" => [1]]; (new CB)->resolve("%q%", null, $arr); echo count($arr), "\n";
echo (new Ext)->run(), "\n";
