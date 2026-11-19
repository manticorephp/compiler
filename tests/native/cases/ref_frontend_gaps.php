<?php
// Front-end typing gaps behind by-ref params: a closure's `array &$l` reached
// only through a spread (and a direct invoke), and `?array &$out = null`
// params whose call sites omit the argument (function, static, method, ctor).

$push = function (array &$l, int $v): void { $l[] = $v; };
$xs = [1];
$args = [&$xs, 5];
$push(...$args);
var_dump($xs);
$ys = ['a'];
$push($ys, 7);
var_dump($ys);

$tag = function (array &$m): void { $m['n'] = count($m); };
$box = ['k' => 'v'];
$bargs = [&$box];
$tag(...$bargs);
var_dump($box);

final class Tok { public function __construct(public string $n) {} public function __destruct() { echo "dtor ", $this->n, "\n"; } }
function fill(string $n, ?array &$out = null): bool { $out = [new Tok($n)]; return true; }
final class Wrap {
    public static function fill(string $n, ?array &$out = null): bool { $out = [new Tok($n)]; return true; }
    public function fillM(string $n, ?array &$out = null): bool { $out = [new Tok($n)]; return true; }
    public function __construct(?array &$x = null) { $x = [1]; }
}
echo fill('f') ? "yes\n" : "no\n";
echo Wrap::fill('s') ? "yes\n" : "no\n";
$w = new Wrap();
echo $w->fillM('m') ? "yes\n" : "no\n";
echo "omitted done\n";

final class Preg {
    public static function match(string $re, string $s, ?array &$m = null): bool { return preg_match($re, $s, $m) === 1; }
}
var_dump(Preg::match('/^(\d+)$/', '42'));
var_dump(Preg::match('/^(\d+)$/', '43', $got), $got);
new Wrap($made);
var_dump($made);

for ($i = 0; $i < 3; $i++) { Wrap::fill('loop' . $i); }
echo "end\n";
