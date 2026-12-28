<?php

namespace Compile\Mir;

/**
 * Concrete MIR node subclasses. One file per logical group keeps
 * the kind / property layout co-located.
 *
 * Child references are intentionally *not* `readonly` — transform
 * passes (ConstFold, DSE, lowering, …) rewrite the tree in place,
 * which is the standard discipline in HHIR / Cranelift / LLVM IR.
 * Leaf payloads (literal int / float / string values, op strings,
 * function names) stay `readonly` since rewrites replace the whole
 * node rather than mutating its payload.
 */

// ── Constants ─────────────────────────────────────────────────────

final class IntConst extends Node
{
    /** `$fromStr`: folded from a canonical numeric-string literal (`$a["1"]`). Only an ARRAY
     *  canonicalises it; an ArrayAccess object gets the string back, see {@see asWritten}. */
    public function __construct(public readonly int $value, Type $type, public readonly bool $fromStr = false)
    {
        parent::__construct(Node::KIND_INT_CONST, $type);
    }

    /** The offset an ArrayAccess object (static, or erased cell/unknown base) must receive:
     *  the string literal as written, not its array-key canonicalisation. */
    public static function asWritten(Node $idx): Node
    {
        if ($idx instanceof IntConst && $idx->fromStr) {
            return new StringConst((string)$idx->value, Type::string_());
        }
        return $idx;
    }

    /** Whether `$n` is an int constant — a literal, or a negated one. Two calls,
     *  not one `?int`: a nullable scalar's null does not read back under self-host. */
    public static function isConstInt(Node $n): bool
    {
        return $n instanceof IntConst || ($n instanceof Neg && $n->operand instanceof IntConst);
    }

    /** The value of an {@see isConstInt} node (0 for any other). */
    public static function valueOf(Node $n): int
    {
        if ($n instanceof IntConst) { return $n->value; }
        if ($n instanceof Neg && $n->operand instanceof IntConst) { return -$n->operand->value; }
        return 0;
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitIntConst($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class FloatConst extends Node
{
    public function __construct(public readonly float $value, Type $type)
    {
        parent::__construct(Node::KIND_FLOAT_CONST, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitFloatConst($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class StringConst extends Node
{
    public function __construct(public readonly string $value, Type $type)
    {
        parent::__construct(Node::KIND_STRING_CONST, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStringConst($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class BoolConst extends Node
{
    public function __construct(public readonly bool $value, Type $type)
    {
        parent::__construct(Node::KIND_BOOL_CONST, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBoolConst($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class NullConst extends Node
{
    public function __construct(Type $type)
    {
        parent::__construct(Node::KIND_NULL_CONST, $type);
    }

    /** An explicit `null` array key (`$a[null]`), as against the NullConst of an append (`$a[]`). */
    public bool $asKey = false;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitNullConst($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

// ── Locals ────────────────────────────────────────────────────────

final class LoadLocal extends Node
{
    // Not readonly: {@see Passes\NarrowScalarGuards} renames a guarded read.
    public function __construct(public string $name, Type $type)
    {
        parent::__construct(Node::KIND_LOAD_LOCAL, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: this read is the value a container
     *  store takes without a count of its own while the local stays live — the
     *  `own_share` +1 is taken right here, on the word just read. Not a child. */
    public ?MemoryOp_ $ownShare = null;

    /** The read in a param's planted entry store: the word as it arrived, in the param's type. */
    public bool $arriving = false;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitLoadLocal($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class StoreLocal extends Node
{
    /** Declared local type from an inline `/** @var T $x *\/` on the binding
     *  statement; seeds the slot type in InferTypes (else null → inferred). */
    public ?Type $declaredType = null;

    public function __construct(
        public readonly string $name,
        public Node $value,
        Type $type,
    ) {
        parent::__construct(Node::KIND_STORE_LOCAL, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: the slot's OLD
     *  value — `drop` releases it after the new value is computed, `own_retain`
     *  takes a +1 on it before a self-append consumes it. Not a child. */
    public ?MemoryOp_ $ownOld = null;
    /** `own_retain` of the value just stored: a borrowed store the flow forces
     *  to own. Not a child. */
    public ?MemoryOp_ $ownNew = null;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStoreLocal($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->value];
    }

    /** The NULL an out-parameter local starts as ({@see Passes\VivifyRefArgs}):
     *  the by-ref callee stores an owned value into the slot, so the slot owns
     *  what it ends up holding. Field order is layout: append after the last. */
    public bool $outParamInit = false;
    /** `$x = $x` on one cell slot the flow manages: a relabel that moves
     *  nothing ({@see Passes\OwnershipFlow}), so the emitter emits no store. */
    public bool $ownRelabel = false;
    /** A hidden local that holds a property read across a call that may
     *  overwrite the slot ({@see Passes\SpillFreshBases::coOwnHeld}): it
     *  co-owns the value by a retain — never a copy, it is never written. */
    public bool $coOwnRead = false;
    /** Box-back facts of a cell slot taking a typed value, set by
     *  {@see Passes\OwnershipFlow}: {@see BOX_REBIND} (an owned slot rebound to
     *  another value), {@see BOX_COOWNS} (the value is an alias that co-owns what
     *  it boxes, {@see AliasOwn::coOwns}), {@see BOX_SELF_DROP} (the slot boxes its
     *  own raw array, whose predecessor the plan drops). Storage facts (global,
     *  reference box, by-ref capture) stay with the emitter. */
    public int $boxBack = 0;

    public const BOX_REBIND = 1;
    public const BOX_COOWNS = 2;
    public const BOX_SELF_DROP = 4;
}

// ── Arithmetic ────────────────────────────────────────────────────

final class Add extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_ADD, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitAdd($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

final class Sub extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_SUB, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitSub($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

final class Mul extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_MUL, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitMul($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

final class Div extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_DIV, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitDiv($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

final class Mod extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_MOD, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitMod($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

// ── Unary ─────────────────────────────────────────────────────────

final class Neg extends Node
{
    public function __construct(
        public Node $operand,
        Type $type,
    ) {
        parent::__construct(Node::KIND_NEG, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitNeg($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

final class Not_ extends Node
{
    public function __construct(public Node $operand)
    {
        parent::__construct(Node::KIND_NOT, Type::bool_());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitNot($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

/**
 * Bitwise binary op: `op` ∈ shl | shr | and | or | xor. Integer, except `and`
 * `or` `xor` over two strings, which are byte-wise and answer a string.
 */
final class BitOp extends Node
{
    public function __construct(
        public readonly string $op,
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_BITOP, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBitOp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }

    /**
     * A string-typed `&` `|` `^` `~` MINTS its result (`__mir_str_bitop`), and a
     * cell-typed one boxes either that fresh string or an int: a +1 its consumer
     * owns, exactly like a Concat. The ONE predicate every half of the ownership
     * contract asks — the pass that schedules the release and the emitter that
     * skips the co-owner retain must agree, or the value is freed twice or never.
     */
    public static function mintsFresh(Node $n): bool
    {
        $k = $n->kind;
        if ($k !== Node::KIND_BITOP && $k !== Node::KIND_BITNOT) { return false; }
        $tk = $n->type->kind;
        return $tk === Type::KIND_STRING || $tk === Type::KIND_CELL;
    }
}

/** `~$x` — integer bitwise complement; byte-wise over a string. */
final class BitNot_ extends Node
{
    public function __construct(public Node $operand, Type $type)
    {
        parent::__construct(Node::KIND_BITNOT, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBitNot($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

/**
 * String concatenation (`.`). Always produces a `string`; operands
 * that aren't strings are coerced at lowering / emit time (int →
 * decimal text, etc.).
 */
final class Concat extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
    ) {
        parent::__construct(Node::KIND_CONCAT, Type::string_());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitConcat($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

// ── Statements ────────────────────────────────────────────────────

final class Echo_ extends Node
{
    /** @param Node[] $exprs */
    public function __construct(public array $exprs, Type $type)
    {
        parent::__construct(Node::KIND_ECHO, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitEcho($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->exprs;
    }
}

final class Return_ extends Node
{
    public function __construct(public ?Node $value, Type $type)
    {
        parent::__construct(Node::KIND_RETURN, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: the `drop` of every local owned on
     *  this return path, run after the value (and any finally) is evaluated.
     *  Not children.
     *  @var MemoryOp_[] */
    public array $ownDrops = [];
    /** The returned local is OWNED on this path: its reference moves to the
     *  caller. Otherwise the return takes the +1 a borrow owes. */
    public bool $ownMove = false;
    /** @var array<string, bool> the locals among {@see $ownDrops} whose drop
     *  waits for the returned WORD: the value is a conditional the return takes
     *  no +1 on ({@see Ownership::returnArmLocals}), so the arm that ran moves to
     *  the caller and only the others drop — decided by identity at run time. */
    public array $ownArms = [];

    public function accept(EmitVisitor $v): string
    {
        return $v->visitReturn($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->value === null ? [] : [$this->value];
    }
}

final class Call extends Node
{
    /** @param Node[] $args */
    public function __construct(
        // Non-readonly: {@see Passes\Monomorphize} repoints a call to a
        // specialized copy (`f` → `f$mono$p0_vec_int`) in place — the args
        // and result type are unchanged, only the callee name.
        public string $function,
        public array $args,
        Type $type,
    ) {
        parent::__construct(Node::KIND_CALL, $type);
    }

    /** Set when this call is the operand of a `(void)` cast in statement
     *  position — php's sanctioned way to silence a #[\Override]-style
     *  #[\NoDiscard] warning. Declared LAST: a field added mid-struct shifts
     *  every later offset, a self-host layout hazard. */
    public bool $voidCast = false;

    /** How many arguments the SOURCE wrote at this call site, before
     *  {@see Passes\LowerFns::defaultFillArgs} padded the list out to the
     *  parameter count. -1 = not recorded. The only carrier of that fact: by
     *  emit time `$args` is always exactly arity-many. Declared LAST. */
    public int $srcArgc = -1;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own just before the call
     *  runs (its operands evaluated), name → its `drop` op — what an unwind
     *  through this call must drop ({@see NothrowSummary::callMayThrow}).
     *  Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];

    /** Leading args the SOURCE did not write: 1 for a method routed here with
     *  its receiver prepended ({@see MethodCall_::$direct}), whose `$srcArgc`
     *  counts the written args only. Declared LAST. */
    public int $recvArgs = 0;

    /** arg index => the TypeError text up to the given type, for a CELL argument bound to a class-typed
     *  param: a scalar-tagged cell there is php's TypeError ({@see Passes\EmitLlvmExpr::unboxCellArg}).
     *  @var array<int, string> */
    public array $objArgHeads = [];


    public function accept(EmitVisitor $v): string
    {
        return $v->visitCall($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->args;
    }
}

final class Block extends Node
{
    /** Built untyped: a VALUE block, retyped from its last node on EVERY inference run. */
    public bool $fromLast = false;

    /** @param Node[] $stmts */
    public function __construct(public array $stmts, Type $type)
    {
        parent::__construct(Node::KIND_BLOCK, $type);
        $this->fromLast = $type->kind === Type::KIND_UNKNOWN;
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBlock($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->stmts;
    }
}

/**
 * Explicit memory operation. EmitLlvm *consumes* these; it never invents
 * retain / release for a local from its feature handlers.
 *
 * `op` — `arena_enter` / `arena_leave` ({@see Passes\InsertMemoryOps}: the
 *        frame's arena scope); `drop`, `own_retain` and the registrations
 *        `own_local` / `own_local_b` ({@see Passes\OwnershipFlow}); `own_share`
 *        rides on a {@see LoadLocal}, never in a statement list.
 * `flavor` — the release class the runtime helper dispatches on (the
 *        {@see Passes\EmitLlvmMemory::rcReleaseFlavor} vocabulary; empty for
 *        the arena scope).
 * `target` — the local the op acts on (a `LoadLocal`; null for the arena scope).
 */
final class MemoryOp_ extends Node
{
    public function __construct(
        public readonly string $op,
        public readonly string $flavor,
        public ?Node $target,
        Type $type,
    ) {
        parent::__construct(Node::KIND_MEMORY_OP, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitMemoryOp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->target === null ? [] : [$this->target];
    }
}

// ── Comparison ────────────────────────────────────────────────────

final class Cmp extends Node
{
    // Field order matches the other binLeft/binRight-routed binary nodes
    // (Add/Sub/…): `left`,`right` first so a base-`Node`-typed read of
    // `->left`/`->right` in {@see Walk::children} lands at the same slot
    // across every arithmetic/compare node. `op` trails.
    public function __construct(
        public Node $left,
        public Node $right,
        public readonly string $op,
    ) {
        parent::__construct(Node::KIND_CMP, Type::bool_());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitCmp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

/**
 * `$a <=> $b` → -1 / 0 / +1. A PRIMITIVE, not `($a > $b) - ($a < $b)`: that
 * expansion evaluated BOTH operands TWICE (a side-effecting operand ran twice,
 * and a sort comparator paid for two full compares), and it cannot express
 * PHP's uncomparable answer. Field order matches the other binLeft/binRight
 * binary nodes so a base-`Node`-typed `->left` read lands on the same slot.
 */
final class Spaceship extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
    ) {
        parent::__construct(Node::KIND_SPACESHIP, Type::int_());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitSpaceship($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}


// ── Control flow ──────────────────────────────────────────────────

final class If_ extends Node
{
    public function __construct(
        public Node $cond,
        public Block $then,
        public ?Block $else,
    ) {
        parent::__construct(Node::KIND_IF, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitIf($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->cond, $this->then];
        if ($this->else !== null) { $out[] = $this->else; }
        return $out;
    }
}

final class While_ extends Node
{
    public function __construct(
        public Node $cond,
        public Block $body,
    ) {
        parent::__construct(Node::KIND_WHILE, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitWhile($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->cond, $this->body];
    }
}

final class IncDec extends Node
{
    public function __construct(
        public string $name,
        public string $op,      // '+' or '-'
        public bool $prefix,
        Type $type,
    ) {
        parent::__construct(Node::KIND_INCDEC, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitIncDec($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class StaticProp_ extends Node
{
    public function __construct(public string $global, Type $type)
    {
        parent::__construct(Node::KIND_STATIC_PROP, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStaticProp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class StoreStaticProp_ extends Node
{
    /**
     * `$declared` is the property's DECLARED type, which `$type` cannot carry —
     * InferTypes overwrites `$type` with the assigned value's type (an assignment
     * is an expression). The emitter needs the declared one to decide whether the
     * slot is a self-describing cell that must be boxed on store; it has no
     * static-prop type table of its own. Trailing + nullable, so the field ORDER
     * of every node before it is untouched ({@see NodeClone}).
     */
    public function __construct(public string $global, public Node $value, Type $type,
                                public ?Type $declared = null)
    {
        parent::__construct(Node::KIND_STORE_STATIC_PROP, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStoreStaticProp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->value];
    }
}

/**
 * `static $n = <init>;` inside a function body. Backed by a module
 * global value cell; `guard` (if non-empty) is a once-init flag cell
 * so the init runs on the first call only. Reads/writes of `$name`
 * inside the function route to `cell` instead of a stack slot.
 */
final class StaticLocalDecl_ extends Node
{
    public function __construct(
        public string $name,
        public string $cell,
        public string $guard,
        public ?Node $init,
        Type $type,
    ) {
        parent::__construct(Node::KIND_STATIC_LOCAL_DECL, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStaticLocalDecl($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->init === null ? [] : [$this->init];
    }
}

/** `throw $value` — `@__mc_throw`: an unwind to the nearest PHP catch pad. */
final class Throw_ extends Node
{
    public function __construct(public Node $value, Type $type)
    {
        parent::__construct(Node::KIND_THROW, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: the thrown local is Own and the
     *  throw leaves the function, so its +1 moves into `@__mir_thrown` (no
     *  retain). Declared LAST. */
    public bool $ownMove = false;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own when the throw
     *  raises (the moved thrown local excluded), name → its `drop` op — what
     *  the unwind out of this frame drops. Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];

    public function accept(EmitVisitor $v): string
    {
        return $v->visitThrow($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->value];
    }
}

/**
 * `yield`, `yield $v`, `yield $k => $v`, `yield from $v` inside a
 * generator. `value` is null for a bare `yield;`; `key` is null unless
 * `$k => $v`; `from` marks delegation. EmitLlvm lowers it to
 * store-current / set-state / suspend within the resume function.
 */
final class Yield_ extends Node
{
    public function __construct(
        public ?Node $key,
        public ?Node $value,
        public bool $from,
        Type $type,
    ) {
        parent::__construct(Node::KIND_YIELD, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: the locals Own while the generator
     *  is suspended here, name → its `drop` op — what destroying the frame at
     *  this yield, or an exception injected into it, drops. Not copied by
     *  {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];

    public function accept(EmitVisitor $v): string
    {
        return $v->visitYield($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [];
        if ($this->key !== null) { $out[] = $this->key; }
        if ($this->value !== null) { $out[] = $this->value; }
        return $out;
    }
}

/** One `catch (A | B $e) { ... }` arm of a {@see TryCatch_}. */
final class MirCatch
{
    /**
     * @param string[] $types accepted class names
     * @param Node[]   $body
     */
    public function __construct(
        public array $types,
        public ?string $var,
        public array $body,
    ) {}
}

/** `try { } catch { } finally { }` — calls in the body `invoke` the try's landing pad. */
final class TryCatch_ extends Node
{
    /** Generator frame slot indices for the depth snapshots ($idb / $od);
     *  -1 outside a generator. A yield inside the try makes the resume switch
     *  bypass the entry-block depth SSA, so the snapshot lives in the frame. */
    public int $genDepthSlot = -1;
    public int $genOuterSlot = -1;
    /** Frame slot for the finally pending-flag (and +1 for the pending-value);
     *  -1 when not a generator finally. Allocas would sit past the resume
     *  switch and not dominate; the frame cell survives + dominates. */
    public int $genPendSlot = -1;
    /** Frame slot for the BACKTRACE depth saved at try entry; -1 outside a
     *  generator. Same reason as the three above, and it was the one left on an
     *  inline alloca: the slot is written where the `try` sits and read in the
     *  catch landing pad, so a resume switch entering past that block leaves the
     *  alloca dominating neither. Declared LAST — a field added mid-struct
     *  shifts every later offset. */
    public int $genBtSlot = -1;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own at catch entry —
     *  what the re-raise of an exception no catch matched drops on its way
     *  out of the frame. Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownCatch = [];
    /** The locals Own when the finally ends — what its re-raise of a pending
     *  exception drops. Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownFinally = [];

    /**
     * @param Node[]      $tryBody
     * @param MirCatch[]  $catches
     * @param Node[]      $finallyBody (empty when no finally)
     */
    public function __construct(
        public array $tryBody,
        public array $catches,
        public array $finallyBody,
        public bool $hasFinally,
        Type $type,
    ) {
        parent::__construct(Node::KIND_TRY_CATCH, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitTryCatch($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [];
        foreach ($this->tryBody as $s) { $out[] = $s; }
        foreach ($this->catches as $c) {
            foreach ($c->body as $s) { $out[] = $s; }
        }
        foreach ($this->finallyBody as $s) { $out[] = $s; }
        return $out;
    }
}

/** `$y = &$x` — bind local `target` as an alias of local `source`. */
final class RefAlias_ extends Node
{
    public function __construct(public string $target, public string $source, Type $type)
    {
        parent::__construct(Node::KIND_REF_ALIAS, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitRefAlias($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

/** `$r = &fn(...)` — bind `$r` as a reference to a by-ref return. */
final class RefBind_ extends Node
{
    public function __construct(public string $target, public Node $call, Type $type)
    {
        parent::__construct(Node::KIND_REF_BIND, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitRefBind($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->call];
    }
}

/** `$x = &<lvalue>` where lvalue is a container slot (`$obj->prop`, `$a[$k]`).
 *  $x's slot is bound to the ADDRESS of the slot so reads/writes of $x deref
 *  it (the refLocals mechanism), aliasing the property / element. */
final class RefAddr_ extends Node
{
    /** The local is typed ERASED, whatever the slot's own type: a computed
     *  property name (`&$this->$p`) binds one local to slots of several types. */
    public bool $erased = false;

    public function __construct(public string $target, public Node $lvalue, Type $type)
    {
        parent::__construct(Node::KIND_REF_ADDR, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitRefAddr($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->lvalue];
    }
}

/** `&<lvalue>` in a position that STORES the result — an array-literal element
 *  today. Unlike {@see RefAddr_}, which binds a named local to an address and is
 *  a statement, this is an EXPRESSION: it evaluates to a NaN-boxed cell tagged
 *  REF whose payload is the address of the reference's one-word box.
 *
 *  Its lvalue is the same shape {@see \Compile\Mir\Passes\EmitLlvmLocals::
 *  byRefAddrOf} already answers, so the create seam is that address plus a tag.
 *  What makes the address a BOX rather than a bare slot is the promotion — see
 *  {@see \Compile\Mir\Module::$hasRefCells} and docs/design/reference-cells.md. */
final class RefCell_ extends Node
{
    public function __construct(public Node $refSource, Type $type)
    {
        parent::__construct(Node::KIND_REF_CELL, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitRefCell($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->refSource];
    }
}

/** `goto L;` — an unconditional branch to the block emitted for label `L`. */
final class Goto_ extends Node
{
    public function __construct(public string $label, Type $type)
    {
        parent::__construct(Node::KIND_GOTO, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitGoto($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

/** `L:` — a statement label; EmitLlvm materializes a block a `goto L` targets. */
final class Label_ extends Node
{
    public function __construct(public string $name, Type $type)
    {
        parent::__construct(Node::KIND_LABEL, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitLabel($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

/** `$obj::class` — the runtime class name of `operand` as a string. */
final class ClassName_ extends Node
{
    public function __construct(public Node $operand, Type $type)
    {
        parent::__construct(Node::KIND_CLASS_NAME, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitClassName($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

/** `isset($a, $b, ...)` — true iff every target is set and non-null. */
final class Isset_ extends Node
{
    /** @param Node[] $targets */
    public function __construct(public array $targets, Type $type)
    {
        parent::__construct(Node::KIND_ISSET, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitIsset($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->targets;
    }
}

/** `unset($a, $b, ...)` — clear each target. */
final class Unset_ extends Node
{
    /** @param Node[] $targets */
    public function __construct(public array $targets, Type $type)
    {
        parent::__construct(Node::KIND_UNSET, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitUnset($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->targets;
    }
}

final class Closure_ extends Node
{
    /**
     * @param Node[] $captures captured vars, in fn-param order. A by-value
     *   capture is a LoadLocal (its value is packed into the env); a by-ref
     *   capture (`use (&$x)`) has its slot ADDRESS packed instead — flagged
     *   index-parallel in {@see $captureByRef}, emitted as a refLocal in the
     *   closure body.
     * @param bool[] $captureByRef index-parallel: true = by-reference capture.
     */
    public function __construct(
        public int $id,
        public array $captures,
        Type $type,
        public array $captureByRef = [],
    ) {
        parent::__construct(Node::KIND_CLOSURE, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitClosure($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->captures;
    }
}

final class Invoke_ extends Node
{
    /** @param Node[] $args */
    public function __construct(
        public Node $callee,
        public array $args,
        Type $type,
    ) {
        parent::__construct(Node::KIND_INVOKE, $type);
    }

    /** Set by {@see Passes\OwnershipFlow}: the locals Own just before the call
     *  runs (its operands evaluated), name → its `drop` op — what an unwind
     *  through this call must drop ({@see NothrowSummary::callMayThrow}).
     *  Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];

    /** Index-parallel to {@see $args}: the name of a named argument, '' for a
     *  positional one. Empty when the call has none. Bound by
     *  {@see Passes\ResolveMethodFcc} once the callee closure is known.
     *  Declared LAST: a field added mid-struct shifts every later offset.
     * @var string[] */
    public array $argNames = [];

    /** See {@see Call::$srcArgc}; -2: a known closure (EmitLlvm skips the erased-callee object arm). Declared LAST. */
    public int $srcArgc = -1;

    /** Spelled `call_user_func($f, …)`: php passes its arguments by value, so none is a `ZEND_SEND_VAL` refusal.
     *  Declared LAST. */
    public bool $byValue = false;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitInvoke($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->callee];
        foreach ($this->args as $a) { $out[] = $a; }
        return $out;
    }
}

final class NullCoalesce_ extends Node
{
    public function __construct(
        public Node $left,
        public Node $right,
        Type $type,
    ) {
        parent::__construct(Node::KIND_NULLCOALESCE, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitNullCoalesce($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->left, $this->right];
    }
}

final class Instanceof_ extends Node
{
    public function __construct(
        public Node $operand,
        public string $class,
    ) {
        parent::__construct(Node::KIND_INSTANCEOF, Type::bool_());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitInstanceof($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

final class Cast extends Node
{
    public function __construct(
        public string $target,  // 'int' | 'float' | 'string' | 'bool'
        public Node $operand,
        Type $type,
    ) {
        parent::__construct(Node::KIND_CAST, $type);
    }

    /** A `string` cast of a cell keeps NULL as NULL (a `?string` param's null), not "". */
    public bool $keepNull = false;

    /** Non-empty: a string operand that is not numeric raises a TypeError with this text instead of parsing to 0. */
    public string $typeErr = '';

    public function accept(EmitVisitor $v): string
    {
        return $v->visitCast($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

final class Ternary extends Node
{
    public function __construct(
        public Node $cond,
        public ?Node $then,     // null for short ternary `?:`
        public Node $else_,
        Type $type,
        // Nullsafe desugar (`$o?->prop`): the null arm must stay representable
        // (a tagged cell), so InferTypes unifies to a nullable cell. A plain
        // ternary keeps its historical "null arm takes the other branch's type".
        public bool $nullable = false,
    ) {
        parent::__construct(Node::KIND_TERNARY, $type);
    }

    /** Spelled so in the source (`?:`, `&&`, `||`, `??`), not a desugaring's own branch: php sends its result by
     *  value. Declared LAST. */
    public bool $source = false;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitTernary($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->cond, $this->else_];
        if ($this->then !== null) { $out[] = $this->then; }
        return $out;
    }
}

/** One `case v:` / `default:` arm of a {@see Switch_}. value null = default. */
final class SwitchArm_
{
    /** @param Node[] $body */
    public function __construct(
        public ?Node $value,
        public array $body,
    ) {}
}

final class Switch_ extends Node
{
    /** @param SwitchArm_[] $arms */
    public function __construct(
        public Node $subject,
        public array $arms,
    ) {
        parent::__construct(Node::KIND_SWITCH, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitSwitch($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->subject];
        foreach ($this->arms as $arm) {
            if ($arm->value !== null) { $out[] = $arm->value; }
            foreach ($arm->body as $s) { $out[] = $s; }
        }
        return $out;
    }
}

/** One `conds => body` arm of a {@see Match_}. conds null = default. */
final class MatchArm_
{
    /** @param Node[]|null $conds */
    public function __construct(
        public ?array $conds,
        public Node $body,
    ) {}
}

final class Match_ extends Node
{
    /** @param MatchArm_[] $arms */
    public function __construct(
        public Node $subject,
        public array $arms,
        Type $type,
    ) {
        parent::__construct(Node::KIND_MATCH, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitMatch($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->subject];
        /** @var MatchArm_[] $marms */
        $marms = $this->arms;
        foreach ($marms as $arm) {
            /** @var Node[]|null $conds */
            $conds = $arm->conds;
            if ($conds !== null) {
                foreach ($conds as $c) { $out[] = $c; }
            }
            $out[] = $arm->body;
        }
        return $out;
    }
}

final class Foreach_ extends Node
{
    public function __construct(
        public Node $array,
        public ?string $keyVar,
        public string $valueVar,
        public bool $byRef,
        public Block $body,
    ) {
        parent::__construct(Node::KIND_FOREACH, Type::void());
    }

    /**
     * Frame-slot base for the array iterator state (cursor + array ptr) when
     * this foreach is INSIDE a generator — its iterator state must survive a
     * `yield` suspension, so it lives in the heap frame, not stack allocas.
     * -1 outside a generator (use ordinary allocas). Set by EmitLlvm's
     * generator frame-layout pass.
     */
    public int $genSlotBase = -1;

    /**
     * Object-iterator dispatch (set by InferTypes): the class whose
     * Iterator protocol (rewind/valid/current/key/next) drives this foreach,
     * or '' for an array / generator. {@see $iterAggregate} true when the
     * subject is an IteratorAggregate (call getIterator() first → $iterClass
     * is the returned iterator's class).
     */
    public string $iterClass = '';
    public bool $iterAggregate = false;
    /** Synthetic local holding the iterator for the object path, named by
     *  {@see EmitLlvmLocals::preallocateLocals} so its slot alloca lands in the
     *  ENTRY block. Emitted lazily (and unhoisted) when still ''. */
    public string $iterName = '';
    /** Object-iterator path: the type `current()` of {@see $iterClass}
     *  answers — a method return, so a +1 the loop variable may co-own
     *  ({@see Passes\InsertMemoryOps::foreachValueSlotType}). Set by InferTypes. */
    public ?Type $iterValueType = null;

    /** Set by {@see Passes\OwnershipFlow}: whether this loop's value binding
     *  co-owns (the emitter retains each element), and the `drop` of the
     *  value / key the slot holds at the head, run before each binding. */
    public bool $ownCoOwn = false;
    public ?MemoryOp_ $ownDropValue = null;
    public ?MemoryOp_ $ownDropKey = null;
    /** Set by {@see Passes\OwnershipFlow}: the key var takes its own +1 of a
     *  generator's key — the frame drops its own at the next yield. */
    public bool $ownKey = false;
    /** Set by {@see Passes\OwnershipFlow} on a co-owning loop: a `drop` of the
     *  value var at the class THIS loop binds it — the flavor its retain takes. */
    public ?MemoryOp_ $ownBind = null;
    /** Set by {@see Passes\OwnershipFlow}: a `drop` of the iterator local
     *  ({@see $iterName}) before the loop takes a new iterator — an earlier
     *  run of this loop an exception left may still hold one. */
    public ?MemoryOp_ $ownDropIter = null;
    /** Set by {@see Passes\OwnershipFlow} on an iterator loop: the locals Own
     *  while it steps its iterator (the iterator local among them) — what an
     *  exception out of `rewind` / `valid` / `current` / `key` / `next` or a
     *  generator's resume drops on its way out of the frame.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];
    /** The body binds the real loop variable by reference itself (`$v = &$xs[$k]`,
     *  {@see Passes\LowerStmts::foreachBindingCapturedRef}); `$valueVar` is a dummy
     *  and the by-ref step must not write it back into the element. */
    public bool $bindRef = false;

    /** Set by InferTypes: the subject is a SplFixedArray bound to a class
     *  (`@extends SplFixedArray<Token>`) whose loop the emitter runs over the
     *  native buffer, binding each element as that class's pointer
     *  ({@see Passes\EmitLlvmHmap::emitForeachDs}); {@see $iterValueType} is the class.
     *  Not copied by {@see NodeClone}: InferTypes sets it on every run. */
    public bool $fixedBuf = false;

    /** Object-iterator path: the type `key()` of {@see $iterClass} answers — a
     *  +1 like {@see $iterValueType}'s, so the key variable owns it
     *  ({@see Passes\OwnershipFlow::scanForeach}). Set by InferTypes on every
     *  run, not copied by {@see NodeClone}. Declared LAST. */
    public ?Type $iterKeyType = null;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitForeach($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->array, $this->body];
    }
}

final class For_ extends Node
{
    public function __construct(
        public ?Node $init,
        public ?Node $cond,
        public ?Node $step,
        public Block $body,
    ) {
        parent::__construct(Node::KIND_FOR, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitFor($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [];
        if ($this->init !== null) { $out[] = $this->init; }
        if ($this->cond !== null) { $out[] = $this->cond; }
        if ($this->step !== null) { $out[] = $this->step; }
        $out[] = $this->body;
        return $out;
    }
}

final class DoWhile_ extends Node
{
    public function __construct(
        public Block $body,
        public Node $cond,
    ) {
        parent::__construct(Node::KIND_DOWHILE, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitDoWhile($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->body, $this->cond];
    }
}

final class Break_ extends Node
{
    public function __construct(public int $level = 1)
    {
        parent::__construct(Node::KIND_BREAK, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBreak($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

final class Continue_ extends Node
{
    public function __construct(public int $level = 1)
    {
        parent::__construct(Node::KIND_CONTINUE, Type::void());
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitContinue($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

// ── Containers ────────────────────────────────────────────────────

/**
 * One element of an `ArrayLit`. `key` is null for positional slots.
 * Positional + keyed mix is allowed mid-array — InferTypes decides
 * whether the literal lattice-narrows to `vec[T]` (all positional)
 * or `assoc[K,V]` (any keyed).
 */
final class ArrayElement_
{
    public function __construct(
        public ?Node $key,
        public Node $value,
    ) {}
}

final class ArrayLit extends Node
{
    /** @param ArrayElement_[] $elements */
    public function __construct(public array $elements, Type $type)
    {
        parent::__construct(Node::KIND_ARRAY_LIT, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitArrayLit($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [];
        foreach ($this->elements as $el) {
            if ($el->key !== null) { $out[] = $el->key; }
            $out[] = $el->value;
        }
        return $out;
    }
}

final class ArrayAccess_ extends Node
{
    public function __construct(
        public Node $array,
        public Node $index,
        Type $type,
    ) {
        parent::__construct(Node::KIND_ARRAY_ACCESS, $type);
    }

    /**
     * A constant-key read off a SHAPE: 1 = the emitter checks the word's tag
     * against this node's (field) type and throws TypeError on a mismatch;
     * 2 = the same, but a NULL word passes (a `key?:`/`?T` field, or the
     * subject of `??`). 0 = not a shaped read. Set by InferNodes on every run.
     * `inferIsset` clears the flag only on a DIRECT array-access target — a
     * nested probe (`isset($rec['k']->x)`) keeps the INNER read's flag, since
     * that read is not itself the thing being probed.
     */
    public int $shapeCheck = 0;

    /**
     * The direct subject of `isset()`, `empty()` or `??`: a PROBE for a key,
     * which php answers false / the default without a warning even when a
     * sealed shape does not name the key. Set at lowering; TypeCheck's
     * unnamed-key rule skips a probe.
     */
    public bool $probe = false;

    /**
     * A BY-REF argument to a parameter its callee keeps a reference to
     * ({@see Passes\VivifyRefArgs}): the element is promoted to a reference box
     * and the callee gets the box, so the stored reference shares the element.
     */
    public bool $refStored = false;

    /**
     * A READ the source wrote outside `@`: a missing key throws php's warning
     * text as OutOfBoundsException (`Undefined array key 5`), a string offset
     * past either end `Uninitialized string offset 5` (#718). Reads the compiler
     * synthesizes keep the quiet default. A {@see $probe} never throws.
     */
    public bool $missThrows = false;

    /** An element of `[$a, $b] = $rhs`: php reads a base that is no array (null, a scalar) as null targets, silently. Appended, never reordered. */
    public bool $destructure = false;

    /**
     * A base php fetches AFTER the key in `$base[$k]` under isset / `??` (delayed
     * fetch): a variable, a property, a static property or an element of one.
     * A call base (`f()[$k]`) runs first.
     */
    public static function keyBeforeBase(Node $n): bool
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL || $n->kind === Node::KIND_STATIC_PROP) {
            return true;
        }
        if ($n instanceof PropertyAccess_) {
            return self::keyBeforeBase($n->object);
        }
        if ($n instanceof ArrayAccess_) {
            // An inner key that can run code keeps its source order.
            $ik = $n->index->kind;
            if ($ik !== Node::KIND_LOAD_LOCAL && $ik !== Node::KIND_INT_CONST && $ik !== Node::KIND_STRING_CONST) {
                return false;
            }
            return self::keyBeforeBase($n->array);
        }
        return false;
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitArrayAccess($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->array, $this->index];
    }
}

final class Spread_ extends Node
{
    /** The argument array of `call_user_func_array` (php binds it before the call: a positional entry after a named one is not "during unpacking"). */
    public bool $bound = false;

    public function __construct(
        public Node $operand,
        Type $type,
    ) {
        parent::__construct(Node::KIND_SPREAD, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitSpread($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->operand];
    }
}

final class StoreElement extends Node
{
    public function __construct(
        public Node $array,
        public Node $index,
        public Node $value,
        Type $type,
    ) {
        parent::__construct(Node::KIND_STORE_ELEMENT, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStoreElement($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->array, $this->index, $this->value];
    }
}

// ── Objects ───────────────────────────────────────────────────────

/**
 * `new $cls(args)` — the class comes from a value at runtime. The emitter tests
 * the name against every class whose constructor can take these arguments, and
 * throws if none matches (PHP's "Class not found").
 */
final class NewDynObj extends Node
{
    /** @param Node[] $args */
    public function __construct(
        public Node $classExpr,
        public array $args,
        Type $type,
    ) {
        parent::__construct(Node::KIND_NEW_DYN_OBJ, $type);
    }

    /** See {@see Call::$srcArgc}. Declared LAST, as on {@see NewObj} — the
     *  promoted-parameter order is load-bearing.
     *
     *  ⚠ {@see EmitLlvmObjects::emitNewDynObj} has ALWAYS read this field, and
     *  it was never declared: under Zend that is "Undefined property" and a
     *  TypeError from `faPush`, and self-hosted it is a read of a field that is
     *  not there. `new $cls()` on a class with a defaulted constructor is the
     *  witness — pdo's `fetchObject('Row')` built the object with an EMPTY
     *  promoted `$tag` instead of its default `'-'`. */
    public int $srcArgc = -1;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitNewDynObj($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->classExpr];
        foreach ($this->args as $a) { $out[] = $a; }
        return $out;
    }
}

final class NewObj extends Node
{
    /** @param Node[] $args */
    public function __construct(
        public readonly string $class,
        public array $args,
        Type $type,
    ) {
        parent::__construct(Node::KIND_NEW_OBJ, $type);
    }

    /** Allocate and initialise the instance but do NOT run `__construct` —
     *  php's `unserialize` rebuilds an object without it, and so must the
     *  generated `__mc_unser_alloc`. Set by the `__mc_new_uninit('C')` desugar;
     *  declared AFTER the constructor so the promoted-parameter order (which is
     *  load-bearing) does not shift. */
    public bool $bare = false;

    /** See {@see Call::$srcArgc}. Declared LAST. */
    public int $srcArgc = -1;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own just before the call
     *  runs (its operands evaluated), name → its `drop` op — what an unwind
     *  through this call must drop ({@see NothrowSummary::callMayThrow}).
     *  Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];


    public function accept(EmitVisitor $v): string
    {
        return $v->visitNewObj($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->args;
    }
}

final class PropertyAccess_ extends Node
{
    public function __construct(
        public Node $object,
        public readonly string $property,
        Type $type,
    ) {
        parent::__construct(Node::KIND_PROPERTY_ACCESS, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitPropertyAccess($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->object];
    }

    /** Set by {@see Passes\InferScans::markByRefPropTypeError}: this TYPED
     *  property is a by-ref argument to a param of another scalar type, which
     *  php refuses with a TypeError — the message around `get_debug_type` of
     *  the value. '' when the binding is fine. Field order is layout: append. */
    public string $byRefTypeErrorHead = '';
    public string $byRefTypeErrorTail = '';

    /** Set at emission ({@see Passes\EmitLlvmObjects::markInitReads}): a plain
     *  READ of the value — not the base of a write, a reference or a by-ref
     *  argument — so an uninitialized typed slot throws. Appended: layout. */
    public bool $initCheck = false;
}

/**
 * One `'name' => value` override of a PHP 8.5 clone-with. A typed holder
 * (not a `[string, Node]` tuple): a heterogeneous tuple infers a cell
 * array and BOXES the name, so a reader expecting a raw string (e.g.
 * propertyOffset) gets a NaN-boxed value → strlen faults. Fixed fields
 * read at fixed offsets, no boxing.
 */
final class CloneWith
{
    public function __construct(
        public readonly string $name,
        public Node $value,
    ) {}
}

final class Clone_ extends Node
{
    /** @param CloneWith[] $withProps name => value overrides (8.5 clone-with) */
    public function __construct(
        public Node $object,
        public array $withProps,
        Type $type,
    ) {
        parent::__construct(Node::KIND_CLONE, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitClone($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->object];
        foreach ($this->withProps as $pair) { $out[] = $pair->value; }
        return $out;
    }
}

final class DynProp_ extends Node
{
    public function __construct(public Node $object, public Node $name, Type $type)
    {
        parent::__construct(Node::KIND_DYN_PROP, $type);
    }

    /** No visibility check — a callable array's method ({@see RuntimeLibrary}'s dispatch). */
    public const ANY_SCOPE = '*';

    /** The LEXICAL class of the call site ("" = global scope): a dynamic
     *  `$o->$m()` may reach a private/protected method only from its class
     *  (or, protected, its hierarchy) — php's visibility rule is per call site. */
    public string $scope = '';

    /** A plain read ({@see PropertyAccess_::$initCheck}). Appended: layout. */
    public bool $initCheck = false;

    public function accept(EmitVisitor $v): string
    {
        return $v->visitDynProp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->object, $this->name];
    }
}

final class StoreDynProp_ extends Node
{
    public function __construct(public Node $object, public Node $name, public Node $value, Type $type)
    {
        parent::__construct(Node::KIND_STORE_DYN_PROP, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStoreDynProp($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->object, $this->name, $this->value];
    }
}

final class StoreProperty extends Node
{
    public function __construct(
        public Node $object,
        public readonly string $property,
        public Node $value,
        Type $type,
        /** Write straight to the backing slot, skipping any set hook (default
         *  initialisation of a hooked property). */
        public bool $bypassHook = false,
    ) {
        parent::__construct(Node::KIND_STORE_PROPERTY, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitStoreProperty($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->object, $this->value];
    }
}

final class MethodCall_ extends Node
{
    /** Lowered without knowing the method's signature: a variadic still has to be packed once inference knows it. */
    public bool $argsUnbound = false;

    /**
     * The same call site with another receiver or argument list: every clone goes through here,
     * so none forgets how the source wrote the call ({@see $srcArgc}, {@see $argsUnbound}).
     * @param Node[] $args
     */
    public function rebuilt(Node $object, array $args, Type $type): MethodCall_
    {
        $c = new MethodCall_($object, $this->method, $args, $type);
        $c->srcArgc = $this->srcArgc;
        $c->argsUnbound = $this->argsUnbound;
        $c->packedFixed = $this->packedFixed;
        $c->direct = $this->direct;
        $c->line = $this->line;
        return $c;
    }

    /** @param Node[] $args */
    public function __construct(
        public Node $object,
        public readonly string $method,
        public array $args,
        Type $type,
    ) {
        parent::__construct(Node::KIND_METHOD_CALL, $type);
    }

    /** See {@see Call::$voidCast}. Declared LAST. */
    public bool $voidCast = false;

    /** See {@see Call::$srcArgc}. Declared LAST. */
    public int $srcArgc = -1;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own just before the call
     *  runs (its operands evaluated), name → its `drop` op — what an unwind
     *  through this call must drop ({@see NothrowSummary::callMayThrow}).
     *  Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];

    /**
     * The trailing args were packed against one variadic signature: how many written positionals precede the pack, -1 when
     * the args are as written. A target of another signature (`__call`, another class's method of the name) unpacks them.
     */
    public int $packedFixed = -1;

    /** Set by {@see Passes\ResolveOverloads}: the function this call runs, with
     *  the receiver as its `$this` and no dispatch — a reified receiver whose
     *  argument does not fit the binding's claim runs the ORIGIN's erased body
     *  ({@see FunctionDef::$claimOrigin}). '' = ordinary dispatch. */
    public string $direct = '';


    public function accept(EmitVisitor $v): string
    {
        return $v->visitMethodCall($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        $out = [$this->object];
        foreach ($this->args as $a) { $out[] = $a; }
        return $out;
    }
}

final class StaticCall_ extends Node
{
    /**
     * `$staticClass` carries the late-static-binding scope (the called
     * class) separately from `$class` (the dispatch target). They differ for
     * a forwarding `self::`/`parent::` call inside an LSB specialization,
     * where dispatch goes to the lexical/parent class but `static::` must
     * still resolve to the original called class. '' means non-LSB.
     *
     * @param Node[] $args
     */
    public function __construct(
        public readonly string $class,
        public readonly string $method,
        public array $args,
        Type $type,
        public readonly string $staticClass = '',
    ) {
        parent::__construct(Node::KIND_STATIC_CALL, $type);
    }

    /** See {@see Call::$voidCast}. Declared LAST. */
    public bool $voidCast = false;

    /** See {@see Call::$srcArgc}. Declared LAST. */
    public int $srcArgc = -1;

    /** One arm of the per-class expansion of `$cls::m()` (a RUNTIME class): reachability counts it at the dynamic level only. Declared LAST. */
    public bool $dynArm = false;

    /** A `static::m()` in a generic method body (not a late-static copy): `$class` is only the lexical class. Declared LAST. */
    public bool $lateStatic = false;

    /** Set by {@see Passes\OwnershipFlow}: the locals Own just before the call
     *  runs (its operands evaluated), name → its `drop` op — what an unwind
     *  through this call must drop ({@see NothrowSummary::callMayThrow}).
     *  Not copied by {@see NodeClone}: clones run before OwnershipFlow sets it.
     * @var array<string, MemoryOp_> */
    public array $ownLive = [];


    public function accept(EmitVisitor $v): string
    {
        return $v->visitStaticCall($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return $this->args;
    }
}

/**
 * The exception a matched `catch` binds: the +1 `throw` handed into
 * `@__mir_thrown`, taken out of the slot, which is cleared. `catch (E $e)`
 * lowers to `StoreLocal($e, CaughtValue_)` as the arm's first statement, so the
 * local owns the object from there like any other fresh value; a catch without
 * a variable discards it as a statement. `$types` are the catch's accepted
 * class names — InferTypes types the node as their join.
 */
final class CaughtValue_ extends Node
{
    /** @param string[] $types */
    public function __construct(public array $types, Type $type)
    {
        parent::__construct(Node::KIND_CAUGHT_VALUE, $type);
    }

    public function accept(EmitVisitor $v): string
    {
        return $v->visitCaughtValue($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [];
    }
}

/**
 * An explicit box of a typed value into a cell, materialized by
 * {@see Passes\MaterializeBoxes} where the emitter used to box implicitly on a
 * type mismatch. The type is the cell the sink reads. Boxing an int past the
 * signed-48 inline form allocates a counted BIGINT box
 * ({@see \Compile\MemoryAbi::CELL_TAG_BIGINT}): {@see $owned} says the consumer
 * holds that +1.
 */
final class Box_ extends Node
{
    public function __construct(
        public Node $value,
        Type $type,
    ) {
        parent::__construct(Node::KIND_BOX, $type);
    }

    /** Set by {@see Passes\OwnershipFlow} ({@see Ownership::boxMints}): the box is
     *  a fresh +1 its consumer releases. Field order is layout: append after the last. */
    public bool $owned = false;

    /** Set by {@see Passes\OwnershipFlow}: the rc flavor
     *  ({@see Ownership::storeRetainFlavor}) a sink that keeps the cell (return,
     *  property, static property, element, literal entry) co-owns a BORROWED
     *  payload with; '' when the payload is a fresh +1 the sink takes, a scalar,
     *  or a local a return moves. */
    public string $retain = '';

    public function accept(EmitVisitor $v): string
    {
        return $v->visitBox($this);
    }

    /** @return Node[] */
    public function children(): array
    {
        return [$this->value];
    }
}
