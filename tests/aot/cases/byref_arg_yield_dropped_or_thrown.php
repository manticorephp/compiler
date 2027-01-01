<?php
// A generator suspended at a `yield` after a by-reference argument, dropped there or thrown into: what the call holds for
// that argument is given back once, and the variable keeps its value.
class T {
    public int $n = 1; public mixed $m = 1; public array $xs = [1, 2, 3]; public array $l = [1];
    public function __construct(public string $id) {}
    public function __destruct() { echo '~', $this->id, "\n"; }
}
function addi(int &$x, int $y): int { $x += $y; return $x; }
function putm(mixed &$x, $y) { $x = $y; return $x; }
function mk(string $id): T { return new T($id); }
function burn($n) { $a = [1, 2, 3, $n]; return $n ? burn($n - 1) + count($a) : 0; }
function gen(string $w, T $o): Generator
{
    $a = [1, 'b' . $w];
    $s = 'x' . $w;
    try {
        match ($w) {
            'a' => addi($o->n, yield 1),
            'b' => putm($o->m, yield 1),
            'c' => putm($o->xs[0], yield 1),
            'd' => array_push($o->l, yield 1),
            'e' => putm($a[0], yield 1),
            'f' => addi($o->m, yield 1),
            'g' => putm($s, yield 1),
            'h' => putm(mk('tmp')->m, yield 1),
        };
    } catch (Exception $e) {
        echo $e->getMessage(), ' ', json_encode([$o->n, $o->m, $o->xs, $o->l, $a, $s]), "\n";
        yield 7;
    } finally {
        echo "fin\n";
    }
}
foreach (str_split('abcdefgh') as $w) {
    $g = gen($w, new T('drop ' . $w));
    $g->current();
    burn(50);
    $g = null;
    burn(50);
    $g = gen($w, new T('throw ' . $w));
    $g->current();
    burn(50);
    echo $g->throw(new Exception('caught')), "\n";
    burn(50);
    $g = null;
    $g = (function () { $o = new T('out'); putm($o->m, yield 1); })();
    $g->current();
    burn(50);
    try {
        $g->throw(new Exception('uncaught'));
    } catch (Exception $e) {
        echo $e->getMessage(), "\n";
    }
    unset($e);
}
for ($i = 0, $m0 = 0; $i < 60000; $i++) {
    $g = (function () { $o = new stdClass; $o->p = str_repeat('x', 500); putm($o->p, yield 1); })();
    $g->current();
    $g = null;
    if ($i === 20000) { $m0 = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $m0 < 4000000 ? 'flat' : 'grows', "\n";
