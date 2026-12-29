<?php
// a mixed function that returns an object of one of several classes gives the caller a count of its own
final class Decl { public function __construct(public string $name) {} public function __destruct() { echo "~", $this->name, "\n"; } }
final class FDecl { public function __construct(public string $name) {} }
abstract class Stmt { public function __construct(public readonly string $kind) {} }
final class ClassStmt extends Stmt { public function __construct(public readonly Decl $decl) { parent::__construct('Class'); } }
final class FnStmt extends Stmt { public function __construct(public readonly FDecl $decl) { parent::__construct('Function'); } }
function g(Stmt $s): mixed { return $s->decl; }
function t(): void { $s = new ClassStmt(new Decl('x')); $q = new FnStmt(new FDecl('f')); $d = g($s); unset($d); echo "gone\n"; echo $s->decl->name, g($q)->name, "\n"; }
t();
