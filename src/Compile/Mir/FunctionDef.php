<?php

namespace Compile\Mir;

final class FunctionDef
{
    /** @param Param[] $params */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public Type $returnType,
        public Block $body,
        public bool $returnsByRef = false,
        public bool $isPrelude = false,
    ) {}

    /**
     * Aggregate (union) of every node's intrinsic effects — an
     * {@see Effects} bitmask, filled by {@see Passes\InferEffects}.
     * `Effects::NONE` until that pass runs.
     */
    public int $effects = 0;

    /**
     * FFI binding: when set (from `#[Symbol('cSym')]`), this function is
     * emitted as a thin wrapper forwarding to the C symbol — its PHP body
     * (a stock-PHP fallback) is not lowered. Set by {@see Passes\LowerFromAst}.
     */
    public ?string $ffiSymbol = null;
    /** @var string[] LLVM C types of the extern params, in order. */
    public array $ffiParamCTypes = [];
    /** LLVM C return type of the extern. */
    public string $ffiRetCType = 'i64';
    /**
     * FFI binding with `#[Ffi\Weak]`: emit `declare extern_weak` so a symbol
     * absent on the current target binds to null instead of a link error. The
     * wrapper must only be CALLED behind a runtime OS guard (e.g. epoll_* on
     * a macOS build). Set by {@see Passes\LowerFromAst}.
     */
    public bool $ffiWeak = false;

    /**
     * Signature-only import from the prebuilt stdlib: EmitLlvm emits a bare
     * `declare` (no body) so user code can call it; the definition lives in
     * the linked `stdlib.o`. Set by {@see Passes\LowerFromAst} when a bundled
     * stdlib function is referenced and not shadowed by a user definition or
     * a codegen builtin. The function's body is never lowered.
     */
    public bool $isExtern = false;

    /**
     * A generator — its body contains a `yield`. Set by
     * {@see Passes\LowerFromAst}. EmitLlvm emits it as TWO functions: a
     * creator (`@manticore_<name>` — allocates the frame, returns a
     * Generator) and a resume (`@manticore_<name>$resume(frame*)` — the
     * state machine). The declared body is the resume body.
     */
    public bool $isGenerator = false;

    /** A generator declared `function &gen()`: it yields by reference
     *  ({@see Passes\LowerFromAst::yieldRefs}). Its call returns a Generator, so {@see $returnsByRef} is false. */
    public bool $yieldsByRef = false;

    // ── FFI carriers — DELIBERATELY LAST, and every one non-nullable ──────────
    //
    // Two rules, both paid for. (1) A field added MID-CLASS shifts the byte
    // offset of every later property ({@see ClassDef::propertyOffset} walks
    // declaration order), which re-arms any latent wrong-offset read — the
    // reason `ClassDef::$isPreludeClass` is also last. (2) A NULLABLE carrier
    // read back on the emitter side lands in the cell/erasure path: a `?string`
    // here once read as garbage and the FFI wrapper emitted `call <ptr> @fclose`,
    // which is why variadic arity used to be keyed off the C symbol name.
    // So: append only, non-nullable, concrete default, and read them through a
    // `FunctionDef`-typed parameter into a non-nullable local.

    /**
     * `#[Ffi\Variadic($fixed)]`: the count of NAMED params of a C variadic
     * callee (the ones before the `...`), or -1 when the callee is not
     * variadic. Drives the LLVM variadic call type in
     * {@see Passes\EmitLlvmCalls::emitFfiWrapper}.
     */
    public int $ffiVariadicFixed = -1;

    /**
     * The C return is an UNSIGNED narrow integer (`uint`, `uchar`, `ushort`),
     * so the wrapper ZERO-extends it into the i64 carrier instead of sign-
     * extending. Set from `#[Ffi\CType]` by {@see Passes\LowerFromAst}.
     */
    public bool $ffiRetUnsigned = false;

    /**
     * `#[Ffi\Library('name')]`: the native library this binding needs at link
     * time. '' when absent, and 'c' is recorded but never turned into a flag
     * (libc/libSystem is always linked).
     */
    public string $ffiLibrary = '';

    /**
     * The body calls `func_num_args` / `func_get_arg` / `func_get_args`, so it
     * needs the real count of arguments the CALLER wrote — which the callee
     * cannot otherwise see, because the caller fills every omitted default
     * ({@see LowerFns::defaultFillArgs}). Set while lowering the body
     * ({@see LowerExprs}), the same way `$isGenerator` is set from `sawYield`.
     *
     * Two things key off it: lowering prepends the prologue that takes the
     * count off the side channel, and every call site targeting such a callee
     * pushes its as-written argument count onto that channel.
     */
    public bool $usesFuncArgs = false;
    /** A method with late-static-binding copies, or one of them: which closure it returns is the called class's matter. */
    public bool $lsbFamily = false;

    /**
     * `#[Overload('name')]` — this function is a typed overload of `name`: a
     * call to `name` whose arguments fit these params is retargeted here
     * ({@see \Compile\Mir\Passes\ResolveOverloads}). Carried across the `.sig`.
     */
    public string $overloadOf = '';

    /**
     * A free function declared `: array` / `: ?array` with no element type: its
     * return erases to KIND_UNKNOWN, and the word it hands back is an array
     * (raw, or a tagged cell). Such a function returns +1 on every path, so a
     * caller's local owns what it stores ({@see Ownership::erasedArrayReturn}).
     */
    public bool $returnArrayHinted = false;

    /**
     * Generated from THIS module's class table (`__mir_obj_to_str` and its arms):
     * another module's body under the same name dispatches over different
     * classes, so it is emitted `internal`, never `linkonce_odr` — the stdlib's
     * copy, knowing no user class, won the link and every `(string)` of a user
     * object threw "Object of class  could not be converted".
     */
    public bool $moduleLocal = false;

    /**
     * A first-class callable `$recv->m(...)` whose receiver class lowering
     * could not see: the method name, and the closure is a one-param
     * placeholder until {@see Passes\ResolveMethodFcc} rebuilds it from the
     * method's parameters. '' for every other function.
     */
    public string $fccMethod = '';

    /**
     * A first-class-callable shim `$o->m(...)` / `C::m(...)`: the method it forwards
     * to. Lets the shim carry the caller's as-written argument count through to a
     * target that reads func_num_args() (see EmitLlvm's signature scan). '' otherwise.
     */
    public string $fccTarget = '';

    /** Static class of the shim's receiver / `C::` ('' when unknown): narrows {@see $fccTarget} to that class and its subclasses. */
    public string $fccTargetClass = '';

    /**
     * php's FAKE closure: the identity of what a first-class callable /
     * `Closure::fromCallable` shim forwards to (`f:strlen`, `m:method`,
     * `s:class::method`). Two shims with the same identity and the same
     * captured receiver are `==` ({@see Passes\EmitLlvmCalls::closureMetaPrefix}).
     * '' for a real closure.
     */
    public string $fccIdentity = '';

    /**
     * Set by {@see Passes\OwnershipFlow}: the leaf statements a raise inside
     * may leave the frame from while locals the statement never names are
     * Own — a throw the emitter synthesises (a division by zero, a TypeError)
     * belongs to no call node. Statement `i` drops
     * `$ownStmtDrops[$ownStmtStart[i] .. $ownStmtEnd[i])`.
     * @var Node[]
     */
    public array $ownStmtNodes = [];
    /** @var int[] */
    public array $ownStmtStart = [];
    /** @var int[] */
    public array $ownStmtEnd = [];
    /** @var MemoryOp_[] */
    public array $ownStmtDrops = [];
    /**
     * Set by {@see Passes\OwnershipFlow} on a generator: the params its frame
     * OWNS from creation (the creator takes their +1), name → the `drop` op —
     * what destroying a generator nobody started drops.
     * @var array<string, MemoryOp_>
     */
    public array $ownGenParams = [];

    /**
     * A reified method ({@see Passes\LowerReify}): its erased thunk, and
     * the params whose concrete type came only from the template binding (a
     * docblock claim over a `mixed`/untyped native hint), index → that type. A
     * call whose argument does not provably fit one of them runs the thunk
     * instead, which throws on a misfit ({@see Passes\ResolveOverloads}). '' / [] for everything else.
     */
    public string $claimOrigin = '';
    /** @var array<int, Type> */
    public array $claimParams = [];
    /** The source file the function was written in ('' = unknown: the module's). */
    public string $file = '';
    /**
     * `@template T` + `@param class-string<T> $p` + `@return T` (or `?T`): the SOURCE index of `$p`, -1 for
     * none. A call passing a class literal there yields that class, guarded ({@see Passes\TemplateReturns}).
     */
    public int $tplClassArg = -1;
    /** `@return ?T`: null passes the guard. */
    public bool $tplNullable = false;

    /** The declared return hint admits null ({@see Param::$nullHinted}). Appended, never reordered. */
    public bool $returnNullHinted = false;
    /** The declared return hint as written ('' = none). Appended, never reordered. */
    public string $returnHint = '';
    /**
     * Set by {@see Passes\OwnershipFlow}: the by-value array params the plan OWNS from entry (the prologue's private copy,
     * {@see VecCopyOnAssign::paramCopiedOnEntry}), name → true. Appended, never reordered.
     * @var array<string, bool>
     */
    public array $ownEntryCopied = [];
}
