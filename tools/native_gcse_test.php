<?php

// Randomized differential test of Compile\Native\Gcse and Sink, and of the Optimize pipeline minus LocalOpt (its folding is exact-int, the interpreter wraps mod 1000003): random multi-block
// int LIR (seeds 1476/2496/3752/4891 pin Licm hoisting out of a loop headed by the entry block; multi-def locals, single-def temps, loops, and the exception ops setexc / takeexc / chkexc over a modelled
// x28), interpreted before and after the passes; results (including the final x28) and step counts must match.
//   php -d xdebug.mode=off tools/native_gcse_test.php [seeds]

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});

use Compile\Native\Gcse;
use Compile\Native\IfConvert;
use Compile\Native\LirBlock;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Optimize;
use Compile\Native\Sink;

function gen(int $seed): LirFunc
{
    \mt_srand($seed);
    $f = new LirFunc('t', 't');
    $nb = \mt_rand(2, 7);
    $blocks = [];
    for ($i = 0; $i < $nb; $i++) {
        $blocks[] = $f->newBlock();
        $f->blocks[] = $blocks[$i];
    }
    $locals = [];
    for ($i = 0; $i < 4; $i++) {
        $locals[] = $f->newVreg();
        $blocks[0]->ops[] = new LirOp('const', $locals[$i], [], \mt_rand(-5, 9));
    }
    /** @var int[] $temps */
    $temps = [];
    foreach ($blocks as $bi => $b) {
        $n = \mt_rand(1, 6);
        for ($k = 0; $k < $n; $k++) {
            $pool = \array_merge($locals, $temps);
            $a = $pool[\mt_rand(0, \count($pool) - 1)];
            $c = $pool[\mt_rand(0, \count($pool) - 1)];
            $dst = \mt_rand(0, 2) === 0 ? $locals[\mt_rand(0, 3)] : $f->newVreg();
            $kind = \mt_rand(0, 7);
            $op = match ($kind) {
                0 => new LirOp('add', $dst, [$a, $c]),
                1 => new LirOp('sub', $dst, [$a, $c]),
                2 => new LirOp('mul', $dst, [$a, $c]),
                3 => new LirOp('eor', $dst, [$a, $c]),
                4 => new LirOp('addi', $dst, [$a], \mt_rand(1, 9), true),
                6 => new LirOp('setexc', -1, [$a]),
                7 => new LirOp('takeexc', $dst),
                default => new LirOp('mov', $dst, [$a]),
            };
            $b->ops[] = $op;
            if (!\in_array($dst, $locals, true)) {
                $temps[] = $dst;
            }
        }
        $pool = \array_merge($locals, $temps);
        if ($bi === $nb - 1) {
            $b->ops[] = new LirOp('ret', -1, [$pool[\mt_rand(0, \count($pool) - 1)]]);
        } elseif (\mt_rand(0, 3) === 0) {
            $b->ops[] = new LirOp('chkexc', -1, [], 0, false, '', '', \mt_rand(0, $nb - 1), \mt_rand(0, $nb - 1));
        } elseif (\mt_rand(0, 2) === 0) {
            $b->ops[] = new LirOp('br', -1, [], 0, false, '', '', \mt_rand(0, $nb - 1));
        } else {
            $b->ops[] = new LirOp('cbr', -1, [$locals[\mt_rand(0, 3)], $locals[\mt_rand(0, 3)]], 0, false, '', 'lt', \mt_rand(0, $nb - 1), \mt_rand(0, $nb - 1));
        }
    }
    return $f;
}

function interp(LirFunc $f): string
{
    $r = [];
    $x = 0;
    $byId = [];
    foreach ($f->blocks as $blk) {
        $byId[$blk->id] = $blk;
    }
    $bi = $f->blocks[0]->id;
    for ($fuel = 0; $fuel < 400; $fuel++) {
        foreach ($byId[$bi]->ops as $op) {
            $s = $op->srcs;
            $v = fn(int $i): int => $r[$s[$i]] ?? 0;
            $m = fn(int $x): int => $x % 1000003;
            switch ($op->op) {
                case 'const': $r[$op->dst] = $op->imm; break;
                case 'mov': $r[$op->dst] = $v(0); break;
                case 'add': $r[$op->dst] = $m($v(0) + $v(1)); break;
                case 'sub': $r[$op->dst] = $m($v(0) - $v(1)); break;
                case 'mul': $r[$op->dst] = $m($v(0) * $v(1)); break;
                case 'eor': $r[$op->dst] = $v(0) ^ $v(1); break;
                case 'addi': $r[$op->dst] = $m($v(0) + $op->imm); break;
                case 'setexc': $x = $v(0); break;
                case 'takeexc': $r[$op->dst] = $x; $x = 0; break;
                case 'chkexc': $bi = $x !== 0 ? $op->t1 : $op->t2; continue 3;
                case 'sel': $k = \count($s) - 2; $r[$op->dst] = $v(0) < ($op->hasImm ? $op->imm : $v(1)) ? $v($k) : $v($k + 1); break;
                case 'ret': return 'ret ' . $v(0) . ' x' . $x;
                case 'ovf':
                    $y = $op->hasImm ? $op->imm : $v(1);
                    $w = match ($op->sym) { 'add' => $v(0) + $y, 'sub' => $v(0) - $y, 'mul' => $v(0) * $y };
                    $r[$op->dst] = $m($w);
                    $bi = $w > 12 || $w < -12 ? $op->t1 : $op->t2;
                    continue 3;
                case 'br': $bi = $op->t1; continue 3;
                case 'cbr': $bi = $v(0) < ($op->hasImm ? $op->imm : $v(1)) ? $op->t1 : $op->t2; continue 3;
            }
        }
        return 'fell';
    }
    return 'fuel ' . \json_encode($r) . ' x' . $x;
}

$seeds = (int) ($argv[1] ?? 5000);
$bad = 0;
$changed = 0;
$sels = 0;
function sels(LirFunc $f): int
{
    return \array_sum(\array_map(fn($b) => \count(\array_filter($b->ops, fn($o) => $o->op === 'sel')), $f->blocks));
}
for ($seed = 0; $seed < $seeds; $seed++) {
    $f = gen($seed);
    $want = interp($f);
    $before = \json_encode(\array_map(fn($b) => \count($b->ops), $f->blocks));
    $g = gen($seed);
    Gcse::run($g);
    Sink::run($g);
    $got = interp($g);
    $movs = 0;
    foreach ($g->blocks as $b) {
        foreach ($b->ops as $op) {
            $movs += $op->op === 'mov' ? 1 : 0;
        }
    }
    $changed += \json_encode($g) !== \json_encode($f) ? 1 : 0;
    $h = gen($seed);
    Optimize::$off['local'] = true;
    Optimize::run($h);
    $gotAll = interp($h);
    if (sels($h) !== 0) {
        $bad++;
        echo "optimized body with a sel, seed $seed: a caller that inlines it could not fold the branch\n";
    }
    $c = IfConvert::run($h);
    $sels += sels($c);
    if (sels($h) !== 0 || interp($h) !== $gotAll) {
        $bad++;
        echo "if-conversion changed its input, seed $seed\n";
    }
    $gotSel = interp($c);
    foreach ([['gcse', $got], ['optimize', $gotAll], ['if-conversion', $gotSel]] as [$what, $res]) {
    if (\strncmp($want, 'fuel', 4) === 0 ? \strncmp($res, 'fuel', 4) !== 0 : $want !== $res) {
        $bad++;
        echo "MISMATCH $what seed $seed: $want vs $res\n";
        if ($bad > 5) {
            break 2;
        }
    }
    }
}
// Checked arithmetic: `ovf` terminators (here "overflow" = a result past ±12, any deterministic test does) and sources that
// are single-def constants. Gcse and Sink only: ValueRange knows the real 64-bit overflow.
/** `gen($seed)` with some branches turned into `ovf`s over the locals and small constants */
function genOvf(int $seed): LirFunc
{
    $f = gen($seed);
    $nb = \count($f->blocks);
    foreach ($f->blocks as $bi => $b) {
        $t = $b->ops[\count($b->ops) - 1];
        if (($t->op !== 'br' && $t->op !== 'cbr') || \mt_rand(0, 3) === 0) {
            continue;
        }
        \array_pop($b->ops);
        $k = $f->newVreg();
        $b->ops[] = new LirOp('const', $k, [], \mt_rand(1, 2));
        $b->ops[] = new LirOp('ovf', $f->newVreg(), [\mt_rand(0, 3), \mt_rand(0, 1) ? $k : \mt_rand(0, 3)], 0, false,
            ['add', 'sub', 'mul'][\mt_rand(0, 2)], '', \mt_rand(0, $nb - 1), \mt_rand(0, $nb - 1));
        // its result is read on both edges
        foreach ([$b->ops[\count($b->ops) - 1]->t1, $b->ops[\count($b->ops) - 1]->t2] as $to) {
            \array_splice($f->blocks[$to]->ops, 0, 0, [new LirOp('eor', \mt_rand(0, 3), [\mt_rand(0, 3), $b->ops[\count($b->ops) - 1]->dst])]);
        }
    }
    return $f;
}
$dropped = 0;
$ovfs = fn(LirFunc $f): int => \array_sum(\array_map(fn($b) => \count(\array_filter($b->ops, fn($o) => $o->op === 'ovf')), $f->blocks));
for ($seed = 0; $seed < $seeds * 4; $seed++) {
    $f = genOvf($seed);
    $want = interp($f);
    $g = genOvf($seed);
    Gcse::run($g);
    Sink::run($g);
    $got = interp($g);
    $dropped += $ovfs($f) - $ovfs($g);
    if (\strncmp($want, 'fuel', 4) === 0 ? \strncmp($got, 'fuel', 4) !== 0 : $want !== $got) {
        $bad++;
        echo "MISMATCH ovf seed $seed: $want vs $got\n";
        if ($bad > 5) {
            break;
        }
    }
}
if ($dropped === 0) {
    $bad++;
    echo "no repeated ovf was dropped\n";
}
// Object ops: `ldh` (immutable header word) is pure — a repeat, even across a store or an indirect
// call, becomes a mov and an unread one is dropped; field loads (`ld`, `ldf`) never are.
$h = new LirFunc('h', 'h');
$hb = $h->newBlock();
$h->blocks[] = $hb;
[$p, $d1, $d2, $x1, $x2, $d3, $dead, $fl] = [0, 1, 2, 3, 4, 5, 6, 7];
$h->nextVreg = 8;
$h->fpr[$fl] = true;
$hb->ops = [
    new LirOp('param', $p, [], 0),
    new LirOp('ldh', $d1, [$p], 0),
    new LirOp('ldh', $d2, [$p], 0),
    new LirOp('st', -1, [$d2, $p], 8),
    new LirOp('ld', $x1, [$p], 8),
    new LirOp('ld', $x2, [$p], 8),
    new LirOp('ldf', $fl, [$p], 16),
    new LirOp('calli', -1, [$d1, $p, $x1, $x2]),
    new LirOp('ldh', $d3, [$p], 0),
    new LirOp('ldh', $dead, [$p], 8),
    new LirOp('stf', -1, [$fl, $p], 16),
    new LirOp('ret', -1, [$d3]),
];
Gcse::run($h);
\Compile\Native\Dce::run($h);
$seq = [];
foreach ($hb->ops as $op) {
    $seq[] = $op->op;
}
$wantSeq = 'param ldh mov st ld ld ldf calli mov stf ret';
if (\implode(' ', $seq) !== $wantSeq) {
    $bad++;
    echo 'ldh purity: got ' . \implode(' ', $seq) . "\n  want $wantSeq\n";
}
// If-conversion: a diamond or a triangle whose arms are at most one cheap op each becomes a `sel`; an arm that may fault, has an
// effect, holds more or is entered from elsewhere stays behind its branch.
if ($sels === 0) {
    $bad++;
    echo "no random program was if-converted\n";
}
/** `d = 7; if (a < b) $x else $y; ret d` (vregs a 0, b 1, d 2, spare 3), an arm's block left out when it is null */
$pick = function (int $a, ?array $x, ?array $y, bool $imm, bool $shared = false): LirFunc {
    $f = new LirFunc('p', 'p');
    $f->nextVreg = 4;
    [$e, $t, $n, $j] = $f->blocks = [$f->newBlock(), $f->newBlock(), $f->newBlock(), $f->newBlock()];
    $e->ops = [new LirOp('const', 0, [], $a), new LirOp('const', 1, [], 4), new LirOp('const', 2, [], 7),
        new LirOp('cbr', -1, $imm ? [0] : [0, 1], $imm ? 4 : 0, $imm, '', 'lt', $x === null ? 3 : 1, $y === null ? 3 : 2)];
    $t->ops = [...($x ?? []), new LirOp('br', -1, [], 0, false, '', '', 3)];
    $n->ops = [...($y ?? []), new LirOp('br', -1, [], 0, false, '', '', $shared ? 1 : 3)];
    $j->ops = [new LirOp('ret', -1, [2])];
    return $f;
};
$add = [new LirOp('add', 2, [0, 1])];
$own = [new LirOp('addi', 2, [2], 5, true)];
$mov = [new LirOp('mov', 2, [0])];
$k = [new LirOp('const', 2, [], 9)];
foreach ([[$add, $own], [$own, $mov], [$mov, $k], [$k, null], [null, $add], [$own, null], [null, $mov]] as $i => [$x, $y]) {
    foreach ([3, 4, 5] as $a) {
        foreach ([false, true] as $imm) {
            $p = $pick($a, $x, $y, $imm);
            $want = interp($p);
            $c = IfConvert::run($p);
            if ($c === $p || sels($c) !== 1 || interp($c) !== $want) {
                $bad++;
                echo "if-conversion $i, a = $a: ", $c !== $p ? "wrong, want $want got " . interp($c) : 'not done', "\n";
            }
        }
    }
}
foreach (['load' => [new LirOp('ld', 2, [0], 8)], 'byte load' => [new LirOp('ldb', 2, [0])], 'store' => [new LirOp('st', -1, [0, 1], 8)],
          'call' => [new LirOp('call', 2, [0], 0, false, 'f')], 'div' => [new LirOp('div', 2, [0, 1])], 'mod' => [new LirOp('mod', 2, [0, 1], 1)],
          'shift that traps' => [new LirOp('shl', 2, [0, 1])], 'setexc' => [new LirOp('setexc', -1, [0])], 'takeexc' => [new LirOp('takeexc', 2)],
          'two ops' => [new LirOp('mov', 3, [0]), new LirOp('addi', 2, [3], 1, true)]] as $what => $arm) {
    foreach ([[$arm, null], [null, $arm], [$arm, $mov], [$mov, $arm]] as [$x, $y]) {
        $p = $pick(3, $x, $y, false);
        if (IfConvert::run($p) !== $p) {
            $bad++;
            echo "if-conversion of a $what arm\n";
        }
    }
}
$p = $pick(3, $mov, [], false);
$p->blocks[1]->ops[1] = new LirOp('ovf', 2, [0, 1], 0, false, 'add', '', 3, 3);
$q = $pick(3, $mov, [new LirOp('mov', 3, [0])], false);
if (IfConvert::run($p) !== $p || IfConvert::run($q) !== $q) {
    $bad++;
    echo "if-conversion of an overflow check or of arms with two results\n";
}
// an else arm that goes on into the then arm: that arm has two ways in and stays, the else arm alone is picked
foreach ([3, 5] as $a) {
    $p = $pick($a, $add, $k, false, true);
    $want = interp($p);
    $c = IfConvert::run($p);
    if (sels($c) !== 1 || interp($c) !== $want) {
        $bad++;
        echo "if-conversion around a shared arm, a = $a\n";
    }
}
$p = $pick(3, $mov, null, false);
$p->fpr = [0 => true, 1 => true];
if (IfConvert::run($p) !== $p) {
    $bad++;
    echo "if-conversion of a float compare\n";
}
echo $bad === 0 ? "gcse ok: $seeds programs ($changed rewritten)\n" : "gcse FAIL: $bad\n";
exit($bad === 0 ? 0 : 1);
