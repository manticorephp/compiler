<?php
// A closure that drops its own last outside reference: the env dies at the body's exit, and a captured object's
// destructor throws there. php raises it in the caller, past the body's own trys, and frees the env once.
class D
{
    public function __construct(private string $n) {}
    public function __destruct() { throw new Exception('dtor ' . $this->n); }
}

function plain(array $keep) { $d = new D('plain'); return function () use ($d, $keep) { global $g; $g = null; return 1; }; }
function none(array $keep) { $d = new D('none'); return function () use ($d, $keep) { global $g; $g = null; }; }
function tried(array $keep)
{
    $d = new D('tried');
    return function () use ($d, $keep) {
        global $g;
        try { $g = null; return $keep[0]; } catch (Exception $e) { echo "caught inside\n"; }
    };
}
function finally_(array $keep)
{
    $d = new D('finally');
    return function () use ($d, $keep) {
        global $g;
        try { $g = null; return [$keep[0]]; } finally { echo "finally\n"; }
    };
}
function looped(array $keep)
{
    $d = new D('looped');
    return function () use ($d, $keep) {
        global $g;
        $g = null;
        foreach ([$keep, $keep] as $k) { foreach ($k as $s) { return $s . '!'; } }
    };
}
function thrown(array $keep) { $d = new D('thrown'); return function () use ($d, $keep) { global $g; $g = null; throw new LogicException('body'); }; }

function report(Exception $e, array $s): void
{
    echo get_class($e), ' ', $e->getMessage(), ' <- ', $e->getPrevious()?->getMessage() ?? '-', ' ', $s[0], "\n";
}

$s = [str_repeat('s', 20)];
for ($i = 0; $i < 3; $i++) {
    $g = plain($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    $g = none($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    $g = tried($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    $g = finally_($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    $g = looped($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    $g = thrown($s);
    try { $g(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
}
$e = null;

// the frame's own: a plain local and a reference box, inside a try
function local() { try { $x = new D('local'); return 1; } catch (Exception $e) { echo "caught inside\n"; } }
function boxed()
{
    try {
        $x = new D('boxed');
        $y = str_repeat('y', 30);
        $c = function () use (&$x, &$y) { return $y; };
        return $c();
    } catch (Exception $e) { echo "caught inside\n"; }
}
for ($i = 0; $i < 3; $i++) {
    try { local(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
    try { boxed(); echo "no\n"; } catch (Exception $e) { report($e, $s); }
}
$e = null;
echo $s[0], "\n";
