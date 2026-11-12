<?php
// php's fake-closure `==`: first-class callables / Closure::fromCallable of the same function and receiver are equal; real closures only to themselves.
// Symfony's ContextListener adds `$this->onKernelResponse(...)` to kernel.response per request and removes a fresh one: a long-running server's listener list grows by one each request.
final class L
{
    public function on(): void {}
    public function other(): void {}
}

$a = new L();
$b = new L();
$x = $a->other(...);
var_dump($x == $a->other(...));
var_dump($x === $a->other(...));
var_dump($x == $a->on(...));
var_dump($x == $b->other(...));
var_dump($x == [$a, 'other']);
var_dump(strlen(...) == strlen(...));
var_dump(Closure::fromCallable([$a, 'other']) == $x);
$f = function () {};
$g = $f;
var_dump($f == $g, $f == function () {});

$listeners = [[$b, 'on'], $a->other(...)];
$listeners = array_values(array_filter($listeners, fn ($v) => !($v == $a->other(...))));
echo count($listeners), "\n";

// A closure in a mixed / cell slot.
function cellOf(mixed $v): mixed { return $v; }
var_dump(cellOf($a->other(...)) == cellOf($a->other(...)));
var_dump(cellOf($a->other(...)) != $a->on(...));

final class S
{
    public static function sm(): int { return 1; }
    public static function sn(): int { return 2; }
    public function self(): \Closure { return $this->on(...); }
    public function on(): void {}
}
class P { public static function ps(): int { return 3; } }
class Q extends P {}
var_dump(S::sm(...) == S::sm(...));
var_dump(S::sm(...) == S::sn(...));
var_dump(Closure::fromCallable('S::sm') == S::sm(...));
var_dump(Closure::fromCallable(['S', 'sm']) == S::sm(...));
var_dump(P::ps(...) == Q::ps(...));
$s = new S();
var_dump($s->self() == $s->self(), $s->self() == $s->on(...), $s->self() == (new S())->self());

// in_array / array_search, non-strict and strict.
$list = [[$b, 'on'], $a->on(...), $a->other(...)];
var_dump(in_array($a->other(...), $list));
var_dump(in_array($a->other(...), $list, true));
var_dump(array_search($a->other(...), $list));
var_dump(in_array($b->other(...), $list));

// A real closure never equals another closure object, bound or not.
$h = function () { return 1; };
$bound = Closure::bind($h, $a, L::class);
var_dump($h == $bound, $bound == $bound);
var_dump((fn () => 1) == (fn () => 1));
$cn = 'S';
var_dump(Closure::fromCallable([$cn, 'sn'])());

// A `Closure` / `callable` typed slot.
function id(Closure $c): Closure { return $c; }
var_dump(id($a->other(...)) == $x, id($a->on(...)) == $x, id($x) != id($a->other(...)));
function cc(callable $c, callable $d): bool { return $c == $d; }
var_dump(cc('strlen', 'strlen'), cc([$a, 'on'], [$a, 'on']), cc([$a, 'on'], $a->on(...)));
