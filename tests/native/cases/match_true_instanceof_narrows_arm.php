<?php
class T { public function m(int $a, string $b = 'x'): void {} public int $p = 1; }
function ctx(\Reflector $r): ?string {
    $c = match (true) {
        $r instanceof \ReflectionClass => $r,
        $r instanceof \ReflectionMethod => $r->getDeclaringClass(),
        $r instanceof \ReflectionProperty => $r->getDeclaringClass(),
        $r instanceof \ReflectionParameter => $r->getDeclaringClass(),
        $r instanceof \ReflectionFunctionAbstract => $r->getClosureScopeClass(),
        default => null,
    };
    return $c?->getName();
}
$m = new ReflectionMethod('T', 'm');
echo ctx($m), ctx(new ReflectionProperty('T', 'p')), ctx($m->getParameters()[0]), ctx(new ReflectionClass('T')), "\n";
