<?php
class CB {
    public function run(): array { $x = null; $this->doGet('a', 1, $x); return $x; }
    private function doGet(string $id, int $b = 0, &$inl = null, bool $c = false): mixed {
        $f = function () use (&$inl) { $inl[] = 1; };
        $f();
        return $inl;
    }
}
class CA {
    public function go(string $key, $callback, ?float $beta = null, ?array &$metadata = null): mixed {
        $wrap = function (?int $item = null) use ($key, $callback, $beta, &$wrap, &$metadata) {
            if ($item === 1) { $callback = $wrap; }
            return $this->doGet($key, $callback, $beta, $metadata);
        };
        return $wrap();
    }
    private function doGet(string $key, callable $callback, ?float $beta, ?array &$metadata): mixed { $metadata = ['m' => 1]; return $callback(); }
}
$m = null;
echo (new CA)->go('k', fn() => 'cb', null, $m), json_encode($m), "\n";
echo json_encode((new CB)->run()), "\n"; $bf = \Closure::bind(function () { return $this->doGet("z", fn() => "q", null, $mm); }, new CA, CA::class); echo $bf(), "\n";
