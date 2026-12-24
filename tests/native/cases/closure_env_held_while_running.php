<?php
// The body of a closure may drop the last holder of that closure; its captures
// stay readable until it returns or throws.
class H { public $p = null; public static $s = null; }

$cb = null;
function setup(): void {
    global $cb;
    $d = ['x'];
    $f = function () use (&$f, &$d) { global $cb; $cb = null; gc_collect_cycles(); $d[] = 'y'; echo count($d), "\n"; };
    $cb = $f;
}
setup();
$cb();

function setup_rec(): void {
    global $cb;
    $d = ['x'];
    $f = function (int $n) use (&$f, &$d) {
        global $cb;
        $cb = null;
        gc_collect_cycles();
        $d[] = str_repeat('y', $n);
        if ($n > 0) { $f($n - 1); }
        echo $n, ':', count($d), "\n";
    };
    $cb = $f;
}
setup_rec();
$cb(3);

/** @param callable $drop */
function body(string $tag, callable $drop): Closure {
    $s = str_repeat($tag, 3);
    return function ($x) use ($s, $drop) { $drop(); $j = str_repeat('zzz', 2); return $s . $x; };
}
$h = new H;
$h->p = body('pp', function () { global $h; $h->p = null; });
echo ($h->p)('1'), "\n";
H::$s = body('st', function () { H::$s = null; });
echo (H::$s)('2'), "\n";
$a = ['k' => body('el', function () { global $a; $a['k'] = null; })];
echo $a['k']('3'), "\n";
$g = body('gg', function () { global $g; $g = null; });
echo $g('4'), "\n";
$g = body('cu', function () { global $g; $g = null; });
echo call_user_func($g, '5'), "\n";
$g = body('ca', function () { global $g; $g = null; });
echo call_user_func_array($g, ['6']), "\n";
$g = body('sp', function () { global $g; $g = null; });
echo $g(...['7']), "\n";

function thrower(string $t): Closure { $s = str_repeat($t, 3); return function () use ($s) { global $g; $g = null; $j = str_repeat('q', 3); throw new Exception($s); }; }
$g = thrower('t');
try { $g(); } catch (Exception $e) { echo $e->getMessage(), "\n"; }

function gen(string $t): Closure { $s = str_repeat($t, 3); return function () use ($s) { global $g; $g = null; yield $s; $j = str_repeat('q', 3); yield $s; }; }
$g = gen('G');
foreach ($g() as $v) { echo $v, "\n"; }

function ref(string $t): Closure { $s = str_repeat($t, 3); return function &() use (&$s) { global $gr; $gr = null; $j = str_repeat('q', 3); return $s; }; }
$gr = ref('r');
echo $gr(), "\n";

function drop(): string { global $g; $g = null; return str_repeat('d', 3); }
function plain(string $t): Closure { $s = str_repeat($t, 3); return function (string $x) use ($s) { return $s . $x; }; }
$g = plain('a');
echo $g(drop()), "\n";
$g = [plain('b')];
echo $g[0](drop()), "\n";
$g = plain("c");
echo $g(...[drop()]), "\n";
$g = plain("e");
echo call_user_func($g, drop()), "\n";

// several arguments of each register class arrive intact
function many(string $t): Closure {
    $s = str_repeat($t, 2);
    return function (int $a, float $f, string $b, mixed $c, float $g, int ...$r) use ($s): string {
        global $gm;
        $gm = null;
        return implode(',', [$s, $a, $f, $b, $c, $g, ...$r]);
    };
}
$gm = many('m');
echo $gm(1, 1.5, 'b', 'c', 2.5, 7, 8), "\n";
$gm = many('n');
echo call_user_func($gm, 1, 1.5, 'b', 'c', 2.5, 7, 8), "\n";
$a = [3, 1, 2];
asort($a, SORT_STRING);
echo implode(',', $a), "\n";
