<?php

namespace Compile\Mir;

/**
 * Whole-program MIR unit. Holds every function (top-level `main`,
 * user-declared functions, future class methods) and a record of
 * which passes have already run.
 *
 * Pass tracking lets later passes assert preconditions and lets
 * `dump-mir --after=<pass>` show IR state at any pipeline point.
 */
final class Module
{
    /** @var FunctionDef[] */
    public array $functions = [];

    /** @var array<string, ClassDef> class name → layout descriptor */
    public array $classes = [];

    /** @var array<string, EnumDef> enum name → case table */
    public array $enums = [];

    /** `#[TypeDef]` value types — class name → its descriptor. Deliberately NOT
     *  in {@see $classes}: a TypeDef has no runtime form (no class id, no header,
     *  no drop fn), so nothing that walks the class list may see it. It lives
     *  here only so InferTypes can resolve a method's return type and EmitLlvm
     *  can route `$c->value` / `$byte->method()` on an erased receiver.
     *  @var array<string, ClassDef> */
    public array $typeDefs = [];

    /** @var array<string, true> declared interface names (no ClassDef — used by
     *  the compile-time `interface_exists` fold). */
    public array $interfaceNames = [];

    /** @var array<string, string[]> class → the traits it uses directly (reflection: getTraits) */
    public array $classTraitNames = [];
    /** @var array<string, array<string, MethodMeta>> interface → its own declared
     *  methods, for reflection (an interface has no ClassDef). */
    public array $interfaceMethods = [];

    /** @var array<string, true> the interfaces php itself declares (prelude /
     *  runtime library) — ReflectionClass::isInternal(). */
    public array $internalInterfaceNames = [];

    /** @var array<string, string[]> interface → every interface it extends,
     *  transitively: `foreach` over an `Aware extends \Iterator` slot must know
     *  it is Traversable (it walked the object as an array) */
    public array $interfaceAncestors = [];

    /** @var array<string, bool> `Class::method` (method lower-cased) → a BODILESS
     *  declaration (interface / abstract) that declares a bare `array` return by
     *  value: every implementation returns +1 ({@see Ownership::erasedArrayReturn}) */
    public array $bareArrayMethods = [];

    /** @var array<string, bool> lower-cased method names some class, interface or
     *  trait declares returning BY REFERENCE: a call by that name is never
     *  owned as an erased-array result */
    public array $byRefMethodNames = [];

    /** @var array<string, bool> `Class::method` (lower-cased) → a BODILESS
     *  (interface / abstract) declaration returning by reference */
    public array $byRefBodiless = [];

    /** @var array<string, true> declared trait names (compile-time
     *  `trait_exists` fold). */
    public array $traitNames = [];

    /** Resolved source path → the global slot holding that file's top-level
     *  `return` value, i.e. what `require`/`include` of it evaluates to.
     *  Only files that actually return are listed; everything else answers
     *  php's `int(1)`.
     *  @var array<string, string> */
    public array $includeSlots = [];
    /** @var array<string, string> resolved path → function running that file on its first `require` */
    public array $includeUnits = [];

    /** Every function name `function_exists()` should answer true for, for a
     *  program that asks with a NON-literal argument. Filtered through the same
     *  predicate the literal fold uses, so the two forms cannot disagree.
     *  Empty unless the program actually asks dynamically.
     *  @var string[] */
    public array $knownFnNames = [];

    /** @var array<string, bool> closure fn name → a callable LITERAL (`'strlen'`,
     *  `[$o, 'm']`) wrapped for a `callable` param: php holds a string/array
     *  there, so `instanceof Closure` must answer false for it */
    public array $callableShims = [];

    /** @var array<string, bool> closure fn name → declared outside any class (scope: global unless rebound) */
    public array $unscopedClosures = [];

    /** Some call rebinds a closure (`bindTo` / `call` / `Closure::bind`). */
    public bool $closureRebinds = false;

    /** @var array<string, int> closure fn name → number of captured values */
    public array $closureCaptures = [];

    /** Some `$callable(name: …)` call carries named arguments to bind. */
    public bool $namedInvokes = false;
    /** A call spread an array that carries string keys (`f(...$p, name: v)`): spread expansion binds them by name. */
    public bool $namedSpread = false;

    /** @var array<string, bool> closure fn name → capture slot 0 is `$this`
     *  (struct slot 1) — where Closure::bind/->bindTo/->call inject the object. */
    public array $closureHasThis = [];

    /**
     * Module-level i64 global cells (static props, static locals,
     * `global` vars). Parallel arrays (name + literal default node) —
     * not a map of objects, which the self-host backend mishandles.
     * @var string[]
     */
    public array $globalNames = [];
    /** @var Node[] */
    public array $globalDefaults = [];
    /**
     * Whether each cell belongs to the PRELUDE, parallel to $globalNames.
     *
     * The prelude is compiled into EVERY module, so a prelude class's static
     * prop is DEFINED by both stdlib.o and the user's .o — at default (external)
     * linkage that is `ld: duplicate symbols`, and every user program linking
     * the stdlib fails. `linkonce_odr` coalesces the two definitions to one
     * address, which is also the only way the counter stays SINGLE: two copies
     * would hand out the same ids from independent sequences.
     *
     * Mirrors {@see FunctionDef::$isPrelude}, which already does this for the
     * bodies. Precedent for the linkage on a mutable global: `@__manticore_argc`
     * / `@__manticore_argv` ({@see EmitLlvmModule::emitPreamble}).
     * @var bool[]
     */
    public array $globalIsPrelude = [];

    /**
     * Whether each cell is DEFINED ELSEWHERE — a static property of a class
     * imported from a library `.sig` — parallel to $globalNames.
     *
     * Deliberately NOT the prelude's `linkonce_odr` treatment. PHP gives a
     * class ONE static slot, and two coalescable definitions carrying different
     * initialisers leave which one survives to the linker; on a slot the
     * library's own constructor writes, that is a counter that silently forgets
     * increments. The library `.o` owns the definition, so this module emits a
     * declaration and links to it.
     * @var bool[]
     */
    public array $globalIsExtern = [];

    /**
     * Names declared `global $x` anywhere — top-level (`__main`) reads
     * of these route to the shared `@g_<name>` cell too.
     * @var string[]
     */
    public array $globalVarNames = [];

    /**
     * The subset of {@see $globalVarNames} actually reached through `$GLOBALS['x']`
     * SYNTAX. Those cells hold their value BOXED, so the view and the top-level
     * variable read the same word ({@see \Compile\Mir\Passes\EmitLlvmLocals::
     * boxForViewSlot}); a plain `global $x` needs no such second reader, and
     * boxing it was what made its slot un-addressable for a by-ref argument.
     * @var string[]
     */
    public array $globalsViewNames = [];

    /** The program asks for a stack trace (an exception trace query or a
     *  backtrace call): emit the runtime call-stack and instrument every user
     *  call with push/pop. Off by default so a program that never asks pays zero
     *  per-call cost. Gated in Main on the source text (kept free of the literal
     *  needles here so a self-build does not trip its own gate). */
    public bool $needsBacktrace = false;

    /** Some slot in this module is a REFERENCE CELL — a `&` whose result had to
     *  become a storable VALUE ({@see docs/design/reference-cells.md}), not just
     *  an address. A module-level fact so the inline cell-tag paths can consult
     *  it BEFORE emit starts; a demand flag set during emit ({@see
     *  RuntimeFeatures::$needsCellKey}) is answered too late for that. */
    public bool $hasRefCells = false;
    /** Some element argument is {@see ArrayAccess_::$refStored}: its body need not hold a ref cell of its own. */
    public bool $hasRefStoredElems = false;

    /** Property names some call hands BY REF to a parameter its callee keeps a
     *  reference to ({@see Passes\VivifyRefArgs}): promoted like a `[&$o->p]`
     *  target, so the reference shares the property's box rather than a copy.
     *  @var array<string, bool> */
    public array $refStoredPropNames = [];

    /** `Class::prop` keys of the {@see $refStoredPropNames} arguments whose receiver
     *  class is known: such a slot is a CELL for its whole lifetime, typed or not
     *  ({@see Passes\InferTypes::scanRefCellProps}), so it can hold the REF cell.
     *  @var array<string, bool> */
    public array $refStoredProps = [];

    /** Properties whose declared type is no cell and that the `&` scan made one, `"DeclaringClass::prop"` → that type
     *  ({@see Passes\InferTypes::scanRefCellProps}). @var array<string, Type> */
    public array $refRetypedProps = [];

    /** The error/shutdown prelude is compiled in, so main() registers the
     *  atexit trampoline that drains register_shutdown_function's queue and the
     *  uncaught path offers the Throwable to a set_exception_handler() first.
     *  Off for every program that never touches them — no hook, no cost. */
    public bool $needsErrorHandlers = false;

    /** prelude/ob.php is compiled in, so main() registers the atexit trampoline
     *  that flushes any buffer still open at exit (php's own behaviour). */
    public bool $needsOb = false;

    /** This module generated `__mir_obj_to_str` — a dispatcher with one
     *  `instanceof` arm per class declaring `__toString`, written from the
     *  finished class table.
     *
     *  Needed because `@__manticore_tagged_to_str` is ONE external body living
     *  in the central core (stdlib.o), so it cannot know a user module's
     *  classes and has no object arm at all: `(string)$cell` on an object cell
     *  used to render the tagged word itself. The tag-8 branch is therefore
     *  emitted at the CALL SITE, where the module knows whether the dispatcher
     *  exists — never inside the shared body, which would specialize a symbol
     *  the whole program links once. */
    public bool $hasObjToStr = false;

    /** Source file path, for exception file() / trace frames. */
    public string $sourceFile = '';

    /** Classes needing reflection metadata, or ALL when
     *  {@see $reflectAll}. Filled by {@see Passes\ReflectAnalysis}; read by the
     *  emitter to decide which classes get an rmeta block, tables and a registry
     *  ctor. A class outside the set keeps `ptr null` in its descriptor.
     *  @var array<string, bool> */
    public array $reflectNames = [];

    /** Something reflected on a name the analysis could not resolve, so every
     *  class needs metadata. Also the state before the pass runs, which keeps
     *  any path that skips it correct-but-fat rather than silently wrong. */
    public bool $reflectAll = true;

    /** Dynamic method calls need compiler-owned class metadata and uniform
     *  method trampolines, even when the program never mentions Reflection. */
    public bool $needsDynamicMethodMeta = false;

    /** @var array<string, bool> method names `[$obj, 'name']` literals spell */
    public array $callableArrayMethods = [];

    /** Some `[$x, $name]` with a runtime name is called: an erased invoke of an array needs its instance arm whatever the literals spell. */
    public bool $callableArrayAnyName = false;

    /** @var array<string, bool> `'Class::method'` string literals the module spells */
    public array $callableStaticStrings = [];

    /** @var array<int, string> `spl_object_id` of an argument whose values meet a docblock element claim only at run time
     *  (a cell, a cell-element array) → the php head of its TypeError (`C::m(): Argument #1 ($xs) `), set by TypeCheck */
    public array $claimArgHeads = [];

    /** Method FunctionDef name ("Class__method") → backtrace frame display
     *  ("Class->method" / "Class::method"). Built at lowering (stable string
     *  ops); EmitLlvm stamps the correct name at a method's entry, because the
     *  call-site receiver-class read drifts under the self-host.
     *  @var array<string, string> — the @var pins the string value type; a
     *  bare `array` erases it (values read back as raw pointer ints). */
    public array $methodDisplay = [];

    /** @var array<string, \Compile\Mir\MethodMeta> free functions a
     *  `new ReflectionFunction('f')` names literally → their declared shape (Ф5).
     *  Each gets an `@__mc_fnmeta_<f>` metadata row + an invoke trampoline + a
     *  registry entry. A MethodMeta (not a class member) reuses the method row /
     *  param-table emission machinery unchanged. Declared LAST — a new field
     *  mid-struct shifts later offsets, a self-host layout hazard. */
    public array $reflFnMeta = [];

    /** Free function name → the `#[\Deprecated]` diagnostic body php prints
     *  ("Function f() is deprecated since 1.5, use g() instead"). Emitted at
     *  every CALL site, where the file and line are compile-time constants.
     *  @var array<string, string> */
    public array $deprecatedFns = [];
    /** "DeclaringClass::method" → the same, for methods and static methods.
     *  Keyed by the DECLARING class so an inherited call resolves.
     *  @var array<string, string> */
    public array $deprecatedMethods = [];
    /** Free function name → the `#[\NoDiscard]` warning body.
     *  @var array<string, string> */
    public array $noDiscardFns = [];
    /** "DeclaringClass::method" → the `#[\NoDiscard]` warning body.
     *  @var array<string, string> */
    public array $noDiscardMethods = [];

    /** "<declClass>|<kind>|<member>|<k>" → the \Error message
     *  ReflectionAttribute::newInstance() must throw for that attribute use.
     *  php validates a USERLAND attribute's target / repeatability only when the
     *  instance is asked for, so the verdict is computed at lowering (where the
     *  attribute class's own `#[Attribute(flags)]` is still readable) and baked
     *  into the metadata row.
     *  @var array<string, string> */
    public array $attrSiteErrors = [];

    /**
     * The return type each function was DECLARED with, by name — before any
     * pass adopted a narrower one into {@see FunctionDef::$returnType} (which
     * is rewritten in place). A monomorphic clone needs it: the generic's
     * adopted return describes the GENERIC body, and inheriting it makes the
     * specialization's signature disagree with its own returns — `array_sum`'s
     * `int|float` narrowed to `int` for the erased body, and the vec[float]
     * clone then summed doubles behind an `-> int` signature.
     * @var array<string, Type>
     */
    public array $declaredReturnTypes = [];

    /**
     * A fact InferTypes LEARNS about a function's locals: a local array holds
     * cells because a by-ref callee appends a foreign element to it
     * ({@see Passes\InferScans::scanByRefElemWiden}). It is read off the
     * CALLEE's stores, never off the local's own types, so a later run cannot
     * un-learn it. Kept on the module so the NEXT run starts from it: re-learned
     * from scratch, every one of the dozen runs typed the local wrong first and
     * then re-inferred the function and all its callers to correct it.
     *
     * NOT its sibling `forcedCellElemLocals` ({@see
     * Passes\InferScans::scanLocalElemFromStores}): that one is derived from the
     * local's stored values, which an early run sees less precisely — kept, it
     * pinned a cell element a later run would not have. fn => local => true.
     * @var array<string, array<string, bool>>
     */
    public array $inferByRefCellElemLocals = [];

    /**
     * `fn . "\0" . local` => the type of the concrete-element by-ref param a `[]`-built local is handed to
     * ({@see Passes\InferScans::scanByRefElemWiden}): the local's `[]` takes it, as a `@var` would say.
     * @var array<string, Type>
     */
    public array $inferByRefAdoptLocals = [];

    /**
     * Function => body digest at which re-inference last left it unmoved, for the
     * element-as-key re-inference, across {@see Passes\InferTypes} runs.
     * @var array<string, int>
     */
    public array $inferAssocKeySettled = [];
    /** By-ref array params whose element channel became a cell because the body
     *  hands an element to a by-ref sink of another kind ({@see
     *  Passes\InferScans::scanRefCellArgWiden}); their callers' arrays follow.
     *  "fn#idx" => true. @var array<string, bool> */
    public array $inferByRefElemRetyped = [];
    /** @var array<string, array<string, bool>> by-ref CAPTURE locals that ride a cell, kept for the same reason ({@see Passes\InferScans::scanByRefCaptureWiden}) */
    public array $inferByRefCaptureCellLocals = [];
    /** @var array<string, Type> the unified type of each `global $x`, kept for the same reason ({@see Passes\InferScans::scanGlobalTypes}) */
    public array $inferGlobalVarTypes = [];
    /** @var array<string, array<string, bool>> the ELEMENT half of a by-ref capture disagreement: locals whose buffer rides cell elements on both frames ({@see Passes\InferScans::scanByRefCaptureWiden}) */
    public array $inferByRefCaptureElemLocals = [];

    /**
     * Codegen builtins that ship a stdlib twin, by name: required and total
     * parameter counts and the return type. Not functions of this module —
     * a direct call stays inline — but a call by RUNTIME NAME
     * ({@see Passes\EmitLlvmCalls::emitDynFnCall}) needs to know they exist.
     * @var array<string, int>
     */
    public array $builtinTwinReq = [];
    /** @var array<string, int> */
    public array $builtinTwinTot = [];
    /** @var array<string, string> the declared return HINT */
    public array $builtinTwinRet = [];
    /** @var array<string, bool> twins with a by-reference parameter */
    public array $builtinTwinRef = [];
    /** @var array<string, string[]> twin name => the declared parameter type hints, lowercased */
    public array $builtinTwinParams = [];
    /** @var array<string, array<int, string[]>> twin name => param index => [name, hint] of each parameter refusing null (#751) */
    public array $builtinTwinNullReject = [];

    /** Register a global cell once (idempotent by name). $isPrelude →
     *  linkonce_odr; $isExtern → a declaration, defined in a dependency's `.o`. */
    public function addGlobalCell(string $name, Node $default,
                                  bool $isPrelude = false, bool $isExtern = false): void
    {
        foreach ($this->globalNames as $existing) {
            if ($existing === $name) { return; }
        }
        $this->globalNames[] = $name;
        $this->globalDefaults[] = $default;
        $this->globalIsPrelude[] = $isPrelude;
        $this->globalIsExtern[] = $isExtern;
    }

    /** Record a `global $name` declaration (idempotent). */
    public function addGlobalVarName(string $name): void
    {
        foreach ($this->globalVarNames as $existing) {
            if ($existing === $name) { return; }
        }
        $this->globalVarNames[] = $name;
    }

    /** Record a `$GLOBALS['name']` access (idempotent) — see {@see $globalsViewNames}. */
    public function addGlobalsViewName(string $name): void
    {
        foreach ($this->globalsViewNames as $existing) {
            if ($existing === $name) { return; }
        }
        $this->globalsViewNames[] = $name;
    }

    /** @var array<string, true> Names of passes that have run. */
    public array $passesApplied = [];

    /** The file whose declaration is being lowered: a function added meanwhile was written there.
     *  ponytail: top-level code from several files is one `__main`, which takes the last one's (the entry). */
    public string $loweringFile = '';

    public function addFunction(FunctionDef $fn): void
    {
        if ($fn->file === '') { $fn->file = $this->loweringFile; }
        $this->functions[] = $fn;
    }

    public function addClass(ClassDef $class): void
    {
        $this->claimClassId($class->classId, $class->name);
        $this->classes[$class->name] = $class;
    }

    public function addEnum(EnumDef $enum): void
    {
        $this->claimClassId($enum->classId, $enum->name);
        $this->enums[$enum->name] = $enum;
    }

    /** class_id → the FQN that owns it, for the collision check below.
     *  @var array<int, string> */
    private array $classIdOwner = [];

    /**
     * FQN → the AST declaration of a type this module may EXPORT, populated
     * only when building a library ({@see \Manticore\Sig::emitModule} reads it).
     *
     * Lowering keeps a {@see ClassDef} for the layout and an {@see EnumDef} for
     * the cases, but an INTERFACE gets neither — it lives on as a name in
     * {@see $interfaceNames} and nothing else — and no MIR structure anywhere
     * records a type's CONSTANTS, which are inlined at each use site. The
     * declaration is the only thing that still knows both.
     *
     * Prelude types are never recorded: they are compiled into every module
     * already, so exporting one would hand a dependent a second definition of
     * a class it also holds.
     *
     * @var array<string, \Parser\Ast\ClassDecl>
     */
    public array $typeDecls = [];

    /**
     * `"<FQN>::<CONST>"` → the const-folded MIR value of a class constant, and
     * plain `"<NAME>"` → that of a global one, for library export.
     *
     * FLAT and separate rather than one nested map per class: an assoc of
     * assocs erases to KIND_UNKNOWN under the self-host, so every read would
     * come back raw. Populated at lowering, where `self::OTHER` still resolves.
     *
     * @var array<string, Node>
     */
    public array $classConstValues = [];

    /** @var array<string, Node> */
    public array $globalConstValues = [];

    /**
     * A class id is a content hash of the fully-qualified name
     * ({@see Passes\LowerFromAst::stableClassId}) — which is what makes it the
     * same in every compiled object, and therefore what makes a `.o` boundary
     * safe. Two DIFFERENT names hashing alike is the one way that guarantee
     * fails, and every consequence of it is silent: the wrong `drop` body, an
     * `instanceof` that answers yes, a virtual-dispatch arm entered with the
     * wrong layout.
     *
     * Classes and enums share one id space — `instanceof` matches across both —
     * so one map covers them.
     */
    private function claimClassId(int $id, string $name): void
    {
        $owner = $this->classIdOwner[$id] ?? '';
        if ($owner !== '' && $owner !== $name) {
            throw new \RuntimeException(
                'manticore: class-id collision — ' . $owner . ' and ' . $name
                . ' both hash to ' . (string)$id
                . "\n  rename one of them (the id is a hash of the fully-qualified name).");
        }
        $this->classIdOwner[$id] = $name;
    }

    /**
     * True when this module is a LIBRARY target — its classes go into a `.sig`
     * and an importing module may do anything with them.
     *
     * The one question a whole-module analysis has to ask before it may act on
     * "nobody else can see this": whether it can be answered at all. A library's
     * answer is always "unknown", so any such analysis must decline here.
     */
    public bool $isLibraryModule = false;

    /** This module calls `class_alias()`, so a literal `class_exists('X')`
     *  whose X is not a declared class can no longer fold to FALSE — X may be
     *  an alias registered at run time. Declared LAST: a field added
     *  mid-struct shifts every later offset. */
    public bool $hasClassAlias = false;

    /** {@see Passes\OwnershipFlow}'s refusals — a flavor mismatch at a join, a
     *  body the flow cannot walk. {@see Passes\Verify} fails the build on any.
     *  Declared LAST, as above.
     *  @var string[] */
    public array $ownFlowErrors = [];

    /** @var array<string, \Compile\Mir\MethodMeta> closure fn (`__closure_N`) → its declared
     *  shape, for `new ReflectionFunction($closure)`. Kept only when the program
     *  reflects a computed name (the closure may be what it names). Declared LAST. */
    public array $reflClosureMeta = [];

    /** @var array<string, string[]> closure fn name → captured variable names, in env order (`this` included) */
    public array $closureCapNames = [];

    /** @var array<string, string> user closure fn (hashed id) → `__closure_<n>`, n its order in the program */
    public array $closureDisplay = [];

    /** Whether the program reflects a computed name, so a closure built after lowering
     *  ({@see Passes\ResolveMethodFcc}) must record its shape too. Declared LAST. */
    public bool $reflClosureWanted = false;
    /** @var array<string, bool> names the emitter answers inline that read their arguments by count:
     *  their stdlib declarations list fewer parameters than php on purpose (LowerFns::emitterInlineNames) */
    public array $countReadInlineNames = [];
    /** `Class::prop` keys of array properties an element of which is handed to a by-ref parameter
     *  ({@see Passes\VivifyRefArgs}): their elements become cells ({@see Passes\InferTypes::scanCellElemProps}), so the
     *  element can be a reference box the callee writes through: an address into a buffer the callee can reach (and
     *  grow) through the object would dangle. Declared LAST.
     *  @var array<string, bool> */
    public array $refElemProps = [];
    /** `Class::prop` keys of the array properties a by-ref foreach over a computed name (`foreach ($o->$n as &$v)`) may
     *  bind ({@see Passes\VivifyRefArgs}), also in {@see $refElemProps}: natively their slots hold a cell. Declared LAST.
     *  @var array<string, bool> */
    public array $dynRefProps = [];
    /** Compile-time warnings for a docblock claim the inferred truth contradicted ({@see docMismatch}). Declared LAST.
     *  @var string[] */
    public array $docWarnings = [];

    /**
     * A docblock is trusted when it REFINES what is known (an element or key type over a bare `array`); when the real
     * producer contradicts it, the producer wins and the claim is dropped. This is the one place that says so: a
     * warning naming the claim and the truth, never an error (php does not check a docblock).
     */
    public function docMismatch(FunctionDef $fn, int $line, string $what, Type $claimed, Type $actual): void
    {
        $file = $fn->file !== '' ? $fn->file : $this->sourceFile;
        $name = \str_replace('->', '::', $this->methodDisplay[$fn->name] ?? $fn->name);
        $this->docWarnings[] = $file . ':' . (string)$line . ': warning: ' . $name . '(): docblock does not match — '
            . $what . ' claims ' . $claimed->toString() . ', actual ' . $actual->toString() . '; the claim is dropped';
    }


    public function markPassApplied(string $name): void
    {
        $this->passesApplied[$name] = true;
    }

    public function hasPassApplied(string $name): bool
    {
        return isset($this->passesApplied[$name]);
    }
}
