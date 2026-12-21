<?php

namespace Compile\Mir\Passes;

use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Cast;
use Compile\Mir\Closure_;
use Compile\Mir\DoWhile_;
use Compile\Mir\Echo_;
use Compile\Mir\For_;
use Compile\Mir\Foreach_;
use Compile\Mir\FunctionDef;
use Compile\Mir\If_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Invoke_;
use Compile\Mir\Isset_;
use Compile\Mir\LoadLocal;
use Compile\Mir\Match_;
use Compile\Mir\MethodCall_;
use Compile\Mir\Module;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\NodeClone;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Param;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\Switch_;
use Compile\Mir\Ternary;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\Type;
use Compile\Mir\Unset_;
use Compile\Mir\Walk;
use Compile\Mir\While_;

/**
 * Closure de-boxing — two transforms that eliminate the uniform boxed-cell
 * closure call ABI where it is statically avoidable:
 *
 *  1. Inline a captureless single-expression arrow closure at a known
 *     direct-invoke site. `$f = fn($x) => $x * $x; ... $f($v)` becomes
 *     `$v * $v` spliced in place — no call, no box, no env, native ops.
 *
 *  2. Fuse array_map / array_filter / array_reduce over a CONCRETELY-typed
 *     array with a captureless single-expr closure into a dedicated loop
 *     function typed to that array — the closure body is inlined into the
 *     loop, so there is no per-element closure dispatch and no intermediate
 *     boxing. A non-concrete array (a chained fusion's outer call, a
 *     dynamically-typed source) is left as the prelude call, which is correct.
 *
 *  3. Splice the same kind of closure into a `Manticore\Ds` Map/Set/Vec
 *     each/map/filter/reduce/any/all/find ({@see tryFuseDsMethod}).
 *
 * Runs AFTER {@see InferTypes} (callee / array-arg types are known) and BEFORE
 * {@see Monomorphize}; the caller re-runs InferTypes so the spliced / fused
 * expressions type from their (now concrete) operands. In native builds that
 * query backtraces, keep the calls so their PHP frames survive.
 *
 * Eligibility is deliberately narrow (the prelude / {@see emitInvoke} fallback
 * stays correct for everything skipped): captureless closure, body == a single
 * `return <expr>`, arity match, and (for invoke inlining) only side-effect-free
 * / cheap-to-duplicate args. Generators are excluded by the single-return gate.
 */
final class InlineClosures implements Pass
{
    public const NAME = 'inline-closures';

    /** @var array<string,FunctionDef> closure fn name → its FunctionDef */
    private array $closures = [];
    /** @var array<string,int> closure fn name → capture count */
    private array $captureCount = [];
    private ?Module $module = null;
    private bool $keepTraceFrames = false;
    private int $fuseCounter = 0;
    /** Rewriting a closure body: operator overloading only, no inlining / fusion. */
    private bool $opOnly = false;
    /** The node being rewritten is a whole statement (its value is unused). */
    private bool $stmtPos = false;
    /** @var array<string,FunctionDef> every function by name (Ds method bodies to clone) */
    private array $fnByName = [];
    /** While a Ds method body is cloned: the local holding its callback. */
    private string $dsCbVar = '';
    private ?FunctionDef $dsCbFn = null;
    /** Rewriting a `__mc_overload_*` helper body: its own fallback operators must stay plain. */
    private bool $inOverloadHelper = false;
    /** Guards a call whose callee binds `@template T` from a class literal ({@see TemplateReturns}). */
    private ?TemplateReturns $tpl = null;

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [InferTypes::NAME]; }

    public function run(Module $module): Module
    {
        $this->module = $module;
        $this->keepTraceFrames = $module->needsBacktrace && \Manticore\CompileArgs::$backend === 'native';
        $this->captureCount = $module->closureCaptures;
        $this->tpl = new TemplateReturns($module);
        // Snapshot the function list: synthesized fused loop fns are appended
        // during the walk and must not be re-traversed (their bodies hold no
        // further closures / array fns to rewrite).
        $fns = [];
        foreach ($module->functions as $rawFn) {
            $fn = $this->fnDef($rawFn);
            $fns[] = $fn;
            $this->fnByName[$fn->name] = $fn;
            // An explicit array return is checked at the function boundary.
            if (isset($this->captureCount[$fn->name]) && !($fn->returnArrayHinted && $fn->returnHint !== '')) {
                $this->closures[$fn->name] = $fn;
            }
        }
        foreach ($fns as $rawFn) {
            $fn = $this->fnDef($rawFn);
            // Never inline/fuse inside a closure body itself — keep the original
            // available as an inline source and avoid recursive surprises. Operator
            // overloading still applies there: it is a per-node rewrite, and the
            // untouched `$a + $b` on an object would run as integer arithmetic.
            $this->opOnly = isset($this->captureCount[$fn->name]);
            $this->inOverloadHelper = \str_starts_with($fn->name, '__mc_overload_');
            $fn->body = $this->rewriteBlock($fn->body);
            $this->opOnly = false;
            $this->inOverloadHelper = false;
        }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    private function rewriteBlock(Block $b): Block
    {
        $out = [];
        foreach ($b->stmts as $s) {
            $this->stmtPos = $s->kind === Node::KIND_INCDEC;
            $out[] = $this->rewrite($s);
            $this->stmtPos = false;
        }
        $b->stmts = $out;
        return $b;
    }

    /**
     * Operator overloading for an internal class (`BcMath\Number`, …): php lets a
     * C-level class hook `+ - * / % ** <=> == < …`; userland has no such thing,
     * so here a class opts in by declaring
     *   `__operator(string $op, mixed $other, bool $swapped): static`  (arithmetic)
     *   `__compare(mixed $other): int`                                 (ordering / ==)
     * `$swapped` = the object was the RIGHT operand (`2 - $n`). Only a STATICALLY
     * typed object operand is rewritten; an erased/cell operand keeps the old
     * runtime behaviour (TypeError). `===` / `!==` stay identity.
     */
    private function tryOperator(Node $n): ?Node
    {
        $k = $n->kind;
        if ($k === Node::KIND_NEG) {
            if (!$this->hasHook($n->operand, '__operator')) { return null; }
            return $this->opCall($n->operand, '__operator', [
                new \Compile\Mir\StringConst('*', Type::string_()),
                new \Compile\Mir\IntConst(-1, Type::int_()),
                new \Compile\Mir\BoolConst(false, Type::bool_()),
            ], $n->type);
        }
        if ($k === Node::KIND_CALL) {
            if ($n->function !== 'pow' || \count($n->args) !== 2) { return null; }
            return $this->arith('**', $n->args[0], $n->args[1], $n->type);
        }
        if ($k === Node::KIND_ADD) { return $this->arith('+', $n->left, $n->right, $n->type); }
        if ($k === Node::KIND_SUB) { return $this->arith('-', $n->left, $n->right, $n->type); }
        if ($k === Node::KIND_MUL) { return $this->arith('*', $n->left, $n->right, $n->type); }
        if ($k === Node::KIND_DIV) {
            $h = $this->arith('/', $n->left, $n->right, $n->type);
            if ($h !== null) { return $h; }
            // php: int / int is an int when exact, else a float: a runtime int|float, so a numeric cell.
            // Two literals are decided at compile time: ConstFold folds the exact quotient, the rest stays a float.
            if (!($n->left instanceof \Compile\Mir\IntConst && $n->right instanceof \Compile\Mir\IntConst)
                && $n->left->type->kind === Type::KIND_INT && $n->right->type->kind === Type::KIND_INT
                && !$this->inOverloadHelper && isset($this->fnByName['__mc_int_div'])) {
                return new Call('__mc_int_div', [$n->left, $n->right], Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT));
            }
            return null;
        }
        if ($k === Node::KIND_MOD) { return $this->arith('%', $n->left, $n->right, $n->type); }
        if ($k === Node::KIND_SPACESHIP) {
            if ($this->hasHook($n->left, '__compare')) { return $this->opCall($n->left, '__compare', [$n->right], Type::int_()); }
            if ($this->hasHook($n->right, '__compare')) {
                return new \Compile\Mir\Neg($this->opCall($n->right, '__compare', [$n->left], Type::int_()), Type::int_());
            }
            if ($this->eitherErased($n->left, $n->right)) { return new Call('__mc_overload_spaceship', [$n->left, $n->right], Type::int_()); }
            return null;
        }
        if ($k === Node::KIND_CMP) {
            $op = $n->op;
            if ($op === '===' || $op === '!==') { return null; }
            if ($this->hasHook($n->left, '__compare')) {
                return new \Compile\Mir\Cmp(
                    $this->opCall($n->left, '__compare', [$n->right], Type::int_()),
                    new \Compile\Mir\IntConst(0, Type::int_()), $op);
            }
            if ($this->hasHook($n->right, '__compare')) {
                $flip = $op === '<' ? '>' : ($op === '>' ? '<' : ($op === '<=' ? '>=' : ($op === '>=' ? '<=' : $op)));
                return new \Compile\Mir\Cmp(
                    $this->opCall($n->right, '__compare', [$n->left], Type::int_()),
                    new \Compile\Mir\IntConst(0, Type::int_()), $flip);
            }
            if ($this->eitherErased($n->left, $n->right)) {
                return new Call('__mc_overload_cmp', [new \Compile\Mir\StringConst($op, Type::string_()), $n->left, $n->right], Type::bool_());
            }
        }
        return null;
    }

    /**
     * `++$n` / `--$n` on an Overloadable local → `$n = $n->__operator('+', 1)`. A postfix
     * form is accepted only as a whole statement (its old value would be unused); used as a
     * value it would have to answer the OLD value, so it is refused rather than answering the new one.
     */
    private function tryIncDec(Node $n): ?Node
    {
        if (!$this->hasHook($n, '__operator')) { return null; }
        if (!$n->prefix && !$this->stmtPos) {
            throw new \RuntimeException(
                'MIR.lower: postfix ' . $n->op . $n->op . ' on an Overloadable object is supported only as a statement; write ' . $n->op . $n->op . '$' . $n->name
            );
        }
        $call = $this->opCall(
            new LoadLocal($n->name, $n->type),
            '__operator',
            [
                new \Compile\Mir\StringConst($n->op, Type::string_()),
                new \Compile\Mir\IntConst(1, Type::int_()),
                new \Compile\Mir\BoolConst(false, Type::bool_()),
            ],
            $n->type
        );
        return new \Compile\Mir\StoreLocal($n->name, $call, $n->type);
    }

    private function arith(string $op, Node $l, Node $r, Type $type): ?Node
    {
        if ($this->hasHook($l, '__operator')) {
            return $this->opCall($l, '__operator', [
                new \Compile\Mir\StringConst($op, Type::string_()), $r,
                new \Compile\Mir\BoolConst(false, Type::bool_())], $type);
        }
        if ($this->hasHook($r, '__operator')) {
            return $this->opCall($r, '__operator', [
                new \Compile\Mir\StringConst($op, Type::string_()), $l,
                new \Compile\Mir\BoolConst(true, Type::bool_())], $type);
        }
        if ($this->eitherErased($l, $r)) {
            return new Call('__mc_overload_op', [new \Compile\Mir\StringConst($op, Type::string_()), $l, $r], Type::cell());
        }
        return null;
    }

    /**
     * An operand whose class is erased (mixed / untyped) may be an Overloadable at run
     * time; the prelude helper dispatches on it. Only when the prelude carries the helper.
     */
    private function eitherErased(Node $l, Node $r): bool
    {
        if ($this->inOverloadHelper || !isset($this->fnByName['__mc_overload_op'])) { return false; }
        foreach ([$l, $r] as $o) {
            $k = $o->type->kind;
            if (($k === Type::KIND_CELL && !$o->type->isNumericCell()) || $k === Type::KIND_UNKNOWN) { return true; }
        }
        return false;
    }

    /** @param Node[] $args */
    private function opCall(Node $obj, string $method, array $args, Type $type): Node
    {
        return new MethodCall_($obj, $method, $args, $type);
    }

    /** Whether `$n` is statically an object whose class (or an ancestor) implements Manticore\Overloadable. */
    private function hasHook(Node $n, string $method): bool
    {
        $t = $n->type;
        if ($t->kind !== Type::KIND_OBJ || $this->module === null) { return false; }
        $c = $t->class ?? '';
        $guard = 0;
        while ($c !== '' && $guard < 32) {
            $guard = $guard + 1;
            $cd = $this->module->classes[$c] ?? null;
            if ($cd === null) { return false; }
            foreach ($cd->interfaces as $i) {
                if (\ltrim($i, '\\') === 'Manticore\\Overloadable') { return true; }
            }
            $c = $cd->parent;
        }
        return false;
    }

    /** Recurse every node, rebuilding children; splice at an eligible invoke. */
    private function rewrite(Node $n): Node
    {
        if ($n->kind === Node::KIND_INVOKE) {
            $n->callee = $this->rewrite($n->callee);
            $args = [];
            foreach ($n->args as $a) { $args[] = $this->rewrite($a); }
            $n->args = $args;
            if ($this->dsCbVar !== '' && $n->callee->kind === Node::KIND_LOAD_LOCAL && $this->loadLocal($n->callee)->name === $this->dsCbVar) {
                return $this->dsCallbackExpr($n);
            }
            if ($this->opOnly) { return $n; }
            $spliced = $this->tryInline($n);
            return $spliced ?? $n;
        }

        if ($n->kind === Node::KIND_INCDEC) {
            $inc = $this->tryIncDec($n);
            if ($inc !== null) { return $inc; }
        }

        // ── Leaves (no sub-nodes that can hold an invoke) ──
        if ($n->kind === Node::KIND_INT_CONST || $n->kind === Node::KIND_FLOAT_CONST
            || $n->kind === Node::KIND_STRING_CONST || $n->kind === Node::KIND_BOOL_CONST
            || $n->kind === Node::KIND_NULL_CONST || $n->kind === Node::KIND_LOAD_LOCAL
            || $n->kind === Node::KIND_STATIC_PROP || $n->kind === Node::KIND_BREAK
            || $n->kind === Node::KIND_CONTINUE || $n->kind === Node::KIND_INCDEC
            || $n->kind === Node::KIND_REF_ALIAS || $n->kind === Node::KIND_REF_BIND
            || $n->kind === Node::KIND_REF_ADDR
            || $n->kind === Node::KIND_CLASS_NAME || $n->kind === Node::KIND_CLOSURE
            || $n->kind === Node::KIND_YIELD || $n->kind === Node::KIND_SPREAD) {
            return $n;
        }

        // ── Binary (left,right) ──
        if ($n->kind === Node::KIND_ADD) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_SUB) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_MUL) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_DIV) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_MOD) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_SPACESHIP) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_CMP) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_CONCAT) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $n; }
        if ($n->kind === Node::KIND_BITOP) { $n->left = $this->rewrite($n->left); $n->right = $this->rewrite($n->right); return $n; }
        // ── Unary (operand) ──
        if ($n->kind === Node::KIND_NEG)    { $n->operand = $this->rewrite($n->operand); return $this->tryOperator($n) ?? $n; }
        if ($n->kind === Node::KIND_NOT)    { $n->operand = $this->rewrite($n->operand); return $n; }
        if ($n->kind === Node::KIND_BITNOT) { $n->operand = $this->rewrite($n->operand); return $n; }
        if ($n->kind === Node::KIND_CAST) {
            $n->operand = $this->rewrite($n->operand);
            return $n;
        }
        if ($n->kind === Node::KIND_INSTANCEOF) {
            $n->operand = $this->rewrite($n->operand);
            return $n;
        }

        // ── Statements / expressions with children ──
        if ($n->kind === Node::KIND_RETURN) {
            if ($n->value !== null) { $n->value = $this->rewrite($n->value); }
            return $n;
        }
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $n->value = $this->rewrite($n->value);
            return $n;
        }
        if ($n->kind === Node::KIND_ECHO) {
            $out = [];
            foreach ($n->exprs as $x) { $out[] = $this->rewrite($x); }
            $n->exprs = $out;
            return $n;
        }
        if ($n->kind === Node::KIND_CALL) {
            $args = [];
            foreach ($n->args as $a) { $args[] = $this->rewrite($a); }
            $n->args = $args;
            $op = $this->tryOperator($n);
            if ($op !== null) { return $op; }
            $tw = $this->tpl === null ? null : $this->tpl->wrap($n);
            if ($tw !== null) { return $tw; }
            if ($this->opOnly && $n->function !== 'in_array' && $n->function !== 'array_search') { return $n; }
            $fused = $this->tryFuseArrayFn($n);
            return $fused ?? $n;
        }
        if ($n->kind === Node::KIND_NULLCOALESCE) {
            $n->left = $this->rewrite($n->left);
            $n->right = $this->rewrite($n->right);
            return $n;
        }
        if ($n->kind === Node::KIND_TERNARY) {
            $n->cond = $this->rewrite($n->cond);
            if ($n->then !== null) { $n->then = $this->rewrite($n->then); }
            $n->else_ = $this->rewrite($n->else_);
            return $n;
        }
        if ($n->kind === Node::KIND_THROW) {
            $n->value = $this->rewrite($n->value);
            return $n;
        }
        if ($n->kind === Node::KIND_ISSET) {
            $out = [];
            foreach ($n->targets as $t) { $out[] = $this->rewrite($t); }
            $n->targets = $out;
            return $n;
        }
        if ($n->kind === Node::KIND_UNSET) {
            $out = [];
            foreach ($n->targets as $t) { $out[] = $this->rewrite($t); }
            $n->targets = $out;
            return $n;
        }
        if ($n->kind === Node::KIND_STORE_STATIC_PROP) {
            $n->value = $this->rewrite($n->value);
            return $n;
        }

        // ── Containers / arrays ──
        if ($n->kind === Node::KIND_ARRAY_LIT) {
            foreach ($n->elements as $el) {
                if ($el->key !== null) { $el->key = $this->rewrite($el->key); }
                $el->value = $this->rewrite($el->value);
            }
            return $n;
        }
        if ($n->kind === Node::KIND_ARRAY_ACCESS) {
            $n->array = $this->rewrite($n->array);
            $n->index = $this->rewrite($n->index);
            return $n;
        }
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $n->array = $this->rewrite($n->array);
            $n->index = $this->rewrite($n->index);
            $n->value = $this->rewrite($n->value);
            return $n;
        }

        // ── Objects ──
        if ($n->kind === Node::KIND_NEW_OBJ) {
            $args = [];
            foreach ($n->args as $a) { $args[] = $this->rewrite($a); }
            $n->args = $args;
            return $n;
        }
        if ($n->kind === Node::KIND_PROPERTY_ACCESS) {
            $n->object = $this->rewrite($n->object);
            return $n;
        }
        if ($n->kind === Node::KIND_STORE_PROPERTY) {
            $n->object = $this->rewrite($n->object);
            $n->value = $this->rewrite($n->value);
            return $n;
        }
        if ($n->kind === Node::KIND_METHOD_CALL) {
            $n->object = $this->rewrite($n->object);
            $args = [];
            foreach ($n->args as $a) { $args[] = $this->rewrite($a); }
            $n->args = $args;
            return $this->tryFuseDsMethod($n) ?? $this->templated($n);
        }
        if ($n->kind === Node::KIND_STATIC_CALL) {
            $args = [];
            foreach ($n->args as $a) { $args[] = $this->rewrite($a); }
            $n->args = $args;
            return $this->templated($n);
        }

        // ── Control flow ──
        if ($n->kind === Node::KIND_BLOCK) { return $this->rewriteBlock($n); }
        if ($n->kind === Node::KIND_IF) {
            $n->cond = $this->rewrite($n->cond);
            $this->rewriteBlock($n->then);
            if ($n->else !== null) { $this->rewriteBlock($n->else); }
            return $n;
        }
        if ($n->kind === Node::KIND_WHILE) {
            $n->cond = $this->rewrite($n->cond);
            $this->rewriteBlock($n->body);
            return $n;
        }
        if ($n->kind === Node::KIND_DOWHILE) {
            $this->rewriteBlock($n->body);
            $n->cond = $this->rewrite($n->cond);
            return $n;
        }
        if ($n->kind === Node::KIND_FOR) {
            if ($n->init !== null) { $n->init = $this->rewrite($n->init); }
            if ($n->cond !== null) { $n->cond = $this->rewrite($n->cond); }
            if ($n->step !== null) {
                $this->stmtPos = $n->step->kind === Node::KIND_INCDEC;
                $n->step = $this->rewrite($n->step);
                $this->stmtPos = false;
            }
            $this->rewriteBlock($n->body);
            return $n;
        }
        if ($n->kind === Node::KIND_FOREACH) {
            $n->array = $this->rewrite($n->array);
            $this->rewriteBlock($n->body);
            return $n;
        }
        if ($n->kind === Node::KIND_SWITCH) {
            $n->subject = $this->rewrite($n->subject);
            foreach ($n->arms as $arm) {
                if ($arm->value !== null) { $arm->value = $this->rewrite($arm->value); }
                $body = [];
                foreach ($arm->body as $s) { $body[] = $this->rewrite($s); }
                $arm->body = $body;
            }
            return $n;
        }
        if ($n->kind === Node::KIND_MATCH) {
            $n->subject = $this->rewrite($n->subject);
            foreach ($n->arms as $arm) {
                if ($arm->conds !== null) {
                    $cs = [];
                    foreach ($arm->conds as $c) { $cs[] = $this->rewrite($c); }
                    $arm->conds = $cs;
                }
                $arm->body = $this->rewrite($arm->body);
            }
            return $n;
        }
        if ($n->kind === Node::KIND_TRY_CATCH) {
            $tb = [];
            foreach ($n->tryBody as $s) { $tb[] = $this->rewrite($s); }
            $n->tryBody = $tb;
            foreach ($n->catches as $c) {
                $cb = [];
                foreach ($c->body as $s) { $cb[] = $this->rewrite($s); }
                $c->body = $cb;
            }
            $fb = [];
            foreach ($n->finallyBody as $s) { $fb[] = $this->rewrite($s); }
            $n->finallyBody = $fb;
            return $n;
        }

        // Unknown / leaf-like: leave untouched (the invoke fallback is safe).
        return $n;
    }

    /**
     * Splice an eligible captureless single-expr arrow closure at the invoke,
     * or return null to keep the normal invoke (always correct).
     */
    private function templated(Node $n): Node
    {
        return ($this->tpl === null ? null : $this->tpl->wrap($n)) ?? $n;
    }

    private function tryInline(Invoke_ $iv): ?Node
    {
        if ($this->keepTraceFrames) { return null; }
        $cls = $iv->callee->type->class ?? '';
        if ($cls === '' || !isset($this->closures[$cls])) { return null; }
        if (($this->captureCount[$cls] ?? -1) !== 0) { return null; }
        $fn = $this->fnDef($this->closures[$cls]);
        if ($fn->isGenerator) { return null; }
        // Body must be exactly `{ return <expr>; }`.
        $stmts = $fn->body->stmts;
        if (\count($stmts) !== 1) { return null; }
        $ret = $this->node($stmts[0]);
        if ($ret->kind !== Node::KIND_RETURN) { return null; }
        $retX = $ret;
        if ($retX->value === null) { return null; }
        // A curried arrow (`fn($x) => fn($y) => ...`) returns a closure node,
        // which NodeClone can't copy (its captured scope would be duplicated).
        // Keep the real invoke — inlining is only ever an optimisation.
        if ($this->containsClosure($retX->value)) { return null; }
        // Arity match (captureless → params are exactly the user params).
        if (\count($fn->params) !== \count($iv->args)) { return null; }
        // Map param name → arg node; reject non-substitutable params/args.
        $subst = [];
        $useCounts = $this->countParamUses($retX->value, $fn->params);
        $i = 0;
        foreach ($fn->params as $rawP) {
            $p = $this->param($rawP);
            if ($p->byRef || $p->variadic) { return null; }
            $arg = $this->node($iv->args[$i]);
            $i++;
            if (!$this->argSafe($arg, $useCounts[$p->name] ?? 0)) { return null; }
            $subst[$p->name] = $arg;
        }
        // Clone the body expr, substituting each param load with its arg as the
        // clone is built ({@see NodeClone::nodeSubst} — one complete dispatch,
        // so no node shape can slip through un-substituted).
        $body = NodeClone::nodeSubst($retX->value, $subst);
        // The call coerced the result to the declared scalar return type (`fn(): string => $a + $b`).
        $rk = $fn->returnType->kind;
        if (($rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_STRING || $rk === Type::KIND_BOOL)
            && $body->type->kind !== $rk) {
            $cast = new Cast($rk, $body, $fn->returnType);
            // `: ?string` shares the string kind: a null body stays the null string, not "".
            $cast->keepNull = $rk === Type::KIND_STRING;
            return $cast;
        }
        return $body;
    }

    /**
     * An arg is safe to inline when it is side-effect-free AND either used at
     * most once (no duplicated work) or cheap to duplicate (a load / const /
     * property read). Anything else → skip (keep the call).
     *
     * @param array<string,Node> ignored — signature kept simple
     */
    private function argSafe(Node $arg, int $uses): bool
    {
        $cheap = $this->isCheap($arg);
        if ($uses <= 1) {
            // Used once: any pure expression is fine (no duplication). Be
            // conservative — only allow clearly side-effect-free shapes.
            return $cheap || $this->isPure($arg);
        }
        return $cheap;
    }

    /** A leaf that is trivially free to re-evaluate. */
    private function isCheap(Node $a): bool
    {
        $k = $a->kind;
        return $k === Node::KIND_LOAD_LOCAL
            || $k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST
            || $k === Node::KIND_STRING_CONST || $k === Node::KIND_BOOL_CONST
            || $k === Node::KIND_NULL_CONST
            || ($k === Node::KIND_PROPERTY_ACCESS
                && $this->isCheap($a->object));
    }

    /** Side-effect-free expression (no call/invoke/incdec/store/new/yield). */
    private function isPure(Node $a): bool
    {
        $k = $a->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_INVOKE
            || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_INCDEC
            || $k === Node::KIND_YIELD || $k === Node::KIND_STORE_LOCAL
            || $k === Node::KIND_STORE_ELEMENT || $k === Node::KIND_STORE_PROPERTY
            || $k === Node::KIND_CLOSURE || $k === Node::KIND_CLONE
            || $k === Node::KIND_THROW || $k === Node::KIND_SPREAD) {
            return false;
        }
        foreach (Walk::children($a) as $c) {
            if (!$this->isPure($c)) { return false; }
        }
        return true;
    }

    /**
     * Count how many times each param name is read in the body expr.
     *
     * @param \Compile\Mir\Param[] $params
     * @return array<string,int>
     */
    private function countParamUses(Node $body, array $params): array
    {
        $names = [];
        foreach ($params as $rawP) { $names[$this->param($rawP)->name] = true; }
        $counts = [];
        $this->countLoads($body, $names, $counts);
        return $counts;
    }

    /** Whether `$n` is or contains a closure node (which NodeClone can't copy). */
    private function containsClosure(Node $n): bool
    {
        if ($n->kind === Node::KIND_CLOSURE) { return true; }
        foreach (Walk::children($n) as $c) {
            if ($this->containsClosure($c)) { return true; }
        }
        return false;
    }

    /**
     * @param array<string,bool> $names
     * @param array<string,int>  $counts
     */
    private function countLoads(Node $n, array $names, array &$counts): void
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL) {
            $name = $n->name;
            if (isset($names[$name])) { $counts[$name] = ($counts[$name] ?? 0) + 1; }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->countLoads($c, $names, $counts); }
    }

    // ── Ds Map/Set/Vec callback fusion ──────────────────────────────────
    //
    // `$ds->map(fn($v) => E)` (each/map/filter/reduce/any/all/find) becomes a
    // call to a synthesized function whose body is the facade method's OWN
    // body with its `$f(...)` replaced by E, the closure's params bound to that
    // call's arguments. The loop stays the native Ds foreach (epoch check,
    // unwind drops) and the callback costs no call. Only a closure whose splice
    // means exactly what the call means qualifies: untyped params (no
    // coercion), a return type that is the body's own (no coercion), and no
    // write or by-ref pass that could reach the method's locals.

    /** Builtins that read their arguments by value only (no out-param). */
    private const BYVAL_BUILTINS = [
        'strlen', 'mb_strlen', 'count', 'sizeof', 'ord', 'chr', 'trim', 'ltrim', 'rtrim',
        'strtolower', 'strtoupper', 'ucfirst', 'lcfirst', 'ucwords', 'strrev', 'md5', 'sha1', 'crc32',
        'intval', 'floatval', 'boolval', 'strval', 'is_string', 'is_int', 'is_float', 'is_bool',
        'is_array', 'is_object', 'is_null', 'is_numeric', 'is_scalar', 'is_iterable',
        'strpos', 'stripos', 'strrpos', 'str_contains', 'str_starts_with', 'str_ends_with',
        'substr_count', 'substr', 'mb_substr', 'str_repeat', 'str_pad', 'explode', 'implode', 'join',
        'number_format', 'dechex', 'hexdec', 'abs', 'floor', 'ceil', 'round', 'sqrt', 'intdiv',
        'max', 'min', 'sprintf', 'printf', 'strcmp', 'in_array', 'array_key_exists', 'array_sum',
        'array_keys', 'array_values', 'var_export', 'json_encode', 'gettype', 'get_debug_type',
    ];

    /** Builtins that see the calling scope's locals by name. */
    private const SCOPE_READERS = ['compact', 'extract', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'func_num_args'];

    private function tryFuseDsMethod(MethodCall_ $mc): ?Node
    {
        $m = $mc->method;
        if ($m !== 'each' && $m !== 'map' && $m !== 'filter' && $m !== 'reduce'
            && $m !== 'any' && $m !== 'all' && $m !== 'find') { return null; }
        $rt = $mc->object->type;
        if ($rt->kind !== Type::KIND_OBJ || $mc->args === []) { return null; }
        $cls = \ltrim((string)($rt->class ?? ''), '\\');
        $p = \strpos($cls, '__of__');
        $base = $p === false ? $cls : \substr($cls, 0, $p);
        if ($base !== 'Manticore\\Ds\\Map' && $base !== 'Manticore\\Ds\\Set' && $base !== 'Manticore\\Ds\\Vec') { return null; }
        $method = $this->fnByName[$cls . '__' . $m] ?? $this->fnByName[$base . '__' . $m] ?? null;
        if ($method === null || \count($method->params) !== \count($mc->args) + 1) { return null; }
        if ($this->param($method->params[0])->name !== 'this') { return null; }
        $clos = $this->dsClosure($this->node($mc->args[0]));
        if ($clos === null) { return null; }
        $cbVar = $this->param($method->params[1])->name;
        $body = $this->block(NodeClone::nodeSubst($method->body, ['this' => new LoadLocal('__mc_this', $rt)]));
        $savedVar = $this->dsCbVar;
        $savedClos = $this->dsCbFn;
        $this->dsCbVar = $cbVar;
        $this->dsCbFn = $clos;
        $body = $this->rewriteBlock($body);
        $this->dsCbVar = $savedVar;
        $this->dsCbFn = $savedClos;
        // A call the splice refused (arity, a non-trivial argument) leaves the
        // callback local behind: keep the method call.
        if ($this->mentionsLocal($body, $cbVar)) { return null; }
        $params = [new Param('__mc_this', $rt, false, false)];
        $args = [$mc->object];
        for ($i = 2; $i < \count($method->params); $i++) {
            $mp = $this->param($method->params[$i]);
            if ($mp->byRef || $mp->variadic) { return null; }
            $a = $this->node($mc->args[$i - 1]);
            // `reduce(…, 0)`: a scalar seed keeps the accumulator an unboxed
            // scalar (no drop/retain per element). The function is this call
            // site's own, so its argument's type is exact; `mixed` coerces nothing.
            $pt = $mp->type;
            $ak = $a->type->kind;
            if ($pt->kind === Type::KIND_CELL && ($ak === Type::KIND_INT || $ak === Type::KIND_FLOAT || $ak === Type::KIND_BOOL)) { $pt = $a->type; }
            $params[] = new Param($mp->name, $pt, false, false);
            $args[] = $a;
        }
        $call = $this->emitFusedFn('ds' . $m, $params, $method->returnType, $body, $args);
        $this->call($call)->voidCast = $mc->voidCast;
        return $call;
    }

    /** The captureless closure behind a literal callback whose body splices without changing meaning, or null. */
    private function dsClosure(Node $arg): ?FunctionDef
    {
        $fn = $this->eligibleClosure($arg, -1);
        if ($fn === null || $fn->usesFuncArgs) { return null; }
        $names = [];
        foreach ($fn->params as $rawP) {
            $p = $this->param($rawP);
            if ($p->type->kind !== Type::KIND_CELL || $p->default !== null) { return null; }
            $names[$p->name] = true;
        }
        $expr = $this->retExpr($fn);
        $r = $fn->returnType;
        if ($r->kind !== Type::KIND_CELL
            && ($r->kind !== $expr->type->kind || ($r->class ?? '') !== ($expr->type->class ?? ''))) { return null; }
        if ($this->containsClosure($expr) || !$this->dsSafeExpr($expr, $names)) { return null; }
        return $fn;
    }

    /**
     * Reads only its params, and never writes one or hands one to something
     * that may take it by reference — spliced into the method body, a param is
     * the method's own local, not the closure's copy.
     *
     * @param array<string,bool> $params
     */
    private function dsSafeExpr(Node $n, array $params): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_LOAD_LOCAL) { return isset($params[$this->loadLocal($n)->name]); }
        if ($k === Node::KIND_STORE_LOCAL || $k === Node::KIND_INCDEC || $k === Node::KIND_STORE_ELEMENT
            || $k === Node::KIND_UNSET || $k === Node::KIND_YIELD || $k === Node::KIND_REF_ALIAS
            || $k === Node::KIND_REF_BIND || $k === Node::KIND_REF_ADDR || $k === Node::KIND_REF_CELL) {
            return false;
        }
        if ($k === Node::KIND_CALL) {
            $c = $this->call($n);
            $fname = \strtolower(\ltrim($c->function, '\\'));
            // Reads the caller's locals by name: in the method body those are the method's.
            if (\in_array($fname, self::SCOPE_READERS, true)) { return false; }
            // A local handed straight to a callee is safe only when that callee
            // is known to take it by value: a module function without a by-ref
            // param, or a builtin on the by-value list. Unknown (a stdlib out-param) refuses.
            $byValue = \in_array($fname, self::BYVAL_BUILTINS, true);
            if (!$byValue) {
                $callee = $this->fnByName[\ltrim($c->function, '\\')] ?? null;
                if ($callee !== null) {
                    $byValue = true;
                    foreach ($callee->params as $rawP) {
                        if ($this->param($rawP)->byRef) { $byValue = false; }
                    }
                }
            }
            foreach ($c->args as $a) {
                if ($a->kind === Node::KIND_SPREAD) { return false; }
                if (!$byValue && $a->kind === Node::KIND_LOAD_LOCAL) { return false; }
            }
        } elseif ($k === Node::KIND_NEW_OBJ && $this->ctorTakesNoRef($this->newObj($n)->class)) {
            // `new E($v)`: a known constructor without a by-ref param.
        } elseif ($k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_NEW_DYN_OBJ) {
            // The callee is not known here, and any of them may take an argument by reference.
            foreach ($this->callArgs($n) as $a) {
                if ($a->kind === Node::KIND_LOAD_LOCAL) { return false; }
            }
        }
        foreach (Walk::children($n) as $c) {
            if (!$this->dsSafeExpr($c, $params)) { return false; }
        }
        return true;
    }

    /** `$f(...)` inside a cloned Ds method body → the callback's body over the call's arguments, or the call itself. */
    private function dsCallbackExpr(Invoke_ $iv): Node
    {
        $fn = $this->dsCbFn;
        if ($fn === null || \count($fn->params) > \count($iv->args)) { return $iv; }
        $subst = [];
        $i = 0;
        // Every argument is a local load, so an extra one (`$f($v, $k)` to a
        // one-param closure) is evaluated and dropped by php with no effect.
        foreach ($iv->args as $a) {
            if ($a->kind !== Node::KIND_LOAD_LOCAL) { return $iv; }
        }
        foreach ($fn->params as $rawP) {
            $subst[$this->param($rawP)->name] = $this->node($iv->args[$i]);
            $i++;
        }
        return NodeClone::nodeSubst($this->retExpr($fn), $subst);
    }

    /** Whether local `$name` is read anywhere in `$n`. */
    private function mentionsLocal(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL && $this->loadLocal($n)->name === $name) { return true; }
        foreach (Walk::children($n) as $c) {
            if ($this->mentionsLocal($c, $name)) { return true; }
        }
        return false;
    }

    /** Whether `new $cls(...)` runs a constructor body this module has, none of whose params is by reference (or no constructor at all). */
    private function ctorTakesNoRef(string $cls): bool
    {
        $c = \ltrim($cls, '\\');
        while ($c !== '') {
            $cd = $this->module->classes[$c] ?? null;
            if ($cd === null) { return false; }
            if (isset($cd->methodNames['__construct'])) {
                $ctor = $this->fnByName[$c . '____construct'] ?? null;
                if ($ctor === null) { return false; }
                foreach ($ctor->params as $rawP) {
                    if ($this->param($rawP)->byRef) { return false; }
                }
                return true;
            }
            $c = $cd->parent;
        }
        return true;
    }

    /** @return Node[] */
    private function callArgs(Node $n): array
    {
        if ($n->kind === Node::KIND_METHOD_CALL) { return $n->args; }
        if ($n->kind === Node::KIND_STATIC_CALL) { return $n->args; }
        if ($n->kind === Node::KIND_INVOKE) { return $n->args; }
        if ($n->kind === Node::KIND_NEW_OBJ) { return $n->args; }
        if ($n->kind === Node::KIND_NEW_DYN_OBJ) { return $n->args; }
        return [];
    }

    /** The single `return <expr>` of an {@see eligibleClosure} body. */
    private function retExpr(FunctionDef $fn): Node
    {
        $ret = $this->node($fn->body->stmts[0]);
        if ($ret->kind !== Node::KIND_RETURN || $ret->value === null) {
            throw new \RuntimeException('retExpr: non-return body');
        }
        return $ret->value;
    }

    // ── array_map / array_filter / array_reduce fusion ──────────────────
    //
    // Fuse one of these calls whose callback is a captureless single-expr
    // closure AND whose array argument has a CONCRETE element type into a
    // dedicated loop function, returning a Call to it (the result stays an
    // expression). The synth fn's array param is typed to the call-site array,
    // so the re-run of InferTypes types its inlined body NATIVELY — no closure
    // dispatch, no boxed cell ABI, no Monomorphize dependency. A non-concrete
    // array (a chained fusion's outer call, a dynamically-typed source) is
    // left as the prelude call, which stays correct for every shape.

    private function tryFuseArrayFn(Call $call): ?Node
    {
        $fn = $call->function;
        $args = $call->args;
        if ($fn === 'array_map' && \count($args) === 2) {
            return $this->fuseMap($this->node($args[0]), $this->node($args[1]));
        }
        if ($fn === 'array_filter' && \count($args) === 2) {
            return $this->fuseFilter($this->node($args[0]), $this->node($args[1]));
        }
        if ($fn === 'array_reduce' && \count($args) === 3) {
            return $this->fuseReduce($this->node($args[0]), $this->node($args[1]), $this->node($args[2]));
        }
        if ($fn === 'in_array' && (\count($args) === 2 || \count($args) === 3)) {
            return $this->lowerArrayQuery($args, true);
        }
        if ($fn === 'array_search' && (\count($args) === 2 || \count($args) === 3)) {
            return $this->lowerArrayQuery($args, false);
        }
        // microtime(true) / hrtime(true) with a LITERAL true → a concrete
        // float / int helper. The general functions return `mixed`, and
        // `microtime(true) - microtime(true)` would then be cell−cell, which the
        // arithmetic path treats as int and truncates both floats (→ int(0)). A
        // concrete-typed result makes the subtraction a real float op.
        if (($fn === 'microtime' || $fn === 'hrtime') && \count($args) === 1) {
            $a0 = $this->node($args[0]);
            if ($a0->kind === Node::KIND_BOOL_CONST && $a0->value === true) {
                if ($fn === 'microtime') {
                    return new Call('__mc_microtime_f', [], Type::float_());
                }
                return new Call('__mc_hrtime_i', [], Type::int_());
            }
        }
        return null;
    }

    /**
     * `range($a, $b[, $step])` over two INT operands and a literal non-zero int
     * step (or none): the integer shape, answered without the stdlib's cell
     * round trip. Anything else stays on the stdlib `range`.
     * @param Node[] $args
     */
    public static function rangeIntShape(array $args): bool
    {
        $n = \count($args);
        if ($n < 2 || $n > 3) { return false; }
        if ($args[0]->type->kind !== Type::KIND_INT || $args[1]->type->kind !== Type::KIND_INT) { return false; }
        if ($n === 3) {
            $s = Node::literalInt($args[2]);
            return $s !== null && $s !== 0 && $s > -1000000000000 && $s < 1000000000000;
        }
        return true;
    }

    /**
     * Which native element scan answers `in_array($needle, $elem[], <literal strict>)`,
     * or '' when none does. Both sides must be the SAME scalar kind: `str`
     * (strict only — a loose string compare is numeric when both look numeric),
     * and `int` / `float` / `bool`, where `==` and `===` agree because the types
     * do. Anything mixed stays on the synthesized loop, which owns the coercions.
     */
    public static function nativeScanShape(Type $needle, ?Type $elem, bool $strict): string
    {
        if ($elem === null || $needle->kind !== $elem->kind) { return ''; }
        if ($needle->kind === Type::KIND_STRING) { return $strict ? 'str' : ''; }
        if ($needle->kind === Type::KIND_INT) { return 'int'; }
        if ($needle->kind === Type::KIND_FLOAT) { return 'float'; }
        if ($needle->kind === Type::KIND_BOOL) { return 'bool'; }
        return '';
    }

    /**
     * `in_array(n,h[,strict])` / `array_search(n,h[,strict])` over a CONCRETELY-
     * typed haystack → a synthesized per-call loop fn (monomorphized to the
     * call's needle/element types, so the element compare is native — no .o
     * erasure that faults on an int haystack). in_array returns bool; array_search
     * returns the matching key or false. A non-concrete haystack returns null →
     * the stdlib fallback (string-only) handles it.
     *
     * @param Node[] $args
     */
    private function lowerArrayQuery(array $args, bool $isInArray): ?Node
    {
        $needle = $this->node($args[0]);
        $haystack = $this->node($args[1]);
        // strict (===) when the 3rd arg is a literal `true`; else loose (==).
        $strict = false;
        if (\count($args) >= 3 && $args[2]->kind === Node::KIND_BOOL_CONST) {
            $a2 = $this->node($args[2]);
            if ($a2->kind === Node::KIND_BOOL_CONST) { $strict = $a2->value; }
        }
        // A literal list of constants needs no concrete array type: at this point a list of strings is still typed `vec[cell]`
        // ({@see constListQuery} reads the literal's elements, not its type)
        if ($isInArray && $strict && $haystack instanceof ArrayLit) {
            $chain = $this->constListQuery($needle, $haystack, !$this->isConcreteArray($haystack->type));
            if ($chain !== null) { return $chain; }
        }
        if (!$this->isConcreteArray($haystack->type)) { return null; }
        // A search the runtime can answer with one scan over the element words
        // ({@see nativeScanShape}) is emitted as that scan by the builtin; the
        // synthesis below is for the shapes it does not cover.
        $literal = \count($args) < 3 || $args[2]->kind === Node::KIND_BOOL_CONST;
        if ($isInArray && $literal
            && self::nativeScanShape($needle->type, $haystack->type->element ?? null, $strict) !== '') {
            return null;
        }
        // array_search of the same shapes: one native scan, key cell or false.
        if (!$isInArray && $literal
            && self::nativeScanShape($needle->type, $haystack->type->element ?? null, true) !== ''
            && ($strict || $needle->type->kind !== Type::KIND_STRING)) {
            return new Call('__mc_search', [$needle, $haystack], Type::cell());
        }
        $op = $strict ? '===' : '==';
        $u = Type::unknown();
        // `if ($v <op> $needle) return <hit>;` inside `foreach ($h as $k => $v)`.
        $cmp = new \Compile\Mir\Cmp(new LoadLocal('__mc_v', $u), new LoadLocal('__mc_n', $needle->type), $op);
        $hit = $isInArray
            ? new \Compile\Mir\BoolConst(true, Type::bool_())
            : new LoadLocal('__mc_k', $u);
        $if = new If_($cmp, new Block([new Return_($hit, Type::void())], Type::void()), null);
        $keyVar = $isInArray ? null : '__mc_k';
        $loop = new Foreach_(new LoadLocal('__mc_a', $haystack->type), $keyVar, '__mc_v', false, new Block([$if], Type::void()));
        $miss = new \Compile\Mir\BoolConst(false, Type::bool_());
        $body = new Block([$loop, new Return_($miss, Type::void())], Type::void());
        // Loose string-in-strings: `==` is numeric only when BOTH sides are
        // numeric strings, so a non-numeric needle (tested once) scans with the
        // byte-compare `===`; the per-element numeric probe is the slow part.
        $elemT = $haystack->type->element ?? null;
        if (!$strict && $needle->type->kind === Type::KIND_STRING
            && $elemT !== null && $elemT->kind === Type::KIND_STRING) {
            $st = $elemT;
            $mk = function (string $op) use ($isInArray, $haystack, $needle, $st) {
                $c = new \Compile\Mir\Cmp(new LoadLocal('__mc_v', $st), new LoadLocal('__mc_n', $needle->type), $op);
                $h = $isInArray ? new \Compile\Mir\BoolConst(true, Type::bool_()) : new LoadLocal('__mc_k', Type::unknown());
                $i = new If_($c, new Block([new Return_($h, Type::void())], Type::void()), null);
                return new Foreach_(new LoadLocal('__mc_a', $haystack->type), $isInArray ? null : '__mc_k', '__mc_v', false, new Block([$i], Type::void()));
            };
            $num = new Call('is_numeric', [new LoadLocal('__mc_n', $needle->type)], Type::bool_());
            // Non-numeric needle: `==` is byte equality, the native strict scan.
            $nl = new LoadLocal('__mc_n', $needle->type);
            $al = new LoadLocal('__mc_a', $haystack->type);
            $scan = $isInArray
                ? new Call('in_array', [$nl, $al, new \Compile\Mir\BoolConst(true, Type::bool_())], Type::bool_())
                : new Call('__mc_search', [$nl, $al], Type::cell());
            $sel = new If_($num, new Block([$mk('==')], Type::void()), new Block([new Return_($scan, Type::void())], Type::void()));
            $body = new Block([$sel, new Return_($miss, Type::void())], Type::void());
        }
        // array_search returns key|false (mixed) → a tagged cell so emitReturn
        // boxes each return and a caller dispatches by tag (`=== false`, echo,
        // use-as-key). in_array is a plain bool.
        $ret = $isInArray ? Type::bool_() : Type::cell();
        $tag = $isInArray ? 'inarray' : 'arrsearch';
        return $this->emitFusedFn(
            $tag,
            [new Param('__mc_n', $needle->type, false, false), new Param('__mc_a', $haystack->type, false, false)],
            $ret,
            $body,
            [$needle, $haystack],
        );
    }

    /**
     * Strict `in_array($n, [c1, c2, …])` over a literal list of int (or string)
     * CONSTANTS → `if ($n === c1) return true; if ($n === c2) …; return false;`,
     * which LLVM folds into a switch. The generic loop compared a tagged cell
     * against each element of a heap vec per call: php-cs-fixer's
     * `TokensAnalyzer::isBinaryOperator` scans 30 token ids that way for every
     * token. An int list takes an int or a cell needle (`?int`, guarded by
     * `is_int`, so a null / float / string needle is a miss as `===` says); a
     * string list takes a string needle. null for anything else.
     */
    private function constListQuery(Node $needle, Node $haystack, bool $early = false): ?Node
    {
        if (!($haystack instanceof ArrayLit)) { return null; }
        $n = \count($haystack->elements);
        if ($n < 1 || $n > 64) { return null; }
        $ints = true;
        $strs = true;
        foreach ($haystack->elements as $el) {
            if ($el->key !== null) { return null; }
            if (!($el->value instanceof \Compile\Mir\IntConst)) { $ints = false; }
            if (!($el->value instanceof \Compile\Mir\StringConst)) { $strs = false; }
        }
        $nk = $needle->type->kind;
        $bool = Type::bool_();
        $void = Type::void();
        $stmts = [];
        $needleParam = $needle->type;
        if ($early) {
            // the needle's type is not final yet (a `string` here may be null once inference settles): the chain takes it as a cell
            $nk = Type::KIND_CELL;
            $needleParam = Type::cell();
        }
        if ($ints && ($nk === Type::KIND_INT || $nk === Type::KIND_CELL)) {
            $it = Type::int_();
            $src = '__mc_n';
            if ($nk === Type::KIND_CELL) {
                $src = '__mc_i';
                $stmts[] = new StoreLocal('__mc_i', new Cast('int', new LoadLocal('__mc_n', Type::unknown()), $it), $it);
            }
            foreach ($haystack->elements as $el) {
                $cmp = new \Compile\Mir\Cmp(new LoadLocal($src, $it), new \Compile\Mir\IntConst($el->value->value, $it), '===');
                $stmts[] = new If_($cmp, new Block([new Return_(new \Compile\Mir\BoolConst(true, $bool), $void)], $void), null);
            }
            if ($nk === Type::KIND_CELL) {
                $guard = new Call('is_int', [new LoadLocal('__mc_n', $needleParam)], $bool);
                $stmts = [new If_($guard, new Block($stmts, $void), null)];
            }
        } elseif ($strs && ($nk === Type::KIND_STRING || $nk === Type::KIND_CELL || $nk === Type::KIND_UNKNOWN || $nk === Type::KIND_UNION)) {
            // a cell needle (a foreach key over a mixed array) takes the cell `===` against a string literal: a tag test
            // and a byte compare, which a strict miss on another tag needs
            $st = Type::string_();
            foreach ($haystack->elements as $el) {
                $cmp = new \Compile\Mir\Cmp(new LoadLocal('__mc_n', $needleParam), new \Compile\Mir\StringConst($el->value->value, $st), '===');
                $stmts[] = new If_($cmp, new Block([new Return_(new \Compile\Mir\BoolConst(true, $bool), $void)], $void), null);
            }
        } else {
            return null;
        }
        $stmts[] = new Return_(new \Compile\Mir\BoolConst(false, $bool), $void);
        return $this->emitFusedFn(
            'inarraylit',
            [new Param('__mc_n', $needleParam, false, false)],
            $bool,
            new Block($stmts, $void),
            [$needle],
        );
    }

    /** `array_map(fn($v)=>E, $a)` → `[$o=[]; foreach($a as $k=>$v){ $o[$k]=E; } return $o]`. */
    private function fuseMap(Node $cbArg, Node $arrArg): ?Node
    {
        if (!$this->isConcreteArray($arrArg->type)) { return null; }
        $clos = $this->eligibleClosure($cbArg, 1);
        if ($clos === null) { return null; }
        $vvar = $this->param($clos->params[0])->name;
        $bodyExpr = $this->closureBodyExpr($clos);
        $u = Type::unknown();
        $store = new StoreElement(new LoadLocal('__mc_o', $u), new LoadLocal('__mc_k', $u), $bodyExpr, $u);
        $loop = new Foreach_(new LoadLocal('__mc_a', $arrArg->type), '__mc_k', $vvar, false, new Block([$store], Type::void()));
        $body = new Block([
            new StoreLocal('__mc_o', new ArrayLit([], $u), $u),
            $loop,
            new Return_(new LoadLocal('__mc_o', $u), Type::void()),
        ], Type::void());
        return $this->emitFusedFn('map', [new Param('__mc_a', $arrArg->type, false, false)], $u, $body, [$arrArg]);
    }

    /** `array_filter($a, fn($v)=>P)` → `[$o=[]; foreach($a as $k=>$v){ if(P) $o[$k]=$v; } return $o]`. */
    private function fuseFilter(Node $arrArg, Node $cbArg): ?Node
    {
        if (!$this->isConcreteArray($arrArg->type)) { return null; }
        $clos = $this->eligibleClosure($cbArg, 1);
        if ($clos === null) { return null; }
        $vvar = $this->param($clos->params[0])->name;
        $pred = $this->closureBodyExpr($clos);
        $u = Type::unknown();
        $store = new StoreElement(new LoadLocal('__mc_o', $u), new LoadLocal('__mc_k', $u), new LoadLocal($vvar, $u), $u);
        $if = new If_($pred, new Block([$store], Type::void()), null);
        $loop = new Foreach_(new LoadLocal('__mc_a', $arrArg->type), '__mc_k', $vvar, false, new Block([$if], Type::void()));
        $body = new Block([
            new StoreLocal('__mc_o', new ArrayLit([], $u), $u),
            $loop,
            new Return_(new LoadLocal('__mc_o', $u), Type::void()),
        ], Type::void());
        return $this->emitFusedFn('filter', [new Param('__mc_a', $arrArg->type, false, false)], $arrArg->type, $body, [$arrArg]);
    }

    /** `array_reduce($a, fn($c,$v)=>E, $i)` → `[$c=$i; foreach($a as $v){ $c=E; } return $c]`. */
    private function fuseReduce(Node $arrArg, Node $cbArg, Node $initArg): ?Node
    {
        if (!$this->isConcreteArray($arrArg->type)) { return null; }
        $clos = $this->eligibleClosure($cbArg, 2);
        if ($clos === null) { return null; }
        $cvar = $this->param($clos->params[0])->name;
        $vvar = $this->param($clos->params[1])->name;
        if ($cvar === $vvar) { return null; }
        $bodyExpr = $this->closureBodyExpr($clos);
        $u = Type::unknown();
        $it = $initArg->type;
        $loop = new Foreach_(
            new LoadLocal('__mc_a', $arrArg->type),
            null,
            $vvar,
            false,
            new Block([new StoreLocal($cvar, $bodyExpr, $u)], Type::void()),
        );
        $body = new Block([
            new StoreLocal($cvar, new LoadLocal('__mc_i', $it), $it),
            $loop,
            new Return_(new LoadLocal($cvar, $u), Type::void()),
        ], Type::void());
        return $this->emitFusedFn(
            'reduce',
            [new Param('__mc_a', $arrArg->type, false, false), new Param('__mc_i', $it, false, false)],
            $u,
            $body,
            [$arrArg, $initArg],
        );
    }

    /**
     * The captureless single-expression closure FunctionDef behind a closure
     * VALUE arg with exactly `$arity` simple user params, or null.
     */
    private function eligibleClosure(Node $closureArg, int $arity): ?FunctionDef
    {
        if ($this->keepTraceFrames) { return null; }
        if ($closureArg->kind !== Node::KIND_CLOSURE) { return null; }
        $cls = $closureArg->type->class ?? '';
        if ($cls === '' || !isset($this->closures[$cls])) { return null; }
        if (($this->captureCount[$cls] ?? -1) !== 0) { return null; }
        $fn = $this->fnDef($this->closures[$cls]);
        if ($fn->isGenerator) { return null; }
        if ($arity >= 0 && \count($fn->params) !== $arity) { return null; }
        foreach ($fn->params as $rawP) {
            $p = $this->param($rawP);
            if ($p->byRef || $p->variadic) { return null; }
            if (\strncmp($p->name, '__mc_', 5) === 0) { return null; }
        }
        $stmts = $fn->body->stmts;
        if (\count($stmts) !== 1) { return null; }
        $ret = $this->node($stmts[0]);
        if ($ret->kind !== Node::KIND_RETURN) { return null; }
        if ($ret->value === null) { return null; }
        return $fn;
    }

    /** Cloned single-return body expression of an eligible closure fn. */
    private function closureBodyExpr(FunctionDef $fn): Node
    {
        $ret = $this->node($fn->body->stmts[0]);
        if ($ret->kind !== Node::KIND_RETURN) {
            throw new \RuntimeException('closureBodyExpr: non-return body');
        }
        return NodeClone::node($this->node($ret->value));
    }

    /**
     * Register a synthesized fused loop function and return a Call to it.
     *
     * @param Param[] $params
     * @param Node[]  $args
     */
    private function emitFusedFn(string $tag, array $params, Type $ret, Block $body, array $args): Node
    {
        $name = '__mc_fuse_' . $tag . '_' . (string)$this->fuseCounter;
        $this->fuseCounter = $this->fuseCounter + 1;
        $this->module->addFunction(new FunctionDef($name, $params, $ret, $body));
        return new Call($name, $args, $ret);
    }

    /** A concretely-shaped array: element (and key, if assoc) is definite. */
    private function isConcreteArray(Type $t): bool
    {
        if (!$t->isArray()) { return false; }
        $e = $t->element;
        if ($e === null || !$this->isConcreteElem($e)) { return false; }
        if ($t->isAssoc()) {
            $key = $t->key;
            if ($key === null || !$this->isConcreteElem($key)) { return false; }
        }
        return true;
    }

    private function isConcreteElem(Type $t): bool
    {
        $k = $t->kind;
        if ($k === Type::KIND_UNKNOWN || $k === Type::KIND_CELL || $k === Type::KIND_VOID) {
            return false;
        }
        if ($k === Type::KIND_ARRAY) { return $this->isConcreteArray($t); }
        return true;
    }

    private function fnDef(FunctionDef $f): FunctionDef { return $f; }
    private function param(\Compile\Mir\Param $p): \Compile\Mir\Param { return $p; }
    private function node(Node $n): Node { return $n; }
    private function block(Node $n): Block { return $n; }
    private function call(Node $n): Call { return $n; }
    private function loadLocal(Node $n): LoadLocal { return $n; }
    private function newObj(Node $n): NewObj { return $n; }
}
