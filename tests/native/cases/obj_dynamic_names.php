<?php
// `$o->$name` reads and writes: declared typed slots (php's coercion), the bag of stdClass / dynamic classes,
// runtime names from loops and concatenation, cell receivers, and php's Error for an undefined name.
class Box
{
    public int $n = 5;
    public string $label = "init";
    public float $f = 1.5;
    public $any = null;
}
$o = new Box();
foreach (["n", "label", "f", "any"] as $p) {
    var_dump($o->$p);
}
$k = "n";
$o->$k = 42;
$k = "label";
$o->$k = "set" . $o->n;
$k = "f";
$o->$k = 3;
$k = "any";
$o->$k = [1, "two"];
var_dump($o);
$s = new stdClass;
for ($i = 0; $i < 3; $i++) {
    $name = "p" . $i;
    $s->$name = $i * 10;
}
$s->{"p" . 1} = "replaced";
foreach (["p0", "p1", "p2"] as $p) {
    echo $p, "=", $s->$p, "\n";
}
$objs = [new Box(), $s, json_decode('{"n":"json"}')];
foreach ($objs as $x) {
    $f = "n";
    if (isset($x->n) || $x instanceof stdClass) {
        echo get_class($x), " ", json_encode($x->$f ?? null), "\n";
    }
}
try {
    $m = "missing";
    echo $o->$m;
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
try {
    $m = "nope";
    echo $s->$m;
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
