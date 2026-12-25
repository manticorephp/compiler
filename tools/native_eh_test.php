<?php

// Zend-hosted check of the native exception plumbing (docs/design/native/exceptions.md steps 1-2): hand-built LIR with
// setexc / takeexc / chkexc is linked through Program::link, assembled by both emitters (our Mach-O writer and cc over
// AsmText), run, and compared on stdout / stderr / exit code; EhVerify's leaves / check / assert mode on the same shapes.
//   php -d xdebug.mode=off tools/native_eh_test.php        (needs arm64 macOS + cc)

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});
require __DIR__ . '/lib/zend_shims.php';

use Compile\Native\Arm64\AsmText;
use Compile\Native\EhVerify;
use Compile\Native\LirBuilder;
use Compile\Native\LirFunc;
use Compile\Native\Lower;
use Compile\Native\MachO\ObjectWriter;
use Compile\Native\Program;
use Compile\Native\Runtime;

const OUT_INT = Runtime::OUT_INT;

function thrower(): LirFunc
{
    $b = new LirBuilder('php_thrower');
    $b->setexc($b->k(1));
    $b->ret();
    return $b->f;
}

/** Calls `$callee`; an exception pending leaves through a bare `ret`. */
function propagator(string $name, string $callee): LirFunc
{
    $b = new LirBuilder($name);
    $pad = $b->block();
    $cont = $b->block();
    $b->call($callee, [], false);
    $b->chkexc($pad, $cont);
    $b->at($cont);
    $b->ret();
    $b->at($pad);
    $b->ret();
    return $b->f;
}

function catcher(): LirFunc
{
    $b = new LirBuilder('php_catcher');
    $land = $b->block();
    $cont = $b->block();
    $b->call('php_thrower', [], false);
    $b->chkexc($land, $cont);
    $b->at($cont);
    $b->ret();
    $b->at($land);
    $b->takeexc();
    $b->ret();
    return $b->f;
}

/** main: print 7, call `$callee` (checked), print 8. */
function main(string $callee, bool $checked = true): LirFunc
{
    $b = new LirBuilder(Lower::symbol('__main'));
    $b->call(OUT_INT, [$b->k(7)], false);
    $pad = $b->block();
    $cont = $b->block();
    $b->call($callee, [], false);
    if ($checked) {
        $b->chkexc($pad, $cont);
        $b->at($cont);
    }
    $b->call(OUT_INT, [$b->k(8)], false);
    $b->ret();
    $b->at($pad);
    $b->ret();
    return $b->f;
}

/** @return array{string, string, int} stdout, stderr, exit code */
function run(array $lirs, bool $asm, bool $assert = false, array $data = []): array
{
    Program::$keepInsts = true;
    $p = Program::link($lirs, new Runtime(), $data, $assert);
    $dir = \sys_get_temp_dir() . '/nbe_eh_' . \getmypid();
    @\mkdir($dir);
    $obj = $dir . ($asm ? '/t.s' : '/t.o');
    if ($asm) {
        \file_put_contents($obj, AsmText::render($p->functions, $p->data, $p->bss));
    } else {
        ObjectWriter::writeObject($obj, $p->functions, $p->data, $p->bss);
    }
    \exec('cc ' . \escapeshellarg($obj) . ' -o ' . \escapeshellarg($dir . '/t') . ' 2>&1', $o, $rc);
    if ($rc !== 0) {
        throw new \RuntimeException('link failed: ' . \implode("\n", $o));
    }
    $pr = \proc_open([$dir . '/t'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = \stream_get_contents($pipes[1]);
    $err = \stream_get_contents($pipes[2]);
    $st = \proc_close($pr);
    \array_map('unlink', \glob($dir . '/*'));
    @\rmdir($dir);
    return [$out, $err, $st];
}

$bad = 0;
function expect(string $what, bool $ok, string $detail = ''): void
{
    global $bad;
    if (!$ok) {
        $bad++;
        echo "FAIL $what $detail\n";
    }
}

$fns = fn() => [thrower(), propagator('php_mid', 'php_thrower'), catcher()];

$leaves = EhVerify::leaves(\array_merge($fns(), [main('php_mid')]));
expect('leaves thrower', $leaves['php_thrower'] === true);
expect('leaves propagator', $leaves['php_mid'] === true);
expect('leaves catcher (takeexc clears)', $leaves['php_catcher'] === false);
expect('leaves main (checked call + bare-ret pad)', $leaves[Lower::symbol('__main')] === true);

$threw = false;
try {
    EhVerify::check(\array_merge($fns(), [main('php_mid', false)]));
} catch (\RuntimeException $e) {
    $threw = \str_contains($e->getMessage(), 'php_mid') && \str_contains($e->getMessage(), 'without a chkexc');
}
expect('EhVerify rejects an unchecked call to a leaving function', $threw);
$threw = false;
try {
    EhVerify::check(\array_merge($fns(), [main('php_catcher', false)]));
} catch (\RuntimeException $e) {
    $threw = true;
}
expect('EhVerify accepts an unchecked call to a catching function', !$threw);

$uncaught = "PHP Fatal error:  Uncaught Exception: \n";
foreach ([false, true] as $asm) {
    $m = $asm ? 'asm' : 'obj';
    foreach ([false, true] as $assert) {
        $a = $assert ? '+assert' : '';
        [$o, $e, $rc] = run(\array_merge($fns(), [main('php_mid')]), $asm, $assert);
        expect("$m$a uncaught", $o === '7' && $e === $uncaught && $rc === 255, \json_encode([$o, $e, $rc]));
        [$o, $e, $rc] = run(\array_merge($fns(), [main('php_catcher', false)]), $asm, $assert);
        expect("$m$a caught", $o === '78' && $e === '' && $rc === 0, \json_encode([$o, $e, $rc]));
        [$o, $e, $rc] = run([main('php_nothing', false), (function () { $b = new LirBuilder('php_nothing'); $b->ret(); return $b->f; })()], $asm, $assert);
        expect("$m$a no exception", $o === '78' && $e === '' && $rc === 0, \json_encode([$o, $e, $rc]));
    }
    $lirs = \array_merge($fns(), [main('php_thrower', false)]);
    $ad = [];
    foreach ($lirs as $f) {
        EhVerify::assertNothrow($f, ['php_thrower' => false], $ad);
    }
    [$o, $e, $rc] = run($lirs, $asm, false, $ad);
    expect("$m assert trap", $o === '' && ($rc >= 128 || $rc === 5)
        && $e === "EH ASSERT: exception set after nothrow call to php_thrower\n", \json_encode([$o, $e, $rc]));
}

echo $bad === 0 ? "eh ok\n" : "eh FAIL: $bad\n";
exit($bad === 0 ? 0 : 1);
