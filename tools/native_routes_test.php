<?php
// Native routing registry (docs/design/native/stdlib.md §1): every helper Compile\Native\Routes names is a function
// the prelude or the stdlib defines, and every builtin it routes is lowered natively or has no PHP body of its own.
//   php -d xdebug.mode=off tools/native_routes_test.php
require __DIR__ . '/../src/Compile/Native/Routes.php';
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
require __DIR__ . '/../src/Lexer/TokenKind.php';
require __DIR__ . '/../src/Lexer/Token.php';
require __DIR__ . '/../src/Lexer/Lexer.php';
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
$bad = 0;
foreach (array_unique($names) as $h) {
    if (!isset($defined[strtolower($h)])) {
        echo "FAIL helper $h is defined nowhere\n";
        $bad++;
    }
}
echo $bad === 0 ? "native routes: OK\n" : "native routes: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
