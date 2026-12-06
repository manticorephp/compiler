<?php
final class Cache
{
    /** @var array<string, array{0: string, 1: int, 2: string, 3: string}|null> */
    private array $syms = [];

    /** @return array{0: string, 1: int, 2: string, 3: string}|null */
    public function get(string $key, bool $make): ?array
    {
        if (\array_key_exists($key, $this->syms)) { return $this->syms[$key]; }
        $result = null;
        if ($make) { $result = ['s_' . $key, \strlen($key), 'a', 'b']; }
        $this->syms[$key] = $result;
        return $result;
    }
}
$c = new Cache();
foreach ([['x', false], ['yy', true], ['x', true], ['yy', false], ['zzz', true]] as [$k, $m]) {
    $r = $c->get($k, $m);
    if ($r === null) { echo "$k: null\n"; continue; }
    [$s, $n] = $r;
    echo "$k: $s $n\n";
}
