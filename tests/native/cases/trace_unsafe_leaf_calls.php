<?php
// Traces around stdlib byte loops and small inlined callees: a callee that calls nothing leaves no mark on a later frame
function leaf(int $x): int { return $x ^ 5; }
function div(int $a, int $b): int { return intdiv($a, $b); }
function check(int $x): int { if ($x > 3) { throw new RangeException("x$x"); } return leaf($x); }

function show(Throwable $e): void
{
    $out = [];
    foreach ($e->getTrace() as $f) {
        $out[] = ($f['class'] ?? '') . ($f['type'] ?? '') . preg_replace('~^{closure.*}$~', '{closure}', $f['function']) . ':' . ($f['line'] ?? '-');
    }
    echo get_class($e), ' @', $e->getLine(), ' ', implode(' ', $out), "\n";
}

class D
{
    public function __destruct()
    {
        show(new LogicException("d"));
    }
}

function loop(int $n): int
{
    $s = 0;
    for ($i = 0; $i < $n; $i++) {
        $s += leaf($i);
        $s += check($i);
        $s += leaf($s);
    }
    return $s;
}

function drops(int $x): int
{
    $d = new D();
    $y = leaf($x); unset($d);
    return leaf($y);
}

function bytes(string $s, string $to): string
{
    $a = base64_encode(strrev($s));
    $b = bin2hex(mb_convert_encoding($s, "UTF-16LE", "UTF-8"));
    $c = strtr($a, "ab", "ba") . ucwords($b);
    return mb_convert_encoding($c, $to, "UTF-8");
}

class M
{
    private int $v = 7;
    public function get(): int { return $this->v; }
    public static function run(M $m): int
    {
        $x = $m->get();
        $x += leaf($x) + $m->get();
        return div($x, leaf(5));
    }
}

try { loop(9); } catch (Exception $e) { show($e); }
try { echo drops(3), "\n"; } catch (Exception $e) { show($e); }
try { echo strlen(bytes("Привіт, світе", "UTF-8")), "\n"; bytes("Привіт", "no-such"); } catch (Throwable $e) { show($e); }
try { M::run(new M()); } catch (Throwable $e) { show($e); }
$f = fn(int $x): int => leaf($x) + check($x);
try { $f(1); $f(4); } catch (Exception $e) { show($e); }
