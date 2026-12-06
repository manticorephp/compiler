<?php
// `['Closure', 'fromCallable']` called as a run-time callable (a DI factory).
class Svc { public function hello(string $n): string { return "hi $n"; } }
function build(array|string $factory, array $args) { return $factory(...$args); }
$c = build(['Closure', 'fromCallable'], [[new Svc, 'hello']]);
echo $c('a'), "\n";
$e = build([\Closure::class, 'fromCallable'], [fn(int $x) => $x + 1]);
echo $e(1), get_class($e), "\n";
$f = Closure::fromCallable("strtoupper"); echo $f("z"), "
";
