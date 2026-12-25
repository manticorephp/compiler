<?php

// Zend-hosted check of Compile\Native\Arm64\Encoder + MachO\ObjectWriter:
//   php -d xdebug.mode=off tools/native_probe_encoder_test.php

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});
require __DIR__ . '/lib/zend_shims.php';

use Compile\Native\Arm64\Encoder;
use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\MachO\ObjectWriter;

const SP = 31;
const LT = 11;
const NE = 1;
const GE = 10;

function i(string $op, array $r = [], int $imm = 0, string $sym = ''): Inst
{
    return new Inst($op, $r, $imm, $sym);
}

/** @return Inst[] */
function prn(int $reg): array
{
    return [
        i('str', [$reg, SP], 0),
        i('adrp', [0], 0, 'fmt'),
        i('addpo', [0, 0], 0, 'fmt'),
        i('bl', [], 0, 'printf'),
    ];
}

$main = [
    i('stp_pre', [29, 30, SP], -48),
    i('stp', [19, 20, SP], 16),
    i('stp', [21, 22, SP], 32),
    i('movsp', [29, SP]),
    i('subi', [SP, SP], 16),
    // sum 5..1 -> 15
    i('movz', [19], 0),
    i('movz', [20], 5),
    i('label', [], 0, '.L1'),
    i('cbz', [20], 0, '.L2'),
    i('add', [19, 19, 20]),
    i('subi', [20, 20], 1),
    i('b', [], 0, '.L1'),
    i('label', [], 0, '.L2'),
    ...prn(19),
    // negative constant -7
    i('movn', [9], 6),
    ...prn(9),
    // 64-bit constant 0x123456789ABCDEF0
    i('movz', [9], 0xDEF0),
    i('movk', [9], 0x9ABC | (1 << 16)),
    i('movk', [9], 0x5678 | (2 << 16)),
    i('movk', [9], 0x1234 | (3 << 16)),
    ...prn(9),
    // 100 / 7 and 100 % 7 via sdiv + msub
    i('movz', [21], 100),
    i('movz', [22], 7),
    i('sdiv', [9, 21, 22]),
    ...prn(9),
    i('sdiv', [9, 21, 22]),
    i('msub', [10, 9, 22, 21]),
    ...prn(10),
    // call twice(21) = 42
    i('movz', [0], 21),
    i('bl', [], 0, 'twice'),
    i('mov', [9, 0]),
    ...prn(9),
    // cset: 3 < 5 -> 1 ; cmpi/bcond skip over brk
    i('movz', [21], 3),
    i('movz', [22], 5),
    i('cmp', [21, 22]),
    i('cset', [19], LT),
    ...prn(19),
    // csel, both ways: 3 < 5 -> 3, then 5
    i('cmp', [21, 22]),
    i('csel', [19, 21, 22], LT),
    ...prn(19),
    i('cmp', [22, 21]),
    i('csel', [19, 21, 22], LT),
    ...prn(19),
    i('cmpi', [21], 3),
    i('bcond', [], NE, '.L3'),
    i('cset', [19], NE),
    ...prn(19),
    i('label', [], 0, '.L3'),
    i('movz', [19], 1),
    i('cbnz', [19], 0, '.L4'),
    i('brk', [], 1),
    i('label', [], 0, '.L4'),
    // bit ops: 12&10=8 12|10=14 12^10=6 1<<10=1024 -1024>>3=-128
    i('movz', [21], 12),
    i('movz', [22], 10),
    i('and', [11, 21, 22]),
    ...prn(11),
    i('orr', [11, 21, 22]),
    ...prn(11),
    i('eor', [11, 21, 22]),
    ...prn(11),
    i('movz', [11], 1),
    i('lslv', [11, 11, 22]),
    ...prn(11),
    i('movn', [11], 1023),
    i('movz', [12], 3),
    i('asrv', [11, 11, 12]),
    ...prn(11),
    // mul, spill slots: stur/ldur [x29,#-8], str/ldr [sp,#8]
    i('movz', [21], 6),
    i('movz', [22], 7),
    i('mul', [11, 21, 22]),
    i('stur', [11, 29], -8),
    i('str', [11, SP], 8),
    i('ldur', [12, 29], -8),
    i('ldr', [13, SP], 8),
    i('add', [12, 12, 13]),
    ...prn(12),
    // lsli 1<<10, lsri -1>>>60, asri -1024>>3, smulh 2^62*4>>64, cmni -5+5==0
    i('movz', [11], 1),
    i('lsli', [12, 11], 10),
    ...prn(12),
    i('movn', [11], 0),
    i('lsri', [12, 11], 60),
    ...prn(12),
    i('movn', [11], 1023),
    i('asri', [12, 11], 3),
    ...prn(12),
    i('movz', [11], 0x4000 | (3 << 16)),
    i('movz', [12], 4),
    i('smulh', [13, 11, 12]),
    ...prn(13),
    i('movn', [11], 4),
    i('cmni', [11], 5),
    i('cset', [13], 0),
    ...prn(13),
    i('addi', [9, 21], 4095),
    ...prn(9),
    // __DATA,__const pointer table: blr through tab[0] (twice(21) = 42), tab[16] = 7,
    // tab[8] == &fmt; __DATA,__data word 100 += 5
    i('adrp', [19], 0, 'tab'),
    i('addpo', [19, 19], 0, 'tab'),
    i('ldr', [9, 19], 0),
    i('movz', [0], 21),
    i('blr', [9]),
    i('mov', [9, 0]),
    ...prn(9),
    i('ldr', [9, 19], 16),
    ...prn(9),
    i('ldr', [9, 19], 8),
    i('adrp', [10], 0, 'fmt'),
    i('addpo', [10, 10], 0, 'fmt'),
    i('cmp', [9, 10]),
    i('cset', [9], 0),
    ...prn(9),
    i('adrp', [20], 0, 'rw'),
    i('addpo', [20, 20], 0, 'rw'),
    i('ldr', [9, 20], 0),
    i('addi', [9, 9], 5),
    i('str', [9, 20], 0),
    i('ldr', [9, 20], 0),
    ...prn(9),
    i('addi', [SP, SP], 16),
    i('addi', [9, SP], 24),     // fslot: a frame slot's address
    i('ldp', [21, 22, SP], 32),
    i('ldp', [19, 20, SP], 16),
    i('ldp_post', [29, 30, SP], 48),
    i('movz', [0], 0),
    i('ret'),
];

$twice = [i('add', [0, 0, 0]), i('ret')];

$dir = \sys_get_temp_dir() . '/nbe_enc_' . \getmypid();
@\mkdir($dir, 0777, true);
$fns = ['main' => $main, 'twice' => $twice];
$cdata = ['fmt' => "%lld\n\0"];
$pdata = ['tab' => \str_repeat("\0", 16) . \pack('P', 7)];
$rdata = ['rw' => \pack('P', 100)];
$relocs = ['tab' => [0 => 'twice', 8 => 'fmt']];
ObjectWriter::writeObject("$dir/t.o", $fns, $cdata, [], $pdata, $rdata, $relocs);

$expected = \implode("\n", [15, -7, 0x123456789ABCDEF0, 14, 2, 42, 1, 3, 5, 0, 8, 14, 6, 1024, -128, 84, 1024, 15, -128, 1, 1, 4101, 42, 7, 1, 105]) . "\n";


\exec('cd ' . \escapeshellarg($dir) . ' && cc t.o -o t 2>&1 && ./t 2>&1 | head -c 4000', $lines, $rc);
$got = \implode("\n", $lines) . "\n";
// The same program as text through the system assembler (AsmText's data sections + relocations).
\file_put_contents("$dir/ta.s", \Compile\Native\Arm64\AsmText::render($fns, $cdata, [], $pdata, $rdata, $relocs));
\exec('cd ' . \escapeshellarg($dir) . ' && cc ta.s -o ta 2>&1 && ./ta 2>&1 | head -c 4000', $alines, $arc);
if (\implode("\n", $alines) . "\n" !== $expected) {
    echo "FAIL: AsmText path\n" . \implode("\n", $alines) . "\n";
}
@\unlink("$dir/ta.s");
@\unlink("$dir/ta");

$bad = 0;
foreach ([
    [new Inst('addi', [1, 1], 4096), 'imm12'],
    [new Inst('ldr', [1, 2], 12), 'ldr'],
    [new Inst('ldur', [1, 2], 256), 'ldur'],
    [new Inst('b', [], 0, '.Lnone'), 'label'],
    [new Inst('nope'), 'op'],
    [new Inst('movz', [1], 0x40000), 'wide'],
] as [$inst, $what]) {
    try {
        (new Encoder())->encode(InstList::of([$inst]));
        echo "FAIL: no throw for $what\n";
        $bad++;
    } catch (\LogicException $e) {
    }
}

// Every float / byte / memory op: Encoder bytes == the system assembler's for AsmText's spelling.
$cross = [
    i('fadd', [1, 2, 3]), i('fsub', [31, 0, 17]), i('fmul', [8, 9, 10]), i('fdiv', [16, 30, 2]),
    i('fmovd', [3, 4]), i('fabs', [5, 6]), i('fneg', [7, 8]), i('fsqrt', [9, 10]),
    i('frintm', [11, 12]), i('frintp', [13, 14]),
    i('fmov_dx', [1, 2]), i('fmov_dx', [3, 31]), i('fmov_xd', [4, 5]), i('scvtf', [6, 7]), i('fcvtzs', [8, 9]),
    i('fcmp', [1, 2]), i('fcmpz', [3]),
    i('ldrd', [8, SP], 16), i('strd', [15, 29], 32760), i('ldrb', [1, 2], 5), i('strb', [3, 4], 4095),
    i('ldur', [1, 2], -16), i('stur', [3, 4], -8), i('cset', [5], 4), i('cset', [6], 6), i('blr', [17]),
    i('andi', [1, 2], 0x00FF00FF00FF00FF), i('andi', [3, 4], 0x3F0000003F), i('orri', [5, 6], 0x3F0000003F000000), i('eori', [7, 8], 0x5555555555555555),
    i('andi', [1, 2], 0x7E7E7E7E7E7E7E7E), i('andi', [1, 2], ~0x0101010101010101), i('orri', [1, 2], 0x1111111111111111), i('andi', [1, 2], 0xFFFFFF000000), i('andi', [1, 2], -16),
    i('addsi', [1, 2], 16), i('subsi', [30, 0], 4095),
    i('umulh', [1, 2, 3]), i('lsrv', [4, 5, 6]), i('umulh', [30, 0, 17]), i('lsrv', [9, 31, 10]),
    i('vdup2d', [0, 1]), i('vdup2d', [7, 30]), i('vdup16b', [3, 17]), i('vldq', [1, 2], 0), i('vldq', [31, SP], 65520),
    i('vstq', [5, 9], 16), i('vldpq', [1, 2, 3], 32), i('vldpq', [4, 5, 17], -1024), i('vldpq', [6, 7, 0], 1008),
    i('vcmeq2d', [1, 2, 3]), i('vcmeq16b', [4, 5, 31]), i('vorr', [6, 7, 8]), i('vbsl', [0, 30, 2]),
    i('vaddpd', [1, 2]), i('vaddv16b', [3, 4]), i('vshrn4', [5, 6]), i('rbit', [1, 2]), i('clz', [30, 0]),
    i('vrev64', [1, 30]), i('vext', [1, 2, 31], 8), i('vtbl4', [2, 4, 1]), i('vtbl4', [0, 4, 0]), i('vmovi16b', [3], 64), i('vmovi16b', [31], 192), i('veor', [0, 7, 31]), i('vcmltz16b', [1, 30]), i('vcmhs16b', [3, 1, 30]), i('vand', [3, 31, 4]),
    i('vtbl2', [3, 1, 3]), i('vtbl2', [0, 30, 31]), i('vushr16b', [3, 0], 3), i('vushr16b', [31, 1], 8), i('vushl16b', [4, 5, 31]), i('vcmtst16b', [3, 31, 4]), i('vins_d1', [1, 30]), i('vins_d1', [31, 0]),
    i('crc32b', [1, 2, 3]), i('crc32h', [30, 0, 17]), i('crc32w', [4, 5, 6]), i('crc32x', [7, 8, 9]), i('crc32x', [0, 31, 30]),
];
$enc = (new Encoder())->encode(InstList::of($cross));
$want = '';
foreach (\str_split($enc, 4) as $w) {
    $want .= \sprintf('%08x', \unpack('V', $w)[1]);
}
\file_put_contents("$dir/x.s", \Compile\Native\Arm64\AsmText::render(['f' => $cross], []));
\exec('cc -c ' . \escapeshellarg("$dir/x.s") . ' -o ' . \escapeshellarg("$dir/x.o") . ' 2>&1 && otool -t ' . \escapeshellarg("$dir/x.o"), $ot, $orc);
$have = '';
foreach ($ot as $l) {
    if (\preg_match('/^[0-9a-f]{16}\s+(.*)$/', $l, $m) === 1) {
        $have .= \str_replace(' ', '', \trim($m[1]));
    }
}
if ($have !== $want) {
    echo "FAIL: encoder vs assembler\n  enc $want\n  as  $have\n" . \implode("\n", \array_slice($ot, 0, 5)) . "\n";
    $bad++;
}
@\unlink("$dir/x.s");
@\unlink("$dir/x.o");

if ($got === $expected && $bad === 0 && \implode("\n", $alines) . "\n" === $expected) {
    echo "PASS\n";
} else {
    echo "FAIL\n--- got\n$got--- expected\n$expected";
}
@\unlink("$dir/t");
@\unlink("$dir/t.o");
@\rmdir($dir);
