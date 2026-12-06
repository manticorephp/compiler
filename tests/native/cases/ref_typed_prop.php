<?php
// References to typed properties: php's typed-reference checks (coercion, TypeError text, several sources).

class P
{
    public int $i = 1;
    public ?int $n = null;
    public float $f = 1.5;
    public string $s = "a";
    public bool $b = false;
    public ?P $o = null;
}

class R
{
}

class Q extends P
{
}

function basic(): void
{
    $o = new P();
    $r = &$o->i;
    $r = "5";
    var_dump($o->i);
    $r = 7;
    echo $o->i, "\n";
    try {
        $r = "x";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump($o->i, $r);
    $o->i = 9;
    echo $r, "\n";
    $r .= "1";
    var_dump($o->i);
    $r++;
    $r += 2;
    var_dump($o->i);
    try {
        $r .= "x";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    unset($r);
    $r = "free";
    var_dump($o->i, $r);
}

function sStr(P $o): void { $r = &$o->s; $r = 5; var_dump($r); $r = 1.5; var_dump($r); $r = true; var_dump($o->s); $r = []; }
function sFloat(P $o): void { $r = &$o->f; $r = "1e3"; var_dump($r); $r = 3; var_dump($o->f); $r = false; var_dump($r); $r = "z"; }
function sBool(P $o): void { $r = &$o->b; $r = 5; var_dump($r); $r = "0"; var_dump($o->b); $r = null; }
function sInt(P $o): void { $r = &$o->i; $r = 2.0; var_dump($r); $r = 1e30; }
function sInt2(P $o): void { $r = &$o->i; $r = true; var_dump($o->i); $r = null; }
function sObj(P $o): void { $r = &$o->o; $r = new Q(); echo get_class($o->o), "\n"; $r = null; var_dump($o->o); $r = 5; }
function sObj2(P $o): void { $r = &$o->o; $r = new R(); }

function scalars(): void
{
    try {
        sStr(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sFloat(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sBool(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sInt(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sInt2(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sObj(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    try {
        sObj2(new P());
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
}

function src1(P $a): void { $a->n = &$a->i; $a->i = 3; var_dump($a->n); $r = &$a->n; $r = "4"; var_dump($a->i); $r = null; }
function src2(P $a): void { $a->f = &$a->i; }
function src3(P $a): void { $b = new P(); $r = &$a->i; $b->f = &$r; }
function src4(P $a): void { $x = "12"; $a->i = &$x; var_dump($x); $x = 13; var_dump($a->i); $x = "q"; }
function src5(P $a): void { $x = "abc"; $a->i = &$x; }
function src6(P $a): void { $arr = [&$a->i]; $arr[0] = "9"; var_dump($a->i); $arr[0] = "z"; }

function sources(): void
{
    $a = new P();
    try {
        src1($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
    $a = new P();
    try {
        src2($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
    $a = new P();
    try {
        src3($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
    $a = new P();
    try {
        src4($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
    $a = new P();
    try {
        src5($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
    $a = new P();
    try {
        src6($a);
    } catch (TypeError $e) {
        echo "TypeError: ", $e->getMessage(), "\n";
    }
    var_dump($a->i);
}
function lifetimes(): void
{
    $o = new P();
    $r = &$o->i;
    $o = null;
    $r = "no source left";
    var_dump($r);
    $a = new P();
    $s = &$a->i;
    $c = clone $a;
    $s = 5;
    echo $c->i, $a->i, "\n";
    unset($a);
    $c = null;
    $s = "free";
    var_dump($s);
    $a = new Q();
    $b = new Q();
    $b->i = &$a->i;
    $q = &$b->i;
    unset($b);
    try {
        $q = "x";
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    $q = 4;
    echo $a->i, "\n";
}

function setStr(&$x): void
{
    $x = "str";
}

function bump(&$x): void
{
    $x++;
}

function setInt(int &$x): void
{
    $x = 40;
}

function byRefArgs(): void
{
    $o = new P();
    bump($o->i);
    setInt($o->i);
    bump($o->i);
    echo $o->i, "\n";
    setStr($o->s);
    echo $o->s, "\n";
    try {
        setStr($o->i);
    } catch (TypeError $e) {
        echo $e->getMessage(), "\n";
    }
    echo $o->i, "\n";
}

function loop(): void
{
    $m0 = memory_get_peak_usage();
    $sum = 0;
    for ($k = 0; $k < 200000; $k++) {
        $o = new P();
        $r = &$o->i;
        $r = (string)$k;
        $w = &$o->s;
        $w = $k;
        $o->n = &$o->i;
        $sum += $o->i + strlen($o->s);
        unset($r, $w);
    }
    echo $sum, "\n";
    echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grew\n";
}

basic();
scalars();
sources();
lifetimes();
byRefArgs();
loop();
