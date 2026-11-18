<?php

/**
 * Zend-hosted native-backend driver: the 0.7 s edit loop for src/Compile/Native (no `bin/build`).
 *
 *   php -d error_reporting=0 tools/native_dev.php <file.php> <out> [--keep-o]
 *
 * Runs the compiler's own sources under Zend: lower_module + Program::build + the Mach-O writer, then `cc`
 * (what `compile --backend=native` does), writing the binary `<out>`. The intermediate `<out>.native.o` is
 * deleted unless --keep-o. The stdlib `.sig` (lib/manticore_stdlib.o.sig, when built) and the prelude
 * (prelude/) come from this checkout. Only for programs the native backend takes: it links no stdlib.
 * `php` is the Zend host, not part of the output. NOT byte-identical to `bin/manticore compile --backend=native`
 * (about 1% more instructions, extra register moves, on the cases compared; the linker UUID differs anyway): the
 * code is equivalent, every tests/native case gives the same output; use `bin/build` before any gate or timing.
 */

$root = \dirname(__DIR__);
$srcBase = $root . '/src';
if (\getenv('MANTICORE_PRELUDE') === false) {
    \putenv('MANTICORE_PRELUDE=' . $root . '/prelude');
}
if (\getenv('MANTICORE_STDLIB') === false) {
    \putenv('MANTICORE_STDLIB=' . $root . '/src/Runtime');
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
if (!\function_exists('__float_bits')) {
    function __float_bits(float $f): int { return \unpack('q', \pack('d', $f))[1]; }
}

if ($argc < 3 || !\is_file($argv[1])) {
    \fwrite(STDERR, "usage: native_dev.php <file.php> <out> [--keep-o]\n");
    exit(64);
}
$file = $argv[1];
$out = $argv[2];
$keep = \in_array('--keep-o', $argv, true);

$sig = $root . '/lib/manticore_stdlib.o.sig';
if (\is_file($sig)) {
    $json = \file_get_contents($sig);
    if ($json !== false) {
        \Manticore\CompileArgs::$externDecls = \Manticore\Sig::declsFromJson($json);
        \Manticore\import_stdlib_types($json);
    }
}
\Manticore\CompileArgs::$files = [$file];
$src = [\file_get_contents($file)];
$paths = [$file];
$module = \Compile\Native\StdlibSource::frontEnd($src, $paths);
if ($module === null) {
    \fwrite(STDERR, "front end failed\n");
    exit(65);
}
$obj = $out . '.native.o';
try {
    $prog = \Compile\Native\Program::build($module);
    \Compile\Native\MachO\ObjectWriter::writeObject($obj, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs);
} catch (\RuntimeException $e) {
    \fwrite(STDERR, 'compile: native backend: ' . $e->getMessage() . "\n");
    exit(65);
}
$rc = 0;
\system('cc ' . \escapeshellarg($obj) . ' -o ' . \escapeshellarg($out), $rc);
if (!$keep) {
    @\unlink($obj);
}
exit($rc);
