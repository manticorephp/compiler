<?php

/**
 * Zend-hosted native-backend driver: the 0.7 s edit loop for src/Compile/Native (no `bin/build`).
 *
 *   php -d error_reporting=0 tools/native_dev.php <file.php> <out> [--keep-o] [--x86_64] [--asm] [-g]
 *
 * --x86_64: the x86_64 backend, linked with `cc -arch x86_64` (Rosetta runs it). --asm: AsmText through `cc`.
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
$x64 = \in_array('--x86_64', $argv, true);
$asm = \in_array('--asm', $argv, true);
\Compile\Native\Debug::$full = \in_array("-g", $argv, true);
\Compile\Native\Target::x64($x64);

$sig = $root . '/lib/manticore_stdlib.o.sig';
if (\is_file($sig)) {
    $json = \file_get_contents($sig);
    if ($json !== false) {
        \Manticore\CompileArgs::$externDecls = \Manticore\Sig::declsFromJson($json);
        \Manticore\import_stdlib_types($json);
    }
}
\Manticore\CompileArgs::$files = [$file];
\Manticore\CompileArgs::$backend = 'native';
$src = [\file_get_contents($file)];
$paths = [$file];
$module = \Compile\Native\StdlibSource::frontEnd($src, $paths);
if ($module === null) {
    \fwrite(STDERR, "front end failed\n");
    exit(65);
}
$obj = $out . ($asm ? '.native.s' : '.native.o');
try {
    \Compile\Native\CrashTrace::$on = true;
    \Compile\Native\Program::$keepInsts = $asm;
    $prog = \Compile\Native\Program::build($module);
    $text = $prog->text ?? \Compile\Native\Text::encode($prog->functions);
    \Compile\Native\CrashTrace::finish($prog, $text, !$asm || !$x64);
    if ($asm) {
        \file_put_contents($obj, \Compile\Native\Target::asm($prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs));
    } else {
        \Compile\Native\MachO\ObjectWriter::writeObject($obj, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs, $prog->debug, $text);
    }
} catch (\RuntimeException $e) {
    \fwrite(STDERR, 'compile: native backend: ' . $e->getMessage() . "\n");
    exit(65);
}
$rc = 0;
\system('cc ' . ($x64 ? '-arch x86_64 ' : '') . \escapeshellarg($obj) . ($prog->libs === [] ? '' : ($x64 ? ' -l' . \implode(' -l', $prog->libs) : \Manticore\ffi_link_flags($prog->libs))) . \Manticore\weak_undef_flags($prog->weak) . ' -o ' . \escapeshellarg($out), $rc);
if (!$keep) {
    @\unlink($obj);
}
exit($rc);
