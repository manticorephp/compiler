<?php

// Zend-hosted check of Compile\Native\LocalOpt on hand-built LIR, through a tiny LIR interpreter:
// div / mod / mul by constants (pow2, ±, magic, INT_MIN neighbourhood) against intdiv / % / GMP wrap.
//   php -d xdebug.mode=off tools/native_lir_test.php

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});

use Compile\Native\LirBlock;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\LocalOpt;
use Compile\Native\MagicDiv;

function wrapmul(int $a, int $b): int
{
    $p = \gmp_and(\gmp_mul($a, $b), \gmp_init('0xFFFFFFFFFFFFFFFF'));
    if (\gmp_cmp($p, \gmp_init('0x7FFFFFFFFFFFFFFF')) > 0) {
        $p = \gmp_sub($p, \gmp_pow(2, 64));
    }
    return \gmp_intval($p);
}

/** @param LirOp[] $ops */
function interp(array $ops, int $x): int
{
    $r = [0 => $x];
    foreach ($ops as $op) {
        $s = $op->srcs;
        $a = isset($s[0]) ? $r[$s[0]] : 0;
        $b = isset($s[1]) ? $r[$s[1]] : 0;
        $v = match ($op->op) {
            'param' => $x,
            'const' => $op->imm,
            'mov' => $a,
            'add' => MagicDiv::wadd($a, $b),
            'sub' => MagicDiv::wsub($a, $b),
            'mul' => wrapmul($a, $b),
            'neg' => MagicDiv::wsub(0, $a),
            'lsli' => $a << $op->imm,
            'lsri' => $op->imm === 0 ? $a : (($a >> $op->imm) & ((1 << (64 - $op->imm)) - 1)),
            'asri' => $a >> $op->imm,
            'smulh' => MagicDiv::smulh($a, $b),
            'msub' => MagicDiv::wsub($s[2] >= 0 ? $r[$s[2]] : 0, wrapmul($a, $b)),
            'smod2' => ($a % (1 << $op->imm)),
            'div' => \intdiv($a, $b),
            'mod' => $a % $b,
            'ret' => $a,
            default => throw new \LogicException('interp: ' . $op->op),
        };
        if ($op->op === 'ret') {
            return $v;
        }
        if ($op->dst >= 0) {
            $r[$op->dst] = $v;
        }
    }
    throw new \LogicException('no ret');
}

$consts = [1, 2, 3, 4, 5, 6, 7, 9, 10, 12, 16, 25, 60, 100, 641, 1000, 4095, 4097, 65536, 1000000007, 1 << 31, (1 << 62) - 1, 1 << 62, (1 << 62) + 1, \PHP_INT_MAX, \PHP_INT_MAX - 1, 3037000499, -1 + 0];
$all = [];
foreach ($consts as $c) {
    $all[] = $c;
    $all[] = -$c;
}
$all[] = \PHP_INT_MIN;
$all[] = \PHP_INT_MIN + 1;
$vals = [0, 1, -1, 2, -2, 3, -3, 7, -7, 8, -8, 100, -100, 4095, -4096, 1000000007, \PHP_INT_MAX, \PHP_INT_MAX - 1, \PHP_INT_MIN + 1, \PHP_INT_MIN, 1 << 62, -(1 << 62), 123456789012345, -987654321098765];
$bad = 0;
foreach (['div', 'mod', 'mul'] as $kind) {
    foreach ($all as $c) {
        if ($kind !== 'mul' && ($c === 0 || $c === -1)) {
            continue;
        }
        $f = new LirFunc('t', 't');
        $b = new LirBlock(0);
        $f->blocks[] = $b;
        $f->nextVreg = 1;
        $k = $f->newVreg();
        $d = $f->newVreg();
        $b->ops = [
            new LirOp('param', 0, [], 0),
            new LirOp('const', $k, [], $c),
            new LirOp($kind, $d, [0, $k]),
            new LirOp('ret', -1, [$d]),
        ];
        LocalOpt::run($f);
        foreach ($vals as $x) {
            if ($kind === 'div' && $x === \PHP_INT_MIN && $c === -1) {
                continue;
            }
            $want = $kind === 'div' ? \intdiv($x, $c) : ($kind === 'mod' ? $x % $c : wrapmul($x, $c));
            $got = interp($b->ops, $x);
            if ($got !== $want) {
                $bad++;
                if ($bad < 10) {
                    echo "FAIL $kind $x by $c: got $got want $want\n";
                }
            }
        }
    }
}
// Exception ops are side-effecting machine-state ops: LocalOpt keeps setexc / takeexc / chkexc and their order.
$f = new LirFunc('t', 't');
$b = $f->newBlock();
$land = $f->newBlock();
$cont = $f->newBlock();
$f->blocks = [$b, $cont, $land];
$v = $f->newVreg();
$e = $f->newVreg();
$b->ops = [
    new LirOp('const', $v, [], 1),
    new LirOp('setexc', -1, [$v]),
    new LirOp('takeexc', $e),
    new LirOp('chkexc', -1, [], 0, false, '', '', $land->id, $cont->id),
];
$cont->ops = [new LirOp('ret')];
$land->ops = [new LirOp('ret')];
LocalOpt::run($f);
$kinds = \array_map(static fn(LirOp $o): string => $o->op, $b->ops);
if ($kinds !== ['const', 'setexc', 'takeexc', 'chkexc'] || \count($b->successors()) !== 2 || !$b->terminated()) {
    $bad++;
    echo 'FAIL exception ops after LocalOpt: ' . \implode(',', $kinds) . "\n";
}
echo $bad === 0 ? "PASS\n" : "FAIL $bad\n";
