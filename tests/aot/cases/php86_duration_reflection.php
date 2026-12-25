<?php
// PHP 8.6: Duration reflection and DateTimeImmutable tentative static return types
$r = new ReflectionClass(Time\Duration::class);
var_dump($r->isFinal(), $r->getInterfaceNames(), $r->isInternal());
foreach ($r->getMethods() as $m) {
    echo $m->getName(), '(', implode(', ', array_map(fn($p) => $p->getType() . ' $' . $p->getName(), $m->getParameters())), ') ',
        var_export($m->isStatic(), true), ' ', $m->getReturnType()?->__toString() ?? '-', "\n";
}
foreach ($r->getProperties() as $p) { echo $p->getType(), ' $', $p->getName(), "\n"; }
$r = new ReflectionClass(Time\TimeException::class);
var_dump($r->isFinal(), $r->getParentClass()->getName());

foreach ([DateTimeImmutable::class, DateTime::class] as $c) {
    foreach (['modify', 'add', 'sub', 'setTimezone', 'setTime', 'setDate', 'setISODate', 'setTimestamp', 'setMicrosecond', 'createFromInterface', '__set_state'] as $name) {
        $m = new ReflectionMethod($c, $name);
        echo "$c::$name ", var_export($m->hasReturnType(), true), var_export($m->hasTentativeReturnType(), true),
            ' r=', $m->getReturnType()?->__toString() ?? '-',
            ' t=', $m->getTentativeReturnType()?->__toString() ?? '-', "\n";
    }
}

class My extends DateTimeImmutable {}
$x = My::__set_state(['date' => '2026-01-02 03:04:05.000000', 'timezone_type' => 3, 'timezone' => 'UTC']);
echo get_class($x), ' ', get_class($x->modify('+1 day')), ' ', $x->format('c'), "\n";
