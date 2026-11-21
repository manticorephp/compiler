<?php
// @nbe-openssl
// ReflectionMethod::invokeArgs with by-reference parameters: a [&$x] element binds the caller's variable; a plain
// value element is a copy (php warns; not tested).
class C {
    public function inc(int &$x, int $by = 1): int { $x += $by; return $x; }
    public static function app(array &$a, string $v): void { $a[] = $v; }
    public function setc(&$c): void { $c = "set"; }
}
$m = new ReflectionMethod('C', 'inc');
$n = 5;
echo $m->invokeArgs(new C, [&$n, 10]), "|$n\n";
$list = ['a'];
(new ReflectionMethod('C', 'app'))->invokeArgs(null, [&$list, 'b']);
echo implode(",", $list), "\n";
$v = 1;
(new ReflectionMethod('C', 'setc'))->invokeArgs(new C, [&$v]);
var_dump($v);
