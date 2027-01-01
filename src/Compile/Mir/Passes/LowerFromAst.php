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
use Compile\Mir\NewDynObj;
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
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Parser\Ast\Program;

/**
 * AST → MIR lowering. Phase A scope: literals, locals, arithmetic,
 * `echo`, `return`, plain function definitions, and direct calls.
 * Anything outside this surface raises so the migration tracks
 * coverage loudly instead of silently lowering to garbage.
 */
final class LowerFromAst implements Pass
{
    use LowerPrelude;
    use LowerClasses;
    use LowerStmts;
    use LowerFns;
    use LowerPartial;
    use LowerExprs;
    use LowerTypes;
    use LowerReify;
    use LowerTypeDefs;
    use LowerSuperglobals;
    use LowerAttrChecks;
    use LowerClassDeclChecks;
    use LowerSigCompat;

    public const NAME = 'lower-from-ast';

    public function __construct(public Program $program) {}

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return []; }

    /** @var array<string, ClassDef> built during the class pre-pass */
    private array $classTable = [];
    /** @var array<string, bool> Classes that can reach the generated object walkers. */
    public array $walkerReachableClasses = [];
    /** True when the class set above is a sound closed-world subset. */
    public bool $walkerReachabilityKnown = false;

    /** Set by the store scan when a bare `array` property is written with a
     *  string key (→ assoc, not vec). Reset per property in buildClassDef. */
    private bool $propStoreStrKey = false;

    /** @var array<string, bool> every class name (known before defs are built) */
    private array $knownClassNames = [];

    /** `#[TypeDef]` classes ({@see LowerTypeDefs}): class name → its `repr`
     *  (`u8`, `f32`, … — '' when the attribute names none, which is a plain
     *  newtype over whatever its property declares).
     *  @var array<string, string> */
    private array $typeDefReprs = [];

    /** `#[TypeDef]` class name → its CARRIER (`int` / `float` / `string`). This is
     *  the membership test: a class is a TypeDef iff it has an entry here. Filled
     *  BEFORE any ClassDef is built — a class lowered earlier may already name one
     *  in a property or parameter hint.
     *  @var array<string, string> */
    private array $typeDefCarriers = [];

    /** `#[TypeDef]` class name → the name of its single value property.
     *  @var array<string, string> */
    private array $typeDefProps = [];

    /** `#[TypeDef]` classes that declare a `__invoke` NORMALISER — the function
     *  `new C($raw)` lowers to. Without one the class is the bare promoted-property
     *  shape and `new C($x)` is just `$x`.
     *  @var array<string, true> */
    private array $typeDefInvokes = [];

    /** The `#[TypeDef]` class whose method body is being lowered, or ''. Inside
     *  one, `$this` IS the carrier scalar — not an object pointer. */
    private string $currentTypeDefClass = '';

    /** @var array<string, string> unambiguous short class name → FQN */
    private array $shortClassFqn = [];

    /** @var array<string, bool> short names declared by 2+ classes (unresolvable) */
    private array $shortClassAmbiguous = [];

    /** Reified generic classes ({@see LowerReify}): spec class name → the generic
     *  class it specializes (`Box$of$float` → `Box`).
     *  @var array<string, string> */
    private array $reifyOrigin = [];

    /** Spec class name → the type-param substitution its members lower under
     *  (`Box$of$float` → `['T' => float]`).
     *  @var array<string, array<string, Type>> */
    private array $reifySubst = [];

    /** Spec classes whose methods are still to be lowered.
     *  @var array<string, \Parser\Ast\ClassDecl> */
    private array $reifyMethodQueue = [];

    /** Remaining ordinary class consumers for each trait's method bodies. @var array<string, int> */
    /** @var array<string, int> */
    private array $traitBodyUsers = [];
    private bool $traitBodyUsersReady = false;

    /** Lowered method function name → the class whose body it is. Set in
     *  {@see lowerMethodFn}, the funnel every method (incl. the late-static-bound
     *  copies) passes through.
     *  @var array<string, string> */
    private array $methodOwner = [];
    /** Resolved method-name return classes. Invalidated when a hoisted class
     * declaration is added because the global agreement can change.
     * @var array<string, string> */
    private array $methodReturnClassCache = [];

    /** Cached trailing segments for repeatedly lowered names. */
    /** @var array<string, string> */
    private array $bareNameCache = [];
    private ?bool $hasNamespacedGetenvCache = null;
    private int $hasNamespacedGetenvAt = -1;
    /** @var array<string, array<int, \Parser\Ast\Param>|null> */
    private array $methodParamsCache = [];
    /** @var array<string, string> */
    private array $methodDeclClassCache = [];

    /**
     * Namespace of the class / function whose signature or property
     * types are currently being lowered (e.g. `Compile\Mir` for
     * `Compile\Mir\Module`). Lets an unqualified type hint / `@var`
     * short name resolve to the same-namespace class first — the PHP
     * resolution rule — so a short name shared across namespaces
     * (`FunctionDef` in both `Codegen\Llvm` and `Compile\Mir`) still
     * resolves rather than collapsing to the erased fallback offset.
     */
    private string $currentDeclNamespace = '';
    /** @var array<string, string> `use` imports of the file that declares what is being lowered */
    private array $currentDeclAliases = [];

    /** Enclosing class while lowering a method body (self/static resolution). */
    private string $currentLowerClass = '';

    /** Whether the body being lowered actually HAS a `$this` parameter. A
     *  static method and a `#[TypeDef]` `__invoke` do not, and neither does a
     *  free function — so a `self::`/`static::`/`parent::` call inside one has
     *  no receiver to forward, however the callee is declared. */
    private bool $currentLowerFnHasThis = false;
    /** Lowering the closure literal of `Closure::bind(fn, obj, Scope)`: its `$this` is filled by the bind, never captured. */
    private bool $bindLateThis = false;

    /** Closures being lowered around the current expression: a closure's scope
     *  can be rebound at run time, so no member-access check is made inside one. */
    private int $lowerClosureDepth = 0;

    /** The innermost closure being lowered is `static`: no `$this` can ever be bound to it. */
    private bool $lowerInStaticClosure = false;

    /** The statement being lowered belongs to the built-in prelude. */
    private bool $lowerInPrelude = false;

    /** `@template` names declared by the class being lowered, in order.
     *  @var string[] */
    private array $currentTypeParams = [];

    /** Filled by {@see docTemplates}: type-param name → its `of X` bound hint.
     *  @var array<string, string> */
    private array $pendingTypeBounds = [];

    /** Filled by {@see docTemplates}: type-param name → its `= X` default hint.
     *  @var array<string, string> */
    private array $pendingTypeDefaults = [];

    /** Bounds of the class being lowered, as types — so `T` lowers to a typevar
     *  that KNOWS what it is bounded by, and erases into it.
     *  @var array<string, Type> */
    private array $currentTypeBounds = [];

    /** What the class being lowered binds its generic TRAITS to, from
     *  `/** @use Items<string> *\/ use Items;`.
     *
     *  A trait is COPIED into every class that uses it — unlike a generic class,
     *  which has ONE shared body and must therefore keep `T` erased. So the binding
     *  is substituted right at the source: `T` never becomes a typevar at all, it
     *  lowers STRAIGHT to `string`. The merged members come out fully CONCRETE —
     *  no cells, no boxing. This is the one place generics buy speed for free.
     *  @var array<string, Type> */
    private array $currentTypeSubst = [];

    /**
     * Late-static-binding scope while lowering a method body — the *called*
     * class for `static::`. Equals `$currentLowerClass` for the normal copy;
     * for an LSB specialization (`A__M__lsb<B>`) it is the descendant `B`.
     */
    private string $currentStaticClass = '';

    /**
     * Late-static-binding methods queued for per-descendant specialisation
     * (filled while lowering each class, drained by emitLsbSpecializations
     * once the whole class table is known).
     * @var LsbPending[]
     */
    private array $lsbPending = [];

    /** Enclosing function / method name (for __FUNCTION__ / __METHOD__). */
    private string $currentLowerFn = '';
    /** `{closure:SCOPE:LINE}` while a closure body lowers: what `__FUNCTION__` / `__METHOD__` read there. */
    private string $closureMagic = '';

    /** Set true while lowering a method body when `static::`/`new static` is seen. */
    private bool $sawStaticUse = false;
    /** The next `C::m()` lowered is a `forward_static_call`: it keeps the called class ({@see forwardStaticCall}). */
    private bool $forwardNext = false;
    /** Lowering a per-descendant late-static-binding copy ({@see emitLsbSpecializations}) */
    private bool $inLsbCopy = false;
    /** The body being lowered read the late-static scope (`static`, a forwarding call, `$this->m(...)`): set, never cleared, per closure */
    private bool $readStaticScope = false;
    /** @var array{0: int, 1: string[]} id and captures of the closure {@see finishClosure} built last */
    private array $lastClosureShape = [0, []];
    /**
     * @var array<string, array{0: int, 1: string[]}> "AST node|lexical class" → a closure of an LSB method whose body
     * does not depend on the late-static scope and captures at most `$this`: every LSB copy of the method shares it
     */
    private array $lsbFreeClosures = [];

    /**
     * Straight-line callable const-propagation: a local assigned a callable
     * LITERAL (`$g = "strtoupper"` / `["C","m"]` / `[$o,"m"]`) is recorded so a
     * later `$g(...)` lowers to the direct call. Reset per function; cleared at
     * every control-flow boundary (sound — a branch may rebind) and when the
     * variable (or an array-callable's receiver) is reassigned.
     * @var array<string, array<string, mixed>>
     */
    private array $constCallables = [];

    /** The `call_user_func_array` argument spreads (by AST node id): their Spread_ is `bound`. @var array<int, bool> */
    private array $boundSpreads = [];

    /**
     * Callable-literal bindings that survive control flow — a variable assigned a
     * string / ternary-of-strings function name EXACTLY ONCE in the body, so its
     * invoke resolves to a direct call even across an intervening `if`/`try`
     * (which clears the straight-line {@see $constCallables}). Populated per body
     * by {@see scanStableCallables}.
     *
     * FLAT `var → first candidate name`, never a nested info array: the value is
     * read back inside the compiler's own hot path, and a nested assoc read out
     * of a property erases natively — the lookup then silently missed and the
     * out-param it exists to define stayed dangling (green under Zend, broken
     * self-hosted). Both str_set arms share the by-ref layout, so one name is
     * all this needs.
     * @var array<string, string>
     */
    private array $stableCallables = [];

    /** Declared parameter names of the body being lowered, in order. Backs
     *  `func_num_args()` / `func_get_arg($k)` / `func_get_args()`.
     *  @var string[] */
    private array $currentLowerParams = [];
    /** The variadic parameter of the body being lowered ('' none): func_get_args() spreads it. */
    private string $currentLowerVariadic = '';

    /** Declared type hint of each entry in {@see $currentLowerParams} ('' when
     *  untyped), parallel by index.
     *  @var string[] */
    private array $currentLowerParamHints = [];

    /** The body being lowered returns under a hint that turns an int into a float ({@see TypeCheck::intToFloatHint}). */
    private bool $currentRetToFloat = false;

    /**
     * Names the closure being lowered captures BY VALUE out of an enclosing
     * bare-`array` param (or such a capture itself): their erased type says
     * nothing, so a nested closure reads its array-ness from here.
     * @var array<string, bool>
     */
    private array $currentArrayCaps = [];

    /** BY-REF parameter names of the body being lowered: such a name is already
     *  defined — it IS the caller's variable — so a `#[RefOut]` argument init
     *  must not overwrite it ({@see collectRefOutInits}).
     *  @var array<string, bool> */
    private array $currentRefParamNames = [];


    /** The program calls `function_exists()` with a NON-literal argument, so it
     *  needs the runtime name table rather than the compile-time fold. */
    private bool $sawDynFnExists = false;
    /** The module {@see lowerTrampTooFew} last lowered the shared arity error into. */
    private ?Module $trampTooFewFor = null;
    /** A `get_defined_functions()` call was lowered ({@see definedFunctionsSource}). */
    private bool $sawGetDefinedFns = false;
    /** @var array<string, bool> lowercased method names any `[$x, 'name']` literal spells, static receiver included */
    private array $callableNamesAnyRecv = [];
    /** A `$c::$m(…)` site was lowered: the dispatcher needs every static method of a user class. */
    private bool $dynStaticAnyMethod = false;
    /** A `Closure::fromCallable` of a runtime value was lowered ({@see closureFromSource}). */
    private bool $needsClosureFrom = false;
    /** @var array<string, bool> functions the PROGRAM declares (lowercased) —
     *  get_defined_functions()['user']. */
    private array $userFnNames = [];
    /** @var array<string, bool> `f:name` (lowercased) of the functions a stdlib unit compiled from source declares
     *  (the native backend's {@see \Compile\Native\StdlibSource}): php's internal functions, not the program's. */
    public static array $internalFns = [];

    /** The body being lowered called one of the func-args family, so it needs
     *  the argument-count prologue. Saved/restored around every nested body the
     *  same way {@see $sawYield} is — a closure that asks must not mark its
     *  enclosing function, and vice versa. */
    private bool $sawFuncArgs = false;

    /** The str_set's SECOND candidate name, keyed the same way. Two flat maps,
     *  not one map of pairs — see {@see $stableCallables}.
     *  @var array<string, string> */
    private array $stableCallablesAlt = [];

    /** `$var = new C(...)` → C, for a linear body — lets a later `$var->m(a,b)`
     *  pack its variadic against C's exact signature (a same-named variadic
     *  method elsewhere with a different arity otherwise defers the pack). Dropped
     *  on any reassignment; same best-effort lifecycle as {@see $constCallables}.
     *  @var array<string, string> */
    private array $localNewClasses = [];

    /** Set true while lowering a body when a `yield` is seen (generator). */
    private bool $sawYield = false;

    /** Counter for unique `yield from` desugar loop variables. */
    private int $yieldFromCounter = 0;

    /** Counter for the permutation temp of each `array_multisort` desugar. */
    private int $multisortSeq = 0;

    /** @var array<string, EnumDef> enum name → case table (pre-pass) */
    private array $enumTable = [];

    /** @var array<string, bool> enum NAMES, registered in the declaration
     *  pre-pass — before any signature is lowered, which {@see $enumTable} is
     *  not (it fills during the class BUILD, and a hint can be read first).
     *  {@see LowerTypes::lowerTypeHint} needs it to make `?Enum` a cell. */
    private array $enumNames = [];

    /** @var array<string, \Parser\Ast\ClassDecl> trait name → decl (pre-pass) */
    private array $traitTable = [];

    /** @var array<string, \Parser\Ast\ClassDecl> class name → decl (for constants) */
    private array $classDecls = [];

    /** @var \Parser\Ast\ClassDecl[] classes hoisted out of a folded `if`, awaiting a ClassDef */
    private array $hoistedClassDecls = [];

    /** User constants from top-level `define("NAME", <const-expr>)`.
     *  @var array<string, \Parser\Ast\Expr> bare name → value expression */
    private array $userConstants = [];

    /** Constants whose `define()` value is only known at run time (reads a
     *  variable, calls, `new`): one module cell each, stored when the define
     *  runs — inlining the expression would re-evaluate it, in the wrong scope,
     *  at every use.
     *  @var array<string, string> bare name → module cell symbol */
    private array $runtimeConstants = [];

    /** Synthesized reflection factories, registered early (the params pre-pass
     *  reads `$fnDecls`) and lowered late (their bodies may name a global
     *  constant, and `$userConstants` is filled after that pre-pass).
     *  @var \Parser\Ast\FunctionDecl[] */
    private array $pendingSynthFns = [];

    /** @var array<string, string> synthesized factory name => class whose scope its body lowers in */
    private array $synthFnScope = [];

    /**
     * Static-property registry keyed by "Class::prop". String-keyed
     * assoc lookups round-trip in self-host; reading back `string[]`
     * array *elements* off ClassDef does not, so resolution lives here
     * as a flat map instead of walking ClassDef.staticPropNames.
     * @var array<string, bool>
     */
    private array $staticProps = [];

    /** @var array<string, Type> `Class::prop` → declared static-prop type */
    private array $staticPropTypes = [];

    /** The Throwable hierarchy, read by Main from `prelude/exceptions.php`.
     *  Unconditional — every program can `throw`. */
    public string $exceptionsSrc = '';
    /** \Resource — unconditional: the .sig carries no classes, so every module needs its own copy. */
    public string $resourceSrc = '';
    /** \Fiber — DEMAND-GATED (empty unless the program mentions Fiber): its
     *  presence flips needsFibers, which emits arch-branched module asm. */
    public string $fiberSrc = '';
    /** Io\Poll — DEMAND-GATED (empty unless the program mentions it). Namespaced
     *  class tree in braced `namespace {}` blocks. */
    public string $ioPollSrc = '';

    /** Source of `prelude/stream_errors.php` (PHP 8.6 stream error API); DEMAND-GATED. */
    public string $streamErrorsSrc = '';
    /** Error / exception handlers + the shutdown queue — DEMAND-GATED. Non-empty
     *  also means main() gets the atexit trampoline and the uncaught path
     *  consults a user handler; {@see needsErrorHandlers}. */
    public string $errorsSrc = '';
    /** ob_* — DEMAND-GATED. Non-empty also means main() gets the atexit
     *  trampoline that drains any buffer still open at exit. */
    public string $obSrc = '';

    /** prelude/autoload.php — the spl_autoload_* queue. Demand-gated. */
    public string $autoloadSrc = '';
    /** pack/unpack — DEMAND-GATED. */
    public string $binarySrc = '';
    /** Response headers / cookies / the per-request context — DEMAND-GATED.
     *  Implies cliSrc: it seeds $_SERVER, which __mc_server() builds. */
    public string $sapiSrc = '';
    /** ext/session — DEMAND-GATED. Implies sapiSrc + both serialize tiers. */
    public string $sessionSrc = '';
    /** Nesting depth of the `@` suppression operator around the expression being
     *  lowered — read by the `trigger_error` rewrite ({@see LowerExprs}). */
    private int $silenceDepth = 0;
    /** The file name a diagnostic names, for the `trigger_error` rewrite. */
    private string $lowerSourceFile = '';
    /** Front-end diagnostics sink: set, a user-facing lowering error is recorded and lowering goes on; null, it throws. */
    public ?\Compile\Diagnostics $diags = null;
    /** Async\ (scheduler / tasks / channels) — DEMAND-GATED. Braced-namespace
     *  tree like io_poll.php; implies fiberSrc + ioPollSrc. */
    public string $asyncSrc = '';
    /** ext/pcntl + posix process control — DEMAND-GATED. Braced-namespace tree;
     *  Async\ implies it (the scheduler dispatches signals every tick). */
    public string $pcntlSrc = '';
    /** Buffer\ (ByteBuffer + reader/writer) — DEMAND-GATED. Braced-namespace
     *  tree with no dependencies of its own; Http\ implies it. */
    public string $bufferSrc = '';
    /** Http\ (server / request / response / the wire codec) — DEMAND-GATED.
     *  Braced-namespace tree, parsed LAST of that tier: its Server names
     *  Async\ types and its parser names Buffer\ByteBuffer. Implies
     *  bufferSrc + asyncSrc + sapiSrc + obSrc. */
    public string $httpSrc = '';
    /** Http\WebSocket — DEMAND-GATED on its own qualifier. Braced-namespace
     *  tree, parsed after Http\: it calls Http\headEnd/splitHead and
     *  Http\Response::takeover, and names Http\Request in its signatures. */
    public string $wsSrc = '';
    /** ext/simplexml + ext/libxml — DEMAND-GATED. Global namespace, so it rides
     *  the concatenated blob rather than the braced tier. Carries the libxml2
     *  binds, the __McXmlDoc node table, SimpleXMLElement and the libxml_*
     *  registry; xmlXpathSrc and xmlDomSrc are built on it and never stand
     *  alone. */
    public string $xmlSrc = '';
    /** The XPath 1.0 subset engine — always injected together with xmlSrc
     *  (SimpleXMLElement::xpath() calls straight into it). */
    public string $xmlXpathSrc = '';
    /** ext/dom over the same node table — DEMAND-GATED separately, so a program
     *  that only reads SimpleXML does not carry the DOM class tree. Implies
     *  xmlSrc. */
    public string $xmlDomSrc = '';
    /** ext/curl, the easy API — DEMAND-GATED. Global namespace, so it rides the
     *  concatenated blob. Carries the libcurl binds, the CURLOPT_ and CURLINFO_
     *  constants, the __McCurl side table, CurlHandle and the four callback
     *  trampolines a C write/header/read/progress hook lands in. */
    public string $curlSrc = '';
    /** curl_multi_* + curl_share_* — DEMAND-GATED separately, so a program that
     *  only makes one request at a time does not carry them. Names __McCurl and
     *  CurlHandle, so it implies curlSrc and must be concatenated AFTER it. */
    public string $curlMultiSrc = '';
    /** ext/pdo, the driver-agnostic facade — DEMAND-GATED. Global namespace, so
     *  it rides the concatenated blob. Carries PDO/PDOStatement/PDOException,
     *  the PDO::* constants, the fetch-mode machinery and the __McPdoDrv seam
     *  every driver implements. */
    public string $pdoSrc = '';
    /** pdo_sqlite — the libsqlite3 driver. Implements the interfaces pdoSrc
     *  declares, so it implies pdoSrc and must be concatenated AFTER it. */
    public string $pdoSqliteSrc = '';
    /** pdo_sql (shared by the socket drivers), pdo_pgsql, pdo_mysql — same
     *  contract as pdoSqliteSrc; pdo_sql precedes the two drivers. */
    public string $pdoSqlSrc = '';
    public string $pdoPgsqlSrc = '';
    public string $pdoMysqlSrc = '';
    /** ext/mysqli (classes, constants, procedural API) — DEMAND-GATED on any `mysqli*` mention. Global namespace;
     *  mysqli_sql_exception extends RuntimeException, mysqli_result implements IteratorAggregate. */
    public string $mysqliSrc = '';
    /** ext/tokenizer's scanner core — DEMAND-GATED. Names nothing Zend owns so
     *  it stays loadable under `php` for tools/tokenizer_diff.php. */
    public string $tokenizerSrc = '';
    /** PhpToken / token_get_all / token_name. Must follow tokenizerSrc. */
    public string $tokenizerApiSrc = '';
    /** ext/openssl, the certificate-reading half — DEMAND-GATED. Pure DER, no
     *  libcrypto; carries OpenSSLAsymmetricKey, so closed-world analysis wants it. */
    public string $opensslSrc = '';
    /** `Openssl\` classes (prelude/openssl_classes.php) — DEMAND-GATED on the `Openssl` namespace segment. */
    public string $opensslClassesSrc = '';
    /** ext/intl over the host ICU (prelude/intl.php) — DEMAND-GATED; links libicu. */
    public string $intlSrc = '';
    /** WeakMap + WeakReference (prelude/weak.php) — DEMAND-GATED on either
     *  name. Global namespace; implements spl_arrays.php's interfaces. */
    public string $weakSrc = '';
    /** True while the class-registration loop is inside the prelude window —
     *  {@see LowerClasses} reads it so a prelude class's static-prop cell is
     *  emitted linkonce_odr (the prelude lands in EVERY module, so external
     *  linkage means stdlib.o and user.o both define it → duplicate symbol). */
    private bool $inPreludeClass = false;
    /** `__mir_bt_frames`: read by Main from `prelude/backtrace.php` when the
     *  program queries a trace, else from the `prelude/backtrace_stub.php`
     *  one-liner. Exactly one of the two, always — `exceptions.php` calls it. */
    public string $backtraceSrc = '';
    public bool $includeVarDump = false;
    /** The native backend prints closures from its own printers ({@see Passes\LowerPrelude::dumpObjectSrc}). */
    public bool $nativePrinters = false;
    /** `__mir_var_dump` prelude source, read by Main from `prelude/var_dump.php`. */
    public string $varDumpSrc = '';
    /** var_export() — DEMAND-GATED on `var_export(`. Pulls in the recursive
     *  walker AND the per-class `__mir_export_object` arms generated below. The
     *  codegen builtin still formats a statically-typed scalar inline and never
     *  reaches either. */
    public bool $includeVarExport = false;
    /** `__mir_var_export` prelude source, read by Main from `prelude/var_export.php`. */
    public string $varExportSrc = '';
    public bool $includePrintR = false;
    /** print_r prelude source, read by Main from `prelude/print_r.php`. */
    public string $printRSrc = '';
    /** serialize() — DEMAND-GATED on `serialize(`. Pulls in the hand-written
     *  walker AND the per-class `__mc_ser_object` arms generated below. */
    public bool $includeSerialize = false;
    /** serialize prelude source, read by Main from `prelude/serialize.php`. */
    public string $serializeSrc = '';
    /** unserialize() — DEMAND-GATED on `unserialize(`, SEPARATELY from
     *  serialize: the per-class rebuild arms cost roughly twice the writer's. */
    public bool $includeUnserialize = false;
    /** unserialize prelude source, read by Main from `prelude/unserialize.php`. */
    public string $unserializeSrc = '';
    /** The native backend: `__mc_unser_set` asks the store table first (docs/design/native/unser-store-table.md). */
    public bool $nativeUnserTable = false;
    /** Inject the built-in SPL ArrayIterator / ArrayObject classes (gated on
     *  the user program referencing them — see Main.php). */
    public bool $includeArrayClasses = false;
    /** `class_uses()` — DEMAND-GATED on the call; generates `__mc_class_uses_tbl`. */
    public bool $includeClassUses = false;
    /** SPL array-class prelude source, read by Main from `prelude/spl_arrays.php`. */
    public string $arrayClassesSrc = '';
    /** SPL iterators / file-system iterators / data structures, read by Main from
     *  `prelude/spl_iterators.php` — '' unless the program names one. */
    public string $splIteratorsSrc = '';
    /** Inject ReflectionClass / ReflectionException (gated on the program
     *  MENTIONING one — see Main.php). Decides whether the classes exist, NOT
     *  which classes carry metadata: that is ReflectAnalysis's job, because
     *  PreludeDemand cannot see a name hidden in a string literal. */
    public bool $includeReflection = false;

    /** Native, no reflection API: `new $c` / `instanceof $t` / class_exists of a run-time name read the class registry,
     *  so each class gets its constructor trampoline (its constructor's parameter defaults) and interface list only. */
    public bool $includeClassRegistry = false;

    /** The program asks a reflector for a doc comment or a start line, so every class gets its `__mc_cdoc_` factory. */
    public bool $includeDocFactories = false;
    /** Reflection prelude source, read by Main from `prelude/reflection.php`. */
    public string $reflectionSrc = '';
    /** Inject PHP's reserved attribute classes (Attribute / Deprecated / Override
     *  / …). Gated on a mention AND on reflection, since their only runtime role
     *  is `getAttributes()->newInstance()`; the SEMANTICS are compiler-side and
     *  need none of this. See Main.php. */
    public bool $includeAttributes = false;
    /** Reserved-attribute prelude source, read by Main from `prelude/attributes.php`. */
    public string $attributesSrc = '';
    /** Inject the DateTime class family (gated on the program MENTIONING one —
     *  see Main.php). Gating is possible only because no stdlib signature names
     *  a DateTime* class: the family talks to the stdlib through scalars. */
    public bool $includeDateTime = false;
    /** DateTime prelude source, read by Main from `prelude/datetime.php`. */
    public string $dateTimeSrc = '';
    /** Inject the callback/element array functions (usort/sort/rsort/array_reduce)
     *  as prelude — compiled WITH the user program so call-site element inference
     *  types their array param and the in-module closure ABI matches (they can't
     *  live in the separately-linked stdlib .o; see Main.php gating). */
    public bool $includeArrayFns = false;
    /** Array-functions prelude source, read by Main from `prelude/array_fns.php`.
     *  Empty → not injected (the compiler itself never uses these). */
    public string $arrayFnsSrc = '';
    /** Inject the EXTENDED array functions (`prelude/array_fns_ext.php`) — the
     *  ref.array surface beyond the hot core. A SEPARATE file from array_fns so
     *  the compiler's own build (which calls array_map/sort) never pulls them
     *  in: a prelude is injected whole-file, so one miscompiled helper in
     *  array_fns.php breaks generation 2 of the self-host. */
    public bool $includeArrayFnsExt = false;
    /** Extended array-functions prelude source, from `prelude/array_fns_ext.php`. */
    public string $arrayFnsExtSrc = '';
    /** Inject the CLI prelude (__mc_argv / getopt) — compiled WITH the user
     *  program so the bare-`array` returns narrow at the call site. Gated on a
     *  source reference to $argv / $argc / getopt( (see Main.php). */
    public bool $includeCli = false;
    /** CLI prelude source, read by Main from `prelude/cli.php`. */
    public string $cliSrc = '';
    /** Manticore\Ds (typed fixed-width arrays over the native buffer) —
     *  DEMAND-GATED. Braced-namespace tree with no dependencies of its own. */
    public string $dsSrc = '';
    /** ext/random (Random\Randomizer, engines) — DEMAND-GATED braced-namespace tree. */
    public string $randomSrc = '';
    /** ext/bcmath (BcMath\Number) — DEMAND-GATED braced-namespace tree. */
    public string $bcmathSrc = '';
    /** PHP 8.6 Time\Duration — DEMAND-GATED braced-namespace tree. */
    public string $timeSrc = '';
    public string $sortDirectionSrc = '';
    /** Manticore\Overloadable — the operator-overloading interface (braced namespace). */
    public string $overloadSrc = '';
    /** Filter\ exceptions (ext/filter) — braced namespace, always included. */
    public string $filterSrc = '';
    /** filter_var / filter_input entry points (global functions) — DEMAND-GATED. */
    public string $filterFnsSrc = '';

    /**
     * Bundled-stdlib function declarations (parsed from `src/Runtime/**`)
     * offered as signature-only imports: each becomes a `declare`-only
     * {@see FunctionDef} (isExtern) so user code can call it, with the body
     * supplied by the linked prebuilt `stdlib.o`. Set by the compile driver
     * before {@see run}. A decl is skipped when the program defines the name
     * itself or a codegen builtin already handles it.
     * @var \Parser\Ast\FunctionDecl[]
     */
    public array $externDecls = [];

    /** @var array<string, bool> absolute paths of the DEMAND-LOADED source files (composer
     *  psr-4 / classmap), set by the driver — {@see dropShadowedBuiltinTypes} */
    public array $demandLoadedFiles = [];

    /** @var array<string, bool> absolute paths of every COMPILE UNIT, set by the
     *  driver. An `include` inside a function of a file NOT in this set is
     *  inlined at the site, in the includer's scope ({@see lowerScopedInclude}). */
    public array $compileUnitFiles = [];

    /** @var array<string, string> a LAZY include unit's file (as parsed, and its
     *  real path) → the `$GLOBALS` key its body sets once it has run. Set by the
     *  driver; {@see lazyFnDoneKey}. */
    public array $lazyUnitDone = [];

    /** The top-level declaration guards are being folded (polyfill idiom): a
     *  function_exists() there is a compile-time question. */
    private bool $foldingTopDecls = false;

    /**
     * The `$GLOBALS` key that says whether the file declaring user function
     * `$name` has been included yet, '' when the function exists from the start.
     * php declares a file's functions when the file runs: WordPress asks
     * `function_exists('language_attributes')` to learn how far it has loaded.
     */
    private function lazyFnDoneKey(string $name): string
    {
        if ($this->lazyUnitDone === []) { return ''; }
        $decl = $this->fnDecls[\ltrim($name, '\\')] ?? null;
        if ($decl === null) {
            $canon = $this->fnCanon[\strtolower(\ltrim($name, '\\'))] ?? '';
            $decl = $canon === '' ? null : ($this->fnDecls[$canon] ?? null);
        }
        if ($decl === null) { return ''; }
        $file = $decl->span->file;
        if ($file === '') { return ''; }
        if (isset($this->lazyUnitDone[$file])) { return $this->lazyUnitDone[$file]; }
        $real = \realpath($file);
        return \is_string($real) ? ($this->lazyUnitDone[$real] ?? '') : '';
    }

    /** @var array<string, \Parser\Ast\Stmt[]> parsed inlinable include targets
     *  by absolute path; an uninlinable one maps to an empty list. */
    private array $scopedIncludeAst = [];

    /** @var array<string, bool> inlinable include targets that read `$this`. */
    private array $scopedIncludeThis = [];

    /** @var array<string, bool> include targets being inlined right now (cycle guard). */
    private array $scopedIncludeStack = [];

    /** True while lowering `__main`'s own statements: a top-level include keeps
     *  the eager model there. */
    private bool $lowerInMain = false;

    /** An `extract()` site was lowered: {@see ExtractScope::expand} runs at the end. */
    private bool $sawExtract = false;

    /** True once at least one stdlib extern was injected → driver links stdlib.o. */
    public bool $externInjected = false;

    /**
     * Building a `--emit-library` target, so the module must carry the extra
     * bookkeeping a `.sig` exports: the type declarations and the const-folded
     * constant values ({@see Module::$typeDecls}, {@see Module::$classConstValues}).
     * Gated because both hold AST alive past lowering, which an ordinary
     * program build has no use for.
     */
    public bool $emitLibrary = false;

    /**
     * Building the bundled runtime library (`runtime: true`, the stdlib): it
     * exports the php-visible classes it defines ({@see isPublicRuntimeType}) and
     * nothing else a user library does. A program holds a `DeflateContext`,
     * `InflateContext` or `HashContext` in its own properties, arrays and locals;
     * unexported, the name resolved to no class there, every such slot erased to
     * KIND_UNKNOWN, and an erased slot owns nothing — an overwritten or dying
     * holder never released the object.
     */
    public bool $exportRuntimeTypes = false;

    /**
     * Class / interface / enum declarations hydrated from a dependency's
     * `.sig` ({@see \Manticore\Sig::classDeclsFromJson}). Spliced into the
     * statement list just after the prelude window, so they register, sort and
     * build through exactly the path a source declaration takes — only their
     * METHOD BODIES are absent, and the symbols come from the linked `.o`.
     * @var \Parser\Ast\ClassDecl[]
     */
    public array $externClassDecls = [];

    /** @var array<string, bool> classes the RUNTIME library (stdlib) exports —
     *  php's own classes as far as reflection is concerned. */
    public array $runtimeClassNames = [];

    /** @var array<string, \Compile\Mir\ExternClassMeta> FQN → what the
     *  declaration alone cannot rebuild. */
    public array $externClassMeta = [];

    /** Global constants a dependency exports, merged into `$userConstants`
     *  where a local definition does not already win.
     *  @var array<string, \Parser\Ast\Expr> */
    public array $externConstants = [];

    /** @var array<string, true> FQNs that came from a `.sig`, not from source. */
    private array $externClassNames = [];

    /**
     * MIR names (`Acme\Point__sum`) of the methods an imported class owns.
     *
     * A method IS a module function, so a library's `.sig` lists every one of
     * them in its `functions` block as well — and the function-import path
     * would then inject a second signature-only FunctionDef under the same
     * name, which reaches clang as two `declare`s and fails the module. The
     * class import owns these names; the function import skips them.
     * @var array<string, true>
     */
    private array $externMethodSyms = [];

    /**
     * A runtime-library type a program can name: global namespace, and not
     * `stdClass`, which every module registers for itself. `Runtime\…` classes
     * are the library's own machinery.
     */
    private function isPublicRuntimeType(string $name): bool
    {
        $n = \ltrim($name, '\\');
        return $n !== 'stdClass' && \strpos($n, '\\') === false;
    }

    /** Whether this FQN was imported from a dependency's `.sig`. */
    private function isExternClassName(string $name): bool
    {
        return isset($this->externClassNames[$name]);
    }

    /** Name prefix of a hoisted foreach subject — the one owner of the
     *  convention. {@see LowerStmts::hoistForeachSubject} makes them. */
    public const FE_SUBJ_PREFIX = '__fe_subj_';
    /** A local bound to the slot a by-ref foreach's computed property name picks ({@see lowerForeachDynRef}). */
    public const FE_DYN_REF_PREFIX = '__fe_dref_';

    private ?Module $module = null;

    /** Source file of the top-level statement being lowered: part of a closure's content-derived id. */
    private string $currentLowerFile = '';

    /** @var array<string, int> closures minted so far per scope (file, class, function) */
    private array $userClosureOrd = [];

    /** @var array<int, bool> */
    private array $userClosureIds = [];
    /** @var array<string, string> closure symbol => the name diagnostics show (lowering order) */
    public array $closureDisplay = [];
    /** @var array<string, int> next closure ordinal per prelude `Class::function` scope */
    private array $preludeClosureOrd = [];
    /** @var array<int, bool> prelude closure ids handed out */
    private array $preludeClosureIds = [];
    private int $destrCounter = 0;

    /** Names a `static` / `global` statement bound to a module cell, per function (an over-approximation across closures).
     *  @var array<string, array<string, bool>> */
    private array $cellDecls = [];

    /** Counter for the `__lv_N` temps {@see LowerStmts::hoistLvalueStmt} makes. */
    private int $lvCounter = 0;

    /** @var Node[] the temp stores of the lvalue being hoisted, in evaluation order */
    private array $lvHoist = [];

    /** @var string[] the temp names of the lvalue being hoisted */
    private array $lvTemps = [];
    /** @var string[] value temps of the expression statement being lowered ({@see storeToTarget}) */
    private array $valueTemps = [];
    /** the `Assign` that is a whole expression statement: its value is discarded */
    private ?\Parser\Ast\Expr $stmtAssign = null;

    /** @var array<string, \Parser\Ast\FunctionDecl> fn name → decl (defaults / named args) */
    private array $fnDecls = [];

    /** @var Node[] Auto-viv StoreLocals for `#[RefOut]` args, flushed by
     *  {@see lowerStmt} immediately before the statement whose call produced
     *  them (so an undefined out-var is defined + typed ahead of the call). */
    private array $pendingCallInits = [];

    /** @var \Parser\Ast\Expr[] `$var = $__outN` copies owed right after the call being
     *  lowered ({@see redirectAliasedOutArgs}); the call site wraps them in. */
    private array $pendingCallPost = [];

    /** @var array<string, bool> `Class::method` (lower-case method) whose body calls
     *  `parent::method(…)` — {@see overriddenBelow} */
    private array $forwardsToParent = [];

    /**
     * Bare fn name → its single namespaced FQN, for unqualified call
     * resolution (PHP `use function`). A call `free()` in namespace `Foo`
     * parses as `Foo\free`; if no `Foo\free` exists but exactly one
     * `*\free` is declared (e.g. the FFI extern `Runtime\Libc\free`),
     * resolve to it. Empty string marks an ambiguous (multiple) bare name.
     * @var array<string, string>
     */
    private array $fnAliasByBare = [];

    public function run(Module $module): Module
    {
        // A LowerFromAst instance is normally used once, but keeping this
        // state local to the run makes repeated invocations deterministic.
        $this->methodReturnClassCache = [];
        $this->bareNameCache = [];
        $this->hasNamespacedGetenvCache = null;
        $this->hasNamespacedGetenvAt = -1;
        $this->methodParamsCache = [];
        $this->methodDeclClassCache = [];
        $this->variadicIdxBuilt = false;
        $this->module = $module;
        // Lowering passes such as injectSuperglobals need the target kind
        // before they register globals; a vendor library must import app-owned
        // superglobal cells rather than define duplicate @g__* symbols.
        $module->isLibraryModule = $this->emitLibrary;
        $this->lowerSourceFile = $module->sourceFile;
        // Built-in Exception hierarchy (parsed prelude) is lowered like
        // any user class, so `throw` / `catch` / `getMessage` resolve
        // through the normal class machinery.
        $stmts = [];
        $preludeStmts = $this->preludeStatements();
        // Flatten braced-namespace blocks (`namespace Io\Poll { ... }`) into
        // their inner statements — the parser already qualified the inner decl
        // names (`Io\Poll\Backend`), so they register/lower like any unbraced-ns
        // file. The PRELUDE needs this too (io_poll.php's namespaced class tree),
        // not just the user program below — else the inner enums/classes hide
        // inside an unregistered Namespace wrapper.
        foreach ($preludeStmts as $ps) {
            if ($ps->kind === 'Namespace' && $ps->body !== null) {
                foreach ($ps->body->statements as $inner) { $stmts[] = $inner; }
            } else {
                $stmts[] = $ps;
            }
        }
        // Count AFTER flattening — $preludeCount indexes into $stmts to mark a
        // class's static-prop linkage as prelude (linkonce_odr).
        $preludeCount = \count($stmts);
        // Imported types go AFTER the prelude window and BEFORE the user's own
        // statements: after, so they are never marked `isPreludeClass` (their
        // static-property cells and method symbols belong to one library `.o`,
        // not to every module); before, only so a diagnostic can tell which
        // side of the boundary a name came from. Build ORDER does not depend on
        // this — `classBuildOrder` sorts by inheritance depth.
        $xspan = new \Parser\Ast\Span(0, 0);
        foreach ($this->externClassDecls as $xdecl) {
            $this->externClassNames[$this->classDeclName($xdecl)] = true;
            $stmts[] = \Parser\Ast\Stmt::class_($xdecl, $xspan);
        }
        foreach ($this->externClassMeta as $xcls => $xmeta) {
            foreach ($xmeta->symbolIsStatic as $xm => $_) {
                $this->externMethodSyms[$xcls . '__' . (string)$xm] = true;
            }
        }
        // First index that belongs to the user's own program. Taken HERE, not
        // derived from `count($this->program->statements)` — a braced namespace
        // flattens to many statements, so the counts do not line up.
        $userStart = \count($stmts);
        // ReflectionConstant's rows are read here: flattening below drops the braced namespaces' names.
        $this->reflConstantDecls = [];
        if ($this->includeReflectionConstant) {
            $this->reflConstantRows($this->program->statements, '', $this->reflConstantDecls);
        }
        foreach ($this->program->statements as $us) {
            if ($us->kind === 'Namespace' && $us->body !== null) {
                foreach ($us->body->statements as $inner) { $stmts[] = $inner; }
            } else {
                $stmts[] = $us;
            }
        }
        $stmts = $this->dropShadowedBuiltinTypes($stmts, $preludeCount, $userStart);
        // A class's static property default is lowered while its ClassDef is built, long before the
        // define pre-pass below: without the unconditional constants known by then, `static $a = [X]`
        // lowered `X` to the undefined-constant throw. The later pass skips what is registered.
        $this->registerUnconditionalDefines($stmts);
        // The flattened local list is now the lowering owner; release the
        // merged Program statement-array before class bodies are lowered.
        $this->program = new Program([], "", [], $this->program->docComments);
        // Pre-pass: register every class layout first so method
        // bodies and `new` sites can resolve property offsets and
        // sibling classes regardless of source order.
        // Register every class name first so a class can reference
        // itself / a later-declared sibling in a property type hint
        // (e.g. `?Node $next`) before its full def exists.
        // The built-in `stdClass` is synthesized only AFTER every class is built
        // (below), so without its name here a `?\stdClass $o` property lowered to
        // an erased slot that never released the object it was overwritten over.
        $this->knownClassNames['stdClass'] = true;
        /** @var array<string, bool> $libClasses the classes of a native library declared so far: its own declaration comes first */
        $libClasses = [];
        $sIdx = -1;
        foreach ($stmts as $stmt) {
            $sIdx = $sIdx + 1;
            if ($stmt->kind === 'Class') {
                $cdecl = $stmt->decl;
                // A program cannot redeclare a class its libraries export. The
                // FUNCTION path lets a local definition shadow an imported one
                // silently — the compiler's own sources ship the stdlib and must
                // win — but a class is not shadowable: the library's `.o` still
                // holds its constructor and its class descriptor, and the local
                // declaration hashes to the SAME class id with a DIFFERENT
                // layout. That is a wrong-layout free, not a wrong answer.
                $cdName = $this->classDeclName($cdecl);
                $again = isset($libClasses[$cdName]);
                if (\Compile\Native\NativeLib::$linked && isset(\Compile\Native\NativeLib::$classes[$cdName])) { $libClasses[$cdName] = true; }
                if ($again || ($sIdx >= $userStart && isset($this->externClassNames[$cdName]))) {
                    $this->lowerFail('decl.error',
                        $this->classDeclName($cdecl)
                        . ' is declared here and also exported by a linked library'
                        . "\n  a program cannot redefine a class its libraries export —"
                        . ' rename one, or drop the library from `libraries` in the manifest.',
                        $cdecl->span,
                        'manticore: ' . $this->classDeclName($cdecl)
                        . ' is declared here and also exported by a linked library'
                        . "\n  a program cannot redefine a class its libraries export —"
                        . ' rename one, or drop the library from `libraries` in the manifest.');
                }
                // Library export: keep the declaration of every non-prelude
                // type, the one place a type's CONSTANTS survive lowering (they
                // are inlined at each use site) and the only record an interface
                // leaves at all. Traits are deliberately absent — they are
                // compile-time copy-paste with no compiled form to link against,
                // so a library's internal trait keeps working and only an
                // attempt to `use` one across the boundary fails, with the
                // ordinary unknown-trait error. {@see Module::$typeDecls}
                if ($sIdx >= $preludeCount) { $this->noteTypeDecl($module, $cdecl); }
                if (($cdecl->kind ?? 'class') === 'class') {
                    // `$stmt->decl` is statically unknown here, so reading
                    // `$cdecl->name` directly resolves to the wrong field
                    // offset under self-host (it aliases `kind` → "class").
                    // Route through a ClassDecl-typed param so the offset
                    // resolves like buildClassDef's own `$decl` reads do.
                    $cname = $this->classDeclName($cdecl);
                    $this->knownClassNames[$cname] = true;
                    // Decl table up front so a static-prop default or a
                    // const initializer can resolve `Other::CONST` (incl.
                    // forward references) while buildClassDef runs.
                    $this->classDecls[$cname] = $cdecl;
                    // Map the trailing short name → FQN so a namespaced
                    // type hint (`Stmt` for `Parser\Ast\Stmt`) resolves to
                    // obj<FQN> in lowerTypeHint — needed so AST-node arrays
                    // (`Stmt[]`) carry an obj element type and rc their
                    // elements. Only unambiguous short names resolve;
                    // collisions (`Type` in two namespaces) stay erased.
                    $fqn = $cname;
                    $bs = \strrpos($fqn, '\\');
                    if ($bs !== false && $bs >= 0) {
                        $short = \substr($fqn, $bs + 1, \strlen($fqn) - $bs - 1);
                        if (isset($this->shortClassFqn[$short])) {
                            $this->shortClassAmbiguous[$short] = true;
                        } else {
                            $this->shortClassFqn[$short] = $fqn;
                        }
                    }
                } elseif (($cdecl->kind ?? 'class') === 'trait') {
                    // Register traits in the SAME up-front pre-pass as
                    // classes so `buildClassDef` can merge a used trait's
                    // methods (and their return types) regardless of source
                    // / file order. Without this, a class processed before
                    // its trait's decl merges nothing → `$this->traitMethod()`
                    // return type defaults to int → string results render via
                    // int_to_str (the cross-file EmitLlvm-split corruption).
                    $this->traitTable[$this->declName($cdecl)] = $cdecl;
                    $module->traitNames[\ltrim($this->declName($cdecl), '\\')] = true;
                } elseif (($cdecl->kind ?? 'class') === 'interface') {
                    // Register interface decls so (1) an implementing class
                    // inherits their consts (findClassConst's `implements` walk),
                    // and (2) an interface NAME resolves to obj<Iface> in a type
                    // hint — else a `function f(): Iface` return / `Iface $x`
                    // param erases to `unknown` and a method call on it can't
                    // resolve the method's return type (a string result renders
                    // as a raw ptr). Dispatch goes through the interface-typed
                    // receiver path (the iface has no ClassDef, so class_id
                    // selects the impl at runtime).
                    $iname = $this->classDeclName($cdecl);
                    $this->classDecls[$iname] = $cdecl;
                    $this->knownClassNames[$iname] = true;
                    $module->interfaceNames[\ltrim($iname, '\\')] = true;
                    foreach ($cdecl->methods as $im) {
                        $module->interfaceMethods[\ltrim($iname, '\\')][$im->name] = $this->buildMethodMeta($cdecl->name, $im);
                    }
                    if ($sIdx < $preludeCount || $this->exportRuntimeTypes) {
                        $module->internalInterfaceNames[\ltrim($iname, '\\')] = true;
                    }
                    $ibs = \strrpos($iname, '\\');
                    if ($ibs !== false && $ibs >= 0) {
                        $ishort = \substr($iname, $ibs + 1, \strlen($iname) - $ibs - 1);
                        if (isset($this->shortClassFqn[$ishort])) {
                            $this->shortClassAmbiguous[$ishort] = true;
                        } else {
                            $this->shortClassFqn[$ishort] = $iname;
                        }
                    }
                } elseif (($cdecl->kind ?? 'class') === 'enum') {
                    // Register the enum decl so `self::CONST` / `Enum::CONST`
                    // resolve its constants (findClassConst walks `->consts`).
                    $ename = $this->classDeclName($cdecl);
                    $this->classDecls[$ename] = $cdecl;
                    $this->knownClassNames[$ename] = true;
                    // The NAME, here and not at build time: a `?Enum` hint has
                    // to know this is an enum to lower to a cell, and a class
                    // built earlier in the order may already spell one.
                    $this->enumNames[\ltrim($ename, '\\')] = true;
                }
            }
        }
        // Declarations hidden inside a FOLDABLE `if` are registered HERE, not
        // only when flattenConstantIfs rewrites the statement list much later.
        // A class that `use`s a hoisted TRAIT is built by the pass below, and a
        // trait it cannot see merges nothing: the trait method's return type
        // falls back to int and a string result renders as a raw pointer
        // (symfony/cache's Redis62ProxyTrait, declared in both arms of a
        // version guard, printed `4372747872` for `legacy`).
        //
        // AFTER the top-level registration above, never before it: the guards
        // must already see the prelude's and the program's unconditional types.
        // Folded ahead of them, `!class_exists('ValueError')` answered TRUE and
        // the polyfill's ValueError was compiled beside the prelude's.
        //
        // Registration only — the statement list is still rewritten later by
        // the real flatten. A guard that needs `fnDecls` (not populated yet)
        // folds to UNKNOWN here, is not remembered, and is decided there.
        $this->foldingTopDecls = true;
        $this->preregisterFoldableDecls(\array_slice($stmts, $preludeCount));
        $this->foldingTopDecls = false;
        // `#[TypeDef]` classes, BEFORE any ClassDef is built: a class registered
        // earlier may already name one in a property or parameter hint, and
        // `lowerTypeHint` must resolve it to the carrier scalar from the first use.
        $this->registerTypeDefs($stmts);
        // PHP's reserved attributes: #[Override] against the (now complete) decl
        // table, plus target / repeat validation. Before any ClassDef is built,
        // so a fatal aborts ahead of the expensive work — and interfaces are
        // visible only here, since they never get a ClassDef.
        $this->checkAttributes($stmts, $preludeCount);
        // Linking contracts (final / abstract / visibility); see LowerClassDeclChecks.
        $this->markPreludeClasses($stmts, $preludeCount);
        $this->checkClassDecls();
        // The `Ffi\*` attributes are ours, not Zend's, so unlike the reserved
        // set they are checked across the WHOLE statement list — prelude
        // included. prelude/resource.php and prelude/io_poll.php carry them, and
        // a broken binding there should fail at once rather than only when some
        // user program happens to pull that prelude tier in.
        $this->checkFfiAttrs($stmts);
        // Constants first: a class's static-property default (`static $c = [FOO]`) is lowered
        // inside buildClassDef and must already see every `define()` / `const`.
        // Pre-pass: register every top-level `define("NAME", <const-expr>)` so a
        // later bareword reference / `constant()` / `defined()` resolves at
        // compile time, regardless of source order. Non-literal-name defines are
        // not registered (no runtime registry).
        $this->registerUnconditionalDefines($stmts);
        // the guarded form `if (!defined('N')) { define('N', <const-expr>); }`.
        // This is THE polyfill idiom — every one of the 45 guarded defines across
        // the tier-1 packages has exactly this shape, with no version conditional
        // among them — and without it the whole polyfill layer is unreachable
        // (`unknown constant IDNA_DEFAULT`, reached through a DEFAULT PARAMETER
        // VALUE, which must be a compile-time constant).
        //
        // Only this shape is admitted, and only for the SAME name the guard
        // tests. That is what makes it sound without evaluating anything: the
        // constant world is closed at compile time, so "nobody else defined N"
        // is decidable, and the guard says the author's intent is exactly
        // "define it if nobody did". A define under any OTHER condition stays
        // unregistered — registering one from a branch that would not run is
        // the shape of bug this compiler has paid for before.
        foreach ($stmts as $stmt) {
            $this->registerGuardedDefines($stmt);
        }
        // Every other `define("N", v)` with a literal name (in a branch, used as an
        // expression, or inside a function / method body) gets a run-time cell:
        // the call stores into it and later bare / constant() / defined() reads see it.
        $this->registerRuntimeDefines($stmts);
        $this->registerClassAliases($stmts);
        $this->checkDeclTypeNames($stmts, $userStart);
        // Constants a dependency exports. AFTER the local scan and guarded, so a
        // program that defines the name itself keeps its own value — the same
        // precedence the imported-FUNCTION path uses, and the one that lets a
        // program shadow a library's default without renaming it.
        foreach ($this->externConstants as $xn => $xv) {
            if (isset($this->userConstants[$xn])) { continue; }
            $this->userConstants[$xn] = $xv;
        }
        // Same [0, $preludeCount) window the method loop below uses for
        // FunctionDef::$isPrelude — here it decides the LINKAGE of a class's
        // static-prop cells, which are registered inside buildClassDef.
        // Build classes PARENT-FIRST, not in source order. buildClassDef copies
        // the parent's slots to give the subclass the same field offsets, and it
        // can only do that if the parent is already in classTable — source order
        // used to be assumed. A composer app breaks that assumption immediately:
        // `src/App\GreetCommand` sorts before `vendor/symfony/…/Command`, so the
        // three probe commands were built with ZERO inherited slots and
        // allocated 16 bytes (header only) while every inherited Command method
        // wrote at +24…+136 — an out-of-bounds write on every command object,
        // which corrupted malloc's own metadata and crashed far from the cause.
        foreach ($this->classBuildOrder($stmts) as $clsIdx) {
            $stmt = $stmts[$clsIdx];
            $this->inPreludeClass = $clsIdx < $preludeCount;
            if ($stmt->kind === 'Class') {
                $decl = $stmt->decl;
                $dkind = $decl->kind ?? 'class';
                if ($dkind === 'enum') {
                    $this->buildEnumInto($decl, $module);
                    continue;
                }
                if ($dkind === 'trait') {
                    // `$decl` is untyped here ($stmt->decl); an inline
                    // `$decl->name` resolves the wrong offset and reads the
                    // `kind` slot ("trait") instead of the trait name. Read
                    // through a typed param so the trait registers under its
                    // real name (else `use Trait` never resolves). T5 pattern.
                    $this->traitTable[$this->declName($decl)] = $decl;
                    continue;
                }
                if ($dkind !== 'class') { continue; }
                $this->buildHoistedAncestors($decl, $module);
                $cd = $this->buildClassDef($decl, $this->stableClassId(\ltrim($this->declName($decl), '\\')));
                $cd->isPreludeClass = $this->inPreludeClass;
                $cd->isInternal = $this->inPreludeClass || $this->exportRuntimeTypes
                    || isset($this->runtimeClassNames[\ltrim($cd->name, '\\')]);
                if (isset($this->externClassMeta[$cd->name])) {
                    $this->applyExternMeta($cd, $this->externClassMeta[$cd->name]);
                }
                $this->classTable[$cd->name] = $cd;
                // A `#[TypeDef]` is a VALUE, not an object: it keeps a ClassDef so
                // its methods and its one property still resolve, but it goes to
                // the module's TypeDef table, never the class list — no class
                // descriptor, no drop fn, no instanceof arm, no var_dump case. At
                // runtime nothing is left of it but the scalar.
                if ($this->isTypeDef($cd->name)) {
                    $cd->typeDefRepr = $this->typeDefReprs[\ltrim($cd->name, '\\')];
                    $cd->typeDefProp = $this->typeDefProp($cd->name);
                    $module->typeDefs[$cd->name] = $cd;
                    continue;
                }
                $module->addClass($cd);
            }
        }

        foreach ($module->interfaceNames as $ifn => $_) {
            $ian = [];
            $iav = [];
            $this->collectInterfaceNames($ifn, $ian, $iav);
            $module->interfaceAncestors[$ifn] = \array_keys($ian);
        }
        $this->recordMethodReturnShapes($module);
        // Reify every `Box<float>` the program's docblocks bind. Runs HERE: the
        // origin classes (and their parents) now exist, and no body has been
        // lowered yet — so a spec class is already in the class table when a body
        // first mentions it, and `new Box()` can be pointed at it.
        $this->reifyPreScan($module);
        // Reification has consumed the only remaining Program metadata.
        $this->program = new Program([], "", [], []);

        // Compute the closed-world class set before synthesizing the fat walkers.
        // Dynamic class construction and unserialize remain conservative and keep all arms.
        // Built-in `stdClass`: a bag-only object (dynamic properties),
        // used by `(object)` casts and `json_decode`.
        if (!isset($this->classTable['stdClass'])) {
            $std = new ClassDef(
                name: 'stdClass',
                classId: $this->stableClassId('stdClass'),
                propertyNames: [],
                propertyTypes: [],
                methodNames: [],
                hasBag: true,
            );
            $std->isInternal = true;
            $this->classTable['stdClass'] = $std;
            $this->knownClassNames['stdClass'] = true;
            $module->addClass($std);
        }

        // Declarations first, then the class table's hoisted classes: every walker synthesized below (var_dump, print_r,
        // serialize, reflection, ...) is written from the class table, so a class hoisted out of a guarded `if` must be in it.
        // Pre-pass: capture every function's params so call sites can
        // fill defaults + reorder named args regardless of source order.
        foreach ($stmts as $stmt) {
            if ($stmt->kind === 'Function') {
                $fqn = $stmt->decl->name;
                $this->declareFn($fqn, $stmt->decl);
                $this->noteSourceFnAlias($fqn);
            }
        }

        // Inject bundled-stdlib signatures as declare-only externs. Skipped
        // when the program defines the name itself (the compiler's own source
        // ships the stdlib) or a codegen builtin handles it inline — in both
        // cases the user object is self-contained and stdlib.o is not linked.
        foreach ($this->emitterInlineNames() as $inl) { $module->countReadInlineNames[$inl] = true; }
        foreach ($this->externDecls as $extDecl) {
            $name = $extDecl->name;
            // A method of an imported class: the class import already declares
            // it, with the implicit `$this` in slot 0 that a plain function
            // signature has no way to reconstruct.
            if (isset($this->externMethodSyms[$name])) { continue; }
            if (isset($this->fnDecls[$name])) { continue; }
            // A codegen builtin's stdlib twin is still DECLARED — not
            // registered for direct calls (those stay inline, emitBuiltin is
            // asked first), but present so a call by RUNTIME NAME finds a
            // symbol: `self::VALIDATION_FUNCTIONS[$type]($value)` reached no
            // `is_string` and symfony OptionsResolver rejected every option.
            if ($this->isCodegenBuiltin($name)) {
                $req = 0;
                foreach ($extDecl->params as $bp) {
                    if (!($bp->default instanceof \Parser\Ast\Expr) && !$bp->variadic) { $req = $req + 1; }
                }
                $module->builtinTwinReq[$name] = $req;
                $module->builtinTwinTot[$name] = \count($extDecl->params);
                // The HINT, not a lowered Type: lowering a type hint registers
                // what it names, and this runs for every builtin twin in the
                // stdlib whether or not the program ever calls one by name.
                $module->builtinTwinRet[$name] = $extDecl->returnType ?? '';
                $hints = [];
                foreach ($extDecl->params as $bp) { $hints[] = \strtolower($bp->typeHint ?? ''); }
                $module->builtinTwinParams[$name] = $hints;
                foreach ($extDecl->params as $bi => $bp) {
                    if ($bp->nullRejectHint !== '') { $module->builtinTwinNullReject[$name][$bi] = [$bp->name, $bp->nullRejectHint]; }
                }
                foreach ($extDecl->params as $bp) {
                    if ($bp->byRef) { $module->builtinTwinRef[$name] = true; }
                }
                continue;
            }
            $this->declareFn($name, $extDecl);
            // Register the bare-name alias for a namespaced import, exactly as
            // the in-source pre-pass does, so an unqualified `strncmp()` in the
            // consumer resolves to the imported `Runtime\Libc\strncmp` instead
            // of mis-mangling to an undefined global `@manticore_strncmp`.
            $pos = \strrpos($name, '\\');
            if ($pos !== false && $pos >= 0) {
                $bare = \substr($name, $pos + 1);
                $this->fnAliasByBare[$bare] = isset($this->fnAliasByBare[$bare])
                    ? '' : $name;
            }
            $fn = $this->lowerFunctionSignature($extDecl);
            $fn->isExtern = true;
            $module->addFunction($fn);
            $this->externInjected = true;
        }

        // Fold polyfill-style declaration guards: expand a top-level `if
        // (compile-time predicate) { … }` into its live branch, so a declaration
        // it guards — `if (!function_exists('X')) { function X() {…} }` — hoists to
        // the top level when live, or is dropped when X already exists. Runs after
        // the stdlib externs are in `$fnDecls` (so function_exists sees native
        // functions) and only over the user portion (the prelude window stays put).
        if ($preludeCount < \count($stmts)) {
            $head = \array_slice($stmts, 0, $preludeCount);
            $this->foldingTopDecls = true;
            $written = \array_slice($stmts, $preludeCount);
            $tail = $this->flattenConstantIfs($written);
            $this->foldingTopDecls = false;
            $hoisted = $this->hoistNestedDecls($tail);
            // a conditional class is a library's export as any other
            foreach ($hoisted as $h) {
                if ($h->kind === 'Class') { $this->noteTypeDecl($module, $this->classStmtDecl($h)); }
            }
            $tail = \array_merge($tail, $hoisted);
            if (\Compile\Native\NativeLib::$building) { $this->requireNested($written, $tail); }
            $stmts = \array_merge($head, $tail);
            // Every hoisted class's DECL is registered by now; give them their
            // ClassDefs before anything lowers a method body against one.
            $this->buildHoistedClassDefs($module);
        }

        // Synthesize `__mir_dump_object` from the now-complete class table: a
        // class-aware var_dump for typed objects (the prelude's is_object branch
        // calls it). Generated HERE, not in the prelude (which is parsed before
        // any user class registers). Reuses instanceof narrowing + typed prop
        // access — clarity over strict PHP parity (public-style keys, `#1` id).
        if ($this->includeVarDump) {
            $dumpProg = \Parser\Parser::parseSource("<?php\n" . $this->dumpObjectSrc());
            foreach ($dumpProg->statements as $dstmt) {
                if ($dstmt->kind !== 'Function') { continue; }
                $this->declareFn($dstmt->decl->name, $dstmt->decl);
                $dfn = $this->lowerFunction($dstmt->decl);
                $dfn->isPrelude = true;
                $module->addFunction($dfn);
            }
        }

        // `(string)` on an object arriving through a CELL — same point and
        // pattern as __mir_dump_object, and for the same reason: the arms are
        // written from the now-complete class table.
        //
        // The shared @__manticore_tagged_to_str cannot do this itself: it is one
        // external body in the central core and knows no user class, so the
        // emitter branches on the object tag at the CALL SITE and lands here.
        $tsProg = \Parser\Parser::parseSource("<?php\n" . $this->objToStrSrc());
        foreach ($tsProg->statements as $tstmt) {
            if ($tstmt->kind !== 'Function') { continue; }
            $this->declareFn($tstmt->decl->name, $tstmt->decl);
            $tfn = $this->lowerFunction($tstmt->decl);
            $tfn->isPrelude = true;
            $tfn->moduleLocal = true;
            $module->addFunction($tfn);
        }
        $module->hasObjToStr = true;

        // The `jsonSerialize()` entries of the class descriptors — one helper
        // per class that has the method, reached by the json encoders through
        // the descriptor, never by name.
        $jsSrc = $this->jsonSerSrc();
        if ($jsSrc !== '') {
            $jsProg = \Parser\Parser::parseSource("<?php\n" . $jsSrc);
            foreach ($jsProg->statements as $jstmt) {
                if ($jstmt->kind !== 'Function') { continue; }
                $this->declareFn($jstmt->decl->name, $jstmt->decl);
                $jfn = $this->lowerFunction($jstmt->decl);
                $jfn->isPrelude = true;
                $module->addFunction($jfn);
            }
        }

        // class_uses(): trait use is erased by lowering, so the answer is written
        // out from the declarations, as the arms below are.
        if ($this->includeClassUses) {
            $cuProg = \Parser\Parser::parseSource("<?php\n" . $this->classUsesSrc());
            foreach ($cuProg->statements as $custmt) {
                if ($custmt->kind !== 'Function') { continue; }
                $this->declareFn($custmt->decl->name, $custmt->decl);
                $cufn = $this->lowerFunction($custmt->decl);
                $cufn->isPrelude = true;
                $module->addFunction($cufn);
            }
        }

        // print_r()'s object arm — same point and pattern as __mir_dump_object.
        if ($this->includePrintR) {
            $prProg = \Parser\Parser::parseSource("<?php\n" . $this->printRObjectSrc());
            foreach ($prProg->statements as $pstmt) {
                if ($pstmt->kind !== 'Function') { continue; }
                $this->declareFn($pstmt->decl->name, $pstmt->decl);
                $pfn = $this->lowerFunction($pstmt->decl);
                $pfn->isPrelude = true;
                $module->addFunction($pfn);
            }
        }

        // var_export()'s object arm — same point and pattern as
        // __mir_dump_object. It prints a `\C::__set_state(array(…))` literal; php
        // does NOT call that method from var_export, and neither does this.
        if ($this->includeVarExport) {
            $exProg = \Parser\Parser::parseSource("<?php\n" . $this->exportObjectSrc());
            foreach ($exProg->statements as $estmt) {
                if ($estmt->kind !== 'Function') { continue; }
                $this->declareFn($estmt->decl->name, $estmt->decl);
                $efn = $this->lowerFunction($estmt->decl);
                $efn->isPrelude = true;
                $module->addFunction($efn);
            }
        }

        // serialize()'s object arm — same point and pattern as __mir_dump_object,
        // written once the class table is complete (it asks whether any class
        // declares __serialize); the per-class writers are native IR.
        if ($this->includeSerialize) {
            $serProg = \Parser\Parser::parseSource("<?php\n" . $this->serObjectSrc());
            foreach ($serProg->statements as $sstmt) {
                if ($sstmt->kind !== 'Function') { continue; }
                $this->declareFn($sstmt->decl->name, $sstmt->decl);
                $sfn = $this->lowerFunction($sstmt->decl);
                $sfn->isPrelude = true;
                $module->addFunction($sfn);
            }
        }

        // unserialize()'s object arms — the reader's half of the above: an
        // allocator that skips __construct, a per-class slot filler, and the
        // enum spec -> case-singleton map.
        if ($this->includeUnserialize) {
            $unProg = \Parser\Parser::parseSource("<?php\n" . $this->unserSrc());
            foreach ($unProg->statements as $ustmt) {
                if ($ustmt->kind !== 'Function') { continue; }
                $this->declareFn($ustmt->decl->name, $ustmt->decl);
                $ufn = $this->lowerFunction($ustmt->decl);
                $ufn->isPrelude = true;
                $module->addFunction($ufn);
            }
        }

        if (\Parser\Parser::$sawNamedSpread) { $module->namedSpread = true; }
        // Reflection Ф2: an invoke trampoline per (user class, method) + ctor,
        // synthesized from the now-complete class table (same point + pattern as
        // __mir_dump_object). Gated on the program reflecting at all; a
        // non-reflecting program synthesizes none. Over-approximates the
        // reflectable set here (no ClassDef graph closure yet) — the emit gate
        // ({@see EmitLlvmRuntime::reflectWants}) prunes a non-reflectable class's
        // trampoline before clang, and dead-strip drops the rest.
        $fullRefl = $this->includeReflection;
        if ($fullRefl || $this->pdoSrc !== '') {
            // PDO and Reflection share the constructor-less allocator. PDO
            // object fetches need it even when the program does not use Reflection.
            $allocProg = \Parser\Parser::parseSource(
                "<?php\n" . $this->reflAllocSrc() . ($fullRefl ? $this->reflEnumMetaSrc() : ''));
            foreach ($allocProg->statements as $astmt) {
                if ($astmt->kind !== 'Function') { continue; }
                $this->declareFn($astmt->decl->name, $astmt->decl);
                $afn = $this->lowerFunction($astmt->decl);
                $afn->isPrelude = true;
                $module->addFunction($afn);
            }
        }
        if ($fullRefl || $this->includeClassRegistry) {
            \Compile\Mir\Passes\TrampolineSynth::$bindByName = $module->namedSpread;
            \Compile\Mir\Passes\TrampolineSynth::$ctorCall = $fullRefl;
            \Compile\Mir\Passes\TrampolineSynth::$byRefMethods = $fullRefl;
            \Compile\Mir\Passes\TrampolineSynth::$noCtor = false;
            // The parameter-default factories come first: a trampoline whose callee
            // can take its defaults explicitly calls them instead of carrying an arm
            // per arity ({@see TrampolineSynth::arms}). Declared now, lowered with
            // the other factories once the constant tables are complete (below).
            $defaultFactories = [];
            foreach ($this->synthParamDefaultFactories($module, !$fullRefl) as $decl) {
                $this->declareFn($decl->name, $decl);
                $this->pendingSynthFns[] = $decl;
                $defaultFactories[$decl->name] = true;
            }
            // A callee that counts its arguments must see the count it was called
            // with, which only an arm per arity passes. The parser records it per
            // method (MethodDecl::$countsArgs, from the body's tokens, lazy or not);
            // a trait method counts for the class it is mixed into, under its own
            // name and every alias.
            $countsArgs = [];
            foreach ($module->classes as $cd) {
                $cdecl = $this->classDecls[$cd->name] ?? null;
                if ($cdecl === null) { continue; }
                $lc = \strtolower(\ltrim($cd->name, '\\'));
                foreach ($cdecl->methods as $cm) {
                    if ($cm->countsArgs) { $countsArgs[$lc . '::' . \strtolower($cm->name)] = true; }
                }
                foreach ($this->usedTraitsFlat($cdecl) as $tn) {
                    $tdecl = $this->traitTable[\ltrim($tn, '\\')] ?? null;
                    if ($tdecl === null) { continue; }
                    foreach ($tdecl->methods as $tm) {
                        if ($tm->countsArgs) { $countsArgs[$lc . '::' . \strtolower($tm->name)] = true; }
                    }
                }
                foreach ($this->effectiveAdaptations($cdecl) as $ad) {
                    if ($ad->alias === '') { continue; }
                    $from = $ad->trait !== '' ? [$ad->trait] : $this->usedTraitsFlat($cdecl);
                    foreach ($from as $tn) {
                        $tdecl = $this->traitTable[\ltrim($tn, '\\')] ?? null;
                        if ($tdecl === null) { continue; }
                        foreach ($tdecl->methods as $tm) {
                            if ($tm->countsArgs && \strcasecmp($tm->name, $ad->method) === 0) {
                                $countsArgs[$lc . '::' . \strtolower($ad->alias)] = true;
                            }
                        }
                    }
                }
            }
            \Compile\Mir\Passes\TrampolineSynth::$defaultFactories = $defaultFactories;
            \Compile\Mir\Passes\TrampolineSynth::$countsArgs = $countsArgs;
            $trampSrc = '';
            foreach ($module->classes as $cd) {
                if (!$fullRefl) {
                    $trampSrc .= \Compile\Mir\Passes\TrampolineSynth::ctorSourceFor($cd);
                    continue;
                }
                $trampSrc .= \Compile\Mir\Passes\TrampolineSynth::sourceFor($cd);
                $trampSrc .= \Compile\Mir\Passes\ReflectSynth::sourceFor($cd);
            }
            if ($trampSrc !== '') {
                $this->lowerTrampTooFew($module);
                $trampProg = \Parser\Parser::parseSource("<?php\n" . $trampSrc);
                foreach ($trampProg->statements as $tstmt) {
                    if ($tstmt->kind !== 'Function') { continue; }
                    $this->declareFn($tstmt->decl->name, $tstmt->decl);
                    $module->addFunction($this->lowerFunction($tstmt->decl));
                }
            }
            // Ф4: attribute-argument + newInstance factories, built as AST
            // directly (reusing the attribute's own arg Expr subtrees) so array /
            // enum-case / const args lower for free. rmeta references them by the
            // ReflectSynth naming.
            // ⚠ REGISTERED here, LOWERED after the constant tables are complete
            // (see `$this->pendingSynthFns` below). A synthesized body may name
            // a GLOBAL constant — an attribute argument `#[Foo(BAR)]`, and every
            // defaulted parameter `= DEFAULT_LABEL` — and `$userConstants` is
            // not filled until the `define()` / `const` scan further down. Lowered
            // here, those resolved through the undefined-constant throw and the
            // factory raised `Undefined constant "DEFAULT_LABEL"` at runtime.
            // The declaration still has to be registered NOW: the params pre-pass
            // right below reads `$this->fnDecls`.
            if ($fullRefl) {
                foreach ($this->synthAttrFactories($module) as $decl) {
                    $this->declareFn($decl->name, $decl);
                    $this->pendingSynthFns[] = $decl;
                }
            }
            // Ф5: a class-constants factory per class with any constant, built as
            // AST that references each constant by `\C::NAME` — reusing the
            // existing class-const resolution (self:: / inherited all resolve).
            if ($fullRefl) {
                foreach ($this->synthConstFactories($module) as $decl) {
                    $this->declareFn($decl->name, $decl);
                    $this->pendingSynthFns[] = $decl;
                }
            }
            foreach ($this->synthIfaceFactories($module) as $decl) {
                $this->declareFn($decl->name, $decl);
                $this->pendingSynthFns[] = $decl;
            }
            if ($fullRefl) {
                foreach ($this->synthFileFactories($module) as $decl) {
                    $this->declareFn($decl->name, $decl);
                    $this->pendingSynthFns[] = $decl;
                }
            }
            if ($this->includeDocFactories) {
                foreach ($this->synthDocFactories($module) as $decl) {
                    $this->declareFn($decl->name, $decl);
                    $this->pendingSynthFns[] = $decl;
                }
            }
        }

        // The synthesized reflection factories, lowered now that every constant
        // a body of theirs might name is known — see the registration above.
        foreach ($this->pendingSynthFns as $decl) {
            $module->addFunction($this->lowerFunction($decl));
        }
        $this->pendingSynthFns = [];

        $mainStmts = [];
        /** @var string[] $mainGuards early-exit guards of earlier top-level statements, up to the next label */
        $mainGuards = [];
        $mainDead = false;
        $mainFile = '';
        $stmtIdx = 0;
        $measureLower = \Compile\Stats::$on;
        $lowerFnNs = 0;
        $lowerClassNs = 0;
        $lowerMainNs = 0;
        $lowerFnCount = 0;
        $lowerClassCount = 0;
        $lowerMainCount = 0;
        /** @var array<string, bool> $loweredFns */
        $loweredFns = [];
        foreach ($stmts as $stmt) {
            // Statements [0, $preludeCount) are the built-in Throwable /
            // Exception hierarchy; flag the functions they emit so
            // `dump-mir` can hide them by default (golden snapshots stay
            // focused on user code, not boilerplate).
            $isPrelude = $stmtIdx < $preludeCount;
            $this->lowerInPrelude = $isPrelude;
            $this->currentLowerFile = $stmt->span->file;
            $stmtIdx = $stmtIdx + 1;
            // FunctionStmt wraps FunctionDecl in `$decl`; the kind
            // discriminant is 'Function' (mirrors how ClassStmt
            // discriminates as 'Class').
            if ($stmt->kind === 'Function') {
                // the prelude may be shadowed by a later unit, so each side is checked on its own
                $once = ($isPrelude ? 'p:' : 'u:') . \strtolower(\ltrim($stmt->decl->name, '\\'));
                if (isset($loweredFns[$once])) {
                    // native: the stdlib unit's body comes first and a program's twin of it (`src/` itself) loses
                    if (!isset(self::$internalFns['f:' . \strtolower(\ltrim($stmt->decl->name, '\\'))])) {
                        $this->declFail('Cannot redeclare function ' . \ltrim($stmt->decl->name, '\\') . '()', $stmt->decl->span);
                    }
                    continue;
                }
                $loweredFns[$once] = true;
                $lowerStart = $measureLower ? \Compile\Stats::now() : 0;
                try {
                    $fn = $this->lowerFunction($stmt->decl);
                } catch (\Throwable $e) {
                    if ($this->diags === null) { throw $e; }
                    $this->recoverLowering($e, 'function ' . $stmt->decl->name, $stmt->decl->span);
                    continue;
                }
                if ($measureLower) { $lowerFnNs += \Compile\Stats::now() - $lowerStart; }
                $lowerFnCount = $lowerFnCount + 1;
                if ($isPrelude) { $fn->isPrelude = true; }
                elseif (!$this->exportRuntimeTypes) {
                    $un = \ltrim($stmt->decl->name, '\\');
                    if (\strncmp($un, '__mc_', 5) !== 0 && \strncmp($un, '__mir_', 6) !== 0 && !isset(self::$internalFns['f:' . \strtolower($un)])) {
                        $this->userFnNames[\strtolower($un)] = true;
                    }
                }
                $module->addFunction($fn);
                continue;
            }
            if ($stmt->kind === 'Class') {
                $dk = $stmt->decl->kind ?? 'class';
                $xname = $this->classDeclName($stmt->decl);
                if (isset($this->externClassMeta[$xname])) {
                    // Imported: declare the symbols, emit no body.
                    if ($dk === 'class' || $dk === 'enum') {
                        $this->lowerExternClassMethods($stmt->decl, $module,
                            $this->externClassMeta[$xname]);
                    }
                    continue;
                }
                if ($dk === 'class' || $dk === 'enum') {
                    $lowerStart = $measureLower ? \Compile\Stats::now() : 0;
                    $before = \count($module->functions);
                    try {
                        $this->lowerClassMethods($stmt->decl, $module);
                    } catch (\Throwable $e) {
                        if ($this->diags === null) { throw $e; }
                        $this->recoverLowering($e, 'class ' . $stmt->decl->name, $stmt->decl->span);
                    }
                    if ($measureLower) { $lowerClassNs += \Compile\Stats::now() - $lowerStart; }
                    $lowerClassCount = $lowerClassCount + 1;
                    $this->releaseLoweredMethodBodies($stmt->decl);
                    $this->releaseConsumedTraitBodies($stmt->decl);
                    $this->releaseLoweredClassMetadata($stmt->decl);
                    if ($isPrelude) {
                        $after = \count($module->functions);
                        for ($k = $before; $k < $after; $k = $k + 1) {
                            $module->functions[$k]->isPrelude = true;
                        }
                    }
                }
                continue;
            }
            if ($stmt->kind === 'Interface'
                || $stmt->kind === 'Trait'
                || $stmt->kind === 'Use'
                || $stmt->kind === 'UseDecl'
                || $stmt->kind === 'Namespace') {
                continue;
            }
            // A top-level statement has no class scope — reset it (a preceding
            // class lowering left `currentLowerClass` set, which would make a
            // top-level closure reading `$this` capture a non-existent local
            // instead of a late-bound placeholder).
            $this->currentLowerClass = '';
            $this->currentLowerFn = '';
            $this->currentFnSym = '';
            $this->guardStack = $mainGuards;
            $this->guardLocals = [];
            $this->currentLowerFnHasThis = false;
        $this->currentTypeParams = [];
            // …nor parameters: a preceding function's by-ref names would
            // suppress a top-level out-argument's init.
            $this->currentRefParamNames = [];
            $lowerStart = $measureLower ? \Compile\Stats::now() : 0;
            $this->lowerInMain = true;
            if ($stmt->span->file !== '') { $module->loweringFile = $stmt->span->file; $mainFile = $stmt->span->file; }
            // `if (!extension_loaded('x')) { return; }` guards the rest of the file (an include's `return` is a
            // jump to its end label, where the guard stops); an `exit` guards the rest of the program. After an
            // unconditional terminator (a folded guard) nothing runs up to the next label, as in a block.
            if ($stmt->kind === 'Label') { $mainGuards = []; $this->guardStack = []; $mainDead = false; }
            if ($mainDead) { $this->lowerInMain = false; continue; }
            $eg = $stmt->kind === 'If' && !$isPrelude ? $this->earlyExitGuard($stmt) : '';
            try {
                $lowered = $this->lowerStmt($stmt);
                $mainStmts[] = $lowered;
                if ($eg !== '') { $mainGuards[] = $eg; }
                if (!$isPrelude && $this->nodeAlwaysTerminates($lowered)) { $mainDead = true; }
            } catch (\Throwable $e) {
                if ($this->diags === null) { throw $e; }
                $this->recoverLowering($e, 'statement', $stmt->span);
                continue;
            }
            $this->lowerInMain = false;
            if ($measureLower) { $lowerMainNs += \Compile\Stats::now() - $lowerStart; }
            $lowerMainCount = $lowerMainCount + 1;
        }
        if ($measureLower) {
            \Compile\Stats::bump('lower.functions_ms', \intdiv($lowerFnNs, 1000000));
            \Compile\Stats::bump('lower.functions_count', $lowerFnCount);
            \Compile\Stats::bump('lower.class_methods_ms', \intdiv($lowerClassNs, 1000000));
            \Compile\Stats::bump('lower.class_count', $lowerClassCount);
            \Compile\Stats::bump('lower.main_stmts_ms', \intdiv($lowerMainNs, 1000000));
            \Compile\Stats::bump('lower.main_stmts_count', $lowerMainCount);
            \Compile\Stats::line('lower breakdown: functions=' . (string)\intdiv($lowerFnNs, 1000000)
                . 'ms/' . (string)$lowerFnCount . ', classes=' . (string)\intdiv($lowerClassNs, 1000000)
                . 'ms/' . (string)$lowerClassCount . ', main=' . (string)\intdiv($lowerMainNs, 1000000)
                . 'ms/' . (string)$lowerMainCount);
        }
        // Bodies for the reified classes. Last: a body can itself bind a new
        // specialization (`@var Box<int>` inside a method), and the drain loops.
        $this->lowerReifiedMethods($module);
        // Now that every body exists, a PROPERTY holding a bound container can be
        // typed as the specialization — decided from the stores the module really
        // contains. {@see LowerReify::reifyProperties}
        $this->reifyProperties($module);
        // The class table is now complete, so descendant sets are known —
        // materialise the late-static-binding specialisations.
        $this->emitLsbSpecializations($module);
        $this->releaseAllTraitBodies();
        // `constant($name)` / `defined($name)` with a computed name: a table of
        // every constant the program SPELLS in a string literal — the only
        // names a computed one can be (the rule the by-name call arms follow).
        // Before the class metadata goes: an arm names `\Foo::BAR`.
        if ($this->sawDynConstant) {
            $dcProg = \Parser\Parser::parseSource("<?php\n" . $this->dynConstantSrc($module, $mainStmts));
            foreach ($dcProg->statements as $dstmt) {
                if ($dstmt->kind !== 'Function') { continue; }
                $this->declareFn($dstmt->decl->name, $dstmt->decl);
                $dfn = $this->lowerFunction($dstmt->decl);
                $dfn->isPrelude = true;
                $module->addFunction($dfn);
            }
        }
        // `$GLOBALS[$name]` with a computed name: the by-name table over every
        // global cell. Before injectGlobalDecls, which binds those cells.
        if ($this->sawDynGlobals) {
            $dgProg = \Parser\Parser::parseSource("<?php\n" . $this->dynGlobalsSrc($module));
            foreach ($dgProg->statements as $dstmt) {
                if ($dstmt->kind !== 'Function') { continue; }
                $this->declareFn($dstmt->decl->name, $dstmt->decl);
                $dfn = $this->lowerFunction($dstmt->decl);
                $dfn->isPrelude = true;
                $module->addFunction($dfn);
            }
        }
        // ReflectionConstant's lookup: the prelude class always calls it, the rows exist when the program names the class.
        if ($this->includeReflection) {
            // reflecting a `#[\Deprecated]` constant is not a use of it
            $deprecated = $this->deprecatedConsts;
            $this->deprecatedConsts = [];
            $rcProg = \Parser\Parser::parseSource("<?php\n" . $this->reflConstantSrc($module, $mainStmts));
            foreach ($rcProg->statements as $dstmt) {
                if ($dstmt->kind !== 'Function') { continue; }
                $this->declareFn($dstmt->decl->name, $dstmt->decl);
                $dfn = $this->lowerFunction($dstmt->decl);
                // strong, not linkonce: another module may carry the empty prelude body
                $this->replaceFunction($module, $dfn);
            }
            $this->deprecatedConsts = $deprecated;
        }
        $this->releaseAllClassMetadata($module);
        $mainStmts = $this->injectCliSuperglobals($mainStmts);
        $mainStmts = $this->injectGlobalDecls($mainStmts);
        // A lazy include unit (Main.php `__mc_unit_N`) is a file's top level run at its
        // `require`: its variables live in the global scope, like `__main`'s.
        foreach ($module->functions as $ufn) {
            if (!\str_starts_with($ufn->name, '__mc_unit_')) { continue; }
            $ufn->body = new Block($this->injectGlobalDecls($ufn->body->stmts), $ufn->body->type);
        }
        // A `foreach` whose loop variable is a global writes it through the
        // module cell ({@see rebindGlobalForeachVars}).
        /** @var array<string, bool> $mainGlobals */
        $mainGlobals = [];
        foreach ($module->globalVarNames as $gname) { $mainGlobals[$gname] = true; }
        foreach ($module->functions as $gfn) {
            /** @var array<string, bool> $fnGlobals */
            $fnGlobals = \str_starts_with($gfn->name, '__mc_unit_') ? $mainGlobals : [];
            $this->collectGlobalDeclNames($gfn->body, $fnGlobals);
            if ($fnGlobals !== []) { $this->rebindGlobalForeachVars($gfn->body, $fnGlobals); }
        }
        foreach ($mainStmts as $ms) { $this->rebindGlobalForeachVars($ms, $mainGlobals); }
        $mainStmts = $this->injectShutdownDrain($mainStmts);
        $mainBody = new Block($mainStmts, Type::void());
        $module->loweringFile = $mainFile;
        $module->addFunction(new FunctionDef(
            name: '__main',
            params: [],
            returnType: Type::int_(),
            body: $mainBody,
        ));
        // Last: the superglobal binding scans EVERY function body (including
        // __main and the closures), so it needs the complete function list.
        $this->injectSuperglobals($module);
        // Ф5 ReflectionFunction: NOW that every body is lowered, scan for
        // `new ReflectionFunction('f')` targets and synthesize an invoke
        // trampoline per invokable one (the metadata row + registry are emitted
        // from Module::$reflFnMeta). Deferred to here because the scan reads the
        // lowered MIR bodies, which the early class-synthesis block predates.
        if ($this->includeReflection) {
            $this->collectReflFnNames($module);
            if (!$this->reflFnDynamic) { $module->reflClosureMeta = []; }
            $module->reflClosureWanted = $this->reflFnDynamic;
            $fi = 0;
            foreach ($this->closureReflFactories as $fd) {
                $scope = $this->closureReflFactoryScope[$fi];
                $fi = $fi + 1;
                if (!$this->reflFnDynamic) { continue; }
                $this->declareFn($fd->name, $fd);
                $prevCls = $this->currentLowerClass;
                $this->currentLowerClass = $scope;
                $module->addFunction($this->lowerFunction($fd));
                $this->currentLowerClass = $prevCls;
            }
            $this->closureReflFactories = [];
            $this->closureReflFactoryScope = [];
            // A reflected free function's parameter defaults, one nullary factory
            // each — the same shape and naming a method's carry.
            foreach ($module->reflFnMeta as $rfn => $_rmm) {
                $rdecl = $this->fnDecls[$rfn] ?? null;
                if ($rdecl === null) { continue; }
                $rpi = -1;
                foreach ($rdecl->params as $rp) {
                    $rpi = $rpi + 1;
                    if ($rp->default === null) { continue; }
                    $rbody = new \Parser\Ast\Block([
                        \Parser\Ast\Stmt::return_(
                            \Parser\Ast\Expr::call('__mir_to_cell', [$rp->default], $rp->default->span),
                            $rp->default->span),
                    ]);
                    $rfd = new \Parser\Ast\FunctionDecl(
                        \Compile\Mir\Passes\ReflectSynth::paramDefaultFn('', $rfn, $rpi),
                        [], 'mixed', $rbody, $rp->default->span);
                    $this->declareFn($rfd->name, $rfd);
                    $module->addFunction($this->lowerFunction($rfd));
                }
            }
            \Compile\Mir\Passes\TrampolineSynth::$bindByName = $module->namedSpread;
            $fnTrampSrc = '';
            foreach ($module->reflFnMeta as $fn => $mm) {
                $variadic = false; $byRef = false;
                foreach ($mm->params as $p) {
                    if ($p->variadic) { $variadic = true; }
                    if ($p->byRef) { $byRef = true; }
                }
                if ($byRef) { continue; }
                $void = \strtolower($mm->returnType) === 'void';
                // a function that counts its arguments takes the pack as one spread: the call pushes the count and the surplus
                $counts = ($this->fnDecls[$fn] ?? null)?->countsArgs ?? false;
                $fnTrampSrc .= \Compile\Mir\Passes\TrampolineSynth::functionTramp(
                    $fn, $mm->requiredParams(), \count($mm->params), $void, $variadic || $counts);
            }
            if ($fnTrampSrc !== '') {
                $this->lowerTrampTooFew($module);
                $prog = \Parser\Parser::parseSource("<?php\n" . $fnTrampSrc);
                foreach ($prog->statements as $s) {
                    if ($s->kind !== 'Function') { continue; }
                    $this->declareFn($s->decl->name, $s->decl);
                    $module->addFunction($this->lowerFunction($s->decl));
                }
            }
        }
        if ($this->sawDynFnExists) {
            $module->knownFnNames = $this->collectKnownFnNames();
        }
        if ($this->sawGetDefinedFns) {
            $dfProg = \Parser\Parser::parseSource("<?php\n" . $this->definedFunctionsSource());
            foreach ($dfProg->statements as $dfs) {
                if ($dfs->kind !== 'Function') { continue; }
                $this->declareFn($dfs->decl->name, $dfs->decl);
                $module->addFunction($this->lowerFunction($dfs->decl));
            }
        }
        foreach ($module->functions as $cfn) { $this->collectCallableArrayMethods($cfn->body, $module); }
        foreach ($module->functions as $cfn) { $this->collectCallableStaticStrings($cfn->body, $module); }
        // A static-prop default (VarDumper's `$defaultCasters` map of
        // `['C', 'm']`) is a callable-array literal no function body spells.
        foreach ($module->globalDefaults as $gd) { $this->collectCallableArrayMethods($gd, $module); }
        $this->synthStaticCallable($module);
        if ($this->needsClosureFrom) {
            $prog = \Parser\Parser::parseSource("<?php\n" . $this->closureFromSource($module));
            foreach ($prog->statements as $cfs) {
                if ($cfs->kind !== 'Function') { continue; }
                $this->declareFn($cfs->decl->name, $cfs->decl);
                $module->addFunction($this->lowerFunction($cfs->decl));
            }
        }
        $hasDynamicMethodInvoke = $this->runtimeNamedCallable || $this->moduleHasDynamicMethodInvoke($module);
        $module->callableArrayAnyName = $this->runtimeNamedCallable;
        $module->needsDynamicMethodMeta = $hasDynamicMethodInvoke;
        if ($hasDynamicMethodInvoke) {
            // Keep the complete slow spread dispatcher in one compiler-owned
            // function. Dynamic callers can try the lightweight table first;
            // this helper is the semantic fallback for unsupported names and
            // keeps its strcmp/method-call arms out of generator resume bodies.
            $dynamicMethodNames = [];
            $unsupportedDynamicNames = [];
            foreach ($module->classes as $cd) {
                if ($cd->isStruct || $cd->isPreludeClass) { continue; }
                foreach ($cd->methodNames as $mn => $_) {
                    if ($mn === '__construct' || $mn === '__call') { continue; }
                    $dynamicMethodNames[$mn] = true;
                    if (!isset($cd->methodMeta[$mn])) {
                        $unsupportedDynamicNames[$mn] = true;
                    }
                }
                foreach ($cd->methodMeta as $mn => $mm) {
                    // The helper is a free function and must not make a
                    // non-public call legal. Unknown metadata also fails closed
                    // below when a name cannot be proven public and fixed-shape.
                    if ($mm->visibility !== 'public') {
                        $unsupportedDynamicNames[$mn] = true;
                        continue;
                    }
                    foreach ($mm->params as $param) {
                        if ($param->byRef || $param->variadic) {
                            $unsupportedDynamicNames[$mn] = true;
                            break;
                        }
                    }
                }
            }
            // Synthesize only the method names safe for `...$a`. The decision to
            // use this helper is made again at each dynamic call site from its own
            // candidate set; a site containing any unsupported name stays inline.
            $safeDynamicMethodNames = [];
            if (\Compile\Stats::$on) {
                \Compile\Stats::bump('dynamic.fallback.global_names', \count($dynamicMethodNames));
                \Compile\Stats::bump('dynamic.fallback.global_unsupported', \count($unsupportedDynamicNames));
            }
            foreach ($dynamicMethodNames as $mn => $_) {
                if (!isset($unsupportedDynamicNames[$mn])) {
                    $safeDynamicMethodNames[$mn] = true;
                }
            }
            // The helper contains only by-value/non-variadic names. It is
            // emitted once as a staged body, so its size no longer multiplies
            // into every dynamic caller; do not use the old module-wide count
            // veto to disable extraction for a large but closed safe subset.
            if ($safeDynamicMethodNames !== []) {
                if (\Compile\Stats::$on) {
                    \Compile\Stats::bump('dynamic.fallback.global_safe', \count($safeDynamicMethodNames));
                    \Compile\Stats::bump('dynamic.fallback.synthesized', 1);
                }
                /** @var array<string, string[]> $tableless */
                $tableless = [];
                foreach ($module->classes as $cd) {
                    if (!$cd->isStruct && !$cd->isPreludeClass) { continue; }
                    $tableless[$cd->name] = \array_map('strval', \array_keys($cd->methodNames));
                }
                $fallbackSrc = \Compile\Mir\Passes\TrampolineSynth::spreadFallbackSource($safeDynamicMethodNames, $tableless);
                $fallbackProg = \Parser\Parser::parseSource("<?php\n" . $fallbackSrc);
                foreach ($fallbackProg->statements as $fstmt) {
                    if ($fstmt->kind !== 'Function') { continue; }
                    $this->declareFn($fstmt->decl->name, $fstmt->decl);
                    $module->addFunction($this->lowerFunction($fstmt->decl));
                }
            }
            if (\Compile\Stats::$on && $safeDynamicMethodNames === []) {
                \Compile\Stats::bump('dynamic.fallback.synthesized', 0);
            }
            // Reflection-enabled modules already synthesized these class
            // trampolines in the earlier reflection block. Re-entering sourceFor
            // here would define every constructor/method twice. Non-reflection
            // modules still need the dynamic ABI trampolines here.
            if (!$this->includeReflection) {
                // (the class registry synthesized the constructor trampolines above)
                \Compile\Mir\Passes\TrampolineSynth::$noCtor = $this->includeClassRegistry;
                \Compile\Mir\Passes\TrampolineSynth::$bindByName = $module->namedSpread;
                \Compile\Mir\Passes\TrampolineSynth::$ctorCall = false;
                \Compile\Mir\Passes\TrampolineSynth::$byRefMethods = false;
                // No default factories outside reflection: every trampoline keeps its arms.
                \Compile\Mir\Passes\TrampolineSynth::$defaultFactories = [];
                $dynamicTrampSrc = '';
                foreach ($module->classes as $cd) {
                    $dynamicTrampSrc .= \Compile\Mir\Passes\TrampolineSynth::sourceFor($cd);
                }
                if ($dynamicTrampSrc !== '') {
                    $this->lowerTrampTooFew($module);
                    $dynamicTrampProg = \Parser\Parser::parseSource("<?php\n" . $dynamicTrampSrc);
                    foreach ($dynamicTrampProg->statements as $dstmt) {
                        if ($dstmt->kind !== 'Function') { continue; }
                        $this->declareFn($dstmt->decl->name, $dstmt->decl);
                        $module->addFunction($this->lowerFunction($dstmt->decl));
                    }
                }
            }
            // The Error `__mc_dyn_method_dispatch` throws for a method the call
            // site may not see, or one that does not exist.
            $errProg = \Parser\Parser::parseSource("<?php\n"
                . \Compile\Mir\Passes\TrampolineSynth::dynMethodErrorSource());
            foreach ($errProg->statements as $estmt) {
                if ($estmt->kind !== 'Function') { continue; }
                $this->declareFn($estmt->decl->name, $estmt->decl);
                $module->addFunction($this->lowerFunction($estmt->decl));
            }
        }
        if ($this->emitLibrary || $this->exportRuntimeTypes) {
            $this->recordExportConstants($module, $this->emitLibrary);
        }
        // `#[Overload('f')]` — source and imported alike; ResolveOverloads
        // retargets fitting calls to `f` once argument types are known.
        foreach ($module->functions as $fd) {
            $odecl = $this->fnDecls[$fd->name] ?? null;
            if ($odecl !== null) { $fd->overloadOf = $this->overloadTarget($this->fnDeclAttrs($odecl)); }
        }
        if ($this->sawExtract) {
            ExtractScope::expand($module);
        }
        $this->bindRefTakenForeachVars($module);
        foreach ($module->functions as $fd) { self::quietWriteFetches($fd->body); }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    /**
     * A by-ref `foreach` whose value variable a reference is taken to ANYWHERE in
     * the function (`[&$v]`, `$w = &$v`, `$out[$k] = &$v`, before or after the
     * loop) binds `$v = &$xs[$k]` per iteration ({@see foreachBindRef}), as php
     * does. The copy-and-write-back form handed every such reference the loop's
     * one copy, and a boxed `$v` wrote its box ADDRESS back into the element.
     * So does every loop over a local whose element references are observable
     * after it ({@see \Compile\Mir\ForeachRefScope}, issue #720).
     */
    private function bindRefTakenForeachVars(Module $module): void
    {
        foreach ($module->functions as $fd) {
            if ($fd->yieldsByRef && \Manticore\CompileArgs::$backend === 'native') { $this->yieldRefs($fd); }
            /** @var array<string, true> $taken */
            $taken = [];
            self::collectRefTakenNames($fd->body, $taken);
            $this->rebindRefTakenForeach($fd->body, $taken, $fd);
        }
    }

    /**
     * A by-ref generator yields a REF cell of the variable, element or property it names (anything else, its value). A
     * by-value `foreach` whose value or key is yielded so binds a name of its own and assigns: the consumer writes the
     * variable through the reference, so it is a cell, never the raw element.
     */
    private function yieldRefs(\Compile\Mir\FunctionDef $fd): void
    {
        /** @var array<string, true> $names */
        $names = [];
        $this->wrapYields($fd->body, $names);
        if ($names !== []) { $this->assignYieldedForeachVars($fd->body, $names); }
    }

    /** @param array<string, true> $names the locals yielded by reference */
    private function wrapYields(Node $n, array &$names): void
    {
        foreach (Walk::children($n) as $c) { $this->wrapYields($c, $names); }
        if (!($n instanceof \Compile\Mir\Yield_) || $n->value === null) { return; }
        $v = $n->value;
        if ($v instanceof LoadLocal) {
            if ($v->name === 'this' || \str_starts_with($v->name, '__yf_')) { return; }
            $names[$v->name] = true;
        } elseif (!($v instanceof ArrayAccess_) && !($v instanceof \Compile\Mir\PropertyAccess_) && !($v instanceof \Compile\Mir\StaticProp_)) {
            return;
        }
        $n->value = new \Compile\Mir\RefCell_($v, Type::cell());
        $this->module->hasRefCells = true;
    }

    /** @param array<string, true> $names */
    private function assignYieldedForeachVars(Node $n, array $names): void
    {
        foreach (Walk::children($n) as $c) { $this->assignYieldedForeachVars($c, $names); }
        if (!($n instanceof \Compile\Mir\Foreach_) || $n->byRef) { return; }
        /** @var Node[] $binds */
        $binds = [];
        if (isset($names[$n->valueVar])) {
            $t = '__yr_v' . (string)$this->destrCounter;
            $binds[] = new StoreLocal($n->valueVar, new LoadLocal($t, Type::unknown()), Type::unknown());
            $n->valueVar = $t;
        }
        if ($n->keyVar !== null && isset($names[$n->keyVar])) {
            $t = '__yr_k' . (string)$this->destrCounter;
            $binds[] = new StoreLocal($n->keyVar, new LoadLocal($t, Type::unknown()), Type::unknown());
            $n->keyVar = $t;
        }
        if ($binds === []) { return; }
        $this->destrCounter = $this->destrCounter + 1;
        $n->body->stmts = \array_merge($binds, $n->body->stmts);
    }

    /**
     * php fetches the base of a write for WRITING: `$a['x'][] = 1`, `unset($a['x']['y'])`,
     * `$r = &$a['x']`, `foreach ($a['x'] as &$v)` create or skip a missing key without a
     * warning, so their element reads down the base spine do not raise
     * ({@see ArrayAccess_::$missThrows}). The written key itself is no read either.
     */
    private static function quietWriteFetches(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STORE_ELEMENT) {
            self::quietSpine(Walk::children($n)[0]);
        } elseif ($k === Node::KIND_UNSET || $k === Node::KIND_REF_ADDR) {
            foreach (Walk::children($n) as $t) { self::quietSpine($t); }
        } elseif ($k === Node::KIND_FOREACH && self::asForeachNode($n)->byRef) {
            self::quietSpine(self::asForeachNode($n)->array);
        }
        foreach (Walk::children($n) as $c) { self::quietWriteFetches($c); }
    }

    private static function quietSpine(Node $n): void
    {
        $b = $n;
        while (true) {
            if ($b->kind === Node::KIND_ARRAY_ACCESS) {
                self::asArrayAccessNode($b)->missThrows = false;
                $b = self::asArrayAccessNode($b)->array;
                continue;
            }
            if ($b->kind === Node::KIND_PROPERTY_ACCESS) { $b = Walk::children($b)[0]; continue; }
            break;
        }
    }

    private static function asArrayAccessNode(Node $n): ArrayAccess_ { return $n; }
    private static function asPropertyAccessNode(Node $n): \Compile\Mir\PropertyAccess_ { return $n; }
    private static function asDynPropNode(Node $n): \Compile\Mir\DynProp_ { return $n; }

    /** @param array<string, true> $out */
    private static function collectRefTakenNames(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_REF_ALIAS) {
            $ra = self::asRefAliasNode($n);
            $out[$ra->target] = true;
            $out[$ra->source] = true;
            return;
        }
        if ($n->kind === Node::KIND_REF_CELL) {
            $src = Walk::children($n)[0];
            if ($src->kind === Node::KIND_LOAD_LOCAL) { $out[self::asLoadLocalNode($src)->name] = true; }
        }
        foreach (Walk::children($n) as $c) { self::collectRefTakenNames($c, $out); }
    }

    /** @param array<string, true> $taken */
    private function rebindRefTakenForeach(Node $n, array $taken, \Compile\Mir\FunctionDef $fd): void
    {
        if ($n->kind === Node::KIND_BLOCK) {
            $b = self::asBlockNode($n);
            $b->stmts = $this->rebindRefTakenList($b->stmts, $taken, $fd);
            return;
        }
        if ($n instanceof \Compile\Mir\TryCatch_) {
            $n->tryBody = $this->rebindRefTakenList($n->tryBody, $taken, $fd);
            foreach ($n->catches as $c) { $c->body = $this->rebindRefTakenList($c->body, $taken, $fd); }
            $n->finallyBody = $this->rebindRefTakenList($n->finallyBody, $taken, $fd);
            return;
        }
        if ($n instanceof \Compile\Mir\Switch_) {
            // an arm's body is a statement list, not a Block
            $this->rebindRefTakenForeach($n->subject, $taken, $fd);
            foreach ($n->arms as $arm) {
                if ($arm->value !== null) { $this->rebindRefTakenForeach($arm->value, $taken, $fd); }
                $arm->body = $this->rebindRefTakenList($arm->body, $taken, $fd);
            }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->rebindRefTakenForeach($c, $taken, $fd); }
    }

    /**
     * @param Node[] $stmts
     * @param array<string, true> $taken
     * @return Node[]
     */
    private function rebindRefTakenList(array $stmts, array $taken, \Compile\Mir\FunctionDef $fd): array
    {
        $cnt = \count($stmts);
        for ($i = 0; $i < $cnt; $i++) {
            $s = $stmts[$i];
            if ($s->kind === Node::KIND_FOREACH) {
                $fe = self::asForeachNode($s);
                if ($fe->byRef && !$fe->bindRef && $fe->genSlotBase < 0 && (isset($taken[$fe->valueVar])
                    || ($fe->array->kind === Node::KIND_LOAD_LOCAL && !\Compile\Mir\ForeachRefScope::scoped($fe, $fd))
                    // a property / element / static property subject is never scoped (its elements may stay
                    // references): bound per element too
                    || $fe->array->kind === Node::KIND_PROPERTY_ACCESS || $fe->array->kind === Node::KIND_ARRAY_ACCESS
                    || $fe->array->kind === Node::KIND_STATIC_PROP
                    // a reference to a computed property: its elements are seen through the property
                    || ($fe->array->kind === Node::KIND_LOAD_LOCAL
                        && \str_starts_with(self::asLoadLocalNode($fe->array)->name, self::FE_DYN_REF_PREFIX))
                    // any other subject is a temporary (`[1, 2]`, `$b = $a`): natively bound per element over a local
                    // holding it (a new object goes through its iterator); LLVM's write-back form reaches nothing but the
                    // temporary
                    || ($fe->array->kind !== Node::KIND_LOAD_LOCAL && $fe->array->kind !== Node::KIND_NEW_OBJ && \Manticore\CompileArgs::$backend === 'native'))) {
                    $stmts[$i] = $this->foreachBindRef($fe->array, $fe->keyVar, $fe->valueVar, $fe->body);
                }
            }
            $this->rebindRefTakenForeach($stmts[$i], $taken, $fd);
        }
        return $stmts;
    }

    private static function asRefAliasNode(Node $n): \Compile\Mir\RefAlias_ { return $n; }
    private static function asLoadLocalNode(Node $n): LoadLocal { return $n; }
    private static function asBlockNode(Node $n): Block { return $n; }
    private static function asForeachNode(Node $n): \Compile\Mir\Foreach_ { return $n; }
    /** Whether a lowered module contains `$object->$name(...)`. */
    /**
     * Method names a would-be CALLABLE ARRAY literal (`[$obj, 'method']`) names,
     * into {@see Module::$callableArrayMethods}: the only names an erased
     * invoke of such an array can reach ({@see EmitLlvmCalls::emitErasedInvoke}).
     */
    private function collectCallableArrayMethods(Node $node, Module $module): void
    {
        if ($node instanceof \Compile\Mir\ArrayLit && \count($node->elements) === 2) {
            $e0 = $node->elements[0];
            $e1 = $node->elements[1];
            if ($e0->key === null && $e1->key === null
                && $e1->value instanceof \Compile\Mir\StringConst) {
                $this->callableNamesAnyRecv[\strtolower($e1->value->value)] = true;
                if ($e0->value->kind !== Node::KIND_STRING_CONST) {
                    $module->callableArrayMethods[$e1->value->value] = true;
                }
            }
        }
        $this->noteRuntimeNamedCallable($node);
        foreach (Walk::children($node) as $child) { $this->collectCallableArrayMethods($child, $module); }
    }

    /** Some `[$x, $name]` is called: an object in it reaches any method through the method tables. */
    private bool $runtimeNamedCallable = false;
    /** Locals assigned a `[$x, $name]` literal, and locals invoked: their overlap is a callable. @var array<string, bool> */
    private array $runtimeCallableLocals = [];
    /** @var array<string, bool> */
    private array $invokedLocals = [];

    /** `[$x, $name]`: a two-element list whose method name only exists at run time. */
    private function isRuntimeNamedPair(Node $n): bool
    {
        if (!($n instanceof \Compile\Mir\ArrayLit) || \count($n->elements) !== 2) { return false; }
        $e0 = $n->elements[0];
        $e1 = $n->elements[1];
        return $e0->key === null && $e1->key === null && !($e1->value instanceof \Compile\Mir\StringConst);
    }

    /**
     * A callable whose method name is a runtime string can reach ANY static method, so it needs the
     * arm for every one, as `$c::$m()` does ({@see synthStaticCallable}). Without the dispatcher the
     * erased invoke took the array for a closure and jumped to its length word. Only where the pair
     * is visibly CALLED: every `[$a, $b]` tuple in a program must not cost it a dispatcher.
     */
    private function noteRuntimeNamedCallable(Node $n): void
    {
        if ($n instanceof \Compile\Mir\Invoke_) {
            if ($this->isRuntimeNamedPair($n->callee)) { $this->dynStaticAnyMethod = true; $this->runtimeNamedCallable = true; }
            if ($n->callee->kind === Node::KIND_LOAD_LOCAL) {
                $name = $n->callee->name;
                $this->invokedLocals[$name] = true;
                if (isset($this->runtimeCallableLocals[$name])) { $this->dynStaticAnyMethod = true; $this->runtimeNamedCallable = true; }
            }
        } elseif ($n->kind === Node::KIND_STORE_LOCAL && $this->isRuntimeNamedPair($n->value)) {
            $name = $n->name;
            $this->runtimeCallableLocals[$name] = true;
            if (isset($this->invokedLocals[$name])) { $this->dynStaticAnyMethod = true; $this->runtimeNamedCallable = true; }
        } elseif ($n instanceof \Compile\Mir\Call && isset(self::CALLBACK_TAKING[\strtolower($n->function)])) {
            foreach ($n->args as $a) {
                if ($this->isRuntimeNamedPair($a)) { $this->dynStaticAnyMethod = true; $this->runtimeNamedCallable = true; }
            }
        }
    }

    private const CALLBACK_TAKING = [
        'array_map' => true, 'array_filter' => true, 'array_walk' => true, 'array_reduce' => true,
        'usort' => true, 'uasort' => true, 'uksort' => true, 'iterator_apply' => true,
        'preg_replace_callback' => true, 'register_shutdown_function' => true,
    ];

    /**
     * `__mc_static_callable` ({@see TrampolineSynth::staticCallableSource}): one arm
     * per public, by-value static method whose name a callable-array literal spells.
     */
    private function synthStaticCallable(Module $module): void
    {
        if ($this->callableNamesAnyRecv === [] && !$this->dynStaticAnyMethod) { return; }
        /** @var array<int, array{0: string, 1: string, 2: bool}> $arms */
        $arms = [];
        foreach ($module->classes as $cd) {
            foreach ($cd->methodMeta as $mn => $mm) {
                if (!$mm->isStatic || $mm->isAbstract) { continue; }
                // `$c::$m()` runs inside a class too (`self::$method()` reaches a private one).
                $any = $this->dynStaticAnyMethod && !$cd->isPreludeClass;
                if (!$any && ($mm->visibility !== 'public'
                    || !isset($this->callableNamesAnyRecv[\strtolower((string)$mn)]))) { continue; }
                $byRef = false;
                foreach ($mm->params as $p) { if ($p->byRef) { $byRef = true; } }
                if ($byRef) { continue; }
                $arms[] =[$cd->name, (string)$mn, \strtolower($mm->returnType) === 'void'];
            }
        }
        // A late-static method inherited by a subclass runs with `static` = THAT class
        // (`Child::instance()` → `new Child`), so the subclass needs an arm of its
        // own; an arm on the declaring class would build the parent. Methods that
        // do not look at `static` fall back to the parent's arm at run time.
        /** @var array<string, bool> $lsbKeys */
        $lsbKeys = [];
        foreach ($this->lsbPending as $lp) {
            $lsbKeys[\strtolower($lp->lexicalClass !== '' ? $lp->lexicalClass : $lp->decl->name) . '::' . \strtolower($lp->method->name)] = true;
        }
        $extra = [];
        foreach ($arms as $arm) {
            if (!isset($lsbKeys[\strtolower($arm[0]) . '::' . \strtolower($arm[1])])) { continue; }
            foreach ($this->descendantsOf($arm[0]) as $sub) {
                $scd = $module->classes[$sub] ?? null;
                if ($scd === null || isset($scd->methodMeta[$arm[1]])) { continue; }
                $extra[] = [$sub, $arm[1], $arm[2]];
            }
        }
        foreach ($extra as $e) { $arms[] = $e; }
        if (isset($this->callableNamesAnyRecv['fromcallable'])) { $arms[] = ['Closure', 'fromCallable', false]; }
        if ($arms === []) { return; }
        $prog = \Parser\Parser::parseSource("<?php\n" . TrampolineSynth::staticCallableSource($arms));
        foreach ($prog->statements as $s) {
            if ($s->kind !== 'Function') { continue; }
            $this->declareFn($s->decl->name, $s->decl);
            // Every arm names a method `methodMeta` already proved to exist; the
            // declarations' `uses` are released by now, so the usual "is it declared
            // anywhere" walk would call a trait-provided one undefined.
            $this->synthTrustsStaticCalls = true;
            $module->addFunction($this->lowerFunction($s->decl));
            $this->synthTrustsStaticCalls = false;
        }
    }

    private bool $synthTrustsStaticCalls = false;

    /**
     * `'Class::method'` string literals into {@see Module::$callableStaticStrings}:
     * the only names an erased invoke of a string callable can resolve to a
     * static method ({@see EmitLlvmCalls::emitDynFnCall}).
     */
    private function collectCallableStaticStrings(Node $node, Module $module): void
    {
        if ($node instanceof \Compile\Mir\StringConst
            && \preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*::([A-Za-z_][A-Za-z0-9_]*)?$/', $node->value) === 1) {
            $module->callableStaticStrings[$node->value] = true;
        }
        foreach (Walk::children($node) as $child) { $this->collectCallableStaticStrings($child, $module); }
    }

    private function moduleHasDynamicMethodInvoke(Module $module): bool
    {
        foreach ($module->functions as $fn) {
            if ($this->nodeHasDynamicMethodInvoke($fn->body)) { return true; }
        }
        return false;
    }

    private function nodeHasDynamicMethodInvoke(Node $node): bool
    {
        if ($node->kind === Node::KIND_INVOKE) {
            $children = Walk::children($node);
            if (($children[0]->kind ?? '') === Node::KIND_DYN_PROP) { return true; }
        }
        foreach (Walk::children($node) as $child) {
            if ($this->nodeHasDynamicMethodInvoke($child)) { return true; }
        }
        return false;
    }

    /**
     * Drop method-body AST nodes after their ordinary lowering owner is done.
     * Generic origins and methods queued for late-static specialisation retain
     * their bodies because a later lowering pass still needs them. Constructors
     * are kept as well.
     */
    /** Drop class-local AST metadata after its class body has been lowered. */
    private function releaseLoweredClassMetadata(\Parser\Ast\ClassDecl $decl): void
    {
        if (($decl->kind ?? 'class') !== 'class'
            && ($decl->kind ?? 'class') !== 'enum') { return; }
        if ($this->classTypeParams($decl->name) !== []
            || isset($this->reifyOrigin[$decl->name])) { return; }
        $decl->attributes = [];
        $decl->cases = [];
        $decl->traitAdaptations = [];
    }
    /**
     * Drop declaration metadata no longer read after all specialisations. An
     * EXPORTED type (a library's, {@see Module::$typeDecls}) keeps it: the
     * constant fold for the `.sig` and the `.sig` writer still read its consts.
     */
    private function releaseAllClassMetadata(Module $module): void
    {
        foreach ($this->classDecls as $decl) {
            if ($this->classTypeParams($decl->name) !== []
                || isset($this->reifyOrigin[$decl->name])
                || isset($module->typeDecls[$this->classDeclName($decl)])) { continue; }
            $decl->properties = [];
            $decl->attributes = [];
            $decl->cases = [];
            $decl->consts = [];
            $decl->uses = [];
            $decl->traitAdaptations = [];
            $decl->useDocs = [];
        }
    }
    private function releaseLoweredMethodBodies(\Parser\Ast\ClassDecl $decl): void
    {
        if (($decl->kind ?? 'class') !== 'class') { return; }
        if ($this->classTypeParams($decl->name) !== []) { return; }
        foreach ($decl->methods as $method) {
            if ($method->body === null || $method->name === '__construct') {
                continue;
            }
            $pending = false;
            foreach ($this->lsbPending as $wait) {
                if ($wait->decl === $decl && $wait->method === $method) {
                    $pending = true;
                    break;
                }
            }
            if (!$pending) { $method->body = null; }
        }
    }

    /**
     * Release trait method bodies once every ordinary class that consumes the
     * trait has been lowered. Generic traits remain owned by the reification
     * path; LSB-pending methods remain owned by lsbPending until specialization.
     */
    private function releaseConsumedTraitBodies(\Parser\Ast\ClassDecl $decl): void
    {
        if (!$this->traitBodyUsersReady) {
            foreach ($this->classDecls as $owner) {
                if (($owner->kind ?? 'class') !== 'class') { continue; }
                $seen = [];
                foreach ($this->usedTraitsFlat($owner) as $traitName) {
                    $traitName = \ltrim($traitName, '\\');
                    if ($traitName === '' || isset($seen[$traitName])) { continue; }
                    $seen[$traitName] = true;
                    $this->traitBodyUsers[$traitName] =
                        ($this->traitBodyUsers[$traitName] ?? 0) + 1;
                }
            }
            $this->traitBodyUsersReady = true;
        }
        $seen = [];
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $traitName = \ltrim($traitName, '\\');
            if ($traitName === '' || isset($seen[$traitName])) { continue; }
            $seen[$traitName] = true;
            $remaining = ($this->traitBodyUsers[$traitName] ?? 0) - 1;
            $this->traitBodyUsers[$traitName] = $remaining;
            if ($remaining === 0) {
                $this->releaseTraitBodies($traitName);
            }
        }
    }

    /** Release all non-generic, non-pending bodies owned by one trait. */
    private function releaseTraitBodies(string $traitName): void
    {
        $decl = $this->traitTable[$traitName] ?? null;
        if ($decl === null || $this->docTemplates($decl->docComment) !== []) {
            return;
        }
        foreach ($decl->methods as $method) {
            if ($method->body === null) { continue; }
            $pending = false;
            foreach ($this->lsbPending as $wait) {
                if ($wait->method === $method) { $pending = true; break; }
            }
            if (!$pending) { $method->body = null; }
        }
    }

    /** Release any trait bodies still retained after LSB draining. */
    private function releaseAllTraitBodies(): void
    {
        foreach ($this->traitTable as $traitName => $_) {
            $this->releaseTraitBodies($traitName);
        }
    }

    /**
     * The names a dynamic `function_exists`($v) must answer true for.
     *
     * Every candidate is run through {@see functionIsKnown} — the same
     * predicate the literal fold uses — so the two forms cannot give different
     * answers for the same name. This only assembles the candidate set; the
     * predicate remains the single authority on membership.
     *
     * Internal names are left out: nobody asks after `__mir_*` / `__mc_*`, and
     * shipping them would let a program discover the compiler's own plumbing.
     * @return string[]
     */
    private function collectKnownFnNames(): array
    {
        $cand = [];
        foreach ($this->fnDecls as $n => $ignored) {
            $cand[$this->bareName($n)] = true;
            $cand[$n] = true;
        }
        foreach ($this->fnAliasByBare as $n => $ignored) { $cand[$n] = true; }
        foreach (self::RESOLVED_FNS as $n => $ignored) { $cand[$n] = true; }
        // The codegen builtins come from Analyze\Builtins rather than from
        // isCodegenBuiltin's chained ||: it is the same set as an enumerable
        // array, and calibrate.sh already gates it against the real emitBuiltin
        // dispatch, so it cannot silently drift out from under this.
        foreach (\Analyze\Builtins::functionNames() as $n) { $cand[$n] = true; }
        foreach ($this->emitterInlineNames() as $n) { $cand[$n] = true; }
        foreach ($this->preludeProvidedNames() as $n) { $cand[$n] = true; }
        $out = [];
        foreach ($cand as $n => $ignored) {
            if ($n === '') { continue; }
            if (\strncmp($n, '__mir_', 6) === 0 || \strncmp($n, '__mc_', 5) === 0
                || \strncmp($n, 'manticore_', 10) === 0 || \strncmp($n, 'Runtime\\', 8) === 0) { continue; }
            if (!$this->functionIsKnown($n)) { continue; }
            $out[] = $n;
        }
        return $out;
    }

    /**
     * `get_defined_functions()` as a function returning a LITERAL: the set of
     * functions is closed at compile time. `internal` is every name php itself
     * would provide that this build knows ({@see collectKnownFnNames} — the
     * builtins, the stdlib, the prelude), `user` the program's own, lowercased
     * as php reports them. php-cs-fixer's NativeFunctionCasingFixer reads it.
     */
    private function definedFunctionsSource(): string
    {
        $internal = [];
        foreach ($this->collectKnownFnNames() as $fname) {
            $lc = \strtolower($fname);
            if (isset($this->userFnNames[$lc]) || \str_contains($lc, '\\')) { continue; }
            $internal[$lc] = true;
        }
        $iq = [];
        foreach ($internal as $lc => $_) { $iq[] = var_export((string)$lc, true); }
        $uq = [];
        foreach (\Compile\Native\NativeLib::$linked ? \Compile\Native\NativeLib::$abi : [] as $lc => $_) {
            if (!\str_contains((string)$lc, '__mclib_')) { $uq[] = var_export(\strtolower((string)$lc), true); }
        }
        foreach ($this->userFnNames as $lc => $_) { $uq[] = var_export((string)$lc, true); }
        return "/** @return array<string, string[]> */\nfunction __mc_defined_functions(): array\n{\n"
            . "    return ['internal' => [" . \implode(', ', $iq) . "], 'user' => [" . \implode(', ', $uq) . "]];\n}\n";
    }

    /** Trailing segment of a possibly-namespaced name. */
    private function bareName(string $n): string
    {
        if (isset($this->bareNameCache[$n])) {
            return $this->bareNameCache[$n];
        }
        $nm = \ltrim($n, '\\');
        $pos = \strrpos($nm, '\\');
        $bare = $pos === false ? $nm : \substr($nm, $pos + 1);
        $this->bareNameCache[$n] = $bare;
        return $bare;
    }

    /**
     * Const-fold every exportable constant into {@see Module::$classConstValues}
     * / {@see Module::$globalConstValues} for the `.sig` writer.
     *
     * Runs LAST, and that placement is the whole point: a class constant may
     * name another class's (`self::A`, `Other::B`) or a `define()`d one, and
     * only here are the declaration table and `$userConstants` both complete.
     * Lowering is what inlines those references, so `const B = self::A . 'x'`
     * arrives as a Concat of two literals that {@see ConstFold::foldOne}
     * reduces to the single string a dependent needs — no cross-class
     * reference has to survive into the file.
     */
    private function recordExportConstants(Module $module, bool $globals): void
    {
        $saved = $this->currentLowerClass;
        foreach ($module->typeDecls as $tname => $tdecl) {
            $this->currentLowerClass = $tname;
            foreach ($this->declConsts($tdecl) as $const) {
                $module->classConstValues[$tname . '::' . $const->name] =
                    \Compile\Mir\Passes\ConstFold::foldOne($this->lowerExpr($const->value));
            }
        }
        $this->currentLowerClass = $saved;
        if (!$globals) { return; }
        foreach ($this->userConstants as $cname => $cexpr) {
            $module->globalConstValues[$cname] =
                \Compile\Mir\Passes\ConstFold::foldOne($this->lowerExpr($cexpr));
        }
    }

    /** A declaration's constants, read through a typed param so `->consts`
     *  resolves the right field offset under the self-host.
     *  @return \Parser\Ast\ConstDecl[] */
    private function declConsts(\Parser\Ast\ClassDecl $decl): array
    {
        return $decl->consts;
    }

    /** Depth of a class in its inheritance chain (0 = no parent). */
    private function classDepth(string $name): int
    {
        $d = 0;
        $cur = $name;
        $guard = 0;
        while (isset($this->classTable[$cur]) && $guard < 256) {
            $p = $this->classTable[$cur]->parent;
            if ($p === '') { break; }
            $d = $d + 1;
            $cur = $p;
            $guard = $guard + 1;
        }
        return $d;
    }

    /**
     * Populate {@see Module::$reflFnNames} — every free function a
     * `new ReflectionFunction('literal')` names. A dynamic name cannot be
     * resolved statically (its function is simply not registered, and the ctor
     * throws at runtime), the same trade the class registry makes.
     */
    /** A `constant()` / `defined()` call whose name is not a literal was lowered. */
    public bool $sawDynConstant = false;
    /** A `$GLOBALS[$name]` with a computed name was lowered: generate `__mc_globals`. */
    public bool $sawDynGlobals = false;

    /**
     * `__mc_constant(string): mixed` and `__mc_defined(string): bool` over every
     * global (`T_ARRAY`, a `define`d name) and class (`Foo::BAR`) constant a
     * string literal of the program names. Each arm is ordinary source
     * (`return \T_ARRAY;`), so it resolves exactly as a direct fetch would. An
     * unknown name is php's `Error: Undefined constant`.
     */
    /** @param \Compile\Mir\Node[] $mainStmts */
    private function dynConstantSrc(Module $module, array $mainStmts): string
    {
        /** @var array<string, bool> $names */
        $names = [];
        foreach ($module->functions as $fn) {
            if ($fn->body !== null) { $this->collectConstLits($fn->body, $names); }
        }
        foreach ($mainStmts as $ms) { $this->collectConstLits($ms, $names); }
        // A name built at run time (`$cls . '::' . $c`) cannot be spelled
        // ahead: admit every class constant the program declares. A trait's
        // constants belong to the class that uses it.
        /** @var string[] $visRows name literal => 'private' / 'protected' */
        $visRows = [];
        /** @var string[] $upRows class literal => its parent ('' for none), then its interfaces */
        $upRows = [];
        foreach ($names as $n => $_) {
            // the constants of a declared class come from its declaration below
            $dc = \strpos($n, '::');
            if ($dc !== false && isset($this->classDecls[\substr($n, 0, $dc)])) { unset($names[$n]); }
        }
        foreach ($this->classDecls as $cdn => $cd) {
            $own = \ltrim((string)$cdn, '\\');
            /** @var array<string, string> $vis */
            $vis = [];
            $this->collectOwnConsts($cd, $vis);
            foreach ($vis as $cn => $v) {
                $names[$own . '::' . $cn] = true;
                if ($v !== 'public' && $v !== '') { $visRows[] = self::phpLit($own . '::' . $cn) . " => '" . $v . "'"; }
            }
            $up = $this->upNames($cd);
            if ($up !== []) { $upRows[] = self::phpLit($own) . ' => [' . \implode(', ', $up) . ']'; }
        }
        // An enum CASE is a class constant to `constant()` / `defined()`
        // (Monolog's `\defined(Level::class . '::' . $upper)`), though the
        // declaration keeps it apart from `consts`.
        /** @var array<string, bool> $caseNames */
        $caseNames = [];
        // (Read from the lowered enum table: the declaration's `cases` are
        // released as soon as the class is lowered.)
        foreach ($module->enums as $ed) {
            foreach ($ed->caseNames as $cn0) {
                $ck = \ltrim($ed->name, '\\') . '::' . $cn0;
                $names[$ck] = true;
                $caseNames[$ck] = true;
            }
        }
        /** @var string[] $rows name literal => its index */
        $rows = [];
        /** @var array<int, string> $leaves index => the fetch */
        $leaves = [];
        foreach ($names as $n => $_) {
            $expr = '';
            $dc = \strpos($n, '::');
            if ($dc !== false && $dc > 0) {
                // collectConstLits admitted only `Name::CONST` / `Name` shapes.
                $cls = \substr($n, 0, $dc);
                $cn = \substr($n, $dc + 2);
                if ($this->findClassConst($cls, $cn) !== null || isset($caseNames[$n])) { $expr = '\\' . $cls . '::' . $cn; }
            } else {
                if ($this->predefinedConstant($n) !== null || isset($this->userConstants[$n])) { $expr = '\\' . $n; }
            }
            if ($expr === '') { continue; }
            $rows[] = "'" . \addcslashes((string)$n, "'\\") . "' => " . (string)\count($leaves);
            $leaves[] = 'return ' . $expr . ';';
        }
        // A static name map (data) and a bucketed integer tree, not a chain of string
        // compares: O(log n) per lookup, and no function of 66K IR lines.
        $cls = [];
        foreach ($this->classDecls as $cdn => $_cd) {
            $own = \ltrim((string)$cdn, '\\');
            $cls[] = self::phpLit(\strtolower($own)) . ' => ' . self::phpLit($own);
        }
        [$bfns, $pick] = $leaves === [] ? ['', ''] : self::bucketTreeSrc('__mc_constant', 'int $__i', '$__i', 'mixed', '$__i', $leaves, false);
        return $bfns . "function __mc_const_ix(string \$n, string \$self, string \$static, bool \$lax, bool \$loud): int {\n"
            . '  static $__ix = [' . \implode(', ', $rows) . "];\n"
            // Declared type names, so an unknown `X::C` can tell a missing class from a missing constant.
            . '  static $__cl = [' . \implode(', ', $cls) . "];\n"
            . '  static $__up = [' . \implode(', ', $upRows) . "];\n"
            . '  static $__vis = [' . \implode(', ', $visRows) . "];\n"
            . self::CONST_LOOKUP_SRC . "}\n"
            . "function __mc_constant(string \$n, string \$__self = '', string \$__static = '', bool \$__lax = false): mixed {\n"
            . "  \$__i = __mc_const_ix(\$n, \$__self, \$__static, \$__lax, true);\n" . $pick . "  return null;\n}\n"
            . "function __mc_defined(string \$n, string \$self = '', string \$static = '', bool \$lax = false): bool {\n"
            . "  return __mc_const_ix(\$n, \$self, \$static, \$lax, false) >= 0;\n}\n";
    }

    /**
     * The body of `__mc_const_ix`, after its tables: the index of the constant
     * `$n` names, read from class `$self` with `$static` as the called class.
     * For a name that is not there or out of reach it throws php's Error when
     * `$loud` (`constant()`) and is -1 otherwise (`defined()`). `$lax` is a
     * closure's: its scope can be rebound, so it may read any constant.
     */
    private const CONST_LOOKUP_SRC = <<<'PHP'
          $n = \ltrim($n, '\\');
          $p = \strpos($n, '::');
          if ($p === false || isset($__ix[$n]) && !isset($__cl[\strtolower(\substr($n, 0, $p))])) {
            $i = $__ix[$n] ?? -1;
            if ($i < 0 && $loud) { throw new \Error('Undefined constant "' . $n . '"'); }
            return $i;
          }
          $c = \substr($n, 0, $p);
          $low = \strtolower($c);
          if ($low === 'self' || $low === 'static' || $low === 'parent') {
            if ($self === '') { throw new \Error('Cannot access "' . $low . '" when no class scope is active'); }
            $c = $low === 'static' ? $static : $self;
            if ($low === 'parent') {
              $c = $__up[$self][0] ?? '';
              if ($c === '') { throw new \Error('Cannot access "parent" when current class scope has no parent'); }
            }
          } else {
            $c = $__cl[$low] ?? '';
            if ($c === '') {
              if ($loud) { throw new \Error('Class "' . \substr($n, 0, $p) . '" not found'); }
              return -1;
            }
          }
          $k = \substr($n, $p);
          // a stack, its top the next class: the parent and its ancestors before the interfaces
          $todo = [$c];
          $top = 0;
          while ($top >= 0) {
            $at = $todo[$top];
            $top = $top - 1;
            $i = $__ix[$at . $k] ?? -1;
            if ($i < 0) {
              $up = $__up[$at] ?? [];
              for ($u = \count($up) - 1; $u >= 0; $u = $u - 1) {
                if ($up[$u] !== '') { $top = $top + 1; $todo[$top] = $up[$u]; }
              }
              continue;
            }
            $vis = $__vis[$at . $k] ?? '';
            if ($vis === 'private' && $at !== $c) { break; }
            $ok = $vis === '' || $lax || $self === $at;
            if (!$ok && $vis === 'protected' && $self !== '') {
              for ($x = $self; $x !== ''; $x = $__up[$x][0] ?? '') { if ($x === $at) { $ok = true; } }
              for ($x = $at; $x !== ''; $x = $__up[$x][0] ?? '') { if ($x === $self) { $ok = true; } }
            }
            if ($ok) { return $i; }
            if ($loud) { throw new \Error('Cannot access ' . $vis . ' constant ' . $n); }
            return -1;
          }
          if ($loud) { throw new \Error('Undefined constant ' . $n); }
          return -1;

        PHP;

    private static function phpLit(string $s): string
    {
        return "'" . \addcslashes($s, "'\\") . "'";
    }

    /**
     * The constants a class declares or takes from a trait, name => visibility.
     *
     * @param array<string, string> $out
     */
    private function collectOwnConsts(\Parser\Ast\ClassDecl $cd, array &$out): void
    {
        foreach ($cd->consts as $cc) {
            if (!isset($out[$cc->name])) { $out[$cc->name] = $cc->visibility; }
        }
        foreach ($cd->uses as $tn) {
            $td = $this->traitTable[\ltrim($tn, '\\')] ?? null;
            if ($td !== null) { $this->collectOwnConsts($td, $out); }
        }
    }

    /**
     * The parent class ('' for none) and then the interfaces of a declaration, as php
     * literals; empty when it has neither.
     *
     * @return string[]
     */
    private function upNames(\Parser\Ast\ClassDecl $cd): array
    {
        $up = [];
        foreach ($cd->extends as $pn) { $up[] = self::phpLit(\ltrim($pn, '\\')); }
        if (\count($cd->implements) > 0 && $up === []) { $up[] = "''"; }
        foreach ($cd->implements as $in) { $up[] = self::phpLit(\ltrim($in, '\\')); }
        return $up;
    }

    private function replaceFunction(Module $module, \Compile\Mir\FunctionDef $fn): void
    {
        foreach ($module->functions as $i => $old) {
            if ($old->name === $fn->name) {
                $module->functions[$i] = $fn;
                return;
            }
        }
        $module->addFunction($fn);
    }

    /** @var array<string, string> declared constant => its {@see reflConstantSrc} row */
    private array $reflConstantDecls = [];

    /** The program mentions ReflectionConstant. */
    public bool $includeReflectionConstant = false;

    /**
     * `__mc_rconst(string $name): ?array` — `[declared name, value, flags]` (1 persistent, 2 deprecated) of a
     * global constant, null when there is none. A declared constant answers to its full name (namespace part
     * case-insensitive); a builtin only when a string literal of the program spells it.
     *
     * @param \Compile\Mir\Node[] $mainStmts
     */
    private function reflConstantSrc(Module $module, array $mainStmts): string
    {
        /** @var array<string, string> $rows name literal => the row's source */
        $rows = [];
        if ($this->includeReflectionConstant) {
            /** @var array<string, bool> $names */
            $names = [];
            foreach ($module->functions as $fn) {
                if ($fn->body !== null) { $this->collectConstLits($fn->body, $names); }
            }
            foreach ($mainStmts as $ms) { $this->collectConstLits($ms, $names); }
            foreach ($names as $n => $_) {
                $n = (string)$n;
                if (\str_contains($n, '\\') || \str_contains($n, ':')) { continue; }
                $low = \strtolower($n);
                if ($low === 'true' || $low === 'false' || $low === 'null') {
                    $rows[$low] = "['" . \strtoupper($n) . "', " . $low . ", 1]";
                } elseif ($this->predefinedConstant($n) !== null) {
                    $rows[$n] = "['" . $n . "', \\" . $n . ", " . ($n === 'E_STRICT' ? '3' : '1') . ']';
                }
            }
            foreach ($this->externConstants as $n => $_) {
                if (isset($names[$n])) { $rows[(string)$n] = "['" . $n . "', \\" . $n . ', 1]'; }
            }
            foreach ($this->reflConstantDecls as $n => $row) { $rows[$n] = $row; }
        }
        $map = '';
        foreach ($rows as $key => $row) {
            $map .= "  if (\$n === '" . \addcslashes((string)$key, "'\\") . "') { return " . $row . "; }\n";
        }
        return "function __mc_rconst(string \$n): ?array {\n  \$n = \\ltrim(\$n, '\\\\');\n"
            . "  \$p = \\strrpos(\$n, '\\\\');\n"
            . "  if (\$p !== false) { \$n = \\strtolower(\\substr(\$n, 0, \$p)) . \\substr(\$n, \$p); }\n"
            . "  \$l = \\strtolower(\$n);\n  if (\$l === 'true' || \$l === 'false' || \$l === 'null') { \$n = \$l; }\n"
            . $map . "  return null;\n}\n";
    }

    /**
     * The rows of every `const` and literal `define()` of the program. `const X` is the parser's `define('X', …)`
     * with the name literal anchored at the call itself ({@see \Analyze\Index::addConst}): only that form takes
     * the namespace.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     * @param array<string, string> $rows
     */
    private function reflConstantRows(array $stmts, string $ns, array &$rows): void
    {
        $deprecated = [];
        foreach ($stmts as $stmt) {
            if ($stmt->kind === 'Namespace') {
                if ($stmt->body === null) { $ns = $stmt->name; }
                else { $this->reflConstantRows($stmt->body->statements, $stmt->name, $rows); }
                continue;
            }
            $attrs = $stmt->kind === 'Expression' ? $this->attrNames($stmt->attributes) : [];
            $w = new \Analyze\AstWalk(false);
            $w->stmts([$stmt]);
            foreach ($w->exprs as $e) {
                if ($e->kind !== 'Call' || \count($e->args) < 2) { continue; }
                if (\strtolower($this->constBareName($e->function)) !== 'define') { continue; }
                $name = \ltrim($this->foldDefineName($e->args[0]), '\\');
                if ($name === '') { continue; }
                $lit = $e->args[0];
                if ($lit->span->line === $e->span->line && $lit->span->column === $e->span->column && $ns !== '') {
                    $name = $ns . '\\' . $name;
                }
                $p = \strrpos($name, '\\');
                $key = $p === false ? $name : \strtolower(\substr($name, 0, $p)) . \substr($name, $p);
                $flags = 0;
                foreach ($attrs as $an) {
                    if (\ltrim($an, '\\') === 'Deprecated') { $flags = 2; }
                }
                $rows[$key] = "['" . \addcslashes($name, "'\\") . "', \\" . $this->constBareName($name) . ', ' . (string)$flags . ']';
            }
        }
    }

    /** @param array<string, bool> $out */
    private function collectConstLits(\Compile\Mir\Node $n, array &$out): void
    {
        if ($n->kind === \Compile\Mir\Node::KIND_STRING_CONST && $n instanceof \Compile\Mir\StringConst) {
            $v = \ltrim($n->value, '\\');
            // A constant NAME only: never a numeric string, which would land as
            // an INT key in this string-keyed set.
            if (\strlen($v) < 128 && \preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*(::[A-Za-z_][A-Za-z0-9_]*)?$/D', $v) === 1) { $out[$v] = true; }
            return;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { $this->collectConstLits($c, $out); }
    }

    private function collectReflFnNames(Module $module): void
    {
        $this->reflFnDynamic = false;
        foreach ($module->functions as $fn) {
            if ($fn->body === null) { continue; }
            $this->scanReflFn($fn->body, $module, false);
        }
        // A `new ReflectionFunction($name)` whose name is computed can still
        // only name a function the program SPELLS somewhere — php-cs-fixer
        // reflects each entry of a literal map (`'alternativeName' =>
        // 'mb_str_split'`) to learn whether it is internal. Register every user
        // function named in a string literal, the rule the by-name call arms
        // already follow.
        if ($this->reflFnDynamic) {
            foreach ($module->functions as $fn) {
                if ($fn->body === null) { continue; }
                $this->scanReflFn($fn->body, $module, true);
            }
        }
    }

    private bool $reflFnDynamic = false;

    /** @var \Parser\Ast\FunctionDecl[] closure-parameter attribute / default factories, kept when the program reflects a computed name */
    private array $closureReflFactories = [];

    /** @var string[] the class scope each of {@see $closureReflFactories} was written in */
    private array $closureReflFactoryScope = [];

    private function scanReflFn(\Compile\Mir\Node $n, Module $module, bool $literals): void
    {
        if ($literals) {
            if ($n->kind === \Compile\Mir\Node::KIND_STRING_CONST && $n instanceof \Compile\Mir\StringConst) {
                // a `__`-named function (php reserves the prefix: the compiler's runtime helpers, `__nat_str`) is
                // never one a computed ReflectionFunction name means
                if (!\str_starts_with(\ltrim($n->value, '\\'), '__')) {
                    $this->registerReflFn(\ltrim($n->value, '\\'), $module);
                }
                return;
            }
        } elseif ($n instanceof \Compile\Mir\NewObj
            && \ltrim($n->class, '\\') === 'ReflectionFunction'
            && \count($n->args) >= 1) {
            // Through a LOCAL: `instanceof` on an element does not narrow it, and
            // `->value` then read as the base Node's (an int).
            $a0 = $n->args[0];
            if ($a0 instanceof \Compile\Mir\StringConst) {
                $this->registerReflFn(\ltrim($a0->value, '\\'), $module);
            } else {
                $this->reflFnDynamic = true;
            }
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $this->scanReflFn($c, $module, $literals);
        }
    }

    private function registerReflFn(string $fn, Module $module): void
    {
        if ($fn === '' || isset($module->reflFnMeta[$fn])) { return; }
        $decl = $this->fnDecls[$fn] ?? null;
        if ($decl !== null) {
            $module->reflFnMeta[$fn] = $this->fnMethodMeta($fn, $decl);
        }
    }

    /** A free function's declared shape as a {@see MethodMeta}, so it reuses the
     *  reflection method-row + param-table emission unchanged. */
    private function fnMethodMeta(string $fn, \Parser\Ast\FunctionDecl $decl): \Compile\Mir\MethodMeta
    {
        $params = [];
        foreach ($decl->params as $p) {
            $params[] = new \Compile\Mir\ParamMeta(
                $p->name,
                $p->typeHint === null ? '' : $p->typeHint,
                $p->default !== null,
                $p->byRef,
                $p->variadic,
                '', [], $p->docComment ?? '');
        }
        return new \Compile\Mir\MethodMeta(
            $fn, 'public', false, false, false,
            $decl->returnType === null ? '' : $decl->returnType,
            // Attributes were dropped here, so ReflectionFunction::isDeprecated()
            // could never see a #[\Deprecated] on a free function.
            $params, $this->attrNames($this->fnDeclAttrs($decl)), '');
    }

    /**
     * Ф4 — the attribute factories for every reflectable class: per attribute
     * occurrence (class / method / property level), a nullary `__mc_attr_args_*`
     * returning its arguments as an array and a `__mc_attr_new_*` returning a
     * fresh attribute instance. Built as AST directly, reusing the attribute's
     * own arg Expr subtrees, so array / enum-case / const arguments lower
     * through the normal path.
     *
     * Only for an attribute whose name resolves to a class we know — this skips
     * the compiler's own marker attributes (`#[Struct]`, `#[CellArg]`, …), which
     * are not instantiable classes and whose `new` would fail to compile.
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthAttrFactories(Module $module): array
    {
        $out = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct || $cd->isPreludeClass) { continue; }
            $decl = $this->classDecls[$cd->name] ?? null;
            if ($decl === null) { continue; }
            $this->attrFactoriesFor($cd->name, 'c', '', $decl->attributes, $out);
            foreach ($decl->methods as $m) {
                $this->attrFactoriesFor($cd->name, 'm', $m->name, $m->attributes, $out);
                // …and one site per PARAMETER. `ParamMeta` has carried the names
                // all along, but nothing synthesized their factories, so
                // `ReflectionParameter::getAttributes()` had nothing to return —
                // which is what DI autowiring reads `#[Autowire]`, `#[Target]`
                // and `#[TaggedIterator]` from, and controller argument
                // resolution `#[MapRequestPayload]`. The site key is
                // `<method>_<position>`: unique per parameter, and the same
                // string {@see Passes\EmitLlvmRuntime::rmetaParamTable} rebuilds
                // when it emits the row — the two must agree or the table points
                // at symbols nothing defines.
                $pi = -1;
                foreach ($m->params as $p) {
                    $pi = $pi + 1;
                    if ($p->attributes !== []) {
                        $this->attrFactoriesFor($cd->name, 'a', $m->name . '_' . (string)$pi,
                                                $p->attributes, $out);
                    }
                }
            }
            foreach ($decl->properties as $prop) {
                $this->attrFactoriesFor($cd->name, 'p', $prop->name, $prop->attributes, $out);
            }
            foreach ($decl->consts as $const) {
                $this->attrFactoriesFor($cd->name, 'k', $const->name, $const->attributes, $out);
            }
        }
        return $out;
    }

    /**
     * One nullary `__mc_pdef_*` factory per defaulted parameter of every method
     * reflection reports as DECLARED on a class: its own, a trait's mixed in
     * (php reports those on the USING class), a trait alias, an interface's,
     * and a prelude class's. Keyed exactly as
     * {@see Passes\EmitLlvmRuntime::rmetaParamTable} asks —
     * `ReflectSynth::paramDefaultFn(declaringClass, method, pos)` — and
     * lowered in that class's scope (`self::X` / `new self` resolve there).
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthParamDefaultFactories(Module $module, bool $ctorOnly = false): array
    {
        $out = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct) { continue; }
            $decl = $this->classDecls[$cd->name] ?? null;
            if ($decl === null) { continue; }
            $seen = [];
            foreach ($decl->methods as $m) {
                $seen[$m->name] = true;
                if ($ctorOnly && \strcasecmp($m->name, '__construct') !== 0) { continue; }
                $this->paramDefaultFactoriesFor($cd->name, $m->name, $m, $out);
            }
            if ($cd->isPreludeClass) { continue; }
            $excluded = $this->traitExclusions($decl);
            foreach ($this->usedTraitsFlat($decl) as $traitName) {
                $tn = \ltrim($traitName, '\\');
                $td = $this->traitTable[$tn] ?? null;
                if ($td === null) { continue; }
                foreach ($td->methods as $tm) {
                    if (isset($seen[$tm->name]) || isset($excluded[$tn . '::' . $tm->name])) { continue; }
                    $seen[$tm->name] = true;
                    if ($ctorOnly && \strcasecmp($tm->name, '__construct') !== 0) { continue; }
                    $this->paramDefaultFactoriesFor($cd->name, $tm->name, $tm, $out);
                }
            }
            foreach ($this->effectiveAdaptations($decl) as $a) {
                if ($a->kind !== 'as' || $a->alias === '' || isset($seen[$a->alias]) || ($ctorOnly && \strcasecmp($a->alias, '__construct') !== 0)) { continue; }
                $src = $this->traitAliasSource($this->adaptScope[\spl_object_id($a)] ?? $decl, $a);
                if ($src === null) { continue; }
                $seen[$a->alias] = true;
                $this->paramDefaultFactoriesFor($cd->name, $a->alias, $src, $out);
            }
        }
        foreach ($module->interfaceNames as $iname => $_) {
            if ($ctorOnly) { break; }
            $idecl = $this->classDecls[$iname] ?? null;
            if ($idecl === null) { continue; }
            foreach ($idecl->methods as $m) {
                $this->paramDefaultFactoriesFor($idecl->name, $m->name, $m, $out);
            }
        }
        return $out;
    }

    /**
     * @param \Parser\Ast\FunctionDecl[] $out appended to, by reference
     */
    private function paramDefaultFactoriesFor(string $class, string $method, \Parser\Ast\MethodDecl $m, array &$out): void
    {
        $pi = -1;
        foreach ($m->params as $p) {
            $pi = $pi + 1;
            if ($p->default === null) { continue; }
            // `mixed` + an explicit box: `__mc_refl_call0` is CELL-typed, and a
            // concrete return hands it a raw word with no tag (a bare `int 7`
            // came back as `3.5E-323`).
            $dbody = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(
                    \Parser\Ast\Expr::call('__mir_to_cell', [$p->default], $p->default->span),
                    $p->default->span),
            ]);
            $fn = \Compile\Mir\Passes\ReflectSynth::paramDefaultFn($class, $method, $pi);
            $this->synthFnScope[$fn] = $class;
            $out[] = new \Parser\Ast\FunctionDecl($fn, [], 'mixed', $dbody, $p->default->span);
        }
    }

    /**
     * Append the args + new factory for each known-class attribute in `$attrs`,
     * keyed by the site (declaring class / kind / member / index).
     *
     * @param \Parser\Ast\AttributeNode[] $attrs
     * @param \Parser\Ast\FunctionDecl[]  $out  appended to, by reference
     */
    private function attrFactoriesFor(string $class, string $kind, string $member, array $attrs, array &$out): void
    {
        $k = -1;
        foreach ($attrs as $attr) {
            $k = $k + 1;
            if (!isset($this->classDecls[\ltrim($attr->name, '\\')])) { continue; }
            $span = $attr->span;
            // args factory: return [0 => <arg0>, 'name' => <namedArgVal>, …]
            $elems = [];
            $pos = 0;
            foreach ($attr->args as $a) {
                if ($a instanceof \Parser\Ast\NamedArg) {
                    $elems[] = new \Parser\Ast\ArrayElement(\Parser\Ast\Expr::string($a->name, $span), $a->value);
                } else {
                    $elems[] = new \Parser\Ast\ArrayElement(\Parser\Ast\Expr::int($pos, $span), $a);
                    $pos = $pos + 1;
                }
            }
            // ⚠ `__mir_to_cell(...)`, and the factory is declared `mixed`: the
            // only caller is the indirect `__mc_refl_call0`, whose result type
            // is a CELL. A factory returning a bare `array` handed it a RAW vec
            // pointer with no tag, and `getArguments()` printed
            // `float(6.36E-314)` — the pointer decoded as a double. It was
            // never right for ANY site (class, method, property); the parameter
            // probe is simply the first thing that ever read the arguments
            // back. Same lesson as the `new` factory below.
            $argsBody = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(
                    \Parser\Ast\Expr::call('__mir_to_cell',
                        [\Parser\Ast\Expr::arrayLit($elems, $span)], $span),
                    $span),
            ]);
            // Lowered in the declaring class's scope: an argument may name `self::HELP`.
            $this->synthFnScope[\Compile\Mir\Passes\ReflectSynth::attrFn($class, $kind, $member, $k, false)] = $class;
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::attrFn($class, $kind, $member, $k, false),
                [], 'mixed', $argsBody, $span);
            // new factory: return new <AttrClass>(<original args, named preserved>);
            // Declared `mixed`, NOT `object`: the only caller is the indirect
            // `__mc_refl_call0`, which is typed CELL. An `object` return handed
            // it a RAW pointer with no cell tag, so the instance came back
            // untagged — is_object() was false, instanceof false, get_class ''
            // and var_dump printed the pointer as a float. `mixed` makes the
            // return box (tag 8) and the cell honest.
            $newBody = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::new_($attr->name, $attr->args, $span), $span),
            ]);
            $this->synthFnScope[\Compile\Mir\Passes\ReflectSynth::attrFn($class, $kind, $member, $k, true)] = $class;
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::attrFn($class, $kind, $member, $k, true),
                [], 'mixed', $newBody, $span);
        }
    }

    /**
     * Lower {@see TrampolineSynth::tooFewSource} into `$module` once, as a coalescing prelude-style
     * body: every trampoline's arity guard calls it, and a library and an application that both
     * carry trampolines must not each define it strongly.
     */
    private function lowerTrampTooFew(Module $module): void
    {
        if ($this->trampTooFewFor === $module) { return; }
        $this->trampTooFewFor = $module;
        $prog = \Parser\Parser::parseSource("<?php\n" . \Compile\Mir\Passes\TrampolineSynth::tooFewSource());
        foreach ($prog->statements as $s) {
            if ($s->kind !== 'Function') { continue; }
            $this->declareFn($s->decl->name, $s->decl);
            $fn = $this->lowerFunction($s->decl);
            $fn->isPrelude = true;
            $module->addFunction($fn);
        }
    }

    /**
     * One `__mc_cdoc_<C>(): mixed` per class: `['u' => [trait, …], 'r' => readonly, 'c' => [doc, line, end],
     * 'm' => [lower-cased method => [doc, line, end]], 'p' => [property => [doc, line, end]]]`, `doc`
     * being the raw docblock or false. What `getDocComment()` / `getStartLine()` read.
     *
     * The value is constant data, so the body is not code that builds it: it is one serialized
     * string literal decoded by the generic native decoder (`__mc_unser_native`). Built element by
     * element it was ~15 KB of IR a class (57 MB on Laravel).
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthDocFactories(Module $module): array
    {
        $out = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct || $cd->isPreludeClass) { continue; }
            if (!isset($this->classDecls[$cd->name])) { continue; }
            $decl = $this->classDecls[$cd->name];
            $sp = new \Parser\Ast\Span(0, 0);
            $methods = '';
            $nm = 0;
            foreach ($decl->methods as $md) {
                $methods .= self::serStr(\strtolower($md->name)) . self::serDoc($md->docComment, $md->span->line, $md->endLine);
                $nm = $nm + 1;
            }
            $props = '';
            $np = 0;
            foreach ($decl->properties as $pd) {
                $props .= self::serStr($pd->name) . self::serDoc($pd->docComment, $pd->span->line);
                $np = $np + 1;
            }
            $traits = '';
            $traitNames = [];
            foreach ($decl->uses as $tn) {
                $tn = \ltrim($tn, '\\');
                $traits .= 'i:' . (string)\count($traitNames) . ';' . self::serStr($tn);
                $traitNames[] = $tn;
            }
            $module->classTraitNames[$cd->name] = $traitNames;
            $blob = 'a:5:{' . self::serStr('u') . 'a:' . (string)\count($traitNames) . ':{' . $traits . '}'
                . self::serStr('r') . 'b:' . ($decl->isReadonly ? '1' : '0') . ';'
                . self::serStr('c') . self::serDoc($decl->docComment, $decl->span->line, $decl->endLine)
                . self::serStr('m') . 'a:' . (string)$nm . ':{' . $methods . '}'
                . self::serStr('p') . 'a:' . (string)$np . ':{' . $props . '}}';
            $body = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::call('__mc_unser_native', [\Parser\Ast\Expr::string($blob, $sp)], $sp), $sp),
            ]);
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::docFn($cd->name), [], 'mixed', $body, $sp);
        }
        return $out;
    }

    /** php's serialize() of a string. */
    private static function serStr(string $s): string
    {
        return 's:' . (string)\strlen($s) . ':"' . $s . '";';
    }

    /** php's serialize() of `[doc-or-false, line, end-line]` (end 0 = the start). */
    private static function serDoc(?string $doc, int $line, int $end = 0): string
    {
        $doc = \Compile\Native\LibSource::written($doc);
        return 'a:3:{i:0;' . ($doc === null ? 'b:0;' : self::serStr($doc)) . 'i:1;i:' . (string)$line
            . ';i:2;i:' . (string)($end > 0 ? $end : $line) . ';}';
    }

    /**
     * One `__mc_cfile_<C>(): string` per class declared in a file, returning that
     * file's path — what `ReflectionClass::getFileName()` reports. A class whose
     * span carries no file (the prelude blob, stdin) gets none.
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthFileFactories(Module $module): array
    {
        $out = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct || $cd->isPreludeClass) { continue; }
            if (!isset($this->classDecls[$cd->name])) { continue; }
            $file = $this->classDecls[$cd->name]->span->file;
            if ($file === '') { continue; }
            $sp = new \Parser\Ast\Span(0, 0);
            $body = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::string($file, $sp), $sp),
            ]);
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::fileFn($cd->name), [], 'string', $body, $sp);
        }
        return $out;
    }

    /**
     * Ф5 — one `__mc_consts_<C>(): array` per class that has any constant,
     * returning `['NAME' => \C::NAME, …]`. Referencing each constant by its
     * qualified name reuses the existing const resolution (a `self::` or
     * inherited value resolves in the owning class's scope), so no value
     * expression is re-lowered out of context.
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthConstFactories(Module $module): array
    {
        $out = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct || $cd->isPreludeClass) { continue; }
            if (!isset($this->classDecls[$cd->name])) { continue; }
            /** @var array<string, \Parser\Ast\Span> $names name → its span */
            $names = [];
            $seen = [];
            $visited = [];
            $this->collectConstNames($cd->name, $names, $seen, $visited);
            if ($names === []) { continue; }
            $fqn = '\\' . \ltrim($cd->name, '\\');
            $elems = [];
            foreach ($names as $cn => $span) {
                $elems[] = new \Parser\Ast\ArrayElement(
                    \Parser\Ast\Expr::string($cn, $span),
                    \Parser\Ast\Expr::staticAccess($fqn, $cn, $span));
            }
            $sp = new \Parser\Ast\Span(0, 0);
            $body = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::arrayLit($elems, $sp), $sp),
            ]);
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::constsFn($cd->name), [], 'array', $body, $sp);
        }
        return $out;
    }

    /**
     * Gather a class's constant names (own, then parents, interfaces and traits),
     * first declaration winning — the same reach as {@see LowerClasses::findClassConst}.
     *
     * @param array<string, \Parser\Ast\Span> $names   name → span, appended
     * @param array<string, bool>             $seen    names already taken
     * @param array<string, bool>             $visited classes already walked
     */
    private function collectConstNames(string $class, array &$names, array &$seen, array &$visited): void
    {
        $c = \ltrim($class, '\\');
        if (isset($visited[$c])) { return; }
        $visited[$c] = true;
        $decl = $this->classDecls[$c] ?? null;
        if ($decl === null) { return; }
        foreach ($decl->consts as $const) {
            if (isset($seen[$const->name])) { continue; }
            $seen[$const->name] = true;
            $names[$const->name] = $const->span;
        }
        foreach ($decl->uses as $t)       { $this->collectConstNames($t, $names, $seen, $visited); }
        foreach ($decl->extends as $p)    { $this->collectConstNames($p, $names, $seen, $visited); }
        foreach ($decl->implements as $i) { $this->collectConstNames($i, $names, $seen, $visited); }
    }

    /**
     * Ф5 — one `__mc_ifaces_<C>(): array` per class implementing any interface,
     * returning its transitive interface-name list as a `string[]`.
     *
     * @return \Parser\Ast\FunctionDecl[]
     */
    private function synthIfaceFactories(Module $module): array
    {
        $out = [];
        $targets = [];
        foreach ($module->classes as $cd) {
            if ($cd->isStruct) { continue; }
            // of the prelude classes only ext/mysqli's (mysqli_result implements IteratorAggregate) answer reflection's interface queries
            if ($cd->isPreludeClass && \strncasecmp($cd->name, 'mysqli', 6) !== 0) { continue; }
            $targets[] = $cd->name;
        }
        foreach ($module->enums as $en => $_) {
            if (!isset($module->classes[$en])) { $targets[] = (string)$en; }
        }
        // An interface has no ClassDef but does get a reflection row.
        foreach ($module->interfaceNames as $in => $_) {
            if (!isset($module->internalInterfaceNames[$in])) { $targets[] = $in; }
        }
        foreach ($targets as $tn) {
            if (!isset($this->classDecls[$tn])) { continue; }
            $names = $this->orderedInterfaceNames($tn);
            if ($names === []) { continue; }
            $sp = new \Parser\Ast\Span(0, 0);
            $elems = [];
            foreach ($names as $iname) {
                $elems[] = new \Parser\Ast\ArrayElement(null, \Parser\Ast\Expr::string($iname, $sp));
            }
            $body = new \Parser\Ast\Block([
                \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::arrayLit($elems, $sp), $sp),
            ]);
            $out[] = new \Parser\Ast\FunctionDecl(
                \Compile\Mir\Passes\ReflectSynth::ifacesFn($tn), [], 'array', $body, $sp);
        }
        return $out;
    }

    /**
     * Interface names in Zend's `ce->interfaces` order (class_implements()):
     * parent's list first, then the declared ones (+ Stringable), then each
     * declared one's own list reversed; a class declaring none gets its
     * parent's list reversed.
     *
     * @return string[]
     */
    private function orderedInterfaceNames(string $class): array
    {
        $decl = $this->classDecls[\ltrim($class, '\\')] ?? null;
        if ($decl === null) { return []; }
        $declared = [];
        $isIface = ($decl->kind ?? 'class') === 'interface';
        foreach ($isIface ? $decl->extends : $decl->implements as $i) { $declared[] = \ltrim($i, '\\'); }
        $parent = !$isIface && $decl->extends !== [] ? $this->orderedInterfaceNames($decl->extends[0]) : [];
        if (!$isIface && !\in_array('Stringable', $declared, true) && !\in_array('Stringable', $parent, true)
                && isset($this->classDecls['Stringable']) && $this->declDeclaresToString($decl)) {
            $declared[] = 'Stringable';
        }
        if (($decl->kind ?? 'class') === 'enum') {
            // php adds an enum's built-in interfaces after its declared ones (zend_enum_add_interfaces)
            $declared[] = 'UnitEnum';
            if ($decl->enumBackingType !== null) { $declared[] = 'BackedEnum'; }
        }
        if ($declared === []) { return \array_reverse($parent); }
        $out = $parent;
        foreach ($declared as $d) {
            if (!\in_array($d, $out, true)) { $out[] = $d; }
        }
        foreach ($declared as $d) {
            foreach (\array_reverse($this->orderedInterfaceNames($d)) as $n) {
                if (!\in_array($n, $out, true)) { $out[] = $n; }
            }
        }
        return $out;
    }

    /**
     * A class's transitive interface names. A class contributes its `implements`
     * (+ each interface's parents); an interface contributes its `extends`; a
     * parent class contributes its own interfaces.
     *
     * @param array<string, bool> $names   interface name → true, appended
     * @param array<string, bool> $visited classes already walked
     */
    private function collectInterfaceNames(string $class, array &$names, array &$visited): void
    {
        $c = \ltrim($class, '\\');
        if (isset($visited[$c])) { return; }
        $visited[$c] = true;
        $decl = $this->classDecls[$c] ?? null;
        if ($decl === null) { return; }
        if (($decl->kind ?? 'class') === 'interface') {
            foreach ($decl->extends as $e) {
                $names[\ltrim($e, '\\')] = true;
                $this->collectInterfaceNames($e, $names, $visited);
            }
            return;
        }
        foreach ($decl->implements as $i) {
            $names[\ltrim($i, '\\')] = true;
            $this->collectInterfaceNames($i, $names, $visited);
        }
        // php makes every class that declares `__toString` implement Stringable
        // on its own, `implements` line or not — a `Stringable $s` parameter, an
        // `instanceof`, class_implements() and reflection all see it.
        if (!isset($names['Stringable']) && isset($this->classDecls['Stringable'])
                && $this->declDeclaresToString($decl)) {
            $names['Stringable'] = true;
        }
        foreach ($decl->extends as $e) {
            $this->collectInterfaceNames($e, $names, $visited);
        }
    }

    /** Whether `$decl` itself, or a trait it uses, declares `__toString`. */
    private function declDeclaresToString(\Parser\Ast\ClassDecl $decl): bool
    {
        foreach ($this->classDeclMethods($decl) as $m) {
            if (\strtolower($this->methodDeclName($m)) === '__tostring') { return true; }
        }
        foreach ($decl->uses as $t) {
            $td = $this->traitTable[\ltrim($t, '\\')] ?? null;
            if ($td !== null && $this->declDeclaresToString($td)) { return true; }
        }
        return false;
    }

    /**
     * Build the layout descriptor: promoted ctor params first (in
     * order), then explicit property declarations. Each gets the
     * next 8-byte slot. Property types come from the param / prop
     * type hint.
     */
    private function buildEnumDef(\Parser\Ast\ClassDecl $decl): EnumDef
    {
        $backing = $decl->enumBackingType;
        $backing = $backing === null ? '' : \strtolower(\ltrim($backing, '?\\'));
        $names = [];
        $ints = [];
        // DECLARED, not cast: `$case->value->value` is a POLYMORPHIC AST field
        // (int for one node subclass, string for another) and infers int here,
        // which disagrees with EnumDef::$strValues. A `(string)` cast would be
        // compiled against that WRONG static type and really convert a string
        // POINTER as an int; the annotation fixes the type without emitting a
        // conversion.
        /** @var string[] $strs */
        $strs = [];
        foreach ($decl->cases as $case) {
            $names[] = $case->name;
            if ($case->value !== null && $case->value->kind !== 'IntLiteral' && $case->value->kind !== 'StringLiteral') {
                $v = $this->enumCaseConst($decl, $case, $backing);
                if ($backing === 'int') { $ints[] = $this->intConstValue($v); }
                else { $strs[] = $this->stringConstValue($v); }
            } elseif ($case->value !== null) {
                if ($backing === 'int') { $ints[] = (int)$case->value->value; }
                elseif ($backing === 'string') { $strs[] = $case->value->value; }
            }
        }
        return new EnumDef($decl->name, $names, $backing, $ints, $strs,
            $this->stableClassId(\ltrim($decl->name, '\\')));
    }

    /**
     * The constant a case's value expression (`self::N`, `FLAG`, `1 << 2`) reduces to.
     * The enum tables are data, so a value that does not reduce to a constant of the
     * backing type stops the build instead of being written as 0 or ''.
     */
    private function enumCaseConst(\Parser\Ast\ClassDecl $decl, \Parser\Ast\EnumCase $case, string $backing): Node
    {
        $saved = $this->currentLowerClass;
        $this->currentLowerClass = \ltrim($decl->name, '\\');
        $v = \Compile\Mir\Passes\ConstFold::foldOne($this->lowerExpr($case->value));
        $this->currentLowerClass = $saved;
        $want = $backing === 'int' ? Node::KIND_INT_CONST : Node::KIND_STRING_CONST;
        if ($v->kind !== $want) {
            throw new \RuntimeException('Enum case ' . \ltrim($decl->name, '\\') . '::' . $case->name
                . ' must have a compile-time constant value of type ' . $backing);
        }
        return $v;
    }

    /** The values of a constant node, read through typed params (self-host offsets). */
    private function intConstValue(IntConst $n): int { return $n->value; }
    private function stringConstValue(StringConst $n): string { return $n->value; }

    /** Namespace portion of an FQN (`Compile\Mir` for `Compile\Mir\Module`); '' if unqualified. */
    private function nsOf(string $fqn): string
    {
        $pos = \strrpos($fqn, '\\');
        if ($pos === false || $pos < 0) { return ''; }
        return \substr($fqn, 0, $pos);
    }

    /** @var array<int, \Parser\Ast\ClassDecl> adaptation (spl_object_id) → the declaration whose `use` block wrote it */
    private array $adaptScope = [];

    /**
     * Every `as` / `insteadof` adaptation that applies to a declaration: its own,
     * then those written inside the traits it uses, transitively. php flattens
     * `class C { use B; }` with `trait B { use A { foo as doFoo; } }` so that C
     * has `doFoo`; reading only the class's own block dropped it (symfony's
     * MicroKernelTrait). {@see $adaptScope} remembers which declaration's `use`
     * block holds each, because `foo` there names a method of A, not of B.
     *
     * @return \Parser\Ast\TraitAdaptation[]
     */
    private function effectiveAdaptations(\Parser\Ast\ClassDecl $decl): array
    {
        $out = [];
        foreach ($decl->traitAdaptations as $a) {
            $this->adaptScope[\spl_object_id($a)] = $decl;
            $out[] = $a;
        }
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
            if ($td === null) { continue; }
            foreach ($td->traitAdaptations as $a) {
                $this->adaptScope[\spl_object_id($a)] = $td;
                $out[] = $a;
            }
        }
        return $out;
    }

    /**
     * `insteadof` losers as a flat set keyed `<trait>::<method>` (a flat map,
     * NOT a nested array). `as` aliases are read off the TraitAdaptation objects
     * at the call sites. Relies on ClassDecl::$traitAdaptations being typed
     * `TraitAdaptation[]` so the element field reads land on the right offsets.
     *
     * @return array<string,bool>
     */
    private function traitExclusions(\Parser\Ast\ClassDecl $decl): array
    {
        $excluded = [];
        foreach ($this->effectiveAdaptations($decl) as $a) {
            if ($a->kind !== 'insteadof') { continue; }
            foreach ($a->exclude as $ex) {
                $excluded[\ltrim($ex, '\\') . '::' . $a->method] = true;
            }
        }
        return $excluded;
    }

    /**
     * Every trait a declaration mixes in, TRANSITIVELY.
     *
     * A trait may `use` another, and php flattens the whole chain into the
     * using class: `class C { use Outer; }` where `trait Outer { use Inner; }`
     * gets Inner's methods, properties and static properties as if C had listed
     * them. Walking only `$decl->uses` dropped the nested level everywhere —
     * symfony/cache's FilesystemTagAwareAdapter uses FilesystemTrait, which uses
     * FilesystemCommonTrait, and `doClear` lives in the inner one. That is the
     * whole of the bug in the methods case (an undefined symbol, which is loud);
     * in the PROPERTY case it is the quiet one the layout walk already warns
     * about — a nested trait's field got no slot, so `$this->traitProp` inside a
     * trait method read a wrong offset.
     *
     * Depth-first pre-order, so a directly-used trait precedes the ones it
     * pulls in, and deduplicated by name — the same trait reached twice is one
     * mix-in, as php has it. Every caller keeps its own "the class's own member
     * wins" guard; this only widens the set they scan. Cycle-guarded: a trait
     * chain that loops would otherwise never terminate.
     *
     * @return string[]
     */
    private function usedTraitsFlat(\Parser\Ast\ClassDecl $decl): array
    {
        $out = [];
        $seen = [];
        $this->collectUsedTraits($decl, $out, $seen, 0);
        return $out;
    }

    /**
     * @param string[] $out
     * @param array<string,bool> $seen
     */
    private function collectUsedTraits(\Parser\Ast\ClassDecl $decl, array &$out, array &$seen, int $depth): void
    {
        if ($depth > 32) { return; }
        foreach ($decl->uses as $traitName) {
            $tn = \ltrim($traitName, '\\');
            if (isset($seen[$tn])) { continue; }
            $seen[$tn] = true;
            $out[] = $tn;
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            $this->collectUsedTraits($td, $out, $seen, $depth + 1);
        }
    }

    /**
     * Find a trait method for an `as` alias: `$trait` names the source trait
     * (or '' to search every used trait). Returns the MethodDecl or null.
     */
    private function findTraitMethod(\Parser\Ast\ClassDecl $decl, string $trait, string $method): ?\Parser\Ast\MethodDecl
    {
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            if ($trait !== '' && $tn !== $trait) { continue; }
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->methods as $tm) {
                if ($tm->name === $method) { return $tm; }
            }
        }
        return null;
    }

    /**
     * Whether any attribute is `#[AllowDynamicProperties]` — the class
     * carries a dynamic-property bag (assoc[string,cell]) after its
     * declared fields. Accepts namespaced variants.
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function hasDynamicPropsAttr(array $attributes): bool
    {
        foreach ($attributes as $attr) {
            if ($this->attrIsOneOf($attr, ['AllowDynamicProperties',
                'Manticore\\Attr\\AllowDynamicProperties', 'Attr\\AllowDynamicProperties'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any attribute is `#[Struct]` (value-type: no class-id /
     * rc header, fields at offset 0). Accepts namespaced variants.
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function hasStructAttr(array $attributes): bool
    {
        foreach ($attributes as $attr) {
            if ($this->attrIsOneOf($attr, ['Struct',
                'Manticore\\Attr\\Struct', 'Attr\\Struct'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lower one method body into a `FunctionDef`. `$staticClass` is the
     * late-static-binding scope (`static::` resolves to it); `$fnName` is the
     * emitted symbol. Sets `$this->sawStaticUse` as a side effect so the
     * caller can detect an LSB body. Reused for the normal copy and each
     * per-descendant LSB specialisation.
     *
     * @param StoreProperty[] $defaultStores
     */
    private function lowerMethodFn(
        \Parser\Ast\ClassDecl $decl,
        \Parser\Ast\MethodDecl $m,
        ClassDef $cd,
        array $defaultStores,
        string $staticClass,
        string $fnName,
        string $lexicalClass = '',
    ): FunctionDef {
        $this->currentDeclAliases = $m->useAliases;
        // `self::` / `parent::` / private access resolve against the class that
        // DECLARED the body — an inherited constructor re-lowered under a
        // subclass still calls ITS parent, not the subclass's.
        $this->currentLowerClass = $lexicalClass !== '' ? $lexicalClass : $decl->name;
        $this->currentStaticClass = $staticClass;
        $this->currentLowerFn = $m->name;
        $mrh = $this->methodDeclReturnType($m);
        $prevFnSym = $this->currentFnSym;
        $this->currentFnSym = $fnName;
        // Which class a lowered method body belongs to. `$this` is untyped until
        // InferTypes runs, so a pass that needs to attribute a `$this->p = …`
        // store while still lowering (LowerReify) asks HERE instead of guessing
        // from the receiver — or from the function name, which cannot be parsed
        // back: a specialization's name has `__` in it too (`Box__of__float__add`
        // starts with `Box__`).
        $this->methodOwner[$fnName] = $decl->name;
        $this->constCallables = [];
        $this->setCurrentLowerParams($m->params, $mrh, (bool)($m->returnsByRef ?? false));
        $this->scanStableCallables($m->body->statements);
        $prevGuardLocals = $this->guardLocals;
        $this->noteGuardHelper('m:' . \strtolower(\ltrim($decl->name, '\\')) . '::' . \strtolower($m->name), $m->name, $m->body);
        $this->guardLocals = $this->computeGuardLocals($m->params, $m->body);
        $this->localNewClasses = [];
        // Inside a `#[TypeDef]` body `$this` IS the carrier: there is no object to
        // point at. `__invoke` — the normaliser — takes no `$this` at all: it is a
        // pure carrier→carrier function, and `new C($x)` calls it directly. (Zend
        // reaches it as `$this($x)` from the constructor, which never runs here.)
        $isTypeDef = $this->isTypeDef($decl->name);
        $this->currentTypeDefClass = $isTypeDef ? \ltrim($decl->name, '\\') : '';
        $tdInvoke = $isTypeDef && $m->name === '__invoke';
        $params = [];
        // Static methods have no implicit `$this`.
        $this->currentLowerFnHasThis = !$m->isStatic && !$tdInvoke;
        if (!$m->isStatic && !$tdInvoke) {
            $params[] = new Param(
                name: 'this',
                type: $isTypeDef
                    ? $this->typeDefCarrier($decl->name)
                    : Type::obj($decl->name),
                byRef: false,
                variadic: false,
            );
        }
        // PHP fixes the signature of the name-taking magic methods: the
        // first parameter is always `string $name` (and __call/__callStatic
        // take an `array $args` second). Force it so an UNtyped `$name`
        // doesn't erase to a cell — the call site passes a raw string ptr.
        $magicName = $m->name === '__get' || $m->name === '__set'
            || $m->name === '__isset' || $m->name === '__unset'
            || $m->name === '__call' || $m->name === '__callStatic';
        $magicArgs = $m->name === '__call' || $m->name === '__callStatic';
        $refOutNames = $this->refOutParamNames($m->attributes);
        $pi = 0;
        foreach ($m->params as $p) {
            $isVar = (bool)($p->variadic ?? false);
            // `T ...$xs` collects trailing args into a vec[T] the callee sees as
            // one vec param (caller packs at the call site) — same as the plain
            // function path. Without the Type::vec wrapper the callee reads the
            // param as a single T, so `$xs` is garbage (a raw arg, not the vec).
            $outType = $this->docTagType($m->docComment, '@param-out', $p->name);
            $effHint = $this->observedCallableParam($p) ? 'mixed' : $this->effectiveHint(
                $p->typeHint,
                $outType ?? $this->paramDocType($m->docComment, $p) ?? \Analyze\DocType::promotedVar($p),
            );
            $pt = $isVar
                ? $this->variadicPackType($p)
                : $this->lowerParamType($effHint);
            if ($magicName && $pi === 0) { $pt = Type::string_(); }
            if ($magicArgs && $pi === 1) { $pt = Type::vec(Type::cell()); }
            $mp = new Param(
                name: $p->name,
                type: $pt,
                byRef: $this->paramBindsByRef($p),
                variadic: $isVar,
                default: $p->default !== null ? ConstFold::foldOne($this->lowerExpr($p->default)) : null,
            );
            $mp->arrayHinted = $this->isBareArrayHint($p->typeHint) || $this->isBareArrayHint($effHint) || $pt->isArray();
            $mp->nullHinted = $this->isNullableHint($p->typeHint);
            $mp->docOnly = ($p->typeHint === null || $p->typeHint === '') && !$isVar && $pt->isArray();
            $mp->refPack = $this->paramIsRefPack($p);
            // Variadic excluded for the same reason as the free-function path:
            // the pack's keys are the compiler's own 0..n.
            $mp->docList = !$isVar && $this->isElemOnlyArrayDoc($effHint);
            $mp->docElemClaim = !$isVar && !$magicArgs && $this->isDocElemClaim($p->typeHint, $effHint, $pt);
            $mp->docClaim = $mp->docElemClaim ? $pt : null;
            $mp->docClassClaim = !$magicArgs && $this->isDocClassClaim($p->typeHint, $pt, $mp->byRef, $isVar);
            $mp->refOut = $outType !== null || isset($refOutNames[$p->name])
                || $this->paramHasRefOutAttr($p);
            $params[] = $mp;
            $pi = $pi + 1;
        }
        $stmts = $this->intToFloatPrologue($m->params);
        if ($m->name === '__construct') {
            // Promoted-param stores first. The property defaults are NOT here: they
            // run once, at allocation (`C____mc_defaults`), so a second
            // `__construct()` call or a `parent::__construct()` after the child
            // assigned a parent property does not reset it.
            foreach ($m->params as $p) {
                if ($p->promoted !== '') {
                    $stmts[] = new StoreProperty(
                        new LoadLocal('this', Type::obj($decl->name)),
                        $p->name,
                        new LoadLocal($p->name, $cd->propertyTypes[$p->name] ?? Type::unknown()),
                        $cd->propertyTypes[$p->name] ?? Type::unknown(),
                    );
                }
            }
        }
        $savedSawYield = $this->sawYield;
        $this->sawYield = false;
        $savedSawFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = false;
        $this->sawStaticUse = false;
        $deadTail = false;
        $guardsPushed = 0;
        foreach ($m->body->statements as $bodyStmt) {
            // A label heads live code even after a terminator — `goto` reaches it.
            if ($deadTail && $bodyStmt->kind !== 'Label') { continue; }
            $deadTail = false;
            $eg = $bodyStmt->kind === 'If' ? $this->earlyExitGuard($bodyStmt) : '';
            $lowered = $this->lowerStmt($bodyStmt);
            $stmts[] = $lowered;
            if ($eg !== '') { $this->guardStack[] = $eg; $guardsPushed = $guardsPushed + 1; }
            // Same dead-code cut as lowerBlockNode: skip after an unconditional
            // terminator so trailing code behind a folded static guard (a
            // `if (!function_exists('pcntl_signal')) return;` reducing to a bare
            // return, then `[\SIGINT, …]`) is never lowered.
            if ($this->nodeAlwaysTerminates($lowered)) { $deadTail = true; }
        }
        for ($gp = 0; $gp < $guardsPushed; $gp = $gp + 1) { \array_pop($this->guardStack); }
        $isGen = $this->sawYield;
        $this->sawYield = $savedSawYield;
        $usesFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = $savedSawFuncArgs;
        $mretDoc = (bool)($m->returnsByRef ?? false) ? null : $this->docTagType($m->docComment, '@return', '');
        if ($mretDoc === null && !($m->returnsByRef ?? false) && $this->isBareArrayHint($mrh)) {
            $mretDoc = $this->inheritedReturnDoc($decl, $m->name);
        }
        $mret = $this->lowerTypeHint($this->effectiveReturnHint($mrh, $mretDoc));
        // `@return T` on a generic class: the shared body must see the ERASED
        // type (exactly what it saw before generics), so keep the un-erased form
        // aside for call sites to substitute against their receiver's binding.
        if ($mret->hasTypeVar()) {
            $cd->genericReturns[$m->name] = $mret;
            $mret = $mret->eraseTypeVars();
        } elseif ($mrh !== null && $mretDoc !== null && $mretDoc !== '') {
            // A real hint kept the body's type (`offsetGet(): int` + `@return T`),
            // and the docblock still says WHICH parameter the value is: a call
            // site that bound it names the result by it.
            $mdocT = $this->lowerTypeHint($mretDoc);
            if ($mdocT->hasTypeVar()) { $cd->genericReturns[$m->name] = $mdocT; }
        }
        if ($isGen) {
            $elem = $mret->isGenerator() ? $mret->element : null;
            $mret = Type::generator($elem);
        }
        // The normaliser RETURNS the value type, not the bare carrier: `new Email($s)`
        // lowers to this call, and its result must stay tagged `Email` — else the
        // signature narrows it back to a plain string and `$email->domain()` no
        // longer resolves against the class it came from.
        if ($tdInvoke) { $mret = $this->typeDefCarrier($decl->name); }
        $this->currentTypeDefClass = '';
        $mbody = new Block($stmts, Type::void());
        if ($usesFuncArgs) {
            // FIRST statement, ahead of the promoted-property stores too: those
            // can contain calls, and the channel must be taken before any of
            // them can overwrite it. `$this` is not an argument, so the declared
            // count is the SOURCE parameter count, not $params.
            $mbody = $this->withFuncArgsPrologue($mbody, \count($m->params));
        }
        $mfn = new FunctionDef(
            name: $fnName,
            params: $params,
            returnType: $mret,
            body: $mbody,
            returnsByRef: !$isGen && (bool)($m->returnsByRef ?? false),
        );
        $mfn->isGenerator = $isGen;
        $mfn->yieldsByRef = $isGen && (bool)($m->returnsByRef ?? false);
        $mfn->usesFuncArgs = $usesFuncArgs;
        $mfn->returnArrayHinted = $this->isBareArrayReturnHint($mrh);
        $mfn->returnNullHinted = $this->isNullableHint($mrh);
        $mfn->returnHint = (string)($mrh ?? '');
        $this->recordClassTemplate($mfn, $m->docComment, $m->params);
        $this->currentFnSym = $prevFnSym;
        $this->guardLocals = $prevGuardLocals;
        return $mfn;
    }

    /**
     * Emit per-descendant copies of every late-static-binding method queued
     * during class lowering. For an LSB method `M` owned by class `R`, each
     * strict descendant `S` gets a copy `R__M__lsb<S>` whose `static::`
     * resolves to `S`. Call sites pick the copy matching the called class
     * (see EmitLlvm's lsbTarget); the normal `R__M` copy serves `S == R`.
     */
    private function emitLsbSpecializations(Module $module): void
    {
        foreach ($this->lsbPending as $p) {
            $owner = $p->decl->name;
            foreach ($this->descendantsOf($owner) as $sub) {
                // A descendant that overrides the method (itself, or a class
                // between it and the owner) never reaches this body as `static`:
                // symfony's PhpProcess redeclares fromShellCommandline, and the
                // copy of Process's `new static([], …)` against PhpProcess's
                // constructor was a type error in code that cannot run.
                if ($this->overriddenBelow($owner, $sub, $p->method->name)) { continue; }
                // The copy is lowered long after its class: restore the type context the original
                // saw, or a `@return TCollection` the original resolved lowers to `cell` here and the
                // two disagree on the return ABI (the dispatcher reads the original's).
                $this->currentTypeParams = [];
                $this->currentTypeBounds = [];
                $this->currentTypeSubst = $this->memberTypeSubst($p->decl);
                if (isset($this->classTable[$owner])) {
                    $this->currentTypeParams = $this->classTable[$owner]->typeParams;
                    $this->currentTypeBounds = $this->classTable[$owner]->typeParamBounds;
                }
                $this->currentDeclNamespace = $this->nsOf($owner);
                $this->inLsbCopy = true;
                $spec = $this->lowerMethodFn(
                    $p->decl, $p->method, $p->cd, $p->defaultStores,
                    $sub, $owner . '__' . $p->method->name . '__lsb' . $sub, $p->lexicalClass,
                );
                $this->inLsbCopy = false;
                $spec->lsbFamily = true;
                $module->addFunction($spec);
                $lsep = $p->method->isStatic ? '::' : '->';
                $module->methodDisplay[$owner . '__' . $p->method->name . '__lsb' . $sub] =
                    $sub . $lsep . $p->method->name;
            }
        }
    }

    /**
     * Strict descendants of `$class` (every class that transitively extends
     * it), from the fully-built class table.
     * @return string[]
     */
    private function descendantsOf(string $class): array
    {
        $out = [];
        foreach ($this->classTable as $name => $cd) {
            if ($name === $class) { continue; }
            $c = $cd->parent;
            while ($c !== '') {
                if ($c === $class) { $out[] = $name; break; }
                $pc = $this->classTable[$c] ?? null;
                $c = $pc !== null ? $pc->parent : '';
            }
        }
        return $out;
    }

    /**
     * Whether `$sub` or a class between it and `$owner` overrides `$method`
     * WITHOUT forwarding to it: then `$owner`'s body never runs with `static`
     * bound to `$sub`. An override that calls `parent::$method(…)` keeps the
     * called class, so the specialization is reachable through it
     * ({@see $forwardsToParent}, recorded while the override was lowered —
     * its body is released by now).
     */
    private function overriddenBelow(string $owner, string $sub, string $method): bool
    {
        $low = \strtolower($method);
        $c = $sub;
        $guard = 0;
        while ($c !== '' && $c !== $owner && $guard < 256) {
            $cd = $this->classTable[$c] ?? null;
            if ($cd === null) { return false; }
            foreach ($cd->methodNames as $mn => $_) {
                if (\strtolower((string)$mn) !== $low) { continue; }
                return !isset($this->forwardsToParent[$c . '::' . $low]);
            }
            $c = $cd->parent;
            $guard = $guard + 1;
        }
        return false;
    }

    /**
     * The C symbol from a `#[Symbol('name')]` / `#[Ffi\Symbol('name')]`
     * attribute, or null when absent.
     *
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    /**
     * True when a param carries `#[RefOut]` / `#[Ffi\RefOut]` — a pure-output
     * by-ref param the caller may auto-vivify.
     *
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    /**
     * Out-param names declared by a function's `#[RefOut('a', 'b')]` attribute
     * (core semantics, `Manticore\Attr\RefOut`). Named at the function so the
     * marker survives both the `.sig` and the self-host parse — a param-position
     * attribute is dropped on both today.
     *
     * @param \Parser\Ast\AttributeNode[] $attributes
     * @return array<string,bool> name → true
     */
    private function refOutParamNames(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['RefOut', 'Attr\\RefOut',
                'Manticore\\Attr\\RefOut'])) { continue; }
            foreach ($this->attrArgs($attr) as $arg) {
                if ($arg->kind === 'StringLiteral') { $out[$this->strLitValue($arg)] = true; }
            }
        }
        return $out;
    }

    /**
     * The canonical function a `#[Overload('f')]` declaration overloads, or ''.
     *
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function overloadTarget(array $attributes): string
    {
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['Overload', 'Attr\\Overload',
                'Manticore\\Attr\\Overload'])) { continue; }
            foreach ($this->attrArgs($attr) as $arg) {
                if ($arg->kind === 'StringLiteral') { return \ltrim($this->strLitValue($arg), '\\'); }
            }
        }
        return '';
    }

    /** A param-position `#[RefOut]` (no arg — marks THIS param). Read through a
     *  typed `$p` so `->attributes` resolves by name, not a base offset. */
    private function paramHasRefOutAttr(\Parser\Ast\Param $p): bool
    {
        foreach ($p->attributes as $attr) {
            if ($this->attrIsOneOf($attr, ['RefOut', 'Attr\\RefOut',
                'Manticore\\Attr\\RefOut'])) { return true; }
        }
        return false;
    }

    /** Function-level `#[CellArg('a','b')]` → names of element-consuming array
     *  params (the portable form; a param attribute alone doesn't survive .sig). */
    /**
     * @param \Parser\Ast\AttributeNode[] $attributes
     * @return array<string, bool>
     */
    private function cellArgParamNames(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['CellArg', 'Attr\\CellArg',
                'Manticore\\Attr\\CellArg'])) { continue; }
            foreach ($this->attrArgs($attr) as $arg) {
                if ($arg->kind === 'StringLiteral') { $out[$this->strLitValue($arg)] = true; }
            }
        }
        return $out;
    }

    /** A param-position `#[CellArg]` (no arg — marks THIS param). */
    private function paramHasCellArgAttr(\Parser\Ast\Param $p): bool
    {
        foreach ($p->attributes as $attr) {
            if ($this->attrIsOneOf($attr, ['CellArg', 'Attr\\CellArg',
                'Manticore\\Attr\\CellArg'])) { return true; }
        }
        return false;
    }

    /** Param->cellArg via a typed param (self-host offset), for the .sig-carried flag. */
    private function paramCellArg(\Parser\Ast\Param $p): bool { return $p->cellArg; }

    /**
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function ffiSymbolOf(array $attributes): ?string
    {
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['Symbol', 'Ffi\\Symbol'])) { continue; }
            $args = $this->attrArgs($attr);
            if ($args === []) { continue; }
            $arg = $args[0];
            // Read `->value` through a StringLiteral-typed param: `$arg` is a
            // base-`Expr` here, and the subclass `value` field sits past the
            // base fields, so a base-typed read picks the wrong offset under
            // self-host (T5) → a garbage symbol name. The kind check above
            // proves it is a StringLiteral.
            if ($arg->kind === 'StringLiteral') { return $this->strLitValue($arg); }
        }
        return null;
    }

    /**
     * `#[Ffi\Library('name')]` → the native library this binding needs at link
     * time, or '' when absent. 'c' is carried through and dropped later, at the
     * one place that knows libc is implicit.
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function ffiLibraryOf(array $attributes): string
    {
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['Library', 'Ffi\\Library'])) { continue; }
            $args = $this->attrArgs($attr);
            if ($args === []) { continue; }
            $arg = $args[0];
            if ($arg->kind === 'NamedArg') { $arg = $this->namedArgValue($arg); }
            // Subclass-typed read — a base-`Expr` `->value` picks the wrong
            // offset under self-host (T5); the kind check proves the subclass.
            if ($arg->kind === 'StringLiteral') { return $this->strLitValue($arg); }
        }
        return '';
    }

    /**
     * True when a `#[Ffi\Weak]` attribute is present (extern_weak binding).
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function ffiIsWeak(array $attributes): bool
    {
        foreach ($attributes as $attr) {
            if ($this->attrIsOneOf($attr, ['Weak', 'Ffi\\Weak'])) { return true; }
        }
        return false;
    }

    /**
     * `#[Ffi\Variadic($fixed)]` → the NAMED-param count of a C variadic callee,
     * or -1 when the attribute is absent. The wrapper needs it to emit an LLVM
     * variadic call type; without one, the backend applies the fixed-arity ABI
     * and on Darwin arm64 (which passes varargs on the STACK) the callee reads
     * register garbage where it does `va_arg`.
     *
     * Accepts the positional form `#[Ffi\Variadic(2)]` and the named form
     * `#[Ffi\Variadic(fixed: 2)]`. `$arity` is the binding's declared parameter
     * count, so a count past the end is caught here rather than in LLVM.
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function ffiVariadicFixed(array $attributes, int $arity,
                                      \Parser\Ast\Span $span, string $fnName): int
    {
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['Variadic', 'Ffi\\Variadic'])) { continue; }
            $args = $this->attrArgs($attr);
            if ($args === []) {
                $this->attrFail('#[Ffi\\Variadic] on ' . $fnName
                    . '(): requires an integer literal argument', $span);
                return -1;
            }
            // Unwrap `fixed: 2` to its value; both reads go through a
            // subclass-typed accessor (a base-`Expr`-typed `->value` resolves
            // by the WRONG offset under self-host — T5).
            $arg = $args[0];
            if ($arg->kind === 'NamedArg') { $arg = $this->namedArgValue($arg); }
            // `-1` is a UnaryOp over an IntLiteral, not a literal. Fold it so a
            // negative count reports the RANGE error (what the author got wrong)
            // rather than "requires an integer literal".
            $negate = false;
            if ($arg->kind === 'UnaryOp' && $this->unaryOpOf($arg) === '-') {
                $negate = true;
                $arg = $this->unaryOperandOf($arg);
            }
            if ($arg->kind !== 'IntLiteral') {
                $this->attrFail('#[Ffi\\Variadic] on ' . $fnName
                    . '(): requires an integer literal argument', $span);
                return -1;
            }
            $fixed = $this->intLitValue($arg);
            if ($negate) { $fixed = -$fixed; }
            if ($fixed < 0 || $fixed > $arity) {
                $this->attrFail('#[Ffi\\Variadic(' . (string)$fixed . ')] on ' . $fnName
                    . '(): $fixed must be between 0 and the declared arity ('
                    . (string)$arity . ')', $span);
                return -1;
            }
            return $fixed;
        }
        return -1;
    }

    /**
     * The FUNCTION-level `#[Ffi\CType]` token — the C type of the binding's
     * RETURN — or '' when the attribute is absent.
     *
     * This is not cosmetic. A C-compiled callee returning `int` -1 does
     * `mov w0, #-1`, which zeroes x0's upper half, so an `i64` declare reads
     * 4294967295. That is how SSL_read's WANT_READ (-1) became a 4 GB length in
     * __mc_stream_fill and memmove'd off the end of the heap. Hand-written libc
     * syscall stubs happen to sign-extend (they write the full x0), which is why
     * only the C libraries — OpenSSL, PCRE2 — were exposed.
     * @param \Parser\Ast\AttributeNode[] $attributes
     */
    private function ffiCTypeToken(array $attributes, string $where,
                                   \Parser\Ast\Span $span): string
    {
        foreach ($attributes as $attr) {
            if (!$this->attrIsOneOf($attr, ['CType', 'Ffi\\CType'])) { continue; }
            $args = $this->attrArgs($attr);
            if ($args === []) {
                $this->attrFail('#[Ffi\\CType] on ' . $where
                    . ': requires a string literal argument', $span);
                return '';
            }
            // Read `->value` through a StringLiteral-typed accessor: a
            // base-`Expr`-typed read resolves by the WRONG offset under
            // self-host (T5). The kind check proves the subclass.
            $arg = $args[0];
            if ($arg->kind === 'NamedArg') { $arg = $this->namedArgValue($arg); }
            if ($arg->kind !== 'StringLiteral') {
                $this->attrFail('#[Ffi\\CType] on ' . $where
                    . ': requires a string literal argument', $span);
                return '';
            }
            return $this->strLitValue($arg);
        }
        return '';
    }

    /** A PARAMETER-position `#[Ffi\CType]` token, or '' when absent. */
    private function paramCTypeToken(\Parser\Ast\Param $p, string $where): string
    {
        return $this->ffiCTypeToken($this->paramAttrs($p), $where, $this->paramSpan($p));
    }

    /**
     * Validate a written `#[Ffi\CType]` token against the PHP type hint that
     * carries it, and answer the LLVM type the wrapper should declare. '' when
     * the token is rejected — the caller then falls back to the hint, so a
     * collected (analyze-mode) diagnostic does not also derail lowering.
     *
     * The carrier rules exist because the token and the hint describe the same
     * value from two sides, and a disagreement is always a bug: `#[CType('int')]`
     * on a `\Ffi\Ptr` return would sign-extend an address, which is the SSL_read
     * failure written down as a rule.
     */
    private function ffiResolveCType(string $token, ?string $hint, bool $isReturn,
                                     string $where, \Parser\Ast\Span $span): string
    {
        $llvm = \Compile\Mir\FfiCTypes::llvmType($token);
        if ($llvm === '') {
            $this->attrFail('#[Ffi\\CType(\'' . $token . '\')] on ' . $where
                . ': unknown C type. Known: ' . \Compile\Mir\FfiCTypes::tokens(), $span);
            return '';
        }
        if ($llvm === 'void' && !$isReturn) {
            $this->attrFail('#[Ffi\\CType(\'void\')] on ' . $where
                . ': void is a return type only', $span);
            return '';
        }
        // No hint declares no intent, so there is nothing to contradict.
        if ($hint === null) { return $llvm; }
        $carrier = $this->ffiCType($hint);
        $shown = \ltrim($hint, '\\');
        if ($carrier === 'ptr' && $llvm !== 'ptr') {
            // The SSL_read rule: a pointer carrier must never be narrowed or
            // sign-extended, and a PHP string is not a number either.
            $this->attrFail('#[Ffi\\CType(\'' . $token . '\')] on ' . $where
                . ': the declared type is ' . $shown
                . ', which carries a pointer — a pointer must not be extended or'
                . ' truncated (use \'ptr\', or drop the attribute)', $span);
            return '';
        }
        if ($carrier === 'void' && $llvm !== 'void') {
            $this->attrFail('#[Ffi\\CType(\'' . $token . '\')] on ' . $where
                . ': the declared type is void', $span);
            return '';
        }
        if ($carrier === 'double' && !\Compile\Mir\FfiCTypes::isFloat($token)) {
            $this->attrFail('#[Ffi\\CType(\'' . $token . '\')] on ' . $where
                . ': the declared type is float, which cannot carry a C ' . $token, $span);
            return '';
        }
        if (($carrier === 'i64' || $carrier === 'i1')
            && (\Compile\Mir\FfiCTypes::isFloat($token) || $llvm === 'void')) {
            $this->attrFail('#[Ffi\\CType(\'' . $token . '\')] on ' . $where
                . ': the declared type is ' . $shown . ', which cannot carry a C '
                . $token, $span);
            return '';
        }
        return $llvm;
    }

    /** Subclass-typed read of a StringLiteral's value (correct offset). */
    private function strLitValue(\Parser\Ast\StringLiteral $s): string { return $s->value; }

    /** Subclass-typed reads of a YieldExpr's fields (correct offsets — T5). */
    private function yieldKey(\Parser\Ast\YieldExpr $y): ?\Parser\Ast\Expr { return $y->key; }
    private function yieldValue(\Parser\Ast\YieldExpr $y): ?\Parser\Ast\Expr { return $y->value; }
    private function yieldFrom(\Parser\Ast\YieldExpr $y): bool { return $y->from; }

    /**
     * Register the bare-name alias of a namespaced function declared in source.
     * A name the compiler emits inline (`getenv`, `strlen`, …) is never aliased:
     * a lone `Ns\getenv` declaration would otherwise capture every global and
     * cross-namespace `getenv()` call, which php resolves to the builtin.
     */
    private function noteSourceFnAlias(string $fqn): void
    {
        $pos = \strrpos($fqn, '\\');
        if ($pos === false) { return; }
        $bare = \substr($fqn, $pos + 1);
        if ($this->isCodegenBuiltin($bare) || $this->isEmitterInlineName(\strtolower($bare))) { return; }
        $this->fnAliasByBare[$bare] = isset($this->fnAliasByBare[$bare]) ? '' : $fqn;
    }

    /**
     * Resolve a called function name. PHP resolves an unqualified call in
     * a namespace to the namespaced function if one exists, else falls back
     * to the global function / builtin. We keep the name when it's a known
     * user function; otherwise strip to the last segment so a namespaced
     * `ltrim()` reaches the global builtin instead of an undefined
     * `@manticore_Ns_ltrim`. A QUALIFIED source name (`A\f()`, `\A\f()`)
     * never falls back: `foo\A\f()` in namespace A is `A\foo\A\f`, defined
     * or not.
     */
    private function resolveCallName(string $name, bool $qualified = false): string
    {
        if (isset($this->fnDecls[$name])) { return $name; }
        if ($qualified && \str_contains($name, '\\')) { return $name; }
        $bare = $this->bareName($name);
        if ($bare !== $name && isset($this->fnDecls[$bare])) { return $bare; }
        // `use function` / global builtin: an unqualified call namespaced
        // at parse time (`Foo\free`) — or a global `\strncmp` — with no
        // matching decl resolves to the lone `*\<bare>` declaration (e.g.
        // FFI extern `Runtime\Libc\free`).
        $alias = $this->fnAliasByBare[$bare] ?? '';
        if ($alias !== '') { return $alias; }
        return $bare;
    }

    /** Sanitize a symbol for an LLVM identifier: `\` (namespace) → `_`. */
    private function sanitizeSym(string $name): string
    {
        $out = '';
        $n = \strlen($name);
        for ($i = 0; $i < $n; $i = $i + 1) {
            $c = \substr($name, $i, 1);
            if ($c === '\\') { $out .= '_'; continue; }
            // Same escape as {@see \Compile\Mir\Passes\EmitLlvm::mangle} — a php
            // identifier may hold any byte >= 0x80, an LLVM one may not.
            $b = \ord($c);
            if ($b >= 0x80) { $out .= '_u' . \strtoupper(\dechex($b)); continue; }
            $out .= $c;
        }
        return $out;
    }

    /** PHP type hint → LLVM C type for an FFI extern (mirrors AST ffiTypeFor). */
    private function ffiCType(?string $hint): string
    {
        if ($hint === null) { return 'ptr'; }
        $clean = \strtolower(\ltrim($hint, '?\\'));
        if ($clean === 'void')   { return 'void'; }
        if ($clean === 'bool')   { return 'i1'; }
        if ($clean === 'int')    { return 'i64'; }
        if ($clean === 'float' || $clean === 'double') { return 'double'; }
        // string / Ffi\Ptr / class names → opaque pointer.
        return 'ptr';
    }

    private function lowerUnary(\Parser\Ast\UnaryOp $e): Node
    {
        // `@expr` — suppression. Nothing in this runtime emits a diagnostic
        // except an explicit `trigger_error`, so `@` is a marker the operand's
        // lowering reads rather than a runtime state change: no counter, no
        // cost, and no depth to leak when the operand throws. The marker is
        // COUNTED, not set, so nested `@` (or `@` around an expression holding
        // several calls) behaves.
        if ($e->op === '@') {
            $this->silenceDepth = $this->silenceDepth + 1;
            $inner = $this->lowerExpr($e->operand);
            $this->silenceDepth = $this->silenceDepth - 1;
            return $inner;
        }
        $operand = $this->lowerExpr($e->operand);
        $op = $e->op;
        if ($op === '-') {
            if ($operand instanceof \Compile\Mir\IntConst && $operand->type->kind === Type::KIND_INT && $operand->value !== \PHP_INT_MIN) {
                // `-1` is a literal (a parameter default, a constant initializer: no ConstFold runs there)
                return new \Compile\Mir\IntConst(-$operand->value, Type::int_());
            }
            $type = $operand->type->kind === Type::KIND_FLOAT
                ? Type::float_() : Type::int_();
            return new Neg($operand, $type);
        }
        if ($op === '+') {
            return $operand;
        }
        if ($op === '!') {
            return new Not_($operand);
        }
        if ($op === '~') {
            return new BitNot_($operand, Type::int_());
        }
        // Throw expression (PHP 8.0): `$x ?? throw new E`, `fn() => throw …`,
        // `cond ? … : throw …`. The parser models it as a unary `throw`. It
        // never yields a value (a `never`-typed node); the enclosing
        // coalesce/ternary takes the sibling arm's type (see infer*).
        if ($op === 'throw') {
            return new Throw_($operand, Type::void());
        }
        // `print $x` — echo with a value: prints the operand, yields int 1.
        // Lowered to the `print` codegen builtin rather than a new node kind,
        // because a Call is already walked, cloned, typed and folded by every
        // pass; a new kind would mean touching all of them for no gain.
        if ($op === 'print') {
            return new Call('print', [$operand], Type::int_());
        }
        return $this->lowerFail('lower.unsupported', 'unsupported unary op ' . $op, $e->span,
            'MIR.lower: unsupported unary op ' . $op);
    }

    private function lowerDoWhile(\Parser\Ast\DoWhileStmt $stmt): DoWhile_
    {
        $body = $this->lowerBlockNode($stmt->body);
        $cond = $this->lowerExpr($stmt->condition);
        return new DoWhile_($body, $cond);
    }

    /**
     * `function (...) use (...) { }` → a top-level `__closure_N` fn
     * whose params are the captured vars (by value) followed by the
     * declared params. The expression value is a Closure_ holding the
     * captured values, packed into a heap struct at emit time.
     */
    private function lowerClosure(\Parser\Ast\Closure $expr): Node
    {
        $id = \spl_object_id($expr);
        if (!isset($this->closureStatics[$id])) {
            /** @var array<string, \Parser\Ast\StaticLocalDecl> $decls */
            $decls = [];
            $this->collectStaticDecls($expr->body->statements, $decls);
            if ($decls !== []) {
                return $this->lowerExpr($this->staticsFactory[$id] ??= $this->closureStaticsFactory($expr, $decls));
            }
        }
        $key = (string)\spl_object_id($expr) . '|' . $this->currentLowerClass;
        if ($this->inLsbCopy && isset($this->lsbFreeClosures[$key])) {
            return $this->closureValue($this->lsbFreeClosures[$key][0], $this->lsbFreeClosures[$key][1], []);
        }
        $saved = $this->readStaticScope;
        $this->readStaticScope = false;
        $node = $this->lowerClosureFresh($expr);
        $this->noteLsbFreeClosure($key, $saved);
        return $node;
    }

    /**
     * Closures whose statics are captures ({@see closureStaticsFactory}), by object id: static name → whether its initialiser
     * runs on the first call. The factories hold the closures, so an id is never reused.
     * @var array<int, array<string, bool>>
     */
    private array $closureStatics = [];

    /** @var array<int, \Parser\Ast\Invoke> */
    private array $staticsFactory = [];

    /** @var array<int, bool> the factory closures themselves: invisible in `__FUNCTION__` */
    private array $isStaticsFactory = [];

    /** @var array<string, bool> {@see $closureStatics} of the closure body being lowered */
    private array $boundStatics = [];

    /**
     * Each closure OBJECT has its own `static` variables, so they cannot be one global of the body. `function () use ($u) {
     * static $s = I; … }` lowers as `(function () use ($u) { $s = I; return function () use ($u, &$s) { … }; })()`: a
     * fresh box per evaluation of the literal. An initialiser that is no literal runs on the first call, under a flag.
     *
     * ponytail: bindTo() / clone share the box, php copies the current values; needs a copying bind to differ.
     *
     * @param array<string, \Parser\Ast\StaticLocalDecl> $decls
     */
    private function closureStaticsFactory(\Parser\Ast\Closure $c, array $decls): \Parser\Ast\Expr
    {
        $span = $c->span;
        $uses = $c->uses;
        $stmts = [];
        /** @var array<string, bool> $late */
        $late = [];
        foreach ($decls as $name => $d) {
            $k = $d->default === null ? 'NullLiteral' : $d->default->kind;
            $late[$name] = !\str_ends_with($k, 'Literal');
            $init = $d->default === null || $late[$name] ? \Parser\Ast\Expr::null($span) : $d->default;
            $stmts[] = \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable($name, $span), $init, $span), $span);
            $uses[] = new \Parser\Ast\ClosureUse($name, true, $span);
            if ($late[$name]) {
                $flag = '__stf_' . $name;
                $stmts[] = \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable($flag, $span), \Parser\Ast\Expr::bool(false, $span), $span), $span);
                $uses[] = new \Parser\Ast\ClosureUse($flag, true, $span);
            }
        }
        $inner = \Parser\Ast\Expr::closure($c->isStatic, $c->params, $uses, $c->returnType, $c->body, $span, $c->returnsByRef);
        $this->closureStatics[\spl_object_id($inner)] = $late;
        $stmts[] = \Parser\Ast\Stmt::return_($inner, $span);
        $outer = \Parser\Ast\Expr::closure($c->isStatic, [], $c->uses, '\\Closure', new \Parser\Ast\Block($stmts, $span), $span);
        $this->isStaticsFactory[\spl_object_id($outer)] = true;
        return \Parser\Ast\Expr::invoke($outer, [], $span);
    }

    /**
     * The `static` declarations of a body, nested blocks included; a nested closure, function or class has its own.
     * @param \Parser\Ast\Stmt[] $stmts
     * @param array<string, \Parser\Ast\StaticLocalDecl> $out
     */
    private function collectStaticDecls(array $stmts, array &$out): void
    {
        foreach ($stmts as $s) {
            $k = $s->kind;
            if ($s instanceof \Parser\Ast\StaticLocalStmt) {
                foreach ($s->decls as $d) { $out[$d->name] = $d; }
            } elseif ($s instanceof \Parser\Ast\IfStmt) {
                $this->collectStaticDecls($s->then->statements, $out);
                foreach ($s->elseifs as $ei) { $this->collectStaticDecls($ei->body->statements, $out); }
                if ($s->else !== null) { $this->collectStaticDecls($s->else->statements, $out); }
            } elseif ($k === 'While' || $k === 'DoWhile' || $k === 'For' || $k === 'Foreach') {
                $this->collectStaticDecls($s->body->statements, $out);
            } elseif ($s instanceof \Parser\Ast\TryCatchStmt) {
                $this->collectStaticDecls($s->try->statements, $out);
                foreach ($s->catches as $c) { $this->collectStaticDecls($c->body->statements, $out); }
                if ($s->finally !== null) { $this->collectStaticDecls($s->finally->statements, $out); }
            } elseif ($s instanceof \Parser\Ast\SwitchStmt) {
                foreach ($s->cases as $c) { $this->collectStaticDecls($c->body, $out); }
            }
        }
    }

    /**
     * After a closure literal of a method's own lowering: one that read nothing of the late-static scope and captures
     * at most `$this` (the same value and type in every copy) is shared by the method's LSB copies instead of lowered
     * again per descendant. A captured local may type differently in a copy, and the closure body is typed from one site.
     */
    private function noteLsbFreeClosure(string $key, bool $saved): void
    {
        [$id, $caps] = $this->lastClosureShape;
        if (!$this->inLsbCopy && !$this->readStaticScope && ($caps === [] || $caps === ['this'])) {
            $this->lsbFreeClosures[$key] = [$id, $caps];
        }
        $this->readStaticScope = $saved || $this->readStaticScope;
    }

    private function lowerClosureFresh(\Parser\Ast\Closure $expr): Node
    {
        $capNames = [];
        $capByRef = [];
        $myArrayCaps = [];
        foreach ($expr->uses as $u) {
            $capNames[] = $u->name; $capByRef[$u->name] = $u->byRef;
            if (!$u->byRef && $this->enclosingArrayName($u->name)) { $myArrayCaps[$u->name] = true; }
        }
        $savedArrayCaps = $this->currentArrayCaps;
        $this->currentArrayCaps = $myArrayCaps;
        // Isolate the generator flag: a yield inside this closure marks the
        // closure, not the enclosing function.
        $savedSawYield = $this->sawYield;
        $this->sawYield = false;
        // Same isolation for the parameter scope: a closure has its OWN
        // parameters, so `func_num_args()` inside one must not answer for the
        // enclosing function. Restored after, because the enclosing body keeps
        // lowering once this expression is done.
        $savedParams = $this->currentLowerParams;
        $savedParamHints = $this->currentLowerParamHints;
        $savedVariadic = $this->currentLowerVariadic;
        $savedRetToFloat = $this->currentRetToFloat;
        $savedRefParams = $this->currentRefParamNames;
        $savedSawFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = false;
        $this->setCurrentLowerParams($expr->params, $expr->returnType, (bool)($expr->returnsByRef ?? false));
        $savedHasThis = $this->currentLowerFnHasThis;
        if ($expr->isStatic) { $this->currentLowerFnHasThis = false; }
        $savedClosureMagic = $this->closureMagic;
        if (!isset($this->isStaticsFactory[\spl_object_id($expr)])) { $this->closureMagic = $this->closureMagicName($expr->span); }
        $savedBoundStatics = $this->boundStatics;
        $this->boundStatics = $this->closureStatics[\spl_object_id($expr)] ?? [];
        $savedInStaticClosure = $this->lowerInStaticClosure;
        $this->lowerInStaticClosure = (bool)$expr->isStatic;
        $this->lowerClosureDepth = $this->lowerClosureDepth + 1;
        $this->enterClosureFrame();
        $body = $this->withIntToFloatPrologue($this->lowerBlockNode($expr->body), $expr->params);
        $this->leaveClosureFrame();
        $this->lowerClosureDepth = $this->lowerClosureDepth - 1;
        $this->lowerInStaticClosure = $savedInStaticClosure;
        $this->closureMagic = $savedClosureMagic;
        $this->boundStatics = $savedBoundStatics;
        $this->currentLowerFnHasThis = $savedHasThis;
        $isGen = $this->sawYield;
        $this->sawYield = $savedSawYield;
        $clUsesFa = $this->sawFuncArgs;
        if ($clUsesFa) {
            $body = $this->withFuncArgsPrologue($body, \count($expr->params));
        }
        $this->sawFuncArgs = $savedSawFuncArgs;
        $this->currentLowerParams = $savedParams;
        $this->currentLowerParamHints = $savedParamHints;
        $this->currentLowerVariadic = $savedVariadic;
        $this->currentRetToFloat = $savedRetToFloat;
        $this->currentArrayCaps = $savedArrayCaps;
        $this->currentRefParamNames = $savedRefParams;
        return $this->finishClosure($capNames, $expr->params, $body, $expr->returnType, $capByRef, $isGen,
            (bool)($expr->returnsByRef ?? false), $clUsesFa, $this->partialScopes[\spl_object_id($expr)] ?? null, false, $expr->isStatic);
    }

    /** The class a by-value param of the scope being lowered is declared as, '' when it is no plain class. */
    private function paramClassHint(string $name): string
    {
        $i = \array_search($name, $this->currentLowerParams, true);
        if ($i === false) { return ''; }
        $h = \ltrim((string)($this->currentLowerParamHints[$i] ?? ''), '\\');
        return isset($this->classDecls[$h]) ? $h : '';
    }

    /** @param \Parser\Ast\Expr[] $args */
    private function hasNamedArg(array $args): bool
    {
        foreach ($args as $a) {
            if ($a->kind === 'NamedArg') { return true; }
        }
        return false;
    }

    /** @param \Parser\Ast\Expr[] $args */
    private function spreadVariableArg(array $args): bool
    {
        foreach ($args as $a) {
            if ($a->kind === 'Spread' && $a->value->kind === 'Variable') { return true; }
        }
        return false;
    }

    /** Whether `$name`, read in the scope being lowered, is a bare-`array` param or a capture of one. */
    private function enclosingArrayName(string $name): bool
    {
        $i = \array_search($name, $this->currentLowerParams, true);
        if ($i !== false) { return $this->isBareArrayHint($this->currentLowerParamHints[$i] ?? ''); }
        return isset($this->currentArrayCaps[$name]);
    }

    private function lowerArrowFn(\Parser\Ast\ArrowFn $expr): Node
    {
        $key = (string)\spl_object_id($expr) . '|' . $this->currentLowerClass;
        if ($this->inLsbCopy && isset($this->lsbFreeClosures[$key])) {
            return $this->closureValue($this->lsbFreeClosures[$key][0], $this->lsbFreeClosures[$key][1], []);
        }
        $saved = $this->readStaticScope;
        $this->readStaticScope = false;
        $node = $this->lowerArrowFnFresh($expr);
        $this->noteLsbFreeClosure($key, $saved);
        return $node;
    }

    private function lowerArrowFnFresh(\Parser\Ast\ArrowFn $expr): Node
    {
        // Arrow fns capture every free variable by value.
        $paramNames = [];
        foreach ($expr->params as $p) { $paramNames[$p->name] = true; }
        $free = [];
        $seen = [];
        foreach ($this->collectVars($expr->body) as $v) {
            if (isset($paramNames[$v])) { continue; }
            if (isset($seen[$v])) { continue; }
            $seen[$v] = true;
            $free[] = $v;
        }
        // Its own parameter scope, like a full closure — see lowerClosure.
        $savedParams = $this->currentLowerParams;
        $savedParamHints = $this->currentLowerParamHints;
        $savedVariadic = $this->currentLowerVariadic;
        $savedRetToFloat = $this->currentRetToFloat;
        $savedRefParams = $this->currentRefParamNames;
        $savedSawFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = false;
        // A yield in the body makes it a GENERATOR, exactly as in a closure:
        // `fn() => yield 42` is `function () { return yield 42; }`, which php
        // runs as one. Saved and restored around the body the way
        // {@see lowerClosure} does it, so an arrow fn inside a generator does
        // not claim its enclosing function's yield.
        $savedSawYield = $this->sawYield;
        $this->sawYield = false;
        $this->setCurrentLowerParams($expr->params, $expr->returnType, (bool)($expr->returnsByRef ?? false));
        $savedHasThis = $this->currentLowerFnHasThis;
        if ($expr->isStatic) { $this->currentLowerFnHasThis = false; }
        $savedClosureMagic = $this->closureMagic;
        $this->closureMagic = $this->closureMagicName($expr->span);
        $savedInStaticClosure = $this->lowerInStaticClosure;
        $this->lowerInStaticClosure = (bool)$expr->isStatic;
        $this->lowerClosureDepth = $this->lowerClosureDepth + 1;
        $this->enterClosureFrame();
        $body = new Block([new Return_($this->lowerReturnValue($expr->body), Type::void())], Type::void());
        $body = $this->withIntToFloatPrologue($body, $expr->params);
        $this->leaveClosureFrame();
        $this->lowerClosureDepth = $this->lowerClosureDepth - 1;
        $this->lowerInStaticClosure = $savedInStaticClosure;
        $this->closureMagic = $savedClosureMagic;
        $this->currentLowerFnHasThis = $savedHasThis;
        $afIsGen = $this->sawYield;
        $this->sawYield = $savedSawYield;
        $afUsesFa = $this->sawFuncArgs;
        if ($afUsesFa) {
            $body = $this->withFuncArgsPrologue($body, \count($expr->params));
        }
        $this->sawFuncArgs = $savedSawFuncArgs;
        $this->currentLowerParams = $savedParams;
        $this->currentLowerParamHints = $savedParamHints;
        $this->currentLowerVariadic = $savedVariadic;
        $this->currentRetToFloat = $savedRetToFloat;
        $this->currentRefParamNames = $savedRefParams;
        // An arrow fn has no captures list — that argument stays at its default.
        return $this->finishClosure($free, $expr->params, $body, $expr->returnType, [], $afIsGen,
            (bool)($expr->returnsByRef ?? false), $afUsesFa, null, false, $expr->isStatic);
    }

    /** Whether the lowered node tree reads the local `$this`. */
    private function nodeReadsThis(Node $n): bool
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL && $n->name === 'this') {
            return true;
        }
        foreach (Walk::children($n) as $c) {
            if ($this->nodeReadsThis($c)) { return true; }
        }
        return false;
    }

    /**
     * Materialise the CLI superglobals `$argv` / `$argc` at the top of
     * `__main` when the program reads them (and does not assign them first).
     * `$argv` comes from the `__mc_argv` prelude helper (a string[] built from
     * the captured process argv); `$argc` from the `__mir_argc` builtin. PHP's
     * CLI SAPI always defines both — mirroring that lets `getopt()` and plain
     * `$argv[1]` work without a manual `global`.
     *
     * @param Node[] $mainStmts
     * @return Node[]
     */
    /**
     * A top-level variable IS the global of the same name. For every name a
     * function `global`-imports and that `__main` also touches, prepend a
     * `StaticLocalDecl_` binding it to the shared `@g_<name>` cell — so a
     * top-level `$g = 5` writes that cell (visible inside the function) instead
     * of a frame local that DeadStore would drop as write-only.
     *
     * @param \Compile\Mir\Node[] $mainStmts
     * @return \Compile\Mir\Node[]
     */
    /**
     * Drain the shutdown queue at the END of `__main`'s body — before the
     * scope's releases, and therefore before the destructors of everything
     * still alive.
     *
     * php's order is: registered shutdown functions first, then the remaining
     * objects are destroyed. The queue already runs from an `atexit` hook, but
     * atexit fires AFTER main returns, by which point the trailing
     * `mem_rc_release`s have already run every destructor — so `$kernel`'s
     * __destruct beat Kernel::terminate, and a doctrine or monolog flush
     * registered at shutdown found its subject already torn down.
     *
     * The atexit hook stays: it is what covers `exit()` and the uncaught path.
     * `__mc_run_shutdown` is idempotent (`$shutdownRan`), so on a normal return
     * this call wins and the hook is a no-op.
     *
     * Inserted BEFORE a trailing top-level `return` — appending after it would
     * be dead code, and a top-level return is a real shape here.
     *
     * @param \Compile\Mir\Node[] $mainStmts
     * @return \Compile\Mir\Node[]
     */
    private function injectShutdownDrain(array $mainStmts): array
    {
        if (!$this->module->needsErrorHandlers) { return $mainStmts; }
        $drain = new Call('__mc_run_shutdown', [], Type::void());
        $n = \count($mainStmts);
        $last = $n > 0 ? $mainStmts[$n - 1] : null;
        if ($last !== null && $last->kind === Node::KIND_RETURN) {
            $out = [];
            for ($i = 0; $i < $n - 1; $i = $i + 1) { $out[] = $mainStmts[$i]; }
            $out[] = $drain;
            $out[] = $last;
            return $out;
        }
        $mainStmts[] = $drain;
        return $mainStmts;
    }

    /**
     * @param Node[] $mainStmts
     * @return Node[]
     */
    private function injectGlobalDecls(array $mainStmts): array
    {
        $pre = [];
        $want = [];
        foreach ($this->module->globalVarNames as $gname) { $want[$gname] = true; }
        $touched = [];
        foreach ($mainStmts as $s) { $this->collectTouchedLocals($s, $want, false, $touched); }
        foreach ($this->module->globalVarNames as $gname) {
            $used = isset($touched[$gname]);
            if ($used) {
                $pre[] = new StaticLocalDecl_($gname, '@g_' . $gname, '', null, Type::int_());
            }
        }
        if ($pre === []) { return $mainStmts; }
        foreach ($mainStmts as $s) { $pre[] = $s; }
        return $pre;
    }

    /** @param array<string, bool> $out names bound to a module cell by `global $x` / `static $x` */
    private function collectGlobalDeclNames(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) { $out[$this->asStaticDecl($n)->name] = true; }
        foreach (Walk::children($n) as $c) { $this->collectGlobalDeclNames($c, $out); }
    }

    private function asStaticDecl(StaticLocalDecl_ $n): StaticLocalDecl_ { return $n; }

    /**
     * A loop variable that is a global (`foreach ($a as $action)` at a file's top
     * level, where `$action` is also some function's `global $action`) has no
     * stack slot: the module cell is its storage. The loop binds a fresh local
     * and the body opens by assigning it, which every store path already writes
     * through the cell — left alone, the loop filled an alloca and every read of
     * the name answered the cell's NULL (WordPress default-filters.php hooked
     * its counters on hook "").
     *
     * @param array<string, bool> $globals
     */
    private function rebindGlobalForeachVars(Node $n, array $globals): void
    {
        if ($n->kind === Node::KIND_FOREACH) {
            $fe = self::asForeachNode($n);
            if (!$fe->byRef) {
                $pre = [];
                if (isset($globals[$fe->valueVar])) {
                    $tmp = '__fev' . (string)$this->destrCounter;
                    $this->destrCounter = $this->destrCounter + 1;
                    $pre[] = new StoreLocal($fe->valueVar, new LoadLocal($tmp, Type::unknown()), Type::unknown());
                    $fe->valueVar = $tmp;
                }
                $kv = $fe->keyVar;
                if ($kv !== null && isset($globals[$kv])) {
                    $tmp = '__fek' . (string)$this->destrCounter;
                    $this->destrCounter = $this->destrCounter + 1;
                    $pre[] = new StoreLocal($kv, new LoadLocal($tmp, Type::unknown()), Type::unknown());
                    $fe->keyVar = $tmp;
                }
                if ($pre !== []) {
                    foreach ($fe->body->stmts as $bs) { $pre[] = $bs; }
                    $fe->body->stmts = $pre;
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->rebindGlobalForeachVars($c, $globals); }
    }

    /**
     * One walk: record into $out every name in $want that the tree loads or stores
     * (and, with $aliases, binds by reference) — the union of nodeReadsLocal,
     * nodeWritesLocal and nodeAliasesLocal over all of $want at once.
     *
     * @param array<string, bool> $want
     * @param array<string, bool> $out
     */
    private function collectTouchedLocals(Node $n, array $want, bool $aliases, array &$out): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_LOAD_LOCAL || $k === Node::KIND_STORE_LOCAL) {
            if (isset($want[$n->name])) { $out[$n->name] = true; }
        } elseif ($aliases) {
            if ($k === Node::KIND_REF_ALIAS) {
                if (isset($want[$n->target])) { $out[$n->target] = true; }
                if (isset($want[$n->source])) { $out[$n->source] = true; }
            } elseif ($k === Node::KIND_REF_ADDR || $k === Node::KIND_REF_BIND) {
                if (isset($want[$n->target])) { $out[$n->target] = true; }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectTouchedLocals($c, $want, $aliases, $out); }
    }

    /** Whether the node tree reads the named local (LoadLocal). */
    private function nodeReadsLocal(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL && $n->name === $name) {
            return true;
        }
        foreach (Walk::children($n) as $c) {
            if ($this->nodeReadsLocal($c, $name)) { return true; }
        }
        return false;
    }

    /**
     * Whether the node tree binds the named local BY REFERENCE, on either side.
     *
     * A reference node names its participants as plain STRINGS
     * ({@see \Compile\Mir\RefAlias_}), so neither a LoadLocal nor a StoreLocal
     * is ever emitted for them and the two scanners above are blind to the
     * position. `$session = &$_SESSION;` in symfony's NativeSessionStorage is
     * the whole of that function's use of the superglobal, so the demand scan
     * saw nothing, no cell was bound, and the program was refused with
     * `dangling local $_SESSION read`.
     */
    private function nodeAliasesLocal(Node $n, string $name): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_REF_ALIAS) {
            if ($n->target === $name || $n->source === $name) { return true; }
        } elseif ($k === Node::KIND_REF_ADDR || $k === Node::KIND_REF_BIND) {
            if ($n->target === $name) { return true; }
        }
        foreach (Walk::children($n) as $c) {
            if ($this->nodeAliasesLocal($c, $name)) { return true; }
        }
        return false;
    }

    /** Whether the node tree assigns the named local (StoreLocal). */
    private function nodeWritesLocal(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) {
            return true;
        }
        foreach (Walk::children($n) as $c) {
            if ($this->nodeWritesLocal($c, $name)) { return true; }
        }
        return false;
    }

    // Pin foreach-var helper structs (not Expr/Stmt subclasses) to their concrete
    // type before reading fields — a bare array element read resolves the wrong
    // offset under self-host (the poly-prop trap). Used by the usage-inference scan.

    /**
     * `foo(...)` first-class callable → a 0-capture closure whose body
     * forwards to `foo`. Reuses the closure machinery so `$f(args)`
     * invokes it like any other closure.
     */
    private function lowerFcc(string $fnName): Node
    {
        $decl = $this->fnDecls[$fnName] ?? null;
        // A stdlib extern is registered under its FQN (`Runtime\Libc\strcasecmp`)
        // with only a bare-name ALIAS, so the bare lookup above misses and the
        // unary fallback below built `fn($a) => strcasecmp($a)` for a
        // two-parameter function. The wrapper then took ONE arg while the
        // comparator was invoked with two — array_diff_ukey($a,$b,'strcasecmp')
        // SIGSEGV'd. Resolve through the same alias path the BODY call uses.
        $target = $fnName;
        if ($decl === null) {
            $resolved = $this->resolveCallName($fnName);
            if ($resolved !== $fnName && isset($this->fnDecls[$resolved])) {
                $decl = $this->fnDecls[$resolved];
                $target = $resolved;
            }
        }
        if ($decl === null && \Manticore\CompileArgs::$backend === 'native') {
            // a builtin the native backend routes to a prelude stand-in (`property_exists` → `__nat_property_exists`): the stand-in's
            // own parameters, not the unary guess below
            $route = \Compile\Native\Routes::ROUTES[\strtolower(\ltrim($fnName, '\\'))] ?? '';
            if ($route !== '' && isset($this->fnDecls[$route])) {
                $decl = $this->fnDecls[$route];
                $target = $route;
            }
        }
        if ($decl === null) {
            // Builtin / unknown target — best-effort unary wrapper closure
            // `fn($a) => name($a)`. Covers scalar builtins (strtoupper/strlen/
            // abs/…); a builtin with a different arity won't match (rare as a
            // stored value — the pipe / direct-call paths handle those).
            [$mir, $loads] = $this->fccParamsAndArgs(null);
            $body = new Call($this->resolveCallName($fnName), $loads, Type::unknown());
            $node = $this->buildClosureNode($mir, [], [], [], $body, Type::unknown());
            $this->tagFcc('f:' . \strtolower($this->resolveCallName($fnName)));
            return $node;
        }
        $callArgs = [];
        foreach ($decl->params as $p) {
            $callArgs[] = new LoadLocal($p->name, $this->lowerTypeHint($p->typeHint));
        }
        $ret = $this->lowerTypeHint($decl->returnType);
        $call = new Call($target, $callArgs, $ret);
        $body = new Block([new Return_($call, Type::void())], Type::void());
        $node = $this->finishClosure([], $decl->params, $body, $decl->returnType);
        $this->tagFcc('f:' . \strtolower($target));
        return $node;
    }

    /**
     * `Closure::fromCallable([$recv, 'm'])` over an untyped local: an
     * OBJECT receiver builds the same method shim `$recv->m(...)` does — php's
     * fake closure, `==` to it — and a class-name string takes the runtime
     * wrapper. The receiver is evaluated once. Null for any other argument.
     */
    private function fromCallableArrayLit(\Parser\Ast\Expr $arg): ?Node
    {
        if ($arg->kind !== 'ArrayLit') { return null; }
        $els = $this->arrayLitElements($arg);
        if (\count($els) !== 2) { return null; }
        $recvE = $this->elemValue($els[0]);
        $methE = $this->elemValue($els[1]);
        if ($methE->kind !== 'StringLiteral' || $recvE->kind !== 'Variable') { return null; }
        $recvN = $this->lowerExpr($recvE);
        // A typed receiver whose method lowering could not resolve (`__call`)
        // keeps the runtime wrapper's by-name dispatch.
        if (($recvN->type->class ?? '') !== '') { return null; }
        $m = $this->strLitValue($methE);
        $tmp = '__fcr_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $cond = new Call('is_object', [new StoreLocal($tmp, $recvN, $recvN->type)], Type::bool_());
        $fake = $this->synthMethodClosure(new LoadLocal($tmp, $recvN->type), $m);
        $this->needsClosureFrom = true;
        $arr = $this->lowerExpr(\Parser\Ast\Expr::arrayLit([
            new \Parser\Ast\ArrayElement(null, \Parser\Ast\Expr::variable($tmp, $arg->span)),
            new \Parser\Ast\ArrayElement(null, $methE),
        ], $arg->span));
        $rt = new Call('__mc_closure_from', [$arr], Type::closure());
        // The shim passes through the same identity call, so both arms are
        // `closure`: an `obj<__closure_N>` arm joined the ternary to unknown,
        // and `==` on an unknown word compares carriers.
        return new Ternary($cond, new Call('__mc_closure_from', [$fake], Type::closure()), $rt, Type::closure());
    }

    /**
     * Mark the closure just built as php's FAKE closure (first-class callable /
     * Closure::fromCallable) of `$id`: two of them are `==` when the ids and the
     * captured receiver agree ({@see FunctionDef::$fccIdentity}).
     */
    private function tagFcc(string $id): void
    {
        $this->module->functions[\count($this->module->functions) - 1]->fccIdentity = $id;
    }

    /**
     * MIR call-params + their LoadLocal arg nodes for a synthesised callable
     * wrapper. `null` declParams (unknown arity, e.g. a builtin) falls back to
     * a single cell param. Returns `[Param[], Node[]]`.
     * @param \Parser\Ast\Param[]|null $declParams
     */
    private function fccParamsAndArgs(?array $declParams, ?string $defaultScope = null): array
    {
        $mir = [];
        $loads = [];
        if ($declParams !== null) {
            foreach ($declParams as $p) {
                $t = ($p->variadic ?? false)
                    ? $this->variadicPackType($p)
                    : $this->lowerParamType($p->typeHint);
                $fp = new Param(name: $p->name, type: $t, byRef: $this->paramBindsByRef($p), variadic: (bool)($p->variadic ?? false),
                    default: $this->lowerParamDefault($p, $defaultScope));
                $fp->arrayHinted = $this->isBareArrayHint($p->typeHint) || $t->isArray();
                $fp->nullHinted = $this->isNullableHint($p->typeHint);
                $fp->refPack = $this->paramIsRefPack($p);
                $mir[] = $fp;
                $loads[] = new LoadLocal($p->name, $t);
            }
        } else {
            $mir[] = new Param(name: '__fa0', type: Type::cell(), byRef: false, variadic: false);
            $loads[] = new LoadLocal('__fa0', Type::cell());
        }
        return [$mir, $loads];
    }

    /** Closure forwarding to the static method `$class::$method` (LSB scope
     *  `$scope`). Shared by `C::m(...)` and `["C","m"]` callable coercion. */
    private function synthStaticClosure(string $class, string $method, string $scope): Node
    {
        /** @var \Parser\Ast\Param[]|null $resolvedParams */
        $resolvedParams = null;
        if ($class !== '') { $resolvedParams = $this->resolveMethodParams($class, $method); }
        /** @var \Parser\Ast\Param[] $declParams */
        $declParams = [];
        $loads = [];
        // Keep the nullable result narrowed by an explicit branch. A ternary or
        // `?? []` here lifts the array arm through the self-host cell ABI; the
        // later foreach then passes that boxed cell as a raw array pointer and
        // faults in __mir_array_live_len during large Composer lowering.
        if ($resolvedParams !== null) {
            foreach ($resolvedParams as $p) {
                $declParams[] = $p;
                $loads[] = new LoadLocal($p->name, $this->lowerTypeHint($p->typeHint));
            }
        }
        $call = new StaticCall_($class, $method, $loads, Type::unknown(), $scope);
        $body = new Block([new Return_($call, Type::void())], Type::void());
        $node = $this->finishClosure([], $declParams, $body, null, [], false, false, false, $class,
            $this->methodDeclaresErasedArray($class, $method));
        $this->module->functions[\count($this->module->functions) - 1]->fccTarget = $method;
        $this->module->functions[\count($this->module->functions) - 1]->fccTargetClass = $class;
        $this->tagFcc('s:' . \strtolower(\ltrim($class, '\\')) . '::' . \strtolower($method));
        return $node;
    }

    /** Closure capturing `$recv` and forwarding to `$recv->$method(...)`.
     *  Shared by `$o->m(...)` and `[$o,"m"]` callable coercion. */
    private function synthMethodClosure(Node $recv, string $method): Node
    {
        $cls = $recv->type->class ?? '';
        // An if-guard, NOT `$cls!=='' ? resolveMethodParams(…) : null`: a ternary
        // pairing an array arm with null lifts to a CELL ({@see InferTypes::
        // nullableOf} — correct for `is_null`/`gettype` on a local), but this
        // value goes to `fccParamsAndArgs(?array $p)`, a bare-`array` param that
        // reads RAW — a cell there faults. The if keeps `$declParams` a raw
        // `?array`. (The `?array` return-narrowing this pass now does made the
        // arm concrete, which is what triggers the ternary's cell-lift.)
        $declParams = null;
        // `$this` is untyped until inference, but lowering knows whose method it
        // is in: the static class of this copy, else the declaring one. Without
        // it `$c = $this->m(...); $c('a', 'b')` took the one-param shim below
        // and called `m('a')` — php-cs-fixer's worker-crash callback lost its
        // reason.
        if ($cls === '' && $recv instanceof LoadLocal && $recv->name === 'this') {
            $this->readStaticScope = true;
            $cls = $this->currentStaticClass !== '' ? $this->currentStaticClass : $this->currentLowerClass;
        }
        if ($cls !== '') { $declParams = $this->resolveMethodParams($cls, $method); }
        if ($declParams === null) {
            // Any other receiver has no class before inference: the shim is a
            // placeholder {@see ResolveMethodFcc} rebuilds from the method's own
            // parameters once the receiver is typed.
            // Until then (and for good on an interface / abstract / erased
            // receiver) it forwards EVERY argument: a variadic pass-through,
            // never an arity cut.
            $mir = [new Param(name: '__fa', type: Type::vec(Type::cell()), byRef: false, variadic: true)];
            $loads = [new Spread_(new LoadLocal('__fa', Type::vec(Type::cell())), Type::unknown())];
            $body = new MethodCall_(new LoadLocal("__frecv", $recv->type), $method, $loads, Type::unknown());
            $node = $this->buildClosureNode($mir, ['__frecv'], [$recv->type], [$recv], $body, Type::unknown());
            $this->module->functions[\count($this->module->functions) - 1]->fccMethod = $method;
            $this->module->functions[\count($this->module->functions) - 1]->fccTarget = $method;
            $this->tagFcc('m:' . \strtolower($method));
            return $node;
        }
        [$mir, $loads] = $this->fccParamsAndArgs($declParams, $cls);
        $body = new MethodCall_(new LoadLocal("__frecv", $recv->type), $method, $loads, Type::unknown());
        $node = $this->buildClosureNode($mir, ['__frecv'], [$recv->type], [$recv], $body, Type::unknown(),
            $cls !== '' && $this->methodDeclaresErasedArray($cls, $method), $declParams);
        $this->module->functions[\count($this->module->functions) - 1]->fccTarget = $method;
        $this->module->functions[\count($this->module->functions) - 1]->fccTargetClass = $cls;
        $this->tagFcc('m:' . \strtolower($method));
        return $node;
    }

    /** `$recv->$name(...)` with a RUNTIME method name: a variadic closure forwarding to the dynamic call. */
    private function synthDynMethodClosure(Node $recv, Node $name): Node
    {
        $mir = [new Param(name: '__fa', type: Type::vec(Type::cell()), byRef: false, variadic: true)];
        $dyn = new DynProp_(new LoadLocal('__frecv', $recv->type), new LoadLocal('__fname', $name->type), Type::cell());
        $dyn->scope = $this->currentLowerClass;
        $body = new Invoke_($dyn, [new Spread_(new LoadLocal('__fa', Type::vec(Type::cell())), Type::unknown())], Type::unknown());
        return $this->buildClosureNode($mir, ['__frecv', '__fname'], [$recv->type, $name->type], [$recv, $name], $body, Type::unknown());
    }

    /**
     * A string callable `"fn"` / `"C::m"` applied to `$astArgs`.
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function lowerStringCallable(string $name, array $astArgs): Node
    {
        $cc = \strpos($name, '::');
        if ($cc !== false && $cc > 0) {
            $args = [];
            foreach ($astArgs as $a) { $args[] = $this->lowerExpr($a); }
            $cls = \ltrim(\substr($name, 0, $cc), '\\');
            return new StaticCall_($cls, \substr($name, $cc + 2), $args, Type::unknown(), $cls);
        }
        // Route through lowerCallArgs (not bare lowerExpr) so the callee's
        // #[RefOut] out-params auto-vivify — `('preg_match')($p, $s, $matches)`
        // must define $matches by ref exactly like a direct `preg_match(...)`.
        $resolved = $this->resolveCallName($name);
        // The closed-world name lookups are folded in lowerCallExpr; `$f = 'is_callable'; $f('strlen')` must meet them too.
        $lcResolved = \strtolower(\ltrim($resolved, '\\'));
        if (\count($astArgs) > 0 && ($lcResolved === 'is_callable' || $lcResolved === 'function_exists')) {
            return $this->lowerExpr(\Parser\Ast\Expr::call($lcResolved, $astArgs, $astArgs[0]->span));
        }
        $mm = $this->minMaxSpreadCall($resolved, $astArgs);
        if ($mm !== null) { return $this->lowerExpr($mm); }
        $savedPost = $this->pendingCallPost;
        $this->pendingCallPost = [];
        $args = $this->lowerCallArgs($resolved, $astArgs);
        $posts = $this->pendingCallPost;
        $this->pendingCallPost = $savedPost;
        return $this->wrapCallPost(new Call($resolved, $args, Type::unknown()), $posts);
    }

    /**
     * A `str_set` callable (`$fn = cond ? 'preg_match_all' : 'preg_match'`)
     * applied to `$astArgs`: dispatch on `$fn`'s RUNTIME VALUE into the two
     * DIRECT calls rather than emitting a dynamic invoke.
     *
     * A dynamic invoke passes every argument by value, so the callee's
     * `#[RefOut]` out-param (preg_match's `$matches`) was never filled — the
     * caller read an undefined local and printed denormal floats. Only a direct
     * call carries the by-ref ABI, and only one arm ever executes, so the
     * duplicated argument lowering costs nothing at run time.
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function lowerStrSetCallable(string $var, string $n1, string $n2, array $astArgs): Node
    {
        $c1 = $this->lowerStringCallable($n1, $astArgs);
        if ($n2 === '' || $n2 === $n1) { return $c1; }
        $c2 = $this->lowerStringCallable($n2, $astArgs);
        $cond = new Cmp(
            new LoadLocal($var, Type::string_()),
            new StringConst($n1, Type::string_()),
            '==='
        );
        return new Ternary($cond, $c1, $c2, Type::unknown());
    }

    /** An array callable `[$o,"m"]` / `["C","m"]` applied to `$astArgs`, or
     *  null when the literal isn't a `[receiver, methodName]` shape. */
    /**
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function lowerArrayCallable(\Parser\Ast\ArrayLit $arr, array $astArgs): ?Node
    {
        if (\count($arr->elements) !== 2) { return null; }
        $recvE = $this->elemValue($arr->elements[0]);
        $methE = $this->elemValue($arr->elements[1]);
        if ($methE->kind !== 'StringLiteral') { return null; }
        $m = $this->strLitValue($methE);
        $cls = $this->callableClassOf($recvE);
        // A receiver known only at run time is an object OR a class-name string
        // (`[self::$subscriber, 'm']()`): a string takes the `$cls::m()` dispatch.
        if ($cls === null && !($recvE->kind === 'Variable' && $this->variableName($recvE) === 'this')) {
            $span = $arr->span;
            $tmp = '__dyncb' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $probe = \Parser\Ast\Expr::call('is_string',
                [\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable($tmp, $span), $recvE, $span)], $span);
            $viaClass = new \Parser\Ast\DynamicStaticCall(\Parser\Ast\Expr::variable($tmp, $span), $m, $astArgs, $span);
            $viaObject = \Parser\Ast\Expr::methodCall(\Parser\Ast\Expr::variable($tmp, $span), $m, $astArgs, false, $span);
            return $this->desugaredChoice($this->lowerExpr(\Parser\Ast\Expr::ternary($probe, $viaClass, $viaObject, $span)));
        }
        $args = [];
        foreach ($astArgs as $a) { $args[] = $this->lowerExpr($a); }
        if ($cls !== null) {
            return new StaticCall_($cls, $m, $args, Type::unknown(), $cls);
        }
        return $this->unboundCall($this->lowerExpr($recvE), $m, $args);
    }

    private function elemValue(\Parser\Ast\ArrayElement $e): \Parser\Ast\Expr { return $e->value; }

    /**
     * The class a callable array's RECEIVER names at compile time, or null for
     * an object receiver: `'C'`, `C::class`, `self::class`, `parent::class`,
     * `__CLASS__`. Only the string literal was recognised, so `[__CLASS__, 'm']`
     * (symfony's polyfill-mbstring title case) and `[self::class, 'm']` became
     * METHOD closures over a class-name string, and the callback handed back
     * garbage.
     */
    private function callableClassOf(\Parser\Ast\Expr $e): ?string
    {
        if ($e->kind === 'StringLiteral') { return \ltrim($this->strLitValue($e), '\\'); }
        if ($e->kind === 'StaticAccess' && \strtolower($this->staticAccessName($e)) === 'class') {
            return \ltrim($this->resolveStaticClass($this->staticAccessClass($e)), '\\');
        }
        if ($e->kind === 'MagicConstant' && $this->currentLowerClass !== ''
            && \strtoupper($this->magicConstName($e)) === '__CLASS__') {
            return $this->currentLowerClass;
        }
        return null;
    }

    private function magicConstName(\Parser\Ast\MagicConstant $e): string { return $e->name; }

    private function lowerClone(\Parser\Ast\CloneExpr $expr): Node
    {
        $obj = $this->lowerExpr($expr->object);
        // PHP 8.5 clone-with: collect string-keyed `['p' => v]` overrides
        // applied to the fresh copy after __clone(). Only literal keys.
        $with = [];
        $wp = $expr->withProps;
        if ($wp !== null && $wp->kind === 'ArrayLit') {
            foreach ($wp->elements as $el) {
                if ($el->key !== null && $el->key->kind === 'StringLiteral') {
                    $with[] = new \Compile\Mir\CloneWith($this->stringLitValue($el->key), $this->lowerExpr($el->value));
                }
            }
        }
        return new \Compile\Mir\Clone_($obj, $with, $obj->type);
    }

    /** Resolve self/static/parent + leading slashes to a concrete class name. */
    /**
     * `forward_static_call('C::m', …)` / `([C::class, 'm'], …)` from a method: `C::m(…)` that keeps the called class when it
     * is a `C`, as `parent::m()` does. Null for a callable only run time knows.
     * ponytail: those are plain `call_user_func`; forwarding them needs the callee's copy picked at run time.
     */
    private function forwardStaticCall(\Parser\Ast\Expr $expr, bool $array): ?Node
    {
        $cb = $expr->args[0];
        $class = '';
        $method = '';
        if ($cb->kind === 'StringLiteral') {
            $parts = \explode('::', $this->stringLitValue($cb));
            if (\count($parts) === 2) { $class = $parts[0]; $method = $parts[1]; }
        } elseif ($cb->kind === 'ArrayLit' && \count($els = $this->arrayLitElements($cb)) === 2) {
            $c = $this->elemValue($els[0]);
            $m = $this->elemValue($els[1]);
            if ($m->kind === 'StringLiteral') {
                $method = $this->stringLitValue($m);
                if ($c->kind === 'StringLiteral') { $class = $this->stringLitValue($c); }
                if ($c->kind === 'StaticAccess' && \strtolower($c->name) === 'class') { $class = $c->class; }
            }
        }
        $args = \array_slice($expr->args, 1);
        if ($array) {
            if (\count($args) !== 1) { return null; }
            // (a literal list is its arguments; a by-reference element is the plain call's to bind)
            $list = [];
            $keyed = $args[0]->kind !== 'ArrayLit';
            foreach ($keyed ? [] : $this->arrayLitElements($args[0]) as $el) {
                if ($el->byRef) { return null; }
                $keyed = $keyed || $el->key !== null;
                $list[] = $this->elemValue($el);
            }
            $args = $keyed ? [new \Parser\Ast\Spread($args[0], $expr->span)] : $list;
        }
        $low = \strtolower($class);
        if ($class === '' || $method === '' || $this->currentLowerClass === '') { return null; }
        if ($low !== 'self' && $low !== 'static' && $low !== 'parent') { $class = \ltrim($class, '\\'); }
        $scope = $this->currentStaticClass !== '' ? $this->currentStaticClass : $this->currentLowerClass;
        if ($low !== 'self' && $low !== 'static' && $low !== 'parent' && $this->lowerClassIsA($scope, $class)) {
            $this->forwardNext = true;
            $this->sawStaticUse = true;
            $this->readStaticScope = true;
            // (an override between them forwards: the callee's copy for `$scope` is needed)
            for ($c = $scope; $c !== '' && \strcasecmp($c, $class) !== 0; $c = (string)($this->classTable[$c]->parent ?? '')) {
                $this->forwardsToParent[$c . '::' . \strtolower($method)] = true;
            }
        }
        return $this->lowerExpr(\Parser\Ast\Expr::staticCall($class, $method, $args, $expr->span));
    }

    private function resolveStaticClass(string $class): string
    {
        $low = \strtolower($class);
        if ($low === 'self') { return $this->currentLowerClass; }
        if ($low === 'static') {
            $this->sawStaticUse = true;
            $this->readStaticScope = true;
            return $this->currentStaticClass !== ''
                ? $this->currentStaticClass : $this->currentLowerClass;
        }
        if ($low === 'parent') {
            if (isset($this->classTable[$this->currentLowerClass])) {
                return $this->classTable[$this->currentLowerClass]->parent;
            }
            return $this->currentLowerClass;
        }
        return \ltrim($class, '\\');
    }

    /** Declaring class of static prop `$name` (walk parents), or ''. */
    private function staticPropDeclClass(string $class, string $name): string
    {
        $c = $class;
        while ($c !== '') {
            if (isset($this->staticProps[$c . '::' . $name])) { return $c; }
            if (!isset($this->classTable[$c])) { return ''; }
            $c = $this->classTable[$c]->parent;
        }
        return '';
    }

    /** `Class::$prop` read node, or null if not a static property. */
    /**
     * Lower a bare `Identifier` — a named constant. Covers the PHP
     * predefined constants the compiler source uses; `true`/`false`/
     * `null` too (the parser sometimes hands them through as identifiers).
     */
    private function lowerIdentifier(string $rawName, int $line = 0, ?\Parser\Ast\Span $span = null, bool $qualified = false): Node
    {
        // An unqualified constant resolves in the current namespace
        // first, then the global one — so `Compile\PHP_INT_MAX` is really
        // the global `PHP_INT_MAX`. Match on the trailing segment.
        $name = $this->constBareName($rawName);
        $pre = $this->predefinedConstant($name);
        if ($pre !== null) { return $pre; }
        if (isset($this->runtimeConstants[$name])) { return new StaticProp_($this->runtimeConstants[$name], Type::cell()); }
        if (isset($this->userConstants[$name])) {
            $this->noteDeprecatedConstUse($name, $line);
            return $this->lowerExpr($this->userConstants[$name]);
        }
        $low = \strtolower($name);
        if ($low === 'true')  { return new BoolConst(true, Type::bool_()); }
        if ($name === 'SYMFONY_GRAPHEME_CLUSTER_RX') { return new StringConst('\X', Type::string_()); }
        if ($low === 'false') { return new BoolConst(false, Type::bool_()); }
        if ($low === 'null')  { return new NullConst(Type::null_()); }
        // An unresolvable constant is NOT a compile error — php resolves a
        // constant when the expression is EVALUATED, and throws
        // `Error: Undefined constant "X"` there. A reference behind a guard that
        // is false therefore costs php nothing, while refusing to build was
        // strictly stricter: symfony/cache reads `\APC_ITER_KEY` inside a method
        // guarded by `class_exists(\APCUIterator::class, false)`, and that one
        // reference stopped an entire tier from compiling.
        //
        // The FULLY-QUALIFIED spelling goes in the message, because that is what
        // php reports (`Undefined constant "Ns\X"`), not the bare tail this
        // resolution walked back to.
        //
        // Static detection is unaffected: the analyzer reports
        // `undefined.constant` closed-world over the whole source set, which is
        // where a typo should be caught — at build time, by the thing whose job
        // that is, rather than by the code generator refusing to emit.
        $this->noteUndefined('undefined.constant', $rawName, $span ?? new \Parser\Ast\Span($line, 0, $this->lowerSourceFile), 'hard', $qualified ? '' : $name);
        return $this->throwErrorExpr(
            'Undefined constant "' . \ltrim($rawName, '\\') . '"');
    }

    /**
     * An expression that throws `\Error($message)` when EVALUATED, for a
     * reference this build cannot resolve but php would only fault on use.
     *
     * Emitted inline (a codegen builtin) rather than as a prelude call: prelude
     * demand is computed from the SOURCE TEXT, and a call the compiler
     * synthesises appears in no source, so it could never gate itself in.
     */
    /**
     * `file:line:col` for a refusal message. The file is '' for the prelude blob
     * and for anything the compiler synthesises, and saying so beats printing a
     * bare `:12:5` that reads like a real path.
     */
    private function spanWhere(\Parser\Ast\Span $s): string
    {
        $f = $s->file === '' ? '<generated>' : $s->file;
        return $f . ':' . (string)$s->line . ':' . (string)$s->column;
    }

    /**
     * Class names the compiler owns without a PHP declaration: `Closure` (emitter statics, EmitLlvmObjects /
     * staticClassAbsent), `Generator` (emitter-built, EmitLlvmBuiltins class_exists), `Ffi\Ptr` (ptrIntrinsicClass).
     * `UnitEnum` / `BackedEnum` (every enum implements them in EmitLlvm; no PHP declaration).
     * `Composer\Autoload\ClassLoader` (the autoloader the compiler replaces; its references are dropped).
     */
    private const COMPILER_CLASSES = ['closure' => true, 'generator' => true, 'ffi\\ptr' => true,
        'unitenum' => true, 'backedenum' => true, 'composer\\autoload\\classloader' => true];

    /** @var array<string, bool> lowercase names of every table classIsDeclared reads, plus literal class_alias targets */
    private array $declaredLower = [];
    private int $declaredLowerSig = -1;
    /** @var array<string, bool> lowercase literal `class_alias(_, 'Alias')` targets */
    private array $classAliasNames = [];

    /** Whether the class table, a declared trait/enum/interface, an extern signature, a literal class alias or a compiler-owned name knows `$fqn`. */
    private function classIsDeclared(string $fqn): bool
    {
        $c = \ltrim($fqn, '\\');
        if (isset($this->knownClassNames[$c]) || isset($this->classTable[$c]) || isset($this->enumTable[$c])
            || isset($this->traitTable[$c]) || isset($this->classDecls[$c])
            || isset($this->externClassMeta[$c])) { return true; }
        $low = \strtolower($c);
        if (isset(self::COMPILER_CLASSES[$low]) || isset($this->classAliasNames[$low])) { return true; }
        $sig = \count($this->knownClassNames) + \count($this->classTable) + \count($this->enumTable)
            + \count($this->traitTable) + \count($this->classDecls) + \count($this->externClassMeta);
        if ($sig !== $this->declaredLowerSig) {
            $this->declaredLowerSig = $sig;
            $this->declaredLower = [];
            foreach ([$this->knownClassNames, $this->classTable, $this->enumTable, $this->traitTable,
                      $this->classDecls, $this->externClassMeta] as $tbl) {
                foreach ($tbl as $n => $_) { $this->declaredLower[\strtolower((string)$n)] = true; }
            }
        }
        return isset($this->declaredLower[$low]);
    }

    /**
     * Collect `class_alias('Orig', 'Alias')` literal targets; function/method bodies are still lazy, so scanned as text.
     * @param \Parser\Ast\Stmt[] $stmts
     */
    private function registerClassAliases(array $stmts): void
    {
        $w = new \Analyze\AstWalk(false);
        $w->stmts($stmts);
        foreach ($w->exprs as $e) {
            if ($e->kind !== 'Call' || \count($e->args) < 2 || $e->args[1]->kind !== 'StringLiteral') { continue; }
            if (\strtolower($this->constBareName($e->function)) !== 'class_alias') { continue; }
            $this->classAliasNames[\strtolower(\ltrim($this->stringLitValue($e->args[1]), '\\'))] = true;
        }
        $this->scanLazyAliases($stmts);
    }

    private function scanLazyAliases(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            $lbs = [];
            if ($stmt->kind === 'Namespace' && $stmt->body !== null) {
                $this->scanLazyAliases($stmt->body->statements);
            } elseif ($stmt->kind === 'Function') {
                $lbs[] = $stmt->decl->lazyBody;
            } elseif ($stmt->kind === 'Class') {
                foreach ($stmt->decl->methods as $m) { $lbs[] = $m->lazyBody; }
            }
            foreach ($lbs as $lb) {
                if ($lb === null || $lb->source === '') { continue; }
                $slice = \substr($lb->source, $lb->start, $lb->end - $lb->start);
                if (\strpos($slice, 'class_alias') === false) { continue; }
                if (\preg_match_all('/\bclass_alias\s*\([^,]*,\s*(?:\'([^\']+)\'|"([^"]+)")\s*[,)]/', $slice, $mm, \PREG_SET_ORDER) === false) { continue; }
                foreach ($mm as $m) {
                    $n = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                    if ($n !== '') { $this->classAliasNames[\strtolower(\ltrim(\str_replace('\\\\', '\\', $n), '\\'))] = true; }
                }
            }
        }
    }

    /** @var string[] callee of each user-written direct call not yet in fnDecls (checked after lowering by UndefinedFunctionScan) */
    public array $userCallNames = [];
    /** @var string[] */
    public array $userCallFiles = [];
    /** @var int[] */
    public array $userCallLines = [];
    /** @var string[] enclosing MIR function of each recorded call (closures: a placeholder until `Diagnostics::resolveFn`) */
    public array $userCallFns = [];
    /** @var string[] guard label of each recorded call ('' = unguarded) */
    public array $userCallGuards = [];

    /** The MIR function name the code being lowered ends up in (`FunctionDef::$name`). */
    private string $currentFnSym = '';
    /** @var string[] placeholders of the closure bodies being lowered, innermost last */
    private array $closureFrames = [];
    private int $closureFrameSeq = 0;
    /** Placeholder of the closure whose body just finished lowering; `finishClosure` binds it to the real name. */
    private string $lastClosureFrame = '';
    /** @var string[] guard labels live at the code being lowered (innermost last) */
    private array $guardStack = [];
    /** @var array<string, string> clean locals of the body being lowered => label of the guard they hold */
    private array $guardLocals = [];
    /** @var array<string, string>[] */
    private array $guardLocalsStack = [];
    private int $guardHelperDepth = 0;
    /** @var array<string, string> helper key => `name() → inner guard`; '' = not a guard helper */
    private array $guardHelperMemo = [];
    /** @var array<string, bool> helpers whose value IS the guard (true when the guard holds), not its negation */
    private array $guardHelperPos = [];
    /** Set by the guard-label functions: the label just returned names a guard that is TRUE when it holds. */
    private bool $lastGuardPos = false;
    /** @var array<string, bool> */
    private array $glNotPos = [];
    /** @var array<string, bool> */
    private array $glBad = [];
    /** @var array<string, string> */
    private array $glLabel = [];
    /** Set while declaration signatures / hierarchies are checked: those sites belong to {@see $declSym}. */
    private bool $inDeclCheck = false;
    /** The function a checked signature belongs to, or `@class:<FQN>` for a hierarchy / property type. */
    private string $declSym = '';
    /** @var array<string, array<string, bool>> lowercase class => the functions reading its constants / static properties (`@class:<FQN>` from class-level code) */
    public array $staticClassRefs = [];
    /** @var array<string, array<string, bool>> like {@see $staticClassRefs}, from the arms of a `$cls::K` with a runtime class: dynamic level only */
    public array $dynClassRefs = [];
    private int $dynRefDepth = 0;

    private const GUARD_FNS = ['class_exists' => true, 'interface_exists' => true, 'trait_exists' => true,
        'enum_exists' => true, 'function_exists' => true, 'method_exists' => true, 'is_callable' => true,
        'extension_loaded' => true, 'defined' => true];

    private function currentFnSymbol(): string
    {
        if ($this->inDeclCheck) { return $this->declSym; }
        $n = \count($this->closureFrames);
        if ($n > 0) { return $this->closureFrames[$n - 1]; }
        if ($this->currentFnSym !== '') { return $this->currentFnSym; }
        // Outside any body but inside a class: a default, constant, case or attribute argument.
        return $this->currentLowerClass !== '' ? '@class:' . \ltrim($this->currentLowerClass, '\\') : '__main';
    }

    private function currentGuard(): string
    {
        $n = \count($this->guardStack);
        return ($n === 0 || $this->inDeclCheck) ? '' : $this->guardStack[$n - 1];
    }

    /** Lower a closure body, recording the placeholder its sites carry until the real `__closure_N` is known. */
    private function enterClosureFrame(): void
    {
        $this->closureFrameSeq = $this->closureFrameSeq + 1;
        $this->closureFrames[] = '@closure' . (string)$this->closureFrameSeq;
        $this->guardLocalsStack[] = $this->guardLocals;
        $this->guardLocals = [];
    }

    private function leaveClosureFrame(): void
    {
        $this->lastClosureFrame = (string)\array_pop($this->closureFrames);
        $this->guardLocals = $this->guardLocalsStack[\count($this->guardLocalsStack) - 1];
        \array_pop($this->guardLocalsStack);
    }

    /** Label (`class_exists('X')` / `function_exists(...)`) of the first existence-check call inside a condition; '' if none. */
    private function guardLabel(\Parser\Ast\Expr $e): string
    {
        $k = $e->kind;
        if ($k === 'Call') { return $this->guardLabelCall($e); }
        if ($k === 'UnaryOp') { return $this->guardLabelUnary($e); }
        if ($k === 'BinaryOp') { return $this->guardLabelBinary($e); }
        if ($k === 'Assign') { return $this->guardLabelAssign($e); }
        if ($k === 'Variable') { return $this->guardLabelVar($e); }
        if ($k === 'StaticCall') { return $this->guardLabelStatic($e); }
        if ($k === 'MethodCall') { return $this->guardLabelMethod($e); }
        return '';
    }

    /** `if ($ok = class_exists(X::class))` */
    private function guardLabelAssign(\Parser\Ast\Assign $e): string
    {
        return $this->guardLabel($e->value);
    }

    private function guardLabelUnary(\Parser\Ast\UnaryOp $e): string
    {
        return $e->op === '!' ? $this->guardLabel($e->operand) : '';
    }

    private function guardLabelBinary(\Parser\Ast\BinaryOp $e): string
    {
        $l = $this->guardLabel($e->left);
        return $l !== '' ? $l : $this->guardLabel($e->right);
    }

    private function guardLabelCall(\Parser\Ast\CallExpr $e): string
    {
        $fn = \strtolower($this->bareName(\ltrim($e->function, '\\')));
        if (!isset(self::GUARD_FNS[$fn])) { return $this->guardLabelHelperFn($e); }
        $arg = '...';
        if (\count($e->args) > 0 && $e->args[0]->kind === 'StringLiteral') {
            $arg = "'" . $this->stringLitValue($e->args[0]) . "'";
        }
        $this->lastGuardPos = true;
        return $fn . '(' . $arg . ')';
    }

    /** A local every write to which is a guard value (see {@see computeGuardLocals}). */
    private function guardLabelVar(\Parser\Ast\Variable $e): string
    {
        if ($this->guardHelperDepth > 0) { return ''; }
        $this->lastGuardPos = isset($this->guardLocals['+' . $e->name]);
        return $this->guardLocals[$e->name] ?? '';
    }

    /** `self::f()` / `static::f()` / `parent::f()` naming a guard helper. */
    private function guardLabelStatic(\Parser\Ast\StaticCall $e): string
    {
        $low = \strtolower($e->class);
        if ($low !== 'self' && $low !== 'static' && $low !== 'parent') { return ''; }
        $cls = \ltrim($this->currentLowerClass, '\\');
        if ($low === 'parent') {
            $d = $this->classDecls[$cls] ?? null;
            if ($d === null || \count($d->extends) === 0) { return ''; }
            $cls = \ltrim($d->extends[0], '\\');
        }
        return $this->guardLabelMethodIn($cls, $e->method);
    }

    /** `$this->f()` naming a guard helper. */
    private function guardLabelMethod(\Parser\Ast\MethodCallExpr $e): string
    {
        if ($e->object->kind !== 'Variable' || $this->varName($e->object) !== 'this') { return ''; }
        return $this->guardLabelMethodIn(\ltrim($this->currentLowerClass, '\\'), $e->method);
    }

    private function guardLabelMethodIn(string $cls, string $method): string
    {
        if ($this->guardHelperDepth > 0) { return ''; }
        $lm = \strtolower($method);
        for ($i = 0; $i < 8 && $cls !== ''; $i = $i + 1) {
            $key = 'm:' . \strtolower($cls) . '::' . $lm;
            if (isset($this->guardHelperMemo[$key])) { return $this->guardHelperMemoHit($key); }
            $d = $this->classDecls[$cls] ?? null;
            if ($d === null) { return ''; }
            foreach ($d->methods as $m) {
                if (\strtolower($m->name) !== $lm) { continue; }
                try { $this->materializeMethodBody($m); } catch (\Throwable $t) { return ''; }
                return $this->noteGuardHelper($key, $m->name, $m->body);
            }
            $cls = \count($d->extends) > 0 ? \ltrim($d->extends[0], '\\') : '';
        }
        return '';
    }

    /** A call to a free function whose body is a single guard `return`. */
    private function guardLabelHelperFn(\Parser\Ast\CallExpr $e): string
    {
        if ($this->guardHelperDepth > 0) { return ''; }
        $sym = $this->resolveCallName(\ltrim($e->function, '\\'), $e->qualified);
        $key = 'f:' . $sym;
        if (isset($this->guardHelperMemo[$key])) { return $this->guardHelperMemoHit($key); }
        $d = $this->fnDecls[$sym] ?? null;
        if ($d === null) { return ''; }
        if ($d->body === null && $d->lazyBody !== null) {
            try { $d->body = \Parser\Parser::materializeLazyBody($d->lazyBody); $d->lazyBody = null; } catch (\Throwable $t) { return ''; }
        }
        return $this->noteGuardHelper($key, $this->bareName($sym), $d->body);
    }

    /**
     * Memoise whether a body is exactly `return <guard expr>;` (one level: a helper calling a helper is no guard).
     * Called at lowering time too, because a lowered function releases its body.
     */
    private function noteGuardHelper(string $key, string $name, ?\Parser\Ast\Block $body): string
    {
        if (isset($this->guardHelperMemo[$key])) { return $this->guardHelperMemoHit($key); }
        $r = '';
        $pos = false;
        if ($body !== null && \count($body->statements) === 1 && $body->statements[0]->kind === 'Return') {
            $v = $this->returnStmtValue($body->statements[0]);
            if ($v !== null) {
                $this->guardHelperDepth = $this->guardHelperDepth + 1;
                $inner = $this->guardLabel($v);
                $pos = $this->plainOrAndGuardLabel($v) !== '';
                $this->guardHelperDepth = $this->guardHelperDepth - 1;
                if ($inner !== '') { $r = $name . '() → ' . $inner; }
            }
        }
        $this->guardHelperMemo[$key] = $r;
        if ($pos && $r !== '') { $this->guardHelperPos[$key] = true; }
        $this->lastGuardPos = isset($this->guardHelperPos[$key]);
        return $r;
    }

    private function guardHelperMemoHit(string $key): string
    {
        $this->lastGuardPos = isset($this->guardHelperPos[$key]);
        return $this->guardHelperMemo[$key];
    }

    private function returnStmtValue(\Parser\Ast\ReturnStmt $s): ?\Parser\Ast\Expr
    {
        return $s->value;
    }

    /**
     * Locals of a body that provably hold only guard values: every write is `$v = <guard expr>`, and nothing
     * can write them behind the scan (parameter, `global` / `static`, `foreach` / `catch` target, reference,
     * by-ref capture, `++` / compound assign, element store, destructuring, a call argument that may be
     * by-reference, `extract` / `$$`). Flow-insensitive; any doubt taints.
     *
     * @param \Parser\Ast\Param[] $params
     * @return array<string, string> name => guard label
     */
    private function computeGuardLocals(array $params, \Parser\Ast\Block $body): array
    {
        $this->guardLocals = [];
        $w = new \Analyze\AstWalk(true);
        $w->stmts($body->statements);
        $this->glBad = $w->boundNames;
        $this->glLabel = [];
        $this->glNotPos = [];
        foreach ($params as $p) { $this->glBad[$p->name] = true; }
        foreach ($w->foreachTargets as $t) { $this->glTaintVars($t); }
        foreach ($w->exprs as $e) {
            if ($e->kind === 'VarVar') { return []; }
            if (!$this->glScanExpr($e)) { return []; }
        }
        $out = [];
        foreach ($this->glLabel as $n => $l) {
            if (isset($this->glBad[$n])) { continue; }
            $out[$n] = $l;
            // '+name' marks a local whose every guard value is POSITIVE (a name cannot start with '+').
            if (!isset($this->glNotPos[$n])) { $out['+' . $n] = '1'; }
        }
        return $out;
    }

    /** False when the body can write any local (`extract` and friends). */
    private function glScanExpr(\Parser\Ast\Expr $e): bool
    {
        if ($e instanceof \Parser\Ast\Assign) {
            if ($e->target instanceof \Parser\Ast\Variable) {
                $l = $this->guardLabel($e->value);
                $n = $e->target->name;
                if ($this->plainOrAndGuardLabel($e->value) === '') { $this->glNotPos[$n] = true; }
                if ($l === '') { $this->glBad[$n] = true; } elseif (!isset($this->glLabel[$n])) { $this->glLabel[$n] = $l; }
            } else {
                $this->glTaintVars($e->target);
            }
        } elseif ($e instanceof \Parser\Ast\CompoundAssign) {
            $this->glTaintVars($e->target);
        } elseif ($e instanceof \Parser\Ast\IncDec) {
            $this->glTaintVars($e->operand);
        } elseif ($e instanceof \Parser\Ast\RefAssign) {
            $this->glTaintVars($e->target);
            $this->glTaintVars($e->source);
        } elseif ($e instanceof \Parser\Ast\ArrayLit) {
            foreach ($e->elements as $el) { if ($el->byRef) { $this->glTaintVars($el->value); } }
        } elseif ($e instanceof \Parser\Ast\Closure) {
            foreach ($e->uses as $u) { if ($u->byRef) { $this->glBad[$u->name] = true; } }
        } elseif ($e instanceof \Parser\Ast\CallExpr) {
            $f = \strtolower($this->bareName(\ltrim($e->function, '\\')));
            if ($f === 'extract' || $f === 'compact' || $f === 'get_defined_vars' || $f === 'parse_str' || $f === 'eval'
                || \str_starts_with($f, 'include') || \str_starts_with($f, 'require')) { return false; }
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\MethodCallExpr) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\StaticCall) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\NewExpr) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\NewDynExpr) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\Invoke) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\DynamicStaticCall) {
            $this->glTaintArgs($e->args);
        } elseif ($e instanceof \Parser\Ast\DynamicStaticMethodCall) {
            $this->glTaintArgs($e->args);
        }
        return true;
    }

    /** @param \Parser\Ast\Expr[] $args */
    private function glTaintArgs(array $args): void
    {
        foreach ($args as $a) { $this->glTaintVars($a); }
    }

    /** Taint every variable an expression names as a (possible) write target or by-ref argument. */
    private function glTaintVars(\Parser\Ast\Expr $e): void
    {
        if ($e instanceof \Parser\Ast\Variable) { $this->glBad[$e->name] = true; return; }
        if ($e instanceof \Parser\Ast\NamedArg) { $this->glTaintVars($e->value); return; }
        if ($e instanceof \Parser\Ast\Spread) { $this->glTaintVars($e->value); return; }
        if ($e instanceof \Parser\Ast\ArrayAccess) { $this->glTaintVars($e->array); return; }
        if ($e instanceof \Parser\Ast\ArrayLit) {
            foreach ($e->elements as $el) { $this->glTaintVars($el->value); }
        }
    }


    /** First guard label across an `if` chain's conditions. */
    private function ifGuardLabel(\Parser\Ast\IfStmt $s): string
    {
        $l = $this->guardLabel($s->condition);
        if ($l !== '') { return $l; }
        foreach ($s->elseifs as $pair) {
            $l = $this->guardLabel($pair->condition);
            if ($l !== '') { return $l; }
        }
        return '';
    }

    /** Whether a statement list ends in a `return` / `throw` / `exit` / `continue` / `break`. */
    private function blockEndsInJump(\Parser\Ast\Block $b): bool
    {
        $n = \count($b->statements);
        if ($n === 0) { return false; }
        $k = $b->statements[$n - 1]->kind;
        if ($k === 'Return' || $k === 'Throw' || $k === 'Break' || $k === 'Continue') { return true; }
        // A file-level `return` rewritten to a jump past the file (Main.php `__mc_rewrite_file_returns`).
        if ($k === 'Goto') { return \str_starts_with($this->gotoLabel($b->statements[$n - 1]), '__mc_eof_'); }
        return $k === 'Expression' && $this->stmtIsExit($b->statements[$n - 1]);
    }

    private function gotoLabel(\Parser\Ast\GotoStmt $g): string
    {
        return $g->label;
    }

    private function stmtIsExit(\Parser\Ast\ExpressionStmt $s): bool
    {
        $k = $s->expr->kind;
        if ($k === 'Identifier') { return $this->identIsExit($s->expr); }
        return $k === 'Call' && $this->callIsExit($s->expr);
    }

    /** A bare `exit` / `die` (no parentheses); the parser resolved it against the namespace like a constant. */
    private function identIsExit(\Parser\Ast\Identifier $i): bool
    {
        if ($i->qualified) { return false; }
        $f = \strtolower($this->constBareName($i->name));
        return $f === 'exit' || $f === 'die';
    }

    private function callIsExit(\Parser\Ast\CallExpr $c): bool
    {
        $f = \strtolower(\ltrim($c->function, '\\'));
        return $f === 'exit' || $f === 'die';
    }

    private function lowerBlockGuarded(\Parser\Ast\Block $b, string $label): Block
    {
        if ($label === '') { return $this->lowerBlockNode($b); }
        $this->guardStack[] = $label;
        $r = $this->lowerBlockNode($b);
        \array_pop($this->guardStack);
        return $r;
    }

    private function lowerExprGuarded(\Parser\Ast\Expr $e, string $label): Node
    {
        if ($label === '') { return $this->lowerExpr($e); }
        $this->guardStack[] = $label;
        $r = $this->lowerExpr($e);
        \array_pop($this->guardStack);
        return $r;
    }

    private function skipsSiteNotes(): bool
    {
        // Only a BODY belongs to runtime plumbing; class-level code keeps whatever fn lowered last.
        $f = $this->currentFnSym !== '' ? $this->currentLowerFn : '';
        if (\strncmp($f, '__mir_', 6) === 0) { return true; }
        return \strncmp($f, '__mc_', 5) === 0 && \strncmp($f, '__mc_unit_', 10) !== 0;
    }

    private function noteUserCall(string $callee, ?\Parser\Ast\Span $span): void
    {
        if ($this->diags === null || $this->lowerInPrelude || $span === null || $span->file === '' || isset($this->fnDecls[$callee])) { return; }
        if ($this->skipsSiteNotes()) { return; }
        $this->userCallNames[] = $callee;
        $this->userCallFiles[] = $span->file;
        $this->userCallLines[] = $span->line;
        $this->userCallFns[] = $this->currentFnSymbol();
        $this->userCallGuards[] = $this->currentGuard();
    }

    /** Record a reference to an undeclared class/constant as a grouped front-end warning; user code only. */
    /** $globalName: the global name php falls back to (unqualified constant in a namespace), else ''. */
    private function noteUndefined(string $code, string $name, ?\Parser\Ast\Span $span, string $kind = 'hard', string $globalName = ''): void
    {
        if ($this->diags === null || $this->lowerInPrelude) { return; }
        if ($this->skipsSiteNotes()) { return; }
        $file = $span === null ? '' : $span->file;
        if ($file === '') { $file = $this->lowerSourceFile; }
        $n = \ltrim($name, '\\');
        $what = $code === 'undefined.constant' ? 'constant ' . $n : ($code === 'undefined.function' ? 'function ' . $n . '()' : 'class ' . $n);
        $this->diags->addUse('warning', $code, $n, $what . ' is not declared', $file, $span === null ? 0 : $span->line,
            $this->currentFnSymbol(), $kind, $this->currentGuard(), $globalName !== '' ? $globalName : $n);
    }

    /** `C::K` / `C::$p` / `E::Case`: lowering inlines them, so reachability learns of the class here. */
    private function noteStaticClassRef(string $cls): void
    {
        if ($this->diags === null || $this->lowerInPrelude || $cls === '') { return; }
        if ($this->dynRefDepth > 0) { $this->dynClassRefs[\strtolower(\ltrim($cls, '\\'))][$this->currentFnSymbol()] = true; return; }
        $this->staticClassRefs[\strtolower(\ltrim($cls, '\\'))][$this->currentFnSymbol()] = true;
    }

    /** `new X` / `catch (X)` / `instanceof X` naming a class nothing declares. */
    private function noteClassRef(string $cls, ?\Parser\Ast\Span $span, string $kind = 'hard'): void
    {
        if ($cls !== '' && !$this->classIsDeclared($cls)) { $this->noteUndefined('undefined.class', $cls, $span, $kind); }
    }

    /** @var array<string, bool> hint words that name no class */
    private const NON_CLASS_HINTS = ['self' => true, 'static' => true, 'parent' => true, 'int' => true, 'float' => true,
        'string' => true, 'bool' => true, 'array' => true, 'iterable' => true, 'callable' => true, 'object' => true,
        'mixed' => true, 'void' => true, 'never' => true, 'null' => true, 'false' => true, 'true' => true];

    /**
     * `undefined.class` for every class name a user declaration's signature, property types and class hierarchy spell.
     * @param \Parser\Ast\Stmt[] $stmts
     */
    private function checkDeclTypeNames(array $stmts, int $userStart): void
    {
        if ($this->diags === null) { return; }
        $this->lowerInPrelude = false;
        $this->inDeclCheck = true;
        foreach ($stmts as $i => $stmt) {
            if ($i >= $userStart) { $this->checkDeclTypeNamesIn($stmt); }
        }
        $this->inDeclCheck = false;
    }

    private function checkDeclTypeNamesIn(\Parser\Ast\Stmt $stmt): void
    {
        if ($stmt->kind === 'Namespace' && $stmt->body !== null) {
            foreach ($stmt->body->statements as $s) { $this->checkDeclTypeNamesIn($s); }
        } elseif ($stmt->kind === 'Function') {
            $d = $stmt->decl;
            $this->declSym = $d->name;
            $this->noteHintNames($d->returnType, $d->span);
            foreach ($d->params as $p) { $this->noteHintNames($p->typeHint, $p->span); }
        } elseif ($stmt->kind === 'Class') {
            $d = $stmt->decl;
            $this->declSym = '@class:' . \ltrim($d->name, '\\');
            foreach ([$d->extends, $d->implements, $d->uses] as $names) {
                foreach ($names as $n) { $this->noteClassRef(\ltrim($n, '\\'), $d->span); }
            }
            foreach ($d->properties as $p) { $this->noteHintNames($p->typeHint, $p->span); }
            foreach ($d->methods as $m) {
                // A bodiless (abstract / interface) method has no function: its hints belong to the class.
                $this->declSym = ($m->body === null && $m->lazyBody === null) ? '@class:' . \ltrim($d->name, '\\') : $d->name . '__' . $m->name;
                $this->noteHintNames($m->returnType, $m->span);
                foreach ($m->params as $p) { $this->noteHintNames($p->typeHint, $p->span); }
            }
        }
    }

    private function noteHintNames(?string $hint, \Parser\Ast\Span $span): void
    {
        if ($hint === null || $hint === '') { return; }
        foreach (\preg_split('/[|&()?\s]+/', $hint, -1, \PREG_SPLIT_NO_EMPTY) as $w) {
            $n = \ltrim($w, '\\');
            if (isset(self::NON_CLASS_HINTS[\strtolower($n)]) || \preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff\\\\]*$/', $n) !== 1) { continue; }
            if ($this->resolveClassHint($n) === '') { $this->noteClassRef($n, $span, 'soft'); }
        }
    }

    /**
     * A user-facing lowering error. With a sink the error is recorded and the
     * placeholder expression returned so lowering carries on and collects the
     * rest; without one it throws `$throwMsg` (default: `$msg`) as before.
     */
    private function lowerFail(string $code, string $msg, ?\Parser\Ast\Span $span, string $throwMsg = ''): Node
    {
        if ($this->diags === null) {
            throw new \RuntimeException($throwMsg === '' ? $msg : $throwMsg);
        }
        $file = $span === null ? '' : $span->file;
        if ($file === '') { $file = $this->lowerSourceFile; }
        $this->diags->add('error', $code, $msg, $file, $span === null ? 0 : $span->line);
        return $this->throwErrorExpr($msg);
    }

    /**
     * Close a recovery boundary after `$e` escaped lowering one function, method
     * or top-level statement: record it and put every piece of per-function state
     * back to its top-level value, so the NEXT unit lowers on a clean slate.
     * Lowering sets this state and restores it without a `finally`, so an
     * exception leaves it wherever the throw happened.
     */
    private function recoverLowering(\Throwable $e, string $what, \Parser\Ast\Span $span): void
    {
        $pe = $e instanceof \Parser\ParseError ? $e : $e->getPrevious();
        $lazyErrs = \Parser\Parser::$lazyBodyErrors;
        \Parser\Parser::$lazyBodyErrors = [];
        if (\count($lazyErrs) > 0 && $pe instanceof \Parser\ParseError && !($e instanceof \Parser\ParseError)) {
            foreach ($lazyErrs as $le) {
                $this->diags->add('error', 'parse.error', $le->reason, $span->file, $le->errLine, $le->column);
            }
        } elseif ($pe instanceof \Parser\ParseError) {
            $this->diags->add('error', 'parse.error', $pe->reason, $span->file, $pe->errLine, $pe->column);
        } else {
            $this->diags->add('error', 'lower.internal', $what . ': ' . $e->getMessage(), $span->file, $span->line);
        }
        $this->currentLowerClass = '';
        $this->currentLowerFn = '';
        $this->currentFnSym = '';
        $this->guardStack = [];
        $this->guardLocals = [];
        $this->guardLocalsStack = [];
        $this->closureFrames = [];
        $this->inDeclCheck = false;
        $this->currentLowerFnHasThis = false;
        $this->currentTypeParams = [];
        $this->currentTypeBounds = [];
        $this->currentTypeSubst = [];
        $this->currentStaticClass = '';
        $this->currentTypeDefClass = '';
        $this->currentRefParamNames = [];
        $this->currentLowerParams = [];
        $this->currentLowerParamHints = [];
        $this->currentArrayCaps = [];
        $this->constCallables = [];
        $this->localNewClasses = [];
        $this->lowerInMain = false;
        $this->bindLateThis = false;
        $this->lowerClosureDepth = 0;
        $this->lowerInStaticClosure = false;
        $this->closureMagic = '';
        $this->silenceDepth = 0;
        $this->sawYield = false;
        $this->sawFuncArgs = false;
        $this->sawStaticUse = false;
        $this->lvHoist = [];
        $this->lvTemps = [];
        $this->valueTemps = [];
        $this->stmtAssign = null;
        $this->pendingCallInits = [];
        $this->pendingCallPost = [];
        $this->scopedIncludeStack = [];
        $this->declTableBusy = [];
    }

    /** The class-level scope `lowerClassMethods` establishes, re-entered after a failed method. */
    private function restoreClassScope(\Parser\Ast\ClassDecl $decl): void
    {
        if (isset($this->classTable[$decl->name])) {
            $this->currentTypeParams = $this->classTable[$decl->name]->typeParams;
            $this->currentTypeBounds = $this->classTable[$decl->name]->typeParamBounds;
        }
        $this->currentTypeSubst = $this->memberTypeSubst($decl);
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        $this->currentLowerClass = $decl->name;
        $this->currentStaticClass = $decl->name;
    }

    private function throwErrorExpr(string $message): Node
    {
        return new Call(
            '__mir_throw_error',
            [new StringConst($message, Type::string_())],
            Type::cell(),
        );
    }

    /**
     * The literal name a `define()` first argument spells: a string literal (`__NAMESPACE__` is one by parse
     * time), a `.` concatenation of foldable parts, or a constant already known as a string. '' when it
     * is only known at run time.
     */
    private function foldDefineName(\Parser\Ast\Expr $e): string
    {
        if ($e->kind === 'StringLiteral') { return $this->stringLitValue($e); }
        if ($e->kind === 'BinaryOp' && $this->binaryOp($e) === '.') {
            $l = $this->foldDefineName($this->binaryLeft($e));
            if ($l === '') { return ''; }
            $r = $this->foldDefineName($this->binaryRight($e));
            return $r === '' ? '' : $l . $r;
        }
        if ($e->kind === 'Identifier') {
            $u = $this->userConstants[$this->constBareName($this->identifierName($e))] ?? null;
            if ($u !== null && $u->kind === 'StringLiteral') { return $this->stringLitValue($u); }
        }
        return '';
    }

    /** The trailing segment of a possibly-namespaced constant — or call — name. */
    private function registerUnconditionalDefines(array $stmts): void {
        foreach ($stmts as $stmt) {
            if ($stmt->kind === 'Namespace' && $stmt->body !== null) {
                $this->registerUnconditionalDefines($stmt->body->statements);
                continue;
            }
            if ($stmt->kind !== 'Expression') { continue; }
            $de = $stmt->expr;
            if ($de->kind !== 'Call') { continue; }
            if (\strtolower($this->constBareName($de->function)) !== 'define') { continue; }
            $dargs = $de->args;
            if (\count($dargs) < 2) { continue; }
            $dname = $this->foldDefineName($dargs[0]);
            if ($dname === '') { continue; }
            $this->registerDefinedConstant($this->constBareName($dname), $dargs[1]);
        }
    }

    /**
     * Register a run-time cell for every literal-named `define()` not already
     * known. Function and method bodies are still unparsed (lazy) here, so their
     * source slice is scanned textually; everything else is walked.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     */
    private function registerRuntimeDefines(array $stmts): void
    {
        $names = [];
        $w = new \Analyze\AstWalk(false);
        $w->stmts($stmts);
        foreach ($w->exprs as $e) {
            if ($e->kind !== 'Call' || \count($e->args) < 2) { continue; }
            if (\strtolower($this->constBareName($e->function)) !== 'define') { continue; }
            $dname = $this->foldDefineName($e->args[0]);
            if ($dname === '') { continue; }
            $names[$this->constBareName($dname)] = true;
        }
        $names = $names + $this->collectLazyDefineNames($stmts);
        foreach ($names as $n => $_) {
            if (isset($this->userConstants[$n]) || isset($this->runtimeConstants[$n])) { continue; }
            $this->registerRuntimeConstantCell($n);
        }
    }

    /**
     * @param \Parser\Ast\Stmt[] $stmts
     * @return array<string, bool>
     */
    private function collectLazyDefineNames(array $stmts): array
    {
        $names = [];
        foreach ($stmts as $stmt) {
            if ($stmt->kind === 'Namespace' && $stmt->body !== null) {
                $names = $names + $this->collectLazyDefineNames($stmt->body->statements);
            } elseif ($stmt->kind === 'Function') {
                $names = $names + $this->scanLazyBody($stmt->decl->lazyBody);
            } elseif ($stmt->kind === 'Class') {
                foreach ($stmt->decl->methods as $m) { $names = $names + $this->scanLazyBody($m->lazyBody); }
            }
        }
        return $names;
    }

    /** @return array<string, bool> */
    private function scanLazyBody(?\Parser\Ast\LazyBody $lb): array
    {
        $names = [];
        if ($lb === null || $lb->source === '') { return $names; }
        $slice = \substr($lb->source, $lb->start, $lb->end - $lb->start);
        if (\strpos($slice, 'define') === false) { return $names; }
        if (\preg_match_all('/\bdefine\s*\(\s*(?:\'([A-Za-z_][A-Za-z0-9_\\\\]*)\'|"([A-Za-z_][A-Za-z0-9_\\\\]*)")\s*,/', $slice, $mm, \PREG_SET_ORDER) === false) { return $names; }
        foreach ($mm as $m) {
            $n = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            if ($n !== '') { $names[$this->constBareName($n)] = true; }
        }
        return $names;
    }

    private function registerRuntimeConstantCell(string $name): void
    {
        $cell = '@const_' . $this->sanitizeSym($name);
        $this->module->addGlobalCell($cell, new IntConst(0, Type::int_()));
        $this->module->addGlobalCell($cell . '_set', new IntConst(0, Type::int_()));
        $this->runtimeConstants[$name] = $cell;
    }

    /** Record `define(N, <value>)`: inlined when constant, a module cell when the value is run-time. */
    private function registerDefinedConstant(string $name, \Parser\Ast\Expr $value): void
    {
        $w = new \Analyze\AstWalk(false);
        $w->exprTree($value);
        $runtime = false;
        foreach ($w->exprs as $e) {
            if ($e instanceof \Parser\Ast\Variable || $e instanceof \Parser\Ast\CallExpr
                || $e instanceof \Parser\Ast\NewExpr || $e instanceof \Parser\Ast\NewDynExpr
                || $e instanceof \Parser\Ast\MethodCallExpr || $e instanceof \Parser\Ast\StaticCall) {
                $runtime = true;
                break;
            }
        }
        if (!$runtime) { $this->userConstants[$name] = $value; return; }
        $this->registerRuntimeConstantCell($name);
    }
    private function constBareName(string $raw): string
    {
        return $this->bareName($raw);
    }

    /**
     * Register `define('N', <const-expr>)` bodies guarded by `if (!defined('N'))`.
     *
     * Recurses so a bootstrap that wraps its whole block in another `if` still
     * registers, and walks `else` / `elseif` arms for the same reason. Only the
     * guard's OWN name is registered from its arm — a `!defined('A')` arm that
     * also defines `B` says nothing about whether B should exist, so B is left
     * alone. An already-registered name is never overwritten, which is both
     * php's first-define-wins and what keeps the unconditional pass above
     * authoritative. It also makes the duplicate harmless in the case that
     * actually occurs: a polyfill ships bootstrap.php AND bootstrap80.php,
     * composer picks one at runtime, and whole-program AOT compiles both.
     */
    private function registerGuardedDefines(\Parser\Ast\Stmt $stmt): void
    {
        if ($stmt->kind !== 'If') { return; }
        $guarded = $this->negatedDefinedName($stmt->condition);
        if ($guarded !== null) {
            foreach ($stmt->then->statements as $inner) {
                $this->registerDefineFor($inner, $guarded);
            }
        }
        foreach ($stmt->then->statements as $inner) {
            $this->registerGuardedDefines($inner);
        }
        foreach ($stmt->elseifs as $arm) {
            $armGuard = $this->negatedDefinedName($arm->condition);
            foreach ($arm->body->statements as $inner) {
                if ($armGuard !== null) { $this->registerDefineFor($inner, $armGuard); }
                $this->registerGuardedDefines($inner);
            }
        }
        if ($stmt->else !== null) {
            foreach ($stmt->else->statements as $inner) {
                $this->registerGuardedDefines($inner);
            }
        }
    }

    /** `!defined('N')` — the bare constant name N, or null for any other shape. */
    private function negatedDefinedName(\Parser\Ast\Expr $cond): ?string
    {
        if ($cond->kind !== 'UnaryOp' || $cond->op !== '!') { return null; }
        $call = $cond->operand;
        if ($call->kind !== 'Call') { return null; }
        if (\strtolower($this->constBareName($call->function)) !== 'defined') { return null; }
        if (\count($call->args) !== 1) { return null; }
        if ($call->args[0]->kind !== 'StringLiteral') { return null; }
        return $this->constBareName($this->stringLitValue($call->args[0]));
    }

    /** Register `$stmt` if it is exactly `define('<$guarded>', <const-expr>);`. */
    private function registerDefineFor(\Parser\Ast\Stmt $stmt, string $guarded): void
    {
        if ($stmt->kind !== 'Expression') { return; }
        $de = $stmt->expr;
        if ($de->kind !== 'Call') { return; }
        if (\strtolower($this->constBareName($de->function)) !== 'define') { return; }
        if (\count($de->args) < 2) { return; }
        if ($de->args[0]->kind !== 'StringLiteral') { return; }
        $name = $this->constBareName($this->stringLitValue($de->args[0]));
        if ($name !== $guarded) { return; }
        if (isset($this->userConstants[$name]) || isset($this->runtimeConstants[$name])) { return; }
        $this->registerDefinedConstant($name, $de->args[1]);
    }

    private function staticPropRef(string $rawClass, string $rawName): ?StaticProp_
    {
        $cls = $this->resolveStaticClass($rawClass);
        $this->noteStaticClassRef($cls);
        $pn = $rawName;
        if (\strlen($pn) > 0 && $pn[0] === '$') { $pn = \substr($pn, 1); }
        $dc = $this->staticPropDeclClass($cls, $pn);
        if ($dc === '') { return null; }
        $global = '@' . $this->sanitizeSym($dc . '__sp_' . $pn);
        $pt = $this->staticPropTypes[$dc . '::' . $pn] ?? Type::int_();
        // An UNHINTED static (`public static $x`) is a `mixed` slot: every store
        // into a slot declared UNKNOWN boxes ({@see EmitLlvmObjects::
        // emitStoreStaticProp} — scalars, and since W4 arrays and objects too),
        // so the read is honestly a CELL. Typing it cell was reverted once,
        // when an array still rode the slot RAW; that producer is closed
        // (docs/design/value-channels.md, P2). A bare `array` hint is not this
        // case: it lowers to an erased ARRAY type, whose reads InferScans
        // refines from the element stores and whose slot holds a raw pointer.
        if ($pt->kind === Type::KIND_UNKNOWN) { $pt = Type::cell(); }
        return new StaticProp_($global, $pt);
    }

    /** The static property is declared with a hint that turns an int into a float ({@see TypeCheck::intToFloatHint}). */
    private function staticPropIntToFloat(string $rawClass, string $rawName): bool
    {
        $pn = \ltrim($rawName, '$');
        $dc = $this->staticPropDeclClass($this->resolveStaticClass($rawClass), $pn);
        $pm = isset($this->classTable[$dc]) ? ($this->classTable[$dc]->propertyMeta[$pn] ?? null) : null;
        return $pm !== null && TypeCheck::intToFloatHint($pm->typeHint);
    }

    /**
     * `static $a = e, $b;` → one {@see StaticLocalDecl_} per binding,
     * each backed by a module global cell `@__sl_<fn>__<name>`. A binding
     * with an initialiser also gets a once-init guard cell so the init
     * runs on the first call only.
     *
     * The name is SANITIZED, like a static property's: inside a namespaced
     * function the cell would otherwise be `@Ns\fn__sl_x`, and a backslash in
     * an unquoted LLVM identifier is a parse error ("expected '=' in global
     * variable"). Every static local in this tree happened to sit in a
     * global-namespace file, so the whole class of function was unbuildable
     * without anyone finding out.
     */
    private function lowerStaticLocal(\Parser\Ast\StaticLocalStmt $stmt): Node
    {
        // Sanitize the class+fn base like the static-PROPERTY path (__sp_): a
        // namespaced class (`Symfony\Component\…`) has backslashes, which are
        // illegal in an unquoted LLVM global name (`@…\… = global` → "expected '='").
        $rawBase = $this->currentLowerClass !== ''
            ? $this->currentLowerClass . '__' . $this->currentLowerFn
            : $this->currentLowerFn;
        $nodes = [];
        foreach ($stmt->decls as $d) {
            if (isset($this->boundStatics[$d->name])) {
                if ($this->boundStatics[$d->name] && $d->default !== null) {
                    $sp = $stmt->span;
                    $flag = \Parser\Ast\Expr::variable('__stf_' . $d->name, $sp);
                    $run = new \Parser\Ast\Block([
                        \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign($flag, \Parser\Ast\Expr::bool(true, $sp), $sp), $sp),
                        \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable($d->name, $sp), $d->default, $sp), $sp),
                    ], $sp);
                    $nodes[] = $this->lowerStmt(\Parser\Ast\Stmt::if_(\Parser\Ast\Expr::unary('!', $flag, $sp), $run, [], null, $sp));
                }
                continue;
            }
            $this->cellDecls[$this->currentLowerClass . '::' . $this->currentLowerFn][$d->name] = true;
            // `@__sl_` first: `@<fn>__sl_<name>` of a function named `g` read as the global cell `@g__sl_t` of `$_sl_t`
            $cell = '@__sl_' . $this->sanitizeSym($rawBase . '__' . $d->name);
            $this->module->addGlobalCell($cell, new IntConst(0, Type::int_()));
            $guard = '';
            $init = null;
            if ($d->default !== null) {
                $init = $this->lowerExpr($d->default);
            }
            // `static $x = null;` IS `static $x;` — the cell already starts as
            // null, and typing the local from a null initialiser hid every later
            // store ($x === null stayed true on every call, so the array behind
            // it was rebuilt each time). Init-less, the decl is typed from the
            // join of its stores ({@see InferTypes::scanStaticLocalTypes}).
            if ($init !== null && $init->kind === Node::KIND_NULL_CONST) {
                $init = null;
            }
            if ($init !== null) {
                $guard = $cell . '__init';
                $this->module->addGlobalCell($guard, new IntConst(0, Type::int_()));
            }
            $nodes[] = new StaticLocalDecl_($d->name, $cell, $guard, $init, Type::int_());
        }
        return new Block($nodes, Type::void());
    }

    private function lowerCast(\Parser\Ast\Cast $expr): Node
    {
        $operand = $this->lowerExpr($expr->operand);
        $c = \strtolower($expr->cast);
        // `(void) f()` evaluates and discards. Lowering it AWAY (rather than
        // minting a Cast node) keeps the call node in statement position, which
        // is what emitDiscardedCallRelease keys on — a Cast wrapper would hide
        // the call from it and LEAK the discarded result.
        if ($c === 'void') { return $operand; }
        $target = 'int';
        $type = Type::int_();
        if ($c === 'float' || $c === 'double') { $target = 'float'; $type = Type::float_(); }
        elseif ($c === 'string') { $target = 'string'; $type = Type::string_(); }
        elseif ($c === 'bool' || $c === 'boolean') { $target = 'bool'; $type = Type::bool_(); }
        elseif ($c === 'object') { $target = 'object'; $type = Type::obj('stdClass'); }
        // `(array)` keys are NOT string. php's rule is per-kind and decided at
        // RUNTIME: an object yields its property names, a list yields 0..n-1, a
        // scalar yields the single key 0 — which is exactly why the emitter
        // dispatches on the tag ({@see Passes\EmitLlvmExpr::emitCast}). Claiming
        // `string` let `is_string($k)` FOLD TO TRUE over a key the runtime hands
        // back as a cell, and the true arm then bitcast that cell to a string
        // pointer: `foreach ((array)$v as $k => $_) { is_string($k) ? $k : … }`
        // SIGSEGV'd in `__mir_rc_release_str`. The key is erased; say so.
        elseif ($c === 'array')  { $target = 'array'; $type = Type::assoc(Type::cell(), Type::cell()); }
        return new Cast($target, $operand, $type);
    }

    private function lowerMatch(\Parser\Ast\MatchExpr $expr): Match_
    {
        $subject = $this->lowerExpr($expr->subject);
        $arms = [];
        foreach ($expr->arms as $arm) {
            $conds = null;
            if ($arm->conds !== null) {
                $conds = [];
                foreach ($arm->conds as $c) { $conds[] = $this->lowerExpr($c); }
            }
            $body = $this->lowerExpr($arm->body);
            $arms[] = new MatchArm_($conds, $body);
        }
        // No `default`: php throws UnhandledMatchError. The subject is read again
        // for the message, so an impure one is evaluated ONCE into a temp that
        // the (synthesised) default arm reads back.
        $hasDefault = false;
        foreach ($arms as $a) {
            if ($a->conds === null) { $hasDefault = true; }
        }
        if (!$hasDefault) {
            $sk = $subject->kind;
            if ($sk === Node::KIND_LOAD_LOCAL || $sk === Node::KIND_INT_CONST
                || $sk === Node::KIND_STRING_CONST || $sk === Node::KIND_BOOL_CONST) {
                $again = \Compile\Mir\NodeClone::node($subject);
            } else {
                $tmp = '__match_' . (string)$this->destrCounter;
                $this->destrCounter = $this->destrCounter + 1;
                $again = new LoadLocal($tmp, Type::unknown());
                $subject = new StoreLocal($tmp, $subject, Type::unknown());
            }
            $msg = new Call('__mc_unhandled_match_msg', [$again], Type::string_());
            $err = new NewObj('UnhandledMatchError', [$msg], Type::obj('UnhandledMatchError'));
            $arms[] = new MatchArm_(null, new Throw_($err, Type::void()));
        }
        return new Match_($subject, $arms, Type::unknown());
    }

    /**
     * `$y = &$x` — local reference binding. When both sides are plain
     * locals, `$y` aliases `$x`'s slot (RefAlias_). Other sources
     * (e.g. `&fn()` by-ref return) fall back to a value copy — not
     * true reference semantics, but non-crashing.
     */
    private function lowerRefAssign(\Parser\Ast\RefAssign $expr): Node
    {
        $bind = $this->lowerRefAssignStmt($expr);
        if ($expr !== $this->stmtAssign && $expr->target->kind === 'Variable' && ($bind instanceof RefAlias_ || $bind instanceof RefBind_ || $bind instanceof RefAddr_)) {
            // a binding used as a value (`null !== $e = &self::$cache[$k]`, ClassExistenceResource): the binding, then
            // the variable it bound
            return new Block([$bind, new LoadLocal($this->varName($expr->target), Type::unknown())], Type::unknown());
        }
        return $bind;
    }

    private function lowerRefAssignStmt(\Parser\Ast\RefAssign $expr): Node
    {
        if ($expr->target->kind === 'Variable' && $expr->source->kind === 'DynProp') {
            $dp = $this->dynPropBase($expr->source);
            if ($dp !== null) { return $this->lowerDynPropRef($dp, $expr); }
        }
        if ($expr->target->kind === 'Variable' && $expr->source->kind === 'Variable') {
            return new RefAlias_($expr->target->name, $expr->source->name, Type::void());
        }
        // `$r = &fn(...)` / `$r = &$obj->m()` / `$r = &Cls::m()` — bind $r as a
        // reference to the by-ref return (the callee yields the raw address;
        // emitRefBind sets rawRefCall so the value-context deref is suppressed).
        //
        // `Invoke` is the fourth call shape and belongs here for the same
        // reason: `$c()`, and in particular an IMMEDIATELY-invoked closure like
        // symfony's `&\Closure::bind(fn &() => $this->p, $o, $o)()`. Without it
        // the whole expression fell through to storeToTarget and became a
        // silent VALUE COPY — every write through the "alias" was lost.
        if ($expr->target->kind === 'Variable'
            && ($expr->source->kind === 'Call'
                || $expr->source->kind === 'MethodCall'
                || $expr->source->kind === 'StaticCall'
                || $expr->source->kind === 'Invoke')) {
            return new RefBind_($expr->target->name, $this->lowerExpr($expr->source), Type::void());
        }
        // `$r = &$obj->prop` / `$r = &$a[$k]` — bind $r to the container slot's
        // ADDRESS so reads/writes of $r alias the property / element.
        if ($expr->target->kind === 'Variable'
            && ($expr->source->kind === 'PropertyAccess'
                || $expr->source->kind === 'ArrayAccess')) {
            $lv = $this->lowerExpr($expr->source);
            return new RefAddr_($expr->target->name, $lv, $lv->type);
        }
        // `$r = &C::$s` — the same bind. A static property is an
        // external-linkage global, so it is addressable exactly like the two
        // above; it simply had no arm and fell through to a value COPY, which
        // is a silent wrong answer rather than a refusal. Decided on the LOWERED
        // node, not the AST kind: `C::CONST` and `C::class` are StaticAccess too
        // and are not slots.
        if ($expr->target->kind === 'Variable' && $expr->source->kind === 'StaticAccess') {
            $lv = $this->lowerExpr($expr->source);
            if ($lv->kind === Node::KIND_STATIC_PROP) {
                return new RefAddr_($expr->target->name, $lv, $lv->type);
            }
            return $this->storeToTarget($expr->target, $lv);
        }
        // `$a[$k] = &$v` — the ELEMENT is the target. It fell through to the
        // value copy below and every write through the "reference" was lost;
        // symfony/polyfill-deepclone's `$values[$k] = &$value` (its "break hard
        // reference") is exactly this. The element receives a storable REF cell,
        // the same node `[&$v]` stores, and the emitter REPLACES the slot's
        // binding rather than writing through whatever reference it held —
        // which is the whole point of that line.
        if (($expr->target->kind === 'ArrayAccess' || $expr->target->kind === 'DynProp'
                || $expr->target->kind === 'PropertyAccess')
            && \Compile\Debug::$refCells
            && ($expr->source->kind === 'Variable'
                || $expr->source->kind === 'PropertyAccess'
                || $expr->source->kind === 'ArrayAccess')) {
            $lv = $this->lowerExpr($expr->source);
            $this->module->hasRefCells = true;
            return $this->storeToTarget($expr->target, new \Compile\Mir\RefCell_($lv, Type::cell()));
        }
        return $this->storeToTarget($expr->target, $this->lowerExpr($expr->source));
    }

    private function asVarVar(\Parser\Ast\Expr $e): \Parser\Ast\VarVar
    {
        /** @var \Parser\Ast\VarVar $e */
        return $e;
    }

    /** php: a constant is a temporary, so writing an element of one is a compile error (`CONST->p` is not). */
    private function checkConstWrite(\Parser\Ast\Expr $target): void
    {
        if ($target->kind !== 'ArrayAccess') { return; }
        $base = $target;
        while ($base instanceof \Parser\Ast\ArrayAccess) { $base = $base->array; }
        if ($base->kind === 'Identifier'
            || ($base instanceof \Parser\Ast\StaticAccess && !\str_starts_with($base->name, '$'))) {
            $this->lowerFail('const.write', 'Cannot use temporary expression in write context', $target->span,
                'Cannot use temporary expression in write context at line ' . (string)$target->span->line);
        }
    }
    private function lowerAssign(\Parser\Ast\Assign $expr): Node
    {
        $this->checkConstWrite($expr->target);
        if ($expr->target->kind === 'VarVar') {
            $this->sawExtract = true;
            return new Block([new Call(ExtractScope::VV_WRITE, [
                $this->lowerExpr($this->asVarVar($expr->target)->nameExpr),
                $this->lowerExpr($expr->value),
            ], Type::unknown())], Type::unknown());
        }
        if ($expr->value->kind === 'RefAssign' && $expr->value instanceof \Parser\Ast\RefAssign && $expr->value->target->kind === 'Variable') {
            // `$v = $r = &$s->getUsageIndex()` (ProfilerListener): the binding, then `$v = $r` — the binding statement
            // itself has no value
            return new Block([
                $this->lowerRefAssign($expr->value),
                $this->lowerAssign(\Parser\Ast\Expr::assign($expr->target, $expr->value->target, $expr->span)),
            ], Type::unknown());
        }
        if ($expr->target->kind === 'Variable') {
            $this->trackCallableAssign($this->varName($expr->target), $expr->value);
        }
        // `self::${$name}[$k] = $v` and its nested spellings. The target is
        // rebuilt once per candidate static and re-lowered, so an arbitrarily
        // deep index chain comes along for free — there is no new store node.
        $dyn = $this->dynStaticPropBase($expr->target);
        if ($dyn !== null) { return $this->lowerDynStaticStore($dyn, $expr); }
        if ($expr->target->kind === 'ArrayAccess') {
            $dp = $this->dynPropBase($expr->target);
            if ($dp !== null) { return $this->lowerDynPropStore($dp, $expr); }
        }
        if ($expr->target->kind === 'ArrayLit' && $this->destructureHasRef($expr->target)) {
            return $this->lowerRefDestructure($expr->target, $expr->value);
        }
        $h = $this->hoistLvalueExpr($expr);
        if ($h !== null) { return $h; }
        // `$o[$k] = <computed>` as a VALUE: an ArrayAccess store has no result of its
        // own, so park the computed value in a local and yield that.
        if ($expr !== $this->stmtAssign && $expr->target->kind === 'ArrayAccess'
            && $this->lvPure($expr->target->array) && !$this->lvPure($expr->value)
            && ($expr->target->index === null || $this->lvPure($expr->target->index))) {
            $value = $this->lowerExpr($expr->value);
            // A BORROWED read (`$a[i]`, `$o->p`) is not a freshly built value: it already
            // round-trips through the plain store, while parking it in a temp made `===`
            // against the object it was assigned come out false (widened-global elements).
            $vk = $expr->value->kind;
            if ($vk === 'ArrayAccess' || $vk === 'PropertyAccess') { return $this->storeToTarget($expr->target, $value); }
            $vtmp = '__av_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $blk = new Block([
                new StoreLocal($vtmp, $value, $value->type),
                $this->storeToTarget($expr->target, new LoadLocal($vtmp, $value->type)),
                new LoadLocal($vtmp, $value->type),
            ], $value->type);
            $blk->fromLast = true;
            return $blk;
        }
        $value = $this->lowerExpr($expr->value);
        // `$a[$k] = $a`: php takes the value first, so the store separates the array from it.
        // The element store runs its copy-on-write BEFORE it evaluates the value: rc 1, no
        // copy, and the array held itself (Twig's `$context['_parent'] = $context`).
        if ($expr->target->kind === 'ArrayAccess' && $this->valueHoldsStoreRoot($value, $expr->target)) {
            $vtmp = '__av_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            return new Block([
                new StoreLocal($vtmp, $value, $value->type),
                $this->storeToTarget($expr->target, new LoadLocal($vtmp, $value->type)),
                new LoadLocal($vtmp, $value->type),
            ], $value->type);
        }
        return $this->storeToTarget($expr->target, $value);
    }

    /** Can `$value` carry the whole array `$target` writes into? A read of one of its elements cannot. */
    private function valueHoldsStoreRoot(Node $value, \Parser\Ast\Expr $target): bool
    {
        $cur = $target;
        while ($cur->kind === 'ArrayAccess') { $cur = $this->arrayAccessBase($this->asArrayAccess($cur)); }
        if ($cur->kind === 'Variable') { return $this->nodeReadsWhole($value, 'l', $this->varName($this->asVariable($cur))); }
        if ($cur->kind === 'PropertyAccess') { return $this->nodeReadsWhole($value, 'p', $this->asPropAst($cur)->property); }
        if ($cur->kind === 'StaticAccess') { return $this->nodeReadsWhole($value, 's', ''); }
        return false;
    }

    private function asPropAst(\Parser\Ast\Expr $e): \Parser\Ast\PropertyAccess
    {
        /** @var \Parser\Ast\PropertyAccess $e */
        return $e;
    }

    private function nodeReadsWhole(Node $n, string $rootKind, string $name): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_CLOSURE) { return false; }
        if ($k === Node::KIND_LOAD_LOCAL) { return $rootKind === 'l' && $n->name === $name; }
        if ($k === Node::KIND_PROPERTY_ACCESS) { return $rootKind === 'p' && $n->property === $name; }
        if ($k === Node::KIND_STATIC_PROP) { return $rootKind === 's'; }
        if ($k === Node::KIND_ARRAY_ACCESS) { return $this->nodeReadsWhole($n->index, $rootKind, $name); }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($this->nodeReadsWhole($c, $rootKind, $name)) { return true; }
        }
        return false;
    }

    /**
     * The {@see \Parser\Ast\DynamicStaticProp} an assignment target bottoms out
     * at, walking down index expressions, or null when it does not.
     */
    private function dynStaticPropBase(\Parser\Ast\Expr $t): ?\Parser\Ast\DynamicStaticProp
    {
        $cur = $t;
        while ($cur->kind === 'ArrayAccess') { $cur = $this->arrayAccessBase($cur); }
        if ($cur->kind === 'DynamicStaticProp') { return $this->asDynStaticProp($cur); }
        return null;
    }

    private function arrayAccessBase(\Parser\Ast\ArrayAccess $a): \Parser\Ast\Expr { return $a->array; }

    private function asDynProp(\Parser\Ast\Expr $e): \Parser\Ast\DynProp
    {
        /** @var \Parser\Ast\DynProp $e */
        return $e;
    }

    private function asVariable(\Parser\Ast\Expr $e): \Parser\Ast\Variable
    {
        /** @var \Parser\Ast\Variable $e */
        return $e;
    }

    /**
     * The `$this->$name` a target / source bottoms out at (walking index
     * expressions), or null. Only `$this` of a known class with a plain variable
     * name qualifies: its declared properties are the closed candidate set the
     * runtime name can select, and the name may be re-read by the fallback arm.
     */
    private function dynPropBase(\Parser\Ast\Expr $t): ?\Parser\Ast\DynProp
    {
        $cur = $t;
        while ($cur->kind === 'ArrayAccess') { $cur = $this->arrayAccessBase($this->asArrayAccess($cur)); }
        if ($cur->kind !== 'DynProp') { return null; }
        $d = $this->asDynProp($cur);
        if ($d->nullsafe || $d->object->kind !== 'Variable' || $d->name->kind !== 'Variable') { return null; }
        if ($this->varName($this->asVariable($d->object)) !== 'this') { return null; }
        if (!isset($this->classTable[$this->currentLowerClass])) { return null; }
        return $d;
    }

    /**
     * Declared instance properties of the current class.
     *
     * @return string[]
     */
    private function dynPropCandidates(bool $arraysOnly): array
    {
        $cd = $this->classTable[$this->currentLowerClass];
        $out = [];
        foreach ($cd->propertyNames as $nm) {
            if ($arraysOnly && !($cd->propertyArrayHinted[$nm] ?? false)) { continue; }
            $out[] = $nm;
        }
        return $out;
    }

    /** `$target` with its `$this->$name` base replaced by the concrete `$this->prop`. */
    private function substDynPropBase(\Parser\Ast\Expr $target, string $prop): \Parser\Ast\Expr
    {
        if ($target->kind === 'DynProp') {
            return new \Parser\Ast\PropertyAccess($this->asDynProp($target)->object, $prop, false, $target->span);
        }
        $aa = $this->asArrayAccess($target);
        $base = $this->substDynPropBase($this->arrayAccessBase($aa), $prop);
        return \Parser\Ast\Expr::arrayAccess($base, $this->arrayAccessIndex($aa), $target->span);
    }

    /**
     * `$this->$name[...] = v`: an element write needs the property SLOT, which the
     * dynamic read / write helpers do not hand out — the write landed in a copy.
     * Evaluate name and value once, then store through the concrete slot; a name
     * matching no declared property takes the lowering the site had before.
     */
    private function lowerDynPropStore(\Parser\Ast\DynProp $dyn, \Parser\Ast\Assign $expr): Node
    {
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $nameTmp = '__dynp_n' . $id;
        $valTmp = '__dynp_v' . $id;
        $valNode = $this->lowerExpr($expr->value);
        $stmts = [
            new StoreLocal($nameTmp, $this->lowerExpr($this->dynPropName($dyn)), Type::string_()),
            new StoreLocal($valTmp, $valNode, $valNode->type),
        ];
        $names = $this->dynPropCandidates(false);
        $chain = new Block([$this->storeToTarget($expr->target, new LoadLocal($valTmp, $valNode->type))], Type::void());
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $nm = $names[$i];
            $tgt = $this->substDynPropBase($expr->target, $nm);
            $arm = new Block([$this->storeToTarget($tgt, new LoadLocal($valTmp, $valNode->type))], Type::void());
            $chain = new Block([new If_(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($nm, Type::string_()), '==='),
                $arm,
                $chain,
            )], Type::void());
        }
        $stmts[] = $chain;
        return new Block($stmts, Type::void());
    }

    private function erasedRefAddr(string $target, Node $lv): RefAddr_
    {
        $r = new RefAddr_($target, $lv, Type::unknown());
        $r->erased = true;
        return $r;
    }

    /**
     * `$r = &$this->$name`: `$r` must alias the property slot, which only a
     * concrete property has. Dispatch over the array-typed properties (one
     * representation, so one type for `$r`); any other name throws — a value copy would lose every write through `$r`.
     */
    private function lowerDynPropRef(\Parser\Ast\DynProp $dyn, \Parser\Ast\RefAssign $expr): Node
    {
        $nameTmp = '__dynp_n' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $stmts = [new StoreLocal($nameTmp, $this->lowerExpr($this->dynPropName($dyn)), Type::string_())];
        $names = $this->dynPropCandidates(true);
        $chain = new Block([new Call(
            '__mir_throw_error',
            [new Concat(
                new StringConst('Cannot take a reference to dynamic property ', Type::string_()),
                new LoadLocal($nameTmp, Type::string_()),
            )],
            Type::cell(),
        )], Type::void());
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $nm = $names[$i];
            $lv = $this->lowerExpr($this->substDynPropBase($expr->source, $nm));
            $chain = new Block([new If_(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($nm, Type::string_()), '==='),
                new Block([$this->erasedRefAddr($this->varName($this->asVariable($expr->target)), $lv)], Type::void()),
                $chain,
            )], Type::void());
        }
        $stmts[] = $chain;
        return new Block($stmts, Type::void());
    }

    private function asDynStaticProp(\Parser\Ast\Expr $e): \Parser\Ast\DynamicStaticProp
    {
        /** @var \Parser\Ast\DynamicStaticProp $e */
        return $e;
    }

    private function dynStaticPropClass(\Parser\Ast\DynamicStaticProp $e): string { return $e->class; }
    private function dynStaticPropNameExpr(\Parser\Ast\DynamicStaticProp $e): \Parser\Ast\Expr { return $e->nameExpr; }

    /**
     * Every static property name `$class` can answer to, its own and inherited.
     * The set is closed at compile time, which is the whole reason a computed
     * name can be compiled at all.
     *
     * @return string[]
     */
    private function dynStaticCandidates(string $class): array
    {
        /** @var string[] $out */
        $out = [];
        $seen = [];
        $c = $class;
        while ($c !== '') {
            $pfx = $c . '::';
            $n = \strlen($pfx);
            foreach ($this->staticProps as $key => $_) {
                if (\substr($key, 0, $n) !== $pfx) { continue; }
                $nm = \substr($key, $n);
                if (isset($seen[$nm])) { continue; }
                $seen[$nm] = true;
                $out[] = $nm;
            }
            if (!isset($this->classTable[$c])) { break; }
            $c = $this->classTable[$c]->parent;
        }
        return $out;
    }

    /**
     * `$target` with its {@see \Parser\Ast\DynamicStaticProp} base replaced by
     * the concrete `Class::$name`, index chain preserved.
     */
    private function substDynStaticBase(\Parser\Ast\Expr $target, string $class, string $prop): \Parser\Ast\Expr
    {
        if ($target->kind === 'DynamicStaticProp' || $target->kind === 'DynamicStaticAccess') {
            return \Parser\Ast\Expr::staticAccess($class, '$' . $prop, $target->span);
        }
        $aa = $this->asArrayAccess($target);
        $base = $this->substDynStaticBase($this->arrayAccessBase($aa), $class, $prop);
        return \Parser\Ast\Expr::arrayAccess($base, $this->arrayAccessIndex($aa), $target->span);
    }

    /**
     * The `$x::$p` an element write `$x::$p[…]` goes into, else null. (A native library's stays as written: the program
     * that links it answers it, {@see lowerDynStaticAccess}.)
     */
    private function dynStaticElem(\Parser\Ast\Expr $target): ?\Parser\Ast\DynamicStaticAccess
    {
        if ($target->kind !== 'ArrayAccess' || \Compile\Native\NativeLib::$building) { return null; }
        while ($target->kind === 'ArrayAccess') { $target = $this->arrayAccessBase($this->asArrayAccess($target)); }
        return $target instanceof \Parser\Ast\DynamicStaticAccess && \str_starts_with($target->name, '$') ? $target : null;
    }

    /** An element write (`$value`) or unset (null) of `$x::$p[…]`: one arm per class declaring `$p`, as {@see storeDynStaticProp}. */
    private function dynStaticElemChain(\Parser\Ast\DynamicStaticAccess $e, \Parser\Ast\Expr $target, ?Node $value): Node
    {
        $span = $e->span;
        $prop = \substr($e->name, 1);
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $cls = '__dynec' . $id;
        $val = '__dynev' . $id;
        $chain = new Block([], Type::void());
        foreach ($this->classTable as $cname => $cd) {
            if ($this->staticPropRef($cname, $e->name) === null) { continue; }
            $t = $this->substDynStaticBase($target, $cname, $prop);
            $arm = $value === null
                ? $this->lowerExpr(\Parser\Ast\Expr::call('unset', [$t], $span))
                : $this->storeToTarget($t, new LoadLocal($val, $value->type));
            $chain = new Block([new If_(
                new Cmp(new LoadLocal($cls, Type::string_()), new StringConst($cname, Type::string_()), '==='),
                new Block([$arm], Type::void()),
                $chain,
            )], Type::void());
        }
        $name = new StoreLocal($cls, $this->lowerExpr($this->dynClassName($e->receiver, $span)), Type::string_());
        if ($value === null) { return new Block([$name, $chain], Type::void()); }
        return new Block([new StoreLocal($val, $value, $value->type), $name, $chain, new LoadLocal($val, $value->type)], $value->type);
    }

    private function asArrayAccess(\Parser\Ast\Expr $e): \Parser\Ast\ArrayAccess
    {
        /** @var \Parser\Ast\ArrayAccess $e */
        return $e;
    }

    private function arrayAccessIndex(\Parser\Ast\ArrayAccess $a): ?\Parser\Ast\Expr { return $a->index; }

    /**
     * A read through a computed static-property name, as a ternary chain over
     * the concrete slots. The name is evaluated once into a temporary — it can
     * be an arbitrary expression (`self::${$annotation.'Methods'}`), so
     * re-evaluating it per arm would run its side effects N times.
     */
    /**
     * php's own wording for a computed name that matched nothing, with the name
     * itself in it — so it is built at RUNTIME, not baked as a constant.
     */
    private function dynStaticThrow(string $cls, string $nameTmp): Node
    {
        return new Call(
            '__mir_throw_error',
            [new Concat(
                new StringConst('Access to undeclared static property ' . $cls . '::$', Type::string_()),
                new LoadLocal($nameTmp, Type::string_()),
            )],
            Type::cell(),
        );
    }

    private function lowerDynStaticPropRead(\Parser\Ast\DynamicStaticProp $dyn): Node
    {
        $cls = $this->resolveStaticClass($this->dynStaticPropClass($dyn));
        $names = $this->dynStaticCandidates($cls);
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $nameTmp = '__dynsp_r' . $id;
        // Lower every arm FIRST and unify what the arms actually produce. The
        // declared slot type is not that: `private static array $a` with a
        // `@var array<string,string>` docblock reads back through the erased
        // static channel, so a chain typed from the declaration handed a tagged
        // word to __mir_array_retain_str and faulted. Typing it `cell`
        // unconditionally is the other trap — the array then came back EMPTY
        // while `isset()` still answered correctly, which is the kind of
        // half-right that hides a bug.
        /** @var Node[] $arms */
        $arms = [];
        foreach ($names as $nm) {
            $arms[] = $this->lowerExpr(\Parser\Ast\Expr::staticAccess($cls, '$' . $nm, $dyn->span));
        }
        $n = \count($names);
        if ($n === 0) {
            return new Block([
                $this->throwErrorExpr('Access to undeclared static property ' . $cls . '::$'),
                new NullConst(Type::null_()),
            ], Type::null_());
        }
        // The unknown-name throw is a STATEMENT GUARD, not the chain's last
        // else. Three value-position spellings were tried and all three broke,
        // each differently: the throw CALL dragged the chain to `cell`
        // (InferTypes re-derives a call's type from its callee) and a raw vec was
        // then retained as one, faulting in __mir_array_retain_str; a typed zero
        // dragged it to `unknown`; and re-reading a real slot still left the
        // wrapping Block carrying the `unknown` it was CONSTRUCTED with, because
        // the arms are only refined to their real types later. Nothing decided at
        // lowering time can be right. Out of value position the question does not
        // arise: the chain then holds only static-prop reads and InferTypes
        // unifies them itself.
        $guard = new Block([
            $this->dynStaticThrow($cls, $nameTmp),
        ], Type::void());
        for ($i = $n - 1; $i >= 0; $i = $i - 1) {
            $guard = new Block([new If_(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($names[$i], Type::string_()), '==='),
                new Block([], Type::void()),
                $guard,
            )], Type::void());
        }
        $chain = $arms[$n - 1];
        for ($i = $n - 2; $i >= 0; $i = $i - 1) {
            $chain = new Ternary(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($names[$i], Type::string_()), '==='),
                $arms[$i],
                $chain,
                $arms[$i]->type,
            );
        }
        $blk = new Block([
            new StoreLocal($nameTmp, $this->lowerExpr($this->dynStaticPropNameExpr($dyn)), Type::string_()),
            $guard,
            $chain,
        ], $chain->type);
        $blk->fromLast = true;
        return $blk;
    }

    /**
     * `Class::$name(args)` / `Class::{expr}(args)`: evaluate the name ONCE, then
     * dispatch to a literal static call per method the class can answer to. Each
     * arm keeps the ORIGINAL class spelling, so `self::`/`static::`/`parent::`
     * forward the late-static scope and pass `$this` exactly as the literal call
     * would. php matches method names case-insensitively; an unknown name throws
     * php's own Error from a statement guard, for the reason
     * {@see lowerDynStaticPropRead} gives.
     */
    private function lowerDynStaticMethodCall(\Parser\Ast\DynamicStaticMethodCall $dyn): Node
    {
        $spelled = $dyn->class;
        $cls = $this->resolveStaticClass($spelled);
        $names = [];
        foreach ($this->dynStaticMethodCandidates($cls) as $nm) {
            if ($this->dynCallArityFits($cls, $nm, $dyn->args)) { $names[] = $nm; }
        }
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $rawTmp = '__dynsm_n' . $id;
        $lowTmp = '__dynsm_l' . $id;
        $store = [
            new StoreLocal($rawTmp, $this->lowerExpr($dyn->nameExpr), Type::string_()),
            new StoreLocal($lowTmp, $this->lowerExpr(\Parser\Ast\Expr::call('strtolower',
                [\Parser\Ast\Expr::variable($rawTmp, $dyn->span)], $dyn->span)), Type::string_()),
        ];
        $throw = new Call(
            '__mir_throw_error',
            [new Concat(
                new Concat(
                    new StringConst('Call to undefined method ' . $cls . '::', Type::string_()),
                    new LoadLocal($rawTmp, Type::string_()),
                ),
                new StringConst('()', Type::string_()),
            )],
            Type::cell(),
        );
        $n = \count($names);
        if ($n === 0) {
            return new Block([$store[0], $store[1], $throw, new NullConst(Type::null_())], Type::null_());
        }
        /** @var Node[] $arms */
        $arms = [];
        foreach ($names as $nm) {
            $arms[] = $this->lowerExpr(\Parser\Ast\Expr::staticCall($spelled, $nm, $dyn->args, $dyn->span));
        }
        $guard = new Block([$throw], Type::void());
        for ($i = $n - 1; $i >= 0; $i = $i - 1) {
            $guard = new Block([new If_(
                new Cmp(new LoadLocal($lowTmp, Type::string_()), new StringConst(\strtolower($names[$i]), Type::string_()), '==='),
                new Block([], Type::void()),
                $guard,
            )], Type::void());
        }
        $chain = $arms[$n - 1];
        for ($i = $n - 2; $i >= 0; $i = $i - 1) {
            $chain = new Ternary(
                new Cmp(new LoadLocal($lowTmp, Type::string_()), new StringConst(\strtolower($names[$i]), Type::string_()), '==='),
                $arms[$i],
                $chain,
                $arms[$i]->type,
            );
        }
        return new Block([$store[0], $store[1], $guard, $chain], $chain->type);
    }

    /**
     * Whether a computed-name call's arguments could bind to `$method` at all.
     * Every candidate becomes a LITERAL call arm and is type-checked as one, so
     * a method the call can never mean — php-cs-fixer's
     * `self::{$this->fixingMap[$k]}($tokens, $index, $annotation)` beside the
     * class's one-argument `configure()` — would fail the build over an arm that
     * never runs. A spread or named argument keeps every candidate.
     *
     * @param \Parser\Ast\Expr[] $args
     */
    private function dynCallArityFits(string $class, string $method, array $args): bool
    {
        foreach ($args as $a) {
            if ($a->kind === 'Spread' || $a->kind === 'NamedArg') { return true; }
        }
        $argc = \count($args);
        // The class's method table first: it carries trait-mixed and inherited
        // methods, where the decl walk below only follows `extends`.
        $cd = $this->classTable[$class] ?? null;
        $meta = $cd !== null ? ($cd->methodMeta[$method] ?? null) : null;
        if ($meta !== null) {
            if ($argc < $meta->requiredParams()) { return false; }
            foreach ($meta->params as $pm) {
                if ($pm->variadic) { return true; }
            }
            return $argc <= \count($meta->params);
        }
        $params = $this->resolveMethodParams($class, $method);
        if ($params === null) { return true; }
        $required = 0;
        $variadic = false;
        foreach ($params as $p) {
            if ($this->paramIsVariadic($p)) { $variadic = true; continue; }
            if (!$this->paramHasDefault($p)) { $required = $required + 1; }
        }
        if ($argc < $required) { return false; }
        return $variadic || $argc <= \count($params);
    }

    private function paramIsVariadic(\Parser\Ast\Param $p): bool { return $p->variadic; }

    private function paramHasDefault(\Parser\Ast\Param $p): bool { return $p->default !== null; }

    /**
     * Every method name `$class` can answer to, its own and inherited, minus the
     * compiler's synthesised property-hook bodies.
     *
     * @return string[]
     */
    private function dynStaticMethodCandidates(string $class): array
    {
        /** @var string[] $out */
        $out = [];
        $seen = [];
        $c = $class;
        while ($c !== '' && isset($this->classTable[$c])) {
            $cd = $this->classTable[$c];
            foreach ($cd->methodNames as $nm => $_) {
                $nm = (string)$nm;
                $low = \strtolower($nm);
                if (isset($seen[$low]) || \str_contains($nm, '__hook_')) { continue; }
                $seen[$low] = true;
                $out[] = $nm;
            }
            $c = $cd->parent;
        }
        return $out;
    }

    /**
     * A store through a computed static-property name: evaluate the name and the
     * value ONCE, then dispatch to the concrete slot. An unknown name throws what
     * php throws, rather than silently writing nowhere — a hand-written dispatch
     * that quietly takes its default is the costliest bug shape in this compiler.
     */
    private function lowerDynStaticStore(\Parser\Ast\DynamicStaticProp $dyn, \Parser\Ast\Assign $expr): Node
    {
        $cls = $this->resolveStaticClass($this->dynStaticPropClass($dyn));
        $names = $this->dynStaticCandidates($cls);
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $nameTmp = '__dynsp_n' . $id;
        $valTmp = '__dynsp_v' . $id;
        $valNode = $this->lowerExpr($expr->value);
        $stmts = [
            new StoreLocal($nameTmp, $this->lowerExpr($this->dynStaticPropNameExpr($dyn)), Type::string_()),
            new StoreLocal($valTmp, $valNode, $valNode->type),
        ];
        $chain = new Block([
            $this->dynStaticThrow($cls, $nameTmp),
        ], Type::void());
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $nm = $names[$i];
            $tgt = $this->substDynStaticBase($expr->target, $cls, $nm);
            $arm = new Block([$this->storeToTarget($tgt, new LoadLocal($valTmp, $valNode->type))], Type::void());
            $chain = new Block([new If_(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($nm, Type::string_()), '==='),
                $arm,
                $chain,
            )], Type::void());
        }
        $stmts[] = $chain;
        return new Block($stmts, Type::void());
    }

    private static function holdsNoArray(Type $t): bool
    {
        return \in_array($t->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL, Type::KIND_STRING], true);
    }

    /** `$tmp = &C::${name}`: `$tmp` bound to the static slot the name picks; php's Error for any other. */
    private function lowerDynStaticRef(\Parser\Ast\DynamicStaticProp $dyn, string $tmp): Node
    {
        $cls = $this->resolveStaticClass($this->dynStaticPropClass($dyn));
        $names = $this->dynStaticCandidates($cls);
        $nameTmp = '__dynsp_f' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $chain = new Block([$this->dynStaticThrow($cls, $nameTmp)], Type::void());
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $lv = $this->lowerExpr(\Parser\Ast\Expr::staticAccess($cls, '$' . $names[$i], $dyn->span));
            $chain = new Block([new If_(
                new Cmp(new LoadLocal($nameTmp, Type::string_()), new StringConst($names[$i], Type::string_()), '==='),
                // (a slot that holds no array: looping over it raises)
                new Block([self::holdsNoArray($lv->type) ? new Foreach_($lv, null, $tmp . '_v', false, new Block([], Type::void()))
                    : new RefAddr_($tmp, $lv, $lv->type)], Type::void()),
                $chain,
            )], Type::void());
        }
        return new Block([new StoreLocal($nameTmp, $this->lowerExpr($this->dynStaticPropNameExpr($dyn)), Type::string_()), $chain], Type::void());
    }

    private function varName(\Parser\Ast\Variable $v): string { return $v->name; }

    /**
     * Update {@see $constCallables} for `$name = $value`: drop any callable
     * previously bound to `$name`, then record `$name` if `$value` is a callable
     * literal. (An array-callable's receiver needs no invalidation — the call is
     * lowered against the array slot snapshot `$name[0]`, not the live recv var.)
     */
    private function trackCallableAssign(string $name, \Parser\Ast\Expr $value): void
    {
        unset($this->constCallables[$name]);
        $info = $this->callableLiteralInfo($value);
        // `str_set` is NOT a straight-line binding — it is handled only via
        // {@see scanStableCallables} + the dynamic-invoke fall-through in
        // lowerInvoke (lowerConstCallable has no str_set arm). Keep it out of the
        // straight-line tracker so it never reaches lowerConstCallable's
        // string/array dispatch (which would misread its shape).
        if ($info !== null && $info['kind'] !== 'str_set') { $this->constCallables[$name] = $info; }
        // Track a `$var = new C(...)` binding for receiver-class-aware variadic
        // packing; any other assignment drops it (a later `$var->m()` then falls
        // back to the by-name union).
        unset($this->localNewClasses[$name]);
        if ($value->kind === 'New') { $this->localNewClasses[$name] = \ltrim($value->class, '\\'); }
    }

    /** Classify a callable-literal assignment value, or null. */
    private function callableLiteralInfo(\Parser\Ast\Expr $value): ?array
    {
        if ($value->kind === 'StringLiteral') {
            return ['kind' => 'str', 'name' => $this->strLitValue($value)];
        }
        // `$fn = cond ? 'preg_match_all' : 'preg_match'` — both arms name known
        // functions. Track the pair so the invoke dispatches on `$fn`'s VALUE to
        // DIRECT calls (a `#[RefOut]` out-arg like preg_match's `$matches` fills
        // by reference — a dynamic `$fn(...)` invoke cannot pass one by ref).
        if ($value->kind === 'Ternary') {
            $tv = $value;
            $thenE = $this->ternaryThenExpr($tv);
            $elseE = $this->ternaryElseExpr($tv);
            if ($thenE !== null && $thenE->kind === 'StringLiteral' && $elseE->kind === 'StringLiteral') {
                $n1 = $this->strLitValue($thenE);
                $n2 = $this->strLitValue($elseE);
                $known1 = $this->functionIsKnown($n1) || $n1 === 'preg_match' || $n1 === 'preg_match_all';
                $known2 = $this->functionIsKnown($n2) || $n2 === 'preg_match' || $n2 === 'preg_match_all';
                if ($known1 && $known2) {
                    // single array-valued slot makes the whole return MIXED — the
                    // reader then unboxes a raw string pointer as a cell and the
                    // compiler SIGSEGVs on the unrelated `arr_obj` path.
                    return ['kind' => 'str_set', 'name' => $n1, 'name2' => $n2];
                }
            }
        }
        if ($value->kind === 'ArrayLit') {
            $els = $this->arrayLitElements($value);
            if (\count($els) !== 2) { return null; }
            $recvE = $this->elemValue($els[0]);
            $methE = $this->elemValue($els[1]);
            if ($methE->kind !== 'StringLiteral') { return null; }
            $m = $this->strLitValue($methE);
            $rcls = $this->callableClassOf($recvE);
            if ($rcls !== null) {
                return ['kind' => 'arr_static', 'class' => $rcls, 'method' => $m];
            }
            if ($recvE->kind === 'Variable') {
                // `[$o, "m"]` — the receiver is read back from the array slot at
                // the call site (string-only info; storing the Expr here trips
                // the native object-in-cell-array path).
                return ['kind' => 'arr_obj', 'method' => $m];
            }
        }
        return null;
    }

    /**
     * Record body-stable `str_set` callables (a var assigned a ternary of two
     * function-name literals) from the top-level statements, so a `$fn(...)`
     * invoke resolves to a direct dispatch even across an intervening `if`/`try`
     * that clears the straight-line tracker. Only `str_set` is recorded — it
     * dispatches on `$fn`'s RUNTIME value, so a later reassignment stays correct
     * as long as `$fn` holds one of the two names (the symfony preg pattern);
     * plain-string callables stay straight-line-only, where reassignment matters.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     */
    /**
     * Record the DECLARED parameter names of the body being lowered, in order,
     * so `func_num_args()` / `func_get_arg($k)` resolve against them.
     *
     * @param \Parser\Ast\Param[] $params
     */
    private function setCurrentLowerParams(array $params, ?string $retHint = null, bool $returnsByRef = false): void
    {
        $this->currentRetToFloat = !$returnsByRef && TypeCheck::intToFloatHint($retHint);
        $this->currentLowerParams = [];
        $this->currentLowerParamHints = [];
        $this->currentLowerVariadic = '';
        $this->currentRefParamNames = [];
        foreach ($params as $p) {
            if ($p->variadic) { $this->currentLowerVariadic = $p->name; }
            $this->currentLowerParams[] = $p->name;
            if ($p->byRef) { $this->currentRefParamNames[$p->name] = true; }
            // The hint travels WITH the name: func_get_args() boxes each
            // parameter into a cell array, and a load typed `unknown` puts the
            // raw word in the slot — an int then renders as the float its bits
            // spell (`4.4465908125712E-323` for 9).
            $this->currentLowerParamHints[] = (string)($p->typeHint ?? '');
        }
    }

    private function scanStableCallables(array $stmts): void
    {
        $this->stableCallables = [];
        $this->stableCallablesAlt = [];
        foreach ($stmts as $s) {
            if ($s->kind !== 'Expression') { continue; }
            $e = $this->expressionStmtExpr($s);
            if ($e->kind !== 'Assign') { continue; }
            $t = $this->assignTarget($e);
            if ($t->kind !== 'Variable') { continue; }
            $info = $this->callableLiteralInfo($this->assignValue($e));
            if ($info !== null && $info['kind'] === 'str_set') {
                $vn = $this->varName($t);
                $this->stableCallables[$vn] = $info['name'];
                $this->stableCallablesAlt[$vn] = $info['name2'];
            }
        }
    }

    private function expressionStmtExpr(\Parser\Ast\ExpressionStmt $s): \Parser\Ast\Expr { return $s->expr; }
    private function assignTarget(\Parser\Ast\Assign $a): \Parser\Ast\Expr { return $a->target; }
    private function assignValue(\Parser\Ast\Assign $a): \Parser\Ast\Expr { return $a->value; }

    /**
     * Lower a tracked callable variable `$var` invoked as `$var(args)` to the
     * direct call.
     *
     * $info is the record {@see trackCallableAssign} built: a string-keyed map
     * of `kind` plus, per kind, `name` / `class` / `method`. Annotated rather
     * than left a bare `array` because a bare one is a CANDIDATE for the
     * body-usage element guess ({@see Passes\\InferScans::scanParamElements}),
     * which reads the `$info['kind'] === 'str'` test as proof of vec[string]
     * — a claim about a MAP, and wrong about its keys as well as its elements.
     *
     * @param array<string,string> $info
     * @param \\Parser\\Ast\\Expr[] $astArgs
     */
    private function lowerConstCallable(string $var, array $info, array $astArgs): Node
    {
        if ($info['kind'] === 'str') {
            return $this->lowerStringCallable($info['name'], $astArgs);
        }
        $args = [];
        foreach ($astArgs as $a) { $args[] = $this->lowerExpr($a); }
        if ($info['kind'] === 'arr_static') {
            $cls = $info['class'];
            return new StaticCall_($cls, $info['method'], $args, Type::unknown(), $cls);
        }
        // arr_obj: dispatch on the receiver SNAPSHOT held in the array's slot 0
        // (`$var[0]`) — `[$o,"m"]` binds `$o`'s value at array creation, so this
        // stays correct even if `$o` is later reassigned.
        $recv = new ArrayAccess_(new LoadLocal($var, Type::unknown()), new IntConst(0, Type::int_()), Type::cell());
        return $this->unboundCall($recv, $info["method"], $args);
    }

    /**
     * @return \Parser\Ast\ArrayElement[]
     */
    private function arrayLitElements(\Parser\Ast\ArrayLit $a): array { return $a->elements; }

    /**
     * Expand top-level compile-time `if` guards: an `if` whose condition (and any
     * preceding elseif) folds statically is replaced by its live branch's
     * statements (recursively), so a declaration it guards hoists to the top
     * level or is dropped. Any non-foldable `if` is left as-is.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     * @return \Parser\Ast\Stmt[]
     */
    private function flattenConstantIfs(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            if ($s->kind === 'If') {
                $branch = $this->constIfBranch($s);
                if ($branch !== null) {
                    foreach ($this->flattenConstantIfs($branch) as $b) {
                        $this->registerHoistedDecl($b);
                        $out[] = $b;
                    }
                    continue;
                }
            }
            $out[] = $s;
        }
        return $out;
    }

    /**
     * Hoist every function / class declaration that is not a top-level statement —
     * one under a runtime `if` (`if (!is_multisite()) { function f() {} }`), or one
     * inside a function body (WordPress `export_wp()` declares its `wxr_*` helpers)
     * — to the top level. php declares it when control reaches it; a compiled
     * program declares it up front, so `function_exists()` may answer true before
     * the branch runs. Only a name declared exactly once can be hoisted: two
     * declarations of one name behind a guard that does not fold have no single
     * answer at compile time.
     *
     * The statement stays where it was and lowers to nothing
     * ({@see isHoistedNestedDecl}).
     *
     * @param \Parser\Ast\Stmt[] $top
     * @return \Parser\Ast\Stmt[] the hoisted declarations, already registered
     */
    private function hoistNestedDecls(array $top): array
    {
        /** @var \Parser\Ast\Stmt[] $found */
        $found = [];
        foreach ($top as $s) {
            if ($s->kind === 'Function') {
                $this->collectNestedDecls($this->fnStmtBody($s), $found);
                continue;
            }
            if ($s->kind === 'Class') {
                foreach ($this->classStmtMethodBodies($s) as $mb) { $this->collectNestedDecls($mb, $found); }
                continue;
            }
            $this->collectNestedDecls([$s], $found);
        }
        if ($found === []) { return []; }
        /** @var array<string, \Parser\Ast\Stmt> $seen */
        $seen = [];
        foreach ($found as $d) {
            $key = $this->nestedDeclKey($d);
            if ($key === '') { continue; }
            $taken = isset($seen[$key]);
            if (!$taken && $d->kind === 'Function') {
                $taken = isset($this->fnCanon[\strtolower(\substr($key, 2))]);
            } elseif (!$taken) {
                $taken = isset($this->classDecls[\substr($key, 2)]) || isset($this->traitTable[\substr($key, 2)]);
            }
            if ($taken) {
                throw new \RuntimeException('Cannot compile the conditional declaration of '
                    . \substr($key, 2) . ' in ' . $d->span->file . ' on line ' . (string)$d->span->line
                    . ': it is declared more than once and the guard choosing between them is not known at compile time');
            }
            $seen[$key] = $d;
        }
        $out = [];
        foreach ($seen as $d) {
            $this->registerHoistedDecl($d);
            $this->hoistedNestedDecls[$this->nestedDeclKey($d)] = $d;
            $out[] = $d;
        }
        return $out;
    }

    /** @var array<string, \Parser\Ast\Stmt> */
    private array $hoistedNestedDecls = [];

    private function isHoistedNestedDecl(\Parser\Ast\Stmt $s): bool
    {
        $key = $this->nestedDeclKey($s);
        return $key !== '' && isset($this->hoistedNestedDecls[$key]) && $this->hoistedNestedDecls[$key] === $s;
    }

    private function nestedDeclKey(\Parser\Ast\Stmt $s): string
    {
        if ($s->kind === 'Function') { return 'f:' . \strtolower(\ltrim($this->fnStmtName($s), '\\')); }
        if ($s->kind !== 'Class') { return ''; }
        $cdecl = $this->classStmtDecl($s);
        $name = ($cdecl->kind ?? 'class') === 'trait' ? $this->declName($cdecl) : $this->classDeclName($cdecl);
        return $name === '' ? '' : 'c:' . $name;
    }

    /**
     * @param \Parser\Ast\Stmt[] $stmts
     * @param \Parser\Ast\Stmt[] $found
     */
    private function collectNestedDecls(array $stmts, array &$found): void
    {
        foreach ($stmts as $s) {
            $k = $s->kind;
            if ($k === 'Function') {
                $found[] = $s;
                $this->collectNestedDecls($this->fnStmtBody($s), $found);
            } elseif ($k === 'Class') {
                $found[] = $s;
                foreach ($this->classStmtMethodBodies($s) as $mb) { $this->collectNestedDecls($mb, $found); }
            } elseif ($k === 'If') {
                $live = $this->constIfBranch($this->asIfStmt($s));
                if ($live !== null) {
                    $this->collectNestedDecls($live, $found);
                } else {
                    foreach ($this->ifStmtBlocks($s) as $b) { $this->collectNestedDecls($b, $found); }
                }
            } else {
                foreach ($this->stmtChildBlocks($s) as $b) { $this->collectNestedDecls($b, $found); }
            }
        }
    }

    private function asIfStmt(\Parser\Ast\IfStmt $s): \Parser\Ast\IfStmt { return $s; }
    private function fnStmtName(\Parser\Ast\FunctionStmt $s): string { return $s->decl->name; }
    private function classStmtDecl(\Parser\Ast\ClassStmt $s): \Parser\Ast\ClassDecl { return $s->decl; }

    /** @return \Parser\Ast\Stmt[] */
    private function fnStmtBody(\Parser\Ast\FunctionStmt $s): array
    {
        $b = $s->decl->body;
        return $b === null ? [] : $b->statements;
    }

    /** @return array<int, \Parser\Ast\Stmt[]> */
    private function classStmtMethodBodies(\Parser\Ast\ClassStmt $s): array
    {
        $out = [];
        foreach ($s->decl->methods as $m) {
            $mb = $m->body;
            if ($mb !== null) { $out[] = $mb->statements; }
        }
        return $out;
    }

    /** @return array<int, \Parser\Ast\Stmt[]> */
    private function ifStmtBlocks(\Parser\Ast\IfStmt $s): array
    {
        $out = [$s->then->statements];
        foreach ($s->elseifs as $arm) { $out[] = $arm->body->statements; }
        if ($s->else !== null) { $out[] = $s->else->statements; }
        return $out;
    }

    /** @return array<int, \Parser\Ast\Stmt[]> */
    private function stmtChildBlocks(\Parser\Ast\Stmt $s): array
    {
        $k = $s->kind;
        if ($k === 'While')   { return [$this->whileBody($s)]; }
        if ($k === 'DoWhile') { return [$this->doWhileBody($s)]; }
        if ($k === 'For')     { return [$this->forBody($s)]; }
        if ($k === 'Foreach') { return [$this->foreachBody($s)]; }
        if ($k === 'Switch')  { return $this->switchBodies($s); }
        if ($k === 'TryCatch') { return $this->tryBodies($s); }
        if ($k === 'Namespace') { return [$this->namespaceBody($s)]; }
        return [];
    }

    /** @return \Parser\Ast\Stmt[] */
    private function whileBody(\Parser\Ast\WhileStmt $s): array { return $s->body->statements; }
    /** @return \Parser\Ast\Stmt[] */
    private function doWhileBody(\Parser\Ast\DoWhileStmt $s): array { return $s->body->statements; }
    /** @return \Parser\Ast\Stmt[] */
    private function forBody(\Parser\Ast\ForStmt $s): array { return $s->body->statements; }
    /** @return \Parser\Ast\Stmt[] */
    private function foreachBody(\Parser\Ast\ForeachStmt $s): array { return $s->body->statements; }
    /** @return \Parser\Ast\Stmt[] */
    private function namespaceBody(\Parser\Ast\NamespaceStmt $s): array { return $s->body === null ? [] : $s->body->statements; }

    /** @return array<int, \Parser\Ast\Stmt[]> */
    private function switchBodies(\Parser\Ast\SwitchStmt $s): array
    {
        $out = [];
        foreach ($s->cases as $arm) { $out[] = $arm->body; }
        return $out;
    }

    /** @return array<int, \Parser\Ast\Stmt[]> */
    private function tryBodies(\Parser\Ast\TryCatchStmt $s): array
    {
        $out = [$s->try->statements];
        foreach ($s->catches as $c) { $out[] = $c->body->statements; }
        if ($s->finally !== null) { $out[] = $s->finally->statements; }
        return $out;
    }

    /**
     * The live branch's statements of a compile-time `if`, or null when the guard
     * (or a preceding elseif guard) is not statically foldable.
     *
     * A type this `if` itself declares does not exist yet while its guard runs —
     * that is the whole polyfill idiom, `if (!class_exists('X')) { class X {} }`.
     * The early registration pass ({@see preregisterFoldableDecls}) has already
     * put X in the decl table by the time the real flatten folds the SAME guard,
     * which then answered TRUE and dropped the body: X known, its methods
     * lowered nowhere. So a name whose registered decl is one of this `if`'s own
     * is hidden from the fold. A prelude or top-level X is a different decl and
     * stays visible.
     *
     * @return \Parser\Ast\Stmt[]|null
     */
    private function constIfBranch(\Parser\Ast\IfStmt $s): ?array
    {
        $saved = $this->foldHiddenTypes;
        $this->hideOwnTypes($s->then->statements);
        foreach ($s->elseifs as $arm) { $this->hideOwnTypes($arm->body->statements); }
        if ($s->else !== null) { $this->hideOwnTypes($s->else->statements); }
        $live = $this->constIfBranchFolded($s);
        $this->foldHiddenTypes = $saved;
        return $live;
    }

    /** @param \Parser\Ast\Stmt[] $stmts */
    private function hideOwnTypes(array $stmts): void
    {
        foreach ($stmts as $b) {
            if ($b->kind !== 'Class') { continue; }
            $cdecl = $b->decl;
            $name = ($cdecl->kind ?? 'class') === 'trait' ? $this->declName($cdecl) : $this->classDeclName($cdecl);
            if ($name === '') { continue; }
            $reg = $this->classDecls[$name] ?? ($this->traitTable[$name] ?? null);
            if ($reg === null || $reg === $cdecl) { $this->foldHiddenTypes[$name] = true; }
        }
    }

    /** @return \Parser\Ast\Stmt[]|null */
    private function constIfBranchFolded(\Parser\Ast\IfStmt $s): ?array
    {
        $c = $this->foldGuard($s->condition);
        if ($c === self::GUARD_UNKNOWN) { return null; }
        if ($c === self::GUARD_TRUE) { return $s->then->statements; }
        foreach ($s->elseifs as $arm) {
            $ac = $this->foldGuard($arm->condition);
            if ($ac === self::GUARD_UNKNOWN) { return null; }
            if ($ac === self::GUARD_TRUE) { return $arm->body->statements; }
        }
        return $s->else !== null ? $s->else->statements : [];
    }

    /**
     * Walk foldable `if`s and register the declarations in their live branch,
     * ahead of the class-table pass. {@see registerHoistedDecl} does the
     * registering; this only finds the declarations early enough to matter.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     */
    private function preregisterFoldableDecls(array $stmts): void
    {
        foreach ($stmts as $s) {
            if ($s->kind !== 'If') { continue; }
            $branch = $this->constIfBranch($s);
            if ($branch === null) { continue; }
            foreach ($branch as $b) {
                // CLASSES and TRAITS only. Registering a hoisted FUNCTION here
                // would make the later, real flatten see it already declared
                // and fold `!function_exists('f')` the OTHER way — dropping the
                // very declaration it guards, leaving calls against a symbol
                // nothing defines. Functions have no reason to be early:
                // nothing between here and the real flatten builds against
                // them, while a class that `use`s a trait is built in between.
                if ($b->kind === 'Class') { $this->registerHoistedDecl($b); }
            }
            $this->preregisterFoldableDecls($branch);
        }
    }

    /**
     * Drop a DEMAND-LOADED file's top-level declaration of a type the runtime
     * already provides. Composer only reads such a file when a lookup MISSES,
     * and a built-in never misses — symfony/polyfill-php80 ships
     * `Resources/stubs/Attribute.php` on its classmap, which php 8 never loads.
     * Compiled anyway, it redefined the prelude's constructor and clang refused
     * the module.
     *
     * Any file does the same when it leaves before the declaration once the type
     * exists — sodium_compat's `if (class_exists('SplFixedArray')) { return; }`
     * ahead of its own SplFixedArray.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     * @return \Parser\Ast\Stmt[]
     */
    private function dropShadowedBuiltinTypes(array $stmts, int $preludeCount, int $userStart): array
    {
        /** @var array<string, bool> $guarded file . "\0" . lowercased type name */
        $guarded = [];
        $n0 = \count($stmts);
        for ($i = $userStart; $i < $n0; $i = $i + 1) {
            $gs = $stmts[$i];
            // A lazy include unit (Main.php `__mc_unit_N`) keeps the file's guard
            // in its body while the declaration it guards sits at the top level.
            $cands = ($gs->kind === 'Function' && \str_starts_with($this->fnStmtName($gs), '__mc_unit_'))
                ? $this->fnStmtBody($gs) : [$gs];
            foreach ($cands as $c) {
                $g = $this->existsGuardedReturn($c);
                if ($g !== '') { $guarded[$c->span->file . "\0" . $g] = true; }
            }
        }
        if ($this->demandLoadedFiles === [] && $guarded === []) { return $stmts; }
        /** @var array<string, bool> $builtin */
        $builtin = [];
        for ($i = 0; $i < $preludeCount; $i = $i + 1) {
            $ps = $stmts[$i];
            if ($ps->kind !== 'Class') { continue; }
            $pdecl = $ps->decl;
            $builtin[\strtolower(\ltrim($this->classDeclName($pdecl), '\\'))] = true;
        }
        $out = [];
        $n = \count($stmts);
        for ($i = 0; $i < $n; $i = $i + 1) {
            $s = $stmts[$i];
            if ($i >= $userStart && $s->kind === 'Class') {
                $udecl = $s->decl;
                $uname = \strtolower(\ltrim($this->classDeclName($udecl), '\\'));
                if (isset($builtin[$uname])
                    && (isset($this->demandLoadedFiles[$s->span->file]) || isset($guarded[$s->span->file . "\0" . $uname]))) {
                    continue;
                }
            }
            $out[] = $s;
        }
        return $out;
    }

    /**
     * The lowercased type name of a file-level `if (class_exists('X')) { return; }`
     * (or `interface_exists` / `trait_exists` / `enum_exists`), '' for any other
     * statement. The `return` may already be the jump past the file it is
     * rewritten to.
     */
    private function existsGuardedReturn(\Parser\Ast\Stmt $s): string
    {
        if ($s->kind !== 'If') { return ''; }
        $if = $this->asIfStmt($s);
        if ($if->elseifs !== [] || $if->else !== null) { return ''; }
        $body = $if->then->statements;
        $nb = \count($body);
        if ($nb === 0) { return ''; }
        $last = $body[$nb - 1]->kind;
        if ($last !== 'Return' && $last !== 'Goto') { return ''; }
        $c = $if->condition;
        if ($c->kind !== 'Call') { return ''; }
        $call = $this->asCallExpr($c);
        $fn = \strtolower($this->bareName(\ltrim($call->function, '\\')));
        if ($fn !== 'class_exists' && $fn !== 'interface_exists' && $fn !== 'trait_exists' && $fn !== 'enum_exists') { return ''; }
        if (\count($call->args) < 1 || $call->args[0]->kind !== 'StringLiteral') { return ''; }
        return \strtolower(\ltrim($this->stringLitValue($call->args[0]), '\\'));
    }

    private function asCallExpr(\Parser\Ast\CallExpr $e): \Parser\Ast\CallExpr { return $e; }

    /**
     * A native library publishes its declarations off its source ({@see \Compile\Native\LibSource}), which cannot tell a
     * live nested one from a dead one: name those this pass took from inside a block, and be run again if they are news.
     *
     * @param \Parser\Ast\Stmt[] $written the statements as the source has them
     * @param \Parser\Ast\Stmt[] $now
     */
    private function requireNested(array $written, array $now): void
    {
        /** @var array<string, bool> $top */
        $top = [];
        foreach ($written as $s) { $top[$s->span->file . ':' . (string)$s->span->line . ':' . $this->nestedDeclKey($s)] = true; }
        $news = false;
        foreach ($now as $s) {
            $key = $this->nestedDeclKey($s);
            if ($key === '' || isset($top[$s->span->file . ':' . (string)$s->span->line . ':' . $key])) { continue; }
            $at = $s->span->file . "\t" . \strtolower(\ltrim(\substr($key, 2), '\\'));
            $news = $news || !isset(\Compile\Native\NativeLib::$nested[$at][$s->span->line]);
            \Compile\Native\NativeLib::$nested[$at][$s->span->line] = true;
        }
        if ($news) {
            \Compile\Native\NativeLib::$again = true;
            throw new \RuntimeException('it declares something inside a function or a condition');
        }
    }

    private function noteTypeDecl(Module $module, \Parser\Ast\ClassDecl $cdecl): void
    {
        $name = $this->classDeclName($cdecl);
        if (($this->emitLibrary || ($this->exportRuntimeTypes && $this->isPublicRuntimeType($name)))
                && ($cdecl->kind ?? 'class') !== 'trait'
                && !isset($this->externClassNames[$name])) {
            $module->typeDecls[$name] = $cdecl;
        }
    }

    /**
     * Register a declaration hoisted out of a folded `if`, so later code
     * resolves it exactly as it would a top-level one.
     *
     * FUNCTIONS were the only kind handled, and a hoisted CLASS therefore
     * reached lowering having been registered NOWHERE — `lowerClassMethods`
     * then read `$this->classTable[$decl->name]` for a key that was never
     * added and handed the null to a ClassDef-typed parameter: a warning plus
     * a TypeError under Zend, a SIGSEGV once self-built. The shape is
     * symfony/cache's, and it is the ordinary way a package ships one class
     * two ways:
     *
     *     if (interface_exists(SimpleCacheInterface::class)) {
     *         class BadMethodCallException extends … implements A, B {}
     *     } else {
     *         class BadMethodCallException extends … implements A {}
     *     }
     *
     * The ClassDef itself is NOT built here — the whole class-table pass has
     * already run by the time flattening happens, and a hoisted class may
     * extend or reference another hoisted one. Only the DECL is registered
     * now; {@see buildHoistedClassDefs} builds the defs once flattening is
     * complete, which keeps "every decl known before any def is built" true
     * for the hoisted set exactly as it is for the top-level one.
     */
    private function registerHoistedDecl(\Parser\Ast\Stmt $s): void
    {
        if ($s->kind === 'Function') {
            $fqn = $s->decl->name;
            $this->declareFn($fqn, $s->decl);
            $this->noteSourceFnAlias($fqn);
            return;
        }
        if ($s->kind !== 'Class') { return; }
        $cdecl = $s->decl;
        $dkind = $cdecl->kind ?? 'class';
        if ($dkind === 'trait') {
            $this->traitTable[$this->declName($cdecl)] = $cdecl;
            // Reflection and trait_exists() know a trait by this table; a hoisted one was missing from it.
            $this->module->traitNames[\ltrim($this->declName($cdecl), '\\')] = true;
            return;
        }
        $cname = $this->classDeclName($cdecl);
        if ($cname === '') { return; }
        $this->classDecls[$cname] = $cdecl;
        $this->methodReturnClassCache = [];
        $this->methodParamsCache = [];
        $this->methodDeclClassCache = [];
        $this->variadicIdxBuilt = false;
        $this->knownClassNames[$cname] = true;
        $bs = \strrpos($cname, '\\');
        if ($bs !== false && $bs >= 0) {
            $short = \substr($cname, $bs + 1, \strlen($cname) - $bs - 1);
            if (isset($this->shortClassFqn[$short])) {
                $this->shortClassAmbiguous[$short] = true;
            } else {
                $this->shortClassFqn[$short] = $cname;
            }
        }
        // Only a plain class gets a ClassDef; an interface has none by design
        // and an enum builds its own table entry from its cases.
        if ($dkind === 'enum') { $this->enumNames[\ltrim($cname, '\\')] = true; }
        if ($dkind === 'class' || $dkind === 'enum') { $this->hoistedClassDecls[] = $cdecl; }
    }

    /**
     * Build a ClassDef for every class hoisted out of a folded `if`, after
     * flattening has registered all of their decls. Registered late but
     * identically to the top-level pass, so a hoisted class is a first-class
     * one from here on.
     */
    /** Build an enum's table entry (and the minimal ClassDef its methods lower against) into `$module`. */
    private function buildEnumInto(\Parser\Ast\ClassDecl $decl, Module $module): void
    {
        $ed = $this->buildEnumDef($decl);
        $this->enumTable[$ed->name] = $ed;
        $module->addEnum($ed);
        // Register a minimal ClassDef so enum instance methods lower
        // and emit (a case is an ordinal; the method takes $this =
        // ordinal, and `->name`/`->value` resolve via the enum
        // globals). NOT added to module->classes: enum cases are
        // value ordinals, not heap objects — the call site dispatches
        // directly to `Enum__method`.
        $mnames = [];
        foreach ($decl->methods as $m) { $mnames[$m->name] = true; }
        if ($mnames !== []) {
            $ecd = new ClassDef(
                name: $ed->name,
                classId: $this->stableClassId(\ltrim($ed->name, '\\')),
                propertyNames: [],
                propertyTypes: [],
                methodNames: $mnames,
                interfaces: $decl->implements,
            );
            if (\Manticore\CompileArgs::$backend === 'native' && !$this->inPreludeClass) {
                // natively the registry rows of a user enum (get_class_methods, ReflectionEnum) come from methodMeta (a
                // prelude enum's would root its methods' trampolines in every reflect-all program)
                foreach ($decl->methods as $m) { $ecd->methodMeta[$m->name] = $this->buildMethodMeta($ed->name, $m); }
            }
            $this->classTable[$ed->name] = $ecd;
            // Registered so InferTypes resolves `$case->method()`
            // return types + dispatch. Enum cases stay ordinals — the
            // isEnumClass() guards keep rc/new/property on the enum
            // path; only method signatures are consulted here.
            $module->addClass($ecd);
        }
    }

    private function buildHoistedClassDefs(Module $module): void
    {
        foreach ($this->hoistedClassDecls as $cdecl) {
            $name = $this->declName($cdecl);
            if (($cdecl->kind ?? 'class') === 'enum') {
                if (!isset($this->enumTable[$name])) { $this->buildEnumInto($cdecl, $module); }
                continue;
            }
            if ($name === '' || isset($this->classTable[$name])) { continue; }
            $this->buildHoistedAncestors($cdecl, $module);
            $this->buildHoistedClassDef($cdecl, $module);
        }
        $this->hoistedClassDecls = [];
    }

    private function buildHoistedClassDef(\Parser\Ast\ClassDecl $cdecl, Module $module): void
    {
        $name = $this->declName($cdecl);
        if ($name === '' || isset($this->classTable[$name])) { return; }
        $wasPrelude = $this->inPreludeClass;
        $this->inPreludeClass = false;
        $cd = $this->buildClassDef($cdecl, $this->stableClassId(\ltrim($name, '\\')));
        $this->inPreludeClass = $wasPrelude;
        $cd->isPreludeClass = false;
        $this->classTable[$cd->name] = $cd;
        $module->addClass($cd);
    }

    /**
     * A class hoisted out of a folded `if` is built after the main class-table pass, but a
     * top-level class may extend it: built first, the child would copy NO inherited slots and
     * allocate fewer bytes than its inherited methods write. Build the hoisted ancestors of
     * `$decl` first.
     */
    private function buildHoistedAncestors(\Parser\Ast\ClassDecl $decl, Module $module): void
    {
        foreach ($this->classDeclExtends($decl) as $parentName) {
            $pn = \ltrim($parentName, '\\');
            if (isset($this->classTable[$pn])) { continue; }
            foreach ($this->hoistedClassDecls as $h) {
                if (($h->kind ?? 'class') !== 'class' || \ltrim($this->declName($h), '\\') !== $pn) { continue; }
                $this->buildHoistedAncestors($h, $module);
                $this->buildHoistedClassDef($h, $module);
                break;
            }
        }
    }

    /** foldGuard: not statically foldable — the guard stays for runtime. */
    private const GUARD_UNKNOWN = -1;
    private const GUARD_FALSE = 0;
    private const GUARD_TRUE = 1;

    /** @var array<string, bool> types the `if` being folded declares itself ({@see constIfBranch}) */
    private array $foldHiddenTypes = [];

    /**
     * Compile-time truth of a declaration guard as a TRI-STATE:
     * GUARD_TRUE / GUARD_FALSE / GUARD_UNKNOWN. Folds `function_exists('X')`
     * (the same test the expression fold uses), `defined`, the `class_exists`
     * family, `extension_loaded`, a constant `===`/`!==`, bool literals, and
     * `!` / `&&` / `||` over any of those.
     *
     * The tri-state is an int ON PURPOSE. This used to return `?bool`, and a
     * nullable scalar's null does NOT read back as null under the self-host
     * (invisible under Zend, where the same code is correct) — so UNKNOWN
     * arrived at the call sites as FALSE and folded away live branches: the
     * compiler built by the compiler dropped `$n > 1` from
     * `function_exists('have') && $n > 1`. Never widen this back to `?bool`.
     */
    private function foldGuard(\Parser\Ast\Expr $e): int
    {
        // Dispatch by kind into TYPED helpers. A subclass field read off a
        // base-`Expr` receiver resolves by the wrong offset under the self-host
        // (Expr declares only kind/span), so every access below happens behind a
        // concrete parameter type.
        $k = $e->kind;
        if ($k === 'BoolLiteral') { return $this->boolLitValue($e) ? self::GUARD_TRUE : self::GUARD_FALSE; }
        // `\false` / `\TRUE` parse as a name, not a literal; they are the same constants.
        if ($k === 'Identifier') {
            $lit = \strtolower(\ltrim($this->identifierName($e), '\\'));
            if ($lit === 'true') { return self::GUARD_TRUE; }
            if ($lit === 'false' || $lit === 'null') { return self::GUARD_FALSE; }
            return self::GUARD_UNKNOWN;
        }
        if ($k === 'UnaryOp')     { return $this->foldGuardUnary($e); }
        if ($k === 'BinaryOp')    { return $this->foldGuardBinary($e); }
        if ($k === 'Call')        { return $this->foldGuardCall($e); }
        return self::GUARD_UNKNOWN;
    }

    private function boolLitValue(\Parser\Ast\BoolLiteral $b): bool { return $b->value; }

    private function intLitValue(\Parser\Ast\IntLiteral $i): int { return $i->value; }

    private function identifierName(\Parser\Ast\Identifier $i): string { return $i->name; }

    private function guardOf(bool $v): int { return $v ? self::GUARD_TRUE : self::GUARD_FALSE; }

    private function foldGuardUnary(\Parser\Ast\UnaryOp $e): int
    {
        if ($e->op !== '!') { return self::GUARD_UNKNOWN; }
        $v = $this->foldGuard($e->operand);
        if ($v === self::GUARD_UNKNOWN) { return self::GUARD_UNKNOWN; }
        return $v === self::GUARD_TRUE ? self::GUARD_FALSE : self::GUARD_TRUE;
    }

    private function foldGuardBinary(\Parser\Ast\BinaryOp $e): int
    {
        $op = $e->op;
        // An unknown left operand still runs even when the right fixes the result.
        if ($op === '&&' || $op === 'and') {
            $l = $this->foldGuard($e->left);
            return $l === self::GUARD_TRUE ? $this->foldGuard($e->right) : $l;
        }
        if ($op === '||' || $op === 'or') {
            $l = $this->foldGuard($e->left);
            return $l === self::GUARD_FALSE ? $this->foldGuard($e->right) : $l;
        }
        // Constant strict comparison — `'\\' === DIRECTORY_SEPARATOR`,
        // `PHP_OS_FAMILY === 'Windows'`. Both sides compile-time scalars ⇒ a
        // definite bool, so the Windows / platform-specific dead branch (which
        // often calls functions this target lacks) drops before lowering.
        if ($op === '===' || $op === '!==') {
            $lk = $this->constScalarKey($e->left);
            $rk = $this->constScalarKey($e->right);
            if ($lk === null || $rk === null) { return self::GUARD_UNKNOWN; }
            $eq = $lk === $rk;
            return $this->guardOf($op === '===' ? $eq : !$eq);
        }
        // ORDERED comparison of two compile-time INTEGERS — `PHP_VERSION_ID <
        // 80500`, the guard every version-shim stub is wrapped in. Without it a
        // shim body is lowered on a branch that can never run, and those bodies
        // DECLARE CLASSES, which is not a statement lowering supports: the tier-1
        // build died on `unsupported statement kind Class` inside
        // polyfill-php85's `NoDiscard` stub. Folding is also the only correct
        // answer — this compiler targets 8.5, so the shim must NOT exist, and
        // declaring it anyway would shadow the real thing.
        //
        // Deliberately NOT routed through a `?int` helper: a nullable scalar's
        // null does not read back as null under the self-host (the same trap the
        // tri-state above exists for), so the operands stay as the `i:`-tagged
        // string keys `constScalarKey` already produces and the null test happens
        // on a string.
        if ($op === '<' || $op === '<=' || $op === '>' || $op === '>=') {
            $lk = $this->constScalarKey($e->left);
            $rk = $this->constScalarKey($e->right);
            if ($lk === null || $rk === null) { return self::GUARD_UNKNOWN; }
            if (\strncmp($lk, 'i:', 2) !== 0) { return self::GUARD_UNKNOWN; }
            if (\strncmp($rk, 'i:', 2) !== 0) { return self::GUARD_UNKNOWN; }
            $lv = (int)\substr($lk, 2);
            $rv = (int)\substr($rk, 2);
            if ($op === '<')  { return $this->guardOf($lv < $rv); }
            if ($op === '<=') { return $this->guardOf($lv <= $rv); }
            if ($op === '>')  { return $this->guardOf($lv > $rv); }
            return $this->guardOf($lv >= $rv);
        }
        return self::GUARD_UNKNOWN;
    }

    private function foldGuardCall(\Parser\Ast\CallExpr $e): int
    {
        // `version_compare(phpversion('<ext>'), '<v>', '<op>')` — the shape every
        // optional-extension shim is guarded by, and the last thing standing
        // between a build and a package that ships one trait two ways
        // (symfony/cache's Redis62ProxyTrait declares the SAME trait in both
        // arms). It folds for the same reason `extension_loaded` does: a
        // compiled binary carries a FIXED set of extensions, so an absent one's
        // `phpversion()` is definitively `false`, and php compares that as the
        // empty string — which is strictly LOWER than any real version.
        // Measured against the interpreter rather than reasoned about.
        //
        // Only the ABSENT side folds. A built-in extension has a version this
        // compiler does not model, so that stays UNKNOWN rather than inventing
        // a number and deciding a branch on it.
        if (\count($e->args) === 3) {
            $vqual = \ltrim($e->function, '\\');
            $vfn = $this->bareName($vqual);
            if (\strtolower($vfn) === 'version_compare'
                && $this->isAbsentExtVersion($e->args[0])
                && $e->args[1]->kind === 'StringLiteral'
                && $e->args[2]->kind === 'StringLiteral'
                && $this->stringLitValue($e->args[1]) !== '') {
                $op = \strtolower($this->stringLitValue($e->args[2]));
                $lower = $op === '<' || $op === 'lt' || $op === '<=' || $op === 'le'
                    || $op === '!=' || $op === 'ne' || $op === '<>';
                return $this->guardOf($lower);
            }
            // `version_compare(PHP_VERSION, '8.1.6', '>=')` — both versions are
            // compile-time strings (the target's PHP_VERSION is fixed), so the
            // answer is too. WordPress picks its UTF-8 functions by it.
            $va = $this->constScalarKey($e->args[0]);
            $vb = $this->constScalarKey($e->args[1]);
            if (\strtolower($vfn) === 'version_compare'
                && $va !== null && $vb !== null
                && \strncmp($va, 's:', 2) === 0 && \strncmp($vb, 's:', 2) === 0
                && $e->args[2]->kind === 'StringLiteral') {
                $vop = \strtolower($this->stringLitValue($e->args[2]));
                $known = ['<', 'lt', '<=', 'le', '>', 'gt', '>=', 'ge', '==', 'eq', '!=', '<>', 'ne'];
                if (\in_array($vop, $known, true)) {
                    return $this->guardOf(\version_compare(\substr($va, 2), \substr($vb, 2), $vop) === true);
                }
            }
        }
        $guardQual = \ltrim($e->function, '\\');
        $guardFn = $this->bareName($guardQual);
        if (\count($e->args) === 2 && \strtolower($guardFn) === 'method_exists') {
            $cn = $this->guardClassArgName($e->args[0]);
            if ($cn === null || $e->args[1]->kind !== 'StringLiteral') {
                return self::GUARD_UNKNOWN;
            }
            $method = $this->stringLitValue($e->args[1]);
            if (\strcasecmp($cn, 'Closure') === 0 && \strcasecmp($method, '__construct') === 0) {
                return self::GUARD_TRUE;
            }
            $state = $this->classDeclMethodState($cn, $method);
            if ($state !== null) { return $this->guardOf($state); }
            if (isset($this->classTable[$cn])) {
                return $this->guardOf($this->declaresMethod($cn, $method));
            }
            $known = isset($this->knownClassNames[$cn]) || isset($this->traitTable[$cn]);
            return $known ? self::GUARD_UNKNOWN : $this->absentGuard();
        }
        // An unqualified builtin call inside a namespace resolves to
        // `Ns\class_exists` in the AST (PHP falls back to the global at
        // runtime); match on the trailing segment so the guard folds
        // regardless of the enclosing namespace.
        $qual = \ltrim($e->function, '\\');
        $fn = $this->bareName($qual);
        // `class_exists('X', false)` — the polyfill spelling. `$autoload` cannot
        // change the answer in a whole-program build: every class is declared
        // up front, none arrives later through an autoloader.
        $existsFamily = $fn === 'class_exists' || $fn === 'interface_exists'
            || $fn === 'trait_exists' || $fn === 'enum_exists';
        if (count($e->args) !== 1 && !($existsFamily && count($e->args) === 2)) { return self::GUARD_UNKNOWN; }
        if (true) {
            $a0 = $e->args[0];
            if ($fn === 'function_exists') {
                // The name is usually a string literal, but symfony writes
                // `function_exists(u::class)` — a `::class` constant resolving to
                // the fully-qualified function name. guardClassArgName handles both.
                $cn = $this->guardClassArgName($a0);
                if ($cn === null) { return self::GUARD_UNKNOWN; }
                if (!$this->foldingTopDecls && $this->lazyFnDoneKey($cn) !== '') { return self::GUARD_UNKNOWN; }
                return $this->functionIsKnown($cn) ? self::GUARD_TRUE : $this->absentGuard();
            }
            // `defined('NAME')` — whole-program AOT knows every constant, so an
            // unknown name is definitively false (mirrors the expression fold in
            // LowerExprs). Lets a `defined('SIGINT')`-guarded branch that names an
            // undefined constant drop before that name reaches lowering.
            if ($fn === 'defined' && $a0->kind === 'StringLiteral') {
                $nm = $this->constBareName($this->stringLitValue($a0));
                if (isset($this->runtimeConstants[$nm])) { return self::GUARD_UNKNOWN; }
                return $this->predefinedConstant($nm) !== null || isset($this->userConstants[$nm]) ? self::GUARD_TRUE : $this->absentGuard();
            }
            // `class_exists(X)` / interface_ / trait_ / enum_exists guarding an
            // optional-dependency branch. An absent name is definitively false.
            // When the declaration is known, use its actual kind: this is both
            // more precise and required for packages that conditionally declare
            // the same class in the true/false arms (Twig Extra Bundle).
            // If a name is known only through opaque extern metadata, preserve
            // the conservative unknown result rather than guessing its kind.
            if ($fn === 'class_exists' || $fn === 'interface_exists'
                || $fn === 'trait_exists' || $fn === 'enum_exists') {
                $cn = $this->guardClassArgName($a0);
                if ($cn === null) { return self::GUARD_UNKNOWN; }
                $cn = $this->declaredClassCase($cn);
                if (isset($this->foldHiddenTypes[$cn])) { return self::GUARD_FALSE; }
                $decl = $this->classDecls[$cn] ?? ($this->traitTable[$cn] ?? null);
                if ($decl !== null) {
                    $kind = $decl->kind ?? 'class';
                    $matches = ($fn === 'class_exists' && $kind === 'class')
                        || ($fn === 'interface_exists' && $kind === 'interface')
                        || ($fn === 'trait_exists' && $kind === 'trait')
                        || ($fn === 'enum_exists' && $kind === 'enum');
                    return $this->guardOf($matches);
                }
                $known = isset($this->knownClassNames[$cn]);
                return $known ? self::GUARD_UNKNOWN : $this->absentGuard();
            }
            // `extension_loaded('X')`. A whole-program build has a FIXED set of
            // built-in extensions — nothing can be dlopen'd later — so the answer
            // is a compile-time constant. It matters because the polyfills gate
            // on it: `if (extension_loaded('mbstring')) { … }` in
            // symfony/polyfill-mbstring must fold FALSE so the polyfill's own
            // implementation is the one that compiles, and pcntl's absence must
            // drop a branch that names functions this build has no definition for.
            if ($fn === 'extension_loaded' && $a0->kind === 'StringLiteral') {
                return $this->guardOf($this->extensionIsBuiltIn(\strtolower($this->stringLitValue($a0))));
            }
        }
        return self::GUARD_UNKNOWN;
    }

    /** What an `…_exists('X')` guard says of a name nothing declares: no — but in a native library's body, where the program linking it may have it. */
    private function absentGuard(): int
    {
        return \Compile\Native\NativeLib::$building && !$this->foldingTopDecls ? self::GUARD_UNKNOWN : self::GUARD_FALSE;
    }

    /**
     * Whether `$e` is `phpversion('<ext>')` for an extension this build does
     * NOT carry — i.e. an expression php evaluates to `false`, which
     * version_compare then reads as the empty version.
     *
     * Deliberately narrow: a bare `phpversion()` (the php version itself) and a
     * BUILT-IN extension both answer a real version string this compiler does
     * not model, so neither is claimed here.
     */
    private function isAbsentExtVersion(\Parser\Ast\Expr $e): bool
    {
        // Dispatched into a CallExpr-TYPED helper: a subclass field read off a
        // base `Expr` (which declares only kind/span) resolves by the wrong
        // offset under the self-host, exactly as foldGuard's own note says.
        if ($e->kind !== 'Call') { return false; }
        return $this->isAbsentExtVersionCall($e);
    }

    private function isAbsentExtVersionCall(\Parser\Ast\CallExpr $call): bool
    {
        $qual = \ltrim($call->function, '\\');
        $fn = $this->bareName($qual);
        if (\strtolower($fn) !== 'phpversion') { return false; }
        if (\count($call->args) !== 1) { return false; }
        if ($call->args[0]->kind !== 'StringLiteral') { return false; }
        return !$this->extensionIsBuiltIn(
            \strtolower($this->stringLitValue($call->args[0])));
    }

    /**
     * The extensions a compiled binary genuinely carries. `pcre` is linked
     * (pcre2), `json` / `ctype` / `mbstring` are built in, `openssl` rides the TLS
     * stack, `intl` links ICU on use, `session` is the prelude's session_* family. Everything else — pcntl, dom — is absent,
     * and a program that asks gets the honest answer rather than a link-time
     * surprise.
     */
    private function extensionIsBuiltIn(string $ext): bool
    {
        return $ext === 'pcre' || $ext === 'json' || $ext === 'ctype'
            || $ext === 'openssl' || $ext === 'core' || $ext === 'standard'
            || $ext === 'tokenizer' || $ext === 'mbstring' || $ext === 'intl'
            || $ext === 'session' || $ext === 'mysqli'
            || $ext === 'hash' || $ext === 'date' || $ext === 'spl' || $ext === 'filter' || $ext === 'iconv' || $ext === 'random' || $ext === 'reflection'
            || $ext === 'sockets' || $ext === 'curl' || $ext === 'simplexml' || $ext === 'libxml' || $ext === 'zlib' || $ext === 'pdo'
            || $ext === 'bcmath';
    }

    /** A type-tagged key for a compile-time scalar expression (`s:`/`i:`/`b:`/`n:`),
     *  or null when not a foldable constant. Used to strictly compare two
     *  constants in a guard — same key ⇔ `===` true. */
    private function constScalarKey(\Parser\Ast\Expr $e, int $depth = 0): ?string
    {
        if ($depth > 8) { return null; }   // guard mutually-recursive `define`s
        $k = $e->kind;
        if ($k === 'StringLiteral') { return 's:' . $this->stringLitValue($e); }
        if ($k === 'IntLiteral')    { return 'i:' . (string)$this->intLitValue($e); }
        if ($k === 'BoolLiteral')   { return 'b:' . ($this->boolLitValue($e) ? '1' : '0'); }
        if ($k === 'NullLiteral')   { return 'n:'; }
        if ($k === 'Identifier') {
            $lit = \strtolower(\ltrim($this->identifierName($e), '\\'));
            if ($lit === 'true' || $lit === 'false') { return 'b:' . ($lit === 'true' ? '1' : '0'); }
            if ($lit === 'null') { return 'n:'; }
            $nm = $this->constBareName($this->identifierName($e));
            if (isset($this->userConstants[$nm])) {
                return $this->constScalarKey($this->userConstants[$nm], $depth + 1);
            }
            $pre = $this->predefinedConstant($nm);
            if ($pre !== null) { return $this->nodeScalarKey($pre); }
        }
        // `X::class` folds to its resolved FQN string.
        if ($k === 'StaticAccess' && \strtolower($this->staticAccessName($e)) === 'class') {
            return 's:' . \ltrim($this->staticAccessClass($e), '\\');
        }
        // `Logger::API` of a declared class — the Monolog-version guard of compat traits.
        // `self`/`static`/`parent` have no fixed class outside a method body.
        if ($k === 'StaticAccess') {
            $cls = \ltrim($this->staticAccessClass($e), '\\');
            $name = $this->staticAccessName($e);
            $lc = \strtolower($cls);
            if ($name === '' || $name[0] === '$' || $lc === 'self' || $lc === 'static' || $lc === 'parent') { return null; }
            $cv = $this->findClassConst($this->declaredClassCase($cls), $name);
            if ($cv !== null) { return $this->constScalarKey($cv, $depth + 1); }
        }
        return null;
    }

    /** constScalarKey for an already-lowered constant Node (from predefinedConstant). */
    private function nodeScalarKey(Node $n): ?string
    {
        $k = $n->kind;
        if ($k === Node::KIND_STRING_CONST) { return 's:' . $n->value; }
        if ($k === Node::KIND_INT_CONST)    { return 'i:' . (string)$n->value; }
        if ($k === Node::KIND_BOOL_CONST)   { return 'b:' . ($n->value ? '1' : '0'); }
        if ($k === Node::KIND_NULL_CONST)   { return 'n:'; }
        return null;
    }

    /** The class name a `class_exists(...)`-style guard tests: a string literal
     *  or a `X::class` constant (already namespace-resolved), else null for a
     *  runtime-only name. */
    /** php resolves class names case-insensitively: the declared spelling of `$cn`, else `$cn`. */
    private function declaredClassCase(string $cn): string
    {
        if (isset($this->knownClassNames[$cn]) || isset($this->classDecls[$cn]) || isset($this->traitTable[$cn])) { return $cn; }
        foreach ([$this->knownClassNames, $this->classDecls, $this->traitTable] as $tbl) {
            foreach ($tbl as $k => $unused) {
                if (\strcasecmp((string)$k, $cn) === 0) { return (string)$k; }
            }
        }
        return $cn;
    }

    private function guardClassArgName(\Parser\Ast\Expr $a): ?string
    {
        if ($a->kind === 'StringLiteral') { return \ltrim($this->stringLitValue($a), '\\'); }
        if ($a->kind === 'StaticAccess'
            && \strtolower($this->staticAccessName($a)) === 'class') {
            return \ltrim($this->staticAccessClass($a), '\\');
        }
        return null;
    }

    /**
     * Functions the stdlib DEFINES but that must read as ABSENT.
     *
     * A guard the folder cannot reach still emits its call — `if ($cp) {
     * sapi_windows_cp_set($cp); }` is guarded by a VALUE, not a predicate, so
     * the symbol has to exist or the link fails. But letting `function_exists`
     * see it would send the program down the Windows path it was trying to
     * avoid. So: the body links, and every observer says it is not there — which
     * is exactly true of this target.
     *
     * These four belong to the per-OS symbol table the target-abi work will own;
     * until then the set is small enough to name.
     */
    private const HIDDEN_FNS = [
        'sapi_windows_cp_conv' => true,
        'sapi_windows_cp_get' => true,
        'sapi_windows_cp_set' => true,
        'sapi_windows_vt100_support' => true,
    ];

    /**
     * Names the compiler always resolves even though nothing DECLARES them:
     * a construct the parser turns into a Call, or a call it rewrites to an
     * internal helper (`trigger_error` → `__mc_trigger_error`).
     *
     * Without these `function_exists` answered false for functions that plainly
     * work — `trigger_error` routes through set_error_handler correctly, yet
     * every guard around it took the "not available" branch.
     */
    private const RESOLVED_FNS = [
        'function_exists' => true, 'defined' => true, 'constant' => true,
        'compact' => true, 'call_user_func' => true, 'call_user_func_array' => true,
        'forward_static_call' => true, 'forward_static_call_array' => true,
        'trigger_error' => true, 'user_error' => true, 'get_called_class' => true,
        'get_included_files' => true, 'get_required_files' => true,
    ];

    /** Whether a function name is already declared (user or stdlib extern / alias)
     *  — the same predicate the `function_exists` expression fold uses. */
    private function functionIsKnown(string $name): bool
    {
        $nm = \ltrim($name, '\\');
        $bare = $this->bareName($name);
        // A QUALIFIED literal is an FQN check, never a bare-name one: php's
        // `function_exists('A\b')` does not fall back to a global `b`, so a
        // user's own bare `contextSwitch` must not fold a guard written against
        // `Manticore\Sapi\contextSwitch` — no builtin / prelude / alias fallback.
        if ($nm !== $bare) { return isset($this->fnDecls[$nm]); }
        if (isset(self::HIDDEN_FNS[$bare])) { return false; }
        if (isset(self::RESOLVED_FNS[\strtolower($bare)])) { return true; }
        // A CODEGEN BUILTIN is emitted inline, so it is declared nowhere and
        // used to read as absent: `function_exists('strlen')` was false, and so
        // was count/substr/implode/min/max/ord/chr/get_class/… — 28 of the 44
        // names measured against the interpreter. That is the exact shape the
        // polyfill idiom tests (`if (!function_exists('X')) { function X(){} }`),
        // and any `function_exists('X') ? fast : slow` picked the slow arm.
        if ($this->isCodegenBuiltin($bare)) { return true; }
        // …and the rest of the emitBuiltin dispatch, which isCodegenBuiltin does
        // not list because it answers a different question ({@see LowerFns}).
        if ($this->isEmitterInlineName(\strtolower($bare))) { return true; }
        // …and what the PRELUDE would declare. Not what it HAS declared: the
        // prelude is injected on demand, and a name mentioned only here does
        // not create demand, so deriving the answer from injection makes this
        // measure its own gate rather than the language.
        if ($this->isPreludeProvidedName($bare)) { return true; }
        return isset($this->fnDecls[$nm]) || isset($this->fnDecls[$bare])
            || (($this->fnAliasByBare[$bare] ?? '') !== '');
    }

    /**
     * Lower a call's arguments into positional MIR order for `$fnName`,
     * reordering named args and filling omitted trailing params from
     * their defaults. Unknown callees (builtins) fall back to plain
     * positional lowering.
     * @param \Parser\Ast\Expr[] $astArgs
     * @return Node[]
     */
    /**
     * Queue an auto-viv init for every `#[RefOut]` arg that is a bare variable:
     * an empty array typed as the (out) parameter's element type, stored into
     * the variable before the call. That defines an otherwise-undefined out-var
     * (`preg_match($p, $s, $m)` with no prior `$m`) AND types it so the read-back
     * carries the parameter's element type instead of erasing to `unknown`.
     * Positional-only — a named-arg call skips this (rare for out-params).
     * An out-param is known from the callee's `#[RefOut(...)]` attribute
     * (same-unit decl) OR the param's `refOut` flag (carried across the .sig).
     *
     * @param \Parser\Ast\Expr[] $astArgs
     */
    /**
     * Whether `$name` is read by any argument other than the one at `$skip`.
     *
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function varReadByOtherArg(string $name, array $astArgs, int $skip): bool
    {
        $j = 0;
        foreach ($astArgs as $other) {
            if ($j !== $skip && \in_array($name, $this->collectVars($other), true)) { return true; }
            $j = $j + 1;
        }
        return false;
    }

    private function collectRefOutInits(\Parser\Ast\FunctionDecl $decl, array $astArgs): void
    {
        $names = $this->refOutParamNames($decl->attributes);
        $params = $decl->params;
        $i = 0;
        foreach ($astArgs as $a) {
            $p = $params[$i] ?? null;
            $i = $i + 1;
            if ($a->kind === 'NamedArg') { return; }
            if ($p === null) { continue; }
            // Typed reads — a base-typed `$p`/`$a` resolves fields by OFFSET
            // under self-host and picks the wrong slot.
            if (!isset($names[$this->paramName($p)]) && !$this->paramRefOut($p)
                && !$this->paramHasRefOutAttr($p)) { continue; }
            if ($a->kind !== 'Variable') { continue; }
            // A BY-REF parameter of this body is the caller's variable, already
            // defined: the init would store `[]` THROUGH the reference, over a
            // value the caller owns, with nothing to give it back — php-cs-fixer's
            // Preg::match($re, $s, $matches) leaked the previous matches array
            // on every call that reused the variable.
            if (isset($this->currentRefParamNames[$this->variableName($a)])) { continue; }
            // The same variable READ by another argument is live at the call:
            // `preg_match_all($re, $s, $s)` passes `$s` as the subject first, and
            // an init stored ahead of the call replaced that subject with `[]`.
            if ($this->varReadByOtherArg($this->variableName($a), $astArgs, $i - 1)) { continue; }
            // Only ARRAY out-params get auto-vivified: the empty-array init both
            // defines the var and types it `vec[cell]` (so captures read back as
            // tagged cells). A SCALAR out-param (`int &$count`) must NOT get an
            // array init — that would clobber a pre-set `$c = 0` with an array and
            // corrupt the heap when the callee writes an int through the ref.
            $hint = $this->paramTypeHint($p);
            if ($hint === null) {
                $pt = Type::vec(Type::cell());          // erased out-array → cell array
            } elseif ($this->isBareArrayHint($hint)) {
                // A bare `array` lowers to `unknown`, which is no array: the init was the scalar arm's untyped null, and
                // the slot it seeded erased every later read of the variable (native refused an `unknown` load). A CELL
                // slot holding null: the callee may leave it alone (`openssl_cms_read` on a bad input: `isset($certs)`
                // stays false), and whatever array it writes rides the cell.
                $sinit = new StoreLocal($this->variableName($a), new NullConst(Type::null_()), Type::cell());
                $sinit->declaredType = Type::cell();
                $this->pendingCallInits[] = $sinit;
                continue;
            } else {
                $pt = $this->lowerTypeHint($hint);
                if (!$pt->isArray()) {
                    // A SCALAR #[RefOut] (`preg_replace(…, int &$count)`) is fresh-out
                    // by the RefOut rule, so it may not exist at the call site. DEFINE
                    // it with the type's zero — else a later read (`+ $count`) is a
                    // dangling local. No array init here (that would corrupt the heap
                    // when the callee writes a scalar through the ref); the callee
                    // overwrites the zero, matching php's "0 when nothing matched".
                    $k = $pt->kind;
                    $zero = ($k === Type::KIND_INT || $k === Type::KIND_BOOL)
                        ? new IntConst(0, $pt)
                        : (($k === Type::KIND_FLOAT)
                            ? new FloatConst(0.0, $pt)
                            : new NullConst(Type::null_()));
                    $sinit = new StoreLocal($this->variableName($a), $zero, $pt);
                    $sinit->declaredType = $pt;
                    $this->pendingCallInits[] = $sinit;
                    continue;
                }
            }
            // declaredType seeds the SLOT type (the `@var` path) so InferTypes
            // keeps `vec[cell]` — an empty `[]` literal otherwise re-infers to
            // vec[unknown], and the callee-written cells read back as raw ints.
            $init = new StoreLocal($this->variableName($a), new ArrayLit([], $pt), $pt);
            $init->declaredType = $pt;
            $this->pendingCallInits[] = $init;
        }
    }

    /**
     * `preg_match_all($re, $s, $s)` — an OUT-param whose variable another
     * argument reads. A `#[RefOut]` callee never reads what comes in, so the
     * call is exactly `$t = []; f($re, $s, $t); $s = $t;`, and that is what it
     * becomes: the variable keeps its incoming value for the argument that reads
     * it, and changes type by an ordinary assignment afterwards. Written through
     * directly, the one slot was typed for both roles at once.
     *
     * @param \Parser\Ast\Expr[] $astArgs
     * @return \Parser\Ast\Expr[]
     */
    private function redirectAliasedOutArgs(string $fnName, array $astArgs): array
    {
        $bare = $this->bareName($fnName);
        /** @var int[] $outIdx */
        $outIdx = [];
        if ($bare === 'preg_match' || $bare === 'preg_match_all') {
            $outIdx[] = 2;
        } elseif (isset($this->fnDecls[$fnName])) {
            $decl = $this->fnDecls[$fnName];
            $names = $this->refOutParamNames($this->fnDeclAttrs($decl));
            $i = 0;
            foreach ($this->fnDeclParams($decl) as $p) {
                if (isset($names[$this->paramName($p)]) || $this->paramRefOut($p)
                        || $this->paramHasRefOutAttr($p)) {
                    $outIdx[] = $i;
                }
                $i = $i + 1;
            }
        }
        foreach ($astArgs as $a) {
            if ($a->kind === 'NamedArg' || $a->kind === 'Spread') { return $astArgs; }
        }
        foreach ($outIdx as $i) {
            $a = $astArgs[$i] ?? null;
            if ($a === null || $a->kind !== 'Variable') { continue; }
            $name = $this->variableName($a);
            if (!$this->varReadByOtherArg($name, $astArgs, $i)) { continue; }
            $tmp = '__out' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $astArgs[$i] = \Parser\Ast\Expr::variable($tmp, $a->span);
            $this->pendingCallPost[] = \Parser\Ast\Expr::assign(
                \Parser\Ast\Expr::variable($name, $a->span),
                \Parser\Ast\Expr::variable($tmp, $a->span), $a->span);
        }
        return $astArgs;
    }

    /**
     * The call, then the out-copies {@see redirectAliasedOutArgs} owes it, as one
     * value: the call's result is held in a temp across the copies.
     *
     * @param \Parser\Ast\Expr[] $posts
     */
    private function wrapCallPost(Node $call, array $posts): Node
    {
        if ($posts === []) { return $call; }
        $r = '__outr' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $stmts = [new StoreLocal($r, $call, Type::unknown())];
        foreach ($posts as $p) { $stmts[] = $this->lowerExpr($p); }
        $stmts[] = new LoadLocal($r, Type::unknown());
        // Typed from its last node by InferTypes (inferBlock).
        return new Block($stmts, Type::unknown());
    }

    /** Param->refOut via a typed param (self-host offset). */
    private function paramRefOut(\Parser\Ast\Param $p): bool { return $p->refOut; }

    /** Variable->name via a typed param (subclass field, self-host offset). */
    private function variableName(\Parser\Ast\Variable $v): string { return $v->name; }

    /**
     * @return Node[]
     */
    private function lowerCallArgs(string $fnName, array $astArgs): array
    {
        $expanded = $this->expandBuiltinSpread($fnName, $astArgs);
        if ($expanded !== null) { $astArgs = $expanded; }
        $astArgs = $this->redirectAliasedOutArgs($fnName, $astArgs);
        $this->rejectSpreadIntoBuiltin($fnName, $astArgs);
        $bare = $this->bareName($fnName);
        $isPreg = $bare === 'preg_match' || $bare === 'preg_match_all';
        // Not through a BY-REF parameter of this body ({@see collectRefOutInits}):
        // `Preg::match(…, &$matches)` stored `[]` over the caller's previous
        // matches with nothing to give them back — the whole array, per call.
        if ($isPreg && \count($astArgs) >= 3 && $astArgs[2]->kind === 'Variable'
                && !isset($this->currentRefParamNames[$this->variableName($astArgs[2])])
                && !$this->varReadByOtherArg($this->variableName($astArgs[2]), $astArgs, 2)) {
            $name = $this->variableName($astArgs[2]);
            $init = new StoreLocal($name, new ArrayLit([], Type::vec(Type::cell())), Type::vec(Type::cell()));
            $init->declaredType = Type::vec(Type::cell());
            $this->pendingCallInits[] = $init;
        }
        // Builtin `is_callable` has an optional by-ref textual-name output,
        // unlike ordinary codegen builtins it has no FunctionDecl for the
        // generic RefOut pass. Define the scalar slot before lowering the call;
        // the builtin emitter may replace it when a concrete callable form is
        // available, while unknown forms still satisfy PHP's string contract.
        if ($bare === 'is_callable' && \count($astArgs) >= 3
            && $astArgs[2]->kind === 'Variable') {
            $textName = $this->variableName($astArgs[2]);
            $textInit = new StoreLocal($textName, new StringConst('', Type::string_()), Type::string_());
            $textInit->declaredType = Type::string_();
            $this->pendingCallInits[] = $textInit;
        }
        if (!isset($this->fnDecls[$fnName])) {
            $out = [];
            foreach ($astArgs as $a) { $out[] = $this->lowerExpr($a); }
            return $out;
        }
        $params = $this->fnDecls[$fnName]->params;
        if (!$isPreg) { $this->collectRefOutInits($this->fnDecls[$fnName], $astArgs); }
        // Fast positional path also coerces a literal callable bound to a
        // `callable` param into a closure (`array_map("strtoupper", …)`), so the
        // callee invokes it like any closure. Named / defaulted / variadic calls
        // fall through to defaultFillArgs (no callable literal in the corpus).
        $hasNamed = false;
        foreach ($astArgs as $a) { if ($a->kind === 'NamedArg') { $hasNamed = true; break; } }
        $np = \count($params);
        $variadic = $np > 0 && $this->paramVariadic($params[$np - 1]);
        // A name the emitter answers inline reads its arguments by COUNT
        // (`array_keys($a)` lists, `array_keys($a, $v)` searches), so an omitted
        // parameter must stay omitted: filled with its default it reads as passed.
        // This is the compiler's own build, where the stdlib bodies are declared.
        $inline = $this->isCodegenBuiltin($fnName) || $this->isEmitterInlineName(\strtolower($bare));
        if (!$hasNamed && !$variadic && (\count($astArgs) >= $np || $inline)) {
            $out = [];
            $i = 0;
            foreach ($astArgs as $a) {
                $conv = $i < $np ? $this->coerceCallableShim($this->lowerParamType($this->paramTypeHint($params[$i])), $a) : null;
                $conv = $conv ?? $this->lowerSpreadArg($params, $i, $a);
                if ($conv === null && $i < $np) { $conv = $this->lowerDynPropByRefArg($params[$i], $a); }
                $out[] = $conv !== null ? $conv : $this->lowerExpr($a);
                $i = $i + 1;
            }
            // Arguments past the declared list stay ON the call. Diverting them
            // here to the func-args overflow channel looked right and was a
            // REGRESSION: a great many stdlib entries declare fewer parameters
            // than php accepts and let the emitter's builtin read the rest —
            // `array_keys(array $arr)` is one parameter, and dropping the second
            // argument sent `array_keys($a, $needle)` to the one-argument
            // builtin, which answers every key. The emitter decides instead
            // ({@see EmitLlvm::faPush}), where the callee's real arity and
            // whether it reads them back are both known.
            return $out;
        }
        return $this->defaultFillArgs($params, $astArgs, '');
    }

    /**
     * `builtin(...$pack)` for a builtin whose arity php FIXES — expand the pack
     * positionally (`$pack[0], $pack[1]`) and let the ordinary path lower it.
     *
     * The other half of {@see rejectSpreadIntoBuiltin}. Refusing is right when
     * nothing can be said about how many arguments the pack stands for; it is
     * needless when php's own signature says "exactly two", because then the
     * expansion is the same rewrite `emitSpreadFill` performs against a declared
     * parameter list. `method_exists(...$controller)` — the tier-4 blocker after
     * array_unshift (symfony/http-kernel ControllerEvent.php:79 and :98, twig's
     * ReflectionCallable.php:71) — is exactly that: a `[$obj, 'method']`
     * callable array unpacked into a two-parameter predicate.
     *
     * ⚠ Order of operations, paid for once: this expansion was written FIRST,
     * and on its own it made the call compile and then answer `false`, because
     * the emitter behind it was a literal-only fold. A silent wrong answer is
     * worse than the refusal it replaces. A name belongs in
     * {@see fixedBuiltinArity} only once its `bi*` emitter can answer with
     * RUNTIME arguments.
     *
     * The pack expression is REPEATED once per position, so only a plain local
     * or a property read is expanded — a call would be evaluated twice. A pack
     * that is too short is php's own ArgumentCountError; here it reads a missing
     * element, the one place this is weaker than the engine.
     *
     * @param \Parser\Ast\Expr[] $astArgs
     * @return \Parser\Ast\Expr[]|null  rewritten arguments, or null to leave alone
     */
    /**
     * `min(...$p)` / `max(...$p)` as the stdlib `__mc_minmax_spread($p, 'min')`:
     * the pack decides at run time — one element is the single-array form
     * over THAT element (`min(...[[5, 2]])` is 2), two or more php's variadic
     * loop (never the frameless two-argument body a direct call takes), none
     * php's ArgumentCountError. The pack expression is evaluated once, so it
     * may be an arbitrary call such as max(...array_map(...)). null when the
     * call is anything else.
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function minMaxSpreadCall(string $fnName, array $astArgs): ?\Parser\Ast\CallExpr
    {
        if (\count($astArgs) !== 1 || $astArgs[0]->kind !== 'Spread') { return null; }
        $bare = $this->constBareName(\strtolower($fnName));
        if ($bare !== 'min' && $bare !== 'max') { return null; }
        if (!$this->isCodegenBuiltin($fnName)) { return null; }
        $span = $astArgs[0]->span;
        return new \Parser\Ast\CallExpr('\\__mc_minmax_spread', [
            $astArgs[0]->value, new \Parser\Ast\StringLiteral($bare, $span),
        ], $span);
    }

    private function expandBuiltinSpread(string $fnName, array $astArgs): ?array
    {
        if (\count($astArgs) !== 1 || $astArgs[0]->kind !== 'Spread') { return null; }
        if (!$this->isCodegenBuiltin($fnName)) { return null; }
        $bare = $this->constBareName(\strtolower($fnName));
        $arity = $this->fixedBuiltinArity($bare);
        if ($arity === 0) { return null; }
        $pack = $astArgs[0]->value;
        if ($pack->kind !== 'Variable' && $pack->kind !== 'PropertyAccess') { return null; }
        $span = $astArgs[0]->span;
        $out = [];
        $i = 0;
        while ($i < $arity) {
            $out[] = new \Parser\Ast\ArrayAccess($pack, new \Parser\Ast\IntLiteral($i, $span), $span);
            $i = $i + 1;
        }
        return $out;
    }

    /** The arity php FIXES for a codegen builtin, or 0 for "not fixed / not
     *  known here". A name qualifies only when php's signature has no optional
     *  and no variadic parameter AND the emitter answers with runtime
     *  arguments ({@see biMethodExistsDynamic}) — otherwise the expansion just
     *  buys a silent `false`. */
    private function fixedBuiltinArity(string $bare): int
    {
        if ($bare === 'method_exists' || $bare === 'property_exists'
            || $bare === 'str_repeat' || $bare === 'intdiv') { return 2; }
        if ($bare === 'strlen' || $bare === 'ord' || $bare === 'chr') { return 1; }
        return 0;
    }

    /**
     * `builtin(...$arr)` — refuse it at the call site, with the name and the line.
     *
     * A codegen builtin has no signature ANYWHERE: it is excluded from the
     * extern injection on purpose (it is emitted inline, so stdlib.o is not
     * linked for it) and `lib/*.o.sig` carries no entry. A `...$arr` pack is
     * expanded against the callee's declared parameters
     * ({@see EmitLlvmCalls::emitSpreadFill}), and for a builtin there are none —
     * so the pack stayed a single Spread_ node and every `bi*` emitter, which
     * indexes its arguments positionally, read past it:
     * `call_user_func_array('str_repeat', $args)` reached biStrRepeat with ONE
     * argument, and `$args[1]` was an undefined index under Zend and a null
     * dereference — SIGSEGV inside emitNode — self-hosted. A crashing compiler
     * is the worst possible answer to a legal program; say what is unsupported.
     *
     * sprintf/printf are exempt: they are variadic and biFormatRuntime takes the
     * pack array AS the argument list, which is exactly php's semantics.
     *
     * array_unshift is exempt for the same reason since
     * {@see EmitLlvmBuiltins::biArrayUnshift} learned to walk a pack through
     * `__mir_array_unshift_all` — one site in the pinned symfony corpus
     * (`EnvConfigurator.php:50`) and the blocker the tier-4 build stopped on.
     *
     * ⚠ The exemption list is the SHAPE CONTRACT of the builtins that have one:
     * a name belongs here only once its `bi*` emitter reads a `Spread` argument.
     * `tools/audit/builtin_arity_scan.php` is the standing check that a builtin
     * accepts what php accepts; this list is its spread-shaped half.
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function rejectSpreadIntoBuiltin(string $fnName, array $astArgs): void
    {
        // Cheapest test first: this runs at EVERY call site, and a spread is
        // rare while isCodegenBuiltin is a long name comparison chain.
        $spread = null;
        foreach ($astArgs as $a) {
            if ($a->kind === 'Spread') { $spread = $a; break; }
        }
        if ($spread === null) { return; }
        if (!$this->isCodegenBuiltin($fnName)) { return; }
        $bare = $this->constBareName(\strtolower($fnName));
        if ($bare === 'sprintf' || $bare === 'printf' || $bare === 'array_unshift' || $bare === 'min' || $bare === 'max') { return; }
        $m = 'argument unpacking into ' . $bare . '() is not supported: it is a '
            . 'codegen builtin with no signature to expand the pack against';
        $this->lowerFail('lower.unsupported', $m, $spread->span,
            $m . ' (line ' . (string)$spread->span->line . ')');
    }

    private function paramTypeHint(\Parser\Ast\Param $p): ?string { return $this->observedCallableParam($p) ? 'mixed' : $p->typeHint; }

    /** @var array<int, bool>|null spl_object_id of each function `callable` param {@see observedCallableParam} keeps as a value */
    private ?array $observedCallables = null;

    private const CALLABLE_IDENTITY_FNS = ['is_string' => true, 'is_array' => true, 'is_object' => true, 'is_scalar' => true,
        'gettype' => true, 'get_debug_type' => true, 'var_dump' => true, 'var_export' => true, 'print_r' => true,
        'json_encode' => true, 'serialize' => true, 'get_class' => true, 'spl_object_id' => true, 'spl_object_hash' => true,
        'is_a' => true, 'is_subclass_of' => true, 'strval' => true, 'debug_zval_refcount' => true];

    /**
     * A `callable` parameter of a function whose body looks at the value itself (`is_string($c)`, `$c instanceof
     * Closure`, `$c === 'f'`, `$c[0]`, echo …) rather than only calling it or passing it on: php keeps the string /
     * array / object the caller passed, so such a parameter is `mixed` (a cell, called by value) instead of the closure
     * slot a literal callable is converted into at the call site (#806, #615). A parameter only called keeps the slot
     * and its per-closure specialization. A method's parameter representation must agree across its overrides, so a
     * method's is decided per name and position over every class: one body that looks at it makes it `mixed` in all
     * (symfony's `ControllerEvent::setController(callable $controller)` tests `is_array($controller)`).
     */
    private function observedCallableParam(\Parser\Ast\Param $p): bool
    {
        $h = $p->typeHint === null ? '' : \strtolower(\ltrim($p->typeHint, '?\\'));
        if ($h !== 'callable' || $p->variadic || $p->byRef) { return false; }
        if ($this->observedCallables === null) {
            $this->observedCallables = [];
            foreach ($this->fnDecls as $d) { $this->indexObservedCallables($d); }
            $this->indexObservedMethodCallables();
        }
        return isset($this->observedCallables[\spl_object_id($p)]);
    }

    /** @var array<string, int> per {@see indexObservedCallables}: the uses of each param that only call it or pass it on */
    private array $ocSafe = [];

    /** @param array<string, \Parser\Ast\Param> $want */
    private function ocMark(?\Parser\Ast\Expr $e, array $want): void
    {
        if ($e instanceof \Parser\Ast\NamedArg) { $e = $e->value; }
        if ($e instanceof \Parser\Ast\Variable && isset($want[$e->name])) { $this->ocSafe[$e->name] = ($this->ocSafe[$e->name] ?? 0) + 1; }
    }

    /** {@see observedCallableParam} for methods: `lcname#position` observed in any body marks that position of every method of the name. */
    private function indexObservedMethodCallables(): void
    {
        /** @var array<string, bool> $keys */
        $keys = [];
        foreach ($this->classDecls as $cd) {
            foreach ($cd->methods as $m) {
                if (!$this->hasCallableParam($m->params)) { continue; }
                if ($m->body === null && $m->lazyBody !== null) {
                    try { $m->body = \Parser\Parser::materializeLazyBody($m->lazyBody); $m->lazyBody = null; } catch (\Throwable $t) { continue; }
                }
                if ($m->body === null) { continue; }
                $obs = $this->observedNames($m->params, $m->body);
                foreach ($m->params as $i => $p) {
                    if (isset($obs[$p->name])) { $keys[\strtolower($m->name) . '#' . (string)$i] = true; }
                }
            }
        }
        if ($keys === []) { return; }
        foreach ($this->classDecls as $cd) {
            foreach ($cd->methods as $m) {
                foreach ($m->params as $i => $p) {
                    $h = $p->typeHint === null ? '' : \strtolower(\ltrim($p->typeHint, '?\\'));
                    if ($h === 'callable' && !$p->variadic && !$p->byRef && isset($keys[\strtolower($m->name) . '#' . (string)$i])) {
                        $this->observedCallables[\spl_object_id($p)] = true;
                    }
                }
            }
        }
    }

    /** @param \Parser\Ast\Param[] $params */
    private function hasCallableParam(array $params): bool
    {
        foreach ($params as $p) {
            if ($p->typeHint !== null && \strtolower(\ltrim($p->typeHint, '?\\')) === 'callable') { return true; }
        }
        return false;
    }

    private function indexObservedCallables(\Parser\Ast\FunctionDecl $d): void
    {
        if (!$this->hasCallableParam($d->params)) { return; }
        if ($d->body === null && $d->lazyBody !== null) {
            try { $d->body = \Parser\Parser::materializeLazyBody($d->lazyBody); $d->lazyBody = null; } catch (\Throwable $t) { return; }
        }
        if ($d->body === null) { return; }
        $obs = $this->observedNames($d->params, $d->body);
        foreach ($d->params as $p) {
            if (isset($obs[$p->name])) { $this->observedCallables[\spl_object_id($p)] = true; }
        }
    }

    /**
     * The `callable` params of a body that look at the value itself, by name.
     * @param \Parser\Ast\Param[] $params
     * @return array<string, bool>
     */
    private function observedNames(array $params, \Parser\Ast\Block $body): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        /** @var array<string, \Parser\Ast\Param> $want */
        $want = [];
        foreach ($params as $p) {
            $h = $p->typeHint === null ? '' : \strtolower(\ltrim($p->typeHint, '?\\'));
            if ($h === 'callable' && !$p->variadic && !$p->byRef) { $want[$p->name] = $p; }
        }
        if ($want === []) { return $out; }
        $w = new \Analyze\AstWalk();
        $w->stmts($body->statements);
        /** @var array<string, int> $uses */
        $uses = [];
        $this->ocSafe = [];
        foreach ($w->exprs as $e) {
            if ($e instanceof \Parser\Ast\Variable) {
                if (isset($want[$e->name])) { $uses[$e->name] = ($uses[$e->name] ?? 0) + 1; }
            } elseif ($e instanceof \Parser\Ast\Invoke) {
                $this->ocMark($e->callee, $want);
                foreach ($e->args as $a) { $this->ocMark($a, $want); }
            } elseif ($e instanceof \Parser\Ast\CallExpr) {
                $fn = \strtolower(\ltrim($e->function, '\\'));
                if (\str_contains($fn, '\\')) { $fn = \substr($fn, (int)\strrpos($fn, '\\') + 1); }
                if (!isset(self::CALLABLE_IDENTITY_FNS[$fn])) { foreach ($e->args as $a) { $this->ocMark($a, $want); } }
            } elseif ($e instanceof \Parser\Ast\MethodCallExpr || $e instanceof \Parser\Ast\StaticCall || $e instanceof \Parser\Ast\NewExpr) {
                foreach ($e->args as $a) { $this->ocMark($a, $want); }
            } elseif ($e instanceof \Parser\Ast\Assign) {
                $this->ocMark($e->value, $want);
            } elseif ($e instanceof \Parser\Ast\BinaryOp && ($e->op === '===' || $e->op === '!==' || $e->op === '??')
                && ($e->op === '??' || $e->right instanceof \Parser\Ast\NullLiteral)) {
                $this->ocMark($e->left, $want);
            }
        }
        foreach ($want as $name => $p) {
            if (($uses[$name] ?? 0) > ($this->ocSafe[$name] ?? 0)) { $out[$name] = true; }
        }
        return $out;
    }

    private function namedArgName(\Parser\Ast\NamedArg $a): string { return $a->name; }
    private function namedArgValue(\Parser\Ast\NamedArg $a): \Parser\Ast\Expr { return $a->value; }
    private function paramName(\Parser\Ast\Param $p): string { return $p->name; }
    private function paramVariadic(\Parser\Ast\Param $p): bool { return (bool)($p->variadic ?? false); }

    /**
     * `&...$xs` is a by-VALUE pack whose elements are REFERENCES: the caller
     * packs `[&$a, &$b]` ({@see defaultFillArgs}), so the pack is a cell vec
     * and the param itself binds nothing by reference. As a by-ref pack of
     * values the callee's writes landed in a throwaway and vanished.
     */
    private function variadicPackType(\Parser\Ast\Param $p): Type
    {
        if ((bool)($p->byRef ?? false)) { return Type::vec(Type::cell()); }
        return Type::vec($this->lowerTypeHint($p->typeHint));
    }

    /** Whether a declared param binds its argument by reference (a variadic
     *  pack never does — its ELEMENTS do, {@see variadicPackType}). */
    private function paramBindsByRef(\Parser\Ast\Param $p): bool
    {
        return (bool)($p->byRef ?? false) && !(bool)($p->variadic ?? false);
    }

    /** `&...$xs` — {@see \Compile\Mir\Param::$refPack}. */
    private function paramIsRefPack(\Parser\Ast\Param $p): bool
    {
        return (bool)($p->byRef ?? false) && (bool)($p->variadic ?? false);
    }
    private function paramDefault(\Parser\Ast\Param $p): ?\Parser\Ast\Expr { return $p->default; }
    private function staticAccessClass(\Parser\Ast\StaticAccess $e): string { return $e->class; }
    private function staticAccessName(\Parser\Ast\StaticAccess $e): string { return $e->name; }
    private function dynStaticName(\Parser\Ast\DynamicStaticAccess $e): string { return $e->name; }
    private function dynStaticReceiver(\Parser\Ast\DynamicStaticAccess $e): \Parser\Ast\Expr { return $e->receiver; }
    private function declName(\Parser\Ast\ClassDecl $d): string { return $d->name; }

    /**
     * PHP source for `class_uses()`: the DIRECT traits of
     * every declared class, trait and enum (`[]` when it uses none), false for a
     * name nobody declared. One `case` per declaration — a lookup run only by a
     * program that calls class_uses().
     */
    private function classUsesSrc(): string
    {
        // DATA, not code: only the declarations that use a trait get an entry (a few
        // hundred in Laravel), every other declared name answers `[]`. A tree with a
        // literal per declaration was 155K IR lines of one function, and a model calls
        // this several times per attribute — a hash lookup is also the faster answer.
        /** @var array<string, string> $rows lowercased name => its array literal */
        $rows = [];
        /** @var string[] $plain lowercased names of declarations that use no trait */
        $plain = [];
        $decls = [];
        foreach ($this->classDecls as $d) { $decls[$d->name] = $d; }
        foreach ($this->traitTable as $d) { $decls[$d->name] = $d; }
        foreach ($decls as $name => $d) {
            if ($d->uses === []) { $plain[] = \strtolower(\ltrim($name, '\\')); continue; }
            $lit = [];
            foreach ($d->uses as $t) {
                $tn = \ltrim($t, '\\');
                $lit[] = "'" . \addcslashes($tn, "'\\") . "' => '" . \addcslashes($tn, "'\\") . "'";
            }
            $key = \strtolower(\ltrim($name, '\\'));
            $rows[$key] = "'" . \addcslashes($key, "'\\") . "' => [" . \implode(', ', $lit) . ']';
        }
        return "function class_uses(object|string \$object_or_class, bool \$autoload = true): array|false {\n"
            . "  static \$__uses = [" . \implode(', ', $rows) . "];\n"
            . "  \$n = \\is_object(\$object_or_class) ? \\get_class(\$object_or_class) : \$object_or_class;\n"
            . "  \$__k = \\strtolower(\\ltrim(\$n, '\\\\'));\n"
            . "  if (isset(\$__uses[\$__k])) { return \$__uses[\$__k]; }\n"
            . "  static \$__plain = [" . \implode(', ', \array_map(fn (string $p): string => "'" . \addcslashes($p, "'\\") . "' => true", $plain)) . "];\n"
            . "  return isset(\$__plain[\$__k]) ? [] : false;\n}\n";
    }

    /**
     * `is_object($r) ? get_class($r) : $r` — the class-name string of a dynamic `$r::member` receiver. A receiver that
     * is not a plain variable or literal (`$this->cls()::m()`) is evaluated once, into a hidden local the other two
     * operands read: php evaluates it once, and re-lowering it ran its side effects three times.
     */
    private function dynClassName(\Parser\Ast\Expr $recv, \Parser\Ast\Span $span): \Parser\Ast\Expr
    {
        $first = $recv;
        if (!($recv instanceof \Parser\Ast\Variable) && !($recv instanceof \Parser\Ast\StringLiteral)) {
            $recv = \Parser\Ast\Expr::variable('__dynrv' . (string)$this->destrCounter, $span);
            $this->destrCounter = $this->destrCounter + 1;
            $first = \Parser\Ast\Expr::assign($recv, $first, $span);
        }
        return \Parser\Ast\Expr::ternary(
            \Parser\Ast\Expr::call('is_object', [$first], $span),
            \Parser\Ast\Expr::call('get_class', [$recv], $span),
            $recv,
            $span,
        );
    }

    /**
     * `$cls::CONST` / `$cls::$sp` with a runtime class-name string. Lower to a
     * ternary chain over every class that actually declares the member —
     * `$cls === "A" ? A::MEMBER : ($cls === "B" ? … : null)` — reusing the
     * literal static-access lowering (const inline / static-prop global) for
     * each arm. The receiver is normalised to a class-NAME string first —
     * `is_object($cls) ? get_class($cls) : $cls` — so an object receiver
     * (`$obj::CONST`) resolves through the same name-ternary as a string one.
     * The name expression is re-lowered per condition; a plain `$cls` variable is
     * side-effect-free, so it evaluates identically each time.
     */
    private function lowerDynStaticAccess(\Parser\Ast\DynamicStaticAccess $e): Node
    {
        $recv = $e->receiver;
        $nm = $e->name;
        $span = $e->span;
        // (a native library's: the program knows the classes, and answers it as a property of the name)
        if (\Compile\Native\NativeLib::$building && \str_starts_with($nm, '$')) {
            return new PropertyAccess_($this->lowerExpr($recv), '::' . \substr($nm, 1), Type::cell());
        }
        $names = [];
        foreach ($this->classTable as $cname => $cd) {
            // Probe without staticPropRef: it records a reachability reference to the class it is asked about.
            if ($this->staticPropDeclClass(\ltrim($cname, '\\'), \str_starts_with($nm, '$') ? \substr($nm, 1) : $nm) !== ''
                || $this->findClassConst($this->resolveStaticClass($cname), $nm) !== null) {
                $names[] = $cname;
            }
        }
        $nameExpr = $this->dynClassName($recv, $span);
        $tmp = '__dynrc' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $chain = \Parser\Ast\Expr::null($span);
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $cname = $names[$i];
            $cond = \Parser\Ast\Expr::binary('===', $this->dynArmName($nameExpr, $tmp, $i, $span), new \Parser\Ast\StringLiteral($cname, $span), $span);
            $then = \Parser\Ast\Expr::staticAccess($cname, $nm, $span);
            $chain = \Parser\Ast\Expr::ternary($cond, $then, $chain, $span);
        }
        $this->dynRefDepth = $this->dynRefDepth + 1;
        $lowered = $this->lowerExpr($chain);
        $this->dynRefDepth = $this->dynRefDepth - 1;
        return $this->desugaredChoice($lowered);
    }

    /**
     * `$cls::$sp = v` / `$obj::$sp = v` — the write side of {@see lowerDynStaticAccess}:
     * the value goes to a temp first (php evaluates it before resolving the class),
     * then a chain over every class declaring `$sp` stores it into the matching one.
     */
    private function storeDynStaticProp(\Parser\Ast\DynamicStaticAccess $e, Node $value): Node
    {
        $recv = $e->receiver;
        $nm = $e->name;
        $span = $e->span;
        if (\Compile\Native\NativeLib::$building) {
            return new StoreProperty($this->lowerExpr($recv), '::' . \ltrim($nm, '$'), $value, $value->type);
        }
        $names = [];
        foreach ($this->classTable as $cname => $cd) {
            if ($this->staticPropRef($cname, $nm) !== null) { $names[] = $cname; }
        }
        $val = '__dynsv' . (string)$this->destrCounter;
        $tmp = '__dynrc' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $nameExpr = $this->dynClassName($recv, $span);
        $v = \Parser\Ast\Expr::variable($val, $span);
        $chain = \Parser\Ast\Expr::null($span);
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $cname = $names[$i];
            $cond = \Parser\Ast\Expr::binary('===', $this->dynArmName($nameExpr, $tmp, $i, $span), new \Parser\Ast\StringLiteral($cname, $span), $span);
            $then = \Parser\Ast\Expr::assign(\Parser\Ast\Expr::staticAccess($cname, $nm, $span), $v, $span);
            $chain = \Parser\Ast\Expr::ternary($cond, $then, $chain, $span);
        }
        return new Block([new StoreLocal($val, $value, $value->type), $this->lowerExpr($chain)], $value->type);
    }

    /**
     * The class-name operand of arm `$i` of a `$cls::member` chain: the first
     * arm evaluates `$nameExpr` into the hidden local `$tmp`, every other arm
     * reads it. Re-lowering the expression per arm gave each of the N arms its
     * own temporaries, and every call's unwind pad dropped all of them — O(N^2).
     */
    private function dynArmName(\Parser\Ast\Expr $nameExpr, string $tmp, int $i, \Parser\Ast\Span $span): \Parser\Ast\Expr
    {
        $v = \Parser\Ast\Expr::variable($tmp, $span);
        return $i === 0 ? \Parser\Ast\Expr::assign($v, $nameExpr, $span) : $v;
    }

    /**
     * `$cls::method(args)` with a runtime receiver. Normalise the receiver to a
     * class-NAME string first — `is_object($cls) ? get_class($cls) : $cls` — so an
     * OBJECT receiver (`$obj::method()`, calling a static method on the object's
     * own class) resolves through the SAME name-ternary as a string receiver. Every
     * arm stays a literal static call, so the result keeps a consistent repr (a
     * cell-typed `$obj->method()` arm would push the ternary join to a cell and
     * leave the string arms unboxed → the erased-return miscompile). Args and the
     * name expression are re-lowered per arm but only the matching arm runs.
     */
    private function lowerDynStaticCall(\Parser\Ast\DynamicStaticCall $e): Node
    {
        $recv = $e->receiver;
        $method = $e->method;
        $args = $e->args;
        $span = $e->span;
        $nameExpr = $this->dynClassName($recv, $span);
        // `$c::$m(args)` / `$c::$m(...)`: class AND method are runtime values — the
        // static callable `[$c, $m]`, run through the one module-wide dispatcher
        // `__mc_static_callable` ({@see synthStaticCallable}). An arm per (class,
        // method) at every site was 1.4M IR lines per site in symfony.
        if (\strncmp($method, '$', 1) === 0) {
            $this->dynStaticAnyMethod = true;
            $callable = \Parser\Ast\Expr::arrayLit([
                new \Parser\Ast\ArrayElement(null, $nameExpr),
                new \Parser\Ast\ArrayElement(null, \Parser\Ast\Expr::variable(\substr($method, 1), $span)),
            ], $span);
            return $this->lowerExpr(\Parser\Ast\Expr::invoke($callable, $args, $span));
        }
        $names = [];
        foreach ($this->classTable as $cname => $cd) {
            if ($this->isTypeDef($cname)) { continue; }
            if ($this->resolveMethodParams($cname, $method) !== null) { $names[] = $cname; }
        }
        // `$enumClass::cases()` / `::from()` / `::tryFrom()` are built in, so no method table names them.
        $lm = \strtolower($method);
        if ($lm === 'cases' || $lm === 'from' || $lm === 'tryfrom') {
            foreach ($this->enumTable as $en => $ed) {
                if ($lm !== 'cases' && $ed->backing === '') { continue; }
                if (!\in_array($en, $names, true)) { $names[] = $en; }
            }
        }
        $tmp = '__dynrc' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        // no class matched: php's Error, not a null (an enum-typed chain has no null)
        $n = $names === [] ? $nameExpr : \Parser\Ast\Expr::variable($tmp, $span);
        $str = static fn(string $s): \Parser\Ast\Expr => \Parser\Ast\Expr::string($s, $span);
        // ponytail: a class that exists but lacks the method is named "not found" too (php: "Call to undefined method
        // C::m()"); telling them apart needs the class registry, which would root reflection in every dynamic program
        $msg = \Parser\Ast\Expr::binary('.', \Parser\Ast\Expr::binary('.', $str('Class "'), $n, $span), $str('" not found'), $span);
        $chain = \Parser\Ast\Expr::unary('throw', \Parser\Ast\Expr::new_('Error', [$msg], $span), $span);
        for ($i = \count($names) - 1; $i >= 0; $i = $i - 1) {
            $cname = $names[$i];
            $cond = \Parser\Ast\Expr::binary('===', $this->dynArmName($nameExpr, $tmp, $i, $span), new \Parser\Ast\StringLiteral($cname, $span), $span);
            $then = \Parser\Ast\Expr::staticCall($cname, $method, $args, $span);
            $chain = \Parser\Ast\Expr::ternary($cond, $then, $chain, $span);
        }
        $lowered = $this->lowerExpr($chain);
        $armClasses = [];
        foreach ($names as $cname) { $armClasses[\strtolower(\ltrim($cname, '\\'))] = true; }
        $this->markDynArms($lowered, $armClasses, \strtolower($method));
        return $this->desugaredChoice($lowered);
    }

    /** Flag the per-class arms (`StaticCall_` of a class in `$classes`, method `$lm`) of a lowered `$cls::m()` chain; an arm's arguments are not entered. @param array<string, bool> $classes */
    private function markDynArms(Node $root, array $classes, string $lm): void
    {
        /** @var Node[] $stack */
        $stack = [$root];
        while (\count($stack) > 0) {
            $n = \array_pop($stack);
            if ($n->kind === Node::KIND_STATIC_CALL) {
                $sc = $this->asStaticCallNode($n);
                if (isset($classes[\strtolower(\ltrim($sc->class, '\\'))]) && \strtolower($sc->method) === $lm) { $sc->dynArm = true; continue; }
            }
            foreach (Walk::children($n) as $c) { $stack[] = $c; }
        }
    }

    private function asStaticCallNode(Node $n): StaticCall_ { return $n; }

    /**
     * `__mc_closure_from($c)`: `$c` itself when it is a Closure, else a Closure
     * forwarding to it. FIXED-arity optional params, because a variadic closure
     * reached through an erased invoke gets its arguments positionally (the first
     * one as the pack); a param the call omits keeps a sentinel default, and the
     * trailing sentinels are cut before forwarding.
     * ponytail: 8 forwarded arguments at most; a by-ref parameter of the target
     * binds a copy.
     */
    private function closureFromSource(Module $module): string
    {
        // An invokable OBJECT becomes its own `__invoke(...)` closure — the one
        // php builds, whose parameters reflection reads (symfony's ControllerEvent
        // reflects `$controller(...)` to resolve the controller's arguments).
        $arms = '';
        foreach ($module->classes as $cd) {
            if ($cd->isAbstract || !isset($cd->methodMeta['__invoke'])) { continue; }
            $mm = $cd->methodMeta['__invoke'];
            if ($mm->isStatic || $mm->visibility !== 'public') { continue; }
            $arms .= '  if ($c instanceof \\' . \ltrim($cd->name, '\\') . ") { return \$c->__invoke(...); }\n";
        }
        $s = "'\\0__mc_fromcallable_omitted'";
        $params = [];
        $elems = [];
        for ($i = 0; $i < 8; $i = $i + 1) {
            $params[] = '$__fa' . (string)$i . ' = ' . $s;
            $elems[] = '$__fa' . (string)$i;
        }
        return "function __mc_closure_from(mixed \$c): \\Closure {\n"
            . "  if (\$c instanceof \\Closure) { return \$c; }\n"
            . $arms
            . '  return static function (' . \implode(', ', $params) . ") use (\$c) {\n"
            . '    $__a = [' . \implode(', ', $elems) . "];\n"
            . "    \$__n = 8;\n"
            . "    while (\$__n > 0 && \$__a[\$__n - 1] === " . $s . ") { \$__n = \$__n - 1; }\n"
            . "    \$__b = [];\n"
            . "    for (\$__i = 0; \$__i < \$__n; \$__i = \$__i + 1) { \$__b[] = \$__a[\$__i]; }\n"
            . "    return \$c(...\$__b);\n  };\n}\n";
    }

    /** {@see \Compile\Mir\ClassDef::stableId} */
    private function stableClassId(string $fqn): int
    {
        return \Compile\Mir\ClassDef::stableId($fqn);
    }
    /** @return \Parser\Ast\MethodDecl[] */
    /** StringLiteral->value via a typed param (subclass field, self-host offset). */
    private function stringLitValue(\Parser\Ast\StringLiteral $s): string { return $s->value; }
    /** DynProp object/name via typed params (subclass fields, self-host offset). */
    private function dynPropObject(\Parser\Ast\DynProp $d): \Parser\Ast\Expr { return $d->object; }
    private function dynPropName(\Parser\Ast\DynProp $d): \Parser\Ast\Expr { return $d->name; }
    private function dynPropNullsafe(\Parser\Ast\DynProp $d): bool { return $d->nullsafe; }
    /**
     * Return true/false when a declaration and all of its parent interfaces are
     * known, or null when an opaque parent prevents a sound answer.
     */
    private function classDeclMethodState(string $name, string $method, int $depth = 0): ?bool
    {
        if ($depth > 64) { return null; }
        $decl = $this->classDecls[$name] ?? ($this->traitTable[$name] ?? null);
        if ($decl === null) { return null; }
        foreach ($this->classDeclMethods($decl) as $m) {
            if ($this->methodDeclName($m) === $method) { return true; }
        }
        $unknown = false;
        foreach ($this->classDeclExtends($decl) as $parent) {
            $state = $this->classDeclMethodState(\ltrim($parent, '\\'), $method, $depth + 1);
            if ($state === true) { return true; }
            if ($state === null) { $unknown = true; }
        }
        return $unknown ? null : false;
    }
    /**
     * @return \Parser\Ast\MethodDecl[]
     */
    private function classDeclMethods(\Parser\Ast\ClassDecl $d): array { return $d->methods; }
    /** @return string[] */
    private function classDeclExtends(\Parser\Ast\ClassDecl $d): array { return $d->extends; }

    /**
     * Indices of the `Class` statements in `$stmts`, ordered so a class is
     * always built AFTER the class it extends. Bucketed by inheritance depth,
     * source order preserved inside a bucket; non-class statements are dropped
     * (the build loop ignores them anyway).
     *
     * buildClassDef prepends the parent's properties so a subclass shares the
     * parent's field offsets, and it can only do that once the parent is in
     * classTable. Source order happens to satisfy that in a single file and
     * does NOT for a composer app, where `src/` sorts before `vendor/`.
     *
     * @param \Parser\Ast\Stmt[] $stmts
     * @return int[]
     */
    private function classBuildOrder(array $stmts): array
    {
        /** @var int[] $idx */
        $idx = [];
        /** @var int[] $depths */
        $depths = [];
        $maxDepth = 0;
        $i = -1;
        foreach ($stmts as $stmt) {
            $i = $i + 1;
            if ($stmt->kind !== 'Class') { continue; }
            $cdecl = $stmt->decl;
            $d = $this->classDeclDepth($this->classDeclName($cdecl));
            $idx[] = $i;
            $depths[] = $d;
            if ($d > $maxDepth) { $maxDepth = $d; }
        }
        /** @var int[] $out */
        $out = [];
        $lvl = 0;
        while ($lvl <= $maxDepth) {
            $k = 0;
            foreach ($idx as $ix) {
                if ($depths[$k] === $lvl) { $out[] = $ix; }
                $k = $k + 1;
            }
            $lvl = $lvl + 1;
        }
        return $out;
    }

    /**
     * How many `extends` hops separate `$name` from a root. 0 for a class with
     * no parent, or one whose parent is not declared in this module (nothing to
     * wait for). Capped so a cyclic `extends` cannot spin.
     */
    private function classDeclDepth(string $name): int
    {
        $d = 0;
        $cur = \ltrim($name, '\\');
        while ($d < 64) {
            $decl = $this->classDecls[$cur] ?? null;
            if ($decl === null) { return $d; }
            $ext = $this->classDeclExtends($decl);
            if ($ext === []) { return $d; }
            $cur = \ltrim($ext[0], '\\');
            $d = $d + 1;
        }
        return $d;
    }
    private function methodDeclName(\Parser\Ast\MethodDecl $m): string { return $m->name; }
    /** @return \Parser\Ast\Param[] */
    private function methodDeclParams(\Parser\Ast\MethodDecl $m): array { return $m->params; }
    /** The declared return hint; an unhinted `__toString` is `string`, as php declares it implicitly. */
    private function methodDeclReturnType(\Parser\Ast\MethodDecl $m): ?string
    {
        return $m->returnType ?? (\strtolower($m->name) === '__tostring' ? 'string' : null);
    }
    private function methodDeclByRef(\Parser\Ast\MethodDecl $m): bool { return $m->returnsByRef; }
    private function methodDeclBodiless(\Parser\Ast\MethodDecl $m): bool { return $m->body === null; }

    /**
     * What a CALLER needs of a method it cannot resolve to a body: an interface
     * or abstract declaration of a bare `array` return ({@see Module::$bareArrayMethods}),
     * and every name some declaration returns by reference ({@see Module::$byRefMethodNames}).
     */
    private function recordMethodReturnShapes(Module $module): void
    {
        foreach ($this->classDecls as $cname => $cd0) {
            $cd = $this->classDeclOf($cd0);
            $cn = \ltrim((string)$cname, '\\');
            foreach ($this->classDeclMethods($cd) as $m) {
                $mn = \strtolower($this->methodDeclName($m));
                if ($this->methodDeclByRef($m)) {
                    $module->byRefMethodNames[$mn] = true;
                    if ($this->methodDeclBodiless($m)) { $module->byRefBodiless[$cn . '::' . $mn] = true; }
                    continue;
                }
                if ($this->methodDeclBodiless($m) && $this->isBareArrayReturnHint($this->methodDeclReturnType($m))) {
                    $module->bareArrayMethods[$cn . '::' . $mn] = true;
                }
            }
        }
        foreach ($this->traitTable as $td0) {
            foreach ($this->classDeclMethods($this->classDeclOf($td0)) as $m) {
                if ($this->methodDeclByRef($m)) { $module->byRefMethodNames[\strtolower($this->methodDeclName($m))] = true; }
            }
        }
    }

    /** The method `$class` resolves `$method` to declares a bare `array` return
     *  by value: a first-class-callable wrapper of it forwards that +1. */
    private function methodDeclaresErasedArray(string $class, string $method): bool
    {
        $c = $class;
        while ($c !== '' && isset($this->classDecls[$c])) {
            $cd = $this->classDeclOf($this->classDecls[$c]);
            foreach ($this->classDeclMethods($cd) as $m) {
                if ($this->methodDeclName($m) === $method) {
                    return !$this->methodDeclByRef($m) && $this->isBareArrayReturnHint($this->methodDeclReturnType($m));
                }
            }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        return false;
    }

    private function classDeclOf(\Parser\Ast\ClassDecl $d): \Parser\Ast\ClassDecl { return $d; }

    /**
     * `[$a, $b] = $rhs` / `["k" => $v] = $rhs` — stash the RHS in a
     * fresh temp, then assign each target from the temp by index/key.
     */
    private function lowerDestructure(\Parser\Ast\Expr $target, Node $value): Node
    {
        $tmp = '__destr_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $stmts = [];
        $stmts[] = new StoreLocal($tmp, $value, $value->type);
        $idx = 0;
        foreach ($target->elements as $el) {
            if ($el->value === null) { $idx = $idx + 1; continue; }
            $key = $el->key !== null
                ? $this->lowerExpr($el->key)
                : new IntConst($idx, Type::int_());
            $access = new ArrayAccess_(
                new LoadLocal($tmp, Type::unknown()),
                $key,
                Type::unknown(),
            );
            $access->missThrows = $this->silenceDepth === 0;
            $access->destructure = true;
            $stmts[] = $this->storeToTarget($el->value, $access);
            $idx = $idx + 1;
        }
        // As a value, `[…] = v` is `v`, not what the last element's store left.
        $stmts[] = new LoadLocal($tmp, $value->type);
        return new Block($stmts, $value->type);
    }

    private function destructureHasRef(\Parser\Ast\ArrayLit $t): bool
    {
        foreach ($t->elements as $el) {
            if ($el->byRef) { return true; }
            if ($el->value !== null && $el->value->kind === 'ArrayLit' && $this->destructureHasRef($el->value)) { return true; }
        }
        return false;
    }

    /**
     * `[&$a, $b] = $src` → `$a = &$src[0]; $b = $src[1];`. The source is an
     * lvalue and is named once per element, so an effectful one is evaluated
     * into a temp first.
     */
    private function lowerRefDestructure(\Parser\Ast\ArrayLit $target, \Parser\Ast\Expr $src): Node
    {
        $stmts = [];
        if (!$this->astIsPlainRead($src)) {
            $tmp = '__destr_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $stmts[] = $this->storeToTarget(new \Parser\Ast\Variable($tmp, $src->span), $this->lowerExpr($src));
            $src = new \Parser\Ast\Variable($tmp, $src->span);
        }
        $idx = 0;
        foreach ($target->elements as $el) {
            if ($el->value === null) { $idx = $idx + 1; continue; }
            $key = $el->key ?? new \Parser\Ast\IntLiteral($idx, $target->span);
            $access = new \Parser\Ast\ArrayAccess($src, $key, $target->span);
            if ($el->value->kind === 'ArrayLit' && $this->destructureHasRef($el->value)) {
                $stmts[] = $this->lowerRefDestructure($el->value, $access);
            } elseif ($el->byRef) {
                $stmts[] = $this->lowerRefAssignStmt(new \Parser\Ast\RefAssign($el->value, $access, $target->span));
            } else {
                $stmts[] = $this->storeToTarget($el->value, $this->lowerExpr($access));
            }
            $idx = $idx + 1;
        }
        $value = $this->lowerExpr($src);
        $stmts[] = $value;
        return new Block($stmts, $value->type);
    }

    /** `$t op= v` → `$t = ($t op v)`. */
    private function lowerCompoundAssign(\Parser\Ast\CompoundAssign $expr): Node
    {
        $this->checkConstWrite($expr->target);
        // `$GLOBALS += […]` is a WRITE of the whole array (a php 8.1 fatal), so
        // say so — lowering the target as a read below would blame the read.
        if ($this->isGlobalsVar($expr->target)) { $this->rejectGlobalsWrite($expr->target->span); }
        $h = $this->hoistLvalueExpr($expr);
        if ($h !== null) { return $h; }
        $read = $this->lowerExpr($expr->target);
        $value = $this->lowerExpr($expr->value);
        // `$t ??= v` → `$t ?? ($t = v)`: php writes only when `$t` is null or
        // unset. Writing back what was read separated the containers on every
        // hit, and a nested `$this->p[$a][$b] ??= v` separated the inner array
        // for the store BEFORE its read co-owned the outer one — the write-back
        // then copied the outer with the stale inner pointer (UAF in symfony's
        // DefinitionErrorExceptionPass).
        if ($expr->op === '??=') {
            return new NullCoalesce_($this->markProbe($read), $this->storeToTarget($expr->target, $value), Type::unknown());
        }
        $base = \substr($expr->op, 0, \strlen($expr->op) - 1); // strip '='
        return $this->storeToTarget($expr->target, $this->buildBinop($base, $read, $value));
    }

    /** `$x++` / `++$x` / `$x--` / `--$x` on a plain local. */
    private function lowerIncDec(\Parser\Ast\IncDec $expr): Node
    {
        $this->checkConstWrite($expr->operand);
        $operand = $expr->operand;
        $op = $expr->op === '++' ? '+' : '-';
        if ($operand->kind !== 'Variable') {
            // `$this->p++` / `$a[$k]++` — no plain-local slot. Desugar to
            $h = $this->hoistLvalueExpr($expr);
            if ($h !== null) { return $h; }
            // `target = target ± 1` (a compound assign). A postfix used as a
            // value (statement context is rewritten to prefix by the caller)
            // saves the OLD value in a temp and answers it.
            $read = $this->lowerExpr($operand);
            $store = $this->storeToTarget($operand, $this->buildBinop($op, $read, new IntConst(1, Type::int_())));
            if ($expr->prefix) { return $store; }
            $old = $this->lowerExpr($operand);
            $tmp = '__pi_' . (string)$this->lvCounter;
            $this->lvCounter = $this->lvCounter + 1;
            return new Block([new StoreLocal($tmp, $old, $old->type), $store, new LoadLocal($tmp, $old->type)], $old->type);
        }
        return new IncDec($operand->name, $op, $expr->prefix, Type::int_());
    }

    /** Ternary arms via a typed param (self-host field offsets). */
    private function ternaryThenExpr(\Parser\Ast\Ternary $t): ?\Parser\Ast\Expr { return $t->then; }
    private function ternaryElseExpr(\Parser\Ast\Ternary $t): \Parser\Ast\Expr { return $t->else; }

    private function lowerTernary(\Parser\Ast\Ternary $expr): Node
    {
        // A compile-time condition lowers ONLY the live arm — the dead one must
        // not reach codegen. `$cp = \function_exists('sapi_windows_cp_set')
        // ? sapi_windows_cp_get() : 0;` otherwise emitted a call to a function
        // that exists on no unix target. Same purity argument as lowerBinary.
        $cf = $this->foldGuard($expr->condition);
        if ($cf === self::GUARD_TRUE && $expr->then !== null) { return $this->lowerExprGuarded($expr->then, $this->guardLabel($expr->condition)); }
        if ($cf === self::GUARD_FALSE) { return $this->lowerExpr($expr->else); }
        $cond = $this->lowerExpr($expr->condition);
        $else = $this->lowerExpr($expr->else);
        $type = $cond->type;
        $then = null;
        if ($expr->then !== null) {
            $then = $this->lowerExprGuarded($expr->then, $this->guardLabel($expr->condition));
            $type = $then->type;
        }
        return $this->sourceTernary(new Ternary($cond, $then, $else, $type));
    }

    /** A choice the front end spelled itself is no source ternary ({@see Ternary::$source}). */
    private function desugaredChoice(Node $n): Node
    {
        if ($n instanceof Ternary) { $n->source = false; }
        return $n;
    }

    private function sourceTernary(Ternary $t): Ternary
    {
        $t->source = true;
        return $t;
    }

    /**
     * `$a ?? $b`. Routed through a NullCoalesce-typed param: reading
     * `->left` / `->right` off a base-`Expr` receiver resolves the wrong
     * offset in self-host (BinaryOp's `left` sits one slot later, after its
     * `op`), so a typed receiver is required for correct field offsets.
     */
    private function lowerNullCoalesce(\Parser\Ast\NullCoalesce $e): Node
    {
        // NOTE: `$a->b->c ?? $d` should suppress a null-deref of the `$a->b`
        // intermediate (PHP treats it as null → the default). Lowering the left
        // as a null-safe chain works for user code but REGRESSED the self-host
        // (the compiler's own `??` chains over erased types crash Stage-2 emit),
        // so it stays a bare read for now — use `$a->b?->c ?? $d` explicitly.
        // A property read off a CALL result (`f()->p ?? $d`) answers the default when the
        // call returns null; plain-variable receivers keep the bare read (see the note above).
        $left = $e->left;
        if ($left instanceof \Parser\Ast\PropertyAccess && !$left->nullsafe
            && ($left->object instanceof \Parser\Ast\CallExpr || $left->object instanceof \Parser\Ast\MethodCallExpr
                || $left->object instanceof \Parser\Ast\StaticCall)) {
            return new NullCoalesce_($this->lowerNullsafeProp($left), $this->lowerExpr($e->right), Type::unknown());
        }
        // A plain local that is null: the default, without touching the probe path of the read
        // (an uninitialized typed property still answers the default through it).
        if ($left instanceof \Parser\Ast\PropertyAccess && !$left->nullsafe
            && $left->object instanceof \Parser\Ast\Variable && $left->object->name !== 'this') {
            $recv = $this->lowerExpr($left->object);
            return $this->sourceTernary(new Ternary(
                new Cmp($recv, new NullConst(Type::null_()), '==='),
                $this->lowerExpr($e->right),
                new NullCoalesce_($this->markProbe($this->lowerExpr($left)), $this->lowerExpr($e->right), Type::unknown()),
                Type::unknown(),
                true,
            ));
        }
        $elemProp = $e->left->kind === 'PropertyAccess' ? $this->coalesceElementProp($e->left) : null;
        return new NullCoalesce_(
            $elemProp ?? $this->markProbe($this->lowerExpr($e->left)),
            $this->lowerExpr($e->right),
            Type::unknown(),
        );
    }

    /** `$map[$k]->p ?? $d`: a missing element is null, and `??` of anything behind a null is the default. */
    private function coalesceElementProp(\Parser\Ast\PropertyAccess $pa): ?Node
    {
        if ($pa->object->kind !== 'ArrayAccess') { return null; }
        // The inner `??` is the presence test: a missing key's probe word is not a null value.
        $elem = new NullCoalesce_(
            $this->markProbe($this->lowerExpr($pa->object)), new NullConst(Type::null_()), Type::unknown());
        return $this->nullsafeRead($elem, $pa->property);
    }

    /**
     * The subject of `isset` / `empty` / `??` is a key PROBE ({@see
     * ArrayAccess_::$probe}) — every element read down its base spine, since
     * php answers `$a['x']['y'] ?? $d` and `isset($a['x']->p)` silently
     * when the OUTER key is the missing one too.
     */
    private function markProbe(Node $n, bool $throughDyn = false): Node
    {
        $b = $n;
        while (true) {
            if ($b->kind === Node::KIND_ARRAY_ACCESS) { $b->probe = true; $b = $b->array; continue; }
            if ($b->kind === Node::KIND_PROPERTY_ACCESS) { $b = $b->object; continue; }
            // `isset($objs[5]->$k)`: the element behind a dynamic name is probed too.
            // Only for isset(), which guards the null element; `??` reads it directly.
            if ($throughDyn && $b->kind === Node::KIND_DYN_PROP) { $b = self::asDynPropNode($b)->object; continue; }
            break;
        }
        return $n;
    }

    /**
     * `$x instanceof C`. Typed receiver for correct field offsets in
     * self-host: `operand` sits at a different slot on UnaryOp / Cast
     * (after their leading `op` / `cast`), so a base-`Expr` read picks the
     * wrong offset and faults. See {@see lowerNullCoalesce}.
     */
    private function lowerInstanceof(\Parser\Ast\InstanceofExpr $e): Node
    {
        // `instanceof self|static|parent` names a class the way `new self` does.
        // Left literal, the test compared against a class called "self", and the
        // narrowing it drives typed the operand `obj<self>` — so symfony Finder's
        // `if ($children instanceof self) { $children->rootPath = …; }` wrote
        // into no slot, and every nested path doubled its directory.
        $low = \strtolower($e->class);
        $cls = ($low === 'self' || $low === 'static' || $low === 'parent')
            ? $this->resolveStaticClass($e->class)
            : \ltrim($e->class, '\\');
        $this->noteClassRef($cls, $e->span, 'soft');
        return new Instanceof_($this->lowerExpr($e->operand), $cls);
    }

    /**
     * php normalises a canonical numeric-string ARRAY KEY to an int key
     * (`$a["42"]` IS `$a[42]`, `["0"=>x]` builds an int-keyed array). Fold a
     * matching string LITERAL key to an IntConst here at lowering, so the STATIC
     * key type follows and every downstream dispatch — get/set int-vs-str,
     * foreach's raw-vs-tagged key reader, var_dump — takes the int path for
     * free. Doing it at runtime instead is unsound: the read side picks
     * raw-vs-tagged from the DECLARED key type, not the stored entry kind.
     *
     * The rule is exactly `(string)(int)$s === $s`, which rejects "01", "-0",
     * "+1", " 1", "1 ", "1.0", "1e2", "" and — via the cast's saturation at the
     * int64 boundary — any out-of-range digit run (all of which php keeps as
     * string keys). Only a LITERAL is folded; a dynamic `$a[$k]` key is a
     * separate (deferred) int|string-key-typing problem.
     */
    private function foldNumericKey(?Node $k): ?Node
    {
        if ($k instanceof NullConst) { $k->asKey = true; return $k; }
        if (!($k instanceof StringConst)) { return $k; }
        $s = $k->value;
        if ($s === '' || (string)(int)$s !== $s) { return $k; }
        return new IntConst((int)$s, Type::int_(), true);
    }

    private function lowerArrayLit(\Parser\Ast\ArrayLit $expr): ArrayLit
    {
        $elems = [];
        foreach ($expr->elements as $el) {
            // `[&$a, …]` — the element IS a reference. It lowers to a RefCell_,
            // whose value is a cell tagged REF pointing at the reference's box;
            // the array then holds a self-describing reference rather than a
            // copy. See docs/design/reference-cells.md.
            //
            // What is NOT yet covered still REFUSES, and refuses by naming its
            // site. Lowering sees one statement list flattened across every file
            // of the build, so a refusal that says only what is unsupported
            // leaves the reader grepping a whole vendor tree for a construct
            // that spans lines — which is exactly how long it took to find the
            // second one of these. Building it by value instead would compile,
            // run, and be silently wrong: symfony/polyfill-deepclone's
            // `$refsPool[] = [&$refs[$k], $value, &$value]` is an alias pool that
            // is written back through, so a copy loses every write.
            if ($el->byRef) {
                $src = $el->value;
                $sk = $src->kind;
                // A STATIC property is deliberately NOT here yet. Its address is
                // fine — `$r = &C::$s` has worked since the static-prop arm of
                // lowerRefAssign — but a STORABLE reference also needs the slot
                // RETYPED to a cell, and {@see \Compile\Mir\Passes\InferScans::
                // scanRefCellProps} only promotes an instance property. Enabled
                // without that, `[&Reg::$name]` compiled, ran, and printed a
                // denormal: the global kept a raw word while the element decoded
                // by tag. Refusing is the honest answer until the promotion
                // covers it.
                // An ELEMENT source (`[&$refs[$k], …]`, the deepclone witness) is
                // promoted to a boxed reference by the emitter, which REFUSES a
                // raw-elemented array itself ({@see EmitLlvmObjects::elemRefBoxAddr}).
                $ok = \Compile\Debug::$refCells
                    && ($sk === 'Variable' || $sk === 'PropertyAccess' || $sk === 'ArrayAccess');
                if (!$ok) {
                    $m = 'unsupported: an array literal can bind a VARIABLE, a PROPERTY or an '
                        . 'ELEMENT by reference (`[&$a, &$this->p, &$a[$k], …]`), and nothing else yet. This '
                        . 'element would receive a copy, not an alias, so every write '
                        . 'through it would be lost.';
                    $elems[] = new ArrayElement_(null,
                        $this->lowerFail('lower.unsupported', $m, $expr->span, $m . ' at ' . $this->spanWhere($expr->span)));
                    continue;
                }
                $lv = $this->lowerExpr($src);
                $this->module->hasRefCells = true;
                $k = $el->key === null ? null : $this->foldNumericKey($this->lowerExpr($el->key));
                $elems[] = new ArrayElement_($k, new \Compile\Mir\RefCell_($lv, Type::cell()));
                continue;
            }
            $k = $el->key === null ? null : $this->foldNumericKey($this->lowerExpr($el->key));
            if ($el->value->kind === 'Spread') {
                $inner = $this->lowerExpr($el->value->value);
                $elems[] = new ArrayElement_(null, new Spread_($inner, Type::unknown()));
                continue;
            }
            $v = $this->lowerExpr($el->value);
            $elems[] = new ArrayElement_($k, $v);
        }
        return new ArrayLit($elems, Type::unknown());
    }

    private function lowerArrayAccess(\Parser\Ast\ArrayAccess $expr): Node
    {
        $g = $this->lowerGlobalsRead($expr);
        if ($g !== null) { return $g; }
        $arr = $this->lowerExpr($expr->array);
        $idx = $expr->index === null
            ? new NullConst(Type::null_())
            : $this->foldNumericKey($this->lowerExpr($expr->index));
        $aa = new ArrayAccess_($arr, $idx, Type::unknown());
        $aa->missThrows = $this->silenceDepth === 0;
        return $aa;
    }

    /**
     * `new $cls(args)` — the class is a runtime value, so nothing can be resolved
     * here: no ctor params to default-fill, no concrete result type. The emitter
     * matches the name against the module's classes; the RESULT is typed `unknown`,
     * which routes property reads through the runtime class_id dispatch (the same
     * path an unknown-receiver `->prop` already takes). A `class-string<T>` call
     * site refines it back to a concrete type.
     */
    private function lowerNewDynExpr(\Parser\Ast\NewDynExpr $expr): NewDynObj
    {
        $named = false;
        foreach ($expr->args as $a) { if ($a instanceof \Parser\Ast\NamedArg) { $named = true; } }
        if ($named) {
            // `new $c(1, b: 7)` → `new $c(...[1, 'b' => 7])`: both backends bind an unpacked array's string keys by
            // each candidate constructor's parameter names (php's "Unknown named parameter" for none); any class is a
            // candidate, so the result is a cell
            $ndo = new NewDynObj($this->lowerExpr($expr->classExpr),
                [$this->lowerExpr($this->foldSpreadNamed($expr->args, $expr->span, true)[0])], Type::cell());
            $ndo->srcArgc = 1;
            return $ndo;
        }
        $args = [];
        foreach ($expr->args as $a) { $args[] = $this->lowerExpr($a); }
        $argc = \count($args);
        // The result is one of the classes whose constructor takes this many
        // arguments — exactly the set the emitter will compare the name against.
        // Typing it as their UNION (rather than `unknown`) is what makes a method
        // call on the result resolve: the union dispatches on the runtime class_id
        // and its return type comes from the atoms. An `unknown` receiver resolves
        // nothing, so `$obj->speak()` rendered its string result as a raw pointer.
        // Two candidate sets: EXACT arity (total === argc — the historical set) and
        // the RELAXED set that also accepts a defaulted / variadic constructor
        // (required <= argc, argc <= total or variadic). The exact set keeps its
        // precise obj / union type (byte-identical to before — no regression). When
        // relaxation brings in MORE classes (a `new $cls()` that relies on ctor
        // defaults), the candidate set is broad and its members' prop/method reprs
        // may disagree, so the result is a plain CELL: reads/stores route through
        // the already-boxing cell primitives (emitCellPropertyRead /
        // emitCellStoreProperty) and method calls through the class_id dispatch,
        // all keyed on the object's runtime class_id. A wide UNION would instead
        // erase to `unknown` (raw pointer reads) — the broad-union soundness root.
        $exactArms = [];
        $relaxed = [];
        foreach ($this->classTable as $name => $cd) {
            // A `#[TypeDef]` is not a candidate for a DYNAMIC `new $cls(…)`: the
            // class has no runtime form to select, and obj<U8> would be a pointer
            // to nothing. A TypeDef is constructed only where its name is written.
            if ($this->isTypeDef($name)) { continue; }
            $params = $this->resolveMethodParams($name, '__construct');
            $total = $params === null ? 0 : \count($params);
            $required = 0;
            $variadic = false;
            if ($params !== null) {
                foreach ($params as $p) {
                    if ($p->variadic) { $variadic = true; continue; }
                    if ($p->default === null) { $required = $required + 1; }
                }
            }
            if ($total === $argc) { $exactArms[] = Type::obj($name); }
            if ($argc >= $required && ($variadic || $argc <= $total)) { $relaxed[] = $name; }
        }
        if (\count($relaxed) > \count($exactArms)) {
            // Broad (defaulted-ctor) case → boxed object, runtime class_id dispatch.
            $t = \count($relaxed) === 1 ? Type::obj($relaxed[0]) : Type::cell();
            $ndo = new NewDynObj($this->lowerExpr($expr->classExpr), $args, $t);
            $ndo->srcArgc = \count($expr->args);
            return $ndo;
        }
        $t = Type::unknown();
        if (\count($exactArms) === 1) { $t = $exactArms[0]; }
        elseif (\count($exactArms) > 1) { $t = Type::union($exactArms); }
        $ndo = new NewDynObj($this->lowerExpr($expr->classExpr), $args, $t);
        // What the SOURCE wrote, before the emitter's default-pad widens the
        // list — the func-args channel ({@see EmitLlvmObjects::emitNewDynObj}).
        $ndo->srcArgc = \count($expr->args);
        return $ndo;
    }

    /**
     * `\Ffi\Ptr` as a user program sees it: no class is linked, a Ptr IS its
     * address (an i64). Its constructor and `null()` lower to `int_to_ptr`; the
     * members are emitted inline ({@see EmitLlvmObjects::emitPtrMember}). False
     * when the tree declares the class itself (the compiler's own build).
     */
    private function ptrIntrinsicClass(string $class): bool
    {
        $c = \ltrim($class, '\\');
        return \strtolower($c) === 'ffi\\ptr' && !isset($this->classTable[$c]) && !isset($this->classDecls[$c]);
    }

    private function lowerNewExpr(\Parser\Ast\NewExpr $expr): Node
    {
        // `new self` / `new static` / `new parent` → concrete class.
        $cls = $this->resolveStaticClass($expr->class);
        $this->noteClassRef($cls, $expr->span);
        $den = $this->newAccessError($cls);
        if ($den !== '') { return $this->throwErrorExpr($den); }
        // A Ptr is its address at run time ({@see ptrIntrinsicClass}): `new Ptr($a)` IS int_to_ptr($a).
        if ($this->ptrIntrinsicClass($cls) && \count($expr->args) === 1) {
            return new Call('int_to_ptr', [$this->lowerExpr($expr->args[0])], Type::obj('Ffi\\Ptr'));
        }
        $params = $this->resolveMethodParams($cls, '__construct');
        if ($params !== null) {
            $args = $this->defaultFillArgs($params, $expr->args, $this->resolveMethodDeclClass($cls, '__construct'));
        } else {
            $args = [];
            foreach ($expr->args as $a) { $args[] = $this->lowerExpr($a); }
        }
        // `new U8(x)` allocates NOTHING — there is no runtime form for a NewObj to
        // point at. A TypeDef's constructor is Zend-only glue; the compiler never
        // lowers it. What `new` means here is decided by the class's shape:
        //
        //   - a NORMALISER (`__invoke(T $raw): T`) → the `new` IS that call. The
        //     validation / sanitisation runs exactly once, here, and the type then
        //     carries the proof: no later use re-checks anything.
        //   - a promoted `public readonly T $value` and nothing else → the value IS
        //     the argument. Not even a call: `new U8(7)` emits the literal 7.
        if ($this->isTypeDef($cls)) {
            if ($expr->args === []) {
                $this->typeDefError($cls, 'constructed with no argument — a value type needs its value');
            }
            $tdValue = new Call(
                \ltrim($cls, '\\') . '____invoke',
                $args,
                $this->typeDefCarrier($cls),
            );
            // A narrow repr is enforced on the value, once, here ({@see typeDefRangeFn}).
            if ($this->typeDefIsNarrow($cls)) {
                return new Call(\ltrim($cls, '\\') . '____range', [$tdValue], $this->typeDefCarrier($cls));
            }
            return $tdValue;
        }
        $no = new NewObj($cls, $args, Type::obj($cls));
        $no->srcArgc = \count($expr->args);
        return $no;
    }

    /**
     * Resolve a method's declared parameters (walking ancestors), or null
     * when the class/method is unknown. Used to default-fill ctor/method
     * call args so the callee never reads uninitialized param slots.
     * @return \Parser\Ast\Param[]|null
     */
    /**
     * Resolve a variadic method signature by NAME across all classes, for
     * packing a variable-receiver call whose class isn't known until InferTypes.
     * Returns the params of a class declaring `$method` with a trailing variadic
     * — but only when EVERY class declaring `$method` agrees (all variadic, same
     * fixed arity). A single non-variadic same-name method → null (ambiguous
     * packing, defer): never mis-pack a non-variadic call. Common consistent
     * variadic method names pack correctly; rare collisions safely defer.
     * @return \Parser\Ast\Param[]|null
     */
    private function variadicMethodParams(string $method): ?array
    {
        if (!$this->variadicIdxBuilt) { $this->buildVariadicIdx(); }
        return $this->variadicIdx[$method] ?? null;
    }

    /** @var array<string, \Parser\Ast\Param[]|null> method name → the agreed variadic params, null when declarations disagree */
    private array $variadicIdx = [];
    private bool $variadicIdxBuilt = false;

    /**
     * One pass over every declared method instead of one per distinct name asked:
     * the answer per name is the rule {@see variadicMethodParams} states.
     */
    private function buildVariadicIdx(): void
    {
        $this->variadicIdxBuilt = true;
        $this->variadicIdx = [];
        /** @var array<string, bool> $bad */
        $bad = [];
        // Trait bodies count too: a trait's `call()` reaches every user class by
        // `use`, so a non-variadic one disagrees with an unrelated variadic
        // `call()` (symfony ErrorHandler::call(callable, ...)) and must defer.
        $decls = \array_values($this->classDecls);
        foreach ($this->traitTable as $td) { $decls[] = $td; }
        foreach ($decls as $cd) {
            foreach ($this->classDeclMethods($cd) as $m) {
                $name = $this->methodDeclName($m);
                if (isset($bad[$name])) { continue; }
                $mp = $this->methodDeclParams($m);
                $np = \count($mp);
                if ($np === 0 || !$this->paramVariadic($mp[$np - 1])) { $bad[$name] = true; continue; }
                $found = $this->variadicIdx[$name] ?? null;
                if ($found !== null && \count($found) !== $np) { $bad[$name] = true; continue; }
                $this->variadicIdx[$name] = $mp;
            }
        }
        foreach ($bad as $name => $unused) { unset($this->variadicIdx[$name]); }
    }

    /**
     * The static class of a method-call receiver EXPRESSION, when lowering can
     * tell — a `new C(...)` receiver, or a `$x->m(...)` chain whose `m` has a
     * consistent class return type across all classes that declare it. '' when
     * unknown (a bare variable — its type waits on InferTypes). Lets a chained
     * `$r->getMethod('x')->invoke(a, b)` pack its variadic against the ACTUAL
     * ReflectionMethod::invoke rather than the by-name union, which breaks when a
     * same-named variadic method (ReflectionFunction::invoke) disagrees on arity.
     */
    private function receiverClassHint(\Parser\Ast\Expr $obj): string
    {
        if ($obj->kind === 'New') { return \ltrim($obj->class, '\\'); }
        if ($obj->kind === 'MethodCall') {
            // A FLUENT method returns `static` / `self` — the receiver of the
            // next link is the same class as its own receiver, so recurse
            // instead of giving up. Without this, the second and later calls of
            // `$this->addOption(…)->addOption(…)` resolved no params, so their
            // OMITTED arguments were never filled from the defaults: symfony's
            // `mixed $default = null` arrived as raw 0, read back as 0.0, and
            // every VALUE_NONE option threw "Cannot set a default value".
            //
            // Resolved against the INNER RECEIVER's class, not by method name:
            // `addArgument` is fluent on Command and `: void` on
            // InputDefinition, so any name-wide answer is no answer. The static
            // class is right even for `static` — all this decides is which
            // parameter list to pad against, and those are inherited.
            $inner = $this->receiverClassHint($obj->object);
            if ($inner !== '') {
                $rt = $this->methodReturnTypeOn($inner, $obj->method);
                if ($rt !== null) {
                    $low = \strtolower(\ltrim($rt, '\\?'));
                    if ($low === 'self' || $low === 'static') { return $inner; }
                    $cls = \ltrim($rt, '\\?');
                    if (isset($this->classDecls[$cls])) { return $cls; }
                    return '';
                }
            }
            return $this->methodReturnClassByName($obj->method);
        }
        if ($obj->kind === 'Variable') {
            $vn = $this->varName($obj);
            // `$this` is the class being lowered — the commonest fluent root.
            if ($vn === 'this') { return $this->currentLowerClass; }
            return $this->localNewClasses[$vn] ?? '';
        }
        return '';
    }

    /** The declared return type of `$method` as resolved from `$class` (walking
     *  the parent chain, like resolveMethodParams), or null when neither the
     *  class nor an ancestor declares it. */
    private function methodReturnTypeOn(string $class, string $method): ?string
    {
        $c = $class;
        while ($c !== '' && isset($this->classDecls[$c])) {
            $cd = $this->classDecls[$c];
            foreach ($this->classDeclMethods($cd) as $m) {
                if ($this->methodDeclName($m) === $method) {
                    return $this->methodDeclReturnType($m);
                }
            }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        return null;
    }

    /**
     * The class a method NAME returns, if every class declaring it agrees on a
     * single class return type (leading `?` stripped); '' when they disagree, a
     * declaration has no / a non-class return type, or none declares it.
     */
    private function methodReturnClassByName(string $method): string
    {
        if (\array_key_exists($method, $this->methodReturnClassCache)) {
            return $this->methodReturnClassCache[$method];
        }
        $ret = '';
        foreach ($this->classDecls as $cd) {
            foreach ($this->classDeclMethods($cd) as $m) {
                if ($this->methodDeclName($m) !== $method) { continue; }
                $rt = $this->methodDeclReturnType($m);
                if ($rt === null || $rt === '') {
                    return $this->methodReturnClassCache[$method] = '';
                }
                $rt = \ltrim($rt, '\\');
                if ($rt !== '' && $rt[0] === '?') { $rt = \substr($rt, 1); }
                // A scalar / pseudo return type is not a class receiver.
                $low = \strtolower($rt);
                if ($low === 'int' || $low === 'float' || $low === 'string' || $low === 'bool'
                    || $low === 'array' || $low === 'void' || $low === 'mixed'
                    || $low === 'self' || $low === 'static' || $low === 'never') {
                    return $this->methodReturnClassCache[$method] = '';
                }
                if (!isset($this->classDecls[$rt])) {
                    return $this->methodReturnClassCache[$method] = '';
                }
                if ($ret !== '' && $ret !== $rt) {
                    return $this->methodReturnClassCache[$method] = '';
                }
                $ret = $rt;
            }
        }
        return $this->methodReturnClassCache[$method] = $ret;
    }

    /**
     * @return \Parser\Ast\Param[]|null
     */
    private function resolveMethodParams(string $class, string $method): ?array
    {
        $key = $class . "\0" . $method;
        if (\array_key_exists($key, $this->methodParamsCache)) {
            return $this->methodParamsCache[$key];
        }
        $c = $class;
        while ($c !== '' && isset($this->classDecls[$c])) {
            // `$cd` comes from an assoc whose docblock value type isn't
            // propagated self-host, so it's untyped — inline `$cd->methods`
            // / `$cd->extends` (and `$m->name` / `$m->params`) read the wrong
            // field offset (garbage). Route through typed accessors. T5.
            $cd = $this->classDecls[$c];
            foreach ($this->classDeclMethods($cd) as $m) {
                if ($this->methodDeclName($m) === $method) {
                    $params = $this->methodDeclParams($m);
                    $this->methodParamsCache[$key] = $params;
                    return $params;
                }
            }
            // A method the class mixes in from a trait (doctrine's `JoinColumn` takes its promoted
            // constructor from `JoinColumnProperties`): without its signature a named argument is
            // lowered blind and its NAME is lost.
            foreach ($this->usedTraitsFlat($cd) as $tname) {
                $td = $this->traitTable[\ltrim($tname, '\\')] ?? null;
                if ($td === null) { continue; }
                foreach ($this->classDeclMethods($td) as $tm) {
                    if ($this->methodDeclName($tm) === $method) {
                        $tparams = $this->methodDeclParams($tm);
                        $this->methodParamsCache[$key] = $tparams;
                        return $tparams;
                    }
                }
            }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        $this->methodParamsCache[$key] = null;
        return null;
    }

    /**
     * Class that DECLARES `$method` (walking ancestors), or '' if unresolved.
     * The `self`/`parent`/`static` scope for that method's param defaults —
     * a default lowered at the call site must bind `self` to this, not the
     * caller (mirrors {@see resolveMethodParams}'s walk).
     */
    private function resolveMethodDeclClass(string $class, string $method): string
    {
        $key = $class . "\0" . $method;
        if (\array_key_exists($key, $this->methodDeclClassCache)) {
            return $this->methodDeclClassCache[$key];
        }
        $c = $class;
        while ($c !== '' && isset($this->classDecls[$c])) {
            $cd = $this->classDecls[$c];
            foreach ($this->classDeclMethods($cd) as $m) {
                if ($this->methodDeclName($m) === $method) {
                    $this->methodDeclClassCache[$key] = $c;
                    return $c;
                }
            }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        $this->methodDeclClassCache[$key] = '';
        return '';
    }

    /**
     * The element-typed `@return` of the nearest ancestor (parent chain, then interfaces) declaring `$method`
     * with a bare `array` hint: an override `children(): array` keeps the abstract's `@return Node[]`. Only an
     * ancestor of the same namespace: its doc's short names resolve against the current one.
     */
    private function inheritedReturnDoc(\Parser\Ast\ClassDecl $decl, string $method): ?string
    {
        $ns = static fn(string $c): string => \substr(\ltrim($c, '\\'), 0, (int)\strrpos('\\' . \ltrim($c, '\\'), '\\'));
        $own = $ns($decl->name);
        /** @var string[] $work */
        $work = \array_merge($decl->extends, $decl->implements);
        /** @var array<string, bool> $seen */
        $seen = [];
        while ($work !== []) {
            $c = \ltrim((string)\array_shift($work), '\\');
            if (isset($seen[$c]) || !isset($this->classDecls[$c])) { continue; }
            $seen[$c] = true;
            $pd = $this->classDecls[$c];
            if ($ns($pd->name) === $own) {
                foreach ($pd->methods as $pm) {
                    if (\strcasecmp($this->methodDeclName($pm), $method) !== 0) { continue; }
                    if (!$this->isBareArrayHint($pm->returnType)) { return null; }
                    $saved = $this->currentDeclAliases;
                    $this->currentDeclAliases = $pm->useAliases;
                    $doc = $this->docTagType($pm->docComment, '@return', '');
                    $this->currentDeclAliases = $saved;
                    if ($doc !== null && $this->looksLikeArrayElemType($doc)) {
                        // `self[]` names the ancestor that wrote it, not the class that inherits the doc
                        return \preg_replace('/(?<![\\\\\w$])self(?![\w\\\\])/', '\\' . \ltrim($pd->name, '\\'), $doc);
                    }
                    break;
                }
            }
            foreach (\array_merge($pd->extends, $pd->implements) as $x) { $work[] = (string)$x; }
        }
        return null;
    }

    /** A class in the chain uses a trait or extends a class not declared here: its method set is not visible to lowering. */
    private function classChainOpaque(string $class): bool
    {
        $c = $class;
        while ($c !== '') {
            if (!isset($this->classDecls[$c])) { return true; }
            $cd = $this->classDecls[$c];
            if ($this->classDeclUses($cd) !== []) { return true; }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        return false;
    }
    private function lowerPropertyAccess(\Parser\Ast\PropertyAccess $expr): PropertyAccess_
    {
        $obj = $this->lowerExpr($expr->object);
        $this->checkErasedGenericPropRead($obj, $expr->property);
        return new PropertyAccess_($obj, $expr->property, Type::unknown());
    }

    /**
     * Nullsafe `$obj?->prop` — short-circuits to null when the receiver is null
     * (without the guard the property read derefs null+offset → SEGV). Desugar
     * (evaluating `$obj` ONCE via a temp) to `($t = $obj) === null ? null :
     * $t->prop`, mirroring the nullsafe method-call path. NOTE: the null arm
     * renders as the non-null type's zero (int(0), not NULL) — a nullable-type
     * limitation (the result is really `T|null`); correct NULL rendering needs a
     * real nullable/union type (the type-system-v2 epic). The CRASH is fixed.
     */
    private function lowerNullsafeProp(\Parser\Ast\PropertyAccess $expr): Node
    {
        return $this->nullsafeRead($this->lowerExpr($expr->object), $expr->property);
    }

    private function nullsafeRead(Node $obj, string $property): Node
    {
        $tmp = '__ns_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $store = new StoreLocal($tmp, $obj, $obj->type);
        $cond = new Cmp($store, new NullConst(Type::null_()), '===');
        $prop = new PropertyAccess_(new LoadLocal($tmp, $obj->type), $property, Type::unknown());
        return new Ternary($cond, new NullConst(Type::null_()), $prop, Type::unknown(), true);
    }

    /** @var array<string, string> lowercase method name → the one spelling every declaration uses ('' = spellings differ) */
    private array $methodCanon = [];
    private int $methodCanonStamp = -1;
    /** @var array<string, string> lowercase function name → declared spelling */
    private array $fnCanon = [];

    /** Register a function declaration; keeps the case-insensitive index current in O(1). */
    private function declareFn(string $name, \Parser\Ast\FunctionDecl $decl): void
    {
        $this->fnDecls[$name] = $decl;
        $this->fnCanon[\strtolower($name)] = $name;
    }

    /** php resolves method names case-insensitively; the emitter matches them exactly,
     *  so a call site is rewritten to the spelling the declarations use. */
    private function canonMethodName(string $name): string
    {
        $stamp = \count($this->classDecls) + \count($this->traitTable);
        if ($stamp !== $this->methodCanonStamp) {
            $this->methodCanonStamp = $stamp;
            $this->methodCanon = [];
            $all = [];
            foreach ($this->classDecls as $cd0) { $all[] = $cd0; }
            foreach ($this->traitTable as $td0) { $all[] = $td0; }
            foreach ($all as $d0) {
                foreach ($this->classDeclMethods($this->classDeclOf($d0)) as $m) {
                    $mn = $this->methodDeclName($m);
                    $lc = \strtolower($mn);
                    if (!isset($this->methodCanon[$lc])) { $this->methodCanon[$lc] = $mn; }
                    elseif ($this->methodCanon[$lc] !== $mn) { $this->methodCanon[$lc] = ''; }
                }
            }
        }
        $c = $this->methodCanon[\strtolower($name)] ?? '';
        return $c === '' ? $name : $c;
    }

    private function canonFunctionName(string $name): string
    {
        if (isset($this->fnDecls[$name])) { return $name; }
        return $this->fnCanon[\strtolower($name)] ?? $name;
    }

    private function mcNullsafe(\Parser\Ast\MethodCallExpr $m): bool { return $m->nullsafe; }
    private function mcObject(\Parser\Ast\MethodCallExpr $m): \Parser\Ast\Expr { return $m->object; }
    private function paNullsafe(\Parser\Ast\PropertyAccess $p): bool { return $p->nullsafe; }
    private function paObject(\Parser\Ast\PropertyAccess $p): \Parser\Ast\Expr { return $p->object; }

    /** The same call/access with another receiver (and `nullsafe` off when asked). */
    private function withReceiver(\Parser\Ast\Expr $node, \Parser\Ast\Expr $recv, bool $nullsafe): \Parser\Ast\Expr
    {
        if ($node->kind === 'MethodCall') {
            $m = $node;
            return new \Parser\Ast\MethodCallExpr($recv, $this->mcMethod($m), $this->mcArgs($m), $nullsafe, $this->mcSpan($m));
        }
        $p = $node;
        return new \Parser\Ast\PropertyAccess($recv, $this->paProp($p), $nullsafe, $this->paSpan($p));
    }
    private function mcMethod(\Parser\Ast\MethodCallExpr $m): string { return $m->method; }
    /** @return \Parser\Ast\Expr[] */
    private function mcArgs(\Parser\Ast\MethodCallExpr $m): array { return $m->args; }
    private function mcSpan(\Parser\Ast\MethodCallExpr $m): \Parser\Ast\Span { return $m->span; }
    private function paProp(\Parser\Ast\PropertyAccess $p): string { return $p->property; }
    private function paSpan(\Parser\Ast\PropertyAccess $p): \Parser\Ast\Span { return $p->span; }

    /**
     * `$a?->b()->c()`: when `$a` is null php skips the WHOLE rest of the chain. The `?->` desugar
     * covers only its own call, so the outer `->c()` ran on null. For a call/access that is NOT
     * itself nullsafe but sits on a chain holding one, evaluate the deepest nullsafe receiver once
     * and run the chain on it: `($t = $a) === null ? null : $t->b()->c()`. Null = no nullsafe link.
     */
    private function nullsafeChainTail(\Parser\Ast\Expr $expr): ?Node
    {
        /** @var \Parser\Ast\Expr[] $chain */
        $chain = [];
        $cur = $expr;
        while ($cur->kind === 'MethodCall' || $cur->kind === 'PropertyAccess') {
            $chain[] = $cur;
            $cur = $cur->kind === 'MethodCall' ? $this->mcObject($cur) : $this->paObject($cur);
        }
        $k = -1;
        for ($i = 1; $i < \count($chain); $i = $i + 1) {
            $c = $chain[$i];
            $ns = $c->kind === 'MethodCall' ? $this->mcNullsafe($c) : $this->paNullsafe($c);
            if ($ns) { $k = $i; }
        }
        if ($k < 0) { return null; }
        $n = $chain[$k];
        $baseObj = $n->kind === 'MethodCall' ? $this->mcObject($n) : $this->paObject($n);
        $tmp = '__nsc_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $rebuilt = $this->withReceiver($n, \Parser\Ast\Expr::variable($tmp, $n->span), false);
        for ($i = $k - 1; $i >= 0; $i = $i - 1) {
            $c = $chain[$i];
            $cns = $c->kind === 'MethodCall' ? $this->mcNullsafe($c) : $this->paNullsafe($c);
            $rebuilt = $this->withReceiver($c, $rebuilt, $cns);
        }
        $obj = $this->lowerExpr($baseObj);
        $store = new StoreLocal($tmp, $obj, $obj->type);
        $cond = new Cmp($store, new NullConst(Type::null_()), '===');
        return new Ternary($cond, new NullConst(Type::null_()), $this->lowerExpr($rebuilt), Type::unknown());
    }

    /**
     * A method call whose arguments were lowered as written, against no signature ({@see MethodCall_::$argsUnbound}).
     * @param Node[] $args
     */
    private function unboundCall(Node $recv, string $method, array $args): MethodCall_
    {
        $mc = new MethodCall_($recv, $method, $args, Type::unknown());
        $mc->argsUnbound = true;
        $mc->srcArgc = \count($args);
        return $mc;
    }

    private function lowerMethodCall(\Parser\Ast\MethodCallExpr $expr): Node
    {
        if (!$this->mcNullsafe($expr)) {
            $chainTail = $this->nullsafeChainTail($expr);
            if ($chainTail !== null) { return $chainTail; }
        }
        $canon = $this->canonMethodName($expr->method);
        if ($canon !== $expr->method) {
            return $this->lowerMethodCall(new \Parser\Ast\MethodCallExpr($expr->object, $canon, $expr->args, $expr->nullsafe, $expr->span));
        }
        if (\Parser\Ast\Expr::isPartial($expr->args)) { return $this->lowerPartialMethod($expr); }
        // First-class callable `$o->m(...)` → a closure capturing `$o`.
        if (\count($expr->args) === 1 && $expr->args[0]->kind === 'Ellipsis') {
            return $this->synthMethodClosure($this->lowerExpr($expr->object), $expr->method);
        }
        $obj = $this->lowerExpr($expr->object);
        // Nullsafe `$obj?->m(args)` short-circuits to null when the receiver
        // is null — without the guard the callee dereferences a null `$this`
        // (reads field at null+offset → SEGV). Desugar, evaluating `$obj`
        // ONCE via a temp, to `($t = $obj) === null ? null : $t->m(args)`.
        // Args lower positionally (receiver class unknown pre-InferTypes);
        // the emit-time pad fills omitted optionals.
        if ($expr->nullsafe) {
            $tmp = '__ns_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $store = new StoreLocal($tmp, $obj, $obj->type);
            $cond = new Cmp($store, new NullConst(Type::null_()), '===');
            $args = [];
            foreach ($expr->args as $a) { $args[] = $this->lowerExpr($a); }
            $call = $this->unboundCall(new LoadLocal($tmp, $obj->type), $expr->method, $args);
            return new Ternary($cond, new NullConst(Type::null_()), $call, Type::unknown());
        }
        // Default-fill only when the receiver class is statically known
        // (`$this->m()`); a typed receiver's class isn't resolved until
        // InferTypes, so omitted trailing optionals on `$x->m()` are filled
        // later by the emit-time pad in emitMethodCall (emitDefaultArgPad).
        $params = null;
        $mcClass = '';
        if ($expr->object->kind === 'Variable'
            && $expr->object->name === 'this'
            && $this->currentLowerClass !== '') {
            $params = $this->resolveMethodParams($this->currentLowerClass, $expr->method);
            if ($params !== null) { $mcClass = $this->currentLowerClass; }
        }
        // A statically-knowable receiver (a `new C(...)` or a chained
        // `$x->getMethod(...)->` whose return class is unambiguous) packs against
        // the EXACT method — the only correct choice when a same-named variadic
        // method elsewhere disagrees on arity (ReflectionMethod::invoke vs
        // ReflectionFunction::invoke), where the by-name union below defers.
        if ($params === null) {
            $hint = $this->receiverClassHint($expr->object);
            if ($hint !== '') {
                $params = $this->resolveMethodParams($hint, $expr->method);
                if ($params !== null) { $mcClass = $hint; }
            }
        }
        // `$o->m(...$args)` on a receiver typed by its own parameter: the method's by-ref
        // parameters decide how the spread unpacks ({@see lowerRefSpread}).
        // A named argument needs the signature just as much: lowered blind, its NAME is lost
        // (`$record->with(message: …)` on a variadic reached the callee as a positional string).
        if ($params === null && $expr->object->kind === 'Variable') {
            $pc = $this->paramClassHint($this->varName($expr->object));
            if ($pc !== '' && ($this->spreadVariableArg($expr->args) || $this->hasNamedArg($expr->args))) {
                $params = $this->resolveMethodParams($pc, $expr->method);
                if ($params !== null) { $mcClass = $pc; }
            }
        }
        // A variable-receiver variadic call (`$x->m(a,b,c)`) must STILL pack its
        // trailing args into a vec — but the receiver class isn't resolved until
        // InferTypes. Variadic-ness is a property of the method NAME, so resolve
        // a consistent variadic signature across all classes and pack against it
        // (default-arg padding for non-variadic methods still defers to emit).
        // `$o->undeclared(...)` on a statically known class whose `__call` takes it: the arguments
        // reach `$arguments` as written, never packed against some other class's variadic of that name.
        $magicHint = '';
        if ($params === null) {
            $mh = $this->receiverClassHint($expr->object);
            if ($mh !== '' && $this->resolveMethodDeclClass($mh, $expr->method) === ''
                && !$this->classChainOpaque($mh)
                && $this->resolveMethodDeclClass($mh, '__call') !== '') { $magicHint = $mh; }
        }
        $byName = false;
        if ($params === null && $magicHint === '') {
            $params = $this->variadicMethodParams($expr->method);
            $byName = $params !== null;
        }
        $argsUnbound = false;
        if ($params !== null) {
            $selfCls = $mcClass !== '' ? $this->resolveMethodDeclClass($mcClass, $expr->method) : '';
            $args = $this->defaultFillArgs($params, $expr->args, $selfCls);
        } else {
            $argsUnbound = $magicHint === '';
            $args = [];
            // A receiver whose class is only known after inference (`?C`, an untyped value): its
            // parameter NAMES are not known here either, so the named arguments ride one string-keyed
            // spread and each candidate binds them to its own parameters at emit
            // ({@see EmitLlvmCalls::emitSpreadFill}). Lowered by value they bound by position.
            $named = false;
            foreach ($expr->args as $a) { if ($a->kind === 'NamedArg') { $named = true; } }
            if ($named && $magicHint === '') {
                foreach ($this->foldSpreadNamed($expr->args, $expr->span, true) as $a) {
                    $args[] = $this->lowerExpr($a);
                }
                $mcn = new MethodCall_($obj, $expr->method, $args, Type::unknown());
                $mcn->srcArgc = \count($args);
                return $mcn;
            }
            foreach ($expr->args as $a) {
                $args[] = $this->lowerExpr($a);
            }
            // `$o->undeclared(1, b: 2)` on a class whose `__call` takes it: the named
            // arguments reach `$arguments` under their names, after the positional ones.
            if ($magicHint !== '') {
                $els = [];
                foreach ($expr->args as $i => $a) {
                    $key = $a->kind === 'NamedArg' ? new StringConst($this->namedArgName($a), Type::string_()) : null;
                    $els[] = new ArrayElement_($key, $args[$i]);
                }
                return new MethodCall_($obj, '__call', [
                    new StringConst($expr->method, Type::string_()),
                    new ArrayLit($els, Type::unknown()),
                ], Type::unknown());
            }
        }
        // php lets a STATIC method be reached through `->`, and it passes NO
        // receiver. Lowered as an ordinary method call it got one anyway, so
        // every argument shifted a place: the first parameter read the object
        // pointer and the last read past the frame — silently, with no warning
        // and no link error, because the ABI is uniformly i64.
        //
        // Only for a receiver whose class is statically known AND is `$this`:
        // any other receiver expression must still be EVALUATED for its side
        // effects, which a StaticCall_ has nowhere to put.
        $thisCls = ($expr->object->kind === 'Variable' && $expr->object->name === 'this')
            ? $this->currentLowerClass : '';
        if ($thisCls !== '' && $this->methodIsStatic($thisCls, $expr->method)) {
            $this->readStaticScope = true;
            $scope = $this->currentStaticClass !== ''
                ? $this->currentStaticClass : $this->currentLowerClass;
            $decl = $this->resolveMethodDeclClass($thisCls, $expr->method);
            return new StaticCall_($decl !== '' ? $decl : $thisCls,
                $expr->method, $args, Type::unknown(), $scope);
        }
        if (\strtolower($expr->method) === 'bindto' || \strtolower($expr->method) === 'call') { $this->module->closureRebinds = true; }
        $mc = new MethodCall_($obj, $expr->method, $args, Type::unknown());
        $mc->argsUnbound = $argsUnbound;
        $mc->srcArgc = \count($expr->args);
        if ($params !== null && $params !== [] && ($byName || $this->paramVariadic($params[\count($params) - 1]))) {
            $mc->packedFixed = \min(\count($params) - 1, \count($expr->args));
        }
        return $mc;
    }

    /** `$child` is `$anc` or extends it (the parent chain of declared classes). */
    private function lowerClassIsA(string $child, string $anc): bool
    {
        $c = $child;
        for ($depth = 0; $c !== '' && $depth < 64; $depth = $depth + 1) {
            if (\strcasecmp($c, $anc) === 0) { return true; }
            $cd = $this->classTable[$c] ?? null;
            if ($cd === null) { return false; }
            $c = (string)($cd->parent ?? '');
        }
        return false;
    }

    /** Whether the lexical scope may NOT touch a `$vis` member declared in `$owner`.
     *  False where the scope is not knowable: a closure (rebindable), built-in code, or
     *  a `__mc_*` function the compiler synthesises (reflection and trampolines reach any member). */
    private function lowerAccessDenied(string $vis, string $owner): bool
    {
        if ($vis === 'public' || $vis === '' || $owner === '') { return false; }
        if ($this->lowerClosureDepth > 0 || $this->lowerInPrelude) { return false; }
        if (\strncmp($this->currentLowerFn, '__mc_', 5) === 0) { return false; }
        $s = $this->currentLowerClass;
        if ($s !== '' && isset($this->classTable[$s]) && $this->classTable[$s]->isPreludeClass) { return false; }
        if ($vis === 'private') { return \strcasecmp($s, $owner) !== 0; }
        return $s === '' || !($this->lowerClassIsA($s, $owner) || $this->lowerClassIsA($owner, $s));
    }

    private function lowerScopeLabel(): string
    {
        return $this->currentLowerClass === '' ? 'global scope' : 'scope ' . $this->currentLowerClass;
    }

    /** php's message for `Class::$prop` read or written from a scope that may not, '' when allowed. */
    private function staticPropAccessError(string $rawClass, string $rawName): string
    {
        $cls = \ltrim($this->resolveStaticClass($rawClass), '\\');
        $pn = $rawName;
        if (\strlen($pn) > 0 && $pn[0] === '$') { $pn = \substr($pn, 1); }
        $dc = $this->staticPropDeclClass($cls, $pn);
        $cd = $dc === '' ? null : ($this->classTable[$dc] ?? null);
        $pm = $cd === null ? null : ($cd->propertyMeta[$pn] ?? null);
        if ($pm === null || !$this->lowerAccessDenied($pm->visibility, $pm->declaringClass)) { return ''; }
        return 'Cannot access ' . $pm->visibility . ' property ' . $cls . '::$' . $pn;
    }

    /** php's message for `Class::CONST` from a scope that may not read it, '' when allowed. */
    private function classConstAccessError(string $cname, string $name): string
    {
        $owner = $this->findClassConstOwner(\ltrim($cname, '\\'), $name);
        $od = $owner === '' ? null : ($this->classDecls[$owner] ?? null);
        if ($od === null) { return ''; }
        foreach ($od->consts as $const) {
            if ($const->name !== $name) { continue; }
            if (!$this->lowerAccessDenied($const->visibility, $owner)) { return ''; }
            return 'Cannot access ' . $const->visibility . ' constant ' . \ltrim($cname, '\\') . '::' . $name;
        }
        return '';
    }

    /** php's message for `C::m()` that is out of reach or names an instance method with no `$this` to give it; '__callStatic' when the class's magic takes the denied call instead. */
    private function staticCallAccessError(string $class, string $method, bool $hasThis): string
    {
        $cd = $this->classTable[\ltrim($class, '\\')] ?? null;
        $mm = $cd === null ? null : ($cd->methodMeta[$method] ?? null);
        if ($mm === null) { return ''; }
        if ($this->lowerAccessDenied($mm->visibility, $mm->declaringClass)) {
            if (isset($cd->methodMeta['__callStatic'])) { return '__callStatic'; }
            return 'Call to ' . $mm->visibility . ' method ' . $mm->declaringClass . '::' . $method
                . '() from ' . $this->lowerScopeLabel();
        }
        if (!$mm->isStatic && !$hasThis && !$mm->isAbstract
            && ($this->lowerClosureDepth === 0 || $this->lowerInStaticClosure) && !$this->lowerInPrelude) {
            return 'Non-static method ' . $mm->declaringClass . '::' . $method . '() cannot be called statically';
        }
        return '';
    }

    /** php's message for `new C` when its constructor is out of reach, '' when allowed. */
    private function newAccessError(string $cls): string
    {
        $cd = $this->classTable[\ltrim($cls, '\\')] ?? null;
        $mm = $cd === null ? null : ($cd->methodMeta['__construct'] ?? null);
        if ($mm === null || !$this->lowerAccessDenied($mm->visibility, $mm->declaringClass)) { return ''; }
        return 'Call to ' . $mm->visibility . ' ' . $mm->declaringClass . '::__construct() from ' . $this->lowerScopeLabel();
    }

    private function lowerStaticCall(\Parser\Ast\StaticCall $expr): Node
    {
        $canon = $this->canonMethodName($expr->method);
        if ($canon !== $expr->method) {
            return $this->lowerStaticCall(new \Parser\Ast\StaticCall($expr->class, $canon, $expr->args, $expr->span));
        }
        if (\Parser\Ast\Expr::isPartial($expr->args)) { return $this->lowerPartialStatic($expr); }
        $class = $expr->class;
        $low = \strtolower($class);
        $forward = $this->forwardNext;
        $this->forwardNext = false;
        // Dispatch target vs. late-static scope. `static::` dispatches to the
        // called class; `self::`/`parent::` dispatch lexically but FORWARD the
        // called class so a downstream `static::` stays bound to it; an
        // explicit `C::` resets the scope to C (non-forwarding).
        $scope = $this->currentStaticClass !== ''
            ? $this->currentStaticClass : $this->currentLowerClass;
        if ($low === 'static') {
            $class = $scope;
            $this->sawStaticUse = true;
        } elseif ($low === 'self') {
            $class = $this->currentLowerClass;
        } elseif ($low === 'parent') {
            $cd = $this->classTable[$this->currentLowerClass] ?? null;
            $class = $cd !== null ? $cd->parent : $this->currentLowerClass;
            // From ANY method of the class, not only the override itself: Carbon's `instance()` calls
            // `parent::createFromFormat()` while its own `createFromFormat` is a different body, and
            // the parent body still runs with `static` bound to the subclass.
            $this->forwardsToParent[$this->currentLowerClass . '::' . \strtolower($expr->method)] = true;
        } elseif (!$forward) {
            $scope = \ltrim($class, '\\');
        }
        // `Ptr::null()` — see {@see ptrIntrinsicClass}.
        if ($this->ptrIntrinsicClass($class) && \strtolower($expr->method) === 'null' && $expr->args === []) {
            return new Call('int_to_ptr', [new IntConst(0, Type::int_())], Type::obj('Ffi\\Ptr'));
        }
        // `Closure::fromCallable($c)` → the same closure a first-class callable
        // builds. A string / `C::m` / `[$o,"m"]` literal reuses coerceCallableArg;
        // a value already a closure passes through.
        if (\strtolower(\ltrim($class, '\\')) === 'closure' && $expr->method === 'fromCallable'
            && \count($expr->args) === 1) {
            $conv = $this->coerceCallableArg(Type::closure(), $expr->args[0]);
            if ($conv !== null) { return $conv; }
            $fake = $this->fromCallableArrayLit($expr->args[0]);
            if ($fake !== null) { return $fake; }
            // A RUNTIME callable (an array or a name in an erased slot) passed
            // through stayed an array: `instanceof \Closure` and is_callable of a
            // protected `[$this, 'm']` answered false outside its class (symfony
            // LazyString over `container.getenv`). `__mc_closure_from` wraps it
            // unless it already is one ({@see closureFromSource}).
            $this->needsClosureFrom = true;
            return new \Compile\Mir\Call('__mc_closure_from', [$this->lowerExpr($expr->args[0])], Type::closure());
        }
        // First-class callable `C::m(...)` → a 0-capture closure forwarding to
        // the static method (scope preserved for late static binding).
        if (\count($expr->args) === 1 && $expr->args[0]->kind === 'Ellipsis') {
            return $this->synthStaticClosure($class, $expr->method, $scope);
        }
        // A self/parent/static call to an INSTANCE method (e.g.
        // `parent::__construct(...)`) is dispatched against the current
        // object — the callee has `$this` as param 0, so pass it. A genuine
        // static method has no `$this` param and must not get one.
        // A method NOTHING declares is php's runtime Error, raised where the
        // call is reached — not a link failure. symfony/clock reads
        // `static::getLastErrors()`, which php's DateTimeImmutable has and ours
        // does not, inside a throw expression that only runs on a parse failure.
        // …and a call whose RECEIVER CLASS is declared nowhere is php's other
        // runtime Error, one step earlier: `Class "X" not found`. Same rule the
        // class-CONSTANT fallthrough already applies, and the same message split
        // {@see LowerExprs} makes — a known class with an unknown member reads
        // differently from a class that is not there at all.
        //
        // This is what ext-only code looks like from inside a closed world:
        // symfony/var-dumper's FFICaster calls `\FFI::cdef(...)` in a branch that
        // can only run when an FFI\CData exists, which without ext-ffi it never
        // does. Emitting the call anyway put an undefined symbol in the module
        // and clang refused the whole build — strictly stricter than php, which
        // runs the file happily and only raises if the branch is REACHED.
        if ($this->staticClassAbsent($class, $expr->method)) {
            $this->noteUndefined('undefined.class', $class, $expr->span);
            return $this->throwErrorExpr('Class "' . $class . '" not found');
        }
        if ($this->staticCallUnresolvable($class, $expr->method)) {
            return $this->throwErrorExpr(
                'Call to undefined method ' . $class . '::' . $expr->method . '()');
        }
        $args = [];
        $isSelfish = $low === 'self' || $low === 'parent' || $low === 'static';
        // A forwarding call (`self::`/`parent::`/`static::`) propagates the
        // late-static scope to the callee, so the enclosing method must be
        // specialised per descendant too — else `parent::m()` reaching an LSB
        // ancestor binds `static` to the lexical class, not the called one.
        if ($isSelfish) { $this->sawStaticUse = true; $this->readStaticScope = true; }
        // ⚠ `methodIsStatic` answers FALSE for a method it cannot resolve, on
        // purpose — an unresolved `parent::m()` should still receive `$this`.
        // That default is only sound where a `$this` EXISTS. Inside a static
        // method it forwarded a local the frame never had, and MIR.verify
        // rejected the program: `static::getLastErrors()` in symfony/clock's
        // DatePoint (php declares it; our DateTimeImmutable does not) stopped
        // tier 2 with `dangling local $this`. Three lines reproduce it —
        // `class B { static function f() { return static::nope(); } }`.
        // An instance method of the current class or an ANCESTOR named outright
        // (`AbstractDumper::__construct(…)` inside HtmlDumper, skipping
        // CliDumper's) is an instance call too: php hands it `$this`.
        $namesOwnLine = !$isSelfish && $this->currentLowerClass !== ''
            && $this->lowerClassIsA($this->currentLowerClass, \ltrim($class, '\\'));
        $den = $this->staticCallAccessError($class, $expr->method, ($isSelfish || $namesOwnLine) && $this->currentLowerFnHasThis);
        if ($den === '__callStatic') {
            $elems = [];
            foreach ($expr->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $this->lowerExpr($a)); }
            $packed = new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell()));
            $magic = new StaticCall_($class, '__callStatic', [new StringConst($expr->method, Type::string_()), $packed], Type::unknown(), $scope);
            $magic->srcArgc = 2;
            return $magic;
        }
        if ($den !== '') { return $this->throwErrorExpr($den); }
        if (($isSelfish || $namesOwnLine) && $this->currentLowerFnHasThis
            && !$this->methodIsStatic($class, $expr->method)) {
            $args[] = new LoadLocal('this', Type::obj($this->currentLowerClass));
        }
        // `Closure::bind($fn, $obj, Scope::class)` — the third argument is what
        // `self::` and `$this->` MEAN inside `$fn`. php resolves both against
        // the BOUND SCOPE, not against the class the closure was written in,
        // and that is the entire reason the idiom exists: it reaches another
        // class's private members. symfony/http-foundation's RequestStack:
        //
        //     \Closure::bind(static fn () => self::$formats = null, null, Request::class)
        //
        // `self::$formats` is Request's. Lowering read `self` from the LEXICAL
        // class (RequestStack, which has no such static), staticPropRef came
        // back null, and the whole program was refused with "unsupported assign
        // target kind StaticAccess" — the tier-3 build stopped there.
        //
        // Sibling of the `$this->prop` half in {@see
        // EmitLlvmObjects::emitPropertyAccess}: one root, two spellings.
        $bindScope = '';
        if (\strtolower(\ltrim($class, '\\')) === 'closure' && \strtolower($expr->method) === 'bind') { $this->module->closureRebinds = true; }
        if (\strtolower(\ltrim($class, '\\')) === 'closure' && $expr->method === 'bind'
            && \count($expr->args) >= 3) {
            $sc = $this->guardClassArgName($expr->args[2]);
            if ($sc !== null && isset($this->classTable[\ltrim($sc, '\\')])) {
                $bindScope = \ltrim($sc, '\\');
            }
        }
        $params = $this->resolveMethodParams($class, $expr->method);
        if ($params !== null) {
            $selfCls = $this->resolveMethodDeclClass($class, $expr->method);
            foreach ($this->defaultFillArgs($params, $expr->args, $selfCls) as $f) { $args[] = $f; }
        } elseif ($bindScope !== '') {
            $ai = 0;
            foreach ($expr->args as $a) {
                if ($ai === 0) {
                    $prevL = $this->currentLowerClass;
                    $prevS = $this->currentStaticClass;
                    $this->currentLowerClass = $bindScope;
                    $this->currentStaticClass = $bindScope;
                    // The closure is bound to an instance of $bindScope: `$this` is live in it.
                    $prevT = $this->currentLowerFnHasThis;
                    $prevB = $this->bindLateThis;
                    $this->currentLowerFnHasThis = true;
                    $this->bindLateThis = true;
                    $args[] = $this->lowerExpr($a);
                    $this->currentLowerFnHasThis = $prevT;
                    $this->bindLateThis = $prevB;
                    $this->currentLowerClass = $prevL;
                    $this->currentStaticClass = $prevS;
                } else {
                    $args[] = $this->lowerExpr($a);
                }
                $ai = $ai + 1;
            }
        } else {
            foreach ($expr->args as $a) { $args[] = $this->lowerExpr($a); }
        }
        // `TaskGroup::run(…)` carries its call site too — see asyncSiteCallee().
        // The class is syntactic here, so this needs no inference; a program that
        // declares its own `TaskGroup` already collides with the prelude's (the
        // demand gate keys on that very name).
        if ($this->asyncSrc !== '' && $expr->method === 'run'
            && ($class === 'Async\\TaskGroup' || $class === 'TaskGroup')) {
            $site = $this->callSite($expr->span);
            if ($site !== '') {
                $sited = [new StringConst($site, Type::string_())];
                foreach ($args as $a) { $sited[] = $a; }
                return new StaticCall_($class, 'runAt', $sited, Type::unknown(), $scope);
            }
        }
        $sc = new StaticCall_($class, $expr->method, $args, Type::unknown(), $scope);
        $sc->srcArgc = \count($expr->args);
        $sc->lateStatic = $low === 'static' && ($this->currentStaticClass === '' || $this->currentStaticClass === $this->currentLowerClass);
        return $sc;
    }

    /**
     * Whether NOTHING in `$class`'s chain declares `$method` — and we can prove
     * it, which is the harder half. php raises `Error: Call to undefined method`
     * when the call is REACHED, so a reference behind a guard that never fires
     * costs it nothing; refusing to build (or emitting a call to a symbol that
     * does not exist, which is what a static call did) is strictly stricter.
     * Same rule the constant fallthrough already follows.
     *
     * Deliberately conservative — every one of these makes it answer FALSE:
     *  - an ancestor, interface or trait this build has not parsed, so absence
     *    is unprovable rather than established;
     *  - a `__callStatic` anywhere in the chain, which is exactly php's hook for
     *    a method that is not declared;
     *  - an ENUM or interface receiver, whose members arrive by other routes.
     */
    /**
     * Whether the receiver of a static call is declared NOWHERE this build can
     * see AND its symbol will not arrive from a linked object.
     *
     * The three class tables are the ones the class-constant path consults, so
     * the two answers cannot disagree about the same name. They are not enough
     * on their own: a library may ship a class WITHOUT exporting the type, and
     * the bundled stdlib deliberately does — `Runtime\AsyncHook` is internal
     * ({@see \Manticore\CompileArgs::$exportTypes}), so no class table here ever
     * holds it, while `lib/manticore_stdlib.o.sig` lists every one of its methods
     * as a function under the `Class__method` symbol convention. Asking only the
     * class tables turned all eleven async netpoller hooks into
     * `Class "Runtime\AsyncHook" not found` and took 43 cases down with them.
     *
     * So the question is the LINKER's, not the class table's: the call is
     * unresolvable only when nothing will define the symbol either.
     */
    private function staticClassAbsent(string $class, string $method): bool
    {
        $c = \ltrim($class, '\\');
        if ($c === '') { return false; }
        if (isset($this->classTable[$c])) { return false; }
        if (isset($this->enumTable[$c])) { return false; }
        if (isset($this->classDecls[$c])) { return false; }
        // `Closure` has no declaration anywhere BY DESIGN — the emitter
        // implements its statics itself ({@see EmitLlvmObjects::
        // emitStaticCallInner} rebinds `Closure::bind`, and `fromCallable` /
        // `C::m(...)` are folded further up this function). A name the compiler
        // owns is not a name the program is missing.
        if ($c === 'Closure') { return false; }
        $sym = $c . '__' . $method;
        if (isset($this->fnDecls[$sym])) { return false; }
        if (isset($this->externMethodSyms[$sym])) { return false; }
        // Dependency signatures use the linker's wire class name (FQN with
        // namespace separators replaced by underscores), while MIR static
        // calls retain the PHP FQN. Treat either spelling as an exported
        // method; otherwise internal Runtime classes such as AsyncHook are
        // falsely diagnosed as absent although stdlib.o defines them.
        $wireSym = \Compile\SymbolName::mangle($c) . '__' . $method;
        if (isset($this->externMethodSyms[$wireSym])) { return false; }
        return true;
    }

    private function staticCallUnresolvable(string $class, string $method): bool
    {
        if ($class === '' || $method === '' || $this->synthTrustsStaticCalls) { return false; }
        $c = $class;
        $guard = 0;
        while ($c !== '' && $guard < 64) {
            $decl = $this->classDecls[$c] ?? null;
            // Unknown link in the chain — cannot prove the method is absent.
            if ($decl === null) { return false; }
            if ($decl->kind !== 'class') { return false; }
            foreach ($decl->methods as $m) {
                if ($m->name === $method || $m->name === '__callStatic') { return false; }
            }
            foreach ($decl->uses as $traitName) {
                // A trait may itself use traits (Carbon's `Date` uses `Creator`).
                if (!$this->traitProvablyLacks(\ltrim($traitName, '\\'), $method, 0)) { return false; }
            }
            $cd = $this->classTable[$c] ?? null;
            $c = $cd !== null ? $cd->parent : '';
            $guard = $guard + 1;
        }
        return $guard < 64;
    }

    /** True only when `$trait` and every trait it uses provably declare neither `$method` nor `__callStatic`. */
    private function traitProvablyLacks(string $trait, string $method, int $depth): bool
    {
        $t = $this->classDecls[$trait] ?? ($this->traitTable[$trait] ?? null);
        if ($t === null || $depth > 16) { return false; }
        foreach ($t->methods as $tm) {
            if ($tm->name === $method || $tm->name === '__callStatic') { return false; }
        }
        foreach ($t->uses as $inner) {
            if (!$this->traitProvablyLacks(\ltrim($inner, '\\'), $method, $depth + 1)) { return false; }
        }
        return true;
    }

    /** Whether `$method` resolved from `$class` (walking ancestors) is a
     * static method. `__construct` is always instance; an unresolved method
     * defaults to instance so a self/parent call still receives `$this`. */
    private function methodIsStatic(string $class, string $method): bool
    {
        if ($method === '__construct') { return false; }
        $c = $class;
        while ($c !== '') {
            $decl = $this->classDecls[$c] ?? null;
            if ($decl === null) { return false; }
            foreach ($decl->methods as $m) {
                if ($m->name === $method) { return $m->isStatic; }
            }
            // A method the class USES rather than declares is still its method,
            // and its `static` is the trait's. Without this arm a trait's
            // `private static` answered "instance", so `self::helper($a, $b)`
            // prepended a receiver the callee has no parameter for and EVERY
            // argument shifted one place — silently: the first parameter read
            // the object pointer, the last read whatever followed the frame.
            foreach ($decl->uses as $traitName) {
                $ts = $this->traitMethodIsStatic(\ltrim($traitName, '\\'), $method, 0);
                if ($ts !== null) { return $ts; }
            }
            $cd = $this->classTable[$c] ?? null;
            $c = $cd !== null ? $cd->parent : '';
        }
        return false;
    }

    /**
     * Whether trait `$trait` (or a trait IT uses — Carbon's `Date` uses `Mixin`)
     * declares `$method` static; null when no such method is found.
     */
    private function traitMethodIsStatic(string $trait, string $method, int $depth): ?bool
    {
        $td = $this->traitTable[$trait] ?? null;
        if ($td === null || $depth > 16) { return null; }
        foreach ($td->methods as $m) {
            if ($m->name === $method) { return $m->isStatic; }
        }
        foreach ($td->uses as $inner) {
            $r = $this->traitMethodIsStatic(\ltrim($inner, '\\'), $method, $depth + 1);
            if ($r !== null) { return $r; }
        }
        return null;
    }

    private function lowerBinary(\Parser\Ast\BinaryOp $e): Node
    {
        $op = $e->op;
        // Short-circuit logical operators: only the left operand is
        // unconditionally evaluated. Desugar to a Ternary so the right
        // side lives in a conditionally-emitted branch. Result is the
        // i64 0/1 bool manticore echoes as "0"/"1".
        if ($op === '&&' || $op === 'and') {
            // A statically-FALSE operand kills the expression, and the other
            // side must then never be LOWERED — not merely never executed. This
            // is the expression-position twin of the compile-time `if`: without
            // it `\function_exists('sapi_windows_vt100_support') &&
            // sapi_windows_vt100_support($h)` still emitted the call and the
            // link failed on a branch that provably cannot run. foldGuard only
            // answers for PURE predicates, so dropping the arm drops no effect.
            $lf = $this->foldGuard($e->left);
            if ($lf === self::GUARD_FALSE) { return new BoolConst(false, Type::bool_()); }
            $rf = $this->foldGuard($e->right);
            if ($rf === self::GUARD_FALSE && $lf !== self::GUARD_UNKNOWN) {
                return new BoolConst(false, Type::bool_());
            }
            // A folded operand is replaced by its constant rather than dropped
            // outright: the Ternary shape is what keeps the result BOOL through
            // InferTypes (a bare Not_ chain widens and echoes "0").
            $left = $lf === self::GUARD_UNKNOWN
                ? $this->lowerExpr($e->left) : new BoolConst($lf === self::GUARD_TRUE, Type::bool_());
            $right = $rf === self::GUARD_UNKNOWN
                ? $this->truthy($this->lowerExprGuarded($e->right, $this->guardLabel($e->left)))
                : new BoolConst($rf === self::GUARD_TRUE, Type::bool_());
            return $this->sourceTernary(new Ternary($left, $right, new BoolConst(false, Type::bool_()), Type::bool_()));
            // Both arms bool so the Ternary stays bool through InferTypes
            // (a bool/int arm mismatch widens it to unknown → echoes "0").
            return $this->sourceTernary(new Ternary($left, $this->truthy($right), new BoolConst(false, Type::bool_()), Type::bool_()));
        }
        if ($op === '||' || $op === 'or') {
            $lf = $this->foldGuard($e->left);
            if ($lf === self::GUARD_TRUE) { return new BoolConst(true, Type::bool_()); }
            $rf = $this->foldGuard($e->right);
            if ($rf === self::GUARD_TRUE && $lf !== self::GUARD_UNKNOWN) {
                return new BoolConst(true, Type::bool_());
            }
            $left = $lf === self::GUARD_UNKNOWN
                ? $this->lowerExpr($e->left) : new BoolConst($lf === self::GUARD_TRUE, Type::bool_());
            $right = $rf === self::GUARD_UNKNOWN
                ? $this->truthy($this->lowerExpr($e->right))
                : new BoolConst($rf === self::GUARD_TRUE, Type::bool_());
            return $this->sourceTernary(new Ternary($left, new BoolConst(true, Type::bool_()), $right, Type::bool_()));
        }
        return $this->buildBinop($op, $this->lowerExpr($e->left), $this->lowerExpr($e->right));
    }

    /** Normalise a node to a 0/1 bool (double logical-not). */
    private function truthy(Node $n): Node
    {
        return new Not_(new Not_($n));
    }

    /**
     * Recover the element type of a bare-`array` property from a homogeneous
     * list literal default (`public array $t = ['a','b']` → vec[string]).
     * PHP's `array` hint erases the element type and there's no docblock; the
     * literal is then the only carrier, so a read like `$o->t[0]` / `"$o->t[0]"`
     * knows the element is a string rather than rendering the raw slot. Returns
     * null for an empty, keyed, or heterogeneous default (stays erased).
     */
    private function inferBareArrayPropElem(\Parser\Ast\Expr $default): ?Type
    {
        if ($default->kind !== 'ArrayLit') { return null; }
        $elems = $default->elements;
        if ($elems === []) { return null; }
        $kind = '';
        foreach ($elems as $el) {
            if ($el->key !== null) { return null; }          // assoc, not a list
            $vk = $el->value->kind;
            if ($kind === '') { $kind = $vk; }
            elseif ($kind !== $vk) { return null; }          // heterogeneous
        }
        if ($kind === 'IntLiteral')    { return Type::int_(); }
        if ($kind === 'StringLiteral') { return Type::string_(); }
        if ($kind === 'FloatLiteral')  { return Type::float_(); }
        if ($kind === 'BoolLiteral')   { return Type::bool_(); }
        return null;
    }

    /** Value element type of a fully STRING-keyed homogeneous array literal
     *  (`["x"=>10, "y"=>20]` → int); null if any key is non-literal-string or
     *  the values are heterogeneous / non-scalar. Recovers an assoc bare-array
     *  property's value type from a wholesale store. */
    private function inferBareArrayPropAssocElem(\Parser\Ast\Expr $default): ?Type
    {
        if ($default->kind !== 'ArrayLit') { return null; }
        $elems = $default->elements;
        if ($elems === []) { return null; }
        $kind = '';
        foreach ($elems as $el) {
            if ($el->key === null || $el->key->kind !== 'StringLiteral') { return null; }
            $vk = $el->value->kind;
            if ($kind === '') { $kind = $vk; }
            elseif ($kind !== $vk) { return null; }
        }
        if ($kind === 'IntLiteral')    { return Type::int_(); }
        if ($kind === 'StringLiteral') { return Type::string_(); }
        if ($kind === 'FloatLiteral')  { return Type::float_(); }
        if ($kind === 'BoolLiteral')   { return Type::bool_(); }
        return null;
    }

    /** Whether `$e` is `$this->$prop`. */
    private function isThisProp(\Parser\Ast\Expr $e, string $prop): bool
    {
        if ($e->kind !== 'PropertyAccess') { return false; }
        $pa = $e;
        if ($pa->property !== $prop) { return false; }
        $obj = $pa->object;
        return $obj->kind === 'Variable' && $obj->name === 'this';
    }

    /**
     * A conservative SYNTACTIC type for a stored value at class-build time: a
     * `new C` → obj<C>, a typed param → its hint, a scalar literal → its kind.
     * Anything else (a call, a ternary, an untyped local) → unknown (bail).
     *
     * @param array<string, Type> $paramTypes
     */
    private function syntacticValueType(\Parser\Ast\Expr $v, array $paramTypes): Type
    {
        $k = $v->kind;
        if ($k === 'New') {
            $cls = \ltrim($v->class, '\\');
            if ($cls === 'self' || $cls === 'static') { $cls = $this->currentLowerClass; }
            return $cls !== '' ? Type::obj($cls) : Type::unknown();
        }
        if ($k === 'Variable') {
            $name = $v->name;
            return $paramTypes[$name] ?? Type::unknown();
        }
        if ($k === 'IntLiteral')    { return Type::int_(); }
        if ($k === 'StringLiteral') { return Type::string_(); }
        if ($k === 'FloatLiteral')  { return Type::float_(); }
        if ($k === 'BoolLiteral')   { return Type::bool_(); }
        // A concat / interpolation (BinaryOp `.`) and a `(string)` cast are
        // always string — the common assoc-value shape (`$this->d[$k] = "$a->$b"`).
        if ($k === 'BinaryOp' && $v->op === '.') { return Type::string_(); }
        if ($k === 'Cast' && $v->cast === 'string') { return Type::string_(); }
        return Type::unknown();
    }

    /**
     * Whether `$k` is syntactically a string at class-build time — a string
     * literal, a concat / interpolation (`BinaryOp .`), a `(string)` cast, or a
     * string-typed param. Drives the vec-vs-assoc decision for a bare `array`
     * property's keyed stores.
     *
     * @param array<string, Type> $paramTypes
     */
    private function syntacticKeyIsString(\Parser\Ast\Expr $k, array $paramTypes): bool
    {
        $kk = $k->kind;
        if ($kk === 'StringLiteral') { return true; }
        if ($kk === 'BinaryOp' && $k->op === '.') { return true; }
        if ($kk === 'Cast' && $k->cast === 'string') { return true; }
        if ($kk === 'Variable') {
            $t = $paramTypes[$k->name] ?? null;
            return $t !== null && $t->kind === Type::KIND_STRING;
        }
        return false;
    }

    /** Element-type equality (kind, plus class for objects). */
    private function sameElemType(Type $a, Type $b): bool
    {
        if ($a->kind !== $b->kind) { return false; }
        if ($a->kind === Type::KIND_OBJ) { return ($a->class ?? '') === ($b->class ?? ''); }
        return true;
    }

}

/**
 * A late-static-binding method awaiting per-descendant specialisation. Holds
 * everything {@see LowerFromAst::lowerMethodFn} needs to re-lower the body
 * under a subclass scope.
 */
final class LsbPending
{
    /** @param StoreProperty[] $defaultStores */
    public function __construct(
        public readonly \Parser\Ast\ClassDecl $decl,
        public readonly \Parser\Ast\MethodDecl $method,
        public readonly ClassDef $cd,
        public readonly array $defaultStores,
        /** the class that DECLARED `$method`, when it is not `$decl` */
        public readonly string $lexicalClass = '',
    ) {}
}
