<?php

// Randomized differential test of Compile\Native\Inline (+ SlotPromote and the Optimize pipeline): random
// multi-function int LIR programs — params, by-ref params through `fslot` / `ld` / `st` with copy-in / copy-out at
// the call site, multi-def locals, loops, calls checked by `chkexc`, throws (`setexc; ret`, `setexc; br landing`),
// landings that `takeexc`, an extern `ext` whose calls are the observable trace, one self-recursive function — are
// interpreted before and after the link-time sweep (EhVerify strip / check, inline, optimize); result, final x28
// and trace must match. Half the seeds force inlining of every site.
//   php -d xdebug.mode=off tools/native_inline_test.php [seeds]

\spl_autoload_register(function ($class) {
    $f = __DIR__ . '/../src/' . \str_replace('\\', '/', $class) . '.php';
    if (\is_file($f)) {
        require $f;
    }
});

use Compile\Native\EhVerify;
use Compile\Native\Inline;
use Compile\Native\LirBlock;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Optimize;

/** @return array{LirFunc[], array<string, bool>} functions (entry first) and which may throw */
function genProgram(int $seed): array
{
    \mt_srand($seed);
    $n = \mt_rand(2, 6);
    /** @var array<int, LirFunc> $fns */
    $fns = [];
    /** @var array<string, bool> $throws */
    $throws = [];
    /** @var array<string, array{int, bool}> $sig nparams, byref (last param is an address) */
    $sig = [];
    $rec = 'r';
    $fns[$n] = genRec($rec);
    $fns[$n + 1] = genLeaf();
    $sig[$rec] = [1, false];
    $throws[$rec] = false;
    for ($i = $n - 1; $i >= 0; $i--) {
        $name = 'f' . $i;
        $np = $i === 0 ? 0 : \mt_rand(1, 3);
        $byref = $i > 0 && \mt_rand(0, 2) === 0;
        $sig[$name] = [$np, $byref];
        /** @var string[] $callees */
        $callees = [$rec];
        for ($j = $i + 1; $j < $n; $j++) {
            $callees[] = 'f' . $j;
        }
        [$fns[$i], $throws[$name]] = genFunc($name, $np, $byref, $callees, $sig, $throws);
    }
    \ksort($fns);
    return [\array_values($fns), $throws];
}

/** `leaf(p) = p * 2 + 5` through a local the body redefines: several leaf calls in one block are inlined in one pass. */
function genLeaf(): LirFunc
{
    $f = new LirFunc('leaf', 'leaf');
    $b = $f->newBlock();
    $f->blocks = [$b];
    $p = $f->newVreg();
    $t = $f->newVreg();
    $b->ops = [new LirOp('param', $p, [], 0), new LirOp('add', $t, [$p, $p]), new LirOp('addi', $p, [$t], 5, true),
        new LirOp('ret', -1, [$p])];
    return $f;
}

function genRec(string $name): LirFunc
{
    $f = new LirFunc($name, $name);
    $b0 = $f->newBlock();
    $b1 = $f->newBlock();
    $b2 = $f->newBlock();
    $f->blocks = [$b0, $b1, $b2];
    $p = $f->newVreg();
    $one = $f->newVreg();
    $b0->ops = [new LirOp('param', $p, [], 0), new LirOp('const', $one, [], 1),
        new LirOp('cbr', -1, [$p, $one], 0, false, '', 'lt', $b1->id, $b2->id)];
    $z = $f->newVreg();
    $b1->ops = [new LirOp('const', $z, [], 0), new LirOp('ret', -1, [$z])];
    $q = $f->newVreg();
    $r = $f->newVreg();
    $s = $f->newVreg();
    $b2->ops = [new LirOp('subi', $q, [$p], 1, true), new LirOp('call', $r, [$q], 0, false, $name),
        new LirOp('addi', $s, [$r], 3, true), new LirOp('ret', -1, [$s])];
    return $f;
}

/**
 * @param string[] $callees
 * @param array<string, array{int, bool}> $sig
 * @param array<string, bool> $throws
 * @return array{LirFunc, bool}
 */
function genFunc(string $name, int $np, bool $byref, array $callees, array $sig, array $throws): array
{
    $f = new LirFunc($name, $name);
    $mayThrow = false;
    $nb = \mt_rand(2, 6);
    /** @var LirBlock[] $blocks */
    $blocks = [];
    for ($i = 0; $i < $nb; $i++) {
        $blocks[] = $f->newBlock();
    }
    /** @var LirBlock[] $landings blocks that start with `takeexc` */
    $landings = [];
    for ($i = 0; $i < \mt_rand(1, 2); $i++) {
        $landings[] = $f->newBlock();
    }
    /** @var int[] $locals */
    $locals = [];
    $addr = -1;
    $entry = $blocks[0];
    for ($i = 0; $i < $np; $i++) {
        $v = $f->newVreg();
        $entry->ops[] = new LirOp('param', $v, [], $i);
        if ($byref && $i === $np - 1) {
            $addr = $v;
        } else {
            $locals[] = $v;
        }
    }
    while (\count($locals) < 3) {
        $v = $f->newVreg();
        $entry->ops[] = new LirOp('const', $v, [], \mt_rand(0, 5) === 0 ? \PHP_INT_MAX - \mt_rand(0, 6) : \mt_rand(-5, 9));
        $locals[] = $v;
    }
    $pick = static fn(array $pool): int => $pool[\mt_rand(0, \count($pool) - 1)];
    $cnt = $f->newVreg();
    $entry->ops[] = new LirOp('const', $cnt, [], \mt_rand(2, 6));
    $exit = $f->newBlock();
    $exit->ops[] = new LirOp('ret', -1, [$locals[0]]);
    /** @var array<int, int> $pos block id → index in $blocks (a continuation inherits its call block's) */
    $pos = [];
    foreach ($blocks as $i => $bb) {
        $pos[$bb->id] = $i;
    }
    $fwd = static function (int $p) use ($blocks, $exit): int {
        return $p + 1 < \count($blocks) ? $blocks[\mt_rand($p + 1, \count($blocks) - 1)]->id : $exit->id;
    };
    $back = static function (LirBlock $b, int $to) use ($cnt, $exit): void {
        $b->ops[] = new LirOp('subi', $cnt, [$cnt], 1, true);
        $b->ops[] = new LirOp('cbr', -1, [$cnt], 0, true, '', 'lt', $exit->id, $to);
    };
    /** @var LirBlock[] $all */
    $all = $blocks;
    $targets = \array_merge($blocks, $landings);
    $emitBody = function (LirBlock $b, array $pool) use ($f, &$locals, $addr, $pick): array {
        for ($k = 0, $n = \mt_rand(0, 4); $k < $n; $k++) {
            $a = $pick($pool);
            $c = $pick($pool);
            $dst = \mt_rand(0, 2) === 0 ? $pick($locals) : $f->newVreg();
            $kind = \mt_rand(0, 10);
            if (($kind === 7 || $kind === 8) && $addr < 0) {
                $kind = 0;
            }
            $b->ops[] = match ($kind) {
                0, 1 => new LirOp('add', $dst, [$a, $c]),
                2 => new LirOp('sub', $dst, [$a, $c]),
                3 => new LirOp('eor', $dst, [$a, $c]),
                4 => new LirOp('addi', $dst, [$a], \mt_rand(1, 9), true),
                5 => new LirOp('call', -1, [$a], 0, false, 'ext'),
                6 => new LirOp('call', $dst, [$a], 0, false, 'leaf'),
                7 => new LirOp('ld', $dst, [$addr], 0),
                8 => new LirOp('st', -1, [$a, $addr], 0),
                default => new LirOp('mov', $dst, [$a]),
            };
            if ($kind === 5 || $kind === 8) {
                continue;
            }
            if (!\in_array($dst, $locals, true)) {
                $pool[] = $dst;
            }
        }
        return $pool;
    };
    for ($bi = 0; $bi < \count($all); $bi++) {
        $b = $all[$bi];
        if ($b->terminated()) {
            continue;
        }
        $pool = $emitBody($b, $locals);
        $r = \mt_rand(0, 9);
        if ($r <= 3 && \count($all) < 14) {
            // a call, then its check: continuation C, landing = copy-back block → a takeexc landing
            $callee = $callees[\mt_rand(0, \count($callees) - 1)];
            [$cnp, $cref] = $sig[$callee];
            /** @var int[] $args */
            $args = [];
            for ($i = 0; $i < $cnp - ($cref ? 1 : 0); $i++) {
                $args[] = $callee === 'r' ? $f->newVreg() : $pick($pool);
                if ($callee === 'r') {
                    $b->ops[] = new LirOp('const', $args[0], [], \mt_rand(0, 4));
                }
            }
            $slotLocal = -1;
            $fs = -1;
            if ($cref) {
                $fs = $f->newVreg();
                $slotLocal = $pick($locals);
                $b->ops[] = new LirOp('fslot', $fs, [], $f->frameSlots++);
                $b->ops[] = new LirOp('st', -1, [$slotLocal, $fs], 0);
                $args[] = $fs;
            }
            $th = $throws[$callee];
            $dst = !$th && \mt_rand(0, 1) === 0 ? $pick($locals) : $f->newVreg();
            $b->ops[] = new LirOp('call', $dst, $args, 0, false, $callee);
            $c = $f->newBlock();
            $cb = $f->newBlock();
            $land = $landings[\mt_rand(0, \count($landings) - 1)];
            $b->ops[] = new LirOp('chkexc', -1, [], 0, false, '', '', $cb->id, $c->id);
            if ($cref) {
                $c->ops[] = new LirOp('ld', $slotLocal, [$fs], 0);
                $cb->ops[] = new LirOp('ld', $slotLocal, [$fs], 0);
            }
            $cb->ops[] = new LirOp('br', -1, [], 0, false, '', '', $land->id);
            $c->ops[] = new LirOp('call', -1, [$dst], 0, false, 'ext');
            $pos[$c->id] = $pos[$b->id];
            \array_splice($all, $bi + 1, 0, [$c]);
            $all[] = $cb;
            $mayThrow = $mayThrow || $th;
            continue;
        }
        if ($r === 4) {
            $e = $f->newVreg();
            $b->ops[] = new LirOp('orri', $e, [$pick($pool)], 1, true); // a Throwable pointer is never 0
            $b->ops[] = new LirOp('setexc', -1, [$e]);
            if (\mt_rand(0, 1) === 0) {
                $b->ops[] = new LirOp('ret');
                $mayThrow = true;
            } else {
                $b->ops[] = new LirOp('br', -1, [], 0, false, '', '', $landings[\mt_rand(0, \count($landings) - 1)]->id);
            }
            continue;
        }
        if ($r === 5 || $bi === \count($all) - 1) {
            $b->ops[] = new LirOp('ret', -1, [$pick($pool)]);
        } elseif ($r === 6) {
            $b->ops[] = new LirOp('br', -1, [], 0, false, '', '', $fwd($pos[$b->id]));
        } elseif ($r === 8 && \mt_rand(0, 1) === 0) {
            // checked arithmetic: dst on both edges, t1 on signed overflow
            $dst = \mt_rand(0, 1) === 0 ? $pick($locals) : $f->newVreg();
            $b->ops[] = new LirOp('ovf', $dst, [$pick($pool), $pick($pool)], 0, false, \mt_rand(0, 1) === 0 ? 'add' : 'sub', '',
                $fwd($pos[$b->id]), $fwd($pos[$b->id]));
        } elseif ($r === 7) {
            $back($b, $blocks[\mt_rand(1, \count($blocks) - 1)]->id);
        } else {
            $b->ops[] = new LirOp('cbr', -1, [$pick($locals), $pick($locals)], 0, false, '', 'lt',
                $fwd($pos[$b->id]), $fwd($pos[$b->id]));
        }
    }
    foreach ($landings as $lb) {
        $x = $f->newVreg();
        $lb->ops[] = new LirOp('takeexc', $x);
        $lb->ops[] = new LirOp('call', -1, [$x], 0, false, 'ext');
        $pool = $emitBody($lb, $locals);
        if (\mt_rand(0, 2) === 0) {
            $lb->ops[] = new LirOp('setexc', -1, [$x]);
            $lb->ops[] = new LirOp('ret');
            $mayThrow = true;
        } elseif (\mt_rand(0, 1) === 0) {
            $lb->ops[] = new LirOp('ret', -1, [$pick($pool)]);
        } else {
            $back($lb, $blocks[\mt_rand(1, \count($blocks) - 1)]->id);
        }
    }
    $f->blocks = \array_merge($all, $landings, [$exit]);
    return [$f, $mayThrow];
}

/** 64-bit wrapping add, as arm64 (php would turn an overflow into a float). */
function wadd(int $a, int $b): int
{
    $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);
    $hi = (($a >> 32) + ($b >> 32) + ($lo >> 32)) & 0xFFFFFFFF;
    return ($hi << 32) | ($lo & 0xFFFFFFFF);
}

final class Interp
{
    /** @var array<string, LirFunc> */
    public array $fns = [];
    /** @var array<int, int> */
    public array $mem = [];
    public int $x = 0;
    public int $fuel = 0;
    public int $frames = 0;
    /** @var string[] */
    public array $trace = [];

    /** @param int[] $args */
    public function call(string $sym, array $args): int
    {
        if ($sym === 'ext') {
            $this->trace[] = (string)$args[0];
            return 0;
        }
        $f = $this->fns[$sym];
        $frame = ++$this->frames;
        /** @var array<int, int> $r */
        $r = [];
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        $bi = $f->blocks[0]->id;
        while (true) {
            foreach ($byId[$bi]->ops as $op) {
                if (++$this->fuel > 20000) {
                    throw new \RuntimeException('fuel');
                }
                $s = $op->srcs;
                $v = static fn(int $i): int => $r[$s[$i]] ?? 0;
                switch ($op->op) {
                    case 'param': $r[$op->dst] = $args[$op->imm]; break;
                    case 'const': $r[$op->dst] = $op->imm; break;
                    case 'mov': $r[$op->dst] = $v(0); break;
                    case 'add': $r[$op->dst] = wadd($v(0), $v(1)); break;
                    case 'sub': $r[$op->dst] = wadd($v(0), wadd(~$v(1), 1)); break;
                    case 'eor': $r[$op->dst] = $v(0) ^ $v(1); break;
                    case 'addi': $r[$op->dst] = wadd($v(0), $op->imm); break;
                    case 'subi': $r[$op->dst] = wadd($v(0), -$op->imm); break;
                    case 'eori': $r[$op->dst] = $v(0) ^ $op->imm; break;
                    case 'andi': $r[$op->dst] = $v(0) & $op->imm; break;
                    case 'orri': $r[$op->dst] = $v(0) | $op->imm; break;
                    case 'and': $r[$op->dst] = $v(0) & $v(1); break;
                    case 'orr': $r[$op->dst] = $v(0) | $v(1); break;
                    case 'bnot': $r[$op->dst] = ~$v(0); break;
                    case 'neg': $r[$op->dst] = wadd(~$v(0), 1); break;
                    case 'lsli': $r[$op->dst] = $v(0) << $op->imm; break;
                    case 'asri': $r[$op->dst] = $v(0) >> $op->imm; break;
                    case 'lsri': $r[$op->dst] = ($v(0) >> $op->imm) & (\PHP_INT_MAX >> ($op->imm - 1)); break;
                    case 'fslot': $r[$op->dst] = $frame * 1000 + $op->imm + 1; break;
                    case 'ld': $r[$op->dst] = $this->mem[$v(0) + $op->imm] ?? 0; break;
                    case 'st': $this->mem[$v(1) + $op->imm] = $v(0); break;
                    case 'call':
                        /** @var int[] $a */
                        $a = [];
                        foreach ($s as $i => $_) {
                            $a[] = $v($i);
                        }
                        $res = $this->call($op->sym, $a);
                        if ($op->dst >= 0) {
                            $r[$op->dst] = $res;
                        }
                        break;
                    case 'setexc': $this->x = $v(0); break;
                    case 'takeexc': $r[$op->dst] = $this->x; $this->x = 0; break;
                    case 'chkexc': $bi = $this->x !== 0 ? $op->t1 : $op->t2; continue 3;
                    case 'ret': return \count($s) > 0 ? $v(0) : 0;
                    case 'br': $bi = $op->t1; continue 3;
                    case 'ovf':
                        $x0 = $v(0);
                        $y = $op->hasImm ? $op->imm : $v(1);
                        $y0 = $op->sym === 'add' ? $y : wadd(~$y, 1);
                        $res = wadd($x0, $y0);
                        $over = $op->sym === 'add'
                            ? (($x0 < 0) === ($y < 0) && ($res < 0) !== ($x0 < 0))
                            : (($x0 < 0) !== ($y < 0) && ($res < 0) !== ($x0 < 0));
                        $r[$op->dst] = $res;
                        $bi = $over ? $op->t1 : $op->t2;
                        continue 3;
                    case 'sel': $k = \count($s) - 2; $r[$op->dst] = $v(holds($op->cond, $v(0), $op->hasImm ? $op->imm : $v(1)) ? $k : $k + 1); break;
                    case 'cbr':
                        $c = holds($op->cond, $v(0), $op->hasImm ? $op->imm : $v(1));
                        $bi = $c ? $op->t1 : $op->t2;
                        continue 3;
                    default: throw new \RuntimeException('interp: op ' . $op->op);
                }
            }
            throw new \RuntimeException('fell off block ' . $bi . ' of ' . $sym);
        }
    }
}

function holds(string $cond, int $a, int $b): bool
{
    return match ($cond) { 'lt' => $a < $b, 'ge' => $a >= $b, 'eq' => $a === $b, 'ne' => $a !== $b, 'gt' => $a > $b, 'le' => $a <= $b,
        default => throw new \RuntimeException('cond ' . $cond) };
}

/** @param LirFunc[] $fns */
function runProgram(array $fns): string
{
    $in = new Interp();
    foreach ($fns as $f) {
        $in->fns[$f->symbol] = $f;
    }
    try {
        $res = $in->call($fns[0]->symbol, []);
    } catch (\RuntimeException $e) {
        return $e->getMessage() === 'fuel' ? 'fuel' : 'error ' . $e->getMessage();
    }
    return 'ret ' . (string)$res . ' x' . (string)$in->x . ' trace ' . \implode(',', $in->trace);
}

/** @param LirFunc[] $fns */
function linkProgram(array $fns): int
{
    $leaves = EhVerify::leaves($fns);
    foreach ($fns as $f) {
        EhVerify::strip($f, $leaves);
    }
    EhVerify::check($fns);
    $inl = new Inline($fns, $leaves);
    $changed = 0;
    foreach ($inl->order() as $f) {
        if (\getenv('INL_OFF') !== '1' && (\getenv('INL_CALLER') === false || \getenv('INL_CALLER') === $f->symbol) && $inl->into($f)) {
            $changed++;
            EhVerify::check([$f], $leaves);
        }
        if (\getenv('OPT_OFF') !== '1') {
            Optimize::run($f);
        }
        $inl->done($f);
    }
    return $changed;
}

/** @param LirFunc[] $fns */
function dump(array $fns): void
{
    foreach ($fns as $f) {
        echo $f->symbol, ":\n";
        foreach ($f->blocks as $b) {
            echo "  b", $b->id, ":\n";
            foreach ($b->ops as $op) {
                echo "    ", $op->op, $op->dst >= 0 ? " v" . $op->dst . " =" : "", $op->srcs ? " v" . \implode(" v", $op->srcs) : "", $op->hasImm || $op->imm ? " #" . $op->imm : "", $op->sym !== "" ? " " . $op->sym : "", $op->cond !== "" ? " " . $op->cond : "", $op->t1 >= 0 ? " b" . $op->t1 : "", $op->t2 >= 0 ? " b" . $op->t2 : "", "\n";
            }
        }
    }
}

if (\getenv('DUMP') !== false) {
    [$a] = genProgram((int)\getenv('DUMP'));
    dump($a);
    echo runProgram($a), "\n-- after\n";
    Inline::$always = 1000;
    Inline::$loopMax = 1000;
    linkProgram($a);
    dump($a);
    echo runProgram($a), "\n";
    exit(0);
}

$seeds = (int) ($argv[1] ?? 3000);
$bad = 0;
$inlined = 0;
$skipped = 0;
for ($seed = 0; $seed < $seeds; $seed++) {
    Inline::$always = $seed % 2 === 0 ? 1000 : 8;
    Inline::$loopMax = $seed % 2 === 0 ? 1000 : 64;
    [$a] = genProgram($seed);
    $want = runProgram($a);
    [$b] = genProgram($seed);
    try {
        $inlined += linkProgram($b) > 0 ? 1 : 0;
    } catch (\RuntimeException $e) {
        echo "seed $seed: link: " . $e->getMessage() . "\n";
        if (++$bad > 5) {
            break;
        }
        continue;
    }
    $got = runProgram($b);
    if ($want === 'fuel' || $got === 'fuel') {
        $skipped++;
        continue;
    }
    if ($want !== $got) {
        echo "MISMATCH seed $seed:\n  want $want\n  got  $got\n";
        if (++$bad > 5) {
            break;
        }
    }
}
echo $bad === 0 ? "inline ok: $seeds programs ($inlined inlined into, $skipped out of fuel)\n" : "inline FAIL: $bad\n";
exit($bad === 0 ? 0 : 1);
