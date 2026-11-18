<?php
class EC
{
    private int $x = 1;
    public static function ce(string $s): string { return "ce:" . $s; }
    public static function Up(string $s): string { return strtoupper($s); }
    private function f(): int { return 2; }
}
function g(mixed $cb): mixed { return $cb("v"); }
function mk(string $m): string { return "EC::" . $m; }
echo g(mk("ce")), " ", g(mk("UP")), " ", g(["ec", "up"]), "\n";
try {
    g("EC::nope");
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}


// a closure declared outside any class sees only public members
$h = function (EC $o): void {
    try { var_dump($o->x); } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { var_dump($o->f()); } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
};
$h(new EC());
