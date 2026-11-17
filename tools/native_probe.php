<?php

/**
 * Zend-hosted driver for the native arm64 backend probe
 * (docs/design/native-backend.md).
 *
 *   MC_SRC=$PWD/src MC_SIG=…/lib/manticore_stdlib.o.sig MANTICORE_PRELUDE=$PWD/prelude \
 *   php -d memory_limit=2048M -d xdebug.mode=off -d error_reporting=0 \
 *     tools/native_probe.php prog.php -o prog [--obj] [--s]
 *
 * Default: .s text assembled by `cc`. --obj: MachO\ObjectWriter writes the .o.
 * --s: also keep prog.s. Per-phase wall time on stderr.
 */

$srcBase = \getenv('MC_SRC');
if (!\is_string($srcBase) || $srcBase === '') {
    \fwrite(STDERR, "MC_SRC must point at the compiler's src/ directory\n");
    exit(64);
}

\spl_autoload_register(function ($class) use ($srcBase) {
    $path = $srcBase . '/' . \str_replace('\\', '/', $class) . '.php';
    if (\file_exists($path)) {
        require $path;
        return;
    }
    if (\str_starts_with($class, 'Parser\\Ast\\')) {
        foreach (['Stmt.php', 'Expr.php'] as $umbrella) {
            $u = $srcBase . '/Parser/Ast/' . $umbrella;
            if (\is_file($u)) {
                require_once $u;
            }
        }
    }
    if (\str_starts_with($class, 'Compile\\Mir\\')) {
        require_once $srcBase . '/Compile/Mir/Nodes.php';
    }
});

require_once $srcBase . '/Manticore/Main.php';
if (!\function_exists('str_bytes')) {
    function str_bytes(string $s): int { return $s === '' ? 0 : 1; }
    function manticore_raw_str_bytes(string $s): int { return $s === '' ? 0 : 1; }
}

\Compile\Debug::initFromEnvironment();

$file = '';
$outPath = '';
$obj = false;
$keepS = false;
for ($i = 1; $i < $argc; $i++) {
    $a = $argv[$i];
    if ($a === '-o') {
        $outPath = $argv[++$i] ?? '';
    } elseif ($a === '--obj') {
        $obj = true;
    } elseif ($a === '--s') {
        $keepS = true;
    } else {
        $file = $a;
    }
}
if ($file === '' || $outPath === '' || !\is_file($file)) {
    \fwrite(STDERR, "usage: native_probe.php prog.php -o out [--obj] [--s]\n");
    exit(64);
}

$sig = \getenv('MC_SIG');
if (\is_string($sig) && $sig !== '' && \is_file($sig)) {
    $json = \file_get_contents($sig);
    if ($json !== false) {
        \Manticore\CompileArgs::$externDecls = \Manticore\Sig::declsFromJson($json);
        \Manticore\import_stdlib_types($json);
    }
}

/** @var array<string, float> $times */
$times = [];
$t = \hrtime(true);
$lap = static function (string $phase) use (&$t, &$times): void {
    $now = \hrtime(true);
    $times[$phase] = ($times[$phase] ?? 0.0) + ($now - $t) / 1e6;
    $t = $now;
};

\Manticore\CompileArgs::$files = [$file];
$src = [\file_get_contents($file)];
$module = \Manticore\lower_module($src);
if ($module === null) {
    \fwrite(STDERR, "compile error (MIR)\n");
    exit(70);
}
$lap('lower_module');

try {
    $fns = \Compile\Native\Lower::reachable($module);
    $lower = new \Compile\Native\Lower($fns);
    /** @var \Compile\Native\LirFunc[] $lirs */
    $lirs = [];
    foreach ($fns as $fd) {
        $lirs[] = $lower->lowerFunction($fd);
    }
    $lap('Lower');
    foreach (\explode(',', (string) \getenv('NBE_OFF')) as $off) {
        \Compile\Native\Optimize::$off[$off] = true;
        \Compile\Native\Arm64\Isel::$noLeaf = $off === 'leaf' || \Compile\Native\Arm64\Isel::$noLeaf;
    }
    foreach ($lirs as $lf) {
        \Compile\Native\Optimize::run($lf);
    }
    $lap('opt');
    /** @var \Compile\Native\LinearScan[] $allocs */
    $allocs = [];
    foreach ($lirs as $k => $lf) {
        $allocs[$k] = \getenv('NBE_LINEAR') === '1' ? \Compile\Native\LinearScan::run(\Compile\Native\Liveness::compute($lf)) : \Compile\Native\RangeScan::run($lf);
    }
    $lap('regalloc');
    $isel = new \Compile\Native\Arm64\Isel();
    /** @var array<string, \Compile\Native\Arm64\Inst[]> $functions */
    $functions = [];
    $count = 0;
    foreach ($lirs as $k => $lf) {
        $functions[$lf->symbol] = $isel->select($lf, $allocs[$k]);
    }
    $functions['main'] = \Compile\Native\Arm64\Isel::mainStub();
    foreach ($functions as $insts) {
        foreach ($insts as $in) {
            $count += $in->op === 'label' ? 0 : 1;
        }
    }
    $lap('isel');
} catch (\RuntimeException $e) {
    \fwrite(STDERR, $e->getMessage() . "\n");
    exit(65);
}

$base = $outPath . '.native';
if ($obj) {
    \Compile\Native\MachO\ObjectWriter::writeObject($base . '.o', $functions, $lower->cstrings);
    $lap('emit');
    $cmd = 'cc ' . \escapeshellarg($base . '.o') . ' -o ' . \escapeshellarg($outPath);
} else {
    \file_put_contents($base . '.s', \Compile\Native\Arm64\AsmText::render($functions, $lower->cstrings));
    $lap('emit');
    $cmd = 'cc ' . \escapeshellarg($base . '.s') . ' -o ' . \escapeshellarg($outPath);
}
if ($keepS) {
    \file_put_contents($outPath . '.s', \Compile\Native\Arm64\AsmText::render($functions, $lower->cstrings));
    $t = \hrtime(true);
}
\exec($cmd . ' 2>&1', $ccOut, $rc);
$lap('cc');
@\unlink($base . '.o');
@\unlink($base . '.s');
if ($rc !== 0) {
    \fwrite(STDERR, \implode("\n", \array_slice($ccOut, 0, 20)) . "\n");
    exit(1);
}
$line = 'native_probe: ' . \count($functions) . ' fns, ' . $count . ' insts;';
foreach ($times as $phase => $ms) {
    $line .= ' ' . $phase . '=' . \sprintf('%.1f', $ms) . 'ms';
}
\fwrite(STDERR, $line . "\n");
