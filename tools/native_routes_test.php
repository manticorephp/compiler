<?php
// Native routing registry (docs/design/native/stdlib.md §1): every helper Compile\Native\Routes names is a function
// the prelude or the stdlib defines, and every builtin it routes is lowered natively or has no PHP body of its own.
//   php -d xdebug.mode=off tools/native_routes_test.php
spl_autoload_register(static function (string $c): void {
    $f = __DIR__ . '/../src/' . str_replace('\\', '/', $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});
use Compile\Native\Routes;

$defined = [];
foreach ([__DIR__ . '/../prelude', __DIR__ . '/../src/Runtime'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (substr((string)$f, -4) === '.php' && preg_match_all('/^function\s+&?(\w+)\s*\(/m', (string)file_get_contents((string)$f), $m)) {
            foreach ($m[1] as $n) {
                $defined[strtolower($n)] = true;
            }
        }
    }
}
$names = array_values(Routes::ROUTES) + array_values(Routes::ARITY_ROUTES);
foreach (Routes::REACH as $hs) {
    $names = array_merge($names, $hs);
}
// the constructs: feed one token stream per construct through constructHelpers
foreach (['<?php $r = match ($x) { default => 1 };', '<?php try { f(); } finally { g(); }', '<?php $f(1);', '<?php f(...$a);',
          '<?php $f->bindTo($o);', '<?php $o->__invoke();'] as $src) {
    $toks = (new Lexer\Lexer())->scan($src);
    $n = count($toks);
    $any = false;
    for ($i = 0; $i < $n; $i++) {
        foreach (Routes::constructHelpers($toks, $i, $n) as $h) {
            $names[] = $h;
            $any = true;
        }
    }
    if (!$any) {
        echo "FAIL no helper for: $src\n";
        exit(1);
    }
}
// `) (` is a call of a computed callee, except after a cast (it turned the shadow stack on in every program with one)
foreach (['(int)($x + 1)' => false, '( string ) ($x)' => false, 'f((bool)($x))' => false, '-(FLOAT)($x)' => false, '($f)(1)' => true,
          'f(INT)(1)' => true, '$o->m(int)(1)' => true, '$a[0](int)(1)' => true, '(f())(1)' => true, '(foo)(1)' => true] as $e => $want) {
    $toks = (new Lexer\Lexer())->scan('<?php $r = ' . $e . ';');
    $got = false;
    foreach ($toks as $i => $_) {
        $got = $got || in_array('__nat_call_dyn', Routes::constructHelpers($toks, $i, count($toks)), true);
    }
    if ($got !== $want) {
        echo 'FAIL ', $e, $want ? ' does not demand' : ' demands', " the dynamic-call family\n";
        exit(1);
    }
}
// the shadow stack: a trace query, called or spelled as a literal, turns it on; a dynamic call alone does not
foreach (['$f(3)' => false, '$e->$m()' => false, "\$f = 'strlen'" => false, '$p . "backtrace"' => false, "'debug_' . \$x . 'backtrace'" => false, "'no getTrace here'" => false,
          "\$n === 'getTrace'" => false, "'getTrace' !== \$n" => false, "match (\$n) { 'getTrace' => 1 }" => false, "['getTrace' => 1]" => false,
          "\$a['getTrace']" => false, "in_array(\$n, ['strlen', 'debug_backtrace'], true)" => false, "'debug_backtrace' . 's'" => false, 'X::other()' => false,
          'parent::getTrace()' => true, 'self::getTraceAsString()' => true, 'E::getTrace()' => true, "run('x', 'debug_backtrace')" => true,
          "run('debug_' . 'backtrace')" => true, '"get" . "Trace"' => true, "run(P . 'backtrace')" => true, "run(\\P . 'backtrace')" => true, "run(K::GET . 'Trace')" => true,
          "run(self::GET . 'Trace')" => true, "run(D . 'Trace')" => true, "['bt' => P . 'backtrace']" => true, "\$n === 'get' . 'Trace'" => false,
          '$e->getTrace()' => true, '$e?->getTraceAsString()' => true, 'debug_backtrace()' => true, '\\debug_print_backtrace()' => true,
          "run('debug_backtrace')" => true, "['bt' => '\\debug_backtrace']" => true, "[\$e, 'gettrace']" => true, '$e->{"getTraceAsString"}()' => true] as $e => $want) {
    if ((new Compile\Mir\PreludeDemand(['<?php const P = \'debug_\'; define("D", "get"); class K { public const string GET = \'get\'; } $r = ' . $e . ';']))->queriesTrace() !== $want) {
        echo 'FAIL ', $e, $want ? ' does not turn' : ' turns', " the shadow stack on\n";
        exit(1);
    }
}
// the frames' objects: an imported alias, a folded string; not the compiler's own tables of names
foreach (['use function debug_backtrace as bt; bt();' => true, 'run("debug_" . "backtrace");' => true, 'debug_print_backtrace();' => false,
          (string)substr((string)file_get_contents(__DIR__ . '/../src/Compile/Mir/PreludeDemand.php'), 5) => false,
          (string)substr((string)file_get_contents(__DIR__ . '/../src/Compile/Mir/Passes/LowerFns.php'), 5) => false,
          (string)substr((string)file_get_contents(__DIR__ . '/../src/Compile/Mir/UndefinedFunctionScan.php'), 5) => false] as $e => $want) {
    if ((new Compile\Mir\PreludeDemand(['<?php ' . $e]))->queriesBacktrace() !== $want) {
        echo 'FAIL ', substr($e, 0, 80), $want ? ' records no' : ' records', " frame objects\n";
        exit(1);
    }
}
$bad = 0;
foreach (array_unique($names) as $h) {
    if (!isset($defined[strtolower($h)])) {
        echo "FAIL helper $h is defined nowhere\n";
        $bad++;
    }
}
// The other direction: a `__nat_*` helper the native lowering spells (src/Compile/Native/*.php) must be demanded, or a
// program that takes that lowering path fails to link under NBE_ROUNDS=1 (#905). Demanded = named in Routes (a table
// or a route) or reachable from one through the prelude bodies, or in a prelude file a construct pulls in whole.
$body = [];
foreach (array_merge(glob(__DIR__ . '/../prelude/*.php'), glob(__DIR__ . '/../prelude/native/*.php')) as $f) {
    foreach (preg_split('/^(?=function\s+&?\w+\s*\()/m', (string)file_get_contents($f)) as $part) {
        if (preg_match('/^function\s+&?(\w+)/', $part, $mm) && preg_match_all('/\b(__\w+)\s*\(/', $part, $c)) {
            $body[strtolower($mm[1])] = array_map('strtolower', $c[1]);
        }
    }
}
$seen = [];
$todo = array_map('strtolower', array_filter($names, 'is_string'));
$self = (string)file_get_contents(__DIR__ . '/../src/Compile/Native/Routes.php');
if (preg_match_all('/__nat_\w+/', $self, $m)) {
    $todo = array_merge($todo, array_map('strtolower', $m[0]));
}
while ($todo) {
    $n = array_pop($todo);
    if (!isset($seen[$n])) {
        $seen[$n] = true;
        foreach ($body[$n] ?? [] as $c) {
            $todo[] = $c;
        }
    }
}
// demanded whole: `yield` / `new Fiber` pull their file in (StdlibSource), the entry and the backtrace objects by their own roots
$wholeFile = ['generators.php' => true, 'fiber.php' => true];
$own = ['__nat_fib_run' => true, '__nat_bt_objs' => true];
$nat = [];
foreach (glob(__DIR__ . '/../prelude/native/*.php') as $f) {
    if (preg_match_all('/^function\s+&?(__nat_\w+)\s*\(/m', (string)file_get_contents($f), $m)) {
        foreach ($m[1] as $n) {
            $nat[strtolower($n)] = basename($f);
        }
    }
}
foreach (glob(__DIR__ . '/../src/Compile/Native/*.php') as $f) {
    if (basename($f) === 'Routes.php' || !preg_match_all('/[\'"](__nat_\w+)[\'"]/', (string)file_get_contents($f), $m)) {
        continue;
    }
    foreach (array_unique($m[1]) as $h) {
        $h = strtolower($h);
        if (isset($nat[$h]) && !isset($seen[$h]) && !isset($wholeFile[$nat[$h]]) && !isset($own[$h])) {
            echo "FAIL helper $h ({$nat[$h]}) is spelled by " . basename($f) . " but no Routes table demands it\n";
            $bad++;
        }
    }
}

echo $bad === 0 ? "native routes: OK\n" : "native routes: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
