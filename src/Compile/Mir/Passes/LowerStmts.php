<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayElement_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\ClassDef;
use Compile\Mir\EnumDef;
use Compile\Mir\BoolConst;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Walk;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\Yield_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Param;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\CaughtValue_;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Parser\Ast\Program;

/**
 * Statements → MIR nodes.
 *
 * A trait on the one {@see LowerFromAst} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait LowerStmts
{
    private function lowerTryCatch(\Parser\Ast\TryCatchStmt $stmt): Node
    {
        $tryBody = $this->lowerStmtList($stmt->try->statements);
        $catches = [];
        foreach ($stmt->catches as $c) {
            $types = [];
            foreach ($c->types as $t) { $types[] = \ltrim($t, '\\'); $this->noteClassRef(\ltrim($t, '\\'), $stmt->span, 'soft'); }
            // The arm takes the thrown object's +1 out of `@__mir_thrown`
            // first: into its variable, or discarded (released) without one.
            $caught = new CaughtValue_($types, Type::obj(\count($types) > 0 ? $types[0] : 'Throwable'));
            $body = [$c->name === null ? $caught : new StoreLocal($c->name, $caught, $caught->type)];
            foreach ($this->lowerStmtList($c->body->statements) as $s) { $body[] = $s; }
            $catches[] = new MirCatch($types, $c->name, $body);
        }
        $finallyBody = [];
        $hasFinally = $stmt->finally !== null;
        if ($hasFinally) {
            $finallyBody = $this->lowerStmtList($stmt->finally->statements);
        }
        return new TryCatch_($tryBody, $catches, $finallyBody, $hasFinally, Type::void());
    }

    /**
     * A statement list that is not a Block (switch arm, try / catch / finally body): each statement
     * lowered as is, and `if (!class_exists('X')) { throw …; }` guards the rest of the list.
     * @param \Parser\Ast\Stmt[] $list
     * @return Node[]
     */
    private function lowerStmtList(array $list): array
    {
        $out = [];
        $pushed = 0;
        foreach ($list as $stmt) {
            // Resolved before lowering: lowering the condition may lower a helper and move the class scope.
            $eg = $stmt->kind === 'If' ? $this->earlyExitGuard($stmt) : '';
            $out[] = $this->lowerStmt($stmt);
            if ($stmt->kind === 'If') {
                if ($eg !== '') { $this->guardStack[] = $eg; $pushed = $pushed + 1; }
            }
        }
        for ($pi = 0; $pi < $pushed; $pi = $pi + 1) { \array_pop($this->guardStack); }
        return $out;
    }

    private function lowerBlockNode(\Parser\Ast\Block $block): Block
    {
        $stmts = [];
        $dead = false;
        $pushed = 0;
        foreach ($block->statements as $stmt) {
            // A LABEL re-enters the flow: `goto` may jump straight to it, so the
            // statements it heads are live no matter what precedes them (the
            // canonical early-exit idiom `return "pos"; neg: return "neg";`).
            // Skipping a label emitted a `br` to a block that was never defined.
            if ($dead && $stmt->kind !== 'Label') { continue; }
            $dead = false;
            $eg = $stmt->kind === 'If' ? $this->earlyExitGuard($stmt) : '';
            $lowered = $this->lowerStmt($stmt);
            $stmts[] = $lowered;
            // Drop statements after an UNCONDITIONAL terminator (php treats
            // them as dead too), up to the next label. Critical when a folded
            // static guard — `if (!function_exists('pcntl_signal')) { return; }`
            // — reduces to a bare `return`, leaving trailing code that names
            // symbols this build has no definition for (`[\SIGINT, …]`): never
            // lowering it avoids a spurious "unknown constant" on a branch that
            // can never run.
            if ($this->nodeAlwaysTerminates($lowered)) { $dead = true; }
            // `if (!class_exists('X')) { return; }` guards everything after it in this block.
            if ($stmt->kind === 'If') {
                if ($eg !== '') { $this->guardStack[] = $eg; $pushed = $pushed + 1; }
            }
        }
        for ($pi = 0; $pi < $pushed; $pi = $pi + 1) { \array_pop($this->guardStack); }
        return new Block($stmts, Type::void());
    }

    /** A guard call, a guard-valued local or an assignment of one: no `!` / `||` / comparison on the way, which would flip the polarity. */
    private function plainGuardLabel(\Parser\Ast\Expr $e): string
    {
        if ($e instanceof \Parser\Ast\Assign) { return $this->plainGuardLabel($e->value); }
        $k = $e->kind;
        if ($k !== 'Call' && $k !== 'StaticCall' && $k !== 'MethodCall' && $k !== 'Variable') { return ''; }
        $this->lastGuardPos = false;
        $l = $this->guardLabel($e);
        // A helper / local whose value is the NEGATION of a guard (`return !class_exists(..)`) is no positive guard.
        return $this->lastGuardPos ? $l : '';
    }

    /** Operand of `!`: a plain guard, or `a && b` with a plain guard among the conjuncts (it exits unless both hold). */
    private function plainOrAndGuardLabel(\Parser\Ast\Expr $e): string
    {
        if ($e instanceof \Parser\Ast\BinaryOp && $e->op === '&&') {
            $l = $this->plainOrAndGuardLabel($e->left);
            return $l !== '' ? $l : $this->plainOrAndGuardLabel($e->right);
        }
        return $this->plainGuardLabel($e);
    }

    private function earlyExitGuard(\Parser\Ast\IfStmt $s): string
    {
        $l = $this->negatedGuardLabel($s->condition);
        return ($l !== '' && $this->blockEndsInJump($s->then)) ? $l : '';
    }

    /**
     * Guard label when the condition being TRUE means the guard is FALSE (`!guard`, `guard === false`, or
     * a `||` with such a side): only then does an early exit leave the rest of the block guarded.
     */
    private function negatedGuardLabel(\Parser\Ast\Expr $e): string
    {
        if ($e instanceof \Parser\Ast\UnaryOp) { return $e->op === '!' ? $this->plainOrAndGuardLabel($e->operand) : ''; }
        if (!($e instanceof \Parser\Ast\BinaryOp)) { return ''; }
        if ($e->op === '||') {
            $l = $this->negatedGuardLabel($e->left);
            return $l !== '' ? $l : $this->negatedGuardLabel($e->right);
        }
        if ($e->op !== '===' && $e->op !== '==') { return ''; }
        if ($e->right instanceof \Parser\Ast\BoolLiteral && !$e->right->value) { return $this->plainGuardLabel($e->left); }
        if ($e->left instanceof \Parser\Ast\BoolLiteral && !$e->left->value) { return $this->plainGuardLabel($e->right); }
        return '';
    }

    /** Whether a lowered statement unconditionally leaves the block — a
     *  `return` / `throw` / `exit`, or a block ending in one (a folded static guard). */
    private function nodeAlwaysTerminates(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_RETURN || $k === Node::KIND_THROW) { return true; }
        if ($k === Node::KIND_CALL) { return $this->callIsExitNode($n); }
        if ($k === Node::KIND_BLOCK) {
            $ss = $n->stmts;
            $c = \count($ss);
            return $c > 0 && $this->nodeAlwaysTerminates($ss[$c - 1]);
        }
        return false;
    }

    private function callIsExitNode(Call $c): bool
    {
        $f = \strtolower($c->function);
        return $f === 'exit' || $f === 'die';
    }

    private function lowerStmt(\Parser\Ast\Stmt $stmt): Node
    {
        // Callable const-propagation is straight-line only: forget every
        // tracked variable across a control-flow boundary (a branch / loop may
        // rebind it on a path this linear scan can't see).
        $k = $stmt->kind;
        $cf = $k === 'If' || $k === 'While' || $k === 'For' || $k === 'DoWhile'
            || $k === 'Switch' || $k === 'Foreach' || $k === 'TryCatch';
        if ($cf) { $this->constCallables = []; }
        // Isolate `#[RefOut]` auto-viv inits produced WHILE lowering THIS
        // statement (a nested statement saves/restores its own, so an init from
        // an `if (preg_match(…,$m))` condition flushes at the `if`, not inside
        // its body). Flush them right before the statement that uses them.
        $savedInits = $this->pendingCallInits;
        $this->pendingCallInits = [];
        $node = $this->lowerStmtInner($stmt);
        $myInits = $this->pendingCallInits;
        $this->pendingCallInits = $savedInits;
        if ($cf) { $this->constCallables = []; }
        if ($node->line === 0) { $node->line = $stmt->span->line; }
        if ($myInits !== []) {
            $myInits[] = $node;
            return new Block($myInits, Type::void());
        }
        return $node;
    }

    /**
     * A WRITE statement whose target chain carries an index (or a receiver)
     * with a side effect — `$rows[$i++]['n'] = 7`, `unset($m[k()]['n'])`,
     * `$a[f()]['x'] .= 'y'`, `$a[f()]['c']++`, `mk()->n++` — evaluates that
     * part ONCE, into a `__lv_N` temp, before the statement, and the statement
     * then names the temp. php evaluates each dim once, left to right, before
     * the right-hand side. Without this the part ran once per use: a compound
     * assign lowers the target twice (read + store), and the emitter re-emits
     * every level of a nested base for its read, its copy-on-write separation
     * and its write-back ({@see EmitLlvmArrays::emitSeparatedArray},
     * {@see EmitLlvmBuiltins::vecWriteBack}) — `$i++` advanced three times.
     * The temps are unset after the statement, where php has destroyed them.
     * Statement context only; null when nothing needed hoisting.
     */
    private function hoistLvalueStmt(\Parser\Ast\Expr $e): ?Node
    {
        if ($e->kind === 'Call' && \count($e->args) > 1 && \strtolower(\ltrim($e->function, '\\')) === 'unset') {
            // `unset($a[f()], $b[g()])`: php evaluates a target's keys after it unset the targets before it
            $each = [];
            foreach ($e->args as $a) {
                $one = new \Parser\Ast\CallExpr($e->function, [$a], $e->span);
                $each[] = $this->hoistLvalueStmt($one) ?? $this->lowerExpr($one);
            }
            return new Block($each, Type::void());
        }
        // RE-ENTRANT: lowering a hoisted dim lowers any closure inside it on
        // the spot, and that body's statements come back here. Keep the
        // enclosing statement's pending temps and hand them back on exit.
        $outerHoist = $this->lvHoist;
        $outerTemps = $this->lvTemps;
        $this->lvHoist = [];
        $this->lvTemps = [];
        $r = $this->hoistLvalueStmtInner($e);
        $this->lvHoist = $outerHoist;
        $this->lvTemps = $outerTemps;
        return $r;
    }

    private function hoistLvalueStmtInner(\Parser\Ast\Expr $e): ?Node
    {
        $k = $e->kind;
        $rewritten = null;
        if ($k === 'Assign') {
            $rewritten = $this->hoistAssign($e);
        } elseif ($k === 'CompoundAssign') {
            $rewritten = $this->hoistCompound($e);
        } elseif ($k === 'IncDec') {
            $rewritten = $this->hoistIncDec($e);
        } elseif ($k === 'Call') {
            $rewritten = $this->hoistUnset($e);
        }
        if ($rewritten === null || $this->lvTemps === []) {
            $this->lvHoist = [];
            $this->lvTemps = [];
            return null;
        }
        $stmts = $this->lvHoist;
        $temps = $this->lvTemps;
        $this->lvHoist = [];
        $this->lvTemps = [];
        $this->stmtAssign = $rewritten;
        $stmts[] = $this->lowerExpr($rewritten);
        $loads = [];
        foreach ($temps as $t) { $loads[] = new LoadLocal($t, Type::unknown()); }
        $stmts[] = new Unset_($loads, Type::void());
        return new Block($stmts, Type::void());
    }

    private function hoistAssign(\Parser\Ast\Assign $e): ?\Parser\Ast\Expr
    {
        $t = $this->hoistLvChain($e->target);
        $v = $this->hoistLvValue($e->target, $e->value);
        // A yield value is only available after the resume: evaluate it before the
        // store's base, whose SSA values do not survive the resume switch.
        if ($v->kind === 'Yield' && $e->target->kind !== 'Variable') { $v = $this->lvTemp($v); }
        // php reads a plain-variable dim LATE (at the store, after the value):
        // `$a[$i] = $i++` keys on the NEW $i. Evaluate a value that writes
        // a variable first, so the store's own read of the dim sees the write.
        if ($e->target->kind === 'ArrayAccess' && $this->lvHasVarDim($e->target)
            && ($v->kind === 'IncDec' || $v->kind === 'Assign' || $v->kind === 'CompoundAssign')) {
            $v = $this->lvTemp($v);
        }
        if ($t === $e->target && $v === $e->value) { return null; }
        return new \Parser\Ast\Assign($t, $v, $e->span);
    }

    private function hoistCompound(\Parser\Ast\CompoundAssign $e): ?\Parser\Ast\Expr
    {
        $t = $this->hoistLvChain($e->target);
        $v = $this->hoistLvValue($e->target, $e->value);
        if ($t === $e->target && $v === $e->value) { return null; }
        return new \Parser\Ast\CompoundAssign($e->op, $t, $v, $e->span);
    }

    /**
     * `$k[X] = $k[Y] = v`: the outer store would load the container BEFORE the
     * inner store ran, and the inner store may promote / grow / separate that
     * buffer. php evaluates the dims, then the right-hand side, then the
     * dim-write — so a right-hand side that itself writes is evaluated into a
     * temp first and the store reads the container after it.
     */
    private function hoistLvValue(\Parser\Ast\Expr $target, \Parser\Ast\Expr $v): \Parser\Ast\Expr
    {
        $k = $v->kind;
        // A chain `$m[a] = $m[b] = $m[c] = v` nests: the same rule, one level in.
        if ($k === 'Assign') {
            $it = $this->hoistLvChain($v->target);
            $iv = $this->hoistLvValue($v->target, $v->value);
            if ($it !== $v->target || $iv !== $v->value) {
                $v = new \Parser\Ast\Assign($it, $iv, $v->span);
            }
        }
        $tk = $target->kind;
        if ($tk !== 'ArrayAccess' && $tk !== 'PropertyAccess' && $tk !== 'DynProp') { return $v; }
        if ($k !== 'Assign' && $k !== 'CompoundAssign' && $k !== 'IncDec') { return $v; }
        return $this->lvTemp($v);
    }

    private function hoistIncDec(\Parser\Ast\IncDec $e): ?\Parser\Ast\Expr
    {
        $t = $this->hoistLvChain($e->operand);
        if ($t === $e->operand) { return null; }
        return new \Parser\Ast\IncDec($e->op, $e->prefix, $t, $e->span);
    }

    private function hoistUnset(\Parser\Ast\CallExpr $e): ?\Parser\Ast\Expr
    {
        if (\strtolower(\ltrim($e->function, '\\')) !== 'unset') { return null; }
        $args = [];
        $changed = false;
        foreach ($e->args as $a) {
            $h = $this->hoistLvChain($a);
            if ($h !== $a) { $changed = true; }
            $args[] = $h;
        }
        if (!$changed) { return null; }
        return new \Parser\Ast\CallExpr($e->function, $args, $e->span);
    }

    private function lvHasVarDim(\Parser\Ast\Expr $e): bool
    {
        while ($e->kind === 'ArrayAccess') {
            if ($e->index !== null && $e->index->kind === 'Variable') { return true; }
            $e = $e->array;
        }
        return false;
    }

    /**
     * Expression-context twin of {@see hoistLvalueStmt}: `while ($w[f()]++ < 3)`,
     * `echo mk()->a[] = 5`. The dims / receiver are evaluated once into temps
     * and the Block answers the rewritten expression's value. The temps are
     * not unset (a value block ends in its value); they die with the frame.
     */
    private function hoistLvalueExpr(\Parser\Ast\Expr $e): ?Node
    {
        $k = $e->kind;
        if ($k !== 'Assign' && $k !== 'CompoundAssign' && $k !== 'IncDec') { return null; }
        $outerHoist = $this->lvHoist;
        $outerTemps = $this->lvTemps;
        $this->lvHoist = [];
        $this->lvTemps = [];
        $rewritten = $k === 'Assign' ? $this->hoistAssign($e)
            : ($k === 'CompoundAssign' ? $this->hoistCompound($e) : $this->hoistIncDec($e));
        $r = null;
        if ($rewritten !== null && $this->lvTemps !== []) {
            $stmts = $this->lvHoist;
            $this->lvHoist = [];
            $this->lvTemps = [];
            $stmts[] = $this->lowerExpr($rewritten);
            $r = new Block($stmts, Type::unknown());
        }
        $this->lvHoist = $outerHoist;
        $this->lvTemps = $outerTemps;
        return $r;
    }

    /** The target chain with every effectful dim / receiver replaced by a temp. */
    private function hoistLvChain(\Parser\Ast\Expr $e): \Parser\Ast\Expr
    {
        if ($e->kind === 'ArrayAccess') { return $this->hoistLvDim($e); }
        if ($e->kind === 'PropertyAccess') { return $this->hoistLvProp($e); }
        if ($e->kind === 'DynProp') { return $this->hoistLvDynProp($e); }
        return $e;
    }

    /** `$o->{f()}[g()] = v`: the receiver, then the NAME, are evaluated before
     *  the dims to their right — php's order is n, i, v. */
    private function hoistLvDynProp(\Parser\Ast\DynProp $e): \Parser\Ast\Expr
    {
        if ($e->nullsafe) { return $e; }
        $obj = $e->object;
        $ok = $obj->kind;
        if ($ok === 'ArrayAccess' || $ok === 'PropertyAccess' || $ok === 'DynProp') {
            $obj = $this->hoistLvChain($obj);
        } elseif (!$this->lvPure($obj)) {
            $obj = $this->lvTemp($obj);
        }
        $name = $e->name;
        if (!$this->lvPure($name)) { $name = $this->lvTemp($name); }
        if ($obj === $e->object && $name === $e->name) { return $e; }
        return new \Parser\Ast\DynProp($obj, $name, false, $e->span);
    }

    private function hoistLvDim(\Parser\Ast\ArrayAccess $e): \Parser\Ast\Expr
    {
        // `$GLOBALS[...]` has its own lowering, which reads the literal chain.
        if ($this->isGlobalsAccess($e)) { return $e; }
        $base = $this->hoistLvChain($e->array);
        $idx = $e->index;
        if ($idx !== null && !$this->lvPure($idx)) { $idx = $this->lvTemp($idx); }
        if ($base === $e->array && $idx === $e->index) { return $e; }
        return new \Parser\Ast\ArrayAccess($base, $idx, $e->span);
    }

    private function hoistLvProp(\Parser\Ast\PropertyAccess $e): \Parser\Ast\Expr
    {
        if ($e->nullsafe) { return $e; }
        $obj = $e->object;
        $ok = $obj->kind;
        if ($ok === 'ArrayAccess' || $ok === 'PropertyAccess' || $ok === 'DynProp') {
            $obj = $this->hoistLvChain($obj);
        } elseif (!$this->lvPure($obj)) {
            // An object is a handle: evaluating the receiver into a temp is
            // exactly what php's one evaluation does.
            $obj = $this->lvTemp($obj);
        }
        if ($obj === $e->object) { return $e; }
        return new \Parser\Ast\PropertyAccess($obj, $e->property, false, $e->span);
    }

    /** Evaluate `$e` now, into a fresh temp; the chain names the temp. */
    private function lvTemp(\Parser\Ast\Expr $e): \Parser\Ast\Expr
    {
        $name = '__lv_' . (string)$this->lvCounter;
        $this->lvCounter = $this->lvCounter + 1;
        $v = $this->lowerExpr($e);
        $this->lvHoist[] = new StoreLocal($name, $v, $v->type);
        $this->lvTemps[] = $name;
        return new \Parser\Ast\Variable($name, $e->span);
    }

    /** A dim / receiver whose evaluation has no effect and whose value cannot
     *  change inside the statement's own chain. */
    private function storesLocal(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) { return true; }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($this->storesLocal($c, $name)) { return true; }
        }
        return false;
    }

    private function lvPure(\Parser\Ast\Expr $e): bool
    {
        $k = $e->kind;
        return $k === 'Variable' || $k === 'IntLiteral' || $k === 'FloatLiteral'
            || $k === 'StringLiteral' || $k === 'BoolLiteral' || $k === 'NullLiteral'
            || $k === 'MagicConstant' || $k === 'Identifier' || $k === 'StaticAccess';
    }
    /**
     * `yield from $src;` as a statement: its temps (the inner generator, the walk's key and value) die with it, as in php.
     * Left owned to the scope's exit, every later yield's raise pad dropped all of them again: quadratic in the number of
     * `yield from` of a long body (a Twig template's `doDisplay`). The value is unused, so `getReturn()` is not read.
     */
    private function releaseYieldFromTemps(Node $lowered): Node
    {
        $genStore = null;
        $fe = null;
        if ($lowered instanceof Block && \count($lowered->stmts) === 3) {
            $s0 = $lowered->stmts[0];
            $s1 = $lowered->stmts[1];
            if ($s0 instanceof StoreLocal && $s1 instanceof Foreach_) {
                $genStore = $s0;
                $fe = $s1;
            }
        } elseif ($lowered instanceof Foreach_) {
            $fe = $lowered;
        }
        if ($fe === null || $fe->keyVar === null) {
            return $lowered;
        }
        $dead = [new LoadLocal($fe->keyVar, Type::unknown()), new LoadLocal($fe->valueVar, Type::unknown())];
        if ($genStore === null) {
            return new Block([$fe, new Unset_($dead, Type::void())], Type::void());
        }
        $dead[] = new LoadLocal($genStore->name, Type::unknown());
        return new Block([$genStore, $fe, new Unset_($dead, Type::void())], Type::void());
    }

    private function lowerStmtInner(\Parser\Ast\Stmt $stmt): Node
    {
        if ($stmt->kind === 'Expression') {
            $se = $this->discardedIncDec($stmt->expr);
            $hoisted = $this->hoistLvalueStmt($se);
            if ($hoisted !== null) { return $hoisted; }
            $outerValueTemps = $this->valueTemps;
            $this->valueTemps = [];
            $this->stmtAssign = $se;
            $lowered = $this->lowerExpr($se);
            if ($se->kind === 'Yield' && $this->yieldFrom($se)) { $lowered = $this->releaseYieldFromTemps($lowered); }
            $valueTemps = $this->valueTemps;
            $this->valueTemps = $outerValueTemps;
            // `(void) f();` — the cast lowered away, so mark the call itself so
            // the #[\NoDiscard] check stays quiet for it.
            if ($this->isVoidCastExpr($stmt->expr)) { $this->markVoidCast($lowered); }
            // Inline `/** @var T $x */` on a local binding seeds the slot type
            // (a per-declaration annotation InferTypes honors — element types a
            // bare `array` local can't carry, e.g. `@var array<string, Type>`).
            if ($stmt->docComment !== null && $lowered instanceof StoreLocal) {
                $vt = $this->docTagType($stmt->docComment, '@var', $lowered->name);
                // The unnamed form only: `@var T $m` names ANOTHER variable and says nothing about this one.
                if ($vt === null && !\preg_match('/@var\s[^$@]*\$[A-Za-z_]/', $stmt->docComment)) { $vt = $this->docTagType($stmt->docComment, '@var', ''); }
                if ($vt !== null) {
                    // (a claim that resolves to no type — `Cls::*`, a template name — says nothing: the slot keeps the value's type, not `unknown`)
                    $dt = $this->lowerTypeHint($vt);
                    if ($dt->kind !== Type::KIND_UNKNOWN) {
                        $lowered->declaredType = $dt;
                    }
                    // `/** @var Box<float> $b */ $b = new Box();` — the binding is
                    // written on the SLOT (PHP has no syntax for it on `new`), so
                    // this is the one place the two meet, and the only one that
                    // owns BOTH: construct the reified class here, and type the
                    // slot as it. {@see LowerReify}
                    $this->reifiedNew($lowered);
                }
            }
            if ($valueTemps !== []) {
                // php destroys the stored value's temporary at the end of the statement.
                $loads = [];
                // A speculative lowering of a closure body can leave a name behind
                // whose store never reached the tree: unset only what is defined here.
                foreach ($valueTemps as $t) {
                    if ($this->storesLocal($lowered, $t)) { $loads[] = new LoadLocal($t, Type::unknown()); }
                }
                if ($loads === []) { return $lowered; }
                return new Block([$lowered, new Unset_($loads, Type::void())], Type::void());
            }
            return $lowered;
        }
        if ($stmt->kind === 'Echo') {
            $items = [];
            foreach ($stmt->exprs as $e) {
                $items[] = $this->lowerExpr($e);
            }
            return new Echo_($items, Type::void());
        }
        if ($stmt->kind === 'Return') {
            $value = $stmt->value === null ? null : $this->lowerReturnValue($stmt->value);
            return new Return_($value, Type::void());
        }
        if ($stmt->kind === 'If')       { return $this->lowerIf($stmt); }
        if ($stmt->kind === 'While')    { return $this->lowerWhile($stmt); }
        if ($stmt->kind === 'For')      { return $this->lowerFor($stmt); }
        if ($stmt->kind === 'DoWhile')  { return $this->lowerDoWhile($stmt); }
        if ($stmt->kind === 'Switch')   { return $this->lowerSwitch($stmt); }
        if ($stmt->kind === 'Foreach')  { return $this->lowerForeach($stmt); }
        if ($stmt->kind === 'Break')    { return new Break_((int)($stmt->level ?? 1)); }
        if ($stmt->kind === 'Continue') { return new Continue_((int)($stmt->level ?? 1)); }
        if ($stmt->kind === 'Goto')     { return new Goto_($stmt->label, Type::void()); }
        if ($stmt->kind === 'Label')    { return new Label_($stmt->name, Type::void()); }
        if ($stmt->kind === 'StaticLocal') { return $this->lowerStaticLocal($stmt); }
        if ($stmt->kind === 'Global') { return $this->lowerGlobal($stmt); }
        if ($stmt->kind === 'Throw') { return new Throw_($this->lowerExpr($stmt->expr), Type::void()); }
        if ($stmt->kind === 'TryCatch') { return $this->lowerTryCatch($stmt); }
        // Declared at the top level instead ({@see hoistNestedDecls}).
        if (($stmt->kind === 'Function' || $stmt->kind === 'Class') && $this->isHoistedNestedDecl($stmt)) {
            return new Block([], Type::void());
        }
        return $this->lowerFail('lower.unsupported', 'unsupported statement kind ' . $stmt->kind, $stmt->span,
            'MIR.lower: unsupported statement kind ' . $stmt->kind
            . ' in ' . $stmt->span->file . ' on line ' . (string)$stmt->span->line);
    }

    /**
     * A `yield` in an arm the fold drops still makes the function a generator (php decides at compile time):
     * `function g() { if (false) { yield 1; } }` returns an empty Generator.
     */
    private function deadArmYields(\Parser\Ast\IfStmt $stmt): void
    {
        if ($this->sawYield) {
            return;
        }
        $w = new \Analyze\AstWalk(true);
        $w->stmts([$stmt]);
        foreach ($w->exprs as $e) {
            if ($e instanceof \Parser\Ast\YieldExpr) {
                $this->sawYield = true;
                return;
            }
        }
    }

    /**
     * Desugar `if cond { a } elseif c1 { b1 } elseif c2 { b2 } else { e }`
     * into `if cond { a } else { if c1 { b1 } else { if c2 { b2 } else { e } } }`.
     * Keeps the IR shape uniform and analysis straightforward.
     */
    private function lowerIf(\Parser\Ast\IfStmt $stmt): Node
    {
        // Statically-foldable guard (function_exists / defined / bool over
        // && || !): lower ONLY the live branch, so a dead branch's
        // unresolvable symbols — an undefined constant like SIGINT behind
        // `defined('SIGINT')` — never reach codegen. Same fold flattenConstantIfs
        // applies at top level, extended here to nested (method-body) `if`s.
        $gl = $this->ifGuardLabel($stmt);
        $live = $this->constIfBranch($stmt);
        $dead = $live !== null || $this->foldGuard($stmt->condition) === self::GUARD_FALSE;
        foreach ($stmt->elseifs as $pair) {
            $dead = $dead || $this->foldGuard($pair->condition) === self::GUARD_FALSE;
        }
        if ($dead) {
            $this->deadArmYields($stmt);
        }
        if ($live !== null) {
            $stmts = [];
            if ($gl !== '') { $this->guardStack[] = $gl; }
            foreach ($live as $s) { $stmts[] = $this->lowerStmt($s); }
            if ($gl !== '') { \array_pop($this->guardStack); }
            return new Block($stmts, Type::void());
        }
        // Not every arm folds — but the ones that fold FALSE are still dead, and
        // dropping them individually matters: symfony guards
        // `if (function_exists('cli_set_process_title')) … elseif
        // (function_exists('setproctitle')) … elseif ($runtimeCheck) …`, and the
        // whole chain used to survive because the LAST arm is not foldable. The
        // dead arms then referenced functions this build has no definition for
        // and the link failed on an undefined symbol. Prune arm by arm; only a
        // chain in which EVERY arm folds is resolved by constIfBranch above.
        /** @var \Parser\Ast\Expr[] $armConds */
        $armConds = [];
        /** @var \Parser\Ast\Block[] $armBodies */
        $armBodies = [];
        if ($this->foldGuard($stmt->condition) !== self::GUARD_FALSE) {
            $armConds[] = $stmt->condition;
            $armBodies[] = $stmt->then;
        }
        foreach ($stmt->elseifs as $pair) {
            if ($this->foldGuard($pair->condition) === self::GUARD_FALSE) { continue; }
            $armConds[] = $pair->condition;
            $armBodies[] = $pair->body;
        }
        $else_ = $stmt->else === null ? null : $this->lowerBlockGuarded($stmt->else, $gl);
        $n = \count($armConds);
        if ($n === 0) {
            // Every arm is statically dead — only the `else` can run.
            return $else_ === null ? new Block([], Type::void()) : $else_;
        }
        for ($i = $n - 1; $i >= 1; $i = $i - 1) {
            $nested = new If_(
                $this->lowerExpr($armConds[$i]),
                $this->lowerBlockGuarded($armBodies[$i], $gl),
                $else_,
            );
            $else_ = new Block([$nested], Type::void());
        }
        return new If_(
            $this->lowerExpr($armConds[0]),
            $this->lowerBlockGuarded($armBodies[0], $gl),
            $else_,
        );
    }

    private function lowerWhile(\Parser\Ast\WhileStmt $stmt): While_
    {
        $cond = $this->lowerExpr($stmt->condition);
        $body = $this->lowerBlockNode($stmt->body);
        return new While_($cond, $body);
    }

    private function lowerFor(\Parser\Ast\ForStmt $stmt): For_
    {
        $init = $this->lowerForClause($stmt->init);
        $cond = $stmt->condition === null ? null : $this->lowerExpr($stmt->condition);
        $step = $this->lowerForClause($stmt->update);
        $body = $this->lowerBlockNode($stmt->body);
        return new For_($init, $cond, $step, $body);
    }

    /**
     * Lower a for-clause expression list: null when empty, the single node
     * when one, else a Block evaluating each in sequence (side effects only).
     *
     * @param \Parser\Ast\Expr[] $exprs
     */
    private function lowerForClause(array $exprs): ?Node
    {
        if (\count($exprs) === 0) { return null; }
        // Each clause expression is a statement (its value is discarded), so a
        // write target's effectful dims are hoisted INSIDE it — re-run with the
        // step on every iteration, not once before the loop.
        if (\count($exprs) === 1) { return $this->lowerClauseExpr($exprs[0]); }
        $stmts = [];
        foreach ($exprs as $e) { $stmts[] = $this->lowerClauseExpr($e); }
        return new Block($stmts, Type::void());
    }

    /** A discarded `x++` is `++x`: no old value to keep. */
    private function discardedIncDec(\Parser\Ast\Expr $e): \Parser\Ast\Expr
    {
        if ($e->kind !== 'IncDec' || $e->prefix) { return $e; }
        return new \Parser\Ast\IncDec($e->op, true, $e->operand, $e->span);
    }

    private function lowerClauseExpr(\Parser\Ast\Expr $e): Node
    {
        $e = $this->discardedIncDec($e);
        $h = $this->hoistLvalueStmt($e);
        return $h ?? $this->lowerExpr($e);
    }

    /**
     * `foreach ($o->$name as &$v)`, `foreach (self::${$name}['k'] as &$v)`: a computed name has no slot to re-read per
     * element, so a reference to it is bound first, as php does: `$t = &$o->$name; foreach ($t as &$v) …; unset($t)`.
     * Null when the subject has no such base. Native only: LLVM's `=&` has no slot of a computed instance property.
     */
    private function lowerForeachDynRef(\Parser\Ast\ForeachStmt $stmt): ?Node
    {
        $cur = $stmt->expr;
        while ($cur->kind === 'ArrayAccess') { $cur = $this->arrayAccessBase($this->asArrayAccess($cur)); }
        if ($cur->kind !== 'DynProp' && $cur->kind !== 'DynamicStaticProp') { return null; }
        $tmp = LowerFromAst::FE_DYN_REF_PREFIX . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $stmts = [];
        if ($cur->kind === 'DynamicStaticProp') {
            $stmts[] = $this->lowerDynStaticRef($this->asDynStaticProp($cur), $tmp);
        } else {
            $dp = $this->lowerExpr($cur);
            if (!$dp instanceof DynProp_) { return null; }
            if ($dp->object->kind !== Node::KIND_LOAD_LOCAL) {
                $stmts[] = new StoreLocal($tmp . '_o', $dp->object, Type::void());
                $dp->object = new LoadLocal($tmp . '_o', Type::unknown());
            }
            $stmts[] = new RefAddr_($tmp, $dp, Type::cell());
        }
        $subject = $this->substSubjectBase($stmt->expr, \Parser\Ast\Expr::variable($tmp, $stmt->span));
        $loop = $this->lowerForeach(new \Parser\Ast\ForeachStmt($subject, $stmt->key, $stmt->value, true, $stmt->body, $stmt->span));
        self::unsetOnExit($loop, 0, $tmp);
        $stmts[] = $loop;
        $stmts[] = new Unset_([new LoadLocal($tmp, Type::unknown())], Type::void());
        return new Block($stmts, Type::void());
    }

    /** `$e` with the base under its index chain replaced by `$base`. */
    private function substSubjectBase(\Parser\Ast\Expr $e, \Parser\Ast\Expr $base): \Parser\Ast\Expr
    {
        if ($e->kind !== 'ArrayAccess') { return $base; }
        $aa = $this->asArrayAccess($e);
        return \Parser\Ast\Expr::arrayAccess($this->substSubjectBase($this->arrayAccessBase($aa), $base), $this->arrayAccessIndex($aa), $e->span);
    }

    /** `unset($name)` before every `break` / `continue` under `$n` that leaves it (`$depth` loops entered so far). */
    private static function unsetOnExit(Node $n, int $depth, string $name): void
    {
        if ($n instanceof Block) {
            $n->stmts = self::unsetOnExitList($n->stmts, $depth, $name);
            return;
        }
        if ($n instanceof \Compile\Mir\TryCatch_) {
            $n->tryBody = self::unsetOnExitList($n->tryBody, $depth, $name);
            foreach ($n->catches as $c) { $c->body = self::unsetOnExitList($c->body, $depth, $name); }
            $n->finallyBody = self::unsetOnExitList($n->finallyBody, $depth, $name);
            return;
        }
        if ($n instanceof \Compile\Mir\Switch_) {
            foreach ($n->arms as $arm) { $arm->body = self::unsetOnExitList($arm->body, $depth + 1, $name); }
            return;
        }
        if ($n instanceof Foreach_ || $n instanceof \Compile\Mir\While_ || $n instanceof \Compile\Mir\DoWhile_ || $n instanceof \Compile\Mir\For_) {
            $depth = $depth + 1;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { self::unsetOnExit($c, $depth, $name); }
    }

    /**
     * @param Node[] $stmts
     * @return Node[]
     */
    private static function unsetOnExitList(array $stmts, int $depth, string $name): array
    {
        /** @var Node[] $out */
        $out = [];
        foreach ($stmts as $s) {
            if (($s instanceof Break_ && $s->level > $depth) || ($s instanceof Continue_ && $s->level > $depth)) {
                $out[] = new Unset_([new LoadLocal($name, Type::unknown())], Type::void());
            } else {
                self::unsetOnExit($s, $depth, $name);
            }
            $out[] = $s;
        }
        return $out;
    }

    private function lowerForeach(\Parser\Ast\ForeachStmt $stmt): Node
    {
        // `foreach ($$name as &$x)`: iterate a copy and write it back, as the name is a runtime value.
        if ($stmt->valueByRef && $stmt->expr->kind === 'VarVar') {
            $tmp = '__vvfe' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $tv = \Parser\Ast\Expr::variable($tmp, $stmt->span);
            $inner = new \Parser\Ast\ForeachStmt($tv, $stmt->key, $stmt->value, true, $stmt->body, $stmt->span);
            return new Block([
                $this->lowerExpr(\Parser\Ast\Expr::assign($tv, $stmt->expr, $stmt->span)),
                $this->lowerForeach($inner),
                $this->lowerExpr(\Parser\Ast\Expr::assign($stmt->expr, $tv, $stmt->span)),
            ], Type::void());
        }
        if ($stmt->valueByRef && \Manticore\CompileArgs::$backend === 'native') {
            $dyn = $this->lowerForeachDynRef($stmt);
            if ($dyn !== null) { return $dyn; }
        }
        $array = $this->lowerExpr($stmt->expr);
        // php lets a foreach bind into ANY assignable target, not just a
        // variable: `foreach ($item as $stub->class => $stub->position)` is
        // symfony/var-dumper's Data::__construct. Foreach_ carries its bindings
        // as local NAMES, so a non-variable target binds a synthetic local and
        // is re-materialised by a store at the top of the body — the same shape
        // the list-destructuring pattern below already uses.
        //
        // Before this, `$stmt->key->name` simply read a property PropertyAccess
        // does not have and passed the null on to a string-typed parameter: a
        // warning plus a TypeError under Zend, a SIGSEGV once self-built.
        /** @var Node[] $bind */
        $bind = [];
        $keyVar = null;
        // A `static` / `global` variable lives in a module cell, not in the loop's
        // slot: bind a synthetic local and store it through the ordinary
        // assignment, which knows the cell.
        $fnKey = $this->currentLowerClass . '::' . $this->currentLowerFn;
        if ($stmt->key !== null) {
            if ($stmt->key->kind === 'Variable' && !isset($this->cellDecls[$fnKey][$this->varName($stmt->key)])) {
                $keyVar = $this->varName($stmt->key);
            } else {
                $keyVar = '__fe_key_' . (string)$this->destrCounter;
                $this->destrCounter = $this->destrCounter + 1;
                $bind[] = $this->storeToTarget(
                    $stmt->key, new LoadLocal($keyVar, Type::unknown()));
            }
        }
        // A by-REFERENCE binding into a non-variable target would alias the
        // synthetic local, not the target, so writes through it would be lost —
        // refuse it rather than compile something silently wrong.
        if ($stmt->valueByRef && $stmt->value->kind !== 'Variable') {
            return $this->lowerFail('lower.unsupported',
                'unsupported: foreach cannot bind BY REFERENCE into anything but a '
                . 'variable — the alias would reach a temporary, not the target.', $stmt->span);
        }
        // List-destructuring value pattern — `foreach ($x as [$a, $b])` /
        // `foreach ($x as ['k' => $v])`: the value binding can't name the
        // pattern's several targets, so bind each element to a synthetic local
        // and destructure it into the pattern at the top of the body.
        if ($stmt->value->kind === 'ArrayLit') {
            $tmp = '__fe_val_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $destr = $this->lowerDestructure($stmt->value, new LoadLocal($tmp, Type::unknown()));
            $body = $this->lowerBlockNode($stmt->body);
            $stmts = $bind;
            $stmts[] = $destr;
            foreach ($body->stmts as $s) { $stmts[] = $s; }
            return $this->hoistForeachSubject(
                new Foreach_($array, $keyVar, $tmp, $stmt->valueByRef, new Block($stmts, Type::void())));
        }
        if ($stmt->value->kind === 'Variable'
            && ($stmt->valueByRef || !isset($this->cellDecls[$fnKey][$this->varName($stmt->value)]))) {
            $valueVar = $this->varName($stmt->value);
        } else {
            $valueVar = '__fe_val_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $bind[] = $this->storeToTarget(
                $stmt->value, new LoadLocal($valueVar, Type::unknown()));
        }
        $body = $this->lowerBlockNode($stmt->body);
        if ($bind !== []) {
            $stmts = $bind;
            foreach ($body->stmts as $s) { $stmts[] = $s; }
            $body = new Block($stmts, Type::void());
        }
        if ($stmt->valueByRef) {
            $bound = $this->foreachBindingCapturedRef($array, $keyVar, $valueVar, $body);
            if ($bound !== null) { return $bound; }
        }
        // `foreach ($config as $name => $config)`: php iterates the array the
        // variable held when the loop began, and the binding overwrites only the
        // variable. Iterating the slot itself read each bound VALUE back as the
        // subject (symfony routing's ContentLoaderTrait counted keys 0, 1, …).
        if (!$stmt->valueByRef && $stmt->expr->kind === 'Variable') {
            $sn = $this->varName($stmt->expr);
            if ($sn === $valueVar || $sn === $keyVar) {
                $tmp = '__fe_snap_' . (string)$this->destrCounter;
                $this->destrCounter = $this->destrCounter + 1;
                return new Block([
                    new StoreLocal($tmp, $array, Type::void()),
                    new Foreach_(new LoadLocal($tmp, Type::unknown()), $keyVar, $valueVar, false, $body),
                ], Type::void());
            }
        }
        return $this->hoistForeachSubject(
            new Foreach_($array, $keyVar, $valueVar, $stmt->valueByRef, $body));
    }

    /**
     * `foreach ($xs as $k => &$v)` whose `$v` a closure in the body captures BY
     * REFERENCE: each iteration binds `$v = &$xs[$k]`, as php does.
     *
     * A by-ref loop variable is otherwise a COPY written back into the element
     * at the step. A closure capturing `&$v` captured that one copy's box, so
     * every closure of the loop shared it and saw the last element (symfony's
     * EventDispatcher::optimizeListeners wraps each lazy listener this way, and
     * every wrapper called the last listener), and the write-back stored the
     * box ADDRESS into the element. The element reference ({@see RefAddr_}) is
     * a box of its own per element, so the loop iterates under a dummy value
     * name and {@see Foreach_::$bindRef} drops the write-back.
     *
     * A subject that is not a variable, property or element is bound to a local
     * first: php's by-ref loop over a temporary walks a copy of it too.
     * ponytail: a property / element subject is re-evaluated for the binding;
     * an index with side effects would run twice.
     */
    private function foreachBindingCapturedRef(Node $array, ?string $keyVar, string $valueVar, Block $body): ?Node
    {
        $ls = new \Compile\Mir\LocalSlots();
        $ls->collectByRefCaptured($body);
        if (!isset($ls->byRefCaptured[$valueVar])) { return null; }
        return $this->foreachBindRef($array, $keyVar, $valueVar, $body);
    }

    /**
     * The `$v = &$xs[$k]` form of a by-ref foreach ({@see foreachBindingCapturedRef}),
     * built from the LOWERED subject: also applied after lowering to a loop
     * whose value variable a reference is taken to anywhere in the function
     * ({@see LowerFromAst::bindRefTakenForeachVars}).
     */
    private function foreachBindRef(Node $array, ?string $keyVar, string $valueVar, Block $body): Node
    {
        $n = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $pre = [];
        $sk = $array->kind;
        if ($sk === Node::KIND_LOAD_LOCAL || $sk === Node::KIND_PROPERTY_ACCESS || $sk === Node::KIND_ARRAY_ACCESS || $sk === Node::KIND_STATIC_PROP) {
            // the body's `$v = &$subject[$k]` re-reads the subject per element: a chain over a computed object
            // (`foreach (mk()->arr as &$v)`) has that object evaluated once, into a local, as php does
            $up = null;
            $bot = $array;
            while ($bot->kind === Node::KIND_PROPERTY_ACCESS || $bot->kind === Node::KIND_ARRAY_ACCESS) {
                $up = $bot;
                $bot = $bot->kind === Node::KIND_PROPERTY_ACCESS ? self::asPropertyAccessNode($bot)->object : self::asArrayAccessNode($bot)->array;
            }
            if ($up !== null && $bot->kind !== Node::KIND_LOAD_LOCAL && $bot->kind !== Node::KIND_STATIC_PROP) {
                $tmp = '__fe_rb_' . $n;
                $pre[] = new StoreLocal($tmp, $bot, Type::void());
                if ($up->kind === Node::KIND_PROPERTY_ACCESS) {
                    self::asPropertyAccessNode($up)->object = new LoadLocal($tmp, Type::unknown());
                } else {
                    self::asArrayAccessNode($up)->array = new LoadLocal($tmp, Type::unknown());
                }
            }
            $base = \Compile\Mir\NodeClone::node($array);
        } else {
            $tmp = '__fe_rb_' . $n;
            $pre[] = new StoreLocal($tmp, $array, Type::void());
            $array = new LoadLocal($tmp, Type::unknown());
            $base = new LoadLocal($tmp, Type::unknown());
        }
        $kv = $keyVar ?? '__fe_rk_' . $n;
        $lv = new ArrayAccess_($base, new LoadLocal($kv, Type::unknown()), Type::unknown());
        $stmts = [new RefAddr_($valueVar, $lv, $lv->type)];
        foreach ($body->stmts as $s) { $stmts[] = $s; }
        $fe = new Foreach_($array, $kv, '__fe_rv_' . $n, true, new Block($stmts, Type::void()));
        $fe->bindRef = true;
        if ($pre === []) { return $fe; }
        $pre[] = $fe;
        return new Block($pre, Type::void());
    }

    /**
     * Bind a CALL subject to a synthetic local: `foreach (f() as $v)` becomes
     * `$__fe_subj_N = f(); foreach ($__fe_subj_N as $v)`.
     *
     * A call hands back a +1 owned value (the return convention), but a subject
     * written inline is a TEMP with no owner — no store to release at scope
     * exit, and emitForeach never released it either, so every iteration of an
     * enclosing loop leaked the whole container. `Walk::children` alone (64 call
     * sites, all `foreach (Walk::children($n) as $c)`) leaked ~30M arrays in a
     * self-build. Naming the temp puts it back on the one path that already owns
     * this: InsertMemoryOps sees a plain owned store and releases it — and a
     * re-entered foreach releases the previous value on the overwrite.
     *
     * …and a normalized CONDITIONAL, which is a +1 producer by exactly the same
     * contract: the emitter gives every covered arm a retain of the result type
     * ({@see EmitLlvmControl::armRetainPostBox}), so `foreach ($this->params ??
     * [] as $p)` took an `__mir_array_retain_obj` on the property's buffer that
     * nothing ever gave back — one reference per CALL, on a container that
     * outlives the loop. `Codegen\Llvm\FunctionDef::block()` is the shape, and
     * one buffer there reached rc 28 with 28 retains and no release.
     *
     * NOT gated on {@see CondOwn::armsCoverable}: this runs during LOWERING,
     * before `InferTypes`, so every arm still types `unknown` and that
     * type-only predicate answers no for everything. Hoisting only gives the
     * value a NAME; whether the local earns a release stays `InsertMemoryOps`'s
     * decision, taken later through `isOwnedCond` — the same division the CALL
     * kinds above already rely on, and the reason they are hoisted
     * unconditionally too.
     *
     * Only call kinds and conditionals are hoisted. A borrow producer (local /
     * property / element read) is owned elsewhere and must NOT be released
     * here, and an array literal is arena-confined (the arena reclaims it).
     */
    private function hoistForeachSubject(Foreach_ $fe): Node
    {
        $k = $fe->array->kind;
        $isCond = \Compile\Mir\CondOwn::isConditional($fe->array);
        if (!$isCond
            && $k !== Node::KIND_CALL && $k !== Node::KIND_METHOD_CALL
            && $k !== Node::KIND_STATIC_CALL && $k !== Node::KIND_INVOKE) {
            return $fe;
        }
        $tmp = LowerFromAst::FE_SUBJ_PREFIX . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $store = new StoreLocal($tmp, $fe->array, Type::void());
        $fe->array = new LoadLocal($tmp, Type::unknown());
        return new Block([$store, $fe], Type::void());
    }

    private function lowerSwitch(\Parser\Ast\SwitchStmt $stmt): Switch_
    {
        $subject = $this->lowerExpr($stmt->expr);
        $arms = [];
        foreach ($stmt->cases as $arm) {
            $val = null;
            if ($arm->value !== null) { $val = $this->lowerExpr($arm->value); }
            $body = $this->lowerStmtList($arm->body);
            $arms[] = new SwitchArm_($val, $body);
        }
        return new Switch_($subject, $arms);
    }

    /**
     * `global $a, $b;` → bind each name to the shared module cell
     * `@g_<name>`. Modeled as an init-less {@see StaticLocalDecl_} so
     * EmitLlvm's `globalBackedLocals` routing handles reads/writes; the
     * name is also recorded on the module so `__main` shares the cell.
     */
    private function lowerGlobal(\Parser\Ast\GlobalStmt $stmt): Node
    {
        $nodes = [];
        foreach ($stmt->names as $name) {
            $this->cellDecls[$this->currentLowerClass . '::' . $this->currentLowerFn][$name] = true;
            $cell = '@g_' . $name;
            $this->module->addGlobalCell($cell, new IntConst(0, Type::int_()));
            $this->module->addGlobalVarName($name);
            $nodes[] = new StaticLocalDecl_($name, $cell, '', null, Type::int_());
        }
        return new Block($nodes, Type::void());
    }
}
