<?php
// A `yield` in an argument after a by-reference one: the generator leaves its native frame between the two, and the held
// receiver, the held box and the frame slots of the first must be there when it comes back.
class T {
    public int $n = 1; public mixed $m = 1; public float $f = 0.5; public array $xs = [1, 2, 3]; public array $l = [1]; public ?array $q = null;
    public static mixed $sm = 1; public static array $sa = [1]; public static int $si = 1;
    public function __construct(public string $id = '') {}
    public function __destruct() { if ($this->id !== '') { echo '~', $this->id, "\n"; } }
    public function add(int &$x, int $y): int { $x += $y; return $x; }
    public static function sadd(int &$x, int $y): int { $x += $y; return $x; }
}
function addi(int &$x, int $y): int { $x += $y; return $x; }
function addf(float &$x, float $y): float { $x += $y; return $x; }
function apps(string &$s, $y): string { $s .= $y; return $s; }
function putm(mixed &$x, $y) { $x = $y; return $x; }
function pair(mixed &$a, int &$b, $c): void { $a = $c; $b = $c; }
function one(int &$x): int { return ++$x; }
function opt(float &$f = 0.5, int &$i = 3, string &$s = 'q', ?array &$m = null, int $y = 0): array { $f += $y; $i += $y; $s .= $y; return [$f, $i, $s, $m]; }
function nul(): ?T { return null; }
function burn($n) { $a = [1, 2, 3, $n]; return $n ? burn($n - 1) + count($a) : 0; }
function run(string $what, Generator $g): void
{
    $g->current();
    for ($v = 5; $g->valid(); $v++) {
        burn(50);
        $r = $g->send($v);
        if (is_array($r)) {
            echo $what, ' ', json_encode($r), "\n";
        }
    }
}
run('property', (function () { $o = new T('p'); $r = addi($o->n, yield 1); yield [$r, $o->n]; })());
run('mixed property', (function () { $o = new T('m'); $r = putm($o->m, yield 1); $q = addi($o->m, yield 1); yield [$r, $q, $o->m]; })());
run('float', (function () { $o = new T; $f = 1.5; $a = [2.5]; addf($o->f, yield 1); addf($f, yield 1); addf($a[0], yield 1); yield [$o->f, $f, $a]; })());
run('element', (function () { $o = new T('e'); $k = 'k'; putm($o->xs[0], yield 1); addi($o->xs[1], yield 1); putm($o->xs[$k . 'z'], yield 1); yield $o->xs; })());
run('method', (function () { $t = new T; $o = new T('o'); $r = $t->add($o->n, yield 1); $s = T::sadd($o->n, yield 1); yield [$r, $s, $o->n]; })());
run('closure', (function () { $f = function (int &$x, $y) { $x += $y; return $x; }; $g = function (&$x, $y) { $x = $y; }; $o = new T('c'); $r = $f($o->n, yield 1); $g($o->m, yield 1); yield [$r, $o->n, $o->m]; })());
run('dynamic', (function () { $f = 'putm'; $k = 'm'; $o = new T('d'); $x = 1; $f($o->n, yield 1); $f($x, yield 1); putm($o->$k, yield 1); yield [$o->n, $x, $o->m]; })());
run('bag', (function () { $o = new stdClass; $o->p = 1; putm($o->p, yield 1); putm($o->r, yield 1); yield [$o]; })());
run('builtins', (function () { $o = new T('b'); array_push($o->l, yield 1); $r = array_splice($o->xs, 0, yield 1); preg_match('/a/', 'xa', $o->q, (yield 1) * 0); preg_match('/a/', 'xa', $o->m, (yield 1) * 0); yield [$o->l, $r, $o->xs, $o->q, $o->m]; })());
run('local', (function () { $x = 1; $m = 'a' . $x; $s = 'x' . $x; addi($x, yield 1); putm($m, yield 1); apps($s, yield 1); yield [$x, $m, $s]; })());
run('local array', (function () { $a = [1, 'b']; $i = [1, 2]; $s = ['k' => 'v' . $i[0]]; $c = $a; putm($a[0], yield 1); addi($i[0], yield 1); apps($s['k'], yield 1); array_push($i, yield 1); yield [$a, $i, $s, $c]; })());
run('static', (function () { putm(T::$sm, yield 1); array_push(T::$sa, yield 1); addi(T::$si, yield 1); putm(T::$si, yield 1); yield [T::$sm, T::$sa, T::$si]; })());
run('two', (function () { $o = new T('1'); $p = new T('2'); pair($o->m, $p->n, yield 1); yield [$o->m, $p->n]; })());
run('nested', (function () { $o = new T('n'); $r = addi($o->n, addi($o->xs[0], (yield 1) + (yield 2))); yield [$r, $o->n, $o->xs]; })());
run('surplus', (function () { $o = new T('s'); $r = one($o->m, yield 1); yield [$r, $o->m]; })());
run('bound', (function () { $o = new T('r'); $r = &$o->n; $v = addi($o->n, yield 1); yield [$v, $r]; })());
run('defaults', (function () { $r = opt(y: yield 1); yield $r; })());
run('receiver dropped', (function () { $o = new T('x'); $r = addi($o->n, [yield 1, $o = nul()][0]); yield [$r, $o]; })());
