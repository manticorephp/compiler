<?php
final class Span { public function __construct(public int $a) {} }
final class FDecl { public function __construct(public string $name, public Span $span) {} }
final class CDecl { public int $flags = 3; public function __construct(public Span $span, public string $name) {} }
final class St { public function __construct(public FDecl|CDecl $decl) {} }
function f(St $s): string { return $s->decl->name . $s->decl->span->a; }
echo f(new St(new FDecl('f', new Span(1)))), f(new St(new CDecl(new Span(2), 'c'))), "\n";
