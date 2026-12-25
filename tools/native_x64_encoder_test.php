<?php

// Zend-hosted check of Compile\Native\X64\Encoder (+ the Mach-O writer, x86_64), cross-checked against the
// system assembler (`cc -arch x86_64 -c` of X64\AsmText's spelling, bytes read back with otool):
//   php -d xdebug.mode=off tools/native_x64_encoder_test.php
// 1. every fixed-size op over a spread of registers (low / REX, rsp / rbp / r12 / r13 bases, disp 0 / 8 / 32 bit,
//    imm8 / imm32) encodes to the assembler's bytes;
// 2. a hand-written program (calls, branches, rip-relative data, data relocations, movi widths) links through
//    the object writer and through AsmText, and both print the expected lines under Rosetta.

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});
require __DIR__ . '/lib/zend_shims.php';

use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\Target;
use Compile\Native\X64\AsmText;
use Compile\Native\X64\Encoder;
use Compile\Native\MachO\ObjectWriter;

Target::x64(true);

function i(string $op, array $r = [], int $imm = 0, string $sym = ''): Inst
{
    return new Inst($op, $r, $imm, $sym);
}

$regs = [0, 3, 4, 5, 6, 7, 8, 11, 12, 13, 15];
$xmm = [0, 3, 7, 8, 15];
$cross = [];
foreach (['mov', 'add', 'sub', 'and', 'or', 'xor', 'cmp', 'test', 'imul', 'cmov'] as $op) {
    foreach ($regs as $a) {
        foreach ([0, 5, 9, 13] as $b) {
            $cross[] = i($op, [$a, $b], $op === 'cmov' ? 15 : 0);
        }
    }
}
foreach (['addi', 'subi', 'andi', 'ori', 'xori', 'cmpi'] as $op) {
    foreach ([0, 4, 9] as $d) {
        foreach ([0, 1, -1, 127, -128, 128, 4095, -2147483648, 2147483647] as $k) {
            $cross[] = i($op, [$d], $k);
        }
    }
}
foreach ($regs as $d) {
    foreach (['shli', 'shri', 'sari', 'btc', 'btr'] as $op) {
        $cross[] = i($op, [$d], 63);
    }
    foreach (['shl', 'shr', 'sar', 'neg', 'not', 'imul1', 'mul1', 'idiv', 'push', 'pop', 'zero', 'calli'] as $op) {
        $cross[] = i($op, [$d]);
    }
    $cross[] = i('setcc', [$d], 4);
    $cross[] = i('setcc', [$d], 11);
    foreach ([0, 4, 6, 9] as $s) {
        $cross[] = i('movzxb', [$d, $s]);
    }
    foreach ([0, 4, 5, 12, 13, 15] as $base) {
        foreach ([0, 8, -16, 127, -128, 128, 4096, -40000] as $disp) {
            $cross[] = i('ld', [$d, $base], $disp);
            $cross[] = i('st', [$d, $base], $disp);
            $cross[] = i('lea', [$d, $base], $disp);
            $cross[] = i('ldb', [$d, $base], $disp);
            $cross[] = i('stb', [$d, $base], $disp);
        }
    }
    foreach ($xmm as $x) {
        $cross[] = i('cvtsi2sd', [$x, $d]);
        $cross[] = i('cvttsd2si', [$d, $x]);
        $cross[] = i('movq_xr', [$x, $d]);
        $cross[] = i('movq_rx', [$d, $x]);
        $cross[] = i('ldsd', [$x, $d], 24);
        $cross[] = i('stsd', [$x, $d], -300);
    }
    foreach ($xmm as $x) {
        $cross[] = i('pmovmskb', [$d, $x]);
        foreach ([0, 4, 5, 12, 13] as $base) {
            foreach ([0, 16, -16, 4096] as $disp) {
                $cross[] = i('movdqu_ld', [$x, $base], $disp);
                $cross[] = i('movdqu_st', [$x, $base], $disp);
            }
        }
    }
    foreach ([0, 4, 9, 13] as $s) {
        $cross[] = i('bsf', [$d, $s]);
    }
}
foreach ($xmm as $a) {
    foreach ($xmm as $b) {
        foreach (['movaps', 'addsd', 'subsd', 'mulsd', 'divsd', 'sqrtsd', 'ucomisd', 'xorpd'] as $op) {
            $cross[] = i($op, [$a, $b]);
        }
        $cross[] = i('roundsd', [$a, $b], 9);
        foreach (['pcmpeqb', 'pcmpgtb', 'pcmpeqd', 'pand', 'pandn', 'por', 'pxor', 'punpcklbw', 'punpcklwd', 'punpcklqdq', 'psubb', 'psadbw', 'pmaxub', 'pminub'] as $op) {
            $cross[] = i($op, [$a, $b]);
        }
        $cross[] = i('pshufd', [$a, $b], 0xB1);
        $cross[] = i('pshuflw', [$a, $b], 0x1B);
        $cross[] = i('pshufhw', [$a, $b], 0x1B);
        $cross[] = i('psrlwi', [$a], 8);
        $cross[] = i('psllwi', [$b], 8);
    }
}
$cross[] = i('cqo');
$cross[] = i('ud2');
$cross[] = i('ret');

$dir = \sys_get_temp_dir() . '/nbe_encx_' . \getmypid();
@\mkdir($dir, 0777, true);
$bad = 0;

/** __text bytes of an x86_64 object, as hex, read with otool. */
function textHex(string $obj): string
{
    \exec('otool -t ' . \escapeshellarg($obj), $ot);
    $have = '';
    foreach ($ot as $l) {
        if (\preg_match('/^[0-9a-f]{16}\s+(.*)$/', $l, $m) === 1) {
            $have .= \str_replace(' ', '', \trim($m[1]));
        }
    }
    return $have;
}

$want = \bin2hex((new Encoder())->encode(InstList::of($cross)));
\file_put_contents("$dir/x.s", AsmText::render(['f' => $cross], []));
\exec('cc -arch x86_64 -c ' . \escapeshellarg("$dir/x.s") . ' -o ' . \escapeshellarg("$dir/x.o") . ' 2>&1', $err, $rc);
$have = $rc === 0 ? textHex("$dir/x.o") : '';
if ($have !== $want) {
    // find the first differing instruction
    $enc = new Encoder();
    $off = 0;
    foreach ($cross as $in) {
        $h = \bin2hex($enc->encode(InstList::of([$in])));
        if (\substr($have, $off, \strlen($h)) !== $h) {
            echo "FAIL: encoder vs assembler at " . $in->op . ' [' . \implode(',', $in->r) . '] ' . $in->imm
                . "\n  enc $h\n  as  " . \substr($have, $off, \strlen($h) + 8) . "\n";
            break;
        }
        $off += \strlen($h);
    }
    echo \implode("\n", \array_slice($err, 0, 5)) . "\n";
    $bad++;
}
echo 'cross-checked ' . \count($cross) . " instructions\n";
@\unlink("$dir/x.s");
@\unlink("$dir/x.o");

// A program: print(v) = dprintf(1, fmt, v) through a C variadic call (al = 0), a callee through the data table.
$print = static fn(): array => [i('mov', [2, 7]), i('learip', [6], 0, 'fmt'), i('movi', [7], 1),
    i('movi', [0], 0), i('call', [], 0, 'dprintf')];
$main = [i('push', [3]), i('push', [12]), i('subi', [4], 8)];
$p = static function (array $code) use (&$main, $print): void {
    foreach ($code as $c) {
        $main[] = $c;
    }
    foreach ($print() as $c) {
        $main[] = $c;
    }
};
$p([i('movi', [7], 15)]);
$p([i('movi', [7], -7)]);
$p([i('movi', [7], 0x123456789ABCDEF0)]);
$p([i('movi', [7], 0xFFFFFFFF)]);
$p([i('movi', [3], 40), i('movi', [7], 2), i('call', [], 0, 'twice'), i('add', [0, 3]), i('mov', [7, 0])]);
$p([i('learip', [3], 0, 'tab'), i('ld', [11, 3], 0), i('movi', [7], 21), i('calli', [11]), i('mov', [7, 0])]);
$p([i('learip', [3], 0, 'tab'), i('ld', [7, 3], 16)]);
$p([i('learip', [3], 0, 'rw'), i('ld', [7, 3], 0), i('addi', [7], 5), i('st', [7, 3], 0)]);
$p([i('movi', [3], 3), i('zero', [12]), i('label', [], 0, '.Lloop'), i('add', [12, 3]), i('subi', [3], 1),
    i('jcc', [], 5, '.Lloop'), i('mov', [7, 12])]);
$p([i('movi', [0], -100), i('movi', [1], 7), i('cqo'), i('idiv', [1]), i('mov', [7, 0])]);
$p([i('movi', [0], 0x4004000000000000), i('movq_xr', [8, 0]), i('roundsd', [9, 8], 9), i('cvttsd2si', [7, 9])]);
$main[] = i('zero', [0]);
$main[] = i('addi', [4], 8);
$main[] = i('pop', [12]);
$main[] = i('pop', [3]);
$main[] = i('ret');
$twice = [i('lea', [0, 7], 0), i('add', [0, 0]), i('ret')];
$fns = ['main' => $main, 'twice' => $twice];
$cdata = ['fmt' => "%lld\n\0"];
$pdata = ['tab' => \pack('P', 0) . \str_repeat("\0", 8) . \pack('P', 99)];
$rdata = ['rw' => \pack('P', 100)];
$relocs = ['tab' => [0 => 'twice']];
$expected = \implode("\n", [15, -7, 0x123456789ABCDEF0, 0xFFFFFFFF, 44, 42, 99, 105, 6, -14, 2]) . "\n";

ObjectWriter::writeObject("$dir/t.o", $fns, $cdata, [], $pdata, $rdata, $relocs);
$lines = [];
\exec('cd ' . \escapeshellarg($dir) . ' && cc -arch x86_64 t.o -o t 2>&1 && ./t 2>&1 | head -c 4000', $lines);
$got = \implode("\n", $lines) . "\n";
\file_put_contents("$dir/ta.s", AsmText::render($fns, $cdata, [], $pdata, $rdata, $relocs));
$alines = [];
\exec('cd ' . \escapeshellarg($dir) . ' && cc -arch x86_64 ta.s -o ta 2>&1 && ./ta 2>&1 | head -c 4000', $alines);
$agot = \implode("\n", $alines) . "\n";
if ($got !== $expected) {
    echo "FAIL: object writer program\n--- got\n$got--- expected\n$expected";
    $bad++;
}
if ($agot !== $expected) {
    echo "FAIL: AsmText program\n--- got\n$agot";
    $bad++;
}
foreach (['t', 't.o', 'ta', 'ta.s'] as $f) {
    @\unlink("$dir/$f");
}
@\rmdir($dir);
echo $bad === 0 ? "PASS\n" : "FAIL\n";
exit($bad === 0 ? 0 : 1);
