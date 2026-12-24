<?php
namespace N\M {
const X = true;
const Y = [1,'a'=>false];
#[\Deprecated] const D = 1.5;
}
namespace {
define('G', null);
const H = "s";
define('Ns\Def', false);
foreach (['N\M\X','\N\M\Y','n\m\X','N\M\x','N\M\D','G','H','Ns\Def','PHP_EOL','\PHP_INT_MAX','E_STRICT','true','NULL','M_PI','nope','N\nope', 'N\M\PHP_EOL', 'A::B'] as $n) {
  try { $r = new ReflectionConstant($n); var_dump($r->getName(), $r->getShortName(), $r->getNamespaceName(), $r->inNamespace(), $r->isDeprecated(), $r->getValue()); echo $r; echo $r->name, "\n"; }
  catch (\Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
class K { const T = true; public const F = false; protected const P = [1]; private const Q = 1.0; final public const N = null; const S = "x"; public const int I = 3; }
foreach (['T','F','P','Q','N','S','I'] as $c) echo new ReflectionClassConstant('K', $c);
}
namespace {
class P { protected const A = 1; final public const B = 2; private const C = 3; public const D = 4; }
class Q extends P {}
foreach ([['Q','A'],['Q','B'],['P','C'],['P','D']] as [$c,$n]) {
  $r = new ReflectionClassConstant($c, $n);
  var_dump($r->isPublic(), $r->isProtected(), $r->isPrivate(), $r->isFinal(), $r->getModifiers());
}
}
