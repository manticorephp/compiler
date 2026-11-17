<?php

namespace Compile\Native;

use Compile\Mir\Add;
use Compile\Mir\BitNot_;
use Compile\Mir\BitOp;
use Compile\Mir\Block;
use Compile\Mir\BoolConst;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\DoWhile_;
use Compile\Mir\Echo_;
use Compile\Mir\For_;
use Compile\Mir\FunctionDef;
use Compile\Mir\If_;
use Compile\Mir\IncDec;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Return_;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Ternary;
use Compile\Mir\Type;
use Compile\Mir\While_;

/**
 * MIR FunctionDef → LIR. Rejects (RuntimeException naming function, node kind
 * and type) anything outside the phase-1 subset of docs/design/native-backend.md.
 */
final class Lower
{
    public const FMT_INT = 'fmt_d';
    public const FMT_STR = 'fmt_s';

    /** @var array<string, string> cstring name → bytes incl. NUL, shared by every function */
    public array $cstrings = [self::FMT_INT => "%lld\0", self::FMT_STR => "%s\0"];
    /** @var array<string, string> literal → cstring name */
    private array $strNames = [];
    /** @var array<string, FunctionDef> PHP name → callee, the compiled set */
    private array $callees = [];

    private LirFunc $f;
    private LirBlock $cur;
    private string $fn = '';
    /** @var array<string, int> */
    private array $locals = [];
    /** @var array<int, bool> */
    private array $isLocal = [];
    /** @var int[] */
    private array $breakTo = [];
    /** @var int[] */
    private array $continueTo = [];

    /** @param FunctionDef[] $fns */
    public function __construct(array $fns)
    {
        foreach ($fns as $fd) {
            $this->callees[$fd->name] = $fd;
        }
    }

    /**
     * Functions reachable from `__main` over Call edges, `__main` first.
     * @return FunctionDef[]
     */
    public static function reachable(Module $m): array
    {
        /** @var array<string, FunctionDef> $byName */
        $byName = [];
        foreach ($m->functions as $fd) {
            $byName[$fd->name] = $fd;
        }
        if (!isset($byName['__main'])) {
            throw new \RuntimeException('native: no __main');
        }
        /** @var array<string, bool> $seen */
        $seen = ['__main' => true];
        /** @var FunctionDef[] $out */
        $out = [];
        /** @var string[] $work */
        $work = ['__main'];
        while (\count($work) > 0) {
            $name = \array_pop($work);
            $fd = $byName[$name];
            if ($fd->isExtern || $fd->isGenerator || $fd->ffiSymbol !== null) {
                throw new \RuntimeException('native: ' . $name . ': extern/generator/ffi function');
            }
            $out[] = $fd;
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while (\count($stack) > 0) {
                $n = \array_pop($stack);
                if ($n instanceof Call) {
                    $callee = $n->function;
                    if (!isset($byName[$callee])) {
                        throw new \RuntimeException('native: ' . $name . ': call to non-user function ' . $callee);
                    }
                    if (!isset($seen[$callee])) {
                        $seen[$callee] = true;
                        $work[] = $callee;
                    }
                }
                foreach ($n->children() as $c) {
                    $stack[] = $c;
                }
            }
        }
        return $out;
    }

    /** PHP function name → linker-safe symbol (no Mach-O `_` prefix). */
    public static function symbol(string $name): string
    {
        $out = 'php_';
        $len = \strlen($name);
        for ($i = 0; $i < $len; $i++) {
            $c = $name[$i];
            $o = \ord($c);
            if (($o >= 48 && $o <= 57) || ($o >= 65 && $o <= 90) || ($o >= 97 && $o <= 122) || $c === '_') {
                $out .= $c;
            } else {
                $out .= '$' . \bin2hex($c);
            }
        }
        return $out;
    }

    public function lowerFunction(FunctionDef $fd): LirFunc
    {
        $this->fn = $fd->name;
        $this->f = new LirFunc($fd->name, self::symbol($fd->name));
        $this->locals = [];
        $this->isLocal = [];
        $this->breakTo = [];
        $this->continueTo = [];
        if (!self::isScalar($fd->returnType) && $fd->returnType->kind !== Type::KIND_VOID) {
            $this->reject('return type', $fd->returnType->toString());
        }
        if (\count($fd->params) > 8) {
            $this->reject('more than 8 params', '');
        }
        $this->cur = $this->f->newBlock();
        $this->f->blocks[] = $this->cur;
        foreach ($fd->params as $i => $p) {
            if ($p->byRef || $p->variadic || !self::isScalar($p->type)) {
                $this->reject('param $' . $p->name, $p->type->toString());
            }
            $this->emit(new LirOp('param', $this->local($p->name), [], $i));
        }
        $this->stmt($fd->body);
        if (!$this->cur->terminated()) {
            $this->emit(new LirOp('ret'));
        }
        $this->prune();
        return $this->f;
    }

    private function prune(): void
    {
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($this->f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        /** @var array<int, bool> $live */
        $live = [];
        /** @var int[] $work */
        $work = [$this->f->blocks[0]->id];
        while (\count($work) > 0) {
            $id = \array_pop($work);
            if (isset($live[$id])) {
                continue;
            }
            $live[$id] = true;
            foreach ($byId[$id]->successors() as $s) {
                $work[] = $s;
            }
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        foreach ($this->f->blocks as $b) {
            if (isset($live[$b->id])) {
                $kept[] = $b;
            }
        }
        $this->f->blocks = $kept;
    }

    private static function isScalar(Type $t): bool
    {
        return $t->kind === Type::KIND_INT || $t->kind === Type::KIND_BOOL;
    }

    private function reject(string $what, string $type): never
    {
        throw new \RuntimeException('native: ' . $this->fn . ': unsupported ' . $what . ($type !== '' ? ' : ' . $type : ''));
    }

    private function rejectNode(Node $n): never
    {
        $this->reject($n->kind, $n->type->toString());
    }

    private function scalar(Node $n): void
    {
        if (!self::isScalar($n->type)) {
            $this->rejectNode($n);
        }
    }

    private function int(Node $n): void
    {
        if ($n->type->kind !== Type::KIND_INT) {
            $this->rejectNode($n);
        }
    }

    private function local(string $name): int
    {
        if (!isset($this->locals[$name])) {
            $v = $this->f->newVreg();
            $this->locals[$name] = $v;
            $this->isLocal[$v] = true;
        }
        return $this->locals[$name];
    }

    private function emit(LirOp $op): void
    {
        $this->cur->ops[] = $op;
    }

    /** Place `$b` next in layout; fall through from an open current block. */
    private function start(LirBlock $b): void
    {
        if (!$this->cur->terminated()) {
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $b->id));
        }
        $this->f->blocks[] = $b;
        $this->cur = $b;
    }

    private function br(LirBlock $b): void
    {
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $b->id));
    }

    private function cstring(string $s): string
    {
        if (!isset($this->strNames[$s])) {
            $name = 's' . \count($this->strNames);
            $this->strNames[$s] = $name;
            $this->cstrings[$name] = $s . "\0";
        }
        return $this->strNames[$s];
    }

    // ── statements ────────────────────────────────────────────────────

    private function stmt(Node $n): void
    {
        if ($n instanceof Block) {
            foreach ($n->stmts as $s) {
                $this->stmt($s);
            }
            return;
        }
        if ($n instanceof MemoryOp_) {
            return;
        }
        if ($n instanceof If_) {
            $then = $this->f->newBlock();
            $join = $this->f->newBlock();
            $else = $n->else !== null ? $this->f->newBlock() : $join;
            $this->cond($n->cond, $then, $else);
            $this->start($then);
            $this->stmt($n->then);
            if ($n->else !== null) {
                if (!$this->cur->terminated()) {
                    $this->br($join);
                }
                $this->start($else);
                $this->stmt($n->else);
            }
            $this->start($join);
            return;
        }
        if ($n instanceof While_) {
            $this->loop($n->cond, null, $n->body, false);
            return;
        }
        if ($n instanceof For_) {
            if ($n->init !== null) {
                $this->stmt($n->init);
            }
            $this->loop($n->cond, $n->step, $n->body, false);
            return;
        }
        if ($n instanceof DoWhile_) {
            $this->loop($n->cond, null, $n->body, true);
            return;
        }
        if ($n instanceof Break_ || $n instanceof Continue_) {
            $isBreak = $n instanceof Break_;
            $stack = $isBreak ? $this->breakTo : $this->continueTo;
            if ($n->level !== 1 || \count($stack) === 0) {
                $this->rejectNode($n);
            }
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $stack[\count($stack) - 1]));
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof Return_) {
            if ($n->value === null) {
                $this->emit(new LirOp('ret'));
            } else {
                $this->scalar($n->value);
                $this->emit(new LirOp('ret', -1, [$this->expr($n->value)]));
            }
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof Echo_) {
            foreach ($n->exprs as $e) {
                $this->echo($e);
            }
            return;
        }
        if ($n instanceof IncDec) {
            $this->int($n);
            $l = $this->local($n->name);
            $this->emit(new LirOp($n->op === '+' ? 'addi' : 'subi', $l, [$l], 1, true));
            return;
        }
        $this->expr($n);
    }

    /**
     * Rotated loop: body first, the test at the bottom, so an iteration costs
     * one conditional branch. `$bodyFirst` = do-while (no entry jump to the test).
     */
    private function loop(?Node $cond, ?Node $step, Block $body, bool $bodyFirst): void
    {
        $bodyB = $this->f->newBlock();
        $stepB = $step !== null ? $this->f->newBlock() : null;
        $testB = $this->f->newBlock();
        $exit = $this->f->newBlock();
        $cont = $stepB ?? $testB;
        if (!$bodyFirst) {
            $this->br($testB);
        }
        $this->start($bodyB);
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $cont->id;
        $this->stmt($body);
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        if ($stepB !== null && $step !== null) {
            $this->start($stepB);
            $this->stmt($step);
        }
        $this->start($testB);
        if ($cond === null) {
            $this->br($bodyB);
        } else {
            $this->cond($cond, $bodyB, $exit);
        }
        $this->start($exit);
    }

    private function echo(Node $e): void
    {
        if ($e instanceof StringConst) {
            if ($e->value === '') {
                return;
            }
            if (\str_contains($e->value, "\0")) {
                $this->reject('echo of a string with NUL', '');
            }
            $this->emit(new LirOp('echo_s', -1, [], 0, false, $this->cstring($e->value)));
            return;
        }
        if ($e instanceof BoolConst) {
            if ($e->value) {
                $this->emit(new LirOp('echo_s', -1, [], 0, false, $this->cstring('1')));
            }
            return;
        }
        $this->scalar($e);
        $v = $this->expr($e);
        $this->emit(new LirOp($e->type->kind === Type::KIND_BOOL ? 'echo_b' : 'echo_i', -1, [$v]));
    }

    // ── conditions: branch, never materialize ─────────────────────────

    private function cond(Node $n, LirBlock $t, LirBlock $f): void
    {
        if ($n instanceof BoolConst) {
            $this->br($n->value ? $t : $f);
            return;
        }
        if ($n instanceof Not_) {
            $this->cond($n->operand, $f, $t);
            return;
        }
        if ($n instanceof Cmp) {
            $this->cmp($n, '', $t->id, $f->id);
            return;
        }
        if ($n instanceof Ternary) {
            $this->scalar($n);
            $elseB = $this->f->newBlock();
            if ($n->then === null) {
                $this->cond($n->cond, $t, $elseB);
            } else {
                $thenB = $this->f->newBlock();
                $this->cond($n->cond, $thenB, $elseB);
                $this->start($thenB);
                $this->cond($n->then, $t, $f);
            }
            $this->start($elseB);
            $this->cond($n->else_, $t, $f);
            return;
        }
        if ($n instanceof Block && \count($n->stmts) > 0) {
            $last = \count($n->stmts) - 1;
            for ($i = 0; $i < $last; $i++) {
                $this->stmt($n->stmts[$i]);
            }
            $this->cond($n->stmts[$last], $t, $f);
            return;
        }
        $this->scalar($n);
        $v = $this->expr($n);
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $t->id, $f->id));
    }

    private const CONDS = ['<' => 'lt', '<=' => 'le', '>' => 'gt', '>=' => 'ge', '==' => 'eq', '===' => 'eq', '!=' => 'ne', '<>' => 'ne', '!==' => 'ne'];
    private const SWAPPED = ['lt' => 'gt', 'le' => 'ge', 'gt' => 'lt', 'ge' => 'le', 'eq' => 'eq', 'ne' => 'ne'];

    /** `$dst` === '' → fused cbr to t1/t2; else a cset into a fresh vreg (returned). */
    private function cmp(Cmp $n, string $dst, int $t1, int $t2): int
    {
        $lk = $n->left->type->kind;
        if (!self::isScalar($n->left->type) || $lk !== $n->right->type->kind || !isset(self::CONDS[$n->op])) {
            $this->reject('cmp ' . $n->op, $n->left->type->toString() . ', ' . $n->right->type->toString());
        }
        $cond = self::CONDS[$n->op];
        $left = $n->left;
        $right = $n->right;
        if (self::imm12($left) && !self::imm12($right)) {
            $left = $n->right;
            $right = $n->left;
            $cond = self::SWAPPED[$cond];
        }
        $a = $this->expr($left);
        $imm = self::imm12($right);
        /** @var int[] $srcs */
        $srcs = [$a];
        $k = 0;
        if ($imm) {
            $k = self::constOf($right);
        } else {
            $srcs[] = $this->expr($right);
        }
        if ($dst === '') {
            $this->emit(new LirOp('cbr', -1, $srcs, $k, $imm, '', $cond, $t1, $t2));
            return -1;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('cset', $d, $srcs, $k, $imm, '', $cond));
        return $d;
    }

    private static function constOf(Node $n): int
    {
        if ($n instanceof IntConst) {
            return $n->value;
        }
        if ($n instanceof BoolConst) {
            return $n->value ? 1 : 0;
        }
        return 0;
    }

    private static function imm12(Node $n): bool
    {
        if ($n instanceof BoolConst) {
            return true;
        }
        return $n instanceof IntConst && $n->value >= 0 && $n->value <= 4095;
    }

    // ── values ────────────────────────────────────────────────────────

    private function expr(Node $n): int
    {
        if ($n instanceof IntConst || $n instanceof BoolConst) {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('const', $d, [], self::constOf($n)));
            return $d;
        }
        if ($n instanceof LoadLocal) {
            $this->scalar($n);
            if (!isset($this->locals[$n->name])) {
                $this->reject('read of undefined $' . $n->name, '');
            }
            return $this->locals[$n->name];
        }
        if ($n instanceof StoreLocal) {
            $this->scalar($n->value);
            $v = $this->expr($n->value);
            $l = $this->local($n->name);
            $this->assign($l, $v);
            return $l;
        }
        if ($n instanceof Add || $n instanceof Sub) {
            $this->int($n);
            $this->scalar($n->left);
            $this->scalar($n->right);
            $isAdd = $n instanceof Add;
            $left = $n->left;
            $right = $n->right;
            if ($isAdd && $left instanceof IntConst && !($right instanceof IntConst)) {
                $left = $n->right;
                $right = $n->left;
            }
            if ($right instanceof IntConst && $right->value > -4096 && $right->value < 4096) {
                $a = $this->expr($left);
                $k = $right->value;
                $plus = $isAdd === ($k >= 0);
                $d = $this->f->newVreg();
                $this->emit(new LirOp($plus ? 'addi' : 'subi', $d, [$a], $k >= 0 ? $k : -$k, true));
                return $d;
            }
            return $this->binary($isAdd ? 'add' : 'sub', $left, $right);
        }
        if ($n instanceof Mul || $n instanceof Div || $n instanceof Mod) {
            $this->int($n);
            $this->scalar($n->left);
            $this->scalar($n->right);
            if ($n instanceof Mul) {
                return $this->binary('mul', $n->left, $n->right);
            }
            $a = $this->expr($n->left);
            $b = $this->expr($n->right);
            $r = $n->right;
            $safe = $r instanceof IntConst && $r->value !== 0 && $r->value !== -1;
            $d = $this->f->newVreg();
            $this->emit(new LirOp($n instanceof Div ? 'div' : 'mod', $d, [$a, $b], $safe ? 1 : 0));
            return $d;
        }
        if ($n instanceof BitOp) {
            $this->int($n);
            $this->int($n->left);
            $this->int($n->right);
            if ($n->op === 'shl' || $n->op === 'shr') {
                $a = $this->expr($n->left);
                $b = $this->expr($n->right);
                $r = $n->right;
                $safe = $r instanceof IntConst && $r->value >= 0 && $r->value <= 63;
                $d = $this->f->newVreg();
                $this->emit(new LirOp($n->op === 'shl' ? 'shl' : 'sar', $d, [$a, $b], $safe ? 1 : 0));
                return $d;
            }
            $ops = ['and' => 'and', 'or' => 'orr', 'xor' => 'eor'];
            if (!isset($ops[$n->op])) {
                $this->reject('bitop ' . $n->op, '');
            }
            return $this->binary($ops[$n->op], $n->left, $n->right);
        }
        if ($n instanceof Neg || $n instanceof BitNot_) {
            $this->int($n);
            $this->int($n->operand);
            $a = $this->expr($n->operand);
            $d = $this->f->newVreg();
            $this->emit(new LirOp($n instanceof Neg ? 'neg' : 'bnot', $d, [$a]));
            return $d;
        }
        if ($n instanceof Not_) {
            $this->scalar($n->operand);
            $a = $this->expr($n->operand);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$a], 0, true, '', 'eq'));
            return $d;
        }
        if ($n instanceof Cmp) {
            return $this->cmp($n, 'v', -1, -1);
        }
        if ($n instanceof Cast) {
            $this->scalar($n);
            $this->scalar($n->operand);
            $a = $this->expr($n->operand);
            if ($n->type->kind === Type::KIND_INT || $n->operand->type->kind === Type::KIND_BOOL) {
                return $a;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$a], 0, true, '', 'ne'));
            return $d;
        }
        if ($n instanceof Ternary) {
            $this->scalar($n);
            $d = $this->f->newVreg();
            $join = $this->f->newBlock();
            $elseB = $this->f->newBlock();
            if ($n->then === null) {
                $this->scalar($n->cond);
                $this->emit(new LirOp('mov', $d, [$this->expr($n->cond)]));
                $this->emit(new LirOp('cbr', -1, [$d], 0, true, '', 'ne', $join->id, $elseB->id));
            } else {
                $thenB = $this->f->newBlock();
                $this->cond($n->cond, $thenB, $elseB);
                $this->start($thenB);
                $this->scalar($n->then);
                $this->emit(new LirOp('mov', $d, [$this->expr($n->then)]));
                $this->br($join);
            }
            $this->start($elseB);
            $this->scalar($n->else_);
            $this->emit(new LirOp('mov', $d, [$this->expr($n->else_)]));
            $this->start($join);
            return $d;
        }
        if ($n instanceof IncDec) {
            $this->int($n);
            $l = $this->local($n->name);
            $op = $n->op === '+' ? 'addi' : 'subi';
            if ($n->prefix) {
                $this->emit(new LirOp($op, $l, [$l], 1, true));
                return $l;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$l]));
            $this->emit(new LirOp($op, $l, [$l], 1, true));
            return $d;
        }
        if ($n instanceof Call) {
            $fd = $this->callees[$n->function] ?? null;
            if ($fd === null || \count($n->args) !== \count($fd->params)) {
                $this->reject('call ' . $n->function, $n->type->toString());
            }
            /** @var int[] $args */
            $args = [];
            foreach ($n->args as $a) {
                $this->scalar($a);
                $args[] = $this->expr($a);
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('call', $d, $args, 0, false, self::symbol($fd->name)));
            return $d;
        }
        if ($n instanceof Block && \count($n->stmts) > 0) {
            $last = \count($n->stmts) - 1;
            for ($i = 0; $i < $last; $i++) {
                $this->stmt($n->stmts[$i]);
            }
            return $this->expr($n->stmts[$last]);
        }
        if ($n instanceof MemoryOp_ && $n->target !== null) {
            return $this->expr($n->target);
        }
        $this->rejectNode($n);
    }

    private function binary(string $op, Node $l, Node $r): int
    {
        $a = $this->expr($l);
        $b = $this->expr($r);
        $d = $this->f->newVreg();
        $this->emit(new LirOp($op, $d, [$a, $b]));
        return $d;
    }

    /** `local = v`: retarget the op that just produced temp `v` instead of copying it. */
    private function assign(int $l, int $v): void
    {
        if ($l === $v) {
            return;
        }
        $n = \count($this->cur->ops);
        if ($n > 0 && !isset($this->isLocal[$v])) {
            $p = $this->cur->ops[$n - 1];
            if ($p->dst === $v) {
                $this->cur->ops[$n - 1] = new LirOp($p->op, $l, $p->srcs, $p->imm, $p->hasImm, $p->sym, $p->cond, $p->t1, $p->t2);
                return;
            }
        }
        $this->emit(new LirOp('mov', $l, [$v]));
    }
}
