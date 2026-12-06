<?php
// A by-value `array<string, string[]>` parameter copied on entry co-owns its inner lists the way its drop walks them.
final class G {
    /** @param array<string, string[]> $groups */
    private function sorted(array $groups): string
    {
        \uasort($groups, static fn(array $a, array $b): int => \count($a) <=> \count($b));
        $out = '';
        foreach ($groups as $k => $ks) { $out .= $k . '=' . \implode(',', $ks) . ' '; }
        return $out;
    }
    public function run(int $n): string
    {
        /** @var array<string, string[]> $groups */
        $groups = [];
        for ($i = 0; $i < $n; $i++) { $groups['k' . ($i % 3)][] = 'v' . $i; }
        $s = $this->sorted($groups);
        $s .= '| ' . \implode(',', $groups['k0']);
        return $s;
    }
}
$g = new G();
$last = '';
for ($i = 0; $i < 3000; $i++) { $last = $g->run(5 + $i % 3); }
echo $last, "\n";
