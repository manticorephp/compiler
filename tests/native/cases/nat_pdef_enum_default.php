<?php
// @nbe-openssl
// A reflection call that omits an enum-typed parameter gets the case as its default (the default factory boxed the case singleton).
enum Mode: string { case Fast = 'fast'; case Slow = 'slow'; }
class Svc {
    public function run(int $a, Mode $m = Mode::Slow, ?Mode $n = null): string { return "$a {$m->value} " . ($n?->value ?? '-'); }
}
$rm = new ReflectionMethod(Svc::class, 'run');
echo $rm->invoke(new Svc(), 1), "\n";
echo $rm->invoke(new Svc(), 2, Mode::Fast), "\n";
echo $rm->invokeArgs(new Svc(), [3, Mode::Fast, Mode::Slow]), "\n";
