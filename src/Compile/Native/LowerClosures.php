<?php

namespace Compile\Native;

use Compile\Mir\Passes\VivifyRefArgs;
use Compile\MemoryAbi;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\FunctionDef;
use Compile\Mir\Invoke_;
use Compile\Mir\LoadLocal;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\NullConst;
use Compile\Mir\MethodCall_;
use Compile\Mir\Param;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;

/**
 * Closures and callables (M5, docs/design/native/closures.md).
 *
 * A closure is a native object: the object header, then one word per by-value capture (in the literal's order),
 * described by `nrt_cd_clo_<id>` whose class id is {@see ClassTable::$closureId} (`Closure`), whose drop fn
 * releases the captures, and whose thunk word ({@see thunkAt}) points at the closure's dynamic entry. A known
 * closure (`obj<__closure_N>`) is called directly: `__closure_N(env, args...)`, the body loading its captures
 * from `env`. Every other callable value is a cell (`callable` / `Closure` types are erased to cell before
 * lowering, {@see eraseCallables}) and is called through {@see DYN}: the thunk of the target takes
 * `(env, argc, argv)` (argv: the address of `argc` cells), checks the count, converts each argument to its
 * parameter's type and boxes the result.
 */
trait LowerClosures
{
    /** @var array<int, Type[]> closure id → capture types of its literal */
    private static array $cloCaps = [];
    /** @var array<string, array{0: int, 1: int, 2: array<int, Node>, 3: string, 4: string[], 5: bool, 6: array<int, bool>}> thunk → [required, fixed params, defaults, display name, param names, variadic, by-ref params] */
    private static array $thunks = [];
    /** @var array<string, FunctionDef> thunk → its by-ref target: a call with {@see MemoryAbi::THUNK_REF_ARGC} gets a REF cell when the box holds a cell */
    private static array $refThunks = [];
    /** The current thunk's {@see MemoryAbi::THUNK_REF_ARGC} bit (a vreg; -1 outside a {@see $refThunks} thunk). */
    private int $thunkRefRet = -1;
    /** The dynamic call being lowered binds its result by reference ({@see MemoryAbi::THUNK_REF_ARGC}, LowerRefs::refBind). */
    private bool $dynRefRet = false;
    /** @var array<string, string> function → its thunk */
    private static array $thunkOf = [];
    /** Some reachable code calls a callable value it does not know statically. */
    private static bool $dynCalls = false;
    /** @var array<int, bool> closure ids whose objects this program makes */
    private array $usedClosures = [];
    /** The `env` param of the closure being lowered, -1 elsewhere. */
    private int $cloEnv = -1;
    /** This closure body holds a count on its env ({@see \Compile\Mir\ClosureEnvHold}). */
    private bool $envHeld = false;
    /** @var array<int, array{0: string, 1: int, 2: string[]}> closure id → [enclosing function, line, capture names] (var_dump's view) */
    private static array $cloMeta = [];
    /** @var array<string, bool> closure fns declared outside any class (global scope) */
    private static array $unscoped = [];
    /**
     * `$b = $a` stores between closure-element arrays (spl_object_id of the StoreLocal): the plan co-owns them by a
     * retain ({@see InsertMemoryOps::arrayAliasCoOwns}), which the erased `vec[cell]` types no longer answer.
     * @var array<int, bool>
     */
    private static array $closureAliasStores = [];
    /**
     * Conditionals (spl_object_id) whose `Closure` type is erased to a cell: the plan borrowed them
     * ({@see Ownership::$borrowedConds}).
     * @var array<int, bool>
     */
    public static array $borrowedConds = [];
    /**
     * Local reads (spl_object_id) the front end narrowed to class `Closure` (`$rule instanceof \Closure`), erased to a cell: over a
     * scalar / array local the branch never runs ({@see Lower::exprOf}).
     * @var array<int, bool>
     */
    public static array $closureNarrowed = [];

    /**
     * A private / protected member of a typed receiver from a scope that may not see it raises php's Error: a function or
     * a method of an unrelated class, a closure declared outside any class (global scope); -1 when the access is allowed,
     * else the dead value of class `$rk`. A closure inside a class keeps its class's access (its scope is not tracked).
     */
    private function closureVisGuard(Node $obj, string $c, string $member, bool $method, string $rk, ?MethodCall_ $call = null): int
    {
        $decl = $this->memberDenied($c, $member, $method);
        if ($decl === '') {
            return -1;
        }
        $closure = \str_starts_with($this->fn, '__closure_');
        $meta = $method ? $this->ct->classes[$c]->methodMeta[$member] : $this->ct->classes[$c]->propertyMeta[$member];
        $magic = $this->ct->methodFn($c, $method ? '__call' : '__get');
        if ($magic !== '' && $method && $call !== null) {
            // php hands an inaccessible method to `__call(name, args)`
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($call->args as $a) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            $rt = $this->callee($magic)->returnType;
            $mc = new MethodCall_($obj, '__call', [new \Compile\Mir\StringConst($member, Type::string_()), new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], $rt);
            $mc->direct = $magic;
            $mc->line = $call->line;
            $mc->ownLive = $call->ownLive;
            $r = $this->methodCall($mc);
            if (self::kind($call->type) === '' && self::kind($rt) === 'c') {
                // a statement call: the result cell is dropped
                $this->cellDrop($this->cellMark($r));
                return $this->kInt(0);
            }
            return $this->invokeResult($call, $rt, $r);
        }
        $this->stmt($obj);
        $dn = \ltrim($this->ct->classes[$decl]->display(), '\\');
        $this->raiseText($method ? 'Call to ' . $meta->visibility . ' method ' . $dn . '::' . $member . '() from ' . ($closure ? 'global scope' : $this->scopeText())
            : 'Cannot access ' . $meta->visibility . ' property ' . $dn . '::$' . $member);
        return $rk === 'f' ? $this->fconst(0.0) : ($rk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
    }

    /** The class declaring private / protected member `$c::$member` when this function may not reach it, else ''. */
    private function memberDenied(string $c, string $member, bool $method): string
    {
        $closure = \str_starts_with($this->fn, '__closure_');
        // ponytail: a closure a bind site may hand a scope at run time (`Closure::bind($f, $o, C::class)`): not checked,
        // as for rebound closures (visibleFrom)
        // compiler-synthesized functions (reflection trampolines and accessors, `__mc_*`) act as php's internals
        $synth = \str_starts_with($this->fn, '__mc_') || \str_starts_with($this->fn, '__nat_') || \str_starts_with($this->fn, '__mir_')
            || \str_contains($this->fn, '____mc_');
        if (!$this->ct->has($c) || $this->fd->isPrelude || $synth || ($closure && (!isset(self::$unscoped[$this->fn]) || isset(self::$bound[$this->fn])))) {
            return '';
        }
        $cd = $this->ct->classes[$c];
        $meta = $method ? ($cd->methodMeta[$member] ?? null) : ($cd->propertyMeta[$member] ?? null);
        if ($meta === null || $meta->visibility === 'public' || $meta->visibility === '') {
            return '';
        }
        $decl = $meta->declaringClass !== '' && $this->ct->has($meta->declaringClass) ? $meta->declaringClass : $c;
        if (!$closure && $this->visibleFrom($meta->visibility, $decl)) {
            return '';
        }
        return $decl;
    }

    /** The dispatcher of a dynamic call (prelude/native/callables.php): `(callee, argc, argv)` → cell (+1). */
    public const DYN = '__nat_call_dyn';
    /** A dynamic call with a spread or named arguments: `(callee, args array)` → cell (+1), and its array builders. */
    public const DYN_ARR = '__nat_call_arr';
    public const DYN_SPREAD = '__nat_spread';
    public const DYN_SPREAD_SET = '__nat_spread_set';
    /** A `call_user_func_array` argument array ({@see \Compile\Mir\Spread_::$bound}): php's message for a positional entry after a named one. */
    public const DYN_SPREAD_BOUND = '__nat_spread_bound';
    public const DYN_SPREAD_REF = '__nat_spread_ref';
    public const DYN_ARR_REF = '__nat_call_arr_ref';
    public const DYN_NAMED = '__nat_named';
    /** A variadic thunk's named extras ({@see makeThunk}). */
    public const REST_EXTRA = '__nat_rest_extra';
    /** Some dynamic call passes a spread or named arguments: thunks check for the not-passed mark, table 3 has names. */
    private static bool $namedDyn = false;
    /**
     * The argc bit `__nat_call_arr` sets for a call site's spread (`f(...$xs)`, not `call_user_func_array`): php binds a
     * by-ref parameter to the unpacked array's element, so a thunk binds a fresh box of the value instead of raising
     * "must be passed by reference, value given". Every thunk masks it off at entry ({@see thunkEntry}).
     */
    public const SPREAD_ARGC = 1 << 40;
    /** The current thunk's spread bit (a vreg; -1 outside a thunk with by-ref parameters). */
    private int $thunkSpread = -1;
    /** Some user code builds a callable array whose method name is computed (`[$o, 'get' . $x]`): table 1 takes every method. */
    private static bool $allMethods = false;
    /** @var array<string, bool> classes `$o->$m()` sites run in ({@see __nat_dyn_vis}'s scope names): in table 2 */
    private static array $dynScopes = [];
    /** @var array<string, string> lowercased function name → its thunk (string callables) */
    private static array $fnTab = [];
    /** @var array<int, array{0: string, 1: string, 2: string}> [class, method, thunk] rows (callable arrays, `C::m`) */
    private static array $methTab = [];
    /** @var array<string, bool> `class\0method\0thunk` of every {@see $methTab} row (the membership test of {@see callableRound}) */
    private static array $methTabSeen = [];
    /** @var array<string, bool> classes named by a static callable (`'C::m'`, `[C::class, 'm']`) */
    private static array $staticClasses = [];
    /** @var array<string, bool> string literals of the reachable code */
    private static array $strLits = [];
    /** @var array<string, array<string, bool>> literal → the functions naming it (`*`: a static default): a private method is named only from its class */
    private static array $litFrom = [];
    /** @var array<string, bool> string literals in a callable position: a call argument, a stored / returned value */
    private static array $fnLits = [];
    /** A dynamic call whose callee is a computed string / cell: any inline builtin may be the name ({@see namedInternals}). */
    private static bool $strCallee = false;
    private static bool $userStrCallee = false;
    /** @var array<string, bool> closure fns a known-closure invoke names */
    private static array $knownInvokes = [];
    private static bool $dynSeen = false;
    /** @var array<string, bool> classes the reachable code instantiates */
    private static array $newClasses = [];
    /** @var array<string, bool> classes a `new C(...$xs)` instantiates: their constructor needs a thunk, a prelude one too */
    private static array $spreadNew = [];
    /** @var array<string, bool> method names (as written) some site calls on a cell receiver: a thunk and a table row on every live class ({@see cellNameRound}) */
    private static array $cellCallNames = [];
    /** {@see cellNameRound}'s progress: names done, classes done */
    private static int $cellRoundN = 0;
    /** @var array<string, bool> the cell-called method names {@see cellNameRound} builds rows for, in order */
    private static array $cellTabNames = [];
    /** @var array<string, bool> */
    private static array $cellRoundCls = [];
    /** @var array<string, bool> lowercased name → every live class answering it has a row ({@see cellTabCover}) */
    private static array $cellTabMemo = [];

    /** Byte offset of the thunk word in a native descriptor (after the pool class). */
    public static function thunkAt(): int
    {
        return ClassTable::descriptorSize() + 8;
    }

    /**
     * Byte offset of a closure descriptor's fake-closure word ({@see \Compile\Mir\FunctionDef::$fccIdentity}, hashed; 0 = a
     * real closure; bit 0 = the first capture is the bound receiver): two of one word and receiver are `==`.
     */
    public static function fccAt(): int
    {
        return ClassTable::ccAt() + 8;
    }

    private static function fccWord(string $id): int
    {
        if ($id === '') {
            return 0;
        }
        // (48 bits of the digest over a non-zero low nibble: never 0, bit 0 free for the flag)
        $h = (int)\hexdec(\substr(\sha1($id), 0, 12));
        return ($h << 4) | 2 | (\str_starts_with($id, 'm:') ? 1 : 0);
    }

    /**
     * Closure functions some bind / bindTo / call may rebind to an object outside their `$this` class tree
     * ({@see reboundScan}): every member access on their `$this` dispatches on the run-time class (the cell-receiver
     * arms) and their rebind fn takes any object.
     * @var array<string, bool>
     */
    private static array $rebound = [];
    /** @var array<string, bool> closure functions some bind site may hand an object (and so a scope) at run time */
    private static array $bound = [];
    /** Visibility is not checked (a rebound closure's body: php's scope is the bind's runtime scope argument). */
    private bool $anyVis = false;

    private static function resetClosures(): void
    {
        self::$rebound = [];
        self::$bound = [];
        self::$cloCaps = [];
        self::$cloMeta = [];
        self::$thunks = [];
        self::$refPosCache = [];
        self::$thunkOf = [];
        self::$dynCalls = false;
        self::$fnTab = [];
        self::$methTab = [];
        self::$methTabSeen = [];
        self::$cellCallNames = [];
        self::$cellRoundN = 0;
        self::$cellTabNames = [];
        self::$cellRoundCls = [];
        self::$cellTabMemo = [];
        self::$rbClosures = [];
        self::$rbDone = [];
        self::$rbCount = -1;
        self::$rbAllBound = false;
        self::$staticClasses = [];
        self::$strLits = [];
        self::$litFrom = [];
        self::$fnLits = [];
        CallableFlow::reset();
        self::$strCallee = false;
        self::$userStrCallee = false;
        self::$knownInvokes = [];
        self::$dynSeen = false;
        self::$newClasses = [];
        self::$spreadNew = [];
        self::$namedDyn = false;
        self::$allMethods = false;
        self::$dynScopes = [];
    }

    // ── callable types are cells ──────────────────────────────────────

    /**
     * Rewrite every `callable` / `Closure` type (KIND_CLOSURE: a value that may be a closure, a function-name string
     * or a callable array) to a cell, in nodes, params, returns and property slots: natively such a value is a
     * cell. A closure literal's own type `obj<__closure_N>` stays an object. Runs on the final module only.
     */
    public static function eraseCallables(Module $m): void
    {
        self::noteClosureInvokes($m);
        self::$unscoped = $m->unscopedClosures;
        $capN = self::captureCounts($m);
        self::$closureAliasStores = [];
        self::$borrowedConds = [];
        self::$closureNarrowed = [];
        foreach ($m->functions as $fd) {
            /** @var array<string, bool> $cellParams params the front end left untyped (php: mixed): cells */
            $cellParams = [];
            foreach ($fd->params as $i => $p) {
                $p->type = self::eraseType($p->type) ?? $p->type;
                if (self::cellParam($p, $i, $capN[$fd->name] ?? 0)) {
                    $p->type = Type::cell();
                    $cellParams[$p->name] = true;
                }
            }
            $fd->returnType = self::eraseType($fd->returnType) ?? $fd->returnType;
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof StoreLocal && $n->value instanceof LoadLocal
                    && \Compile\Mir\Passes\InsertMemoryOps::arrayAliasCoOwns($n->value->type, $n->type, [], [])) {
                    self::$closureAliasStores[MirFixups::note($n)] = true;
                }
                $e = self::eraseType($n->type);
                if ($e !== null && $e->kind === Type::KIND_CELL && $n instanceof \Compile\Mir\StaticProp_) {
                    // a typed `\Closure` static with no default starts as the raw 0 the front end gives a non-cell slot: as a cell it is
                    // the unset null, not int 0 (`isset(self::$make)` is false until the first store)
                    $gi = \array_search($n->global, $m->globalNames, true);
                    if ($gi !== false && $m->globalDefaults[$gi] instanceof \Compile\Mir\IntConst && $m->globalDefaults[$gi]->value === 0) {
                        $m->globalDefaults[$gi] = new \Compile\Mir\IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_());
                    }
                }
                if ($e !== null) {
                    if ($n instanceof LoadLocal && $n->type->kind === Type::KIND_OBJ) {
                        self::$closureNarrowed[MirFixups::note($n)] = true;
                    }
                    if ($e->kind === Type::KIND_CELL && \Compile\Mir\CondOwn::isConditional($n)) {
                        self::$borrowedConds[MirFixups::note($n)] = true;
                    }
                    $n->type = $e;
                } elseif ($n instanceof LoadLocal && $n->type->kind === Type::KIND_UNKNOWN && isset($cellParams[$n->name])) {
                    $n->type = Type::cell();
                }
                if ($n instanceof \Compile\Mir\StoreStaticProp_ && ($ed = self::eraseType($n->declared)) !== null) {
                    // the slot's declared type too (`array<class-string, array{get: \Closure}>`), as staticPropTypes below
                    $n->declared = $ed;
                }
                foreach ($n->children() as $c) {
                    $stack[] = $c;
                }
            }
        }
        foreach ($m->globalDefaults as $def) {
            // a static property default (`array<string, callable>` of function names): its literal's types too
            /** @var Node[] $stack */
            $stack = [$def];
            while ($stack !== []) {
                $n = \array_pop($stack);
                $n->type = self::eraseType($n->type) ?? $n->type;
                foreach ($n->children() as $c) {
                    $stack[] = $c;
                }
            }
        }
        foreach ($m->classes as $cd) {
            foreach ($cd->propertyTypes as $p => $t) {
                $e = self::eraseType($t);
                if ($e !== null) {
                    $cd->propertyTypes[$p] = $e;
                }
            }
            foreach ($cd->staticPropTypes as $p => $t) {
                $e = self::eraseType($t);
                if ($e !== null) {
                    $cd->staticPropTypes[$p] = $e;
                }
            }
        }
    }

    /**
     * Type every by-value parameter the front end left `unknown` (an untyped one, a bare `array` hint) as a cell —
     * natively such a parameter is a cell, its callers box into it — and a by-ref bare `array` one as `vec[cell]`, and
     * say whether any changed. Called by the
     * front end after Monomorphize (native only), so one more inference run types what flows from those
     * parameters (returns, joins, the call nodes that read them) and the memory passes see the real classes;
     * {@see eraseCallables} repeats it for what is synthesized later.
     */
    /** Does `$body` bind local `$name` to a property slot (`$name = &$o->p`)? */
    private static function refBoundToProp(Node $body, string $name): bool
    {
        /** @var Node[] $st */
        $st = [$body];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof \Compile\Mir\RefAddr_ && $x->target === $name && $x->lvalue instanceof \Compile\Mir\PropertyAccess_) {
                return true;
            }
            if ($x instanceof Closure_) {
                continue;
            }
            foreach ($x->children() as $ch) {
                if ($ch !== null) {
                    $st[] = $ch;
                }
            }
        }
        return false;
    }

    /** @var array<string, string> function → the class nothing declares that a required parameter is hinted with ({@see eraseUnknownParams}) */
    public static array $deadByParam = [];
    /** Type words a parameter hint may spell that name no class. */
    private const HINT_WORDS = ['int', 'float', 'string', 'bool', 'array', 'mixed', 'callable', 'iterable', 'object', 'self', 'static', 'parent',
        'null', 'false', 'true', 'void', 'never'];

    /** An object type of a class, interface or enum this program never declares (an uninstalled package's). */
    private static function undeclaredObj(Type $t, Module $m): bool
    {
        if ($t->kind !== Type::KIND_OBJ || ($t->class ?? '') === '') {
            return false;
        }
        $c = \ltrim((string)$t->class, '\\');
        if (isset($m->classes[$c]) || isset($m->interfaceNames[$c]) || isset($m->enums[$c]) || isset($m->typeDefs[$c])) {
            return false;
        }
        return !\in_array(\strtolower($c), ['generator', 'closure', 'ffi\\ptr', 'fiber', 'weakreference', 'weakmap'], true);
    }

    /** @var array<string, bool> `function:param` of the by-ref `array` parameters {@see cellArrayRefs} made cells */
    public static array $cellArrayRef = [];

    /**
     * `function f(array &$t) { $e = &$t; $e = &$e[$k]; }`: one box holds `$t` and what `$e` walks to, so the parameter is
     * a cell (after the last inference, which types a by-ref `array` parameter an array). The caller checks the `array` hint
     * ({@see LowerRefs::refArg}). ponytail: a by-ref closure capture keeps its class (refused when an alias disagrees).
     */
    public static function cellArrayRefs(Module $m): void
    {
        self::$cellArrayRef = [];
        foreach ($m->functions as $fd) {
            if (\str_starts_with($fd->name, '__closure_')) {
                continue;
            }
            foreach ($fd->params as $p) {
                if (self::nullArrayRef($p) || ($p->byRef && $p->arrayHinted && $p->type->isArray() && self::cellAliased($fd->body, $p->name))) {
                    $p->type = Type::cell();
                    self::$cellArrayRef[$fd->name . ':' . $p->name] = true;
                }
            }
        }
    }

    /**
     * Every `?array &$x` parameter a cell from the start, as a `mixed &$x` is: native `[]` is the null buffer, so only a cell
     * keeps its null apart from `[]` in the body and in the caller's variable. Before the first inference, so the
     * callers' variables, elements and properties handed to it are typed for a cell.
     */
    public static function nullArrayRefParams(Module $m): void
    {
        foreach ($m->functions as $fd) {
            foreach ($fd->params as $p) {
                if (self::nullArrayRef($p)) {
                    $p->type = Type::cell();
                }
            }
        }
    }

    /** `?array &$x`; not an out parameter (`#[RefOut] ?array &$certs`), which starts null whatever the caller holds. */
    private static function nullArrayRef(\Compile\Mir\Param $p): bool
    {
        return $p->byRef && $p->arrayHinted && !$p->refOut && !$p->variadic && ($p->nullHinted || $p->default instanceof NullConst);
    }

    /** Does an alias (`$e = &$name`, transitively) share `$name`'s box with a name the front end typed a cell? */
    private static function cellAliased(Node $body, string $name): bool
    {
        $names = RefPlan::aliasNames($body, $name);
        if (\count($names) < 2) {
            return false;
        }
        /** @var Node[] $stack */
        $stack = [$body];
        while ($stack !== []) {
            $n = \array_pop($stack);
            if ($n instanceof LoadLocal ? $n->type->kind === Type::KIND_CELL && isset($names[$n->name])
                : $n instanceof \Compile\Mir\RefAddr_ && $n->lvalue->type->kind === Type::KIND_CELL && isset($names[$n->target])) {
                return true;
            }
            foreach ($n->children() as $c) {
                $stack[] = $c;
            }
        }
        return false;
    }

    public static function eraseUnknownParams(Module $m): bool
    {
        $capN = self::captureCounts($m);
        $changed = false;
        /** @var array<string, bool> $defined */
        $defined = [];
        foreach ($m->functions as $fd) {
            $defined[$fd->name] = true;
        }
        foreach ($m->functions as $fd) {
            if (\Manticore\CompileArgs::$allowUndefinedTraps) {
                // a call to a function nothing defines (php's run-time "Call to undefined function", {@see reachable}):
                // its never-produced value is a cell, so what stores it (`[$a, $b] = @request_parse_body()`) is typed
                /** @var Node[] $stack */
                $stack = [$fd->body];
                while ($stack !== []) {
                    $x = \array_pop($stack);
                    if ($x instanceof \Compile\Mir\Call && $x->type->kind === Type::KIND_UNKNOWN && !isset($defined[$x->function]) && self::trapCallee($x->function)) {
                        $x->type = Type::cell();
                        $changed = true;
                    } elseif ($x instanceof \Compile\Mir\NewObj && self::undeclaredObj($x->type, $m)) {
                        // `new Missing\C()` of an uninstalled package: php's Error; the object never exists, a cell carries
                        // what the code around it would do with one
                        $x->type = Type::cell();
                        $changed = true;
                    }
                    foreach ($x->children() as $c) {
                        $stack[] = $c;
                    }
                }
            }
            if ((($fd->returnNullHinted && $fd->returnArrayHinted) || ($fd->returnType->isArray() && self::returnsNull($fd->body)))
                && $fd->returnType->kind !== Type::KIND_CELL && !$fd->isGenerator && !$fd->returnsByRef) {
                // a `?array` return, or an array return the front end narrowed past a `return null;` (an untyped
                // `function maybe($c) { if ($c) { return [1]; } return null; }`): native `[]` is the null buffer, so only a
                // cell keeps its null apart from `[]` (#795)
                $fd->returnType = Type::cell();
                $changed = true;
            } elseif ($fd->returnType->kind === Type::KIND_UNKNOWN && !$fd->isGenerator && !$fd->returnsByRef && !$fd->returnArrayHinted
                && (self::endsInThrow($fd->body) || $fd->returnHint !== '')) {
                // (or a declared hint the front end could not type — a class nothing declares, `: Process` of an
                // uninstalled symfony/process: whatever it returns is a php value, a cell carries it)
                // a function that only throws, its return untyped (an undeclared class, `: Missing\Events`): a cell, so a
                // call site's `->m()` on it dispatches by class (never run). ponytail: a value return the front end could
                // not type keeps `unknown` — its call sites may hold a narrower type than a cell (a bare `array` is unknown)
                $fd->returnType = Type::cell();
                $changed = true;
            }
            if ($fd->returnType->kind === Type::KIND_UNKNOWN && $fd->returnArrayHinted && !$fd->isGenerator && !$fd->returnsByRef) {
                // an `: array` return the front end could not type (a recursive FileBag::fixPhpFilesArray joining its
                // param and the array its own results fill): an array of cells, the bare `array` it is
                $fd->returnType = Type::vec(Type::cell());
                $changed = true;
            }
            if (self::undeclaredObj($fd->returnType, $m) && !$fd->isGenerator && !$fd->returnsByRef) {
                // a return hinted with a class nothing declares (`: AccessDecision` of an uninstalled symfony/security): a cell
                $fd->returnType = Type::cell();
                $changed = true;
            }
            foreach ($fd->params as $i => $p) {
                if (!$p->byRef && self::undeclaredObj($p->type, $m)) {
                    if (!$p->nullHinted && $p->default === null && !$p->variadic && $i >= ($capN[$fd->name] ?? 0)) {
                        // not even null: no call can bind it (FFICaster's `CType $type` without ext/ffi), the body never runs
                        self::$deadByParam[$fd->name] = \ltrim((string)$p->type->class, '\\');
                    }
                    // a parameter hinted so: only null (or nothing) ever reaches it
                    $p->type = Type::cell();
                    $changed = true;
                    continue;
                }
                if (self::cellParam($p, $i, $capN[$fd->name] ?? 0)) {
                    $p->type = Type::cell();
                    $changed = true;
                } elseif (!$p->byRef && !$p->variadic && $p->arrayHinted && $p->type->isArray() && $i >= ($capN[$fd->name] ?? 0)
                    && ($p->nullHinted || $p->default instanceof NullConst)) {
                    // a `?array` parameter (`?array $leaves = null` under `@param ?array<string, bool>`): only a cell keeps
                    // its null apart from `[]`, as for the return
                    $p->type = Type::cell();
                    $changed = true;
                } elseif ($p->byRef && $p->arrayHinted && $p->type->kind === Type::KIND_UNKNOWN) {
                    // a by-ref `array` parameter with no element type (`sort(array &$arr)`, `#[RefOut] array &$pair`):
                    // an array of cells under keys of either kind, the bare `array` it is, so caller and callee agree on the box
                    $p->type = Type::assoc(Type::cell(), Type::cell());
                    $changed = true;
                }

            }
        }
        foreach ($m->classes as $cn => $cd) {
            // a method a required parameter of which is hinted with a class nothing declares (`CType $type` of FFICaster
            // without ext/ffi; the front end types such a parameter unknown, so the hint as written decides)
            foreach ($cd->methodMeta as $mn => $mm) {
                foreach ($mm->params as $pm) {
                    $h = \ltrim($pm->typeHint, '\\');
                    if ($h === '' || $pm->hasDefault || $pm->variadic || \preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $h) !== 1
                        || \in_array(\strtolower($h), self::HINT_WORDS, true) || !self::undeclaredObj(Type::obj($h), $m)) {
                        continue;
                    }
                    self::$deadByParam[(string)$cn . '__' . (string)$mn] = $h;
                    break;
                }
            }
        }
        foreach ($m->classes as $cd) {
            // an untyped property no inference typed (stored two kinds): a cell slot natively. A declared one keeps its
            // hint's checks: an `array` / `?array` slot is not a `mixed` one ({@see declSlotType})
            foreach ($cd->propertyTypes as $pn => $t) {
                $hint = $cd->propertyMeta[$pn]->typeHint ?? '';
                // (so does a hint no single kind carries, `string|array|object|null`, or one naming a class nothing
                // declares, `?ClockInterface` of an uninstalled package; a bare `array` is an erased vec, {@see declSlotType})
                if (($t->kind === Type::KIND_UNKNOWN && \strtolower(\ltrim($hint, '\\')) !== 'array' && !self::nullableArrayHint($hint)) || self::undeclaredObj($t, $m)) {
                    $cd->propertyTypes[$pn] = Type::cell();
                    $changed = true;
                } elseif ($t->kind !== Type::KIND_CELL && (self::nullableArrayHint($hint)
                    || ($hint === '' && $t->isArray() && isset($cd->propertyMeta[$pn]) && !$cd->propertyMeta[$pn]->arrayDefault))) {
                    // a `?array` slot, or an untyped one inference typed array that starts as null (`@var array|null`
                    // Route::$parameters): native `[]` is the null buffer, so only a cell keeps its null apart from `[]` (#846)
                    // (stores of a cell are checked against the hint: {@see LowerCellObjects::needsCoerce})
                    $cd->propertyTypes[$pn] = Type::cell();
                    $changed = true;
                }
            }
        }
        // the same for a static (`public static ?array $t = null`): its slot, every read and every store a cell
        /** @var array<string, bool> $nullArr global → declared without a default */
        $nullArr = [];
        foreach ($m->classes as $cd) {
            foreach ($cd->propertyMeta as $pn => $pm) {
                // (an imported class's static lives in its library: its representation is that module's)
                if ($pm->isStatic && !isset($cd->staticPropTypes[$pn]) && ($pm->declaringClass === '' || $pm->declaringClass === $cd->name)
                    && (self::nullableArrayHint($pm->typeHint) || ($pm->typeHint === '' && !$pm->arrayDefault))) {
                    // ponytail: the symbol is `sanitizeSym`'s; a class name with a byte >= 0x80 is not matched
                    $nullArr['@' . \str_replace('\\', '_', $cd->name) . '__sp_' . $pn] = !$pm->hasDefault;
                }
            }
        }
        /** @var array<string, bool> $retyped the array statics among them, now cells */
        $retyped = [];
        if ($nullArr !== []) {
            foreach ($m->functions as $fd) {
                /** @var Node[] $stack */
                $stack = [$fd->body];
                while ($stack !== []) {
                    $n = \array_pop($stack);
                    if ($n instanceof \Compile\Mir\StaticProp_ && isset($nullArr[$n->global]) && $n->type->isArray()) {
                        $n->type = Type::cell();
                        $retyped[$n->global] = true;
                    } elseif ($n instanceof \Compile\Mir\StoreStaticProp_ && isset($nullArr[$n->global]) && $n->declared !== null && $n->declared->isArray()) {
                        $n->declared = Type::cell();
                        $retyped[$n->global] = true;
                    }
                    foreach ($n->children() as $c) {
                        $stack[] = $c;
                    }
                }
            }
        }
        if ($retyped !== []) {
            $changed = true;
            foreach ($m->globalNames as $gi => $g) {
                $def = $m->globalDefaults[$gi];
                // no default: the raw 0 the front end gives a non-cell slot; as a cell it is the null
                if (isset($retyped[$g]) && (($nullArr[$g] && $def instanceof \Compile\Mir\IntConst && $def->value === 0) || $def instanceof \Compile\Mir\NullConst)) {
                    $m->globalDefaults[$gi] = new \Compile\Mir\IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_());
                }
            }
        }
        foreach ($m->classes as $cd) {
            // a redeclared property (`protected $casts = [...]` over a parent's untyped `$casts`) is one slot: the
            // topmost declaration's class, which the parent's methods read it as
            foreach ($cd->propertyTypes as $pn => $t) {
                $root = null;
                for ($k = $cd->parent, $g = 0; $k !== '' && isset($m->classes[$k]) && $g < 64; $k = $m->classes[$k]->parent, $g++) {
                    if (isset($m->classes[$k]->propertyTypes[$pn])) {
                        $pm = $m->classes[$k]->propertyMeta[$pn] ?? null;
                        if ($pm !== null && $pm->visibility === 'private'
                            && isset($cd->propertyTypes[\Compile\Mir\ClassDef::shadowSlot($pm->declaringClass !== '' ? $pm->declaringClass : $k, $pn)])) {
                            // an ancestor's private the class redeclares is another slot (its shadow): not this one
                            continue;
                        }
                        $root = $m->classes[$k]->propertyTypes[$pn];
                    }
                }
                if ($root !== null && $root->kind !== $t->kind && ($root->kind === Type::KIND_CELL || (($cd->propertyMeta[$pn]->typeHint ?? '') === '' && $t->kind === Type::KIND_CELL))) {
                    $cd->propertyTypes[$pn] = $root;
                    $changed = true;
                }
            }
        }
        return $changed;
    }

    /** `?array`, `array|null`, `null|array` (any case). */
    public static function nullableArrayHint(string $h): bool
    {
        $h = \strtolower(\str_replace(' ', '', $h));
        return $h === '?array' || $h === 'array|null' || $h === 'null|array';
    }

    /** Does the body's last statement throw (a function that never returns)? */
    private static function endsInThrow(\Compile\Mir\Block $b): bool
    {
        $n = \count($b->stmts);
        return $n > 0 && $b->stmts[$n - 1] instanceof \Compile\Mir\Throw_;
    }

    /** Does a `return null;` (outside nested closures) end some path of this body? */
    private static function returnsNull(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\Return_) {
            return $n->value instanceof NullConst;
        }
        foreach ($n->children() as $c) {
            if ($c !== null && !($c instanceof Closure_) && self::returnsNull($c)) {
                return true;
            }
        }
        return false;
    }

    private static function cellParam(Param $p, int $i, int $caps): bool
    {
        return $p->type->kind === Type::KIND_UNKNOWN && !$p->byRef && !$p->variadic && $i >= $caps;
    }

    /** @return array<string, int> closure fn → its capture count (leading params the literal types) */
    private static function captureCounts(Module $m): array
    {
        /** @var array<string, int> $capN */
        $capN = [];
        foreach ($m->functions as $fd) {
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof Closure_) {
                    $capN['__closure_' . (string)$n->id] = \count($n->captures);
                }
                foreach ($n->children() as $c) {
                    $stack[] = $c;
                }
            }
        }
        return $capN;
    }
    /** `$t` with every callable erased to cell; null when it has none. */
    private static function eraseType(?Type $t): ?Type
    {
        if ($t === null) {
            return null;
        }
        if ($t->kind === Type::KIND_CLOSURE || ($t->kind === Type::KIND_OBJ && \strcasecmp(\ltrim($t->class ?? '', '\\'), 'Closure') === 0)) {
            // (`Closure` itself, as `instanceof \Closure` narrows a union property to: a closure is a cell natively)
            return Type::cell();
        }
        if ($t->kind === Type::KIND_UNION) {
            foreach ($t->atoms as $a) {
                if ($a->kind === Type::KIND_CLOSURE || Type::isClosureLike($a)) {
                    return Type::cell();
                }
            }
            return null;
        }
        if ($t->kind !== Type::KIND_ARRAY || $t->element === null) {
            return null;
        }
        $el = self::eraseType($t->element);
        $key = self::eraseType($t->key);
        if ($el === null && $key === null) {
            return null;
        }
        return $t->key === null ? Type::vec($el ?? $t->element) : Type::assoc($key ?? $t->key, $el ?? $t->element);
    }

    // ── reachability ──────────────────────────────────────────────────

    /** Callback registrations whose callable is called later by name (internal code's literal must be a table name). */
    private const REGISTERS = ['register_shutdown_function' => true, 'set_error_handler' => true, 'set_exception_handler' => true,
        'spl_autoload_register' => true, 'ob_start' => true, 'header_register_callback' => true];

    /**
     * Callees the walk must add for `$n`: a closure literal's body and its thunk; notes a dynamic call.
     * @param array<string, FunctionDef> $byName gains the synthesized thunks
     * @return string[]
     */
    /** A call of a value typed `Closure` (not one closure class): a dynamic call ({@see invokeObj}). */
    private static function closureClassCallee(Invoke_ $n): bool
    {
        return \strcasecmp(\ltrim((string)($n->callee->type->class ?? ''), '\\'), 'Closure') === 0;
    }

    /**
     * @param array<string, FunctionDef> $byName
     * @param array<string, bool> $externs
     * @return string[]
     */
    private static function closureCallees(Node $n, array &$byName, bool $collect, array &$externs, bool $user, string $from): array
    {
        if ($n instanceof \Compile\Mir\StringConst) {
            if ($user) {
                self::$strLits[$n->value] = true;
                self::$litFrom[$n->value][$from] = true;
            }
            return [];
        }
        if ($user) {
            /** @var Node[] $pos */
            $pos = [];
            if ($n instanceof Call || $n instanceof Invoke_ || $n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\StaticCall_
                || $n instanceof \Compile\Mir\NewObj) {
                $pos = $n->args;
            } elseif ($n instanceof \Compile\Mir\StoreLocal || $n instanceof \Compile\Mir\StoreProperty) {
                $pos = [$n->value];
            } elseif ($n instanceof Return_ && $n->value !== null) {
                $pos = [$n->value];
            } elseif ($n instanceof \Compile\Mir\Ternary) {
                $pos = [$n->then ?? $n->cond, $n->else_];
            }
            // a list of callables (`['strrev', 'f']`): only an element that can flow to a call ({@see CallableFlow}); a
            // thunk's arguments come from dynamic calls, which CallableFlow answers through the names literals spell
            if (!isset(self::$thunks[$from])) {
                CallableFlow::collect($n, $from, $n instanceof Invoke_ && (self::kind($n->callee->type) !== 'o' || self::closureClassCallee($n)));
            }
            foreach ($pos as $x) {
                // (a `__` name of an internal or synthesized helper is the compiler's own data, `$b->call('__nat_var_dump_list', …)`,
                // `new Call('__mc_closure_from', …)`: php reserves the prefix)
                $hf = $x instanceof \Compile\Mir\StringConst && \str_starts_with($x->value, '__') ? ($byName[$x->value] ?? null) : null;
                if ($x instanceof \Compile\Mir\StringConst && !($hf !== null && ($hf->isPrelude || $hf->file === '' || isset(StdlibSource::$internal['f:' . \strtolower($x->value)])))) {
                    self::$fnLits[$x->value] = true;
                }
            }
        }
        if (!$user && $n instanceof Call && isset(self::REGISTERS[\strtolower($n->function)])) {
            // internal code registering a function by name (`register_shutdown_function('session_write_close')`): the
            // name is called later through the run-time table
            $x = $n->args[0] ?? null;
            if ($x instanceof \Compile\Mir\StringConst && !\str_contains($x->value, '::')) {
                self::$fnLits[$x->value] = true;
            }
        }
        if ($user && $n instanceof \Compile\Mir\ArrayLit && \count($n->elements) === 2 && $n->elements[0]->key === null
            && !($n->elements[1]->value instanceof \Compile\Mir\StringConst)
            && \in_array(self::kind($n->elements[1]->value->type), ['s', 'c'], true) && \in_array(self::kind($n->elements[0]->value->type), ['o', 's', 'c'], true)) {
            // a callable array with a computed method name: any method of an instantiated class may be named
            self::$allMethods = true;
        }
        if ($n instanceof \Compile\Mir\NewObj) {
            self::$newClasses[$n->class] = true;
            if (!self::hasSpread($n->args)) {
                return [];
            }
        }
        if ($n instanceof Call && $n->function === '__nat_dyn_vis') {
            // `$o->$m(args)` (MirFixups): any method may be named, a visibility check against the site's class
            self::$allMethods = true;
            if ($n->args[2] instanceof \Compile\Mir\StringConst && $n->args[2]->value !== '') {
                self::$dynScopes[\ltrim($n->args[2]->value, '\\')] = true;
            }
        }
        if ($n instanceof \Compile\Mir\Cast && ($n->type->class ?? '') === 'stdClass') {
            self::$newClasses['stdClass'] = true;
        }
        /** @var string[] $need */
        $need = [];
        if ($n instanceof Invoke_ && (self::kind($n->callee->type) !== 'o' || self::closureClassCallee($n))) {
            if (!($n->callee instanceof \Compile\Mir\StringConst)) {
                self::$strCallee = true;
                // the php-signature builtin wrappers only for a name user code computes (a prelude body's `$f()` calls
                // what its caller handed it; with the wrappers' mixed bodies it would reach every Countable / compare)
                self::$userStrCallee = self::$userStrCallee || $user;
            }
            self::$dynCalls = true;
            $need[] = self::DYN;
            if ($n->callee instanceof Call && $n->callee->function === '__nat_dyn_vis' && isset($byName['__nat_call_meth'])) {
                // {@see invokeDyn}: the call goes through `__nat_call_meth`
                $need[] = '__nat_call_meth';
            }
        }
        if ($n instanceof \Compile\Mir\ArrayLit) {
            $spread = false;
            foreach ($n->elements as $el) {
                if ($el->value instanceof \Compile\Mir\Spread_) {
                    $need[] = self::DYN_SPREAD;
                    $spread = true;
                } elseif ($spread && $el->key !== null) {
                    $need[] = self::DYN_SPREAD_SET;
                    break;
                }
            }
        }
        if ($user && $n instanceof \Compile\Mir\MethodCall_ && $n->direct === '' && $n->object->type->kind === Type::KIND_CELL && isset($byName[self::MRES])) {
            // a cell method call through the method-name table ({@see LowerCellObjects::cellTabCall}); user code only, as the
            // table serves user sites alone (a stdlib body is no body in the walk that collects the stdlib's demand)
            self::$cellCallNames[$n->method] = true;
            $need[] = self::MRES;
            $need[] = self::MMSG;
            $need[] = self::MMISS;
            $need[] = self::MMAGIC;
        }
        if ($n instanceof Call && self::hasSpread($n->args)) {
            // a spread into a call of a fixed-arity function: bound at run time through its thunk ({@see spreadCall})
            self::$fnLits[$n->function] = true;
        }
        if (($n instanceof \Compile\Mir\StaticCall_ && \strcasecmp($n->method, 'bind') === 0 && \strcasecmp(\ltrim($n->class, '\\'), 'Closure') === 0)
            || ($n instanceof \Compile\Mir\MethodCall_ && (\strcasecmp($n->method, 'bindTo') === 0 || \strcasecmp($n->method, 'call') === 0))) {
            $need[] = self::CLOSURE_BIND;
            if ($n instanceof \Compile\Mir\MethodCall_ && \strcasecmp($n->method, 'call') === 0) {
                self::$dynCalls = true;
                $need[] = self::DYN;
            }
        }
        $spreadM = ($n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\StaticCall_ || $n instanceof \Compile\Mir\NewObj) && self::hasSpread($n->args);
        if ($spreadM) {
            // a spread into a method call (a constructor too): through the method's thunk ({@see spreadMethod}), a table 1 row
            $mname = $n instanceof \Compile\Mir\NewObj ? '__construct' : $n->method;
            self::$strLits[$mname] = true;
            self::$litFrom[$mname][$from] = true;
            if ($n instanceof \Compile\Mir\StaticCall_) {
                self::$strLits[$n->class . '::' . $n->method] = true;
            }
            if ($n instanceof \Compile\Mir\NewObj) {
                self::$spreadNew[\strtolower(\ltrim($n->class, '\\'))] = true;
            }
        }
        if ($spreadM || ($n instanceof Invoke_ && ($n->argNames !== [] || self::hasSpread($n->args))) || ($n instanceof Call && self::hasSpread($n->args))) {
            // through the thunk with an argument array, a known closure too
            self::$dynCalls = true;
            self::$namedDyn = true;
            $need[] = self::DYN;
            $need[] = self::DYN_ARR;
            $need[] = self::DYN_SPREAD;
            $need[] = self::DYN_NAMED;
            $need[] = self::REST_EXTRA;
            foreach ($n->args as $a) {
                if ($a instanceof \Compile\Mir\Spread_ && $a->bound) {
                    $need[] = self::DYN_SPREAD_BOUND;
                }
            }
            if (self::spreadMayRef($n, $byName)) {
                // a spread into a by-ref parameter ({@see spreadByRef})
                $need[] = self::DYN_SPREAD_REF;
                $need[] = self::DYN_ARR_REF;
            }
        }
        if ($n instanceof Invoke_ && Type::isClosureLike($n->callee->type) && self::kind($n->callee->type) === 'o') {
            self::$knownInvokes[(string)$n->callee->type->class] = true;
        }
        if ($n instanceof Call && $n->function === 'set_exception_handler' && \count($n->args) === 1 && self::handlerName($n->args[0]) === ''
            && !($n->args[0] instanceof \Compile\Mir\NullConst)) {
            self::$dynCalls = true;
            $need[] = self::DYN;
            $need[] = self::XH_DISPATCH;
            $need[] = self::XH_STACK;
        }
        if ($n instanceof Call && $n->function === 'register_shutdown_function') {
            // its queue (prelude/native/shutdown.php) calls each callback dynamically, with a spread of its arguments
            self::$dynCalls = true;
            self::$namedDyn = true;
            \array_push($need, self::DYN, self::DYN_ARR, self::DYN_SPREAD, self::DYN_NAMED, self::REST_EXTRA, self::SHUTDOWN, self::IS_CALLABLE);
        }
        if ($n instanceof Call && $n->function === 'ob_start') {
            // the buffers drain after the shutdown queue, on every way out ({@see __nat_ob_start}); a handler is a callable
            self::$dynCalls = true;
            self::$namedDyn = true;
            \array_push($need, self::DYN, self::DYN_ARR, self::DYN_SPREAD, self::DYN_NAMED, self::REST_EXTRA, self::SHUTDOWN, '__mc_ob_shutdown', self::IS_CALLABLE);
        }
        if ($n instanceof Call && ($n->function === 'exit' || $n->function === 'die')) {
            $need[] = self::EXIT_ARG;
        }
        if ($n instanceof \Compile\Mir\MethodCall_ && \strcasecmp($n->method, '__invoke') === 0 && self::kind($n->object->type) !== 'o') {
            self::$dynCalls = true;
            $need[] = self::DYN;
        }
        if ($n instanceof Call && $n->function === 'is_callable') {
            self::$dynCalls = true;
            $need[] = self::IS_CALLABLE;
            if (\count($n->args) >= 3) {
                $need[] = self::CALLABLE_NAME;
                $need[] = self::CALLABLE_SYNTAX;
            }
        }
        foreach ($need as $x) {
            if (!isset($byName[$x]) && $collect) {
                $externs[$x] = true;
            }
        }
        if (!($n instanceof Closure_)) {
            return $need;
        }
        $fn = '__closure_' . (string)$n->id;
        /** @var Type[] $caps */
        $caps = [];
        foreach ($n->captures as $i => $c) {
            // a late-bound `$this` (a top-level closure Closure::bind fills) is a null object of the body's `$this` class
            $bt = $c instanceof NullConst ? (($byName[$fn] ?? null)?->params[$i]->type ?? null) : null;
            if (($n->captureByRef[$i] ?? false) && $c instanceof LoadLocal && isset($byName[$from]) && self::refBoundToProp($byName[$from]->body, $c->name)) {
                // a by-ref capture of a local bound to a property (`$p = &$this->proto; … use (&$p)`, Psr16Cache): the box
                // is the slot's, a cell once referenced ({@see trefScan}), whatever its declared class
                $caps[] = Type::cell();
                continue;
            }
            if (($n->captureByRef[$i] ?? false) && $c instanceof LoadLocal && self::kind($c->type) === '' && isset($byName[$from])) {
                // a by-ref capture of a name not yet assigned (`$f = function () use (&$f)`): the box holds what its stores put there
                $bt = self::storedType($byName[$from]->body, $c->name);
                $caps[] = $bt ?? $c->type;
                continue;
            }
            if (!($n->captureByRef[$i] ?? false) && $c instanceof LoadLocal && self::kind($c->type) === '' && isset($byName[$from])) {
                // a by-value capture of a name the front end left untyped (an arrow fn's own `$parent = …`, which php does
                // not capture): what the enclosing scope stores there, else a null cell ({@see closureNew})
                $caps[] = self::storedType($byName[$from]->body, $c->name) ?? Type::cell();
                continue;
            }
            $caps[] = $bt !== null && self::kind($bt) === 'o' ? $bt : $c->type;
        }
        $old = self::$cloCaps[$n->id] ?? null;
        if ($old !== null) {
            foreach ($old as $i => $t) {
                if (self::kind($t) !== self::kind($caps[$i])) {
                    throw new \RuntimeException('native: ' . $fn . ': unsupported closure literals with differing capture types');
                }
            }
            return [];
        }
        self::$cloCaps[$n->id] = $caps;
        /** @var string[] $names */
        $names = [];
        foreach ($n->captures as $c) {
            $names[] = $c instanceof LoadLocal ? $c->name : 'this';
        }
        self::$cloMeta[$n->id] = [$from, $n->line, $names];
        $out = [$fn];
        $cfd = $byName[$fn] ?? null;
        if ($cfd !== null) {
            $t = self::makeThunk($cfd, \count($caps), Type::obj($fn), '{closure}', 'closure');
            if ($t !== null) {
                $byName[$t->name] = $t;
                $out[] = $t->name;
            }
        }
        return $out;
    }

    /**
     * Can spread call `$n` reach a by-ref parameter? A function call: its callee's; a method call, or a closure whose
     * body the walk has not met yet: any user function with one (an over-approximation: only ever a demand).
     * @param array<string, FunctionDef> $byName
     */
    private static function spreadMayRef(Node $n, array $byName): bool
    {
        $fds = $n instanceof Call && isset($byName[$n->function]) ? [$byName[$n->function]] : $byName;
        foreach ($fds as $fd) {
            foreach ($fd->params as $p) {
                if ($p->byRef && !$fd->isPrelude && !isset(StdlibSource::$internal['f:' . \strtolower($fd->name)])) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Give every `unknown` read of local `$name` in `$n` type `$t` (a nested literal's captures included). */
    private static function retypeLoads(Node $n, string $name, Type $t): void
    {
        if ($n instanceof LoadLocal && $n->name === $name && $n->type->kind === Type::KIND_UNKNOWN) {
            $n->type = $t;
        }
        foreach ($n->children() as $c) {
            self::retypeLoads($c, $name, $t);
        }
    }

    /** The type of the first non-null store into local `$name` in `$n` (closures inside are their own functions). */
    private static function storedType(Node $n, string $name): ?Type
    {
        if ($n instanceof \Compile\Mir\StoreLocal && $n->name === $name && self::kind($n->type) !== '' && $n->type->kind !== Type::KIND_NULL) {
            return $n->type;
        }
        foreach ($n->children() as $c) {
            if ($c instanceof Closure_) {
                continue;
            }
            $t = self::storedType($c, $name);
            if ($t !== null) {
                return $t;
            }
        }
        return null;
    }

    /**
     * The method-name table's demand (docs/design/native/name-tables.md): for every name user code calls on a cell
     * receiver that enough live classes answer ({@see cellTabMin}), and `__call`, each live class's body of it gets a
     * thunk and an `nrt_mtab` row, incrementally (new names × every live class, new classes × the names so far). Returns
     * the new names to walk.
     * @param array<string, FunctionDef> $byName
     * @return string[]
     */
    private static function cellNameRound(array &$byName, ClassTable $ct): array
    {
        /** @var string[] $out */
        $out = [];
        if (self::$cellCallNames === [] || \str_contains((string)\getenv('NBE_OFF'), 'mtab')) {
            return $out;
        }
        /** @var array<string, bool> $failed method bodies no thunk can take */
        static $failed = [];
        if (self::$cellRoundN === 0) {
            $failed = [];
        }
        // the names the table serves: enough live classes answer them ({@see cellTabMin}); append-only, so the rounds stay incremental
        $min = self::cellTabMin();
        foreach (self::$cellCallNames as $m => $_) {
            $m = (string)$m;
            if (!isset(self::$cellTabNames[$m]) && self::cellLiveCount($ct, $m, $min) >= $min) {
                self::$cellTabNames[$m] = true;
            }
        }
        $names = \array_keys(self::$cellTabNames);
        $names[] = '__call';
        $nNames = \count($names);
        foreach ($ct->classes as $cd) {
            $c = $cd->name;
            // (an enum's methods keep the switch: a thunk's receiver is no enum case — {@see cellTabCover} sees the missing row)
            if ($cd->isAbstract || $cd->isStruct || $cd->isExternClass || !self::walkLive($c, $ct) || self::enumNamed($c) !== null) {
                continue;
            }
            $from = isset(self::$cellRoundCls[$c]) ? self::$cellRoundN : 0;
            if ($from >= $nNames) {
                continue;
            }
            self::$cellRoundCls[$c] = true;
            for ($i = $from; $i < $nNames; $i++) {
                $m = (string)$names[$i];
                $mfn = $ct->methodFn($c, $m);
                $mfd = $mfn === '' || isset($failed[$mfn]) ? null : ($byName[$mfn] ?? null);
                if ($mfd === null) {
                    if ($mfn !== '' && !isset($failed[$mfn]) && \getenv('NBE_SHARE_WHY') === '1') {
                        \fwrite(\STDERR, 'mtab-nobody ' . $mfn . "\n");
                    }
                    continue;
                }
                $th = self::$thunkOf[$mfn] ?? '';
                if ($th === '') {
                    $inst = \count($mfd->params) > 0 && $mfd->params[0]->name === 'this';
                    $t = self::makeThunk($mfd, $inst ? 1 : 0, $inst ? $mfd->params[0]->type : null, \ltrim($cd->display(), '\\') . '::' . $m, $inst ? 'method' : 'fn');
                    if ($t === null) {
                        if (\getenv('NBE_SHARE_WHY') === '1') {
                            \fwrite(\STDERR, 'mtab-nothunk ' . $mfn . "\n");
                        }
                        $failed[$mfn] = true;
                        continue;
                    }
                    $byName[$t->name] = $t;
                    $th = $t->name;
                    $out[] = $mfn;
                    $out[] = $th;
                }
                $rk = $c . "\0" . $m . "\0" . $th;
                if (!isset(self::$methTabSeen[$rk])) {
                    self::$methTabSeen[$rk] = true;
                    self::$methTab[] = [$c, $m, $th];
                }
            }
        }
        // ('__call' rides last: a new name lands before it next round, and is done for every class then)
        self::$cellRoundN = $nNames - 1;
        return $out;
    }

    /** {@see MemoryAbi::MTAB_MIN_CLASSES}, or `NBE_MTAB_MIN`. */
    private static function cellTabMin(): int
    {
        $e = \getenv('NBE_MTAB_MIN');
        return \is_string($e) && $e !== '' ? (int)$e : MemoryAbi::MTAB_MIN_CLASSES;
    }

    /**
     * The live non-abstract classes answering method `$m`, by its body or by `__call` (each an arm of the switch), counted
     * up to `$cap`.
     */
    private static function cellLiveCount(ClassTable $ct, string $m, int $cap): int
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ([$m, '__call'] as $h) {
            foreach ($ct->holdersOf($h) as $c => $_) {
                $c = (string)$c;
                $cd = $ct->classes[$c];
                if (!isset($seen[$c]) && !$cd->isAbstract && !$cd->isStruct && !$cd->isExternClass && self::walkLive($c, $ct)) {
                    $seen[$c] = true;
                    if (\count($seen) >= $cap) {
                        return $cap;
                    }
                }
            }
        }
        return \count($seen);
    }
    /**
     * After the walk: the method names called on a cell receiver that the method-name table serves ({@see $cellTabMemo}):
     * every live class answering the name (its body, else its `__call`) has a row whose thunk the walk reached.
     * @param array<string, bool|string> $seen
     */
    private static function cellTabCover(ClassTable $ct, array $seen): void
    {
        self::$cellTabMemo = [];
        if (self::$cellCallNames === [] || !isset($seen[self::MRES]) || !isset($seen[self::MMSG]) || !isset($seen[self::MMISS]) || !isset($seen[self::MMAGIC]) || \str_contains((string)\getenv('NBE_OFF'), 'mtab')) {
            return;
        }
        /** @var array<string, string> $rows `class\0lcname` → thunk */
        $rows = [];
        foreach (self::$methTab as [$c, $m, $th]) {
            if (isset($seen[$th])) {
                $rows[$c . "\0" . \strtolower($m)] ??= $th;
            }
        }
        /** @var string[] $live */
        $live = [];
        foreach ($ct->classes as $cd) {
            if (!$cd->isAbstract && !$cd->isStruct && !$cd->isExternClass && (self::walkLive($cd->name, $ct) || self::enumNamed($cd->name) !== null)) {
                $live[] = $cd->name;
            }
        }
        foreach (self::$cellTabNames as $m => $_) {
            $m = (string)$m;
            $l = \strtolower($m);
            if (isset(self::$cellTabMemo[$l])) {
                continue;
            }
            $ok = true;
            foreach ($live as $c) {
                $key = $ct->methodFn($c, $m) !== '' ? $l : ($ct->methodFn($c, '__call') !== '' ? '__call' : '');
                if ($key !== '' && !isset($rows[$c . "\0" . $key])) {
                    if (\getenv('NBE_SHARE_WHY') === '1') {
                        \fwrite(\STDERR, 'mtab-skip ' . $m . ': no row for ' . $c . ' (' . $ct->methodFn($c, $key) . ")\n");
                    }
                    $ok = false;
                    break;
                }
            }
            self::$cellTabMemo[$l] = $ok;
        }
    }

    /**
     * Once the walk has run dry in a program with dynamic calls: thunks for every function a string may name (the
     * program's own), for the methods string literals name on instantiated classes (callable arrays) and on
     * classes `'C::m'` literals name, and for `__invoke`. Returns the new names to walk (bodies and thunks).
     * A method named only by a computed string is callable when some user code builds a callable array with a
     * computed name ({@see $allMethods}: every method of the instantiated classes gets a thunk).
     * @param array<string, FunctionDef> $byName
     * @param array<string, bool> $externs
     * @return string[]
     */
    private static function callableRound(array &$byName, ClassTable $ct, bool $collect, array &$externs): array
    {
        foreach (self::$knownInvokes as $fn => $_) {
            if (!isset(self::$cloCaps[(int)\substr((string)$fn, 10)])) {
                // a known-closure call whose literal is not reachable (a Monomorphize clone kept the original's
                // type): the env is some other closure, called through its thunk
                self::$dynCalls = true;
                if (!isset($byName[self::DYN]) && $collect) {
                    $externs[self::DYN] = true;
                }
            }
        }
        $cellOut = self::cellNameRound($byName, $ct);
        if (NativeLib::$linked && isset($byName[self::DYN])) {
            // a library calls what the program names
            foreach (NativeLib::$imports as $rec) {
                self::$dynCalls = self::$dynCalls || $rec[1] === self::DYN || $rec[1] === self::DYN_ARR;
            }
        }
        if (!self::$dynCalls || NativeLib::$building) {
            // (a library's closures have their thunks; what else a name reaches is the program's to know)
            return $cellOut;
        }
        $dyn = isset($byName[self::DYN]) && !self::$dynSeen ? [self::DYN] : [];
        self::$dynSeen = true;
        $out = \array_merge($dyn, self::namedInternals($byName, $collect, $externs, $ct), $cellOut);
        /** @var array<string, bool> $classNames */
        $classNames = [];
        foreach ($ct->classes as $cd) {
            $classNames[$cd->name] = true;
        }
        foreach ($byName as $name => $fd) {
            $name = (string)$name;
            if (isset(self::$thunkOf[$name]) || $fd->isPrelude || ($fd->isExtern && !isset(NativeLib::$from[$name])) || self::hasClassPrefix($name, $classNames)
                || \str_starts_with($name, '__') || \str_contains($name, '$')
                || isset(StdlibSource::$internal['f:' . \strtolower($name)]) || isset(StdlibSource::$ownStd[\strtolower($name)]) || self::defersToBuiltin($fd)) {
                continue;
            }
            $t = self::makeThunk($fd, 0, null, $name, 'fn');
            if ($t !== null) {
                $byName[$t->name] = $t;
                self::$fnTab[\strtolower($name)] = $t->name;
                $out[] = $name;
                $out[] = $t->name;
            } else {
                foreach (self::$strLits as $lit => $_) {
                    if (\strcasecmp(\ltrim((string)$lit, '\\'), $name) === 0) {
                        if (!self::refused($name, 'native: ' . $name . ': unsupported dynamic call target (its signature takes no cells)')) {
                            throw new \RuntimeException('native: ' . $name . ': unsupported dynamic call target (its signature takes no cells)');
                        }
                    }
                }
            }
        }
        /** @var array<string, bool> $classes class → named by a static literal */
        $classes = [];
        foreach (self::$newClasses as $c => $_) {
            $classes[(string)$c] = false;
        }
        /** @var array<string, string> $lcClass */
        $lcClass = [];
        foreach ($ct->classes as $cd) {
            $lcClass[\strtolower(\ltrim($cd->display(), '\\'))] = $cd->name;
        }
        /** @var array<string, bool> $names */
        $names = [];
        foreach (self::$strLits as $lit => $_) {
            $lit = (string)$lit;
            $p = \strpos($lit, '::');
            if ($p !== false) {
                $c = $lcClass[\strtolower(\ltrim(\substr($lit, 0, $p), '\\'))] ?? '';
                if ($c !== '') {
                    $classes[$c] = true;
                    $names[\substr($lit, $p + 2)] = true;
                }
            } elseif (isset($lcClass[\strtolower(\ltrim($lit, '\\'))])) {
                $classes[$lcClass[\strtolower(\ltrim($lit, '\\'))]] = true;
                // a class's name may be a method's too (`$o->m(...$a)` beside class `M`)
                $names[$lit] = true;
            } else {
                $names[$lit] = true;
            }
        }
        $names['__invoke'] = true;
        // the fallbacks of a callable array naming a method the class lacks
        $names['__call'] = true;
        $names['__callStatic'] = true;
        /** @var array<string, bool> $lcNames */
        $lcNames = [];
        foreach ($names as $nm => $_) {
            $lcNames[\strtolower((string)$nm)] = true;
        }
        foreach ($classes as $c => $static) {
            if (!$ct->has($c)) {
                continue;
            }
            // a prelude class (mysqli, ArrayObject): only the methods a literal names, never "every method" nor a magic one
            // (`__construct` named for ReflectionMethod would compile every instantiated prelude class's constructor)
            $prelude = $ct->classes[$c]->isPreludeClass;
            if ($static) {
                self::$staticClasses[$c] = true;
            }
            /** @var array<string, bool> $declared method names of $c and its parents that a literal names (php: any case) */
            $declared = [];
            for ($k = $c; $k !== '' && $ct->has($k); $k = $ct->classes[$k]->parent) {
                foreach ($ct->classes[$k]->methodNames as $mn => $_) {
                    if ((isset($lcNames[\strtolower((string)$mn)]) && !($prelude && \str_starts_with((string)$mn, '__'))) || (self::$allMethods && (!$static || isset(self::$newClasses[$c])) && !$prelude)
                        || (\strcasecmp((string)$mn, '__construct') === 0 && isset(self::$spreadNew[\strtolower(\ltrim($ct->classes[$c]->display(), '\\'))]))) {
                        $declared[(string)$mn] = true;
                    }
                }
            }
            foreach ($declared as $m => $_) {
                $m = (string)$m;
                $mfn = $ct->methodFn($c, $m);
                $mfd = $mfn === '' ? null : ($byName[$mfn] ?? null);
                if ($mfd === null) {
                    continue;
                }
                $inst = \count($mfd->params) > 0 && $mfd->params[0]->name === 'this';
                $th = self::$thunkOf[$mfn] ?? '';
                if ($th === '') {
                    $t = self::makeThunk($mfd, $inst ? 1 : 0, $inst ? $mfd->params[0]->type : null,
                        \ltrim($ct->classes[$c]->display(), '\\') . '::' . $m, $inst ? 'method' : 'fn');
                    if ($t === null && !$prelude && !self::internalFn($mfd) && isset($lcNames[\strtolower($m)]) && self::nameable($ct, $c, $m)) {
                        // a user method a literal names that no thunk can take: refused, not php's "undefined method" at run time
                        if (!self::refused($mfn, 'native: ' . $mfn . ': unsupported dynamic call target (its signature takes no cells)')) {
                            throw new \RuntimeException('native: ' . $c . '::' . $m . ': unsupported dynamic call target (its signature takes no cells)');
                        }
                        continue;
                    }
                    if ($t === null) {
                        continue;
                    }
                    $byName[$t->name] = $t;
                    $th = $t->name;
                    $out[] = $mfn;
                    $out[] = $th;
                }
                $rk = $c . "\0" . $m . "\0" . $th;
                if (!isset(self::$methTabSeen[$rk])) {
                    self::$methTabSeen[$rk] = true;
                    self::$methTab[] = [$c, $m, $th];
                }
            }
        }
        return $out;
    }

    /**
     * Internal functions a string literal of the program names: a stdlib / prelude body gets a thunk (one not loaded
     * yet is a demand of the next front-end round), a native builtin a typed wrapper ({@see BI_SIGS}) first.
     * @param array<string, FunctionDef> $byName
     * @param array<string, bool> $externs
     * @return string[]
     */
    private static function namedInternals(array &$byName, bool $collect, array &$externs, ClassTable $ct): array
    {
        /** @var string[] $out */
        $out = [];
        if (isset($byName['__mc_closure_from']) && (isset(self::$strLits['fromCallable']) || isset(self::$strLits['fromcallable']))) {
            // `['Closure', 'fromCallable']` named as a run-time callable (a DI factory): its thunk is this helper's ({@see __nat_closure_static})
            self::$fnLits['__mc_closure_from'] = true;
        }
        $names = self::$fnLits + CallableFlow::solve($byName, $ct, self::$strLits);
        if (self::$strCallee) {
            foreach (self::BI_SIGS as $bn => $_) {
                $names[$bn] = true;
            }
        }
        if (self::$userStrCallee) {
            foreach (Routes::BI_WRAPS as $bn) {
                $names[$bn] = true;
            }
        }
        foreach ($names as $lit => $_) {
            $lit = (string)$lit;
            $lc = \strtolower(\ltrim($lit, '\\'));
            // a `__` name only user DATA spells (the compiler's own `__mir_dump_object` tables) is no callable: php reserves the prefix
            if ($lc === '' || isset(self::$fnTab[$lc]) || (\str_starts_with($lc, '__') && !isset(self::$fnLits[$lit])) || \str_contains($lc, '::') || \preg_match('/^[a-z_][a-z0-9_\\\\$]*$/', $lc) !== 1) {
                continue;
            }
            $sig = self::BI_SIGS[$lc] ?? null;
            if (isset($byName['__nat_bi_' . $lc]) && \in_array($lc, Routes::BI_WRAPS, true)) {
                // a builtin with optional / variadic parameters: its php-signature wrapper (prelude/native/callables.php)
                $fd = $byName['__nat_bi_' . $lc];
            } elseif ($sig !== null) {
                $w = '__nat_bi_' . $lc;
                if (!isset($byName[$w])) {
                    $params = [];
                    $args = [];
                    foreach ($sig[0] as $i => $k) {
                        $t = self::sigType($k);
                        $params[] = new Param('v' . (string)$i, $t);
                        $args[] = new LoadLocal('v' . (string)$i, $t);
                    }
                    $rt = self::sigType($sig[1]);
                    $byName[$w] = new FunctionDef($w, $params, $rt, new Block([new Return_(new Call($lc, $args, $rt), Type::void())], Type::void()));
                }
                $fd = $byName[$w];
            } else {
                $fd = $byName[$lc] ?? null;
                if ($fd === null || ($fd->isExtern && $fd->ffiSymbol === null)) {
                    if ($collect && !isset($externs[$lc]) && \getenv('NBE_EXTERN_TRACE') === '1') {
                        // debug: a name the thunk table takes that no unit defines, and where its literal sits
                        \fwrite(\STDERR, 'extern ' . $lc . ' <- thunk' . (isset(self::$fnLits[$lit]) ? ' (callee literal)' : '') . ' <- '
                            . \implode(',', \array_slice(\array_keys(self::$litFrom[$lit] ?? []), 0, 4)) . "\n");
                    }
                    if ($collect) {
                        $externs[$lc] = true;
                    }
                    continue;
                }
                if ($fd->isExtern || $fd->ffiSymbol !== null || isset(self::BUILTIN_SET[$lc]) || isset(self::NAT[$lc]) || isset(self::GEN_NAT[$lc]) || isset(self::FIB_NAT[$lc]) || self::reflNat($lc)) {
                    continue;
                }
            }
            $t = self::makeThunk($fd, 0, null, $lc, 'fn');
            if ($t !== null) {
                $byName[$t->name] = $t;
                self::$fnTab[$lc] = $t->name;
                $out[] = $fd->name;
                $out[] = $t->name;
            }
        }
        return $out;
    }

    /** @param Node[] $args */
    private static function hasSpread(array $args): bool
    {
        foreach ($args as $a) {
            if ($a->kind === Node::KIND_SPREAD) {
                return true;
            }
        }
        return false;
    }

    /** Builtins a string may name: parameter classes and result class (s string, i int, f float, b bool, c mixed). */
    private const BI_SIGS = ['strlen' => [['s'], 'i'], 'strtoupper' => [['s'], 's'], 'strtolower' => [['s'], 's'],
        'ord' => [['s'], 'i'], 'chr' => [['i'], 's'], 'intval' => [['c'], 'i'], 'floatval' => [['c'], 'f'],
        'is_int' => [['c'], 'b'], 'is_float' => [['c'], 'b'], 'is_string' => [['c'], 'b'], 'is_bool' => [['c'], 'b'],
        'is_null' => [['c'], 'b'], 'is_array' => [['c'], 'b'], 'is_object' => [['c'], 'b'], 'is_callable' => [['c'], 'b'], 'sqrt' => [['f'], 'f'],
        'floor' => [['f'], 'f'], 'ceil' => [['f'], 'f'], 'abs' => [['c'], 'c'], 'sizeof' => [['c'], 'i'],
        'intdiv' => [['i', 'i'], 'i'], 'count' => [['c'], 'i'],
        'max' => [['c', 'c'], 'c'], 'min' => [['c', 'c'], 'c'], 'str_repeat' => [['s', 'i'], 's'],
        'current' => [['a'], 'c'], 'pos' => [['a'], 'c'], 'key' => [['a'], 'c']];

    private static function sigType(string $k): Type
    {
        return $k === 's' ? Type::string_() : ($k === 'i' ? Type::int_() : ($k === 'f' ? Type::float_() : ($k === 'b' ? Type::bool_() : ($k === 'a' ? Type::vec(Type::cell()) : Type::cell()))));
    }

    /** @param string[] $prefixes */
    /**
     * Can a literal name method `$m` of `$c` as a callable? A private method only from code of its declaring class
     * (php's callable scope): a literal in a function of that class, a closure, or a static default.
     */
    private static function nameable(ClassTable $ct, string $c, string $m): bool
    {
        $meta = $ct->classes[$c]->methodMeta[$m] ?? null;
        if ($meta === null || $meta->visibility !== 'private') {
            return true;
        }
        $own = ($meta->declaringClass !== '' ? $meta->declaringClass : $c) . '__';
        foreach (self::$litFrom as $lit => $froms) {
            $lit = (string)$lit;
            $p = \strpos($lit, '::');
            if (\strcasecmp($p === false ? $lit : \substr($lit, $p + 2), $m) !== 0) {
                continue;
            }
            foreach ($froms as $from => $_) {
                $from = (string)$from;
                if ($from === '*' || \str_starts_with($from, $own) || \str_starts_with($from, '__closure')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Does `$s` start with `C__` for a class `C` (a method's function name)? One probe per `__` of the name, not one
     * `str_starts_with` per class of the program per function.
     * @param array<string, bool> $classNames
     */
    private static function hasClassPrefix(string $s, array $classNames): bool
    {
        for ($i = \strpos($s, '__'); $i !== false; $i = \strpos($s, '__', $i + 1)) {
            if (isset($classNames[\substr($s, 0, $i)])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The dynamic entry of `$fd` (`$skip` leading params are not the caller's: captures, `$this`): params
     * `(__env, __argc, __argv)`, the locals `__a0..` loaded from argv ({@see thunkEntry}), body `return box(call)`;
     * null when its signature cannot take cells (a by-ref variadic, a default that is not a constant). A by-ref
     * parameter binds the box of a REF cell argument ({@see thunkEntry}).
     */
    private static function makeThunk(FunctionDef $fd, int $skip, ?Type $env, string $display, string $how): ?FunctionDef
    {
        $user = \array_slice($fd->params, $skip);
        // a variadic parameter takes the arguments past the fixed ones, packed ({@see packRest})
        $rest = $user !== [] && $user[\count($user) - 1]->variadic ? \array_pop($user) : null;
        if ($rest !== null && ($rest->byRef || self::kind($rest->type) !== 'a' || (!self::cellElems($rest->type) && !self::typedElems($rest->type) && self::enumArrayParam($rest->type) === null))) {
            // ponytail: a by-ref parameter needs the call site to bind a reference at run time (M6)
            return null;
        }
        $req = 0;
        /** @var array<int, Node> $defaults */
        $defaults = [];
        $rk = $fd->returnType->kind;
        if ($rk === Type::KIND_ARRAY && self::enumElems($fd->returnType) && ($fd->returnType->element === null || self::enumOf($fd->returnType->element) === null)) {
            // ponytail: a nested enum array has no cell form yet (LowerCells::boxNode converts one level)
            return null;
        }
        if (self::kind($fd->returnType) === '' && $rk !== Type::KIND_VOID && $rk !== Type::KIND_NULL && $rk !== Type::KIND_UNKNOWN) {
            return null;
        }
        /** @var array<int, bool> $refs */
        $refs = [];
        foreach ($user as $i => $p) {
            if ($p->variadic || self::kind($p->type) === '' || (!$p->byRef && $p->type->isArray() && !self::cellElems($p->type) && !self::typedElems($p->type) && self::enumArrayParam($p->type) === null)) {
                return null;
            }
            if ($p->byRef) {
                // the box holds a cell: a cell param binds it, a typed one converts through a scratch (LowerRefs::refConvert)
                $pk = self::kind($p->type);
                if (!($pk === 'c' || (!RefPlan::keeps($fd, $p) && ($pk === 'i' || $pk === 'f' || $pk === 's' || ($pk === 'a' && (self::cellElems($p->type) || (self::typedElems($p->type) && !$p->refOut))))))) {
                    return null;
                }
                $refs[$i] = true;
            }
            $d = $p->default;
            if ($d === null) {
                // (php: a default before a required parameter is none)
                $defaults = [];
                $req = $i + 1;
                continue;
            }
            if (!self::thunkDefault($d)) {
                return null;
            }
            $defaults[$i] = $d;
        }
        /** @var Param[] $params */
        $params = [new Param('__env', $env ?? Type::int_()), new Param('__argc', Type::int_()), new Param('__argv', Type::int_())];
        /** @var Node[] $args */
        $args = [];
        /** @var string[] $names */
        $names = [];
        foreach ($user as $i => $p) {
            $args[] = new LoadLocal('__a' . (string)$i, Type::cell());
            $names[] = $p->name;
        }
        if ($rest !== null) {
            // named arguments no parameter names ride in beside the positional rest ({@see __nat_call_arr})
            $args[] = new Call(self::REST_EXTRA, [new Call('__nat_argv_rest', [new LoadLocal('__argc', Type::int_()), new LoadLocal('__argv', Type::int_()),
                new \Compile\Mir\IntConst(\count($user), Type::int_())], Type::cell())], Type::cell());
        }
        $rt = $fd->returnType;
        if ($how === 'closure') {
            $call = new Invoke_(new LoadLocal('__env', $env ?? Type::int_()), $args, $rt);
        } elseif ($how === 'method') {
            $call = new Call($fd->name, \array_merge([new LoadLocal('__env', $env ?? Type::int_())], $args), $rt);
        } else {
            $call = new Call($fd->name, $args, $rt);
        }
        // an unknown result: a body that returns no value (Lower refuses a value of unknown class)
        $void = $rt->kind === Type::KIND_VOID || $rt->kind === Type::KIND_NULL || $rt->kind === Type::KIND_UNKNOWN;
        /** @var Node[] $stmts */
        $stmts = [];
        if ($fd->usesFuncArgs) {
            // func_get_args(): the written count and the arguments past the parameters, pushed right before the call
            $stmts[] = new Call('__nat_fa_push', [new LoadLocal('__argc', Type::int_()), new LoadLocal('__argv', Type::int_()),
                new \Compile\Mir\IntConst($rest === null ? \count($user) : -1, Type::int_())], Type::int_());
        }
        if ($void) {
            $stmts[] = $call;
            $stmts[] = new Return_(new NullConst(Type::null_()), Type::void());
        } else {
            $stmts[] = new Return_($call, Type::void());
        }
        $body = new Block($stmts, Type::void());
        $name = $fd->name . '$t';
        $t = new FunctionDef($name, $params, Type::cell(), $body);
        self::$thunks[$name] = [$req, \count($user), $defaults, $display, $names, $rest !== null, $refs];
        if (RefPlan::retBox($fd)) {
            self::$refThunks[$name] = $fd;
        }
        self::$thunkOf[$fd->name] = $name;
        return $t;
    }

    /**
     * A default a thunk can evaluate when the argument is not passed: a constant, or an expression over no variable
     * (`new Box()`, `[1, 2]`) evaluated in the thunk, php's callee-side evaluation, its value released on exit.
     */
    private static function thunkDefault(Node $d): bool
    {
        /** @var Node[] $st */
        $st = [$d];
        while ($st !== []) {
            $n = \array_pop($st);
            if ($n instanceof LoadLocal || $n instanceof Closure_ || $n instanceof \Compile\Mir\StoreLocal) {
                return false;
            }
            foreach ($n->children() as $c) {
                if ($c !== null) {
                    $st[] = $c;
                }
            }
        }
        return true;
    }

    /** A thunk default that is not a constant: its evaluated value is owned ({@see thunkDefault}). */
    private static function ownedDefault(Node $d): bool
    {
        return !($d instanceof \Compile\Mir\IntConst || $d instanceof \Compile\Mir\FloatConst || $d instanceof \Compile\Mir\StringConst
            || $d instanceof \Compile\Mir\BoolConst || $d instanceof NullConst);
    }

    // ── closure bodies and thunks: prologues ──────────────────────────

    /** Capture types when `$fd` is a closure body this program makes, else null.
     * @return Type[]|null
     */
    private static function closureCaps(FunctionDef $fd): ?array
    {
        if (!\str_starts_with($fd->name, '__closure_')) {
            return null;
        }
        $id = \substr($fd->name, 10);
        if (!\ctype_digit($id)) {
            return null;
        }
        return self::$cloCaps[(int)$id] ?? null;
    }

    /**
     * A closure body's leading params: `env`, then each capture loaded from its word (a borrow the env owns).
     * Returns how many MIR params it took.
     * @param Type[] $caps
     */
    private function closureEntry(FunctionDef $fd, array $caps, int &$ng): int
    {
        $env = $this->f->newVreg();
        $this->emit(new LirOp('param', $env, [], $ng++));
        $this->cloEnv = $env;
        foreach ($caps as $i => $t) {
            $p = $fd->params[$i] ?? null;
            $k = self::kind($t);
            if ($p !== null && $p->name === 'this' && $k === 'c' && self::kind($p->type) === 'o' && !$p->byRef) {
                // a closure a static method makes (symfony Ask::tryFrom) captures no object: its `$this` word is a cell
                // (null until Closure::bind gives it one), the body reads the class it is written in — the payload
                $this->localKind['this'] = 'o';
                $this->paramNames['this'] = true;
                $w = $this->f->newVreg();
                $this->emit(new LirOp('ld', $w, [$env], MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i));
                $this->emit(new LirOp('mov', $this->local('this'), [$this->aluK('andi', $w, MemoryAbi::CELL_PAYLOAD_MASK)]));
                continue;
            }
            // a by-ref capture the front end widened to a cell inside the body only: the box is the OUTER variable's, so
            // its class is the capture's (the body's loads are retyped below; a store of another class is refused there)
            $boxWide = $p !== null && $p->byRef && $k !== 'c' && self::kind($p->type) === 'c';
            if ($p === null || $k === '' || (!$boxWide && $p->type->kind !== Type::KIND_UNKNOWN && self::kind($p->type) !== $k)) {
                $this->reject('closure capture ' . (string)$i, $t->toString() . ' param ' . ($p === null ? 'none' : $p->type->toString()));
            }
            $this->localKind[$p->name] = $k;
            $this->paramNames[$p->name] = true;
            if ($p->byRef) {
                // a by-ref capture: the word is the box the literal took a count on (the env owns it); {@see RefPlan} keeps it
                $a = $this->f->newVreg();
                $this->emit(new LirOp('ld', $a, [$env], MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i));
                $this->refAddr[$p->name] = $a;
                $this->rp->binding[$p->name] = $t;
                // the front end leaves the body's reads of a name captured before its first store untyped (`use (&$f)`)
                self::retypeLoads($fd->body, $p->name, $t);
                continue;
            }
            if ($this->isRef($p->name)) {
                // a by-value capture a reference is taken to (a dynamic call some target of which keeps it: symfony
                // ContractsTrait's `$pool`): the word in a temp, boxed at entry as a by-value param is
                $tmp = '__pa' . (string)$this->biTmp++;
                $this->localKind[$tmp] = $k;
                $this->paramBoxes[$p->name] = [$tmp, $t];
                if ($k !== 'c' && self::readsAsCell($fd->body, $p->name)) {
                    // the front end widened the name to a cell (its entry box store): the box holds the value boxed
                    $this->localKind[$p->name] = 'c';
                }
                $this->emit(new LirOp($k === 'f' ? 'ldf' : 'ld', $this->local($tmp), [$env], MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i));
                continue;
            }
            $l = $this->local($p->name);
            $this->emit(new LirOp($k === 'f' ? 'ldf' : 'ld', $l, [$env], MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i));
        }
        return \count($caps);
    }

    /**
     * A thunk's entry: php's ArgumentCountError below the required count ("passed in F on line N" from the call
     * site record {@see dynSite}); each `__aN` is argv's cell N (borrowed from the caller) when passed, else its
     * default; with named dynamic calls in the program, the not-passed mark ({@see MemoryAbi::CELL_UNDEF_ARG})
     * takes the default too, or raises php's "Argument #N ($x) not passed".
     */
    private function thunkEntry(FunctionDef $fd): void
    {
        [$req, $m, $defaults, $display, $names] = self::$thunks[$fd->name];
        $refs = self::$thunks[$fd->name][6];
        $argc0 = $this->locals['__argc'];
        $this->thunkSpread = $refs !== [] ? $this->aluK('andi', $this->aluK('lsri', $argc0, 40), 1) : -1;
        $this->thunkRefRet = isset(self::$refThunks[$fd->name]) && self::retBoxKind(self::$refThunks[$fd->name]) === 'c'
            ? $this->aluK('andi', $argc0, MemoryAbi::THUNK_REF_ARGC) : -1;
        $this->emit(new LirOp('mov', $argc0, [$this->aluK('andi', $argc0, self::SPREAD_ARGC - 1)]));
        foreach ($refs as $i => $_) {
            // every exit (a raise below included) gives back the box of each by-ref param: none yet
            $name = '__a' . (string)$i;
            $a = $this->f->newVreg();
            $this->emit(new LirOp('const', $a, [], 0));
            $this->refAddr[$name] = $a;
            $this->refOwn[$name] = $a;
            $this->rp->addressed[$name] = true;
            $this->rp->kept[$name] = true;
            $this->rp->binding[$name] = Type::cell();
            unset($this->rp->spilled[$name]);
        }
        /** @var array<int, int> $ownAt */
        $ownAt = [];
        foreach ($defaults as $i => $d) {
            if (!isset($refs[$i]) && self::ownedDefault($d)) {
                // null until the default is evaluated: every exit (a raise below included) drops it
                $ownAt[$i] = $this->f->newVreg();
                $this->emit(new LirOp('const', $ownAt[$i], [], MemoryAbi::CELL_NULL));
                $this->thunkOwn[] = $ownAt[$i];
            }
        }
        if ($display === '{closure}' && \preg_match('/^__closure_(\d+)\$t$/', $fd->name, $mm) === 1) {
            $display = $this->cloDisplay((int)$mm[1]);
        }
        $argc = $this->locals['__argc'];
        $argv = $this->locals['__argv'];
        $this->dynSiteRec('');
        for ($n = 0; $n < $req; $n++) {
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$argc], $n, true, '', 'eq', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            // the message in parts: a thunk per function and a count per parameter would each spell it whole
            $this->raiseParts('ArgumentCountError', [[$this->lit('Too few arguments to function '), 's'], [$this->lit($display), 's'],
                [$this->lit('(), ' . (string)$n . ' passed'), 's'], [$this->ldw($this->ldw($this->adrSym(self::DYN_SITE), 0), 0), 's'],
                [$this->lit(' and ' . ($m > $req ? 'at least ' : 'exactly ') . (string)$req . ' expected'), 's']]);
            $this->cur = $saved;
            $this->start($ok);
        }
        for ($i = 0; $i < $m; $i++) {
            $name = '__a' . (string)$i;
            $this->localKind[$name] = 'c';
            $this->paramNames[$name] = true;
            if (isset($refs[$i])) {
                $this->thunkRefArg($i, $name, $defaults[$i] ?? null, $display . '(): Argument #' . (string)($i + 1) . ' ($' . $names[$i] . ')');
                continue;
            }
            $l = $this->local($name);
            $d = $defaults[$i] ?? null;
            $have = $this->f->newBlock();
            $miss = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$argc], $i, true, '', 'gt', $have->id, $miss->id));
            $this->start($have);
            $this->emit(new LirOp('ld', $l, [$argv], 8 * $i));
            if (Program::$refCells) {
                // a by-value parameter of a spread that made references ({@see DYN_ARR_REF}): the reference's value
                $this->emit(new LirOp('mov', $l, [$this->cellElemRead($l)]));
            }
            if (self::$namedDyn) {
                $undef = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$l, $this->kInt(MemoryAbi::CELL_UNDEF_ARG)], 0, false, '', 'eq', $undef->id, $join->id));
                $this->start($undef);
                if ($d === null) {
                    $this->raise('ArgumentCountError', $this->lit($display . '(): Argument #' . (string)($i + 1) . ' ($' . $names[$i] . ') not passed'), false);
                    $this->start($this->f->newBlock());
                }
                $this->br($miss);
            } else {
                $this->br($join);
            }
            if ($d !== null && self::ownedDefault($d)) {
                // an evaluated default: the thunk owns it until it returns ({@see refExit})
                $this->start($miss);
                $c = $this->boxNode($d)[0];
                $this->emit(new LirOp('mov', $ownAt[$i], [$c]));
                $this->emit(new LirOp('mov', $l, [$c]));
                $this->start($join);
                continue;
            }
            $this->start($miss);
            // past argc: below the required count raised above, so a default or (unread) null
            $this->emit(new LirOp('mov', $l, [$d === null ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->boxNode($d)[0]]));
            $this->start($join);
        }
    }

    /**
     * The argument positions at which a user-code dynamic call `$f($x)` in `$fd` hands a variable by reference: some
     * thunk of the program takes that parameter by reference (php's ZEND_SEND_VAR_EX decides per target at run time).
     * An internal caller (prelude / stdlib, a thunk) passes values: none.
     * `$closure` (a callee typed Closure): only closure literals and first-class callables can be the target, unless
     * the program builds a Closure from a run-time value (`Closure::fromCallable($name)`).
     * @return array<int, int> position → the fewest arguments a target taking it by reference requires
     */
    public static function dynRefPos(FunctionDef $fd, bool $closure = false): array
    {
        $closure = $closure && !self::$closureFromAny;
        $base = \strtolower(\explode('$', $fd->name)[0]);
        if (NativeLib::$building && !$fd->isPrelude && !\str_ends_with($fd->name, '$t')) {
            // any callable of the program
            return \array_fill(0, 16, 0);
        }
        if ($base === 'array_walk' || $base === 'array_walk_recursive') {
            // php's array_walk hands its callback the element by reference (the key and the extra by value)
            return [0 => 0];
        }
        if (self::internalFn($fd) || \str_ends_with($fd->name, '$t')) {
            // other internal callers pass values
            return [];
        }
        // position → the fewest arguments a thunk taking it by reference requires: a call passing fewer has no such target
        // (the same for every user function while the thunk table stands: computed once per table)
        $ck = ($closure ? 'c' : 'a') . (string)\count(self::$thunks);
        if (isset(self::$refPosCache[$ck])) {
            return self::$refPosCache[$ck];
        }
        $out = NativeLib::$refArgs;
        foreach (self::$thunks as $tn => $t) {
            if ($closure && !\str_starts_with((string)$tn, '__closure_')) {
                continue;
            }
            foreach ($t[6] as $i => $_) {
                $out[$i] = \min($out[$i] ?? \PHP_INT_MAX, (int)$t[0]);
                if ((self::$refTrace ??= \getenv('NBE_DYNREF_TRACE') === '1') && !isset(self::$traced[(string)$tn . '#' . (string)$i])) {
                    self::$traced[(string)$tn . '#' . (string)$i] = true;
                    // debug (NBE_DYNREF_TRACE=1): the thunks that make a dynamic call's argument a REF cell
                    \fwrite(\STDERR, 'dynref: ' . (string)$tn . ' #' . (string)$i . ' requires ' . (string)$t[0] . "\n");
                }
            }
        }
        self::$refPosCache[$ck] = $out;
        return $out;
    }

    /** @var array<string, array<int, int>> {@see dynRefPos} by variant and thunk count */
    private static array $refPosCache = [];
    private static ?bool $refTrace = null;
    /** The program reaches `Closure::fromCallable` of a run-time value (`__mc_closure_from`): a Closure may wrap any function */
    public static bool $closureFromAny = false;
    /** @var array<string, bool> */
    private static array $traced = [];

    /** @var array<string, bool> closures (`__closure_N`) a prelude / stdlib function creates: internal code too */
    private static array $internalClo = [];

    /** Prelude / stdlib code (a Monomorphize clone, a method of an internal class, a closure one of them creates). */
    private static function internalFn(FunctionDef $fd): bool
    {
        $base = \strtolower(\explode('$', $fd->name)[0]);
        return $fd->isPrelude || isset(self::$internalClo[$base]) || StdlibSource::owns($fd->name) || isset(StdlibSource::$ownStd[$base]);
    }

    /** Is `$c::$prop` declared readonly (on `$c` or an ancestor)? */
    private function readonlyProp(string $c, string $prop): bool
    {
        for ($k = $c; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
            if ($this->ct->classes[$k]->propertyReadonly[$prop] ?? false) {
                return true;
            }
        }
        return false;
    }

    /** @var array<int, bool> dynamic calls (spl_object_id) whose callee the front end typed Closure, noted before {@see eraseCallables} */
    private static array $closureInvokes = [];

    /** A dynamic call of a callee typed Closure (a closure literal's class, `Closure`). */
    public static function closureCallee(Invoke_ $n): bool
    {
        return isset(self::$closureInvokes[\spl_object_id($n)]) || self::closureTyped($n->callee->type);
    }

    /**
     * The dynamic calls whose callee can only hold a Closure ({@see closureCallee}): a closure literal's class, a property
     * its class declares `Closure` / `?Closure` (the front end types `callable` the same, so the hint decides), or a
     * local only such values are stored into (the front end's spill of `($this->f)(…)`).
     */
    private static function noteClosureInvokes(Module $m): void
    {
        self::$closureInvokes = [];
        /** @var array<string, array<string, bool>> $props property → classes declaring it Closure */
        $props = [];
        foreach ($m->classes as $cn => $cd) {
            foreach ($cd->propertyMeta as $pn => $pm) {
                if (\strtolower(\ltrim($pm->typeHint, '?\\')) === 'closure') {
                    $props[(string)$pn][\strtolower((string)$cn)] = true;
                }
            }
        }
        foreach ($m->functions as $fd) {
            /** @var array<string, bool> $locals stored Closure-only values */
            $locals = [];
            /** @var array<string, bool> $other stored anything else */
            $other = [];
            /** @var Invoke_[] $invokes */
            $invokes = [];
            /** @var Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $x = \array_pop($st);
                if ($x instanceof \Compile\Mir\StoreLocal) {
                    if (self::closureOnly($x->value, [], $props)) {
                        $locals[$x->name] = true;
                    } else {
                        $other[$x->name] = true;
                    }
                } elseif ($x instanceof Invoke_) {
                    $invokes[] = $x;
                }
                foreach ($x->children() as $c) {
                    if ($c !== null) {
                        $st[] = $c;
                    }
                }
            }
            foreach ($fd->params as $p) {
                $other[$p->name] = true;
            }
            foreach ($invokes as $iv) {
                if (self::closureOnly($iv->callee, \array_diff_key($locals, $other), $props)) {
                    self::$closureInvokes[MirFixups::note($iv)] = true;
                }
            }
        }
    }

    /**
     * Can `$v` only be a Closure ({@see noteClosureInvokes})?
     * @param array<string, bool> $locals
     * @param array<string, array<string, bool>> $props
     */
    private static function closureOnly(Node $v, array $locals, array $props): bool
    {
        if (self::closureTyped($v->type) || $v instanceof \Compile\Mir\Closure_) {
            return true;
        }
        if ($v instanceof LoadLocal) {
            return isset($locals[$v->name]);
        }
        return $v instanceof \Compile\Mir\PropertyAccess_ && $v->object->type->kind === Type::KIND_OBJ
            && isset($props[$v->property][\strtolower(\ltrim((string)$v->object->type->class, '\\'))]);
    }

    /** A closure literal's own class (`callable` and `Closure` hints are both KIND_CLOSURE: not this) */
    private static function closureTyped(Type $t): bool
    {
        return $t->kind === Type::KIND_OBJ && \str_starts_with((string)$t->class, '__closure_');
    }
    /** Does a dynamic call of `$fns` hand a variable by reference ({@see dynRefPos})? Then the program has REF cells. @param FunctionDef[] $fns */
    public static function dynRefUsed(array $fns): bool
    {
        self::$internalClo = [];
        do {
            $grew = false;
            foreach ($fns as $fd) {
                if (!self::internalFn($fd)) {
                    continue;
                }
                /** @var Node[] $st */
                $st = [$fd->body];
                while ($st !== []) {
                    $n = \array_pop($st);
                    if ($n instanceof Closure_ && !isset(self::$internalClo['__closure_' . (string)$n->id])) {
                        self::$internalClo['__closure_' . (string)$n->id] = true;
                        $grew = true;
                    }
                    foreach ($n->children() as $c) {
                        $st[] = $c;
                    }
                }
            }
        } while ($grew);
        foreach ($fns as $fd) {
            $pos = self::dynRefPos($fd);
            if ($pos === []) {
                continue;
            }
            /** @var Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $n = \array_pop($st);
                if ($n instanceof Invoke_ && $n->argNames === [] && !self::hasSpread($n->args)) {
                    foreach ($n->args as $i => $a) {
                        if (isset($pos[$i]) && \count($n->args) >= $pos[$i] && self::dynVar($a)) {
                            return true;
                        }
                    }
                }
                foreach ($n->children() as $c) {
                    $st[] = $c;
                }
            }
        }
        return false;
    }

    /** @var array<int, array{0: Node, 1: int, 2: int, 3?: int, 4?: int}> plain locals / raw elements (at address [2], -1 for a local) of the dynamic call being lowered, read back from their temp box (only when vreg [3] holds [4]) */
    private array $dynBack = [];

    /** A variable argument (a local, or an element / property / static property path) php may bind by reference. */
    public static function dynVar(Node $a): bool
    {
        $root = $a;
        while ($root instanceof \Compile\Mir\ArrayAccess_) {
            $root = $root->array;
        }
        return $root instanceof LoadLocal || $root instanceof \Compile\Mir\PropertyAccess_ || $root instanceof \Compile\Mir\StaticProp_;
    }

    /** `$cls::$p` on a run-time class: the front end's own ternary chain (`name === C ? C::$p : ... : null`). */
    private static function staticChoice(Node $a): bool
    {
        // the outermost is the front end's desugaring (not source); its nested arms read as spelled
        if (!($a instanceof \Compile\Mir\Ternary) || $a->source) {
            return false;
        }
        while ($a instanceof \Compile\Mir\Ternary && $a->then !== null && self::unboxed($a->then) instanceof \Compile\Mir\StaticProp_) {
            $a = self::unboxed($a->else_);
        }
        return self::isNull($a);
    }

    private static function unboxed(Node $n): Node
    {
        return $n instanceof \Compile\Mir\Box_ ? $n->value : $n;
    }

    /**
     * {@see dynRefArg} of a {@see staticChoice}: the property of the class that matches, by reference; no match raises.
     * Each typed property is a {@see dynBack} row guarded by the arm that ran.
     */
    private function dynRefStatic(int $i, \Compile\Mir\Ternary $a): int
    {
        $d = $this->cellMark($this->f->newVreg());
        // which arm ran: a typed property is written back after the call, on its own arm only
        $sel = $this->f->newVreg();
        $this->emit(new LirOp('const', $sel, [], -1));
        $join = $this->f->newBlock();
        $arm = 0;
        for ($n = $a; $n instanceof \Compile\Mir\Ternary; $n = self::unboxed($n->else_)) {
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->expr($n->cond)], 0, true, '', 'ne', $yes->id, $no->id));
            $this->start($yes);
            $back = \count($this->dynBack);
            $this->emit(new LirOp('mov', $d, [$this->dynRefArg($i, self::unboxed($n->then))]));
            if (\count($this->dynBack) !== $back) {
                [$ll, $box, $addr] = \array_pop($this->dynBack);
                $this->emit(new LirOp('const', $sel, [], $arm));
                $this->dynBack[] = [$ll, $box, $addr, $sel, $arm];
            }
            $arm++;
            $this->br($join);
            $this->start($no);
        }
        $this->raise('Error', $this->lit('Access to undeclared static property'), false);
        $this->start($join);
        return $d;
    }

    /** May the call `$a` hand back a reference (`function &f()`)? By name for a method; an invoke's target is unknown,
     *  so any user by-ref-returning function counts. */
    private function mayReturnRef(Node $a): bool
    {
        if ($a instanceof Call) {
            return ($this->callees[$a->function] ?? null)?->returnsByRef ?? false;
        }
        $want = $a instanceof \Compile\Mir\MethodCall_ || $a instanceof \Compile\Mir\StaticCall_ ? '__' . \strtolower($a->method) : '';
        if ($want === '' && !($a instanceof Invoke_)) {
            return false;
        }
        foreach ($this->callees as $name => $fd) {
            if ($fd->returnsByRef && !$fd->isPrelude && ($want === '' || \str_ends_with(\strtolower((string)$name), $want))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Argument `$a` (#`$i`) of a dynamic call where some target takes that parameter by reference ({@see dynRefPos}): a
     * fresh REF cell of the variable's box (a by-value target's thunk reads the value through it, a by-ref one binds the
     * box); -1 for a value (not a variable). A local must live in a box of a cell (RefPlan boxes it).
     */
    private function dynRefArg(int $i, Node $a): int
    {
        if ($a instanceof \Compile\Mir\Ternary && self::staticChoice($a)) {
            return $this->dynRefStatic($i, $a);
        }
        if($a instanceof \Compile\Mir\PropertyAccess_ && self::kind($a->object->type) === 'o' && $this->readonlyProp($this->objClass($a->object), $a->property)) {
            // a readonly property: no reference to it can exist, so the value; a target taking it by reference raises
            // ("must be passed by reference" where php says "Cannot modify readonly property")
            return -1;
        }
        // a by-reference-returning callee's result binds in php: keep the refusal until it writes through here
        if (!$this->fd->isPrelude && !$this->mayReturnRef($a instanceof \Compile\Mir\StoreLocal ? $a->value : $a) && ($a instanceof Call || $a instanceof Invoke_ || $a instanceof \Compile\Mir\MethodCall_ || $a instanceof \Compile\Mir\StaticCall_
            || ($a instanceof LoadLocal && \str_starts_with($a->name, '__fb_'))
            || ($a instanceof \Compile\Mir\StoreLocal && \str_starts_with($a->name, '__fb_') && !VivifyRefArgs::isSendValue($a)))) {
            // a call result at a by-ref position: php passes a copy (a Notice), the target's writes are lost
            [$c, $raw] = $this->boxNode($a);
            $this->cellCoOwn($a, $c, $raw);
            return $this->boxPayload($this->call(RefRuntime::NEW, [$c], 'i'), MemoryAbi::CELL_TAG_REF);
        }
        if (!self::dynVar($a) || (($this->fd->isPrelude || isset($this->preludeClosures[$this->fd->name])) && $a instanceof \Compile\Mir\ArrayAccess_)) {
            // (a prelude body stands for an internal function, which hands its callback values: `uasort`'s
            // `$cmp($a["v"], …)` into a by-ref comparator is php's "must be passed by reference" Error)
            return -1;
        }
        $lk = $a instanceof LoadLocal ? ($this->localKind[$a->name] ?? '') : '';
        // a by-ref param the caller handed no box, or a scoped by-ref foreach variable (its address is the element slot)
        // (or a reference whose box holds a typed word, not a cell: a temp cell box, written back through its box)
        $slotRef = $a instanceof LoadLocal && $this->isRef($a->name) && (isset($this->rp->nonBox[$a->name]) || isset($this->rp->scopedVar[$a->name])
            || \in_array($lk, ['i', 'f', 's', 'a', 'o'], true));
        if ($a instanceof LoadLocal && ($slotRef || (!$this->isRef($a->name) && isset($this->locals[$a->name]))) && $a->name !== 'this' && \in_array($lk, ['i', 'f', 's', 'a', 'o', 'c'], true)) {
            // a plain local (or such a slot): a temp box of its value, read back after the call in the local's class (a
            // by-ref target that wrote another type raises TypeError: the front end typed the name); a slot is written
            // back through its address
            [$c, $raw] = $this->boxNode($a);
            $this->cellCoOwn($a, $c, $raw);
            $box = $this->call(RefRuntime::NEW, [$c], 'i');
            $this->dynBack[] = [$a, $box, $slotRef ? -2 : -1];
            return $this->boxPayload($box, MemoryAbi::CELL_TAG_REF);
        }
        if ($a instanceof LoadLocal && $a->name === 'this') {
            // `$cb($this)` into a by-ref target: php binds a temporary (`$this` cannot be re-assigned), nothing is
            // read back
            [$c, $raw] = $this->boxNode($a);
            $this->cellCoOwn($a, $c, $raw);
            return $this->boxPayload($this->call(RefRuntime::NEW, [$c], 'i'), MemoryAbi::CELL_TAG_REF);
        }
        $ek = $a instanceof \Compile\Mir\ArrayAccess_ || $a instanceof \Compile\Mir\StaticProp_ ? self::kind($a->type) : '';
        $typedStatic = $a instanceof \Compile\Mir\StaticProp_ && $this->staticKind($a->type, $a->global) === $ek && !isset($this->globalBinding[$a->global]);
        if (($typedStatic || ($a instanceof \Compile\Mir\ArrayAccess_ && self::kind($a->array->type) === 'a' && self::elemKind($a->array->type) !== 'c'))
            && \in_array($ek, ['i', 'f', 's', 'a', 'o'], true) && ($a->type->kind !== Type::KIND_BOOL || !$typedStatic) && self::enumOf($a->type) === null) {
            // an element of a raw-channel array (pinned: a local's buffer, LowerRefs::refArg), or a typed static property
            // (its slot's address): a temp box of its value, written back after the call (a bool element: its 0 / 1 word)
            // (the site reads the value now: nothing is left for after its other arguments)
            $this->refRest = [];
            $addr = $typedStatic ? $this->staticBox($a, $ek, $a) : $this->refArg(new \Compile\Mir\Param('__dyn' . (string)$i, $a->type, true), $a);
            if ($ek === 'f') {
                $c = $this->boxFloat($this->boxLoad($addr, $ek));
            } else {
                $w = $this->boxLoad($addr, $ek);
                if ($a->type->kind === Type::KIND_BOOL) {
                    $c = $this->boxPayload($w, MemoryAbi::CELL_TAG_BOOL);
                } elseif ($ek === 'i') {
                    $c = $this->boxInt($w);
                } else {
                    $this->call($ek === 's' ? Runtime::RETAIN : ($ek === 'a' ? ArrayRuntime::RETAIN : ObjectRuntime::RETAIN), [$w], '');
                    $c = $this->boxPayload($w, $ek === 's' ? MemoryAbi::CELL_TAG_PTR : ($ek === 'a' ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ));
                }
            }
            $box = $this->call(RefRuntime::NEW, [$c], 'i');
            $this->dynBack[] = [$a, $box, $addr];
            return $this->boxPayload($box, MemoryAbi::CELL_TAG_REF);
        }
        if ($a instanceof LoadLocal && (!$this->isRef($a->name) || isset($this->rp->nonBox[$a->name]) || $lk !== 'c')) {
            $this->reject('dynamic call with variable argument #' . (string)($i + 1) . ' ($' . $a->name . ', not a box of a cell) where a target takes it by reference', $a->type->toString());
        }
        $root = $a;
        while ($root instanceof \Compile\Mir\ArrayAccess_) {
            $root = $root->array;
        }
        if ($root !== $a && $root instanceof LoadLocal && isset($this->paramNames[$root->name]) && !$this->isRef($root->name) && !$this->ownsBuffer($root->name, false)) {
            // an element of a by-value param the front end did not copy on entry (it saw no by-ref use): a reference
            // into it would write the caller's array
            $this->reject('dynamic call with an element of by-value parameter $' . $root->name . ' where a target takes it by reference', $a->type->toString());
        }
        return $this->refCellExpr(new \Compile\Mir\RefCell_($a, Type::cell()));
    }

    /**
     * By-ref parameter `$i` of a thunk (`$name`, an A name the callee is handed as a box, plan decision 4): a REF cell
     * argument binds its box (php's reference, from a spread of references); a value raises php's warning as an Error
     * ("must be passed by reference, value given"); not passed (or the named-call mark), a fresh box of the default.
     * The thunk holds a count on the box (`own`), given back on every exit.
     */
    private function thunkRefArg(int $i, string $name, ?Node $d, string $what): void
    {
        $argc = $this->locals['__argc'];
        $argv = $this->locals['__argv'];
        $a = $this->refAddr[$name];
        $have = $this->f->newBlock();
        $miss = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$argc], $i, true, '', 'gt', $have->id, $miss->id));
        $this->start($have);
        $w = $this->ldw($argv, 8 * $i);
        if (self::$namedDyn) {
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$w, $this->kInt(MemoryAbi::CELL_UNDEF_ARG)], 0, false, '', 'eq', $miss->id, $go->id));
            $this->start($go);
        }
        $val = $this->f->newBlock();
        if (Program::$refCells) {
            $ref = $this->f->newBlock();
            $this->refTest($w, $ref, $val);
            $this->start($ref);
            $this->emit(new LirOp('mov', $a, [$this->refBoxOf($w)]));
            $this->call(RefRuntime::RETAIN, [$a], '');
            $this->br($join);
        } else {
            $this->br($val);
        }
        $this->start($val);
        if ($this->thunkSpread >= 0) {
            // a call site's spread: a reference to the unpacked (temporary) element, a box of its value
            $boxIt = $this->f->newBlock();
            $bad = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->thunkSpread], 0, true, '', 'ne', $boxIt->id, $bad->id));
            $this->start($boxIt);
            $this->cellRetain($w);
            $this->emit(new LirOp('mov', $a, [$this->call(RefRuntime::NEW, [$w], 'i')]));
            $this->br($join);
            $this->start($bad);
        }
        // the site's record says which arguments are values php sends as such ({@see dynSite})
        $sent = $this->f->newBlock();
        $given = $this->f->newBlock();
        $lit = $this->aluK('andi', $this->aluK('lsri', $this->ldw($this->ldw($this->adrSym(self::DYN_SITE), 0), 16), $i), 1);
        $this->emit(new LirOp('cbr', -1, [$lit], 0, true, '', 'ne', $sent->id, $given->id));
        $this->start($sent);
        $this->raise('Error', $this->lit($what . ' could not be passed by reference'), false);
        $this->start($given);
        $this->raise('Error', $this->lit($what . ' must be passed by reference, value given'), false);
        $this->start($miss);
        if ($d === null && self::$namedDyn) {
            $this->raise('ArgumentCountError', $this->lit($what . ' not passed'), false);
            $this->start($this->f->newBlock());
        }
        $this->emit(new LirOp('mov', $a, [$this->call(RefRuntime::NEW, [$d === null ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->boxNode($d)[0]], 'i')]));
        $this->start($join);
    }

    /** The data word holding the current dynamic call site's record `{" in F on line N", " given, called in F on line N"}`. */
    public const DYN_SITE = 'nrt_dyn_site';

    /**
     * Before a dynamic call: point {@see DYN_SITE} at this call site's record (a user call at line `$line`) or at
     * the empty one (a prelude / stdlib caller: php names no location for an internal caller).
     */
    private function dynSite(int $line, int $sent = 0): void
    {
        $sym = $this->dynSiteRec($this->dynSiteAt($line), $sent);
        $this->emit(new LirOp('st', -1, [$this->adrSym($sym), $this->adrSym(self::DYN_SITE)], 0));
    }

    /** The location text of a dynamic call on line `$line` of the function being lowered ('' = an internal caller). */
    private function dynSiteAt(int $line): string
    {
        $user = !$this->fd->isPrelude && !isset(StdlibSource::$internal['f:' . \strtolower($this->fd->name)]) && $this->fd->file !== '' && $line > 0;
        return $user ? ' in ' . $this->fd->file . ' on line ' . (string)$line : '';
    }

    /** The site record of location text `$at` ('' = an internal caller); defines {@see DYN_SITE} (initially that one). */
    private function dynSiteRec(string $at, int $sent = 0): string
    {
        if (!isset($this->rwData[self::DYN_SITE])) {
            $this->rwData[self::DYN_SITE] = \pack('P', 0);
            $this->relocs[self::DYN_SITE] = [0 => $this->dynSiteRec('')];
        }
        $sym = 'nrt_dsite_' . \sha1($at) . ($sent === 0 ? '' : '_' . (string)$sent);
        if (!isset($this->ptrData[$sym])) {
            $this->ptrData[$sym] = \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', $sent);
            $this->relocs[$sym] = [0 => $this->tabStr($at), 8 => $this->tabStr(' given' . ($at === '' ? '' : ', called' . $at))];
        }
        return $sym;
    }

    // ── closure values ────────────────────────────────────────────────

    private function cloDescSym(int $id): string
    {
        return 'nrt_cd_clo_' . (string)$id;
    }

    /**
     * A closure literal: a pooled object of the closure's class, each capture co-owned into its word. A by-ref
     * capture (`use (&$x)`) stores the box `$x` lives in (a frame box or a module cell's static box, {@see RefPlan}),
     * with a count the drop fn gives back.
     */
    private function closureNew(Closure_ $n): int
    {
        /** @var int[] $vals */
        $vals = [];
        /** @var string[] $ks */
        $ks = [];
        foreach ($n->captures as $i => $c) {
            if ($n->captureByRef[$i] ?? false) {
                $name = $c instanceof LoadLocal ? $c->name : '';
                $box = $name !== '' && $this->isRef($name) && !isset($this->rp->nonBox[$name]) ? $this->ownExpr($name) : -1;
                if ($box < 0 || $this->localKind[$name] !== self::kind(self::$cloCaps[$n->id][$i] ?? Type::unknown())) {
                    $this->reject('by-ref capture of ' . ($name !== '' ? '$' . $name . ' (no box of its class)' : $c->kind), $c->type->toString());
                }
                $this->call(RefRuntime::RETAIN, [$box], '');
                $vals[] = $box;
                $ks[] = 'r';
                continue;
            }
            $k = self::kind($c->type);
            if ($c instanceof NullConst && self::kind(self::$cloCaps[$n->id][$i] ?? Type::unknown()) === 'o') {
                // the late-bound `$this` slot, empty until a bind
                $vals[] = $this->kInt(0);
                $ks[] = 'o';
                continue;
            }
            if ($c instanceof NullConst && self::kind(self::$cloCaps[$n->id][$i] ?? Type::unknown()) === 'c') {
                // an untyped late-bound `$this` (MirFixups): the null cell until a bind
                $vals[] = $this->cellConst(MemoryAbi::CELL_NULL);
                $ks[] = 'c';
                continue;
            }
            $ck = self::kind(self::$cloCaps[$n->id][$i] ?? Type::unknown());
            if ($k === '' && $c instanceof LoadLocal && ($this->localKind[$c->name] ?? '') === 'c' && $ck === 'c' && !$this->isRef($c->name)) {
                // an untyped read of a cell local (a null store the fixups made a cell)
                $c = new LoadLocal($c->name, Type::cell());
                $k = 'c';
            }
            if ($k === '' && $c instanceof LoadLocal && ($this->localKind[$c->name] ?? '') === '' && !$this->isRef($c->name) && $ck !== '' && $ck !== 'f') {
                // a name the enclosing scope never assigns (an arrow fn's own `$parent = …`): php captures nothing, the
                // closure's slot starts as null
                $vals[] = $ck === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($ck === 's' ? $this->nullStr() : $this->kInt(0));
                $ks[] = $ck;
                continue;
            }
            if ($k === '') {
                $this->rejectNode($c);
            }
            $v = $k === 'f' ? $this->asF($c) : $this->expr($c);
            if ($k === 's' && !$this->freshStr($c)) {
                $this->call(Runtime::RETAIN, [$v], '');
            } elseif ($k === 'a' && !$this->freshArr($c)) {
                $this->call(ArrayRuntime::RETAIN, [$v], '');
            } elseif ($k === 'o' && !$this->freshObj($c) && self::enumOf($c->type) === null) {
                $this->call(ObjectRuntime::RETAIN, [$v], '');
            } elseif ($k === 'c' && !$this->cellFresh($c)) {
                $this->cellRetain($v);
            }
            $vals[] = $v;
            $ks[] = $k;
        }
        $size = MemoryAbi::OBJECT_HEADER_SIZE + 8 * \count($vals);
        $new = ObjectRuntime::newSym($size);
        $desc = $this->adrSym($this->cloDescSym($n->id));
        $p = $this->call($new, $new === ObjectRuntime::NEW ? [$this->kInt($size), $desc] : [$desc], 'i');
        foreach ($vals as $i => $v) {
            $this->emit(new LirOp($ks[$i] === 'f' ? 'stf' : 'st', -1, [$v, $p], MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i));
        }
        $this->usedClosures[$n->id] = true;
        return $p;
    }

    /** `$f(args)` on a closure of known body (`obj<__closure_N>`): a direct call, the env first. */
    private function invokeClosure(Invoke_ $n, bool $raw = false): int
    {
        $fn = (string)$n->callee->type->class;
        $cfd = $this->callees[$fn] ?? null;
        $id = \substr($fn, 10);
        if ($cfd === null || !\ctype_digit($id) || !isset(self::$cloCaps[(int)$id])) {
            return $this->invokeDyn($n);
        }
        if ($n->argNames !== [] || self::hasSpread($n->args)) {
            // named arguments / a spread: bound at run time by the closure's thunk
            $this->spreadByRef([$cfd]);
            return $this->invokeArr($n);
        }
        $skip = \count(self::$cloCaps[(int)$id]);
        $args = $n->args;
        $last = $cfd->params[\count($cfd->params) - 1] ?? null;
        if ($last !== null && $last->variadic && \count($cfd->params) > $skip && \count($args) >= \count($cfd->params) - $skip - 1
            && !($args !== [] && $args[\count($args) - 1] instanceof Call && ($args[\count($args) - 1]->function === '__nat_argv_rest' || $args[\count($args) - 1]->function === self::REST_EXTRA))) {
            // the arguments past the fixed ones packed for the variadic parameter (the invoke passes them unpacked)
            $fixed = \count($cfd->params) - $skip - 1;
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach (\array_slice($args, $fixed) as $x) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $x);
            }
            $args = \array_merge(\array_slice($args, 0, $fixed), [new \Compile\Mir\ArrayLit($els, $last->type)]);
        }
        $over = [];
        if (\count($args) + $skip > \count($cfd->params)) {
            // php drops the extra arguments of a user function (evaluated for their effects); func_get_args() reads them
            $extra = \array_slice($args, \count($cfd->params) - $skip);
            $args = \array_slice($args, 0, \count($cfd->params) - $skip);
            if ($cfd->usesFuncArgs) {
                $over = $extra;
            } else {
                foreach ($extra as $x) {
                    $this->stmt($x);
                }
            }
        }
        $req = 0;
        foreach (\array_slice($cfd->params, $skip) as $i => $p) {
            if ($p->default === null && !$p->variadic) {
                $req = $i + 1;
            }
        }
        if (\count($args) < $req) {
            // php's ArgumentCountError at run time (a branch the caller may never take: array_filter's modes)
            foreach ($args as $x) {
                $this->stmt($x);
            }
            $at = $this->fd->file !== '' && $n->line > 0 ? ' in ' . $this->fd->file . ' on line ' . (string)$n->line : '';
            $opt = false;
            foreach (\array_slice($cfd->params, $skip) as $p) {
                $opt = $opt || $p->default !== null;
            }
            $this->raise('ArgumentCountError', $this->lit('Too few arguments to function ' . $this->cloDisplay((int)$id) . '(), ' . (string)\count($args)
                . ' passed' . $at . ' and ' . ($opt ? 'at least ' : 'exactly ') . (string)$req . ' expected'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        foreach ($args as $i => $x) {
            if ($this->fd->isPrelude || $n->byValue || !(($cfd->params[$skip + $i] ?? null)?->byRef ?? false) || !VivifyRefArgs::isSendValue($x)) {
                continue;
            }
            foreach ($args as $each) {
                $this->stmt($each);
            }
            $this->raise('Error', $this->lit($this->cloDisplay((int)$id) . '(): Argument #' . (string)($i + 1) . ' ($' . $cfd->params[$skip + $i]->name . ') could not be passed by reference'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        $mark = \count($this->tmpV);
        $env = $this->expr($n->callee);
        $fresh = $this->freshObj($n->callee);
        // the body holds its env; an argument may drop the callee before the body is entered
        $held = !$fresh && \Compile\Mir\ClosureEnvHold::argsRunCode($n->args);
        if ($held) {
            $this->call(ObjectRuntime::RETAIN, [$env], '');
        }
        if ($fresh || $held) {
            $this->pushTmp($env, 'o');
        }
        $post = \count($this->postName);
        $top = $this->slotTop;
        $vals = $this->argVals($cfd, $skip, $args, $n->line, true);
        $armed = $this->fccArmed($cfd);
        $this->faPush($cfd, \count($n->args), $over, $armed);
        $rk = RefPlan::retBox($cfd) ? 'i' : self::retKind($cfd);
        $d = $this->call(self::symbol($fn), \array_merge([$env], $vals), $rk === 'f' ? 'f' : 'i');
        $this->refCheck($post, $top, $n->ownLive);
        if ($armed) {
            $this->faClear();
        }
        $this->truncTmp($mark);
        $this->releaseArgs($args, $vals);
        if ($fresh || $held) {
            $this->objRelease($env);
        }
        if (RefPlan::retBox($cfd)) {
            // a by-ref closure's box: kept for `$r = &$f()` / a thunk's REF answer, else its value
            if ($raw) {
                return $d;
            }
            $d = $this->refResult($cfd, $d, false);
        }
        return $this->invokeResult($n, $cfd->returnType, $d);
    }

    /** A call result of type `$have` as node `$n`'s class (a typed result boxed for a cell site). */
    private function invokeResult(Node $n, Type $have, int $d): int
    {
        $want = self::kind($n->type);
        $hk = self::kind($have);
        // (an unknown result class carries no value: the body answers nothing, php's null)
        if ($have->kind === Type::KIND_VOID || $have->kind === Type::KIND_NULL || ($hk === '' && $have->kind === Type::KIND_UNKNOWN && $want === 'c')) {
            return $want === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $d;
        }
        if ($want === $hk || ($want === '' && $n->type->kind === Type::KIND_VOID)) {
            return $hk === 'c' ? $this->cellMark($d) : $d;
        }
        if ($want === 'c') {
            if ($hk === 'f') {
                return $this->boxFloat($d);
            }
            if ($have->kind === Type::KIND_BOOL) {
                return $this->boxPayload($d, MemoryAbi::CELL_TAG_BOOL);
            }
            if ($hk === 'i' && self::enumOf($have) === null) {
                return $this->boxInt($d);
            }
            if (self::enumOf($have) !== null) {
                // an enum ordinal: its case singleton (immortal, so the cell needs no count)
                return $this->boxPayload($this->enumCase(self::enumOf($have), $d), MemoryAbi::CELL_TAG_OBJ);
            }
            $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
            if (isset($tags[$hk]) && self::enumOf($have) === null) {
                // a `?C` result answering NULL is the null cell, not an object cell over a null pointer
                return $hk === 'o' ? $this->objCell($d) : $this->boxPayload($d, $tags[$hk]);
            }
        }
        if ($hk === 'c' && \in_array($want, ['i', 'f', 's', 'a', 'o'], true)) {
            // a cell result (`return $x++` over a by-ref capture) the front end typed: php's check of the class
            return $this->cellResult($n->type, $this->cellMark($d));
        }
        $this->reject('invoke result ' . $have->toString() . ' as', $n->type->toString());
    }

    /**
     * `$f(args)` on a cell or a string / array callable: the arguments boxed and stored to consecutive frame slots,
     * then `__nat_call_dyn(callee, argc, argv)` (prelude/native/callables.php) resolves the callable and calls its
     * thunk. The result is a counted cell, converted to the node's class.
     */
    private function invokeDyn(Invoke_ $n): int
    {
        if ($n->argNames !== [] || self::hasSpread($n->args)) {
            return $this->invokeArr($n);
        }
        if (!isset($this->callees[self::DYN])) {
            $this->reject('dynamic call (' . self::DYN . ' not loaded)', '');
        }
        $refPos = self::dynRefPos($this->fd, self::closureCallee($n));
        $this->dynBack = [];
        $post = \count($this->postName);
        $top = $this->slotTop;
        $mark = \count($this->tmpV);
        /** @var array<int, array{0: string, 1: int}> $rel */
        $rel = [];
        // `$o->$m(args)` (MirFixups' `__nat_dyn_vis` callee): the object and the name go to `__nat_call_meth`, which calls a
        // public method by its row without building the callable array
        $meth = $n->callee instanceof Call && $n->callee->function === '__nat_dyn_vis' && \count($n->callee->args) === 3
            && $n->callee->args[2] instanceof \Compile\Mir\StringConst && isset($this->callees['__nat_call_meth']);
        /** @var Node[] $heads */
        $heads = $meth && $n->callee instanceof Call ? [$n->callee->args[0], $n->callee->args[1]] : [$n->callee];
        $argCode = \Compile\Mir\ClosureEnvHold::argsRunCode($n->args);
        /** @var int[] $hv */
        $hv = [];
        foreach ($heads as $h) {
            [$c, $craw] = $this->boxNode($h);
            if ($this->cellOwned($h)) {
                $this->pushTmp($c, 'c');
                $rel[] = ['c', $c];
            } elseif ($craw >= 0 && $this->rawRel($h) !== '') {
                $this->pushTmp($craw, $this->rawRel($h));
                $rel[] = [$this->rawRel($h), $craw];
            } elseif ($argCode) {
                // an argument may drop the callee's last holder
                $this->cellRetain($c);
                $this->pushTmp($c, 'c');
                $rel[] = ['c', $c];
            }
            $hv[] = $c;
        }
        /** @var int[] $vals */
        $vals = [];
        $sent = 0;
        foreach ($n->args as $i => $a) {
            if (!$n->byValue && isset($refPos[$i]) && $i < 63 && VivifyRefArgs::isSendValue($a)) {
                $sent |= 1 << $i;
            }
            $ref = isset($refPos[$i]) && \count($n->args) >= $refPos[$i] ? $this->dynRefArg($i, $a) : -1;
            if ($ref >= 0) {
                // php's run-time by-ref send: the REF cell's count is given back after the call
                $this->pushTmp($ref, 'c');
                $rel[] = ['c', $ref];
                $vals[] = $ref;
                continue;
            }
            [$v, $raw] = $this->boxNode($a);
            if ($this->cellOwned($a)) {
                $this->pushTmp($v, 'c');
                $rel[] = ['c', $v];
            } elseif ($raw >= 0 && $this->rawRel($a) !== '') {
                $this->pushTmp($raw, $this->rawRel($a));
                $rel[] = [$this->rawRel($a), $raw];
            }
            $vals[] = $v;
        }
        $argc = \count($vals);
        $base = $this->slotTop;
        $argv = $this->kInt(0);
        if ($argc > 0) {
            // every argument evaluated first: a nested dynamic call in one reuses these slots before they are written
            $this->slotTop += $argc;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
            $argv = $this->fslot($base);
            foreach ($vals as $i => $v) {
                $this->emit(new LirOp('st', -1, [$v, $argv], 8 * $i));
            }
        }
        $this->dynSite($n->line, $sent);
        $scope = $meth && $n->callee instanceof Call && $n->callee->args[2] instanceof \Compile\Mir\StringConst ? $n->callee->args[2]->value : '';
        $r = $this->cellMark($this->dynCallIc($meth, $hv, $scope, $this->dynRefRet ? $argc | MemoryAbi::THUNK_REF_ARGC : $argc, $argv));
        $this->slotTop = $base;
        $back = $this->dynBack;
        $this->dynBack = [];
        // an element's root local went through a frame slot (LowerRefs::refArg): taken back on both edges; the
        // element's address stays good (nothing the callee reaches moves that buffer)
        if ($back !== []) {
            // a write the target made before throwing is the variable's too: written back on the exception edge
            // when its class fits (php retypes; a variable the front end typed keeps its old value otherwise)
            $land = $this->f->newBlock();
            $cont = $this->f->newBlock();
            $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $land->id, $cont->id));
            $saved = $this->enterCold($land);
            $this->dynWriteBack($back, true);
            $this->br($cont);
            $this->cur = $saved;
            $this->start($cont);
        }
        $this->refCheck($post, $top, $n->ownLive);
        $this->dynWriteBack($back, false);
        $this->truncTmp($mark);
        foreach ($rel as [$k, $v]) {
            $this->releaseKind($k, $v);
        }
        return $this->cellResult($n->type, $r);
    }

    /** Words per inline-cache entry (k0, k1, thunk, receiver mask) and entries per site. */
    private const IC_ENTRY = 32;
    private const IC_WAYS = 4;

    /**
     * A dynamic call through a per-site inline cache (bss, {@see IC_WAYS} entries): `$o->$m()`
     * keyed by (class id, name address), a callable `[$o, 'm']` / `['C', 'm']` by (class id or the class-name cell, name
     * address), a string callable by (-1, its address). A hit calls the cached thunk directly; a miss (or a shape the
     * cache does not take) calls `__nat_call_meth` / `__nat_call_dyn`, which resolve as before and fill the entry
     * ({@see __nat_ic_put}: the key strings are held while the entry names them, so an address cannot be reused).
     * @param int[] $hv the callee cell (`$o`, `$m` for a method site)
     * @return int the counted result cell
     */
    private function dynCallIc(bool $meth, array $hv, string $scope, int $argc, int $argv): int
    {
        if (NativeLib::$building) {
            $z = $this->kInt(0);
            return $meth ? $this->call(self::symbol('__nat_call_meth'), [$hv[0], $hv[1], $this->lit($scope), $this->kInt($argc), $argv, $z, $z, $z], 'i')
                : $this->call(self::symbol(self::DYN), [$hv[0], $this->kInt($argc), $argv, $z, $z, $z], 'i');
        }
        $sym = 'nrt_ic_' . $this->f->symbol . '_' . (string)$this->f->nextVreg;
        // the entries, then the next entry to fill
        $this->rt->bss[$sym] = self::IC_ENTRY * self::IC_WAYS + 8;
        $k0 = $this->kInt(0);
        $k1 = $this->kInt(0);
        $rp = $this->kInt(0);
        // the call's target and argument registers, set by each arm
        $tgt = $this->kInt(0);
        /** @var int[] $av */
        $av = [];
        for ($i = 0; $i < ($meth ? 8 : 6); $i++) {
            $av[] = $this->kInt(0);
        }
        $r = $this->f->newVreg();
        $probe = $this->f->newBlock();
        $slow = $this->f->newBlock();
        $go = $this->f->newBlock();
        $tagOf = fn(int $c): int => $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $tag = static fn(int $t): int => MemoryAbi::cellHeader($t) >> MemoryAbi::CELL_TAG_SHIFT;
        $ifTag = function (int $c, int $t, LirBlock $yes, LirBlock $no) use ($tagOf, $tag): void {
            $this->emit(new LirOp('cbr', -1, [$tagOf($c)], $tag($t), true, '', 'eq', $yes->id, $no->id));
        };
        $objKey = function (int $c) use ($k0, $rp): void {
            $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            $this->emit(new LirOp('mov', $rp, [$p]));
            $this->emit(new LirOp('mov', $k0, [$this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET)]));
        };
        $nameKey = function (int $c) use ($k1, $probe): void {
            $this->emit(new LirOp('mov', $k1, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)]));
            $this->br($probe);
        };
        $c = $hv[0];
        if ($meth) {
            $ok1 = $this->f->newBlock();
            $ok2 = $this->f->newBlock();
            $ifTag($c, MemoryAbi::CELL_TAG_OBJ, $ok1, $slow);
            $this->start($ok1);
            $ifTag($hv[1], MemoryAbi::CELL_TAG_PTR, $ok2, $slow);
            $this->start($ok2);
            $objKey($c);
            $nameKey($hv[1]);
        } else {
            $notStr = $this->f->newBlock();
            $str = $this->f->newBlock();
            $arr = $this->f->newBlock();
            $ifTag($c, MemoryAbi::CELL_TAG_PTR, $str, $notStr);
            $this->start($str);
            $this->emit(new LirOp('const', $k0, [], -1));
            $nameKey($c);
            $this->start($notStr);
            $notArr = $this->f->newBlock();
            $ifTag($c, MemoryAbi::CELL_TAG_ARRAY, $arr, $notArr);
            $this->start($notArr);
            // a closure / invokable object: its thunk word sits in the descriptor, the object is the receiver (no cache entry needed)
            $objB = $this->f->newBlock();
            $ifTag($c, MemoryAbi::CELL_TAG_OBJ, $objB, $slow);
            $this->start($objB);
            $op = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            $ot = $this->ldw($this->ldw($op, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::thunkAt());
            $oGo = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ot], 0, true, '', 'ne', $oGo->id, $slow->id));
            $this->start($oGo);
            $this->emit(new LirOp('mov', $tgt, [$ot]));
            foreach ([$op, $this->kInt($argc), $argv] as $i => $v) {
                $this->emit(new LirOp('mov', $av[$i], [$v]));
            }
            $this->br($go);
            $this->start($arr);
            // a packed two-element cell list: [object or class name, method name]
            $a = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            $fl = $this->alu('and', $this->ldw($a, MemoryAbi::ARRAY_FLAGS_OFFSET),
                $this->kInt(MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_TOMB_FIELD_MASK | MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $two = $this->f->newBlock();
            $notCell = $this->f->newBlock();
            $strs = $this->f->newBlock();
            $cell = $this->f->newBlock();
            $nm = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->ldw($a, MemoryAbi::ARRAY_LENGTH_OFFSET)], 2, true, '', 'eq', $two->id, $slow->id));
            $this->start($two);
            $w0 = $this->ldw($a, MemoryAbi::ARRAY_HEADER_SIZE);
            $w1 = $this->ldw($a, MemoryAbi::ARRAY_HEADER_SIZE + 8);
            $this->emit(new LirOp('cbr', -1, [$fl], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $cell->id, $notCell->id));
            $this->start($notCell);
            // `[$class, $method]` of two strings: a string list (raw pointers); k0 as the class name's cell word
            $this->emit(new LirOp('cbr', -1, [$fl], MemoryAbi::ARRAY_ELEM_HINT_STR, true, '', 'eq', $strs->id, $slow->id));
            $this->start($strs);
            $this->emit(new LirOp('mov', $k0, [$this->alu('orr', $w0, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR)))]));
            $this->emit(new LirOp('mov', $k1, [$w1]));
            $this->br($probe);
            $this->start($cell);
            $ifTag($w1, MemoryAbi::CELL_TAG_PTR, $nm, $slow);
            $this->start($nm);
            $obj = $this->f->newBlock();
            $notObj = $this->f->newBlock();
            $cls = $this->f->newBlock();
            $ifTag($w0, MemoryAbi::CELL_TAG_OBJ, $obj, $notObj);
            $this->start($obj);
            $objKey($w0);
            $nameKey($w1);
            $this->start($notObj);
            $ifTag($w0, MemoryAbi::CELL_TAG_PTR, $cls, $slow);
            $this->start($cls);
            $this->emit(new LirOp('mov', $k0, [$w0]));
            $nameKey($w1);
        }
        // every entry tested in turn (filled round-robin by __nat_ic_put: up to IC_WAYS receivers stay cached)
        $this->start($probe);
        $ic = $this->adrSym($sym);
        $e = $this->f->newVreg();
        $fast = $this->f->newBlock();
        for ($j = 0; $j < self::IC_WAYS; $j++) {
            $k1Ok = $this->f->newBlock();
            $hit = $this->f->newBlock();
            $next = $j + 1 < self::IC_WAYS ? $this->f->newBlock() : $slow;
            $this->emit(new LirOp('cbr', -1, [$this->ldw($ic, self::IC_ENTRY * $j), $k0], 0, false, '', 'eq', $k1Ok->id, $next->id));
            $this->start($k1Ok);
            $this->emit(new LirOp('cbr', -1, [$this->ldw($ic, self::IC_ENTRY * $j + 8), $k1], 0, false, '', 'eq', $hit->id, $next->id));
            $this->start($hit);
            $this->emit(new LirOp('addi', $e, [$ic], self::IC_ENTRY * $j, true));
            $this->br($fast);
            if ($j + 1 < self::IC_WAYS) {
                $this->start($next);
            }
        }
        // one call site for both arms (EhVerify wants the caller's chkexc right after it): a hit calls the thunk
        // (env, argc, argv), a miss the resolver with its own arguments; a thunk ignores the extra argument registers
        $this->start($fast);
        $this->emit(new LirOp('mov', $tgt, [$this->ldw($e, 16)]));
        foreach ([$this->alu('and', $rp, $this->ldw($e, 24)), $this->kInt($argc), $argv] as $i => $v) {
            $this->emit(new LirOp('mov', $av[$i], [$v]));
        }
        $this->br($go);
        $this->start($slow);
        // the cache to fill (k0 0: the callee's shape is not cached)
        $e2 = $this->adrSym($sym);
        $res = self::symbol($meth ? '__nat_call_meth' : self::DYN);
        $this->emit(new LirOp('mov', $tgt, [$this->symAdr($res)]));
        $vals = $meth ? [$hv[0], $hv[1], $this->lit($scope), $this->kInt($argc), $argv, $e2, $k0, $k1] : [$hv[0], $this->kInt($argc), $argv, $e2, $k0, $k1];
        foreach ($vals as $i => $v) {
            $this->emit(new LirOp('mov', $av[$i], [$v]));
        }
        $this->start($go);
        // the resolver, or a thunk the cache holds: `*` (LirOp), not the thunk list — a copy of every thunk's name per
        // site held a few hundred MB of the self-compile's LIR (the thunks stay live and hot through the resolver)
        $this->emit(new LirOp('calli', $r, \array_merge([$tgt], $av), 0, false, $res . ',*'));
        return $r;
    }

    /**
     * The write-backs of a dynamic call's temp boxes ({@see dynRefArg}): each box's value into its variable (a local, a
     * slot through its address, a raw element), converted as php's boundary does; a value of another class raises the
     * retype TypeError (references-m6-plan.md §13 item 4). `$silent`: the exception edge, an exception pending: the
     * same conversion, a retype TypeError taking the pending exception as its `previous` ({@see dynFits}).
     * @param array<int, array{0: Node, 1: int, 2: int, 3?: int, 4?: int}> $back
     */
    private function dynWriteBack(array $back, bool $silent): void
    {
        foreach ($back as $row) {
            [$ll, $box, $addr] = $row;
            $end = null;
            if (isset($row[3])) {
                $do = $this->f->newBlock();
                $end = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$row[3]], $row[4], true, '', 'eq', $do->id, $end->id));
                $this->start($do);
            }
            $v = $this->cellElemRead($this->boxLoad($box, 'c'));
            $k = $addr >= 0 ? self::kind($ll->type) : $this->localKind[$ll->name];
            $t = $k === 'c' ? Type::cell() : $ll->type;
            $skip = $silent ? $this->f->newBlock() : null;
            $what = 'Cannot retype ' . ($ll instanceof LoadLocal ? '$' . $ll->name : 'an element')
                . ' of type ' . self::hintText($ll->type, false) . ' through a by-reference argument of a dynamic call';
            if ($skip !== null) {
                $nv = $this->dynFits($k, $t, $v, $skip, $what);
            } else {
                $this->cellRetain($v);
                $nv = $this->cellResult($t, $v, $what, ' written');
            }
            if ($addr === -2) {
                // a slot A name: through its address, the displaced value released after the store
                $old = $k === 'i' || $k === 'f' ? -1 : $this->boxLoad($this->boxAt($ll->name), $k);
                if ($k === 'c') {
                    $this->cellMark($old);
                }
                $this->refPut($ll->name, $nv);
                if ($old >= 0) {
                    $this->releaseKind($k, $old);
                }
            } elseif ($addr >= 0) {
                if ($k !== 'f') {
                    if ($k !== 'i') {
                        $this->releaseKind($k, $this->boxLoad($addr, $k));
                    }
                    $this->boxStore($addr, $nv, $k);
                } else {
                    $this->boxStore($addr, $nv, $k);
                }
            } else {
                if ($k !== 'i' && $k !== 'f') {
                    $this->releaseKind($k, $this->local($ll->name));
                }
                $this->emit(new LirOp('mov', $this->local($ll->name), [$nv]));
            }
            if ($skip !== null) {
                $this->br($skip);
                $this->start($skip);
            }
            if ($end !== null) {
                $this->br($end);
                $this->start($end);
            }
        }
    }

    /**
     * {@see dynWriteBack}'s conversion on the exception edge (an exception pending): cell `$v` (borrowed) as a value of
     * class `$k` (type `$t`) by the boundary's rules (a BIGINT, a boxed denormal, a coercible scalar: the ARG helpers
     * the normal edge calls), a pointer class's payload counted. A value the variable cannot hold raises the retype
     * TypeError (`$what`) with the pending exception as its `previous` (php would retype the variable; the front end
     * typed it) and control goes to `$skip`, the variable left as it was. The pending exception is pending again on
     * every way out.
     */
    private function dynFits(string $k, Type $t, int $v, LirBlock $skip, string $what): int
    {
        if ($k === 'c') {
            $this->cellRetain($v);
            return $v;
        }
        $this->raiseUsed['TypeError'] = true;
        $x = $this->f->newVreg();
        $this->emit(new LirOp('takeexc', $x));
        $ok = $this->f->newBlock();
        $bad = $this->f->newBlock();
        if ($k !== 'a' && $k !== 'o') {
            $sym = ['i' => CellRuntime::ARG_INT, 'f' => CellRuntime::ARG_FLOAT, 's' => CellRuntime::ARG_STR][$k];
            $d = $k === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $this->emit(new LirOp('call', $d, [$v, $this->lit($what), $this->lit(' written')], 0, false, $sym));
            $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $bad->id, $ok->id));
            $this->dynRetypeMerge($bad, $x, $skip);
            $this->start($ok);
            $this->emit(new LirOp('setexc', -1, [$x]));
            return $d;
        }
        $tag = $k === 'a' ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ;
        $tg = $this->f->newVreg();
        $this->emit(new LirOp('asri', $tg, [$v], MemoryAbi::CELL_TAG_SHIFT));
        $tagOk = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt(MemoryAbi::cellHeader($tag) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'eq', $tagOk->id, $bad->id));
        $this->start($bad);
        $this->emit(new LirOp('call', -1, [$v, $this->lit($what), $this->lit(' written')], 0, false, CellRuntime::ARG_FAIL));
        $raised = $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $raised->id, $raised->id));
        $this->dynRetypeMerge($raised, $x, $skip);
        $this->start($tagOk);
        $p = $this->aluK('andi', $v, MemoryAbi::CELL_PAYLOAD_MASK);
        if ($k === 'o') {
            $hit = $this->f->newBlock();
            if (NativeLib::$building) {
                $this->importIsA((string)$t->class, $v, $hit, $bad);
            } else {
                $cid = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
                $this->cidIn($cid, $this->ct->idsOf((string)$t->class), $hit, $bad, [(string)$t->class]);
            }
            $this->start($hit);
        }
        $this->br($ok);
        $this->start($ok);
        $this->emit(new LirOp('setexc', -1, [$x]));
        $this->cellRetain($v);
        return $p;
    }

    /** In block `$at` (the retype TypeError pending): it takes pending exception `$x` as its `previous`, becomes pending; on to `$skip`. */
    private function dynRetypeMerge(LirBlock $at, int $x, LirBlock $skip): void
    {
        $this->start($at);
        $n = $this->f->newVreg();
        $this->emit(new LirOp('takeexc', $n));
        $this->emit(new LirOp('call', $x, [$n, $x], 0, false, ObjectRuntime::MERGE));
        $go = $this->f->newBlock();
        $this->goOn($go);
        $this->emit(new LirOp('setexc', -1, [$x]));
        $this->br($skip);
    }

    /**
     * A dynamic call with a spread or named arguments: the argument array built in MIR (the positional prefix as a
     * literal, then `__nat_spread` / `__nat_named` per spread / named argument) and `__nat_call_arr(callee, args)`.
     */
    private function invokeArr(Invoke_ $n): int
    {
        if (!isset($this->callees[self::DYN_ARR])) {
            $this->reject('dynamic call (' . self::DYN_ARR . ' not loaded)', '');
        }
        $vt = Type::vec(Type::cell());
        $byRef = $this->spreadRef;
        $this->spreadRef = false;
        $this->dynBack = [];
        $mark = \count($this->tmpV);
        /** @var int[] $refTmps */
        $refTmps = [];
        $callee = $n->callee;
        if (\Compile\Mir\ClosureEnvHold::argsRunCode($n->args) && !$this->cellOwned($callee) && $this->rawRel($callee) === '') {
            // an argument may drop the callee's last holder
            $c = $this->boxNode($callee)[0];
            $this->cellRetain($c);
            $this->pushTmp($c, 'c');
            $refTmps[] = $c;
            $this->localKind['__dyncallee'] = 'c';
            $this->locals['__dyncallee'] = $c;
            $callee = new LoadLocal('__dyncallee', Type::cell());
        }
        if (!$byRef) {
            // a callee known only at run time (`$o->$m(...$args)`, `$f(...$args)`): a spread reaches a by-ref parameter
            // when some thunk takes one at or past the spread's position ({@see dynRefPos})
            foreach ($n->args as $i => $a) {
                if ($a instanceof \Compile\Mir\Spread_) {
                    foreach (self::dynRefPos($this->fd) as $pos => $_) {
                        $byRef = $byRef || $pos >= $i;
                    }
                    break;
                }
            }
        }
        /** @var \Compile\Mir\ArrayElement_[] $lead */
        $lead = [];
        $acc = null;
        foreach ($n->args as $i => $a) {
            $name = $n->argNames[$i] ?? '';
            if ($a instanceof \Compile\Mir\Spread_) {
                // into a by-ref parameter, a local's elements go as references (php unpacks only a variable by reference;
                // the front end made each a reference first: a block ending in the local, LowerFns::lowerRefSpread)
                $op = $a->operand;
                $last = $op instanceof Block && $op->stmts !== [] ? $op->stmts[\count($op->stmts) - 1] : $op;
                // a borrowed param / capture named nowhere else is spread by value: a by-ref target's writes land in a copy nothing reads
                $lent = $last instanceof LoadLocal && isset($this->paramNames[$last->name]) && !$this->ownsBuffer($last->name, true)
                    && self::namedCount($this->fd->body, $last->name, $last) === 0;
                if ($byRef && !$lent && $last instanceof LoadLocal && self::kind($last->type) === 'a' && self::cellElems($last->type) && isset($this->callees[self::DYN_SPREAD_REF])) {
                    // the block's statements (the promotion loop) run first: the argument array stays a fresh call result
                    foreach ($op instanceof Block ? \array_slice($op->stmts, 0, -1) : [] as $st) {
                        $this->stmt($st);
                    }
                    $acc = new Call(self::DYN_SPREAD_REF, [$acc ?? new \Compile\Mir\ArrayLit($lead, $vt), $last], $vt);
                } else {
                    $acc = new Call($a->bound && isset($this->callees[self::DYN_SPREAD_BOUND]) ? self::DYN_SPREAD_BOUND : self::DYN_SPREAD, [$acc ?? new \Compile\Mir\ArrayLit($lead, $vt), $op], $vt);
                }
            } elseif ($name !== '') {
                $acc = new Call(self::DYN_NAMED, [$acc ?? new \Compile\Mir\ArrayLit($lead, $vt), new \Compile\Mir\StringConst($name, Type::string_()), $a], $vt);
            } elseif ($acc === null) {
                $ref = isset(self::dynRefPos($this->fd)[$i]) ? $this->dynRefArg($i, $a) : -1;
                if ($ref >= 0) {
                    // a variable before the spread at a position some target takes by reference (an FCC's forwarding
                    // closure `$m->g($x, ...$rest)`): its REF cell rides the argument array (the array co-owns it), so
                    // the target writes the caller's variable; a temp box is written back after the call
                    $tmp = '__dynref' . (string)$i;
                    $this->localKind[$tmp] = 'c';
                    $this->locals[$tmp] = $ref;
                    $this->pushTmp($ref, 'c');
                    $refTmps[] = $ref;
                    $a = new LoadLocal($tmp, Type::cell());
                    $byRef = true;
                }
                $lead[] = new \Compile\Mir\ArrayElement_(null, $a);
            } else {
                // php refuses a positional argument after a spread / named one at compile time
                $this->reject('positional argument after a spread or a named one', '');
            }
            if ($acc !== null) {
                $acc->line = $n->line;
            }
        }
        $ref = $byRef && isset($this->callees[self::DYN_ARR_REF]);
        $cargs = [$callee, $acc ?? new \Compile\Mir\ArrayLit($lead, $vt)];
        foreach ($n->args as $a) {
            if ($a instanceof \Compile\Mir\Spread_ && !$a->bound) {
                // a call site's spread ({@see SPREAD_ARGC})
                $cargs[] = new \Compile\Mir\BoolConst(true, Type::bool_());
                break;
            }
        }
        $call = new Call($ref ? self::DYN_ARR_REF : self::DYN_ARR, $cargs, Type::cell());
        $call->line = $n->line;
        $call->ownLive = $n->ownLive;
        $this->dynSite($n->line);
        $back = $this->dynBack;
        $this->dynBack = [];
        if ($refTmps === []) {
            return $this->cellResult($n->type, $this->userCall($call));
        }
        // ponytail: a target that raises leaves the temp box unread (invokeDyn writes it back on that edge too)
        $r = $this->userCall($call);
        $this->dynWriteBack($back, false);
        $this->truncTmp($mark);
        foreach ($refTmps as $t) {
            $this->cellDrop($t);
        }
        return $this->cellResult($n->type, $r);
    }

    /** `f(...$xs)` of a fixed-arity function: the call by name through its thunk, the arguments bound at run time. */
    private function spreadCall(Call $n): int
    {
        $inv = new Invoke_(new \Compile\Mir\StringConst($n->function, Type::string_()), $n->args, $n->type);
        $inv->line = $n->line;
        $inv->ownLive = $n->ownLive;
        return $this->invokeArr($inv);
    }

    public const CLOSURE_BIND = '__nat_closure_bind';

    /**
     * A bind site (`Closure::bind($f, $o, …)`, `$f->bindTo($o, …)`, `$f->call($o, …)`) whose new `$this` may be outside
     * the closure's `$this` class tree: mark the closures it may rebind ({@see $rebound}) — the one its operand's type
     * names, else every closure with a `$this` (failing open).
     * @param array<string, FunctionDef> $byName
     */
    private static function reboundScan(Node $n, array $byName, ClassTable $ct): void
    {
        $scope = null;
        if ($n instanceof \Compile\Mir\StaticCall_ && \strcasecmp(\ltrim($n->class, '\\'), 'Closure') === 0 && \strcasecmp($n->method, 'bind') === 0 && \count($n->args) >= 2) {
            [$f, $o] = [$n->args[0], $n->args[1]];
            $scope = $n->args[2] ?? null;
        } elseif ($n instanceof \Compile\Mir\MethodCall_ && (\strcasecmp($n->method, 'bindTo') === 0 || \strcasecmp($n->method, 'call') === 0) && \count($n->args) >= 1) {
            [$f, $o] = [$n->object, $n->args[0]];
            $scope = \strcasecmp($n->method, 'bindTo') === 0 ? ($n->args[1] ?? null) : null;
        } else {
            return;
        }
        if (\in_array(self::kind($o->type), ['i', 'f', 's', 'a'], true)) {
            // the new `$this` of a bind is an object: a scalar / array operand is some other `call` / `bindTo` method (`$b->call('f', …)`)
            return;
        }
        if ($f->type->kind === Type::KIND_OBJ && !Type::isClosureLike($f->type) && $ct->has((string)$f->type->class) && \strcasecmp((string)$f->type->class, 'Closure') !== 0) {
            // (a `call` / `bindTo` method of a known class that is no Closure: `$block->call(…)`)
            return;
        }
        if ($scope !== null && !self::isNull($scope)) {
            // a new scope (a static closure too): its member access follows the run-time scope ({@see visibleFrom})
            $fc0 = (string)($f->type->class ?? '');
            if (\str_starts_with($fc0, '__closure_')) {
                self::$bound[$fc0] = true;
            } elseif (!self::$rbAllBound) {
                // (every closure, once: the walk meets this site per bind call of a program)
                foreach (self::reboundClosures($byName) as $fn => $_) {
                    self::$bound[(string)$fn] = true;
                }
                self::$rbAllBound = true;
            }
        }
        if (self::isNull($o)) {
            return;
        }
        $x = $o->type->kind === Type::KIND_OBJ && !Type::isClosureLike($o->type) ? (string)$o->type->class : '';
        $fc = (string)($f->type->class ?? '');
        if (!\str_starts_with($fc, '__closure_')) {
            if (isset(self::$rbDone[$x])) {
                return;
            }
            self::$rbDone[$x] = true;
        }
        foreach (\str_starts_with($fc, '__closure_') ? (isset($byName[$fc]) ? [$fc => self::reboundClosures($byName)[$fc] ?? null] : []) : self::reboundClosures($byName) as $fn => $thisCls) {
            if ($thisCls === null) {
                continue;
            }
            self::$bound[(string)$fn] = true;
            if (!($x !== '' && $ct->has($x) && $ct->isA($x, $thisCls))) {
                self::$rebound[(string)$fn] = true;
            }
        }
    }

    /** @var array<string, string|null> closure name → the class of its `$this` parameter (null: none), of the {@see $rbCount} functions last scanned */
    private static array $rbClosures = [];
    private static int $rbCount = -1;
    /** @var array<string, bool> a bind site with this operand class ('' unknown) ran over every closure already */
    private static array $rbDone = [];
    private static bool $rbAllBound = false;

    /**
     * The closures of `$byName` ({@see reboundScan} meets a bind site per `call` / `bindTo` call of a program, and an
     * untyped receiver made each one scan every function: 22 % of Laravel's reachability walk).
     * @param array<string, FunctionDef> $byName
     * @return array<string, string|null>
     */
    private static function reboundClosures(array $byName): array
    {
        if (self::$rbCount !== \count($byName)) {
            self::$rbClosures = [];
            self::$rbDone = [];
            self::$rbAllBound = false;
            foreach ($byName as $fn => $fd) {
                if (!\str_starts_with((string)$fn, '__closure_')) {
                    continue;
                }
                self::$rbClosures[(string)$fn] = null;
                foreach ($fd->params as $p) {
                    if ($p->name === 'this') {
                        self::$rbClosures[(string)$fn] = (string)$p->type->class;
                    }
                }
            }
            self::$rbCount = \count($byName);
        }
        return self::$rbClosures;
    }

    /** `$this` in a closure {@see reboundScan} marked: its class is the bound object's, known at run time only. */
    private function reboundThis(Node $o): bool
    {
        return isset(self::$rebound[$this->fn]) && $o instanceof LoadLocal && $o->name === 'this';
    }

    /** `$this->p` in a rebound closure: the cell-receiver read, as the front end's type of it (borrowed). */
    private function reboundRead(PropertyAccess_ $n): int
    {
        $this->anyVis = true;
        $c = $this->cellPropRead(new PropertyAccess_($n->object, $n->property, Type::cell()));
        $this->anyVis = false;
        $k = self::kind($n->type);
        if ($k === 'c' || $k === '') {
            return $c;
        }
        $en = self::enumOf($n->type);
        if ($en !== null) {
            return $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
        }
        if ($k === 'f') {
            return $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
        }
        if ($k === 'i') {
            return $this->call($n->type->kind === Type::KIND_BOOL ? CellRuntime::TRUTHY : CellRuntime::TO_INT, [$c], 'i');
        }
        return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** `$this->m(args)` in a rebound closure: the cell-receiver call (an owned cell), as the site's type. */
    private function reboundCall(MethodCall_ $n): int
    {
        $void = self::kind($n->type) === '';
        $mc = new MethodCall_($n->object, $n->method, $n->args, $void ? Type::void() : Type::cell());
        $mc->line = $n->line;
        $mc->ownLive = $n->ownLive;
        $mc->srcArgc = $n->srcArgc;
        $mc->argsUnbound = $n->argsUnbound;
        $mc->packedFixed = $n->packedFixed;
        $this->anyVis = true;
        $r = $this->cellMethodCall($mc);
        $this->anyVis = false;
        return $void ? $r : $this->cellResult($n->type, $r);
    }

    /**
     * `Closure::bind($f, $o, ...)`, `$f->bindTo($o, ...)`, `$f->call($o, ...)` on a closure: a closure receiver, or a
     * cell when no class of the program declares a method of that name.
     */
    private function isClosureBind(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\StaticCall_) {
            return \strcasecmp(\ltrim($n->class, '\\'), 'Closure') === 0 && \strcasecmp($n->method, 'bind') === 0;
        }
        if (!($n instanceof \Compile\Mir\MethodCall_) || (\strcasecmp($n->method, 'bindTo') !== 0 && \strcasecmp($n->method, 'call') !== 0)) {
            return false;
        }
        if (Type::isClosureLike($n->object->type) || \strcasecmp(\ltrim((string)($n->object->type->class ?? ''), '\\'), 'Closure') === 0) {
            return true;
        }
        if (self::kind($n->object->type) !== 'c') {
            return false;
        }
        foreach ($this->ct->classes as $cd) {
            foreach ($cd->methodNames as $mn => $_) {
                if (\strcasecmp((string)$mn, $n->method) === 0) {
                    return false;
                }
            }
        }
        return true;
    }

    /** The bind of {@see isClosureBind}: `__nat_closure_bind($f, $o[, $scope])`; `call` invokes the copy with the rest. */
    private function closureBind(Node $n): int
    {
        if (!isset($this->callees[self::CLOSURE_BIND])) {
            $this->reject('closure bind (' . self::CLOSURE_BIND . ' not loaded)', '');
        }
        $args = $n instanceof \Compile\Mir\MethodCall_ ? \array_merge([$n->object], $n->args) : ($n instanceof \Compile\Mir\StaticCall_ ? $n->args : []);
        $call = $n instanceof \Compile\Mir\MethodCall_ && \strcasecmp($n->method, 'call') === 0;
        if (\count($args) < 2 || self::hasSpread($args)) {
            $this->reject('closure bind arguments', '');
        }
        $b = new Call(self::CLOSURE_BIND, $call ? \array_slice($args, 0, 2) : \array_slice($args, 0, 3), Type::cell());
        $b->line = $n->line;
        $live = $n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\StaticCall_ ? $n->ownLive : [];
        $b->ownLive = $live;
        if (!$call) {
            return $this->cellResult($n->type, $this->userCall($b));
        }
        $inv = new Invoke_($b, \array_slice($args, 2), $n->type);
        $inv->line = $n->line;
        $inv->ownLive = $live;
        return $this->invokeDyn($inv);
    }

    /**
     * `$o->m(...$xs)` / `C::m(...$xs)`: the callable array `[$o, 'm']` / `['C', 'm']` called through the method's thunk,
     * the arguments bound at run time.
     * @param Node[] $args
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function spreadMethod(Node $recv, string $method, array $args, Type $t, int $line, array $live): int
    {
        $vt = Type::vec(Type::cell());
        $rc = $recv->type->kind === Type::KIND_OBJ ? (string)$recv->type->class : '';
        $mfn = $rc !== '' && $this->ct->has($rc) ? $this->ct->methodFn($rc, $method) : '';
        if ($mfn !== '' && !isset(self::$thunkOf[$mfn])) {
            // ponytail: no thunk takes its signature (a default that is not a constant): refused, not php's Error at run time
            $this->reject('spread into ' . $rc . '::' . $method . ' (no thunk for its signature)', '');
        }
        $arr = new \Compile\Mir\ArrayLit([new \Compile\Mir\ArrayElement_(null, $recv),
            new \Compile\Mir\ArrayElement_(null, new \Compile\Mir\StringConst($method, Type::string_()))], $vt);
        $inv = new Invoke_($arr, $args, $t);
        $inv->line = $line;
        $inv->ownLive = $live;
        return $this->invokeArr($inv);
    }

    /**
     * `[a, ...$xs, b]`: the leading elements as a literal, then `__nat_spread` per spread (php 8.1: integer keys
     * appended, string keys kept) and for the elements after one; converted to the literal's element class
     * ({@see ArrayRuntime::TYPED}) when that is not a cell.
     */
    private function spreadLit(\Compile\Mir\ArrayLit $n): int
    {
        if (!isset($this->callees[self::DYN_SPREAD])) {
            $this->reject('array spread (' . self::DYN_SPREAD . ' not loaded)', '');
        }
        $vt = Type::vec(Type::cell());
        /** @var \Compile\Mir\ArrayElement_[] $cur */
        $cur = [];
        $acc = null;
        foreach ($n->elements as $el) {
            if ($el->value instanceof \Compile\Mir\Spread_) {
                if ($cur !== [] || $acc === null) {
                    $acc = $acc === null ? new \Compile\Mir\ArrayLit($cur, $vt) : new Call(self::DYN_SPREAD, [$acc, new \Compile\Mir\ArrayLit($cur, $vt)], $vt);
                    $cur = [];
                }
                $acc = new Call(self::DYN_SPREAD, [$acc, $el->value->operand], $vt);
                $acc->line = $n->line;
                continue;
            }
            if ($acc !== null && $el->key !== null && !($el->key instanceof \Compile\Mir\StringConst && !\is_numeric($el->key->value))) {
                // (a string key after a spread is kept by the spread of the elements after it, as the literal keeps it; an
                // integer or computed key would be renumbered there: it is set as `$acc[$k] = $v`)
                if (!isset($this->callees[self::DYN_SPREAD_SET])) {
                    $this->reject('keyed element after a spread (' . self::DYN_SPREAD_SET . ' not loaded)', '');
                }
                if ($cur !== []) {
                    $acc = new Call(self::DYN_SPREAD, [$acc, new \Compile\Mir\ArrayLit($cur, $vt)], $vt);
                    $cur = [];
                }
                $acc = new Call(self::DYN_SPREAD_SET, [$acc, $el->key, $el->value], $vt);
                $acc->line = $n->line;
                continue;
            }
            $cur[] = $el;
        }
        if ($cur !== [] && $acc !== null) {
            $acc = new Call(self::DYN_SPREAD, [$acc, new \Compile\Mir\ArrayLit($cur, $vt)], $vt);
        }
        $a = $this->userCall($acc ?? new \Compile\Mir\ArrayLit($cur, $vt));
        foreach ($n->elements as $el) {
            // a spread into a by-ref pack (LowerFns::lowerRefSpread): its temp of references (`__rsp_N`) is done once the
            // pack shares them; left alive to the end of the scope it kept every element a shared reference after the call
            $op = $el->value instanceof \Compile\Mir\Spread_ ? $el->value->operand : null;
            $last = $op instanceof Block && $op->stmts !== [] ? $op->stmts[\count($op->stmts) - 1] : null;
            if ($last instanceof LoadLocal && \str_starts_with($last->name, '__rsp_') && isset($this->locals[$last->name]) && !$this->isRef($last->name)) {
                if (($this->localKind[$last->name] ?? '') === 'a') {
                    $this->arrRelease($this->local($last->name));
                    $this->emit(new LirOp('const', $this->local($last->name), [], 0));
                }
            }
        }
        // a list of arrays is a buffer of array words to its consumer whatever its inner class (that level is the arrays' own)
        if (!self::typedElems($n->type) && !($n->type->isArray() && $n->type->element !== null && self::kind($n->type->element) === 'a')) {
            return $a;
        }
        $t = $this->typedConv($a, $n->type, $this->convPre($n->type), $this->lit(' given'));
        $this->checkExc($this->stmtLive);
        $this->arrRelease($a);
        return $t;
    }

    /** The buffer (borrowed) of an array argument of a native builtin: an array value, or a cell holding one. */
    private function natArr(Node $a): int
    {
        return self::kind($a->type) === 'a' ? $this->expr($a) : $this->aluK('andi', $this->cellOf($a), MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** A counted cell result `$r` as a value of type `$t` (the cell given back once converted). */
    private function cellResult(Type $t, int $r, string $prefix = '', string $suffix = ''): int
    {
        $want = self::kind($t);
        if ($want === 'c' || $t->kind === Type::KIND_VOID || $want === '') {
            return $r;
        }
        $m2 = \count($this->tmpV);
        $this->pushTmp($r, 'c');
        if ($prefix !== '' && ($t->kind === Type::KIND_ARRAY || ($want === 'o' && $this->ct->has($t->class ?? '')))) {
            // a write-back: the tag (and class) checked, the payload keeps the cell's count
            $p = $this->unboxPtr($t, $r, $prefix, $suffix);
            $this->truncTmp($m2);
            return $p;
        }
        if ($want === 'o' || $want === 'a') {
            // the payload keeps the cell's count: no drop
            $this->truncTmp($m2);
            return $this->aluK('andi', $r, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        // (a string slot is also a `?string` one: the type erases null, so a null cell is the null string)
        $nul = $t->kind === Type::KIND_STRING;
        $v = $prefix !== '' ? $this->unboxTo($t, $r, $prefix, $suffix, $nul) : $this->unboxTo($t, $r, 'Return value must be of type ' . $t->toString(), ' returned', $nul);
        $this->truncTmp($m2);
        $this->cellDrop($r);
        return $v;
    }

    /** Builtins of the callables work; -1 when `$n` is none. */
    private function cloBuiltin(Call $n): int
    {
        $a = $n->args;
        $fn = $n->function;
        $msg = \count($a) === 1 && $a[0] instanceof \Compile\Mir\StoreLocal ? $a[0]->value : ($a[0] ?? null);
        if ($fn === '__mir_throw_type_error' && \count($a) === 1 && $msg instanceof \Compile\Mir\Concat && $msg->left instanceof \Compile\Mir\StringConst
            && $msg->right instanceof \Compile\Mir\Concat && $msg->right->right instanceof \Compile\Mir\StringConst
            && $msg->right->left instanceof Call && $msg->right->left->function === 'get_debug_type' && \count($msg->right->left->args) === 1) {
            // `TypeError(head . get_debug_type($v) . tail)` (the front end's typed-slot guard, TypeCheck::arrayPropTypeError; its
            // message spilled to a temp): the shared cold raise names the value as php's message does ("true", not "bool")
            if ($a[0] instanceof \Compile\Mir\StoreLocal) {
                $this->expr(new \Compile\Mir\StoreLocal($a[0]->name, new \Compile\Mir\StringConst('', Type::string_()), $a[0]->type));
            }
            [$cv, $_] = $this->boxNode($msg->right->left->args[0]);
            $this->raiseVal('TypeError', $msg->left->value, $cv, $msg->right->right->value);
            $this->start($this->f->newBlock());
            return self::kind($n->type) === 'i' ? $this->kInt(0) : $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if (($fn === '__mir_throw_error' || $fn === '__mir_throw_type_error' || $fn === '__mir_throw_argcount_error') && \count($a) === 1 && self::kind($a[0]->type) === 's') {
            $m = $this->expr($a[0]);
            $this->raise($fn === '__mir_throw_error' ? 'Error' : ($fn === '__mir_throw_type_error' ? 'TypeError' : 'ArgumentCountError'), $m, $this->freshStr($a[0]));
            $this->start($this->f->newBlock());
            return self::kind($n->type) === 'i' ? $this->kInt(0) : $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if ($fn === '__mir_to_cell' && \count($a) === 1) {
            // a counted cell (its consumer drops it): a borrowed payload takes a count
            [$c, $raw] = $this->boxNode($a[0]);
            $this->cellCoOwn($a[0], $c, $raw);
            return $c;
        }
        if ($fn === 'is_callable' && \count($a) === 3 && $a[2] instanceof LoadLocal && self::kind($a[2]->type) === 's' && self::kind($a[0]->type) !== ''
            && isset($this->callees[self::CALLABLE_SYNTAX]) && isset($this->callees[self::CALLABLE_NAME])) {
            // the textual name out-parameter (the front end gave it a string local; `$syntax_only` is read as false, a full check):
            // the callable is evaluated once, as a cell
            $mark = \count($this->tmpV);
            [$c, $owned] = $this->cellRecv($a[0], []);
            $recv = new LoadLocal($this->bindCellRecv($c), Type::cell());
            $this->expr(new StoreLocal($a[2]->name, $this->synth(self::CALLABLE_NAME, [$recv], Type::string_(), $n), Type::string_()));
            $r = $this->userCall($this->synth(self::CALLABLE_SYNTAX, [$recv, $a[1]], Type::bool_(), $n));
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return $r;
        }
        if ($fn === 'is_callable' && (\count($a) === 1 || \count($a) === 2)) {
            $k = self::kind($a[0]->type);
            if ($k === 'o') {
                $o = $this->expr($a[0]);
                $yes = Type::isClosureLike($a[0]->type);
                if (!$yes) {
                    $yes = true;
                    foreach ($this->ct->concreteOf($a[0]->type) ?? [] as $c) {
                        $yes = $yes && $this->ct->resolve($c, '__invoke') !== '';
                    }
                }
                if ($this->freshObj($a[0])) {
                    $this->objRelease($o);
                }
                return $this->kInt($yes ? 1 : 0);
            }
            if ($k === 'i' || $k === 'f') {
                $this->expr($a[0]);
                return $this->kInt(0);
            }
            if (!isset($this->callees[self::IS_CALLABLE])) {
                $this->reject('builtin is_callable (' . self::IS_CALLABLE . ' not loaded)', '');
            }
            return $this->userCall($this->synth(self::IS_CALLABLE, [$a[0]], Type::bool_(), $n));
        }
        if (!isset(self::NAT[$fn])) {
            return -1;
        }
        if ($fn === self::UNSER_STORE) {
            return $this->unserStore($n);
        }
        if ($fn === '__nat_mres') {
            return $this->methLookup($a);
        }
        if ($fn === '__nat_dsite' && $a[0] instanceof \Compile\Mir\StringConst) {
            // a dynamic call site's record ({@see dynSite}): an argument of a table-backed method-call helper
            return $this->adrSym($this->dynSiteRec($a[0]->value));
        }
        if ($fn === '__nat_mput' || $fn === '__nat_mname') {
            if ($fn === '__nat_mname') {
                return $this->ldw($this->expr($a[0]), MemoryAbi::MTAB_IC_NAME);
            }
            // a `__call` class's cache entry: (key, {@see MMAGIC}, no receiver, the name as written)
            $this->tablesUsed = true;
            $key = $this->icKey($this->cellCid($this->cellOf($a[0])), $this->expr($a[3]));
            $e = $this->icSlot($this->expr($a[1]), $key);
            $this->emit(new LirOp('st', -1, [$key, $e], 0));
            $this->emit(new LirOp('st', -1, [$this->symAdr(self::symbol(self::MMAGIC)), $e], MemoryAbi::MTAB_IC_THUNK));
            $this->emit(new LirOp('st', -1, [$this->kInt(0), $e], MemoryAbi::MTAB_IC_MASK));
            $this->emit(new LirOp('st', -1, [$this->expr($a[2]), $e], MemoryAbi::MTAB_IC_NAME));
            return $e;
        }
        if ($fn === '__nat_mdecl') {
            // the declaring class's name of object cell `$a[0]`'s row for lowercased name `$a[1]` ('' none): an Error's text
            $this->tablesUsed = true;
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$this->lit('')]));
            $done = $this->f->newBlock();
            $row = $this->methRow($this->cellOf($a[0]), $this->expr($a[1]), $done);
            $this->emit(new LirOp('mov', $d, [$this->ldw($row, MemoryAbi::MTAB_ROW_DNAME)]));
            $this->br($done);
            $this->start($done);
            return $d;
        }
        if ($fn === '__nat_word' || $fn === '__nat_str') {
            if (!($a[0] instanceof \Compile\Mir\IntConst)) {
                $this->rejectNode($a[0]);
            }
            $this->tablesUsed = true;
            $i = $this->expr($a[1]);
            $p = $this->alu('add', $this->adrSym('nrt_ctab' . (string)$a[0]->value), $this->aluK('lsli', $i, 3));
            return $this->ldw($p, 0);
        }
        if ($fn === '__nat_tref_w' || $fn === '__nat_tref_s') {
            // a word of a typed-reference record / box / source list (prelude/native/refs.php); a string is an immortal literal
            return $this->ldw($this->alu('add', $this->expr($a[0]), $this->expr($a[1])), 0);
        }
        if ($fn === '__nat_tref_isa') {
            // object cell `$a[0]` of a class in record `$a[1]`'s id table
            $o = $this->aluK('andi', $this->cellOf($a[0]), MemoryAbi::CELL_PAYLOAD_MASK);
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            $tab = $this->ldw($this->expr($a[1]), 16);
            return $this->call(ObjectRuntime::CID_IN, [$cid, $this->aluK('addi', $tab, 8), $this->ldw($tab, 0)], 'i');
        }
        if ($fn === '__nat_tref_val') {
            // the value a box holds (a plain cell), +1
            $c = $this->cellMark($this->boxLoad($this->expr($a[0]), 'c'));
            $this->cellRetain($c);
            return $c;
        }
        if ($fn === '__nat_tref_put') {
            $bx = $this->expr($a[0]);
            $v = $this->cellElemWord($a[1]);
            $old = $this->cellMark($this->boxLoad($bx, 'c'));
            $this->boxStore($bx, $v, 'c');
            $this->cellDrop($old);
            return $this->kInt(0);
        }
        if ($fn === '__nat_a_refs' || $fn === '__nat_spread_c') {
            // a spread that keeps reference elements (prelude/native/callables.php __nat_spread): only a cell buffer of a
            // program with REF cells holds one
            $xs = $this->natArr($a[\count($a) - 1]);
            if ($fn === '__nat_spread_c') {
                return $this->call(ArrayRuntime::SPREAD_C, [$this->natArr($a[0]), $xs], 'a');
            }
            $r = $this->f->newVreg();
            $this->emit(new LirOp('const', $r, [], 0));
            if (!Program::$refCells) {
                return $r;
            }
            $go = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$xs], 0, true, '', 'eq', $join->id, $go->id));
            $this->start($go);
            $h = $this->aluK('andi', $this->ldw($xs, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
            $this->emit(new LirOp('cset', $r, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq'));
            $this->br($join);
            $this->start($join);
            return $r;
        }
        if ($fn === '__nat_elem_ref') {
            // element `$a[1]` of array `$a[0]` is a REF cell another holder shares (var_dump's `&`): a static box counts as shared
            $r = $this->f->newVreg();
            $this->emit(new LirOp('const', $r, [], 0));
            if (!Program::$refCells) {
                return $r;
            }
            $arr = $this->natArr($a[0]);
            $key = $this->cellOf($a[1]);
            $join = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$arr], 0, true, '', 'eq', $join->id, $go->id));
            $this->start($go);
            $go = $this->f->newBlock();
            $h = $this->aluK('andi', $this->ldw($arr, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
            $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'ne', $join->id, $go->id));
            $this->start($go);
            $go = $this->f->newBlock();
            $p = $this->call(ArrayRuntime::LOOKUP_C, [$arr, $key], 'i');
            $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $go->id));
            $this->start($go);
            $ref = $this->f->newBlock();
            $w = $this->ldw($p, 0);
            $this->refTest($w, $ref, $join);
            $this->start($ref);
            $rc = $this->ldw($this->refBoxOf($w), MemoryAbi::REF_RC_OFFSET);
            $this->emit(new LirOp('cset', $r, [$rc], 1, true, '', 'ne'));
            $this->br($join);
            $this->start($join);
            return $r;
        }
        if ($fn === '__nat_obj_thunk') {
            $c = $this->cellOf($a[0]);
            return $this->ldw($this->ldw($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK), MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::thunkAt());
        }
        if ($fn === '__nat_class_name') {
            if ($this->rt !== null) {
                $this->rt->needsCname = true;
            }
            return $this->call(CellRuntime::CNAME, [$this->expr($a[0])], 's');
        }
        if ($fn === '__nat_argv') {
            // the element words of a packed cell array (built by appends in __nat_call_arr), borrowed
            $p = self::kind($a[0]->type) === 'a' ? $this->expr($a[0]) : $this->aluK('andi', $this->cellOf($a[0]), MemoryAbi::CELL_PAYLOAD_MASK);
            return $this->aluK('addi', $p, MemoryAbi::ARRAY_HEADER_SIZE);
        }
        if ($fn === '__nat_clo_word' || $fn === '__nat_clo_str') {
            // word i of a closure's view record ({@see cloView}): a string (immortal) or the line
            $this->cloViews = true;
            $rec = $this->ldw($this->ldw($this->aluK('andi', $this->cellOf($a[0]), MemoryAbi::CELL_PAYLOAD_MASK), MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::thunkAt() + 8);
            return $this->ldw($rec, 8 * $this->constArg($a[1]));
        }
        if ($fn === '__nat_clo_cap') {
            return $this->cloCap($a);
        }
        if ($fn === '__nat_clo_rebind') {
            // the closure's rebind fn ({@see cloRebindFn}); its result (a fresh closure or 0) as a counted cell
            $this->cloRebinds = true;
            $p = $this->aluK('andi', $this->cellOf($a[0]), MemoryAbi::CELL_PAYLOAD_MASK);
            $fp = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::thunkAt() + 16);
            $r = $this->f->newVreg();
            $this->emit(new LirOp('calli', $r, [$fp, $p, $this->aluK('andi', $this->cellOf($a[1]), MemoryAbi::CELL_PAYLOAD_MASK)], 0, false, ''));
            $d = $this->cellMark($this->f->newVreg());
            $this->emit(new LirOp('const', $d, [], MemoryAbi::CELL_NULL));
            $has = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'ne', $has->id, $join->id));
            $this->start($has);
            $this->emit(new LirOp('mov', $d, [$this->boxPayload($r, MemoryAbi::CELL_TAG_OBJ)]));
            $this->start($join);
            return $d;
        }
        if ($fn === '__nat_xh_call') {
            $v = $this->call(Runtime::XH_CALL, [$this->expr($a[0])], 'i');
            $this->checkExc($n->ownLive !== [] ? $n->ownLive : $this->stmtLive);
            return $v;
        }
        if ($fn === '__nat_fa_push') {
            // a thunk's func-args push ({@see makeThunk}): the surplus (none past a variadic) and the run-time count
            $this->faData();
            $argc = $this->expr($a[0]);
            $from = $this->constArg($a[2]);
            if ($from >= 0) {
                $this->emit(new LirOp('st', -1, [$this->packRest($argc, $this->expr($a[1]), $from), $this->adrSym(self::FA_ARGX)], 0));
            }
            $this->emit(new LirOp('st', -1, [$argc, $this->adrSym(self::FA_ARGC)], 0));
            return $this->kInt(0);
        }
        if ($fn === '__nat_argv_rest') {
            // a counted cell: the variadic parameter's boundary converts it (`int ...$n`)
            return $this->boxPayload($this->packRest($this->expr($a[0]), $this->expr($a[1]), $this->constArg($a[2])), MemoryAbi::CELL_TAG_ARRAY);
        }
        if ($fn === '__nat_undef') {
            return $this->cellConst(MemoryAbi::CELL_UNDEF_ARG);
        }
        if ($fn === '__nat_is_undef') {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$this->cellOf($a[0]), $this->kInt(MemoryAbi::CELL_UNDEF_ARG)], 0, false, '', 'eq'));
            return $d;
        }
        // __nat_thunk_call(thunk, recv, argc, argv): argv's cells belong to the caller (borrowed)
        $th = $this->expr($a[0]);
        $mark = \count($this->tmpV);
        $rc = $this->cellOf($a[1]);
        // a receiver computed by a call (__nat_recv) is a counted cell: held across the call, given back after
        $own = $this->cellOwned($a[1]);
        if ($own) {
            $this->pushTmp($rc, 'c');
        }
        $env = $this->aluK('andi', $rc, MemoryAbi::CELL_PAYLOAD_MASK);
        /** @var int[] $args */
        $args = [$env, $this->expr($a[2]), $this->expr($a[3])];
        /** @var string[] $targets */
        $targets = [];
        foreach (self::$thunks as $t => $_) {
            if (isset($this->callees[$t])) {
                $targets[] = self::symbol($t);
            }
        }
        $r = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('calli', $r, \array_merge([$th], $args), 0, false, \implode(',', $targets)));
        $this->checkExc($n->ownLive !== [] ? $n->ownLive : $this->stmtLive);
        $this->truncTmp($mark);
        if ($own) {
            $this->cellDrop($rc);
        }
        return $r;
    }

    /** A thunk's variadic parameter: argv's cells from `$from` to `$argc` in a fresh cell array (each retained), null when none. */
    private function packRest(int $argc, int $argv, int $from): int
    {
        $arr = $this->f->newVreg();
        $this->emit(new LirOp('const', $arr, [], 0));
        $i = $this->f->newVreg();
        $this->emit(new LirOp('const', $i, [], $from));
        $loop = $this->f->newBlock();
        $body = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->start($loop);
        $this->emit(new LirOp('cbr', -1, [$i, $argc], 0, false, '', 'ge', $done->id, $body->id));
        $this->start($body);
        $w = $this->cellMark($this->ldw($this->alu('add', $argv, $this->aluK('lsli', $i, 3)), 0));
        $this->cellRetain($w);
        $this->emit(new LirOp('call', $arr, [$arr, $w], 0, false, ArrayRuntime::APPEND));
        $this->stamp($arr, MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $this->emit(new LirOp('addi', $i, [$i], 1));
        $this->br($loop);
        $this->start($done);
        return $arr;
    }

    private function constArg(Node $n): int
    {
        if (!($n instanceof \Compile\Mir\IntConst)) {
            $this->rejectNode($n);
        }
        return $n->value;
    }

    /** `__nat_clo_cap(c, i, kind)`: capture `i` of closure `c` as a counted cell, by its kind code ({@see CAP_KINDS}). */
    /** @param Node[] $a */
    private function cloCap(array $a): int
    {
        $p = $this->aluK('andi', $this->cellOf($a[0]), MemoryAbi::CELL_PAYLOAD_MASK);
        $off = $this->aluK('addi', $this->aluK('lsli', $this->expr($a[1]), 3), MemoryAbi::OBJECT_HEADER_SIZE);
        $w = $this->ldw($this->alu('add', $p, $off), 0);
        $k = $this->f->newVreg();
        $this->emit(new LirOp('mov', $k, [$this->expr($a[2])]));
        // a by-ref capture (code + 8): the value word of its box
        $ref = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$k], 8, true, '', 'gt', $ref->id, $go->id));
        $this->start($ref);
        // (the box's kind is the run-time code's: each arm's class is checked, the word itself loaded alike)
        foreach (Program::$check ? [1 => 'i', 2 => 'b', 3 => 'f', 4 => 's', 5 => 'a', 6 => 'o', 7 => 'c'] : [] as $code => $bk) {
            $is = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$k], $code + 8, true, '', 'eq', $is->id, $next->id));
            $this->start($is);
            $this->boxCheck($w, $bk);
            $this->br($next);
            $this->start($next);
        }
        $this->boxLoad($w, '', $w);
        $this->emit(new LirOp('mov', $k, [$this->aluK('subi', $k, 8)]));
        $this->start($go);
        $d = $this->f->newVreg();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('const', $d, [], MemoryAbi::CELL_NULL));
        foreach ([1, 2, 3, 4, 5, 6, 7] as $code) {
            $y = $this->f->newBlock();
            $no = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$k], $code, true, '', 'eq', $y->id, $no->id));
            $this->start($y);
            if ($code === 1) {
                $v = $this->boxInt($w);
            } elseif ($code === 2) {
                $v = $this->boxPayload($w, MemoryAbi::CELL_TAG_BOOL);
            } elseif ($code === 3) {
                $fv = $this->f->newFvreg();
                $this->emit(new LirOp('bitsf', $fv, [$w]));
                $v = $this->boxFloat($fv);
            } elseif ($code === 7) {
                $this->cellRetain($w);
                $v = $w;
            } else {
                if ($code === 6) {
                    // an unset object capture (a top-level closure's late-bound `$this`) is null (0 is `[]` for an array)
                    $nz = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $no->id, $nz->id));
                    $this->start($nz);
                }
                $this->call($code === 4 ? Runtime::RETAIN : ($code === 5 ? ArrayRuntime::RETAIN : ObjectRuntime::RETAIN), [$w], '');
                $v = $this->boxPayload($w, [4 => MemoryAbi::CELL_TAG_PTR, 5 => MemoryAbi::CELL_TAG_ARRAY, 6 => MemoryAbi::CELL_TAG_OBJ][$code]);
            }
            $this->emit(new LirOp('mov', $d, [$this->cellMark($v)]));
            $this->br($join);
            $this->start($no);
        }
        $this->start($join);
        return $this->cellMark($d);
    }

    /** Native builtins only the prelude/native callables runtime calls (their PHP twins give the front end types). */
    public const NAT = ['__nat_word' => true, '__nat_str' => true, '__nat_obj_thunk' => true, '__nat_class_name' => true,
        '__nat_thunk_call' => true, '__nat_argv' => true, '__nat_undef' => true, '__nat_is_undef' => true,
        '__nat_clo_word' => true, '__nat_clo_str' => true, '__nat_clo_cap' => true,
        '__nat_argv_rest' => true, '__nat_fa_push' => true, '__nat_clo_rebind' => true, '__nat_xh_call' => true,
        '__nat_tref_w' => true, '__nat_tref_s' => true, '__nat_tref_val' => true, '__nat_tref_put' => true, '__nat_tref_isa' => true,
        '__nat_a_refs' => true, '__nat_spread_c' => true, '__nat_elem_ref' => true, '__nat_unser_store' => true, '__nat_mres' => true, '__nat_mdecl' => true, '__nat_mput' => true, '__nat_mname' => true, '__nat_dsite' => true];
    public const IS_CALLABLE = '__nat_is_callable';
    /** A cell method call site's lookup (prelude/native/callables.php; docs/design/native/name-tables.md). */
    public const MRES = '__nat_meth_res';
    public const MMSG = '__nat_meth_msg';
    public const MMISS = '__nat_meth_miss';
    public const MMAGIC = '__nat_magic_call';
    private const MTAB = 'nrt_mtab';
    /** is_callable's textual name (prelude/native/callables.php). */
    public const CALLABLE_NAME = '__nat_callable_name';
    /** is_callable's `$syntax_only` form (prelude/native/callables.php). */
    public const CALLABLE_SYNTAX = '__nat_is_callable_syntax';
    public const XH_DISPATCH = '__nat_xh_dispatch';
    public const XH_STACK = '__nat_xh_stack';

    private bool $tablesUsed = false;

    // ── per-program data and functions ────────────────────────────────

    /**
     * Descriptors and drop fns of the closures this program makes ({@see ClassTable::$closureId}, captures
     * released in order, the thunk word), and the callables tables `__nat_word` / `__nat_str` read.
     * @return LirFunc[]
     */
    private function closureFunctions(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($this->usedClosures as $id => $_) {
            $caps = self::$cloCaps[$id];
            $sym = $this->cloDescSym($id);
            $drop = 'nrt_drop_clo_' . (string)$id;
            $b = null;
            foreach ($caps as $i => $t) {
                $k = self::kind($t);
                $ref = $this->cloRef($id, $i);
                if (!$ref && $k !== 's' && $k !== 'a' && $k !== 'c' && !($k === 'o' && self::enumOf($t) === null)) {
                    continue;
                }
                if ($b === null) {
                    $b = new LirBuilder($drop);
                    $p = $b->param();
                }
                $v = $b->ld($p, MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i);
                $b->call($ref ? $this->capRel($t) : ($k === 's' ? Runtime::RELEASE : ($k === 'a' ? ArrayRuntime::RELEASE : ($k === 'c' ? CellRuntime::DROP : ObjectRuntime::RELEASE))), [$v], false);
            }
            $size = MemoryAbi::OBJECT_HEADER_SIZE + 8 * \count($caps);
            $this->ptrData[$sym] = \pack('P', $this->ct->closureId) . \str_repeat("\0", ClassTable::descriptorSize() - 8)
                . \pack('P', ObjectRuntime::poolClass($size)) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0)
                . \pack('P', self::fccWord(($this->callees['__closure_' . (string)$id] ?? null)?->fccIdentity ?? ''));
            /** @var array<int, string> $rel */
            $rel = [];
            if ($b !== null) {
                $b->ret();
                $out[] = $b->f;
                $rel[MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET] = $drop;
            }
            $th = self::$thunkOf['__closure_' . (string)$id] ?? '';
            if ($th !== '' && isset($this->callees[$th])) {
                $rel[self::thunkAt()] = self::symbol($th);
            }
            if ($this->cloViews) {
                $rel[self::thunkAt() + 8] = $this->cloView($id);
            }
            if ($this->cloRebinds) {
                $out[] = $this->cloRebindFn($id, $size);
                $rel[self::thunkAt() + 16] = 'nrt_rebind_clo_' . (string)$id;
            }
            $cct = $this->ccTable('#' . (string)$id, 'nrt_cct_clo_' . (string)$id, $this->ccClosureRows($id), false);
            if ($cct !== '') {
                $rel[ClassTable::ccAt()] = $cct;
            }
            if ($rel !== []) {
                $this->relocs[$sym] = $rel;
            }
        }
        if ($this->tablesUsed) {
            $this->callableTables();
        }
        return $out;
    }

    /** Is capture `$i` of closure `$id` by reference (its env word a box)? */
    private function cloRef(int $id, int $i): bool
    {
        return ($this->callees['__closure_' . (string)$id] ?? null)?->params[$i]->byRef ?? false;
    }

    /** The release of a by-ref capture's box, holding a value of the literal's capture type `$t`. */
    private function capRel(Type $t): string
    {
        $sym = $this->boxRelFor($t, self::kind($t));
        if ($sym === null) {
            $this->reject('by-ref capture box', $t->toString());
        }
        return $sym;
    }

    /** Some code rebinds a closure ({@see cloRebindFn}): every closure descriptor points at its rebind fn. */
    private bool $cloRebinds = false;

    /**
     * `nrt_rebind_clo_<id>(old, newThis)`: a copy of closure `old` (each capture co-owned) whose `$this` capture is
     * `newThis` (retained; 0 unbinds); 0 when `newThis` is not of the class the body was compiled for (the body
     * reads `$this` at that class's offsets). A closure without a `$this` capture is copied as it is.
     */
    private function cloRebindFn(int $id, int $size): LirFunc
    {
        $b = new LirBuilder('nrt_rebind_clo_' . (string)$id);
        $old = $b->param();
        $nt = $b->param();
        $names = self::$cloMeta[$id][2] ?? [];
        $ti = \array_search('this', $names, true);
        $hasThis = $ti !== false;
        $fd = $this->callees['__closure_' . (string)$id] ?? null;
        // a cell `$this` (an untyped late-bound one, MirFixups) holds any object, boxed
        $cellThis = $hasThis && $fd !== null && isset($fd->params[$ti]) && self::kind($fd->params[$ti]->type) === 'c';
        if ($hasThis && !$cellThis && !isset(self::$rebound['__closure_' . (string)$id])) {
            $cls = $fd !== null && isset($fd->params[$ti]) ? (string)$fd->params[$ti]->type->class : '';
            $ok = $b->block();
            $chk = $b->block();
            $b->cbr('eq', $nt, 0, true, $ok, $chk);
            $b->at($chk);
            if (NativeLib::$building) {
                // (which classes are a $cls: the program's to say)
                $is = NativeLib::import(['i', \ltrim($cls, '\\'), 'bool', 'mixed']);
                $next = $b->block();
                $b->cbr('ne', $b->call(self::symbol($is), [$b->op('orr', $nt, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ)))]), 0, true, $ok, $next);
                $b->at($next);
            }
            $cid = $b->ld($b->ld($nt, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            foreach (!NativeLib::$building && $cls !== '' && $this->ct->has($cls) ? $this->ct->idsOf($cls) : [] as $cid0) {
                $next = $b->block();
                $b->cbr('eq', $cid, $cid0, true, $ok, $next);
                $b->at($next);
            }
            $b->ret($b->k(0));
            $b->at($ok);
        }
        $new = ObjectRuntime::newSym($size);
        $desc = $b->adr($this->cloDescSym($id));
        $p = $b->call($new, $new === ObjectRuntime::NEW ? [$b->k($size), $desc] : [$desc]);
        foreach (self::$cloCaps[$id] ?? [] as $i => $t) {
            $off = MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i;
            $k = self::kind($t);
            $v = $hasThis && $i === $ti ? $nt : $b->ld($old, $off);
            if ($cellThis && $i === $ti) {
                $v = $b->k(MemoryAbi::CELL_NULL);
                $box = $b->block();
                $boxed = $b->block();
                $b->cbr('eq', $nt, 0, true, $boxed, $box);
                $b->at($box);
                $b->op('orr', $nt, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ)), $v);
                $b->br($boxed);
                $b->at($boxed);
            }
            $sym = $this->cloRef($id, $i) ? RefRuntime::RETAIN : ($k === 's' ? Runtime::RETAIN : ($k === 'a' ? ArrayRuntime::RETAIN : ($k === 'c' ? CellRuntime::RETAIN
                : ($k === 'o' && self::enumOf($t) === null ? ObjectRuntime::RETAIN : ''))));
            if ($sym !== '') {
                $go = $b->block();
                $skip = $b->block();
                $b->cbr('eq', $v, 0, true, $skip, $go);
                $b->at($go);
                $b->call($sym, [$v], false);
                $b->at($skip);
            }
            $b->st($v, $p, $off);
        }
        $b->ret($p);
        return $b->f;
    }

    /** Some code prints a closure ({@see cloView}): every closure descriptor points at its view record. */
    private bool $cloViews = false;

    /** php 8.4's name of closure `$id`: `{closure:<where>:<line>}`, where = the file, the enclosing `f()` / `C::m()` / closure. */
    private function cloName(int $id): string
    {
        [$from, $line] = self::$cloMeta[$id] ?? ['', 0];
        $fd = $this->callees['__closure_' . (string)$id] ?? null;
        $where = $fd !== null ? $fd->file : '';
        if (\str_starts_with($from, '__closure_') && \ctype_digit(\substr($from, 10))) {
            $where = $this->cloName((int)\substr($from, 10));
        } elseif ($from !== '__main' && $from !== '' && isset($this->callees[$from])) {
            $where = $this->fnDisplay($this->callees[$from]) . '()';
        }
        return '{closure:' . $where . ':' . (string)$line . '}';
    }

    /** php's name of closure `$id` in messages: its {@see cloName}, after `C::` when declared in a class scope. */
    private function cloDisplay(int $id): string
    {
        for ($from = self::$cloMeta[$id][0] ?? ''; \str_starts_with($from, '__closure_'); $from = self::$cloMeta[(int)\substr($from, 10)][0] ?? '') {
        }
        $d = $from !== '' && $from !== '__main' && isset($this->callees[$from]) ? $this->fnDisplay($this->callees[$from]) : '';
        $p = \strrpos($d, '::');
        return ($p === false ? '' : \substr($d, 0, $p + 2)) . $this->cloName($id);
    }

    /**
     * The view record of closure `$id` (`nrt_clv_<id>`): name, file, line, its parameters (`$a` / `&$b`, a `?`
     * prefix when optional, comma-separated), capture names and capture kind codes ({@see CAP_KINDS}).
     */
    private function cloView(int $id): string
    {
        $sym = 'nrt_clv_' . (string)$id;
        if (isset($this->ptrData[$sym])) {
            return $sym;
        }
        [, $line, $names] = self::$cloMeta[$id] ?? ['', 0, []];
        $fd = $this->callees['__closure_' . (string)$id] ?? null;
        /** @var string[] $ps */
        $ps = [];
        $kinds = '';
        foreach (self::$cloCaps[$id] ?? [] as $i => $t) {
            $code = self::enumOf($t) !== null ? 0 : (self::CAP_KINDS[$t->kind] ?? 0);
            // a by-ref capture's word is its box: +8 reads through it
            $kinds .= \chr(48 + ($code !== 0 && $this->cloRef($id, $i) ? $code + 8 : $code));
        }
        foreach ($fd !== null ? \array_slice($fd->params, \count($names)) : [] as $p) {
            $ps[] = ($p->default !== null || $p->variadic ? '?' : '') . ($p->byRef ? '&' : '') . '$' . $p->name;
        }
        $this->ptrData[$sym] = \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', $line)
            . \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', MemoryAbi::STRING_HEADER_SIZE);
        $this->relocs[$sym] = [0 => $this->tabStr($this->cloName($id)), 8 => $this->tabStr($fd !== null ? $fd->file : ''),
            24 => $this->tabStr(\implode(',', $ps)), 32 => $this->tabStr(\implode(',', $names)), 40 => $this->tabStr($kinds)];
        return $sym;
    }

    /** Capture kind codes of a view record: 1 int, 2 bool, 3 float, 4 string, 5 array, 6 object, 7 cell (0: not shown). */
    private const CAP_KINDS = [Type::KIND_INT => 1, Type::KIND_BOOL => 2, Type::KIND_FLOAT => 3, Type::KIND_STRING => 4,
        Type::KIND_ARRAY => 5, Type::KIND_OBJ => 6, Type::KIND_UNION => 6, Type::KIND_CELL => 7];

    /** The thunk word of class `$c`'s descriptor: its `__invoke` thunk ('' = not callable). */
    private function invokeThunk(string $c): string
    {
        $fn = $this->ct->methodFn($c, '__invoke');
        $th = $fn === '' ? '' : (self::$thunkOf[$fn] ?? '');
        return $th !== '' && isset($this->callees[$th]) ? self::symbol($th) : '';
    }

    /**
     * `nrt_ctab0` functions `[n, (lcname, thunk)…]`, `nrt_ctab1` methods `[n, (cid, lcname, name, thunk, static, vis | holder << 2)…]`
     * (one row per instantiated class that has the method), `nrt_ctab2` classes `[n, (lcname, cid, name)…]`.
     */
    private function callableTables(): void
    {
        /** @var array<int, array{0: string, 1: string}> $fns */
        $fns = [];
        foreach (self::$fnTab as $lc => $th) {
            if (isset($this->callees[$th])) {
                $fns[] = [(string)$lc, self::symbol($th)];
            }
        }
        $bytes = \pack('P', \count($fns));
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($fns as [$lc, $th]) {
            $rel[\strlen($bytes)] = $this->tabStr($lc);
            $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE);
            $rel[\strlen($bytes)] = $th;
            $bytes .= \pack('P', 0);
        }
        $this->ptrData['nrt_ctab0'] = $bytes;
        $this->relocs['nrt_ctab0'] = $rel;
        /** @var array<string, bool> $classes */
        $classes = [];
        $n = 0;
        $bytes = '';
        $rel = [];
        foreach (self::$methTab as [$c, $m, $th]) {
            if (!isset($this->callees[$th]) || !$this->ct->has($c)) {
                continue;
            }
            $classes[$c] = true;
            $fd = $this->callees[$this->ct->methodFn($c, $m)] ?? null;
            $static = $fd === null || \count($fd->params) === 0 || $fd->params[0]->name !== 'this';
            $off = 8 + \strlen($bytes);
            $bytes .= \pack('P', $this->ct->classId($c));
            $rel[$off + 8] = $this->tabStr(\strtolower($m));
            $rel[$off + 16] = $this->tabStr($m);
            $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', MemoryAbi::STRING_HEADER_SIZE);
            $rel[$off + 24] = self::symbol($th);
            $bytes .= \pack('P', 0) . \pack('P', $static ? 1 : 0);
            // word 5: the method's visibility (0 public, 1 protected, 2 private) | the class whose body runs << 2 (`__nat_dyn_vis`)
            $holder = $this->ct->resolve($c, $m);
            $mm = null;
            if ($holder !== '' && isset($this->ct->classes[$holder])) {
                foreach ($this->ct->classes[$holder]->methodMeta as $mk => $meta) {
                    if (\strcasecmp((string)$mk, $m) === 0) {
                        $mm = $meta;
                        break;
                    }
                }
            }
            $vis = $mm === null ? 0 : ($mm->visibility === 'private' ? 2 : ($mm->visibility === 'protected' ? 1 : 0));
            $bytes .= \pack('P', $vis === 0 ? 0 : ($this->ct->classId($holder) << 2) | $vis);
            $n++;
        }
        $this->ptrData['nrt_ctab1'] = \pack('P', $n) . $bytes;
        $this->relocs['nrt_ctab1'] = $rel;
        foreach (self::$staticClasses as $c => $_) {
            $classes[$c] = true;
        }
        foreach (self::$dynScopes as $c => $_) {
            if ($this->ct->has((string)$c)) {
                $classes[(string)$c] = true;
            }
        }
        $bytes = \pack('P', \count($classes));
        $rel = [];
        foreach ($classes as $c => $_) {
            $rel[\strlen($bytes)] = $this->tabStr(\strtolower(\ltrim($this->ct->classes[$c]->display(), '\\')));
            $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE) . \pack('P', $this->ct->classId($c));
            $rel[\strlen($bytes)] = $this->tabStr(\ltrim($this->ct->classes[$c]->display(), '\\'));
            $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE);
        }
        $this->ptrData['nrt_ctab2'] = $bytes;
        $this->relocs['nrt_ctab2'] = $rel;
        // 3: each thunk's parameter names `[n, (thunk, "a,b")…]` (named arguments to a callable)
        $bytes = '';
        $rel = [];
        $n = 0;
        foreach (self::$namedDyn ? self::$thunks : [] as $t => $row) {
            if (!isset($this->callees[$t])) {
                continue;
            }
            $rel[8 + \strlen($bytes)] = self::symbol((string)$t);
            $rel[16 + \strlen($bytes)] = $this->tabStr(\implode(',', $row[4]) . ($row[5] ? ($row[4] === [] ? '...' : ',...') : ''));
            $bytes .= \pack('P', 0) . \pack('P', MemoryAbi::STRING_HEADER_SIZE);
            $n++;
        }
        $this->ptrData['nrt_ctab3'] = \pack('P', $n) . $bytes;
        $this->relocs['nrt_ctab3'] = $rel;
        // 4: the parent relation `[n, (cid, parent cid)…]` (`__nat_dyn_vis`'s protected check)
        $bytes = '';
        $n = 0;
        foreach ($this->ct->classes as $cd) {
            if ($cd->parent !== '' && isset($this->ct->classes[$cd->parent])) {
                $bytes .= \pack('P', $cd->classId) . \pack('P', $this->ct->classes[$cd->parent]->classId);
                $n++;
            }
        }
        $this->ptrData['nrt_ctab4'] = \pack('P', $n) . $bytes;
        $this->methTable();
    }

    /**
     * `nrt_mtab` (docs/design/native/name-tables.md, offsets {@see MemoryAbi}::MTAB_*): `[n, {cid, class record}*n]` sorted by
     * class id; a record `[n, {name hash, row}*n]` sorted by the lowercased name's hash; rows and records shared by content.
     * A class with two names of one hash gets no record (its calls go the slow way).
     */
    private function methTable(): void
    {
        /** @var array<int, array<int, string>> $byCls class id → name hash → row symbol */
        $byCls = [];
        /** @var array<int, bool> $clash */
        $clash = [];
        /** @var array<int, array<int, string>> $nameAt */
        $nameAt = [];
        /** @var array<string, string> $relOf declaring class → its related-ids symbol */
        $relOf = [];
        /** @var array<string, string[]> $kids */
        $kids = [];
        foreach ($this->ct->classes as $cd) {
            if ($cd->parent !== '') {
                $kids[$cd->parent][] = $cd->name;
            }
        }
        foreach (self::$methTab as [$c, $m, $th]) {
            if (!isset($this->callees[$th]) || !$this->ct->has($c)) {
                continue;
            }
            $cid = $this->ct->classId($c);
            $l = \strtolower($m);
            $h = MemoryAbi::stringHash($l);
            $fd = $this->callees[$this->ct->methodFn($c, $m)] ?? null;
            $static = $fd === null || \count($fd->params) === 0 || $fd->params[0]->name !== 'this';
            $meta = $this->ct->classes[$c]->methodMeta[$m] ?? null;
            if ($meta === null) {
                foreach ($this->ct->classes[$c]->methodMeta as $mk => $mm) {
                    if (\strcasecmp((string)$mk, $m) === 0) {
                        $meta = $mm;
                        break;
                    }
                }
            }
            $vis = $meta === null ? 0 : ($meta->visibility === 'private' ? 2 : ($meta->visibility === 'protected' ? 1 : 0));
            $decl = $meta !== null && $meta->declaringClass !== '' && $this->ct->has($meta->declaringClass) ? $meta->declaringClass : $c;
            $words = [MemoryAbi::STRING_HEADER_SIZE, 0, $static ? 0 : -1, $vis, $vis === 0 ? 0 : $this->ct->classId($decl), 0, MemoryAbi::STRING_HEADER_SIZE];
            $dn = \ltrim($this->ct->classes[$decl]->display(), '\\');
            $rel = [MemoryAbi::MTAB_ROW_NAME => $this->tabStr($l), MemoryAbi::MTAB_ROW_THUNK => self::symbol($th), MemoryAbi::MTAB_ROW_DNAME => $this->tabStr($dn)];
            if ($vis === 1) {
                if (!isset($relOf[$decl])) {
                    // php's protected rule as visibleFrom has it: the scope and the declaring class are one line
                    /** @var array<int, bool> $ids */
                    $ids = [];
                    for ($k = $decl; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
                        $ids[$this->ct->classId($k)] = true;
                    }
                    $st = $kids[$decl] ?? [];
                    while ($st !== []) {
                        $k = (string)\array_pop($st);
                        $ids[$this->ct->classId($k)] = true;
                        foreach ($kids[$k] ?? [] as $kk) {
                            $st[] = $kk;
                        }
                    }
                    \ksort($ids);
                    $body = \pack('P', \count($ids)) . \implode('', \array_map(static fn(int $i): string => \pack('P', $i), \array_keys($ids)));
                    $relOf[$decl] = 'nrt_mrel_' . \substr(\md5($body), 0, 16);
                    $this->ptrData[$relOf[$decl]] = $body;
                }
                $rel[MemoryAbi::MTAB_ROW_REL] = $relOf[$decl];
            }
            $rs = 'nrt_mrow_' . \substr(\md5($l . "\0" . $th . "\0" . \implode(',', $words) . "\0" . ($rel[MemoryAbi::MTAB_ROW_REL] ?? '') . "\0" . $dn), 0, 16);
            if (!isset($this->ptrData[$rs])) {
                $this->ptrData[$rs] = \implode('', \array_map(static fn(int $w): string => \pack('P', $w), $words));
                $this->relocs[$rs] = $rel;
            }
            // (a name written in two cases keeps its first row; two names of one hash are a clash)
            if (($nameAt[$cid][$h] ?? $l) !== $l) {
                $clash[$cid] = true;
            }
            $nameAt[$cid][$h] = $l;
            $byCls[$cid][$h] ??= $rs;
        }
        /** @var array<int, string> $recs */
        $recs = [];
        foreach ($byCls as $cid => $rows) {
            if (isset($clash[$cid])) {
                continue;
            }
            \ksort($rows);
            $body = \pack('P', \count($rows));
            $rel = [];
            foreach ($rows as $h => $rs) {
                $rel[\strlen($body) + 8] = $rs;
                $body .= \pack('P', $h) . \pack('P', 0);
            }
            $cs = 'nrt_mrec_' . \substr(\md5($body . \implode(',', $rel)), 0, 16);
            $this->ptrData[$cs] = $body;
            $this->relocs[$cs] = $rel;
            $recs[$cid] = $cs;
        }
        \ksort($recs);
        $tab = \pack('P', \count($recs));
        $rel = [];
        foreach ($recs as $cid => $cs) {
            $rel[\strlen($tab) + 8] = $cs;
            $tab .= \pack('P', $cid) . \pack('P', 0);
        }
        $this->ptrData[self::MTAB] = $tab;
        $this->relocs[self::MTAB] = $rel;
    }

    /** A method-call inline cache entry's key: class id `$cid` seen from scope class id `$scope` ({@see MemoryAbi::MTAB_IC_KEY_SHIFT}). */
    private function icKey(int $cid, int $scope): int
    {
        return $this->alu('add', $cid, $this->aluK('lsli', $this->aluK('addi', $scope, 1), MemoryAbi::MTAB_IC_KEY_SHIFT));
    }

    /** The entry of key `$key` in method-call inline cache `$ic` ({@see MemoryAbi::MTAB_IC_SLOTS}). */
    private function icSlot(int $ic, int $key): int
    {
        $j = $this->aluK('andi', $this->alu('eor', $key, $this->aluK('lsri', $key, MemoryAbi::MTAB_IC_KEY_SHIFT)), MemoryAbi::MTAB_IC_SLOTS - 1);
        return $this->alu('add', $ic, $this->aluK('lsli', $j, MemoryAbi::MTAB_IC_ENTRY_SHIFT));
    }

    /** The `nrt_mtab` row of object cell `$c`'s class (id `$cid`, -1: loaded here) for lowercased name `$l`; none branches to `$none`. */
    private function methRow(int $c, int $l, LirBlock $none, int $cid = -1): int
    {
        $tab = $this->adrSym(self::MTAB);
        $rec = $this->call(ObjectRuntime::FIND, [$this->aluK('addi', $tab, 8), $this->ldw($tab, 0), $cid >= 0 ? $cid : $this->cellCid($c)], 'i');
        $b1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$rec], 0, true, '', 'eq', $none->id, $b1->id));
        $this->start($b1);
        $row = $this->call(ObjectRuntime::FIND, [$this->aluK('addi', $rec, 8), $this->ldw($rec, 0), $this->call(ArrayRuntime::HASH_STR, [$l], 'i')], 'i');
        $b2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$row], 0, true, '', 'eq', $none->id, $b2->id));
        $this->start($b2);
        $b3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->call(ArrayRuntime::STR_EQ, [$this->ldw($row, MemoryAbi::MTAB_ROW_NAME), $l], 'i')], 0, true, '', 'eq', $none->id, $b3->id));
        $this->start($b3);
        return $row;
    }

    /**
     * `__nat_mres($o, $l, $scope, $ic)`: object cell `$o`'s class row for lowercased name `$l` in `nrt_mtab`; visible from
     * scope class id `$scope` (0 global, {@see MemoryAbi::MTAB_SCOPE_ANY} any) it fills the next entry of the site's
     * inline cache `$ic` and answers that entry's address, else 0.
     * @param Node[] $a
     */
    private function methLookup(array $a): int
    {
        $this->tablesUsed = true;
        $c = $this->cellOf($a[0]);
        $l = $this->expr($a[1]);
        $scope = $this->expr($a[2]);
        $ic = $this->expr($a[3]);
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        $done = $this->f->newBlock();
        $cid = $this->cellCid($c);
        $row = $this->methRow($c, $l, $done, $cid);
        $ok = $this->f->newBlock();
        $vis = $this->ldw($row, MemoryAbi::MTAB_ROW_VIS);
        $np = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$vis], 0, true, '', 'eq', $ok->id, $np->id));
        $this->start($np);
        $notAny = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$scope], MemoryAbi::MTAB_SCOPE_ANY, true, '', 'eq', $ok->id, $notAny->id));
        $this->start($notAny);
        $priv = $this->f->newBlock();
        $prot = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$vis], 2, true, '', 'eq', $priv->id, $prot->id));
        $this->start($priv);
        $this->emit(new LirOp('cbr', -1, [$this->ldw($row, MemoryAbi::MTAB_ROW_DECL), $scope], 0, false, '', 'eq', $ok->id, $done->id));
        $this->start($prot);
        $rs = $this->ldw($row, MemoryAbi::MTAB_ROW_REL);
        $in = $this->call(ObjectRuntime::CID_IN, [$scope, $this->aluK('addi', $rs, 8), $this->ldw($rs, 0)], 'i');
        $this->emit(new LirOp('cbr', -1, [$in], 0, true, '', 'eq', $done->id, $ok->id));
        $this->start($ok);
        $key = $this->icKey($cid, $scope);
        $e = $this->icSlot($ic, $key);
        $this->emit(new LirOp('st', -1, [$key, $e], 0));
        $this->emit(new LirOp('st', -1, [$this->ldw($row, MemoryAbi::MTAB_ROW_THUNK), $e], MemoryAbi::MTAB_IC_THUNK));
        $this->emit(new LirOp('st', -1, [$this->ldw($row, MemoryAbi::MTAB_ROW_MASK), $e], MemoryAbi::MTAB_IC_MASK));
        $this->emit(new LirOp('mov', $d, [$e]));
        $this->br($done);
        $this->start($done);
        return $d;
    }

    /** Data symbol of an immortal string literal `$s` (shared). */
    private function tabStr(string $s): string
    {
        $sym = 'nrt_cs_' . \bin2hex($s);
        if (\strlen($sym) > 120) {
            $sym = 'nrt_cs_' . \sha1($s);
        }
        $this->data[$sym] = Runtime::literal($s);
        return $sym;
    }
}
