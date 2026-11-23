<?php
// a null-or-array local stored into an array and returned (`$result = null; if (…) $result = [...]; $this->cache[$k] = $result; return $result;`): the sink boxes retain the cell the local became, so the cached array outlives the caller's drop
final class E {
    /** @var array<string, mixed> */
    private array $syms = [];
    public function helper(string $key, bool $mk): mixed
    {
        if (\array_key_exists($key, $this->syms)) { return $this->syms[$key]; }
        $result = null;
        if ($mk) { $result = ['f_' . $key, 1, '', '']; }
        $this->syms[$key] = $result;
        return $result;
    }
    public function arm(string $key, bool $mk): string
    {
        $fill = $this->helper($key, $mk);
        if ($fill !== null) { [$s, $c] = $fill; return "$s/$c"; }
        return 'none';
    }
}
$e = new E();
echo $e->arm('a', true), ' ', $e->arm('b', false), ' ', $e->arm('b', false), ' ', $e->arm('a', false), ' ', $e->arm('a', false), "\n";
