<?php

// Zend-hosted check of immediates and offsets the optimizer never produces but hand-written LIR can: `addi` / `subi` / `andi` /
// `orri` / `eori` / compare immediates / `ld` `st` `ldf` `stf` offsets far past what one instruction encodes (arm64 materializes
// them in a temporary, x86_64 past 32 bits), a negative `adr` addend, and out-of-range shift amounts, which both targets refuse.
//   php -d xdebug.mode=off tools/native_imm_test.php [--x86_64]      (arm64 macOS + cc; x86_64 runs under Rosetta)

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});
require __DIR__ . '/lib/zend_shims.php';

use Compile\Native\Arm64\AsmText;
use Compile\Native\LirBuilder;
use Compile\Native\LirOp;
use Compile\Native\Lower;
use Compile\Native\MachO\ObjectWriter;
use Compile\Native\Optimize;
use Compile\Native\Program;
use Compile\Native\Runtime;
use Compile\Native\Target;

$x64 = \in_array('--x86_64', $argv, true);
Target::x64($x64);
// the optimizer would fold every constant here into forms that fit: keep the operations as written
Optimize::$off = ['inline' => true, 'local' => true, 'gcse' => true, 'sink' => true, 'retarget' => true, 'licm' => true];

function show(LirBuilder $b, int $v): void
{
    $b->call(Runtime::OUT_INT, [$v], false);
    $b->call(Runtime::OUT, [$b->adr('comma'), $b->k(1)], false);
}

function un(LirBuilder $b, string $op, int $a, int $imm): int
{
    $d = $b->f->newVreg();
    $b->emit(new LirOp($op, $d, [$a], $imm, true));
    return $d;
}

function cmp(LirBuilder $b, string $op, string $cond, int $a, int $imm): int
{
    $d = $b->f->newVreg();
    $b->emit(new LirOp($op, $d, [$a], $imm, true, '', $cond));
    return $d;
}

function body(): array
{
    $want = [];
    $b = new LirBuilder(Lower::symbol('__main'));
    $five = $b->k(5);
    foreach ([['addi', 100000], ['addi', 5000000000], ['subi', 4096], ['subi', 4294967296], ['addi', 4095], ['addi', 4096]] as [$op, $k]) {
        show($b, un($b, $op, $five, $k));
        $want[] = $op === 'addi' ? 5 + $k : 5 - $k;
    }
    $m = $b->k(0xFFFFFF);
    show($b, un($b, 'andi', $m, 0x123456));
    $want[] = 0xFFFFFF & 0x123456;
    show($b, un($b, 'orri', $five, 0x10001));
    $want[] = 5 | 0x10001;
    show($b, un($b, 'eori', $m, 0x5A5A5A));
    $want[] = 0xFFFFFF ^ 0x5A5A5A;
    show($b, un($b, 'andi', $m, 0));
    $want[] = 0;
    foreach ([['lt', 100000], ['gt', -100000], ['eq', 5], ['lt', 5000000000], ['ge', -5000000000]] as [$c, $k]) {
        show($b, cmp($b, 'cset', $c, $five, $k));
        $want[] = ['lt' => 5 < $k, 'gt' => 5 > $k, 'eq' => 5 === $k, 'ge' => 5 >= $k][$c] ? 1 : 0;
        $t = $b->block();
        $f = $b->block();
        $j = $b->block();
        $r = $b->k(0);
        $b->emit(new LirOp('cbr', -1, [$five], $k, true, '', $c, $t->id, $f->id));
        $b->at($t);
        $b->mov($r, $b->k(1));
        $b->br($j);
        $b->at($f);
        $b->br($j);
        $b->at($j);
        show($b, $r);
        $want[] = ['lt' => 5 < $k, 'gt' => 5 > $k, 'eq' => 5 === $k, 'ge' => 5 >= $k][$c] ? 1 : 0;
    }
    // memory: far, unaligned and negative offsets
    $buf = $b->call('calloc', [$b->k(1), $b->k(400000)]);
    $mid = $b->addi($buf, 0);
    $b->emit(new LirOp('add', $mid, [$buf, $b->k(200000)]));
    foreach ([70000, 100003, 33000, 4000, -1000, -150000, 7, -7] as $off) {
        $v = $b->k(1000 + $off);
        $b->emit(new LirOp('st', -1, [$v, $mid], $off));
        $d = $b->f->newVreg();
        $b->emit(new LirOp('ld', $d, [$mid], $off));
        show($b, $d);
        $want[] = 1000 + $off;
    }
    foreach ([69999, 100000, -40, -90000, 16] as $off) {
        $fv = $b->f->newFvreg();
        $b->emit(new LirOp('i2f', $fv, [$b->k(3 + $off)]));
        $b->emit(new LirOp('stf', -1, [$fv, $mid], $off));
        $g = $b->f->newFvreg();
        $b->emit(new LirOp('ldf', $g, [$mid], $off));
        $i = $b->f->newVreg();
        $b->emit(new LirOp('f2i', $i, [$g]));
        show($b, $i);
        $want[] = 3 + $off;
    }
    // adr with a negative and a large addend: the distance between two addresses of one symbol
    foreach ([[8, -8, 16], [100000, -100000, 200000], [4096, -1, 4097], [-4097, 0, -4097]] as [$hi, $lo, $dist]) {
        $x = $b->adr('blob', $hi);
        $y = $b->adr('blob', $lo);
        $d = $b->f->newVreg();
        $b->emit(new LirOp('sub', $d, [$x, $y]));
        show($b, $d);
        $want[] = $dist;
    }
    $b->ret();
    return [$b->f, $want];
}

function runOnce(array $lirs, bool $asm, bool $x64): string
{
    Program::$keepInsts = true;
    $p = Program::link($lirs, new Runtime(), ['blob' => \str_repeat("\0", 16), 'comma' => ',']);
    $dir = \sys_get_temp_dir() . '/nbe_imm_' . \getmypid();
    @\mkdir($dir);
    $obj = $dir . ($asm ? '/t.s' : '/t.o');
    if ($asm) {
        \file_put_contents($obj, Target::asm($p->functions, $p->data, $p->bss, [], [], []));
    } else {
        ObjectWriter::writeObject($obj, $p->functions, $p->data, $p->bss);
    }
    \exec('cc ' . ($x64 ? '-arch x86_64 ' : '') . \escapeshellarg($obj) . ' -o ' . \escapeshellarg($dir . '/t') . ' 2>&1', $o, $rc);
    $out = $rc === 0 ? (string)\shell_exec(\escapeshellarg($dir . '/t')) : 'link failed: ' . \implode("\n", $o);
    \array_map('unlink', \glob($dir . '/*'));
    @\rmdir($dir);
    return $out;
}

$bad = 0;
[$f, $want] = body();
$expected = \implode(',', $want);
foreach ([false, true] as $asm) {
    [$f, ] = body();
    $got = \rtrim(runOnce([$f], $asm, $x64), ',');
    if ($got !== $expected) {
        $bad++;
        $g = \explode(',', $got);
        foreach ($want as $i => $w) {
            if (($g[$i] ?? null) !== (string)$w) {
                echo 'FAIL ' . ($asm ? 'asm' : 'object') . ' line ' . $i . ': got ' . ($g[$i] ?? 'nothing') . ' want ' . $w . "\n";
                break;
            }
        }
    }
}

// out-of-range shifts: refused by both targets, at LIR selection or encoding, naming the function
foreach (['lsli', 'lsri', 'asri'] as $op) {
    foreach ([64, -1] as $k) {
        $b = new LirBuilder(Lower::symbol('__main'));
        show($b, un($b, $op, $b->k(1), $k));
        $b->ret();
        $threw = false;
        try {
            Program::$keepInsts = true;
            $p = Program::link([$b->f], new Runtime(), []);
            $dir = \sys_get_temp_dir() . '/nbe_imm_' . \getmypid();
            @\mkdir($dir);
            ObjectWriter::writeObject($dir . '/s.o', $p->functions, $p->data, $p->bss);
            @\unlink($dir . '/s.o');
            @\rmdir($dir);
        } catch (\LogicException $e) {
            $threw = \str_contains($e->getMessage(), 'shift out of range') && \str_contains($e->getMessage(), 'op `');
        }
        if (!$threw) {
            $bad++;
            echo "FAIL $op $k not refused\n";
        }
    }
}
echo $bad === 0 ? "PASS\n" : "FAIL\n";
exit($bad === 0 ? 0 : 1);
