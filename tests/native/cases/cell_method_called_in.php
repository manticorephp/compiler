<?php
class C {
    public function __construct(int $seed) {}
    public function m(int $x): int { return $x + 1; }
    public static function s(string $x): string { return $x; }
}
class D extends C { public function other(int $x): int { return $x + 2; } }
function want(string $msg, string $got): void { echo $got === $msg ? "ok" : "BAD: " . $got, "\n"; }
function run(mixed $v, bool $dd): void {
    $c = $dd ? new D(1) : new C(1);
    try { $c->m($v); } catch (TypeError $e) {
        want("C::m(): Argument #1 (\$x) must be of type int, string given, called in " . __FILE__ . " on line 11", $e->getMessage());
    }
    try { C::s($v); echo "no error\n"; } catch (TypeError $e) { echo "s error\n"; }
    try {
        $d = new C($v);
    } catch (TypeError $e) {
        want("C::__construct(): Argument #1 (\$seed) must be of type int, string given, called in " . __FILE__ . " on line 16", $e->getMessage());
    }
}
run("abc", false);
run("abc", true);
