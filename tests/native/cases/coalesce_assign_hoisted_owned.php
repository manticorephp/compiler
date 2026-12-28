<?php
// `$slot[$k] ??= f() + g()` keeps its own reference to the value it hands out
class V { public function __construct(public string $n) {} }
function m($k): mixed { return ['m' . $k => 'm' . $k]; }
function s($k): mixed { return 'm' . $k; }
class C {
    private static array $h = [];
    /** @var array<string, array<string, string>> */ private static array $t = [];
    /** @var array<string, string> */ private static array $s = [];
    /** @var array<string, V> */ private static array $o = [];
    private array $p = []; private $q = null; private static ?array $w = null;
    public static function h($k) { $x = self::$h[$k] ??= [$k => $k] + m($k); $r = []; foreach ($x as $k) { $r[] = $k; } return $r; }
    public static function t(string $k): array { $x = self::$t[$k] ??= [$k => 'v' . $k] + ['z' . $k => strrev($k)]; $r = []; foreach ($x as $j) { $r[] = $j; } return $r; }
    public static function s(string $k): string { $x = self::$s[$k] ??= 'a' . $k . s($k); return strrev($x); }
    public static function o(string $k): string { $x = self::$o[$k] ??= new V('n' . $k . s($k)); return $x->n; }
    public static function r(string $k) { return self::$h['r' . $k] ??= [$k => $k] + m($k); }
    public static function drop(string $k): void { self::$h['d' . $k] ??= [$k => $k] + m($k); }
    public function p(string $k) { $x = $this->p[$k] ??= [$k => $k] + m($k); return count($x) . implode(',', $x); }
    public function q(string $k) { $x = $this->q ??= [$k => $k] + m($k); return implode(',', $x); }
    public static function w(string $k) { $x = self::$w ??= [$k => $k] + m($k); return implode(',', $x); }
}
$c = new C;
for ($i = 0; $i < 4; $i++) {
    foreach (['pp', 'b' . 1, 'q'] as $k) {
        C::drop($k);
        echo json_encode([C::h($k), C::t($k), C::s($k), C::o($k), C::r($k), $c->p($k), $c->q($k), C::w($k)]), "\n";
    }
}
for ($i = 0, $m0 = 0; $i < 60000; $i++) {
    $c = new C; $k = 'k' . ($i % 3); $c->p($k); $c->q($k); C::h($k); C::r($k);
    if ($i === 5000) { $m0 = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat\n" : "grew\n";
