<?php
final class Sigs { /** @var array<string, array<int, bool>> */ public array $refParams = ['f' => [1 => true]]; /** @var array<string, int> */ public array $paramTypes = ['f' => 1, 'g' => 2]; }
final class E {
    public function __construct(public Sigs $sigs) {}
    /** @param string[] $args */
    public function written(string $fn, array $args): string {
        $refs = null;
        if (isset($this->sigs->paramTypes[$fn])) { $refs = $this->sigs->refParams[$fn] ?? []; }
        $out = '';
        foreach ($args as $i => $a) {
            if ($refs === null || ($refs[$i] ?? false)) { $out .= $a; }
        }
        return $out . "\n";
    }
}
$e = new E(new Sigs());
echo $e->written('f', ['a', 'b', 'c']), $e->written('g', ['a', 'b']), $e->written('h', ['x', 'y']);
