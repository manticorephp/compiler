<?php

namespace Compile\Mir;

/**
 * MIR node base. Flat shape, `kind` discriminant + per-subclass
 * payload. Mirrors {@see \Parser\Ast\Expr} so self-host pre-scan
 * walks both with the same idioms.
 *
 * Every node carries a {@see Type}. Lowering passes refine it from
 * `Type::unknown()` to a concrete shape; later passes assert their
 * required input types via the {@see Type} read.
 */
abstract class Node
{
    public const KIND_INT_CONST    = 'int_const';
    public const KIND_FLOAT_CONST  = 'float_const';
    public const KIND_STRING_CONST = 'string_const';
    public const KIND_BOOL_CONST   = 'bool_const';
    public const KIND_NULL_CONST   = 'null_const';

    public const KIND_LOAD_LOCAL  = 'load_local';
    public const KIND_STORE_LOCAL = 'store_local';

    public const KIND_ADD = 'add';
    public const KIND_SUB = 'sub';
    public const KIND_MUL = 'mul';
    public const KIND_DIV = 'div';
    public const KIND_MOD = 'mod';

    public const KIND_NEG = 'neg';
    public const KIND_NOT = 'not';

    public const KIND_BITOP  = 'bitop';   // shl | shr | and | or | xor
    public const KIND_BITNOT = 'bitnot';  // `~`

    public const KIND_CONCAT = 'concat';

    public const KIND_CMP = 'cmp';
    public const KIND_SPACESHIP = 'spaceship';
    public const KIND_INCDEC  = 'incdec';
    public const KIND_TERNARY = 'ternary';
    public const KIND_CAST    = 'cast';
    public const KIND_INSTANCEOF = 'instanceof';
    public const KIND_NULLCOALESCE = 'nullcoalesce';
    public const KIND_CLOSURE = 'closure';
    public const KIND_INVOKE  = 'invoke';
    public const KIND_STATIC_PROP = 'static_prop';
    public const KIND_STORE_STATIC_PROP = 'store_static_prop';
    public const KIND_STATIC_LOCAL_DECL = 'static_local_decl';
    public const KIND_ISSET = 'isset';
    public const KIND_UNSET = 'unset';
    public const KIND_CLASS_NAME = 'class_name';
    public const KIND_REF_ALIAS = 'ref_alias';
    public const KIND_REF_BIND = 'ref_bind';
    public const KIND_REF_ADDR = 'ref_addr';
    public const KIND_REF_CELL = 'ref_cell';
    public const KIND_GOTO = 'goto';
    public const KIND_LABEL = 'label';
    public const KIND_THROW = 'throw';
    public const KIND_TRY_CATCH = 'try_catch';
    public const KIND_YIELD = 'yield';

    public const KIND_ECHO   = 'echo';
    public const KIND_RETURN = 'return';
    public const KIND_CALL   = 'call';

    public const KIND_IF       = 'if';
    public const KIND_WHILE    = 'while';
    public const KIND_FOR      = 'for';
    public const KIND_DOWHILE  = 'dowhile';
    public const KIND_SWITCH   = 'switch';
    public const KIND_MATCH    = 'match';
    public const KIND_FOREACH  = 'foreach';
    public const KIND_BREAK    = 'break';
    public const KIND_CONTINUE = 'continue';

    public const KIND_SPREAD          = 'spread';
    public const KIND_ARRAY_LIT       = 'array_lit';
    public const KIND_ARRAY_ACCESS    = 'array_access';
    public const KIND_STORE_ELEMENT   = 'store_element';
    public const KIND_NEW_OBJ         = 'new_obj';
    /** `new $cls(args)` — the class is named by a runtime string. */
    public const KIND_NEW_DYN_OBJ     = 'new_dyn_obj';
    public const KIND_CLONE           = 'clone';
    public const KIND_PROPERTY_ACCESS = 'property_access';
    public const KIND_STORE_PROPERTY  = 'store_property';
    public const KIND_DYN_PROP        = 'dyn_prop';
    public const KIND_STORE_DYN_PROP  = 'store_dyn_prop';
    public const KIND_METHOD_CALL     = 'method_call';
    public const KIND_STATIC_CALL     = 'static_call';

    public const KIND_BLOCK = 'block';

    public const KIND_MEMORY_OP = 'memory_op';

    public const KIND_CAUGHT_VALUE = 'caught_value';

    public const KIND_BOX = 'box';


    /**
     * Double dispatch to the emitter: the node picks the visit method, so the
     * emitter never re-derives the node type from `kind`.
     */
    abstract public function accept(EmitVisitor $v): string;

    /**
     * Value/control sub-nodes of this node — the same contract {@see Walk}
     * documents, answered by the node itself instead of by a chain of `kind`
     * string comparisons. Profiling charged ~25% of the compiler's own CPU to
     * `__mir_str_eq`, 90% of the attributable part to that chain.
     *
     * ABSTRACT on purpose. A defaulted `return []` would let a new subclass
     * silently drop its whole subtree out of every generic traversal, which is
     * the costliest bug shape in this compiler; a missing override has to be a
     * compile error instead.
     *
     * @return Node[]
     */
    abstract public function children(): array;

    public function __construct(
        public readonly string $kind,
        public Type $type,
    ) {}

    /**
     * Intrinsic memory effects of this op — an {@see Effects} BITMASK,
     * filled by {@see Passes\InferEffects}. `Effects::NONE` until that
     * pass runs, which reads the same as "no effects" at every consumer.
     * An int, not an object: one Effects object per node was 2.0 M
     * allocations, none freed, on a symfony-sized build.
     */
    public int $effects = 0;

    /**
     * Allocation verdict for nodes that allocate (Effects::ALLOC).
     * One of {@see AllocationKind}'s constants, filled by
     * {@see Passes\InferAllocKind}. Null on non-allocating nodes and
     * until that pass runs.
     */
    public ?string $allocKind = null;

    /**
     * 1-based source line this node lowered from (0 = unknown). Stamped
     * centrally in {@see Passes\LowerFromAst::lowerStmt} / `lowerExpr` from
     * the AST node's {@see \Parser\Ast\Span}, so compile-time diagnostics
     * (the {@see Passes\TypeCheck} analyzer) can point at a real location.
     */
    public int $line = 0;

    /**
     * The compile-time truth of a literal flag argument (`print_r($v, true)`),
     * or null when the argument is missing or only known at runtime.
     *
     * ONE owner on purpose: the emitter's mode choice
     * ({@see Passes\EmitLlvmBuiltins::biPrintR}) and the return type
     * ({@see Passes\InferCalls::builtinReturnType}) must answer the same
     * question the same way — a disagreement types the call `string` while the
     * emitter prints, which is the silent-default dispatch shape.
     */
    public static function literalBool(?Node $n): ?bool
    {
        if ($n instanceof BoolConst) { return $n->value; }
        if ($n instanceof IntConst) { return $n->value !== 0; }
        return null;
    }

    /**
     * The compile-time VALUE of a literal int argument, or null when it is
     * missing or only known at runtime. Sibling of {@see literalBool}, and a
     * separate question: a builtin gate that must tell `json_encode($v)` from
     * `json_encode($v, JSON_PRETTY_PRINT)` needs the bits, not the truthiness,
     * and collapsing them would make every non-zero flag look alike.
     */
    public static function literalInt(?Node $n): ?int
    {
        if ($n instanceof IntConst) { return $n->value; }
        if ($n instanceof BoolConst) { return $n->value ? 1 : 0; }
        return null;
    }
}
