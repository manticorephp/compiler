<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\AllocationKind;
use Compile\Mir\ArenaContext;
use Compile\Mir\Add;
use Compile\Mir\AliasOwn;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\BitNot_;
use Compile\Mir\BitOp;
use Compile\Mir\Block;
use Compile\Mir\BoolConst;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\DoWhile_;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\For_;
use Compile\Mir\Foreach_;
use Compile\Mir\FunctionDef;
use Compile\Mir\Param;
use Compile\Mir\If_;
use Compile\Mir\IncDec;
use Compile\Mir\Instanceof_;
use Compile\Mir\IntConst;
use Compile\Mir\Isset_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MemoryOp_;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Ownership;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\OwnershipContext;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Ternary;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\Type;
use Compile\Mir\Unset_;
use Compile\Mir\VecCopyOnAssign;
use Compile\Mir\While_;

/**
 * MIR FunctionDef → LIR. Rejects (RuntimeException naming function, node kind
 * and type) anything outside the subset of docs/design/native/backend.md.
 *
 * Value classes: int / bool and string (a data pointer) in X vregs, float in d
 * vregs. Strings follow the LLVM path's ownership contract exactly: the plan
 * {@see \Compile\Mir\Passes\OwnershipFlow} wrote into the MIR (`ownOld` / `ownNew`
 * on stores, `drop` / `own_retain` ops, a return's `ownDrops`) plus the temp
 * rule {@see Ownership::tempStrOwned}. Arena allocations (ApplyMemoryMode's
 * hybrid default) bump-allocate immortal strings, reclaimed by the loop resets
 * {@see ArenaContext::canResetPerIteration} grants — the same verdict EmitLlvm reads.
 */
final class Lower
{
    use LowerArrays;
    use LowerBags;
    use LowerBuiltins;
    use LowerCellObjects;
    use LowerCellShare;
    use LowerCells;
    use LowerClosures;
    use LowerCycles;
    use LowerEnums;
    use LowerExceptions;
    use LowerFibers;
    use LowerMerge;
    use LowerGenerators;
    use LowerImports;
    use LowerObjects;
    use LowerRefl;
    use LowerRefs;
    use LowerNum;
    use LowerPtab;
    use LowerUnser;

    /** @var array<string, bool> codegen builtins the native backend lowers itself (their stdlib twins are not compiled) */
    public const BUILTIN_SET = ['Manticore\\wrapping_add' => true, 'Manticore\\wrapping_sub' => true, 'Manticore\\wrapping_mul' => true, 'strlen' => true, 'str_repeat' => true, 'abs' => true, 'sqrt' => true,
        'floor' => true, 'ceil' => true, 'count' => true, 'sizeof' => true, 'in_array' => true,
        'array_key_exists' => true, 'implode' => true, 'array_sum' => true, 'intdiv' => true, '__mc_int_div' => true, 'is_int' => true, 'is_float' => true,
        'is_string' => true, 'is_bool' => true, 'is_null' => true, 'is_array' => true, 'get_class' => true, '__mir_return_value_type' => true, 'is_object' => true,
        'ord' => true, 'chr' => true, 'substr' => true, '__ryu_msp' => true, 'intval' => true,
        'floatval' => true, 'spl_object_id' => true, '__mc_obj_addr' => true, '__mc_obj_from_addr' => true, '__mc_weak_arm' => true, '__nat_bt_objs' => true, '__mc_array_id' => true, '__mc_json_walk' => true, '__mc_json_dec' => true, '__mc_json_dec_ok' => true, '__str_byte_at' => true, '__float_bits' => true,
        '__mc_fmt_int' => true, '__mc_fmt_float' => true, '__mc_fmt_str' => true, 'max' => true, 'min' => true,
        '__mc_fast_list' => true, '__mc_fast_cat' => true, '__mc_list_range_into' => true, '__mc_list_cat_into' => true, '__mc_str_keys_into' => true,
        'exit' => true, 'die' => true, 'cstr_to_str' => true, 'str_from_buffer' => true, '__unsafe_str_alloc' => true, '__unsafe_utf8_flags' => true, '__unsafe_utf8_mark' => true, '__unsafe_checked' => true, '__native_backend' => true, 'Runtime\\Unsafe\\vec_find_set' => true, 'Runtime\\Unsafe\\find16' => true, 'Runtime\\Unsafe\\count16' => true, 'Runtime\\Unsafe\\replace16' => true, 'Runtime\\Unsafe\\reverse16' => true, 'Runtime\\Unsafe\\lookup16' => true, 'Runtime\\Unsafe\\map16' => true, 'Runtime\\Unsafe\\flip16' => true, 'Runtime\\Unsafe\\find_set16' => true, 'Runtime\\Unsafe\\find_high16' => true, '__mc_array_has_refs' => true, '__mc_sort_ints_raw' => true, '__mc_sort_strs_raw' => true, '__mc_crc32b' => true, '__mc_str_cmp_bytes' => true, 'array_pop' => true, 'array_shift' => true, 'array_unshift' => true,
        'array_key_first' => true, 'array_key_last' => true, 'int_to_ptr' => true, 'ptr_to_int' => true, 'ptr_offset' => true, 'fn_to_ptr' => true, 'current' => true, 'pos' => true, 'key' => true, 'next' => true, 'prev' => true, 'reset' => true, 'end' => true,
        'str_bytes' => true, 'manticore_raw_str_bytes' => true, 'manticore_box_int' => true, 'manticore_unbox_int' => true, 'manticore_tag' => true, 'peek_i64' => true, 'peek_i32' => true, 'peek_u32' => true, 'peek_i16' => true, 'peek_u16' => true,
        'peek_i8' => true, 'peek_u8' => true, 'peek_f64' => true, 'poke_i64' => true, 'poke_i32' => true, 'poke_i16' => true,
        'poke_i8' => true, 'poke_f64' => true, 'set_exception_handler' => true, 'restore_exception_handler' => true, '__mc_run_shutdown' => true,
        '__mir_obj_bag' => true, '__mir_fa_take' => true, '__mir_fa_takex' => true, '__mir_enum_name' => true, '__mir_object_class_id' => true, '__mir_prop_inited' => true, '__mir_init_map_ptr' => true, '__mir_init_map_words' => true,
        'method_exists' => true, '__mir_throw_error' => true, '__mir_throw_type_error' => true, '__mir_throw_argcount_error' => true, 'is_callable' => true, '__mir_to_cell' => true,
        '__mc_errno' => true, '__mir_stdin' => true, '__mir_stdout' => true, '__mir_stderr' => true,
        'print' => true, 'flush' => true, 'gc_collect_cycles' => true, 'gc_enable' => true, 'gc_disable' => true, 'gc_enabled' => true, '__mc_gc_roots' => true, '__mir_out_write_str' => true, '__mir_clock_ns' => true, 'pow' => true, 'fmod' => true, 'atan2' => true, 'hypot' => true, 'sin' => true, 'cos' => true, 'tan' => true, 'asin' => true, 'acos' => true, 'atan' => true, 'sinh' => true, 'cosh' => true, 'tanh' => true, 'exp' => true, 'log10' => true, 'log1p' => true, 'expm1' => true, 'asinh' => true, 'acosh' => true, 'atanh' => true, 'log' => true, 'is_a' => true, 'is_subclass_of' => true, '__mc_pool_start' => true, '__mir_argc' => true, '__mir_argv_at' => true, '__mir_env_count' => true, '__mir_env_at' => true,
        '__mir_ob_push' => true, '__mir_ob_pop' => true, '__mir_ob_level' => true, '__mir_ob_len' => true, '__mir_ob_peek' => true, '__mir_ob_take' => true,
        '__mir_ob_clean' => true, '__mir_ob_inuse' => true, '__mir_ob_incb' => true, '__mir_ob_implicit' => true];

    /** @var array<string, bool> the builtins above that are 16-byte block ops, one LIR op each: they skip the range check of their PHP bodies */
    public const UNSAFE_KERNELS = ['Runtime\\Unsafe\\find16' => true, 'Runtime\\Unsafe\\count16' => true, 'Runtime\\Unsafe\\replace16' => true, 'Runtime\\Unsafe\\reverse16' => true, 'Runtime\\Unsafe\\lookup16' => true, 'Runtime\\Unsafe\\map16' => true, 'Runtime\\Unsafe\\flip16' => true, 'Runtime\\Unsafe\\find_set16' => true, 'Runtime\\Unsafe\\find_high16' => true];

    /** A block op in a checked build (`__unsafe_checked()`): no builtin then, the call takes the PHP body. */
    public static function checkedKernel(string $fn): bool
    {
        // (the environment, not Program::$check: the stdlib demand asks before Program::build)
        // ponytail: find_set16 has no x86_64 encoder (SSE2 has no byte shuffle): the PHP body there and `vec_find_set()` is false; a `bt` loop if it shows up
        return isset(self::UNSAFE_KERNELS[$fn]) && (\Compile\Debug::$unsafeCheck || \getenv('NBE_CHECK') === '1'
            || (Target::$x64 && $fn === 'Runtime\\Unsafe\\find_set16'));
    }

    /** The routing registry ({@see Routes}): builtin → the prelude helper native lowers it to. */
    public const ROUTES = Routes::ROUTES;

    /** @return string[] every get hook of the program's classes: the hooked object view calls them */
    private static function getHooks(ClassTable $ct): array
    {
        $out = [];
        foreach ($ct->classes as $cd) {
            foreach ($cd->propHooks as $hk) {
                if (($hk['get'] ?? '') !== '') {
                    $out[] = (string)$hk['get'];
                }
            }
        }
        return $out;
    }

    /** The route of call target `$fn` (a Monomorphize clone `f$mono$...` routes as `f`); '' when none. */
    /** `$c` is Iterator, Generator, or a class / interface that is one (an aggregate's getIterator() typed so needs no unwrapping). */
    private static function iteratorClass(string $c, ClassTable $ct): bool
    {
        $c = \ltrim($c, '\\');
        return $c === 'Iterator' || $c === 'Generator' || $ct->isA($c, 'Iterator') || ($ct->isInterface($c) && $ct->ifaceExtends($c, 'Iterator'));
    }

    /** A callee no emitter builtin, routed helper or native intrinsic answers: under `--allow-undefined-traps`, a trap when nothing defines it. */
    private static function trapCallee(string $fn): bool
    {
        return !isset(self::BUILTIN_SET[$fn]) && NbufRuntime::op($fn) === '' && HmapRuntime::op($fn) === '' && !self::reflNat($fn) && !isset(self::NAT[$fn])
            && !isset(self::GEN_NAT[$fn]) && !isset(self::FIB_NAT[$fn]) && self::routeOf($fn) === ''
            && (self::$trapBuiltins || !\in_array(\strtolower(\ltrim($fn, '\\')), \Compile\Mir\UndefinedFunctionScan::BUILTIN_NAMES, true));
    }

    private static function routeOf(string $fn): string
    {
        $at = \strpos($fn, '$mono$');
        return self::ROUTES[$fn] ?? ($at === false ? '' : (self::ROUTES[\substr($fn, 0, $at)] ?? ''));
    }

    public const ARITY_ROUTES = Routes::ARITY_ROUTES;

    /** The last {@see walk} reached a generator function (its objects need class Generator: the stdlib demand). */
    public static bool $generatorsReached = false;

    /** @var array<string, string> data symbol → bytes, shared by every function */
    public array $data = [];
    /** @var array<string, string> "\0" . literal → data symbol ({@see litSym}) */
    private array $strNames = [];
    /** @var array<string, FunctionDef> PHP name → callee, the compiled set */
    private array $callees = [];
    /** @var array<string, \Compile\Mir\EnumDef> */
    private array $enums = [];
    /** `#[TypeDef]` classes: never in the class table, a value of one is its carrier scalar
     *  @var array<string, \Compile\Mir\ClassDef> */
    private array $typeDefs = [];
    /** The word a `return` hands back, for its conditional arms ({@see ownDrops}); -1 when not one. */
    private int $retWord = -1;
    /** @var array<string, FunctionDef> PHP name → `#[Symbol]` binding, called straight into the C symbol */
    private array $ffi = [];
    /** @var array<string, bool> the `#[Ffi\Library]` names of the bindings this program calls (linked as `-l<name>`), and the {@see Target::WEAK} symbols of its weak ones */
    public array $ffiLibs = [];
    /** @var array<string, FunctionDef> native builtin → its scalar parameters ({@see BI_PARAMS}): php's names and types */
    private array $builtinSigs = [];
    private int $biTmp = 0;
    /** {@see cellArg} for an internal function's parameter: php coerces null to a string param (""). */
    private bool $internalArg = false;
    /** @var bool the builtin being lowered reads its string arguments only ({@see BORROW_STR_FNS}) and no argument runs code: {@see cellArg} reads a string cell by borrow */
    private bool $borrowStr = false;
    /** @var array<string, bool> pure string readers: they neither mutate nor call back, so a borrowed string cannot be freed under them */
    private const BORROW_STR_FNS = ['strpos' => true, 'stripos' => true, 'strrpos' => true, 'strripos' => true, 'str_starts_with' => true,
        'str_ends_with' => true, 'str_contains' => true, 'strcmp' => true, 'strcasecmp' => true, 'strncmp' => true, 'strncasecmp' => true,
        'strlen' => true, 'substr' => true, 'strcspn' => true, 'strspn' => true];

    /** @param Node[] $args every argument is a literal or a local: evaluating one cannot free what another borrowed */
    private static function pureArgs(array $args): bool
    {
        foreach ($args as $a) {
            if (!self::pureIndex($a)) {
                return false;
            }
        }
        return true;
    }
    /** Scalar / array parameters of the native builtins no declaration reaches the module for (php's names). */
    private const BI_PARAMS = ['strlen' => [['string', 's']],
        'str_repeat' => [['string', 's'], ['times', 'i']], 'ord' => [['character', 's']], 'chr' => [['codepoint', 'i']],
        'substr' => [['string', 's'], ['offset', 'i']], 'intdiv' => [['num1', 'i'], ['num2', 'i']], '__mc_int_div' => [['a', 'i'], ['b', 'i']], 'sqrt' => [['num', 'f']],
        'array_key_first' => [['array', 'a']], 'array_key_last' => [['array', 'a']], 'current' => [['array', 'a']], 'pos' => [['array', 'a']], 'key' => [['array', 'a']],
        'array_key_exists' => [['key', 'c'], ['array', 'a']], 'in_array' => [['needle', 'c'], ['haystack', 'a']]];
    private Ownership $own;

    private LirFunc $f;
    private LirBlock $cur;
    private FunctionDef $fd;
    private string $fn = '';
    /** @var array<string, int> */
    private array $locals = [];
    /** @var array<string, string> local → value class: i (int/bool), f (float), s (string) */
    private array $localKind = [];
    /** @var array<int, bool> */
    private array $isLocal = [];
    /** @var array<string, bool> names {@see \Compile\Mir\Passes\OwnershipFlow} registered */
    private array $ownLocals = [];
    /** the body being lowered is an untyped one that returns no value: its `ret` carries php's null */
    private bool $nullRet = false;
    /** @var array<string, MemoryOp_> each {@see $ownLocals} name's registration (its drop flavor) */
    private array $ownLocalOps = [];
    /** @var array<string, bool> */
    private array $paramNames = [];
    /** @var array<string, array{0: string, 1: Type}> by-value params boxed at entry ({@see LowerRefs::refEntry}): the temp they arrive in, their type */
    private array $paramBoxes = [];
    private bool $hasArena = false;
    /** @var int[] concat parts being emitted: kind (0 string, 1 int, 2 float, 3 a `substr` span: value = its first byte), value, length vregs, fresh flag, literal text */
    private array $cpKind = [];
    /** @var int[] */
    private array $cpVal = [];
    /** @var int[] */
    private array $cpLen = [];
    /** @var bool[] */
    private array $cpFresh = [];
    /** @var string[] */
    private array $cpLit = [];
    /** @var int[] per part: the fresh string a span part was cut from, released after the copy (-1 none) */
    private array $cpSpanRel = [];
    /** @var int[] */
    private array $breakTo = [];
    /** @var int[] */
    private array $continueTo = [];

    private Module $module;
    /** @var array<string, bool> closure functions defined in a prelude body */
    private array $preludeClosures = [];

    /** @param FunctionDef[] $fns */
    public function __construct(array $fns, Module $module)
    {
        foreach ($fns as $fd) {
            $this->callees[$fd->name] = $fd;
            if ($fd->isPrelude) {
                // the closures a prelude body defines stand for the internal function too ({@see LowerClosures::dynRefArg})
                /** @var Node[] $stack */
                $stack = [$fd->body];
                while ($stack !== []) {
                    $n = \array_pop($stack);
                    if ($n instanceof \Compile\Mir\Closure_) {
                        $this->preludeClosures['__closure_' . (string)$n->id] = true;
                    }
                    foreach ($n->children() as $c) {
                        $stack[] = $c;
                    }
                }
            }
        }
        foreach ($module->functions as $fd) {
            if ($fd->ffiSymbol !== null) {
                $this->ffi[$fd->name] = $fd;
            }
            if (\in_array($fd->name, self::$dead, true) || isset(self::$refusedExterns[$fd->name]) || isset(NativeLib::$from[$fd->name]) || isset(NativeLib::$foreign[$fd->name])
                // (a method {@see LibSource::rebind} added: the library calls it through the program, by its parameters)
                || (NativeLib::$building && \str_contains($fd->name, LibSource::ADDED))) {
                $this->callees[$fd->name] = $fd;
            }
        }
        foreach (self::BI_PARAMS as $bn => $ps) {
            /** @var Param[] $params */
            $params = [];
            foreach ($ps as [$pn, $pk]) {
                $params[] = new Param($pn, $pk === 's' ? Type::string_() : ($pk === 'i' ? Type::int_() : ($pk === 'a' ? Type::vec(Type::cell()) : ($pk === 'c' ? Type::cell() : Type::float_()))));
            }
            $this->builtinSigs[$bn] = new FunctionDef($bn, $params, Type::void(), new Block([], Type::void()));
        }
        $this->module = $module;
        $this->own = new Ownership(OwnershipContext::fromModule($module));
        $this->own->genObj = true;
        $this->own->borrowedConds = self::$borrowedConds;
        $this->enums = $module->enums;
        $this->typeDefs = $module->typeDefs;
        self::$enumDefs = $module->enums;
        foreach ($fns as $fd) {
            $this->scanGlobalBindings($fd->body);
        }
        $this->initObjects($module);
        $this->linkStatics();
        $this->trefScan($fns);
    }

    /**
     * The object arms of the prelude printers (generated from the class table). A program in which no
     * object can exist — no `new` and no `catch` binding a Throwable in anything else it reaches — never
     * takes them, so they are not compiled: each becomes a trapping stub ({@see $dead}).
     */
    public const OBJECT_ARMS = ['__mir_dump_object' => true, '__mir_print_r_object' => true, '__mir_export_object' => true,
        '__nat_dump_object' => true, '__nat_print_r_object' => true, '__nat_export_object' => true];

    /** @var string[] object arms {@see reachable} proved dead in the last walk: stubs, not compiled */
    public static array $dead = [];
    /** @var array<string, FunctionDef> NBE_REFUSE_ALL: externs the walk refused (callers still lower a call to them) */
    public static array $refusedExterns = [];
    /** @var array<string, string> NBE_REFUSE_ALL: function → its first refusal message */
    public static array $refusals = [];

    /** NBE_REFUSE_ALL=1: record `$msg` as `$fn`'s refusal (first one wins) and carry on; false = refuse now. */
    public static function refused(string $fn, string $msg): bool
    {
        $mode = \getenv('NBE_REFUSE_ALL');
        if ($mode !== '1' && $mode !== 'all' && $mode !== 'stub') {
            return false;
        }
        if (!isset(self::$refusals[$fn])) {
            self::$refusals[$fn] = $msg;
        }
        return true;
    }

    /** NBE_REFUSE_ALL: the refusals as a histogram (key = message without the function, `$names` and types), stderr. */
    public static function refusalReport(): string
    {
        // (a parallel lowering unions the workers' refusals in completion order: the report reads them by name)
        \ksort(self::$refusals);
        /** @var array<string, int> $count */
        $count = [];
        /** @var array<string, string[]> $ex */
        $ex = [];
        /** @var array<string, int> $exact */
        $exact = [];
        foreach (self::$refusals as $fn => $msg) {
            $pre = 'native: ' . $fn . ': ';
            $tail = \str_starts_with($msg, $pre) ? \substr($msg, \strlen($pre)) : $msg;
            $exact[$tail] = ($exact[$tail] ?? 0) + 1;
            $cut = \strpos($tail, ' : ');
            $key = (string)\preg_replace('/\$[A-Za-z_0-9]+/', '$_', $cut === false ? $tail : \substr($tail, 0, $cut));
            $key = (string)\preg_replace('/^(call to non-user function|call|fn_to_ptr of a function the program lacks:) \S+/', '$1 _', $key);
            if (\preg_match('/ (@\w+)$/', $tail, $wm) === 1 && !\str_ends_with($key, $wm[1])) {
                $key .= ' ' . $wm[1];
            }
            $count[$key] = ($count[$key] ?? 0) + 1;
            if (\count($ex[$key] ?? []) < 3) {
                $ex[$key][] = $fn . ' [' . $tail . ']';
            }
        }
        \arsort($count);
        \arsort($exact);
        $out = 'native: ' . (string)\count(self::$refusals) . " functions refused (NBE_REFUSE_ALL)\n";
        foreach ($count as $k => $c) {
            $out .= \sprintf("%6d  %s\n", $c, $k);
            foreach ($ex[$k] as $e) {
                $out .= '          e.g. ' . (\strlen($e) > 200 ? \substr($e, 0, 200) . '…' : $e) . "\n";
            }
        }
        if (\getenv('NBE_REFUSE_ALL') !== '1') {
            foreach (self::$refusals as $fn => $msg) {
                $out .= '  ' . $msg . "\n";
            }
        }
        $out .= "-- exact messages (top 60)\n";
        $i = 0;
        foreach ($exact as $k => $c) {
            if (++$i > 60) {
                break;
            }
            $out .= \sprintf("%6d  %s\n", $c, \strlen($k) > 200 ? \substr($k, 0, 200) . '…' : $k);
        }
        return $out;
    }
    /** Some reachable code calls exit(): catches and finally bodies let its unwind pass ({@see LowerExceptions::exitPass}). */
    public static bool $exitUsed = false;
    /** @var array<string, bool> functions whose address `fn_to_ptr` hands to C (each gets a trampoline, LowerBuiltins::fnToPtr) */
    public static array $ccTargets = [];

    /**
     * Functions reachable from `__main` over Call edges, `__main` first.
     * @return FunctionDef[]
     */
    public static function reachable(Module $m): array
    {
        /** @var array<string, bool> $none */
        $none = [];
        $fns = self::walk($m, false, $none);
        // a reached `Closure::fromCallable` of a run-time value: a Closure may wrap any function (LowerClosures::dynRefPos)
        self::$closureFromAny = false;
        foreach ($fns as $fd) {
            if ($fd->name === '__mc_closure_from') {
                self::$closureFromAny = true;
            }
        }
        \Compile\Stats::line('native reach walk');
        $fns = self::outlineDynStores($fns, $m->classes);
        return self::cellShareBuild($fns);
    }

    /** Is `$n` a property access of a typed (non-cell) declared property? */
    private static function typedProp(Node $n, ClassTable $ct): bool
    {
        if (!($n instanceof \Compile\Mir\PropertyAccess_) || $n->object->type->kind !== Type::KIND_OBJ || !$ct->has($n->object->type->class ?? '')) {
            return false;
        }
        $cd = $ct->classes[$n->object->type->class];
        $t = $cd->propertyTypes[$n->property] ?? null;
        $h = \strtolower($cd->propertyMeta[$n->property]->typeHint ?? '');
        // a typed slot the front end retyped to a cell (the target of `= &`) still declares its hint
        return $t !== null && (($t->kind !== Type::KIND_CELL && $t->kind !== Type::KIND_UNKNOWN) || ($h !== '' && $h !== 'mixed'));
    }

    /** Does dynamic call `$n` pass a typed property (a target may take it by reference: LowerClosures::dynRefArg)? */
    private static function dynArgProp(\Compile\Mir\Invoke_ $n, ClassTable $ct): bool
    {
        foreach ($n->args as $a) {
            // (a property of an erased receiver: any class's typed slot, {@see LowerRefs::trefMarkErased})
            if (self::typedProp($a, $ct) || ($a instanceof \Compile\Mir\PropertyAccess_ && self::kind($a->object->type) === 'c')) {
                return true;
            }
        }
        return false;
    }

    /** Does call `$n` pass a typed property to a by-ref parameter of `$fd`? */
    private static function propByRef(Call $n, FunctionDef $fd, ClassTable $ct): bool
    {
        foreach ($n->args as $i => $a) {
            if (($fd->params[$i]->byRef ?? false) && self::typedProp($a, $ct)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The reachable callees without a body (stdlib externs, unknown names) — the stdlib demand of the
     * next front-end round ({@see \Cli\Commands\CompileCommand}). Never refuses.
     * @return array<string, bool>
     */
    /**
     * NBE_EXTERN_TRACE=1 (debug): a function no unit defines (a round-0 demand miss when the stdlib has it) and the chain of
     * callers the walk reached it through.
     * @param array<string, string> $seen callee → the caller that first reached it
     */
    private static function externTrace(string $callee, string $from, array $seen): void
    {
        if (\getenv('NBE_EXTERN_TRACE') !== '1') {
            return;
        }
        $chain = $callee;
        for ($c = $from, $d = 0; $c !== '' && $d < 12; $c = (string)($seen[$c] ?? ''), $d++) {
            $chain .= ' <- ' . $c;
        }
        \fwrite(\STDERR, 'extern ' . $chain . "\n");
    }

    /** @return array<string, bool> */
    public static function externCallees(Module $m): array
    {
        /** @var array<string, bool> $externs */
        $externs = [];
        MirFixups::userLits($m);
        MirFixups::reflectScan($m);
        self::walk($m, true, $externs);
        return $externs;
    }

    /**
     * @param array<string, bool> $externs filled when `$collect` (else a refusal names the first one)
     * @return FunctionDef[]
     */
    private static function walk(Module $m, bool $collect, array &$externs): array
    {
        self::$dead = [];
        self::$refusedExterns = [];
        if (!$collect) {
            self::$refusals = [];
        }
        self::$reflUsed = false;
        self::$undefinedFns = [];
        /** @var array<string, bool> $families */
        $families = [];
        self::$exitUsed = false;
        self::$ccTargets = [];
        self::$generatorsReached = false;
        self::resetClosures();
        self::$lateCell = [];
        self::$lateIface = [];
        self::$cellSeen = [];
        self::$newList = [];
        self::$enumDefs = $m->enums;
        /** @var string[] $arms */
        $arms = [];
        // an enum case in a cell is an object to the printers (its singleton)
        $objects = $m->enums !== [];
        /** @var array<int, bool> $thrown */
        $thrown = [];
        /** @var array<string, FunctionDef> $byName */
        $byName = [];
        foreach ($m->functions as $fd) {
            // a body beats a `.sig` extern of the same name (the stdlib build exports its own Monomorphize
            // clones, `f$mono$p0_vec_int`, which this module may mint again from the source body)
            if (!isset($byName[$fd->name]) || $byName[$fd->name]->isExtern) {
                $byName[$fd->name] = $fd;
            }
        }
        if (!isset($byName['__main'])) {
            throw new \RuntimeException('native: no __main');
        }
        $ct = new ClassTable($m);
        /** @var array<string, bool|string> $seen → the function that reached it (NBE_WALK_WHY) */
        $seen = ['__main' => true];
        /** @var FunctionDef[] $out */
        $out = [];
        /** @var string[] $work */
        $work = ['__main'];
        foreach (NativeLib::$roots as $r) {
            // a library's exports; what the libraries this program links ask of it
            $seen[$r] = true;
            $work[] = $r;
        }
        if (NativeLib::$linked && isset($byName['__mc_finally_chain'])) {
            $seen['__mc_finally_chain'] = true;
            $work[] = '__mc_finally_chain';
        }
        foreach (NativeLib::$classes === [] ? [] : [self::TREF_ASSIGN, self::TREF_BIND, self::TREF_PROP, self::TREF_STEP, self::TREF_INIT] as $h) {
            // the slots of a library's classes take references ({@see trefLibrary})
            if (isset($byName[$h])) {
                $seen[$h] = true;
                $work[] = $h;
            } elseif ($collect) {
                $externs[$h] = true;
            }
        }
        foreach ($ct->classes as $cd) {
            // a destructor that throws chains under what is pending (ObjectRuntime::MERGE)
            if (!isset($seen['__mc_finally_chain']) && !$cd->isPreludeClass && $ct->resolve($cd->name, '__destruct') !== '' && isset($byName['__mc_finally_chain'])) {
                $seen['__mc_finally_chain'] = true;
                $work[] = '__mc_finally_chain';
                break;
            }
        }
        foreach ($m->globalDefaults as $def) {
            // a string in a static property default may name a class a static callable array calls (`['C', 'm']`)
            /** @var Node[] $st */
            $st = $def instanceof Node ? [$def] : [];
            while ($st !== []) {
                $x = \array_pop($st);
                if ($x instanceof \Compile\Mir\StringConst) {
                    self::$strLits[$x->value] = true;
                    self::$litFrom[$x->value]['*'] = true;
                }
                foreach ($x->children() as $ch) {
                    $st[] = $ch;
                }
            }
        }
        /** @var string[] $uninitDead */
        $uninitDead = [];
        while (true) {
            if (\count($work) === 0) {
                foreach (self::callableRound($byName, $ct, $collect, $externs) as $cn) {
                    if (!isset($seen[$cn])) {
                        $seen[$cn] = '(callable round)';
                        $work[] = $cn;
                    }
                }
            }
            if (\count($work) === 0) {
                if (!$objects || \count($arms) === 0) {
                    break;
                }
                $work = $arms;
                $arms = [];
            }
            $name = \array_pop($work);
            $fd = $byName[$name];
            if (isset(self::OBJECT_ARMS[$name]) && !$objects) {
                $arms[] = $name;
                continue;
            }
            if (\str_starts_with($name, '__mc_uninit_') && self::externAlloc($fd, $ct)) {
                // ponytail: a constructor-less allocation (reflection / unserialize by name) of a class only the stdlib
                // `.sig` declares: its slots have no body here, the arm traps; demand the class's unit to compile it
                $uninitDead[] = $name;
                continue;
            }
            if ($fd->isExtern && (isset(NativeLib::$from[$name]) || isset(NativeLib::$foreign[$name]))) {
                // its body is in a linked library's object
                continue;
            }
            if ($fd->isExtern && $fd->ffiSymbol === null) {
                if ($collect) {
                    if (!isset($externs[$name])) {
                        self::externTrace($name, (string)($seen[$name] ?? ''), $seen);
                    }
                    $externs[$name] = true;
                    continue;
                }
                if (\getenv('NBE_WALK_TRACE') === '1' || \getenv('NBE_WALK_TRACE') === 'all') {
                    // debug: the functions the walk took last before this one (`all`: every one, in walk order; debugging.md)
                    \fwrite(\STDERR, \implode("\n", \getenv('NBE_WALK_TRACE') === 'all' ? \array_keys($seen) : \array_slice(\array_keys($seen), -40)) . "\n");
                }
                if (self::refused($name, 'native: ' . $name . ': extern function (no PHP body)')) {
                    // NBE_REFUSE_ALL: its callers lower a plain call to it
                    self::$refusedExterns[$name] = $fd;
                    continue;
                }
                throw new \RuntimeException('native: ' . $name . ': extern function (no PHP body)');
            }
            if ($fd->ffiSymbol !== null) {
                continue;
            }
            if (\str_contains(\strtolower($name), '__getiterator') && isset($byName[Routes::ITER_OF]) && !isset($seen[Routes::ITER_OF])
                && !($fd->returnType->kind === Type::KIND_OBJ && self::iteratorClass((string)$fd->returnType->class, $ct))) {
                // a live getIterator() not typed an Iterator: a foreach over its class through a cell or an interface walks it
                // with {@see LowerCellObjects::cellForeachObj}'s unwrapping arm
                $seen[Routes::ITER_OF] = $name;
                $work[] = Routes::ITER_OF;
            }
            /** @var string[] $hookExtra get_object_vars reads through the get hooks (LowerObjects::hookCell) */
            $hookExtra = \in_array($name, ['__mc_public_object_vars', '__mc_scoped_object_vars', '__nat_object_vars'], true) ? self::getHooks($ct) : [];
            /** @var string[] $genExtra */
            $genExtra = $fd->isGenerator ? self::genWalk($fd, $ct, $collect) : [];
            if ($fd->isGenerator) {
                $objects = true;
                self::$generatorsReached = true;
            }
            if (self::defersToBuiltin($fd)) {
                // `function is_numeric(mixed $v): bool { return \is_numeric($v); }`: a stdlib twin that is
                // only a name for the LLVM codegen builtin; compiled here it would call itself forever
                if ($collect || isset(self::BUILTIN_SET[$name]) || self::routeOf($name) !== '') {
                    // (a builtin this backend lowers: every call, a callable string's thunk too, takes the lowering)
                    continue;
                }
                if (self::refused($name, 'native: ' . $name . ': unsupported builtin ' . $name . ' (its stdlib twin defers to the LLVM builtin)')) {
                    self::$refusedExterns[$name] = $fd;
                    continue;
                }
                throw new \RuntimeException('native: ' . $name . ': unsupported builtin ' . $name . ' (its stdlib twin defers to the LLVM builtin)');
            }
            $out[] = $fd;
            if ($fd->claimOrigin !== '') {
                // a spec method that checks a reified claim: a misfit argument runs the origin's erased body (LowerObjects::claimRoute)
                $hookExtra[] = $fd->claimOrigin;
                // and its erased entry, which a call through the erased origin takes (LowerObjects::methodCall)
                $hookExtra[] = $name . '$erased';
            }
            foreach ($hookExtra as $callee) {
                if (isset($byName[$callee]) && !isset($seen[$callee])) {
                    $seen[$callee] = $name;
                    $work[] = $callee;
                }
            }
            foreach ($genExtra as $callee) {
                if (isset($byName[$callee]) && !isset($seen[$callee])) {
                    $seen[$callee] = $name;
                    $work[] = $callee;
                }
            }
            // (get_defined_functions()'s generated name table is data, not user code: its thousands of literals would name
            // every function a dynamic call might reach — ponytail: a program calling a name read out of it gets no thunk)
            $user = !$fd->isPrelude && !isset(StdlibSource::$internal['f:' . \strtolower($name)]) && $name !== '__mc_defined_functions';
            /** @var Node[] $stack */
            $stack = [$fd->body];
            foreach ($fd->params as $p) {
                if ($p->default !== null) {
                    // a default a dispatch arm evaluates at the site (`$in = STDIN`: `__mc_std_res`)
                    $stack[] = $p->default;
                }
            }
            try {
                while (\count($stack) > 0) {
                    $n = \array_pop($stack);
                    if ($n instanceof Throw_ && $n->value instanceof NewObj) {
                        // thrown at once: observable only through a catch, which counts on its own
                        $thrown[\spl_object_id($n->value)] = true;
                    }
                    if (($n instanceof NewObj && !isset($thrown[\spl_object_id($n)])) || ($n instanceof TryCatch_ && \count($n->catches) > 0)
                        || $n instanceof \Compile\Mir\Closure_) {
                        $objects = true;
                    }
                    if ($n instanceof Call && ($n->function === 'exit' || $n->function === 'die')) {
                        self::$exitUsed = true;
                    }
                    if ($n instanceof Call && $n->function === 'fn_to_ptr' && \count($n->args) === 1 && $n->args[0] instanceof \Compile\Mir\StringConst) {
                        // a C callback: its body is reached through the trampoline C calls
                        $cb = \ltrim($n->args[0]->value, '\\');
                        if (!isset($byName[$cb])) {
                            if (!$collect && !self::refused($name, 'native: ' . $name . ': fn_to_ptr of a function the program lacks: ' . $cb)) {
                                throw new \RuntimeException('native: ' . $name . ': fn_to_ptr of a function the program lacks: ' . $cb);
                            }
                            $externs[$cb] = true;
                        } else {
                            self::$ccTargets[$cb] = true;
                            if (!isset($seen[$cb])) {
                                $seen[$cb] = $name;
                                $work[] = $cb;
                            }
                        }
                    }
                    $route = $n instanceof Call ? self::routeOf($n->function) : '';
                    $routed = $route !== '' && $route !== $name;
                    if ($n instanceof Call && $n->function === '__mc_yf_gen') {
                        self::genYieldFrom($n);
                    }
                    if ($n instanceof Block) {
                        self::genYieldFromStores($n);
                    }
                    if ($n instanceof Foreach_ && ($n->array->type->isGenerator() || $n->iterClass === 'Generator')) {
                        foreach (self::genForeach($n, $ct) as $callee) {
                            if (isset($byName[$callee]) && !isset($seen[$callee])) {
                                $seen[$callee] = $name;
                                $work[] = $callee;
                            }
                        }
                    }
                    if ($n instanceof Call && (\str_starts_with($n->function, '__mc_refl_') || $n->function === '__mir_fn_exists' || (isset(self::EXISTS[$n->function])
                        && \count($n->args) > 0 && (!($n->args[0] instanceof \Compile\Mir\StringConst) || $m->hasClassAlias))
                        || ($n->function === 'is_a' && \count($n->args) === 3 && self::kind($n->args[0]->type) === 's')) && !self::$reflUsed) {
                        // reflection reached: the records are emitted (their function fields by family, below)
                        self::$reflUsed = true;
                    }
                    $fam = $n instanceof Call ? (ReflData::FAMILY[$n->function] ?? '') : '';
                    if ($fam !== '' && !isset($families[$fam])) {
                        // the builtin that reads one family's function field is reached: that family's functions
                        // (trampolines, accessors, factories) are roots; the rest of the records' fields stay 0
                        $families[$fam] = true;
                        foreach (ReflData::roots($m, $fam) as $callee) {
                            if (isset($byName[$callee]) && !isset($seen[$callee])) {
                                $seen[$callee] = $name;
                                $work[] = $callee;
                            }
                        }
                    }
                    if ($n instanceof Call && (!isset(self::BUILTIN_SET[$n->function]) || self::checkedKernel($n->function)) && NbufRuntime::op($n->function) === '' && HmapRuntime::op($n->function) === '' && !self::reflNat($n->function) && !isset(self::NAT[$n->function]) && !isset(self::GEN_NAT[$n->function]) && !isset(self::FIB_NAT[$n->function]) && !$routed) {
                        $callee = $n->function;
                        $builtin = !$collect && !isset($byName[$callee])
                            && \in_array(\strtolower(\ltrim($callee, '\\')), \Compile\Mir\UndefinedFunctionScan::BUILTIN_NAMES, true);
                        if (!isset($byName[$callee]) && !$collect && ((!$builtin && !\str_starts_with($callee, '__'))
                            || (\Manticore\CompileArgs::$allowUndefinedTraps && (self::$trapBuiltins || !$builtin)))) {
                            // a function nothing defines is php's run-time "Call to undefined function" ({@see userCall}):
                            // the front end already refused the reachable user sites, so what is left is a guarded one (LLVM
                            // traps it too). A builtin or `__` helper this backend lacks stays a refusal without
                            // `--allow-undefined-traps`
                            self::$undefinedFns[$callee] = true;
                            if ($n->type->kind === Type::KIND_UNKNOWN) {
                                // (its value, never produced, typed so the consumer lowers)
                                $n->type = Type::cell();
                            }
                        }
                        if (!isset($byName[$callee]) && !isset(self::$undefinedFns[$callee])) {
                            if (!$collect && !self::refused($name, 'native: ' . $name . ': call to non-user function ' . $callee)) {
                                throw new \RuntimeException('native: ' . $name . ': call to non-user function ' . $callee);
                            }
                            if ($collect && !isset($externs[$callee])) {
                                self::externTrace($callee, $name, $seen);
                            }
                            $externs[$callee] = true;
                        }
                        if (isset($byName[$callee]) && !isset($seen[$callee])) {
                            $seen[$callee] = $name;
                            $work[] = $callee;
                        }
                    }
                    // (appended, not array_merge'd: the erased array_merge takes its argument literal's elements buffer-only
                    // — EmitLlvmArrays — so every call leaked the strings of the lists it merged, per node of the program)
                    /** @var string[] $extra */
                    $extra = self::objCallees($n, $ct);
                    foreach (self::closureCallees($n, $byName, $collect, $externs, $user, $name) as $xc) {
                        $extra[] = $xc;
                    }
                    foreach (self::fiberCallees($n) as $xc) {
                        $extra[] = $xc;
                    }
                    self::reboundScan($n, $byName, $ct);
                    if ($n instanceof StoreElement && $n->array instanceof ArrayAccess_ && self::indirectModifiable($n->array)) {
                        // `$map[$k][$j] = v` fetches the element for writing ({@see indirectStore})
                        $ic = \ltrim((string)$n->array->array->type->class, '\\');
                        $extra[] = $ct->methodFn($ic, $ic === 'WeakMap' ? 'offsetGet' : '__mcGetW');
                    }
                    if (MirFixups::$rebinds && \str_starts_with($name, '__closure_')) {
                        // a closure a bind may hand another class's object (LowerClosures::reboundThis): every class's
                        // member of that name may answer
                        $mobj = null;
                        $mem = '';
                        $isCall = false;
                        if ($n instanceof MethodCall_) {
                            [$mobj, $mem, $isCall] = [$n->object, $n->method, true];
                        } elseif ($n instanceof \Compile\Mir\PropertyAccess_) {
                            [$mobj, $mem] = [$n->object, $n->property];
                        } elseif ($n instanceof \Compile\Mir\StoreProperty) {
                            [$mobj, $mem] = [$n->object, $n->property];
                        }
                        if ($mobj instanceof LoadLocal && $mobj->name === 'this') {
                            foreach ($ct->classes as $rk => $rcd) {
                                foreach ($isCall ? [$mem, '__call'] : ['__get', '__set'] as $mm) {
                                    $extra[] = $ct->methodFn((string)$rk, $mm);
                                }
                                foreach ($isCall ? [] : ($rcd->propHooks[$mem] ?? []) as $hf) {
                                    $extra[] = (string)$hf;
                                }
                            }
                        }
                    }
                    if ($n instanceof MethodCall_ && $n->object->type->typeDefClass() !== null && isset($m->typeDefs[$n->object->type->typeDefClass()])) {
                        // a method of a `#[TypeDef]` value: a direct call ({@see methodCall})
                        $extra[] = $n->object->type->typeDefClass() . '__' . $n->method;
                    }
                    if ($n instanceof Foreach_ && $n->iterClass === '' && $n->array->type->kind === Type::KIND_OBJ) {
                        // over a plain object: the scope-filtered view (LowerBags::objPropsView)
                        $extra[] = self::SCOPE_VIEW;
                        foreach (self::getHooks($ct) as $h) {
                            $extra[] = $h;
                        }
                    }
                    if (($n instanceof ArrayAccess_ || $n instanceof StoreElement) && $n->array->type->kind === Type::KIND_STRING
                        && $n->index->type->kind !== Type::KIND_INT) {
                        // a string offset of another type: php's key rules in the prelude ({@see strKey})
                        $extra[] = '__mir_str_offset';
                        $extra[] = '__mir_str_offset_isset_key';
                        $extra[] = '__mir_str_offset_coalesce_key';
                    }
                    if (($n instanceof BitOp || $n instanceof BitNot_) && $n->type->kind === Type::KIND_STRING) {
                        // byte-wise `& | ^ ~` of strings ({@see strBitop})
                        $extra[] = Routes::STR_BITOP;
                    }
                    if (($n instanceof BitOp || $n instanceof BitNot_) && $n->type->kind === Type::KIND_CELL) {
                        // over mixed values (prelude/native/strings.php)
                        $extra[] = Routes::CELL_BITOP;
                        $extra[] = '__nat_bitop_int';
                        $extra[] = '__nat_cell_bitnot';
                    }
                    if ($n instanceof Call && ($n->function === 'is_a' || $n->function === 'is_subclass_of') && \count($n->args) >= 2
                        && (!($n->args[1] instanceof \Compile\Mir\StringConst) || self::kind($n->args[0]->type) !== 'o'
                            || (\count($n->args) === 3 && !($n->args[2] instanceof BoolConst)))) {
                        // a runtime class, or a subject that may be a class name: LowerBuiltins' registry walk
                        $extra[] = self::IS_A_ANY;
                        $extra[] = '__nat_is_a_str';
                        $extra[] = '__nat_refl_find';
                    }
                    if ($n instanceof Call && $n->function === 'method_exists' && \count($n->args) === 2 && $n->args[0]->type->kind === Type::KIND_CELL) {
                        // a mixed subject may hold a class name ({@see methodExists})
                        $extra[] = self::METHOD_EXISTS_CLS;
                    }
                    if ($n instanceof Call && $n->function === 'method_exists' && \count($n->args) === 2
                        && (!($n->args[1] instanceof \Compile\Mir\StringConst) || (self::kind($n->args[0]->type) === 's' && !($n->args[0] instanceof \Compile\Mir\StringConst)))) {
                        // a run-time method name ({@see methodExistsDyn})
                        $extra[] = self::METHOD_EXISTS_DYN;
                    }
                    if ($n instanceof \Compile\Mir\NewDynObj) {
                        // `new $c(...)`: the registry finds the class, its constructor trampoline builds it (prelude/native,
                        // loaded by the next front-end round)
                        foreach ([self::NEW_DYN, '__nat_refl_find'] as $h) {
                            $extra[] = $h;
                            if (!isset($byName[$h]) && $collect) {
                                $externs[$h] = true;
                            }
                        }
                        if (self::hasSpread($n->args)) {
                            // the argument array is built by the spread helper (LowerClosures::spreadLit)
                            $extra[] = self::DYN_SPREAD;
                        }
                    }
                    if ($n instanceof Call && $n->function === '__mc_refl_clo_this') {
                        $extra[] = self::CLO_THIS;
                    }
                    if ($n instanceof Call && $n->function === '__mir_fn_exists') {
                        $extra[] = '__nat_refl_fn_exists';
                        $extra[] = self::FN_EXISTS;
                    }
                    if ($n instanceof Call && isset(self::EXISTS[$n->function]) && \count($n->args) > 0
                        && (!($n->args[0] instanceof \Compile\Mir\StringConst) || $m->hasClassAlias)) {
                        // a runtime class name: the registry answers (prelude/native, loaded by the next front-end round)
                        foreach (['__nat_class_exists', '__nat_refl_find'] as $h) {
                            $extra[] = $h;
                            if (!isset($byName[$h]) && $collect) {
                                $externs[$h] = true;
                            }
                        }
                    }
                    if ($routed && !isset($byName[$route]) && $collect) {
                        // a route target from prelude/native: the next front-end round loads it
                        $externs[$route] = true;
                    }
                    if ($routed) {
                        $extra[] = $route;
                    }
                    if ($n instanceof NewObj && $ct->has($n->class) && $ct->resolve($n->class, '__mcJson') !== '') {
                        // a date: its `(array)` view is its public state ({@see LowerObjects::oviewFunction})
                        $extra[] = $ct->methodFn($n->class, '__mcJson');
                    }
                    if ($n instanceof NewObj && $ct->has($n->class) && $ct->resolve($n->class, '__mcCompareView') !== '') {
                        $extra[] = $ct->methodFn($n->class, '__mcCompareView');
                    }
                    if (($n instanceof \Compile\Mir\RefAddr_ && ($n->lvalue instanceof \Compile\Mir\DynProp_ || self::typedProp($n->lvalue, $ct))) || ($n instanceof \Compile\Mir\RefCell_ && self::typedProp($n->refSource, $ct))
                        || ($n instanceof \Compile\Mir\StoreProperty && $n->value instanceof \Compile\Mir\RefCell_ && self::typedProp(new \Compile\Mir\PropertyAccess_($n->object, $n->property, $n->type), $ct))
                        || ($n instanceof Call && isset($byName[$n->function]) && self::propByRef($n, $byName[$n->function], $ct))
                        || ($n instanceof \Compile\Mir\Return_ && $n->value !== null && isset($byName[$name]) && $byName[$name]->returnsByRef && self::typedProp(self::under($n->value), $ct))
                        || ($n instanceof \Compile\Mir\Invoke_ && self::dynArgProp($n, $ct))) {
                        // a reference to a typed property ({@see Program::$tref}): the checks of prelude/native/refs.php
                        foreach ([self::TREF_ASSIGN, self::TREF_BIND, self::TREF_PROP, self::TREF_STEP, self::TREF_INIT] as $h) {
                            if (isset($byName[$h])) {
                                $extra[] = $h;
                            } elseif ($collect) {
                                $externs[$h] = true;
                            }
                        }
                    }
                    if ($user && $n instanceof \Compile\Mir\Invoke_ && $n->args !== [] && \in_array(self::kind($n->callee->type), ['c', 's', 'a'], true)) {
                        // a dynamic call's by-ref write-back on the exception edge chains a retype TypeError over the pending
                        // exception (LowerClosures::dynFits, ObjectRuntime::MERGE)
                        if (isset($byName['__mc_finally_chain'])) {
                            $extra[] = '__mc_finally_chain';
                        } elseif ($collect) {
                            $externs['__mc_finally_chain'] = true;
                        }
                    }
                    if ($n instanceof Call && ($n->function === 'in_array' || $n->function === 'max' || $n->function === 'min' || ($n->function === 'array_sum' && \count($n->args) === 1))) {
                        // forms the inline lowering does not take go to PHP's loops (prelude/native/arrays.php, the stdlib's
                        // min / max bodies)
                        $hs = $n->function === 'in_array' ? [self::IN_ARRAY_FN] : ($n->function === 'array_sum' ? ['__nat_array_sum']
                            : ['__mc_minmax_of', '__mc_minmax2', '__mc_minmax_n']);
                        foreach ($hs as $h) {
                            if (isset($byName[$h])) {
                                $extra[] = $h;
                            } elseif ($collect) {
                                $externs[$h] = true;
                            }
                        }
                    }
                    if ($n instanceof Call && isset(self::ARITY_ROUTES[$n->function])) {
                        $extra[] = self::ARITY_ROUTES[$n->function];
                    }
                    if ($n instanceof Call && ($n->function === 'sprintf' || $n->function === 'printf') && $n->args !== [] && $n->args[0] instanceof \Compile\Mir\Spread_) {
                        // `sprintf(...$parts)` ({@see LowerBuiltins}): the variadic PHP body
                        $extra[] = '__nat_sprintf_pack';
                    }
                    if ($n instanceof Foreach_ && !$n->byRef && self::kind($n->array->type) === 'c' && isset($byName[Routes::TRAV_ITER]) && isset($byName[Routes::ITER_OF])) {
                        // a cell subject: its Iterator by one run-time unwrap, the loop body lowered once ({@see LowerCellObjects::cellForeachObj})
                        $extra[] = Routes::TRAV_ITER;
                        $extra[] = Routes::ITER_OF;
                    }
                    if ($n instanceof Foreach_ && $n->iterAggregate && !self::iteratorClass($n->iterClass, $ct) && isset($byName[Routes::ITER_OF])) {
                        // an aggregate's getIterator() not typed an Iterator ({@see LowerObjects::foreachIter})
                        $extra[] = Routes::ITER_OF;
                    }
                    /** @var string[] $raised */
                    $raised = self::raiseClasses($n, $ct);
                    foreach (self::cellRaiseClasses($n) as $rc) {
                        $raised[] = $rc;
                    }
                    foreach ($raised as $rc) {
                        if ($ct->has($rc)) {
                            $extra[] = $rc . '____mc_defaults';
                            $extra[] = $ct->methodFn($rc, '__construct');
                            // (a raised object is an object like any other: `nrt_tostr` names its __toString)
                            $extra[] = $ct->userToString($rc);
                        }
                    }
                    if ($n instanceof TryCatch_ && $n->hasFinally) {
                        $extra[] = '__mc_finally_chain';
                    }
                    if ($n instanceof Call && $n->function === '__mc_lazy_make') {
                        // a ghost's clear slot runs its initializer ({@see LowerObjects::lazyInit})
                        $extra[] = '__mc_lazy_init';
                    }
                    if ($n instanceof Call && $n->function === 'var_dump' && (\count($n->args) > 1 || self::hasSpread($n->args))) {
                        $extra[] = Routes::VAR_DUMP_LIST;
                    }
                    if ($n instanceof Call && (isset(self::BUILTIN_SET[$n->function]) || $n->function === 'print_r' || $n->function === 'var_export' || NativeLib::$linked)) {
                        // the prelude/native workers a builtin's lowering may call (`pow` → __nat_ipow, …); of a prebuilt stdlib's
                        // function (`printf` → __mc_fmt_f) too: no body here names them
                        foreach (Routes::REACH[$n->function] ?? [] as $h) {
                            $extra[] = $h;
                        }
                    }
                    if ($n instanceof Call && $n->function === 'set_exception_handler' && \count($n->args) === 1) {
                        $extra[] = self::handlerName($n->args[0]);
                    }
                    foreach ($extra as $callee) {
                        if ($callee !== '' && isset($byName[$callee]) && !isset($seen[$callee])) {
                            $seen[$callee] = $name;
                            $work[] = $callee;
                        }
                    }
                    foreach ($n->children() as $c) {
                        $stack[] = $c;
                    }
                }
            } catch (\RuntimeException $e) {
                // NBE_REFUSE_ALL: a walk-time refusal (a dynamic call target, ...) is this function's
                if ($collect || !self::refused($name, $e->getMessage())) {
                    throw $e;
                }
            }
        }
        $why = (string)\getenv('NBE_WALK_WHY');
        if ($why !== '' && !$collect) {
            // debug: the chain of functions through which the walk reached each function naming `$why` (debugging.md)
            foreach ($seen as $fn => $_) {
                if (!\str_contains((string)$fn, $why)) {
                    continue;
                }
                $chain = [(string)$fn];
                for ($x = $seen[$fn]; \is_string($x) && \count($chain) < 64 && !\in_array($x, $chain, true); $x = $seen[$x] ?? true) {
                    $chain[] = $x;
                }
                \fwrite(\STDERR, 'walk: ' . \implode(' <- ', $chain) . "\n");
            }
        }
        self::$exitUsed = self::$exitUsed || NativeLib::general();
        self::$dead = \array_merge($arms, $uninitDead);
        self::cellTabCover($ct, $seen);
        return $out;
    }

    /** Does `__mc_uninit_<id>` `$fd` allocate a class with no body in this module (a stdlib `.sig` class)? */
    private static function externAlloc(FunctionDef $fd, ClassTable $ct): bool
    {
        /** @var Node[] $st */
        $st = [$fd->body];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof NewObj) {
                return $ct->has($x->class) && $ct->classes[$x->class]->isExternClass;
            }
            foreach ($x->children() as $c) {
                $st[] = $c;
            }
        }
        return false;
    }

    private static function defersToBuiltin(FunctionDef $fd): bool
    {
        // the whole body is `return <itself>(<its own parameters, in order>)` (memory ops aside)
        $ret = null;
        foreach ($fd->body->children() as $s) {
            if ($s instanceof MemoryOp_) {
                continue;
            }
            if ($ret !== null || !($s instanceof Return_)) {
                return false;
            }
            $ret = $s;
        }
        $v = $ret === null ? null : $ret->value;
        // (a prefix of them: `is_callable($value, $syntax_only, &$callable_name)` forwarding `$value` alone)
        if (!($v instanceof Call) || $v->function !== $fd->name || ($v->args === [] && $fd->params !== []) || \count($v->args) > \count($fd->params)) {
            return false;
        }
        foreach ($v->args as $i => $a) {
            if (!($a instanceof LoadLocal) || $a->name !== $fd->params[$i]->name) {
                return false;
            }
        }
        return true;
    }

    /** PHP function name → linker-safe symbol (no Mach-O `_` prefix). */
    /**
     * Symbol → the name debuggers, profilers and the crash trace show (docs/design/native/debuginfo.md): a function's
     * PHP name, `Class::method` (late-static-binding copies too), `{closure}#N`.
     * @return array<string, string>
     */
    public function debugNames(): array
    {
        /** @var array<string, string> $methods function name → display */
        $methods = [];
        foreach ($this->ct->classes as $c => $cd) {
            foreach ($cd->methodMeta as $mn => $_) {
                $h = $this->ct->resolve($c, $mn);
                if ($h !== '' && $this->ct->has($h)) {
                    $methods[$h . '__' . $mn] = \ltrim($this->ct->classes[$h]->display(), '\\') . '::' . $mn;
                }
            }
        }
        $out = [];
        foreach ($this->callees as $name => $_) {
            $p = \strpos($name, '__lsb');
            $base = $p !== false ? \substr($name, 0, $p) : $name;
            $show = $name === '__main' ? '{main}' : \ltrim($name, '\\');
            if (\str_starts_with($name, '__closure_')) {
                // the id is a hash of where the closure is written: show its order, keeping a `$t` / `__lsb` suffix
                $n = 10 + \strspn($name, '0123456789', 10);
                $fn = \substr($name, 0, $n);
                $show = '{closure}#' . \substr($this->module->closureDisplay[$fn] ?? $fn, 10) . \substr($name, $n);
            }
            $out[self::symbol($name)] = $methods[$base] ?? $show;
            if ($this->callees[$name]->isGenerator) {
                $out[self::symbol($name . '$gen')] = $out[self::symbol($name)];
            }
        }
        return $out;
    }

    public static function symbol(string $name): string
    {
        $name = NativeLib::$bodies[$name] ?? $name;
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

    /**
     * Runtime helpers the lowered functions call.
     * @param LirFunc[] $fns
     * @return string[]
     */
    public static function runtimeRoots(array $fns): array
    {
        /** @var array<string, bool> $set */
        $set = [Runtime::FLUSH => true];
        foreach ($fns as $f) {
            // (the skeleton's shared ops, in order: no transient blocks for the terminators)
            foreach (Skel::ops($f) as $op) {
                if ($op->op === 'call' && \str_starts_with($op->sym, '__nrt_')) {
                    $set[$op->sym] = true;
                }
            }
        }
        return \array_keys($set);
    }

    /**
     * A synthesized function returning a value no inference reached (a reflection factory, called only indirectly
     * through a record) returns the LLVM ABI's boxed cell. Set on every body before the lowering loop, so no body's
     * lowering depends on whether that function was lowered before it.
     * @param FunctionDef[] $fns
     */
    public static function cellReturns(array $fns): void
    {
        foreach ($fns as $fd) {
            if ($fd->returnType->kind === Type::KIND_UNKNOWN && !$fd->isGenerator && !$fd->returnsByRef && \str_starts_with($fd->name, '__mc_')
                && !isset(self::$refusals[$fd->name]) && self::returnsValue($fd->body)) {
                $fd->returnType = Type::cell();
            }
        }
    }

    /** The first class up method `$fn`'s class chain that nothing declares ('' for none, or not a method). */
    private function undeclaredAncestor(string $fn): string
    {
        for ($p = \strlen($fn) - 3; $p > 0; $p--) {
            if ($fn[$p] !== '_' || $fn[$p + 1] !== '_' || !$this->ct->has($c = \substr($fn, 0, $p))) {
                continue;
            }
            for ($g = 0; $c !== '' && $g < 64; $g++) {
                $par = \ltrim($this->ct->classes[$c]->parent, '\\');
                if ($par === '') {
                    return '';
                }
                if (!$this->ct->has($par)) {
                    return $this->ct->isInterface($par) ? '' : $par;
                }
                $c = $par;
            }
            return '';
        }
        return '';
    }

    public function lowerFunction(FunctionDef $fd): LirFunc
    {
        if ($fd->isGenerator && $this->genPhase === 0) {
            return $this->genLower($fd);
        }
        $tr = \getenv('NBE_REFUSE_FN');
        if (\is_string($tr) && $tr !== '' && \str_contains($fd->name, $tr)) {
            // test hook (tools/native_refuse_all_check.sh): refuse the bodies whose name contains it
            throw new \RuntimeException('native: ' . $fd->name . ': unsupported NBE_REFUSE_FN test refusal');
        }
        $missing = $fd->isGenerator ? '' : (self::$deadByParam[\explode('$', $fd->name)[0]] ?? $this->undeclaredAncestor($fd->name));
        if ($missing !== '') {
            // a method of a class whose parent chain reaches one nothing declares (KernelBrowser, Translator over an
            // uninstalled package), or a function a required parameter of which is hinted with such a class: php cannot
            // declare the class / no call can bind the parameter, so the body never runs; what it would meet is php's Error
            $fd->body = new Block([new Throw_(new NewObj('Error', [new \Compile\Mir\StringConst('Class "' . $missing . '" not found', Type::string_())],
                Type::obj('Error')), Type::void())], Type::void());
        }
        $this->fd = $fd;
        $this->fn = $fd->name;
        $this->inCellHelper = isset(self::$cellHelpers[$fd->name]);
        $this->quietProp = $this->inCellHelper && self::$cellHelpers[$fd->name]->quiet;
        $this->cellCheck = $this->inCellHelper && self::$cellHelpers[$fd->name]->kind === 'k';
        if ($this->inCellHelper && !$this->cellHelperLive(self::$cellHelpers[$fd->name]->kind)) {
            // (no class of the program has the protocol: no site calls it, and its body would not lower)
            $fd->body = new Block([], Type::void());
        }
        $this->exprDepth = 0;
        $this->f = $this->genPhase === 1 ? new LirFunc($fd->name . '$gen', self::symbol($fd->name . '$gen')) : new LirFunc($fd->name, self::symbol($fd->name));
        $this->cidDesc = [];
        // a stdlib / prelude/native body (or a method of such a class) has no user file: its frames print bare, as php's internal ones
        $cut = \strpos($fd->name, '__');
        $internal = PrebuiltStdlib::$building || isset(StdlibSource::$internal['f:' . \strtolower($fd->name)])
            || ($cut > 0 && isset(StdlibSource::$internal['c:' . \strtolower(\substr($fd->name, 0, $cut))]));
        // (what a library had the program make for it was thrown at the library's own line: {@see LowerImports::excSite})
        $this->f->file = $fd->isPrelude || $internal || \str_starts_with($fd->name, NativeLib::PREFIX) || \str_contains($fd->name, '__' . LibSource::ADDED) ? '' : ($fd->file !== '' ? $fd->file : $this->srcFile);
        $this->locals = [];
        $this->localKind = [];
        $this->isLocal = [];
        $this->ownLocals = [];
        $this->ownLocalOps = [];
        $this->paramNames = [];
        $this->hasArena = false;
        $this->breakTo = [];
        $this->continueTo = [];
        $this->resetExceptions();
        $this->resetRefs($fd);
        $this->iterOwned = [];
        $this->iterObjOwned = [];
        $this->magicHeld = [];
        $this->armSeq = [];
        $this->armSlots = [];
        $this->frameHeld = [];
        // keyed by `spl_object_id`: a released body's node ids are reused by later bodies
        $this->safeSteps = [];
        $this->nonNullRecv = [];
        // a property read inside its own hook is the backing slot ({@see Ownership::hookFreshRead})
        $this->own->fnName = $fd->name;
        $this->cellArgRel = [];
        $this->cellArgRaw = [];
        // keyed by vreg: a body refused mid-call leaves its entries, which a later body's same-numbered vreg would answer
        $this->propHeld = [];
        $this->refArgV = [];
        $this->faArgc = -1;
        $this->mutatedArrays = VecCopyOnAssign::mutatedLocals($fd->body);
        $rk = self::kind($fd->returnType);
        $ctor = (\str_ends_with($fd->name, '____construct') || \str_contains($fd->name, '____construct__lsb')
                || \str_ends_with($fd->name, '____destruct') || \str_ends_with($fd->name, '____clone') || \str_contains($fd->name, '____hook_'))
            && $fd->returnType->kind === Type::KIND_UNKNOWN;
        // an untyped function that never returns a value (`function inc(&$n) { $n++; }`): php's null, which no
        // caller can read natively (a value use of an `unknown` call is refused there)
        // (the word it leaves is a cell site's value through a method call: null, not the return register)
        $this->nullRet = !$ctor && $fd->returnType->kind === Type::KIND_UNKNOWN && !$fd->isGenerator && $fd->name !== '__main' && !self::returnsValue($fd->body);
        $ctor = $ctor || ($fd->returnType->kind === Type::KIND_UNKNOWN && !$fd->isGenerator && !self::returnsValue($fd->body));
        if ($rk === '' && $fd->returnType->kind !== Type::KIND_VOID && $fd->returnType->kind !== Type::KIND_NULL && !$ctor) {
            $this->reject('return type', $fd->returnType->toString());
        }
        $this->cur = $this->f->newBlock();
        $this->f->blocks[] = $this->cur;
        $ng = 0;
        $nf = 0;
        $this->cloEnv = -1;
        $caps = self::closureCaps($fd);
        $first = $this->genPhase === 1 ? $this->genParams($fd, $caps) : ($caps === null ? 0 : $this->closureEntry($fd, $caps, $ng));
        // the body keeps its env for the call ({@see refExit}); a generator's creator counts each capture into its frame
        $this->envHeld = $this->genPhase === 0 && $caps !== null && $caps !== [] && \Compile\Mir\ClosureEnvHold::needed($fd);
        foreach ($fd->params as $pi => $p) {
            if ($pi < $first) {
                continue;
            }
            $k = self::kind($p->type);
            if (($p->variadic && $k !== 'a') || $k === '') {
                // a variadic arrives packed: the call site's MIR passes one array literal
                $this->reject('param $' . $p->name, $p->type->toString());
            }
            $this->localKind[$p->name] = $k;
            $this->paramNames[$p->name] = true;
            if ($p->byRef) {
                $a = $this->f->newVreg();
                $this->refAddr[$p->name] = $a;
                $this->emit(new LirOp('param', $a, [], $ng++));
                continue;
            }
            if ($this->isRef($p->name)) {
                // a by-value param a reference is taken to (`[&$x]`, `$y = &$x`): it arrives in a temp, boxed at entry
                if ($this->genPhase === 2) {
                    // a generator's creator only hands the value to its frame: no box here ({@see genParams} boxes it in the body)
                    $this->localKind['__pc' . $p->name] = $k;
                    $this->emit(new LirOp('param', $this->local('__pc' . $p->name), [], $k === 'f' ? $nf++ : $ng++));
                    $this->locals[$p->name] = $this->locals['__pc' . $p->name];
                    continue;
                }
                if ($this->genPhase !== 0) {
                    $this->reject('reference to param $' . $p->name . ' of a generator', $p->type->toString());
                }
                $tmp = '__pa' . (string)$this->biTmp++;
                $this->localKind[$tmp] = $k;
                $this->paramBoxes[$p->name] = [$tmp, $p->type];
                $this->emit(new LirOp('param', $this->local($tmp), [], $k === 'f' ? $nf++ : $ng++));
                continue;
            }
            $this->emit(new LirOp('param', $this->local($p->name), [], $k === 'f' ? $nf++ : $ng++));
        }
        // (after every `param`: the call clobbers the argument registers)
        if ($this->envHeld) {
            $this->call(ObjectRuntime::RETAIN, [$this->cloEnv], '');
        }
        if ($this->genPhase === 2) {
            $this->genCreate($fd);
            return $this->f;
        }
        $this->traceEntry();
        if ($this->genPhase === 1) {
            $this->start($this->f->newBlock());
        }
        $this->thunkRefRet = -1;
        if (isset(self::$thunks[$fd->name])) {
            $this->thunkEntry($fd);
        }
        $this->scan($fd->body);
        foreach (self::nullObserved($fd->body) as $nm => $_) {
            if (($this->localKind[$nm] ?? '') === 'a' && !isset($this->paramNames[$nm]) && !$this->isRef($nm)) {
                // an array local unset and then isset-tested: its null is observable, which a native array word (`[]` is
                // the null buffer) cannot tell from an empty array — a cell local holds both (as MirFixups::refCellGlobals)
                $this->localKind[$nm] = 'c';
            }
        }
        $this->boxWidenedParams($fd, $first);
        $this->refKinds();
        $this->refEntry();
        $this->numLocalsEntry($fd);
        $coalescedInts = self::coalescedLocals($fd->body);
        foreach ($this->localKind as $name => $k) {
            if ($k === 'i' && isset($coalescedInts[$name]) && !isset($this->locals[$name]) && !$this->isRef($name)) {
                // an int / bool local tested by `??` may be read before any store (`$failed ?? false` after the `catch`
                // that sets it): its slot starts at 0, the zero default that `??` answers for it
                $this->emit(new LirOp('const', $this->local($name), [], 0));
            }
            if (($k === 's' || $k === 'a' || $k === 'c' || $k === 'o') && !isset($this->locals[$name]) && !$this->isRef($name)) {
                if ($k === 's') {
                    // a string local read before its first store is null: the readable null string
                    $this->emit(new LirOp('mov', $this->local($name), [$this->nullStr()]));
                } else {
                    $this->emit(new LirOp('const', $this->local($name), [], $k === 'c' ? MemoryAbi::CELL_NULL : 0));
                }
            }
        }
        foreach ($fd->params as $pi => $p) {
            if (!$p->byRef && $this->localKind[$p->name] === 'a' && isset($this->locals[$p->name]) && VecCopyOnAssign::paramCopiedOnEntry($fd, $p, false)) {
                $l = $this->locals[$p->name];
                $this->emit(new LirOp('call', $l, [$l], 0, false, ArrayRuntime::COPY));
            } elseif ($pi < $first && !$p->byRef && $this->localKind[$p->name] === 'c' && isset($this->locals[$p->name]) && isset($fd->ownEntryCopied[$p->name])) {
                // a cell capture the plan owns from entry (an element write into it, OwnershipFlow): the frame's own
                // count, which the write's COW separates from the env's, and the scope exit gives back
                $this->cellRetain($this->locals[$p->name]);
            }
        }
        if ($fd->name === '__main') {
            $this->globalRuntimeInits();
        }
        if ($this->genPhase === 1) {
            $this->genStartCheck();
        }
        $this->stmt($fd->body);
        if (!$this->cur->terminated()) {
            $this->releaseMagic();
            $this->refExit();
            $this->mainExit();
            if ($this->genPhase === 1) {
                $this->genDone();
            }
            if ($this->genPhase !== 1 && self::kind($fd->returnType) === 'c') {
                // a body that ends without `return` (an untyped closure is typed cell): php's value is null
                $this->emit(new LirOp('ret', -1, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            } elseif ($this->genPhase !== 1 && $this->nullRet) {
                $this->emit(new LirOp('ret', -1, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            } else {
                $this->emit(new LirOp('ret'));
            }
        }
        $this->magicEntry();
        $this->emitPads();
        if ($this->genPhase === 1) {
            $this->genSuspend();
        }
        $this->traceExit();
        $this->prune();
        return $this->f;
    }

    /** @var array<string, bool> name → its body held a `return <value>`, of an untyped function whose MIR {@see releaseMir} dropped */
    private array $returned = [];

    /**
     * `$fd` is lowered: its MIR body and the statement lists OwnershipFlow hung on it are garbage, so the front end's
     * MIR does not stay alive until the last body is lowered. What a later body reads of it stays: whether it returns
     * a value ({@see bodyReturns}); an enum default initialiser (`new` reads it) keeps its body.
     */
    public function releaseMir(FunctionDef $fd): void
    {
        if (\str_ends_with($fd->name, '____mc_defaults')) {
            return;
        }
        if ($fd->returnType->kind === Type::KIND_UNKNOWN) {
            // (asked of an untyped callee only)
            $this->returned[$fd->name] = self::returnsValue($fd->body);
        }
        $fd->body = new \Compile\Mir\Block([], Type::void());
        $fd->ownStmtNodes = [];
        $fd->ownStmtStart = [];
        $fd->ownStmtEnd = [];
        $fd->ownStmtDrops = [];
    }

    /**
     * Every body is lowered: the program-wide sets the loop filled (data symbols, used classes / enums / closures,
     * raise and clone demand, late helpers, trampolines, generator descriptors and resume bodies, the runtime's data
     * and raised classes) in key order. What the code and data after the loop emit from them then does not depend on
     * which function used an entry first, so bodies lowered in any order or in separate processes give one program
     * (docs/design/native/parallel.md §8).
     */
    public function settle(Runtime $rt): void
    {
        \ksort($this->data);
        \ksort($this->ptrData);
        \ksort($this->rwData);
        \ksort($this->relocs);
        \ksort($this->usedClasses);
        \ksort($this->usedEnums);
        \ksort($this->usedClosures);
        \ksort($this->raiseUsed);
        \ksort($this->cloneClasses);
        \ksort($this->ccTramps);
        \ksort($this->handlers);
        \ksort($this->ffiLibs);
        \ksort($this->cellStrInits);
        \ksort($this->late);
        \ksort($this->genDescs);
        /** @var array<string, LirFunc> $res */
        $res = [];
        foreach ($this->genResumes as $rf) {
            $res[$rf->symbol] = $rf;
        }
        \ksort($res);
        $this->genResumes = \array_values($res);
        \ksort($rt->data);
        \ksort($rt->bss);
        \ksort($rt->raisedClasses);
        // the functions built after the loop (record wrappers, late helpers) carry no line, whichever body was lowered last
        $this->curLine = 0;
    }

    /** Does `$fd`'s body hold a `return <value>` ({@see returnsValue}), released or not? */
    private function bodyReturns(FunctionDef $fd): bool
    {
        return $this->returned[$fd->name] ?? self::returnsValue($fd->body);
    }

    /** Does `$n` hold a `return <value>` (closures inside are their own functions)? */
    private static function returnsValue(Node $n): bool
    {
        if ($n instanceof Return_) {
            return $n->value !== null;
        }
        if ($n instanceof \Compile\Mir\Closure_) {
            return false;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null && self::returnsValue($c)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, bool> locals some `unset($x)` and some `isset($x)` name whole */
    public static function nullObserved(Node $body): array
    {
        /** @var array<string, int> $seen */
        $seen = [];
        /** @var Node[] $stack */
        $stack = [$body];
        while ($stack !== []) {
            $n = \array_pop($stack);
            if ($n instanceof \Compile\Mir\Unset_ || $n instanceof \Compile\Mir\Isset_) {
                foreach ($n->targets as $t) {
                    if ($t instanceof LoadLocal) {
                        $seen[$t->name] = ($seen[$t->name] ?? 0) | ($n instanceof \Compile\Mir\Unset_ ? 1 : 2);
                    }
                }
            }
            foreach ($n->children() as $c) {
                if ($c !== null) {
                    $stack[] = $c;
                }
            }
        }
        /** @var array<string, bool> $out */
        $out = [];
        foreach ($seen as $nm => $bits) {
            if ($bits === 3) {
                $out[$nm] = true;
            }
        }
        return $out;
    }

    /** Local classes from every store, and the ownership registrations. */
    private function scan(Node $n): void
    {
        if ($n instanceof \Compile\Mir\StaticLocalDecl_ && \str_starts_with($n->cell, '@g_') && !isset($this->localKind[$n->name])
            && \in_array(self::kind($n->type), ['i', 'f', 's', 'o', 'a'], true)) {
            // a global: its declared class, which every function binding it shares (a scope that only stores null
            // into it must not make its static box a cell)
            $this->localKind[$n->name] = self::kind($n->type);
        } elseif ($n instanceof \Compile\Mir\StaticLocalDecl_ && isset(MirFixups::$refCellGlobals[$n->cell])) {
            // a global some function takes a REF cell of ({@see MirFixups::refCellGlobals}): a cell in every function
            $this->localKind[$n->name] = 'c';
        } elseif ($n instanceof StoreLocal && ($n->type->kind === Type::KIND_NULL || (self::under($n->value)->kind === Node::KIND_NULL_CONST && $this->isRef($n->name)))) {
            // `$o = null` on an object local: the local's class comes from its other stores.
        } elseif ($n instanceof StoreLocal) {
            $k = self::kind($n->type);
            $old = $this->localKind[$n->name] ?? '';
            $sv = self::under($n->value);
            if (($k === 'o' || ($k === 's' && $this->cellOwned($n->value))) && self::kind($sv->type) === 'c') {
                // `/** @var C */ $o = new $class()` / `= $cell?->m()`: the docblock types the store, the run-time value is a cell (the
                // plan owns it as one); reads typed C take its payload. A string claim over an owned cell (`@var class-string $c = $params['k'] ?? X::class`) likewise
                $k = 'c';
            }
            if ($k === '' && $n->type->kind === Type::KIND_UNKNOWN && $sv instanceof LoadLocal && ($this->localKind[$sv->name] ?? '') === 'c') {
                // an erased value copied from a cell local (`foreach ($cell->children() as $c)`: the loop binds a cell)
                $k = 'c';
            }
            if ($this->isRef($n->name) && (isset($this->rp->cellBound[$n->name]) || ($old === 'c' && isset($this->rp->cell[$n->name])))) {
                // bound to a cell slot (`$r = &$o->p`): a cell whatever the front end types this store; boxed by refStore
                $k = 'c';
            } elseif (($k === 'c' && ($old === 'i' || $old === 'f')) || ($old === 'c' && ($k === 'i' || $k === 'f'))
                || ($k === 'i' && $old === 'f') || ($k === 'f' && $old === 'i')) {
                // a local the front end types int / float at some stores and cell at others: a cell local,
                // its scalar stores boxed ({@see storeCell}) and its scalar reads unboxed
                $k = 'c';
            } elseif ($old !== $k && \in_array($old, ['i', 'f', 's', 'o', 'a', 'c'], true) && \in_array($k, ['i', 'f', 's', 'o', 'a', 'c'], true)
                && ($old === 's' || $old === 'o' || $old === 'a' || $k === 's' || $k === 'o' || $k === 'a') && !$this->isRef($n->name)) {
                // a local the front end types string / object at some stores and cell or another scalar at others (a join
                // re-boxes it, two loops bind it to differently typed elements, `$r = false` then a string): a cell local, its typed stores boxed and its typed
                // reads the payload (a foreach value: {@see MirFixups}); a param so reassigned (`use ($pipe)` then
                // `$pipe = new Mw`) is boxed once at entry ({@see boxWidenedParams})
                $k = 'c';
            } elseif ($k === 'c' && ($old === 's' || $old === 'a' || $old === 'o') && isset($this->paramNames[$n->name])) {
                // a by-value param the front end widens to a cell (`$p = $p : cell`, passed to a retyped by-ref param):
                // boxed once at entry ({@see boxWidenedParams})
            } elseif ($old === 'c' && \in_array($k, ['i', 'f', 's', 'o', 'a'], true) && isset($this->paramNames[$n->name]) && !$this->isRef($n->name)) {
                // a cell param (an untyped / bare `array` one) reassigned a typed value: the store boxes it
                $k = 'c';
            } elseif ($k === 'c' && $this->isRef($n->name) && $this->widensToCell($n->name, $old)) {
                // a reference the front end makes a cell (`mixed &$var`) after a loop bound it a typed element: a cell
                // local, its box's binding a cell too (the stores' drops release a cell), the loop's element boxed into it
                $k = 'c';
            } elseif ($old === 'c' && \in_array($k, ['i', 'f', 's', 'o', 'a'], true) && $this->isRef($n->name)) {
                // a reference whose box holds a cell (a by-ref capture of a name its scope only nulls): the store boxes
                $k = 'c';
            } elseif ($k === '' || ($old !== '' && $old !== $k)) {
                $this->reject('local $' . $n->name, $n->type->toString());
            }
            $this->localKind[$n->name] = $k;
        } elseif ($n instanceof Foreach_ && $n->bindRef) {
            if ($n->keyVar !== null) {
                $this->bindKind($n->keyVar, 'c');
            }
        } elseif ($n instanceof Foreach_ && $n->iterClass !== '' && self::kind($n->array->type) === 'o') {
            $this->bindKind($n->valueVar, $n->byRef || isset($this->rp->cellBound[$n->valueVar]) || $this->cellRefVar($n->valueVar) ? 'c' : $this->iterVarKind($n, 'current'));
            if ($n->keyVar !== null) {
                $this->bindKind($n->keyVar, $this->cellRefVar($n->keyVar) ? 'c' : $this->iterVarKind($n, 'key'));
            }
        } elseif ($n instanceof Foreach_ && self::dynForeach($n)) {
            $this->bindKind($n->valueVar, 'c');
            if ($n->keyVar !== null) {
                $this->bindKind($n->keyVar, $this->cellRefVar($n->keyVar) ? 'c' : self::dynKeyKind($n));
            }
        } elseif ($n instanceof Foreach_) {
            $this->bindKind($n->valueVar, $this->cellRefVar($n->valueVar) ? 'c' : self::elemKind($n->array->type));
            if ($n->keyVar !== null) {
                $t = $n->array->type;
                // a key the body reads as a cell is one: a `vec` the front end typed from a string-keyed store (array_map
                // keeps its input's keys) is hashed at run time
                $this->bindKind($n->keyVar, $t->isAssoc() || ($t->key !== null && $t->key->kind === Type::KIND_CELL)
                    || self::readsAsCell($n->body, $n->keyVar) || $this->cellRefVar($n->keyVar) ? 'c' : 'i');
            }
        } elseif ($n instanceof MemoryOp_ && ($n->op === 'own_local' || $n->op === 'own_local_b')
            && $n->target instanceof LoadLocal) {
            $this->ownLocals[$n->target->name] = true;
            $this->ownLocalOps[$n->target->name] = $n;
        }
        foreach ($n->children() as $c) {
            $this->scan($c);
        }
    }

    /**
     * A by-value param whose local {@see scan} made a cell (a cell store into it) arrives typed: box it once at
     * entry, as {@see boxNode} boxes a read of it (a string / array / object payload borrowed, as the param is;
     * an int past 48 bits a fresh BIGINT: the plan owns such a local).
     */
    private function boxWidenedParams(FunctionDef $fd, int $first): void
    {
        foreach ($fd->params as $pi => $p) {
            $pk = self::kind($p->type);
            if ($pi < $first || $p->byRef || $this->localKind[$p->name] !== 'c' || $pk === 'c' || $this->isRef($p->name)) {
                continue;
            }
            if ($this->genPhase !== 0) {
                $this->reject('param $' . $p->name . ' widened to a cell in a generator', $p->type->toString());
            }
            $tmp = '__pw' . (string)$this->biTmp++;
            $this->localKind[$tmp] = $pk;
            $this->locals[$tmp] = $this->locals[$p->name];
            unset($this->locals[$p->name]);
            if ($pk === 'a' && isset($fd->ownEntryCopied[$p->name])) {
                // the plan owns this array param from entry (OwnershipFlow): the frame's own copy, as an array local's
                // below, or the first store into the cell releases the caller's buffer
                $l = $this->locals[$tmp];
                $this->emit(new LirOp('call', $l, [$l], 0, false, ArrayRuntime::COPY));
            }
            $this->emit(new LirOp('mov', $this->local($p->name), [$this->cellOf(new LoadLocal($tmp, $p->type))]));
        }
    }

    /**
     * A reference local the front end reads as a cell (a callee keeps its box: `bindParam(':id', $id)`, then `foreach ($v as
     * $id => $data)`): its box holds a cell, the loop boxes each element into it.
     */
    private function cellRefVar(string $name): bool
    {
        return $this->isRef($name) && self::readsAsCell($this->fd->body, $name);
    }

    private static function readsAsCell(Node $n, string $name): bool
    {
        if ($n instanceof LoadLocal && $n->name === $name) {
            return $n->type->kind === Type::KIND_CELL;
        }
        foreach ($n->children() as $c) {
            if (self::readsAsCell($c, $name)) {
                return true;
            }
        }
        return false;
    }

    private function bindKind(string $name, string $k): void
    {
        $old = $this->localKind[$name] ?? '';
        if ($old === 'c' && \in_array($k, ['i', 'f', 's', 'o', 'a'], true)) {
            // a cell local elsewhere: the loop's typed element is boxed into it
            return;
        }
        if ($old !== '' && $old !== $k && \in_array($old, ['i', 'f', 's', 'o', 'a'], true) && \in_array($k, ['i', 'f', 's', 'o', 'a'], true)
            && !isset($this->paramNames[$name])) {
            // two loops bind differently typed elements: a cell local
            $this->localKind[$name] = 'c';
            return;
        }
        if ($k === 'c' && ($old === 'i' || $old === 'f' || $old === 's' || $old === 'o' || $old === 'a')) {
            // a loop binding cells to a local typed scalar / string / object elsewhere: a cell local (its typed stores box)
            $this->localKind[$name] = 'c';
            return;
        }
        if ($k === '' || (isset($this->localKind[$name]) && $this->localKind[$name] !== $k)) {
            $this->reject('local $' . $name, $k);
        }
        $this->localKind[$name] = $k;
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

    /** Value class of a type: i (int / bool), f (float), s (string), a (array), o (object), c (cell: a foreach key), '' unsupported. */
    private static function kind(Type $t): string
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_BOOL) {
            return 'i';
        }
        if ($k === Type::KIND_FLOAT) {
            return 'f';
        }
        if ($k === Type::KIND_STRING) {
            return 's';
        }
        if ($k === Type::KIND_ARRAY) {
            return 'a';
        }
        if ($k === Type::KIND_OBJ && ($t->class === 'Ffi\\Ptr' || isset(self::$enumDefs[\ltrim($t->class ?? '', '\\')]))) {
            return 'i';
        }
        if ($k === Type::KIND_OBJ || $k === Type::KIND_UNION) {
            return 'o';
        }
        // a callable is a cell natively ({@see eraseCallables}); the stdlib rounds' extern walk meets it unerased
        return $k === Type::KIND_CELL || $k === Type::KIND_CLOSURE ? 'c' : '';
    }

    /** @return array<string, bool> the locals read as the left of a `??` in `$n` */
    private static function coalescedLocals(Node $n): array
    {
        $out = [];
        $stack = [$n];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof \Compile\Mir\NullCoalesce_ && $x->left instanceof LoadLocal) {
                $out[$x->left->name] = true;
            }
            foreach (\Compile\Mir\Walk::children($x) as $c) {
                if ($c !== null) {
                    $stack[] = $c;
                }
            }
        }
        return $out;
    }

    private function reject(string $what, string $type): never
    {
        if (\getenv('NBE_REJECT_TRACE') === '1') {
            // debug: which lowering refused (debugging.md)
            \fwrite(\STDERR, 'at ' . $this->f->file . ':' . (string)$this->curLine . ' in ' . $this->fn . ': ' . $what . ' : ' . $type . "\n" . (new \Exception())->getTraceAsString() . "\n");
        }
        $at = '';
        if (\getenv('NBE_REFUSE_ALL') !== false && \getenv('NBE_REFUSE_ALL') !== '') {
            // the histogram names the lowering that refused
            foreach ((new \Exception())->getTrace() as $fr) {
                $fn = (string)($fr['function'] ?? '');
                if ($fn !== 'reject' && $fn !== 'rejectNode') {
                    $at = ' @' . $fn;
                    break;
                }
            }
        }
        throw new \RuntimeException('native: ' . $this->fn . ': unsupported ' . $what . ($type !== '' ? ' : ' . $type : '') . $at);
    }

    private function rejectNode(Node $n): never
    {
        $this->reject($n->kind, $n->type->toString());
    }

    /** php's truthiness of an array value: count != 0 (an emptied buffer stays allocated). */
    private function arrTruth(Node $n): int
    {
        $a = $this->expr($n);
        $d = $this->f->newVreg();
        $this->emit(new LirOp('cset', $d, [$this->call(ArrayRuntime::COUNT, [$a], 'i')], 0, true, '', 'ne'));
        if ($this->freshArr($n)) {
            $this->arrRelease($a);
        }
        return $d;
    }

    private function scalar(Node $n): void
    {
        if (self::kind($n->type) !== 'i') {
            $this->rejectNode($n);
        }
    }

    /** An int operand of a bitwise operator: an int, or a cell (a `?int` the code tested) converted. */
    private function intOperand(Node $n): int
    {
        if ($n instanceof StringConst && \preg_match('/^-?[0-9]{1,18}$/', $n->value) === 1) {
            // an integer string literal (`"6" ^ 3`): its int
            return $this->kInt((int)$n->value);
        }
        if (self::kind($n->type) === 'c') {
            $c = $this->cellOf($n);
            $v = $this->call(CellRuntime::TO_INT, [$c], 'i');
            if ($this->cellOwned($n)) {
                $this->cellDrop($c);
            }
            return $v;
        }
        if (self::kind($n->type) === 'f') {
            // a float operand of a bitwise / shift operator (`round($b / 255) << 2`): php's float → int, as a cell's
            return $this->call(CellRuntime::TO_INT, [$this->boxFloat($this->asF($n))], 'i');
        }
        if ($n->type->kind === Type::KIND_BOOL) {
            // `$read << 0 | $write << 3`: a bool is php's 0 / 1
            return $this->expr($n);
        }
        $this->int($n);
        return $this->expr($n);
    }

    /**
     * An internal function's int parameter: an int as is, a float / cell by php's coercive rule (an integral float
     * passes, a fractional one raises the deprecation's text, anything else `<where> must be of type int, T given`).
     */
    private function intArg(Node $n, string $where): int
    {
        $k = self::kind($n->type);
        if ($k !== 'f' && $k !== 'c') {
            $this->int($n);
            return $this->expr($n);
        }
        $c = $this->cellOf($n);
        $mark = \count($this->tmpV);
        if ($this->cellOwned($n)) {
            $this->pushTmp($c, 'c');
        }
        $v = $this->unboxTo(Type::int_(), $c, $where . ' must be of type int, ', ' given');
        $this->truncTmp($mark);
        if ($this->cellOwned($n)) {
            $this->cellDrop($c);
        }
        return $v;
    }

    private function int(Node $n): void
    {
        if ($n->type->kind !== Type::KIND_INT) {
            $this->rejectNode($n);
        }
    }

    private function local(string $name): int
    {
        if ($this->isRef($name)) {
            $this->reject('reference $' . $name . ' in a by-value slot', '');
        }
        if (!isset($this->locals[$name])) {
            $v = ($this->localKind[$name] ?? 'i') === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $this->locals[$name] = $v;
            $this->isLocal[$v] = true;
            if (($this->localKind[$name] ?? '') === 'c') {
                $this->f->cellVregs[$v] = true;
            }
        }
        return $this->locals[$name];
    }

    private function emit(LirOp $op): void
    {
        $op->line = $this->curLine;
        if ($this->cur->terminated()) {
            // dead code after a `goto` / `return` / `throw`: its own unreachable block, so a branch in it is no mid-block terminator
            $dead = $this->f->newBlock();
            $this->f->blocks[] = $dead;
            $this->cur = $dead;
        }
        if ($this->bt && $op->isCall()) {
            $this->traceCall($op);
        }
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

    /** @var array<string, LirBlock> the block of each label of the function being lowered */
    private array $labels = [];
    /** @var array<string, int>|null each label's loop / switch depth in the function being lowered */
    private ?array $labelDepth = null;
    /** @var ?array<string, int> label → try-with-finally depth ({@see labelFinDepths}) */
    private ?array $labelFin = null;

    /**
     * A loop body that is lowered once per walk (a foreach over an erased subject has an iterator and an array copy): its
     * labels are blocks of THIS copy, so a goto stays inside the copy it sits in.
     */
    private function loopBody(Node $body): void
    {
        $own = self::labelFinDepths($body, 0);
        $saved = $this->labels;
        foreach ($own as $ln => $_) {
            unset($this->labels[$ln]);
        }
        $this->stmt($body);
        foreach ($own as $ln => $_) {
            if (isset($saved[$ln])) {
                $this->labels[$ln] = $saved[$ln];
            } else {
                unset($this->labels[$ln]);
            }
        }
    }

    private function gotoBlock(string $label): LirBlock
    {
        return $this->labels[$label] ??= $this->f->newBlock();
    }

    /**
     * The loop / switch nesting depth of each label under `$n` (the length `breakTo` has there).
     * @return array<string, int>
     */
    /**
     * Label → the number of try-with-finally blocks around it (a finally body runs outside its own try, as
     * {@see leaveFinallys} runs it).
     * @return array<string, int>
     */
    private static function labelFinDepths(Node $n, int $d): array
    {
        if ($n instanceof \Compile\Mir\Label_) {
            return [$n->name => $d];
        }
        if ($n instanceof \Compile\Mir\Closure_) {
            return [];
        }
        $out = [];
        if ($n instanceof \Compile\Mir\TryCatch_) {
            $in = $n->hasFinally ? 1 : 0;
            foreach ($n->tryBody as $c) {
                $out += self::labelFinDepths($c, $d + $in);
            }
            foreach ($n->catches as $ct) {
                foreach ($ct->body as $c) {
                    $out += self::labelFinDepths($c, $d + $in);
                }
            }
            foreach ($n->finallyBody as $c) {
                $out += self::labelFinDepths($c, $d);
            }
            return $out;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $out += self::labelFinDepths($c, $d);
        }
        return $out;
    }

    /** @return array<string, int> label → its loop / switch depth */
    private static function labelDepths(Node $n, int $d): array
    {
        if ($n instanceof \Compile\Mir\Label_) {
            return [$n->name => $d];
        }
        if ($n instanceof \Compile\Mir\Closure_) {
            return [];
        }
        $in = $n instanceof \Compile\Mir\While_ || $n instanceof \Compile\Mir\DoWhile_ || $n instanceof \Compile\Mir\For_
            || $n instanceof Foreach_ || $n instanceof \Compile\Mir\Switch_ ? 1 : 0;
        $out = [];
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $out += self::labelDepths($c, $d + $in);
        }
        return $out;
    }

    private function br(LirBlock $b): void
    {
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $b->id));
    }

    /** @param int[] $args */
    private function call(string $sym, array $args, string $result): int
    {
        if ($sym === CellRuntime::TO_INT && $result === 'i') {
            // an inline INT cell (the common case) is its payload: the helper only for the rest
            $d = $this->f->newVreg();
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('mov', $d, [$this->intPayloadOr($args[0], $slow)]));
            $this->br($join);
            $this->start($slow);
            $r = $this->f->newVreg();
            $this->emit(new LirOp('call', $r, $args, 0, false, $sym));
            if ($this->helperMayThrow($sym)) {
                $this->excAfterCall();
            }
            $this->emit(new LirOp('mov', $d, [$r]));
            $this->start($join);
            return $d;
        }
        if ($this->mergeX >= 0 && $result === '' && \count($args) === 1 && \str_starts_with($sym, '__nrt_') && $this->helperMayThrow($sym)) {
            // a pad's release that may run a throwing destructor: the release and the merge over the pad's exception in
            // one shared helper (inline, the test, the take and the merge call were ~7 instructions a release)
            $this->emit(new LirOp('call', $this->mergeX, [$args[0], $this->mergeX], 0, false, ObjectRuntime::PX . $sym));
            $this->goOn($this->f->newBlock());
            return -1;
        }
        $d = $result === 'f' ? $this->f->newFvreg() : ($result === '' ? -1 : $this->f->newVreg());
        $this->emit(new LirOp('call', $d, $args, 0, false, $sym));
        if ($result === 'c') {
            $this->f->cellVregs[$d] = true;
        }
        if ($this->helperMayThrow($sym)) {
            $this->excAfterCall();
        }
        return $d;
    }

    /** The pending-exception test after a call that may throw, as {@see call} emits it. */
    private function excAfterCall(): void
    {
        if ($this->mergeX >= 0) {
            $this->mergeExc($this->mergeX);
        } else {
            $this->checkExc($this->stmtLive);
        }
    }

    /** abs of int `$v`; abs(PHP_INT_MIN): ArithmeticError `Integer overflow` (the LLVM path's checked negate) */
    private function absInt(int $v): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('mov', $d, [$v]));
        $negB = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'lt', $negB->id, $join->id));
        $this->start($negB);
        $this->emit(new LirOp('mov', $d, [$this->checkedInt('sub', $this->kInt(0), $v)]));
        $this->br($join);
        $this->start($join);
        return $d;
    }

    private function lit(string $s): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], MemoryAbi::STRING_HEADER_SIZE, false, $this->litSym($s)));
        return $d;
    }

    /**
     * The data symbol of immortal literal `$s`, named by its content, not by first use: a function's LIR then does not
     * depend on what was lowered before it, so an edit elsewhere leaves its compile-cache key alone (module-cache.md).
     */
    private function litSym(string $s): string
    {
        // keyed with a prefix: a numeric literal ('123') would be an int key, and a map of mixed int and string keys
        // reads its keys back wrong in the compiled compiler (AGENTS.md: no mixed int|string-keyed array in src/)
        $k = "\0" . $s;
        if (isset($this->strNames[$k])) {
            return $this->strNames[$k];
        }
        $h = \sha1($s);
        $name = 's' . \substr($h, 0, 16);
        if (isset($this->data[$name])) {
            // ponytail: a 64-bit prefix collision takes the full hash; which literal gets it follows lowering order
            $name = 's' . $h;
        }
        $this->strNames[$k] = $name;
        $this->data[$name] = Runtime::literal($s);
        return $name;
    }

    private function release(int $v): void
    {
        $this->call(Runtime::RELEASE, [$v], '');
    }

    /** A string temp this consumer must free ({@see Ownership::tempStrOwned}). */
    private function freshStr(Node $n): bool
    {
        $k = $n->type->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_CELL || $k === Type::KIND_OBJ) {
            return true;
        }
        return $k === Type::KIND_STRING && $this->own->tempStrOwned($n);
    }

    private function trapIf(string $cond, int $a, int $imm): void
    {
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], $imm, true, '', $cond, $bad->id, $ok->id));
        $this->start($bad);
        $this->emit(new LirOp('trap'));
        $this->start($ok);
    }

    // ── statements ────────────────────────────────────────────────────

    private function stmt(Node $n): void
    {
        if (self::$attr) {
            $kk = 'stmt:' . $this->attrKey($n);
            $a0 = $this->attrEnter($kk);
            $this->stmtPlain($n);
            $this->attrLeave($a0, $kk, $n->line);
            return;
        }
        $this->stmtPlain($n);
    }

    private function stmtPlain(Node $n): void
    {
        if ($n->line > 0) {
            $this->curLine = $n->line;
        }
        $live = $this->leafLive($n);
        if ($live === null) {
            $this->stmtInner($n);
            return;
        }
        $saved = $this->stmtLive;
        $this->stmtLive = $live;
        $this->stmtInner($n);
        $this->stmtLive = $saved;
    }

    /** NBE_ATTR=1: blocks attributed to the lowering of each node kind (exclusive of its children), per site and per kind. */
    public static bool $attr = false;
    /** @var array<string, int> */
    public static array $attrKinds = [];
    /** @var array<string, int> */
    public static array $attrSites = [];
    private int $attrChild = 0;
    /** @var list<string> */
    private array $attrStack = [];
    /** @var array<string, int> */
    public static array $attrCounts = [];

    /** @return array{int, int} */
    private function attrEnter(string $key): array
    {
        $r = [\count($this->f->blocks), $this->attrChild];
        $this->attrChild = 0;
        $this->attrStack[] = $key;
        return $r;
    }

    /** @param array{int, int} $a0 */
    private function attrLeave(array $a0, string $key, int $line): void
    {
        $incl = \count($this->f->blocks) - $a0[0];
        $excl = $incl - $this->attrChild;
        $this->attrChild = $a0[1] + $incl;
        self::$attrKinds[$key] = (self::$attrKinds[$key] ?? 0) + $excl;
        \array_pop($this->attrStack);
        $np = \count($this->attrStack);
        $par = $np > 0 ? $this->attrStack[$np - 1] : '';
        $sk = $key . ' @' . (string)$line . ' <- ' . $par;
        self::$attrSites[$sk] = (self::$attrSites[$sk] ?? 0) + $excl;
        self::$attrCounts[$sk] = (self::$attrCounts[$sk] ?? 0) + 1;
    }

    private function attrKey(Node $n): string
    {
        $c = \get_class($n);
        $k = \substr($c, (int)\strrpos($c, '\\') + 1);
        if ($n instanceof \Compile\Mir\MethodCall_) {
            return $k . ':' . $n->method;
        }
        if ($n instanceof \Compile\Mir\StaticCall_) {
            return $k . ':' . $n->class . '::' . $n->method;
        }
        if ($n instanceof \Compile\Mir\Call) {
            return $k . ':' . $n->function;
        }
        if ($n instanceof \Compile\Mir\PropertyAccess_) {
            return $k . ':' . $n->property . ':' . self::kind($n->object->type) . ':' . $n->object->type->toString();
        }
        return $k;
    }

    public static function attrDump(): string
    {
        \arsort(self::$attrKinds);
        \arsort(self::$attrSites);
        $o = '';
        foreach (\array_slice(self::$attrKinds, 0, 14, true) as $k => $v) {
            $o .= '  kind ' . (string)$k . ' = ' . (string)$v . "\n";
        }
        foreach (\array_slice(self::$attrSites, 0, 14, true) as $k => $v) {
            $o .= '  site ' . (string)$k . ' = ' . (string)$v . ' (x' . (string)(self::$attrCounts[$k] ?? 0) . ")\n";
        }
        self::$attrKinds = [];
        self::$attrSites = [];
        self::$attrCounts = [];
        return $o;
    }

    /**
     * php's `#[\Deprecated]` notice before a call, and its `#[\NoDiscard]` warning for a call statement
     * (`$nodiscard`): EmitLlvm's deprecatedFnDiag / deprecatedMethodDiag / emitNoDiscardWarn. Keyed by the
     * declaring class, so an inherited call reports the declaration that runs.
     */
    private function callDiag(Node $n, bool $nodiscard): void
    {
        $m = $this->module;
        $fns = $nodiscard ? $m->noDiscardFns : $m->deprecatedFns;
        $methods = $nodiscard ? $m->noDiscardMethods : $m->deprecatedMethods;
        if ($fns === [] && $methods === []) {
            return;
        }
        $msg = '';
        if ($n instanceof Call) {
            if ($nodiscard && $n->voidCast) {
                return;
            }
            $msg = $fns[$n->function] ?? '';
        } elseif ($n instanceof MethodCall_ || $n instanceof StaticCall_) {
            if ($nodiscard && $n->voidCast) {
                return;
            }
            $cls = $n instanceof StaticCall_ ? \ltrim($n->class, '\\') : ($n->object->type->class ?? '');
            if ($cls !== '') {
                $decl = $this->ct->resolve($cls, $n->method);
                $msg = $methods[($decl !== '' ? $decl : $cls) . '::' . $n->method] ?? '';
            }
        }
        if ($msg !== '') {
            $this->echo(new StringConst("\n" . ($nodiscard ? 'Warning' : 'Deprecated') . ': ' . $msg . ' in ' . $m->sourceFile
                . ' on line ' . (string)$n->line . "\n", Type::string_()));
        }
    }

    private function stmtInner(Node $n): void
    {
        if ($n instanceof Call || $n instanceof MethodCall_ || $n instanceof StaticCall_) {
            $this->callDiag($n, true);
        }
        if ($n instanceof TryCatch_) {
            $this->tryCatch($n);
            return;
        }
        if ($n instanceof Throw_) {
            $this->throwStmt($n);
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof Block) {
            // the main script's closing drops (the globals) wait for the shutdown functions: the sweep after them
            // destroys what has a destructor (php's order); the rest goes with the process
            $keep = PHP_INT_MAX;
            if ($this->fn === '__main' && $n === $this->fd->body && $this->hasDtors && isset($this->callees[self::SHUTDOWN])) {
                for ($keep = \count($n->stmts); $keep > 0 && $n->stmts[$keep - 1] instanceof MemoryOp_; $keep--) {
                }
            }
            foreach ($n->stmts as $i => $s) {
                if ($i >= $keep && $s instanceof MemoryOp_ && $s->op === 'drop') {
                    continue;
                }
                if ($s instanceof MemoryOp_ && $s->op === 'drop' && $this->rt !== null && $this->rt->dtorsThrow) {
                    $this->dropStmt($n->stmts, $i);
                    continue;
                }
                $held = \count($this->magicHeld);
                $this->stmt($s);
                $this->dropHeldFrom($held);
            }
            return;
        }
        if ($n instanceof MemoryOp_) {
            $this->memoryOp($n);
            return;
        }
        if ($n instanceof If_ && ($this->neverInstance($n->cond) || self::backendTruth($n->cond) === false)) {
            if ($n->else !== null) {
                $this->stmt($n->else);
            }
            return;
        }
        if ($n instanceof If_ && self::backendTruth($n->cond) === true) {
            $this->stmt($n->then);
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
            $to = \count($stack) - $n->level;
            if ($n->level < 1 || $to < 0) {
                $this->rejectNode($n);
            }
            for ($i = \count($stack) - 1; $i > $to; $i--) {
                if ($this->loopCur[$i] === -2) {
                    if (!isset($this->loopHeld[$i])) {
                        $this->reject('break ' . (string)$n->level . ' out of a loop holding its subject', '');
                    }
                    // an IteratorAggregate loop left past its own exit gives back its iterator (and a fresh subject)
                    foreach ($this->loopHeld[$i] as $held) {
                        $this->objRelease($held);
                    }
                }
            }
            // the inner loops left past their own exits give back their owned subjects / arena marks (the target loop's
            // exit does its own)
            $this->leaveLoops($to + 1);
            $this->leaveFinallys($this->loopFin[$to], false);
            $this->emit(new LirOp('br', -1, [], 0, false, '', '', $stack[$to]));
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof \Compile\Mir\Label_) {
            $b = $this->gotoBlock($n->name);
            $this->br($b);
            $this->start($b);
            return;
        }
        if ($n instanceof \Compile\Mir\Goto_) {
            // a jump to a label of this function: the loops it leaves give back their subjects / arena marks (php
            // forbids a jump into a loop or switch); the finally blocks it leaves run first, innermost first
            $this->labelDepth ??= self::labelDepths($this->fd->body, 0);
            $this->labelFin ??= self::labelFinDepths($this->fd->body, 0);
            $to = $this->labelDepth[$n->label] ?? -1;
            $fin = $this->labelFin[$n->label] ?? -1;
            if ($to < 0 || $to > \count($this->breakTo) || $fin < 0 || $fin > \count($this->finTry)) {
                $this->rejectNode($n);
            }
            for ($i = \count($this->breakTo) - 1; $i >= $to; $i--) {
                if ($this->loopCur[$i] === -2) {
                    if (!isset($this->loopHeld[$i])) {
                        $this->reject('goto out of a loop holding its subject', '');
                    }
                    // an IteratorAggregate loop left by the jump gives back its iterator (and a fresh subject), as a break does
                    foreach ($this->loopHeld[$i] as $held) {
                        $this->objRelease($held);
                    }
                }
            }
            $this->leaveLoops($to);
            $this->leaveFinallys($fin, false);
            $this->br($this->gotoBlock($n->label));
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof \Compile\Mir\Switch_) {
            $this->switchStmt($n);
            return;
        }
        if ($n instanceof Return_) {
            $live = $this->stmtLive;
            $mark = \count($this->tmpV);
            $this->ret($n);
            $this->truncTmp($mark);
            $this->stmtLive = $live;
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof Echo_) {
            foreach ($n->exprs as $e) {
                $this->echo($e);
            }
            return;
        }
        if ($n instanceof Foreach_ && $n->array->type->kind === Type::KIND_NULL) {
            // a subject the front end proved null: php's warning text as the TypeError (warnings-are-exceptions)
            if (!($n->array instanceof LoadLocal) && !($n->array instanceof \Compile\Mir\NullConst)) {
                $this->stmt($n->array);
            }
            $this->raise('TypeError', $this->lit('foreach() argument must be of type array|object, null given'), false);
            $this->start($this->f->newBlock());
            return;
        }
        if ($n instanceof Foreach_ && $n->bindRef && $n->iterClass === '') {
            $this->foreachBindRef($n);
            return;
        }
        if ($n instanceof Foreach_ && self::kind($n->array->type) === 'o' && !$n->byRef && $this->travByCell($n)
            && !$this->freshObj($n->array)) {
            // a subject typed only `Traversable`: Iterator or IteratorAggregate is a run-time fact (the LLVM erased loop)
            $sub = clone $n;
            $sub->iterClass = '';
            $sub->iterAggregate = false;
            $this->cellForeachObj($sub, $this->cellOf($n->array));
            return;
        }
        if ($n instanceof Foreach_ && self::kind($n->array->type) === 'o' && !$n->byRef && $this->travByCell($n)) {
            // the same over a fresh subject (`foreach ($rows->getIterator() as …)` typed `Traversable`: symfony-console
            // Table::render): held by the loop as foreachIter holds its subject, released after it (a `return` out of the
            // body releases it with the loops' other objects)
            $mark = \count($this->tmpV);
            $subj = $this->expr($n->array);
            $owns = \count($this->iterObjOwned);
            $this->holdIfFresh($n->array, $subj);
            $this->iterObjOwned[] = $subj;
            $tn = "\0trv" . (string)$this->kfN++;
            $this->locals[$tn] = $subj;
            $this->localKind[$tn] = 'o';
            $sub = clone $n;
            $sub->array = new LoadLocal($tn, $n->array->type);
            $sub->iterClass = '';
            $sub->iterAggregate = false;
            $this->cellForeachObj($sub, $this->cellOf($sub->array));
            $this->truncTmp($mark);
            $this->iterObjOwned = \array_slice($this->iterObjOwned, 0, $owns);
            $this->objRelease($subj);
            return;
        }
        if ($n instanceof Foreach_ && $n->iterClass !== '' && self::kind($n->array->type) === 'o') {
            $this->foreachIter($n);
            return;
        }
        if ($n instanceof Foreach_ && self::dynForeach($n) && !isset($this->rp->scoped[\spl_object_id($n)])) {
            // (a scoped by-ref foreach over a cell-element array, `&...$xs`'s pack: the element walk below)
            $this->foreachCell($n);
            return;
        }
        if ($n instanceof Foreach_) {
            $this->foreachArray($n);
            return;
        }
        if ($n instanceof Unset_) {
            $this->unsetStmt($n);
            return;
        }
        if ($n instanceof IncDec) {
            if ($this->isRef($n->name) && $this->localKind[$n->name] === 'c') {
                $this->refIncDec($n, false);
                return;
            }
            if ($this->cellIncDecNode($n)) {
                $this->cellIncDec($n);
                return;
            }
            if ($this->floatIncDec($n) >= 0) {
                return;
            }
            $this->int($n);
            if ($this->isRef($n->name)) {
                $this->refIncDec($n, false);
                return;
            }
            $l = $this->local($n->name);
            if (isset($this->safeSteps[\spl_object_id($n)])) {
                $this->emit(new LirOp($n->op === '+' ? 'addi' : 'subi', $l, [$l], 1, true));
                return;
            }
            $this->emit(new LirOp('mov', $l, [$this->checkedInt($n->op === '+' ? 'add' : 'sub', $l, $this->kInt(1))]));
            return;
        }
        if ($n instanceof \Compile\Mir\RefAlias_) {
            $this->refAlias($n);
            return;
        }
        if ($n instanceof \Compile\Mir\RefBind_) {
            $this->refBind($n);
            return;
        }
        if ($n instanceof \Compile\Mir\RefAddr_) {
            $this->refAddr($n);
            return;
        }
        if ($n instanceof \Compile\Mir\RefCell_ && $n->refSource instanceof LoadLocal) {
            // a `holds` statement (VivifyRefArgs): RefPlan boxed the local; nothing to evaluate
            return;
        }
        if ($n instanceof \Compile\Mir\StaticLocalDecl_) {
            $this->staticDecl($n);
            return;
        }
        if ($n instanceof Ternary && $n->then !== null && (!$this->own->condOwnedTemp($n) || $n->type->kind === Type::KIND_VOID)) {
            // a conditional whose value is dropped (the front end's dispatch of an array callable or of a `$c::$p = v`
            // store, a void `$o?->m()`): each arm a statement
            $thenB = $this->f->newBlock();
            $elseB = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->cond($n->cond, $thenB, $elseB);
            $this->start($thenB);
            if (!self::isNull($n->then)) {
                // (a nullsafe call's null arm: nothing to run)
                $this->stmtInner($n->then);
            }
            $this->br($join);
            $this->start($elseB);
            if (!self::isNull($n->else_)) {
                $this->stmtInner($n->else_);
            }
            $this->start($join);
            return;
        }
        $v = $this->expr($n);
        if ($n->type->kind === Type::KIND_STRING && !($n instanceof StoreLocal) && $this->freshStr($n)) {
            $this->release($v);
        } elseif ($this->freshArr($n)) {
            $this->arrRelease($v);
        } elseif (!($n instanceof StoreLocal) && !($n instanceof StoreProperty) && !($n instanceof \Compile\Mir\StoreStaticProp_)
            && $this->freshObj($n)) {
            $this->objRelease($v);
        } elseif (($n instanceof \Compile\Mir\Invoke_ && self::kind($n->type) === 'o' && self::enumOf($n->type) === null)
            || ($n instanceof Call && ($n->function === 'array_pop' || $n->function === 'array_shift') && \Compile\Mir\Ownership::isClosureValueType($n->type))) {
            // (a popped closure: the element's count moved out to the discarded result)
            // a discarded `$f()` object result: the callee's +1 (the call convention), php's temporary
            $this->objRelease($v);
        } elseif (!($n instanceof StoreLocal) && $n->type->kind === Type::KIND_CELL && $this->own->tempCellOwned($n, false)) {
            $this->cellDrop($v);
        }
    }

    /**
     * A flow `drop` statement `$stmts[$i]` whose destructor may throw: the pad also drops the run of `drop`
     * statements right after it (a scope's exit drops, which OwnershipFlow writes after recording the leaf sets).
     * ponytail: a lone mid-scope drop's pad drops only its leaf set; locals the plan drops later leak on that throw.
     * @param Node[] $stmts
     */
    private function dropStmt(array $stmts, int $i): void
    {
        $live = $this->leafLive($stmts[$i]) ?? $this->stmtLive;
        for ($j = $i + 1; $j < \count($stmts); $j++) {
            $t = $stmts[$j];
            if (!($t instanceof MemoryOp_) || $t->op !== 'drop') {
                break;
            }
            if ($t->target instanceof LoadLocal) {
                $live[$t->target->name] = $t;
            }
        }
        $saved = $this->stmtLive;
        $this->stmtLive = $live;
        $this->stmtInner($stmts[$i]);
        $this->stmtLive = $saved;
    }

    /**
     * {@see \Compile\Mir\Passes\EmitLlvm::emitMemoryOp}: a flow `drop` releases the
     * slot and zeroes it, `own_retain` takes a +1; registrations emit nothing.
     */
    private function memoryOp(MemoryOp_ $mo): void
    {
        if ($mo->op === 'arena_enter') {
            $this->hasArena = true;
            $this->call(Runtime::ARENA_ENTER, [], '');
            return;
        }
        if ($mo->op === 'arena_leave') {
            $this->call(Runtime::ARENA_LEAVE, [], '');
            return;
        }
        if ($mo->op !== 'drop' && $mo->op !== 'own_retain') {
            return;
        }
        $slot = $this->ownSlot($mo);
        if ($slot < 0) {
            return;
        }
        if ($this->dropFirstZeroes($mo, $slot)) {
            return;
        }
        $this->ownCall($this->ownHelper($mo), $slot);
        if ($mo->op !== 'own_retain') {
            $this->emit(new LirOp('const', $slot, [], 0));
        }
    }

    /**
     * A drop whose destructor may throw empties the slot first (php unsets the variable before the destructor
     * runs): an exceptional edge into this frame's handler must not see the freed value there again.
     */
    private function dropFirstZeroes(MemoryOp_ $mo, int $slot): bool
    {
        if ($mo->op !== 'drop' || $this->rt === null || !$this->rt->dtorsThrow) {
            return false;
        }
        $t = $this->f->newVreg();
        $this->emit(new LirOp('mov', $t, [$slot]));
        $this->emit(new LirOp('const', $slot, [], 0));
        $this->ownCall($this->ownHelper($mo), $t);
        return true;
    }

    /** The local a flow op acts on, -1 where the name is not rc-tracked ({@see EmitLlvm::ownOpSlot}). */
    private function ownSlot(MemoryOp_ $mo): int
    {
        $t = $mo->target;
        if (!($t instanceof LoadLocal) || !isset($this->ownLocals[$t->name]) || !isset($this->locals[$t->name])) {
            return -1;
        }
        if (\in_array($this->localKind[$t->name] ?? '', ['i', 'f'], true)) {
            // a scalar local holds no count, whatever flavor the plan gave it (a #[TypeDef] array's foreach value: the
            // plan's cell, the loop's plain scalar)
            return -1;
        }
        return $this->locals[$t->name];
    }

    /**
     * The rc helper a flow op runs on its slot, by the slot's class and the op's flavor: a `…buf`
     * array flavor releases the buffer and keys only ({@see EmitLlvm::rcReleaseFlavor}).
     */
    private function ownHelper(MemoryOp_ $mo): string
    {
        $t = $mo->target;
        $name = $t instanceof LoadLocal ? $t->name : '';
        $k = $this->localKind[$name] ?? '';
        $fl = $mo->flavor;
        if (\str_starts_with($fl, 'mix')) {
            // a local the plan saw raw at some points and boxed at others (OwnershipFlow::intern): a cell local's word is
            // a cell, else the raw flavor
            $fl = $k === 'c' ? 'cell' : \substr($fl, 3);
        }
        $retain = $mo->op === 'own_retain' || $mo->op === 'own_share';
        if ($k === 's' && $fl === 'str') {
            return $retain ? Runtime::RETAIN : Runtime::RELEASE;
        }
        if ($k === 'a' && (\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc') || $fl === 'erasedarr')) {
            return $retain ? ArrayRuntime::RETAIN : (\str_contains($fl, 'buf') ? ArrayRuntime::RELEASE_BUF : ArrayRuntime::RELEASE);
        }
        if ($k === 'o' && ($fl === 'obj' || $fl === 'closure' || ($fl === 'str' && $t !== null && $t->type->isGenerator()))) {
            return $retain ? ObjectRuntime::RETAIN : ObjectRuntime::RELEASE;
        }
        if ($k === 'c' && ($fl === 'cell' || $fl === 'str' || $fl === 'obj' || $fl === 'closure' || $fl === 'callable' || $fl === 'erasedarr'
            || ((\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) && !\str_contains($fl, 'buf')))) {
            return $retain ? ArrayRuntime::CELL_RETAIN : ArrayRuntime::CELL_DROP;
        }
        $this->reject('ownership op ' . $mo->op . ' ' . $fl, $t === null ? '' : $t->type->toString());
    }

    /** Run ownership helper `$h` on `$v`: a cell's rc step inline-tests the tag ({@see cellRc}: a number or null skips the call). */
    private function ownCall(string $h, int $v): void
    {
        if ($h === ArrayRuntime::CELL_DROP || $h === ArrayRuntime::CELL_RETAIN) {
            $this->cellRc($v, $h);
            return;
        }
        $this->call($h, [$v], '');
    }

    private function ownOp(?MemoryOp_ $mo): void
    {
        if ($mo !== null) {
            $this->memoryOpNoZero($mo);
        }
    }

    /** A store's `ownOld` / `ownNew`: like {@see memoryOp} but the slot is overwritten next. */
    private function memoryOpNoZero(MemoryOp_ $mo): void
    {
        $slot = $this->ownSlot($mo);
        if ($slot < 0 || $this->dropFirstZeroes($mo, $slot)) {
            return;
        }
        $this->ownCall($this->ownHelper($mo), $slot);
    }

    private function ret(Return_ $n): void
    {
        if ($this->genPhase === 1) {
            $this->genRet($n);
            return;
        }
        $v = $n->value;
        if ($v instanceof Throw_) {
            // `fn() => throw …`: the return is never reached
            $this->throwStmt($v);
            return;
        }
        if ($v instanceof Call && $v->function === '__mir_throw_type_error' && self::kind($v->type) === '') {
            // a `: array` return of a value known not to be one (TypeCheck): the raise, the return never reached
            $this->stmt($v);
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            return;
        }
        if ($v instanceof \Compile\Mir\MethodCall_ && $v->object->type->kind === Type::KIND_OBJ
            && ($rc = \ltrim((string)($v->object->type->class ?? ''), '\\')) !== '' && !$this->ct->has($rc) && !$this->ct->isInterface($rc)
            && !Type::isClosureLike($v->object->type) && !\str_starts_with($rc, '__closure_') && $rc !== 'Closure') {
            // `return $p->getOutput()` on a receiver of a class the program never declares: dead (methodCall), the
            // value of no class
            $this->stmt($v->object);
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            return;
        }
        $main = $this->fn === '__main';
        if ($v !== null && ($this->fd->returnType->kind === Type::KIND_NULL || $this->fd->returnType->kind === Type::KIND_VOID) && !$main) {
            // a function the front end typed null / void (every return a bare null or a void call): no caller reads the word ({@see boxNode})
            if (!($v instanceof \Compile\Mir\NullConst)) {
                $this->stmt($v);
            }
            $v = null;
        }
        if ($v === null) {
            if ($main) {
                $this->leaveFinallys(0, true);
            }
            $this->releaseIterOwned();
            if (!$main) {
                $this->ownDrops($n, '');
            }
            $this->refExit();
            if (!$main) {
                $this->leaveArena();
            }
            $this->mainExit();
            // a bare `return;` of a function that returns a value elsewhere: that return type's null (`f(): ?string`, a cell)
            $rk = $this->genPhase !== 1 && !$main && !$this->fd->isGenerator ? self::kind($this->fd->returnType) : '';
            if ($this->nullRet && $this->genPhase !== 1) {
                $this->emit(new LirOp('ret', -1, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            } elseif ($rk === 'c') {
                $this->emit(new LirOp('ret', -1, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            } elseif ($rk === 's') {
                $this->emit(new LirOp('ret', -1, [$this->nullStr()]));
            } elseif ($rk === 'o') {
                $this->emit(new LirOp('ret', -1, [$this->kInt(0)]));
            } else {
                $this->emit(new LirOp('ret'));
            }
            return;
        }
        $k = self::kind($this->fd->returnType);
        if ($main) {
            $this->expr($v);
            $this->leaveFinallys(0, true);
            $this->releaseIterOwned();
            $this->refExit();
            $this->mainExit();
            $this->emit(new LirOp('ret'));
            return;
        }
        $this->retWord = -1;
        $dropped = false;
        if (RefPlan::retBox($this->fd)) {
            $r = $this->refReturnBox($v);
            $this->ownDrops($n, '');
            $dropped = true;
        } elseif ($k === 'c' && $this->thunkRefRet >= 0 && ($v instanceof \Compile\Mir\Invoke_ || $v instanceof Call)) {
            // a by-ref target's thunk ({@see MemoryAbi::THUNK_REF_ARGC}): the box as a REF cell when asked, else the value
            $r = $this->f->newVreg();
            $refB = $this->f->newBlock();
            $valB = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->thunkRefRet], 0, true, '', 'ne', $refB->id, $valB->id));
            $this->start($refB);
            $rv = \Compile\Mir\NodeClone::node($v);
            $b = $rv instanceof Call ? $this->userCall($rv, true) : $this->invokeClosure($rv, true);
            $this->emit(new LirOp('mov', $r, [$this->boxPayload($b, MemoryAbi::CELL_TAG_REF)]));
            $this->br($join);
            $this->start($valB);
            $this->emit(new LirOp('mov', $r, [$this->cellReturn($n, $v)]));
            $this->br($join);
            $this->start($join);
            $this->cellMark($r);
            $this->retWord = $r;
            $dropped = true;
        } elseif ($k === 'c') {
            $r = $this->cellReturn($n, $v);
            $dropped = true;
        } elseif (self::kind($v->type) === 'c' || ($k === 'a' && self::kind($v->type) === 'o')) {
            // (an object into an array return, a hint the front end took from one declarer: boxed, php's TypeError)
            $r = $this->cellReturnTyped($n, $v, $this->fd->returnType);
            $dropped = true;
        } elseif ($k === 'f') {
            $r = $this->asF($v);
        } elseif ($k === 'a' && self::isNull($v)) {
            // `return null` from a `?array` function: the null buffer (ponytail: the empty array's word, `[] === null` ceiling)
            $r = $this->kInt(0);
        } elseif ($k === 'a' && self::kind($v->type) === 'a' && self::typedElems($this->fd->returnType)
            && self::cellsBelow($v->type, $this->fd->returnType)) {
            // an array of unknown / cell elements (at any level) out of a typed-element function (`/** @return Node[] */ … return $n->children();`
            // over overrides answering typed and cell-element arrays): converted to the declared class, a +1 of its own
            $a = $this->expr($v);
            $r = $this->typedConv($a, $this->fd->returnType, $this->convPre($this->fd->returnType, 'Return value'), $this->lit(' returned'));
            $this->checkExc($this->stmtLive);
            if ($this->freshArr($v)) {
                $this->arrRelease($a);
            }
            $this->holdForDrops($r, 'a');
            $this->retWord = $r;
            $this->ownDrops($n, '');
        } elseif ($k === 'a') {
            if (self::kind($v->type) !== 'a') {
                $this->rejectNode($v);
            }
            if (Ownership::erasedArrayReturn($this->fd) && \Compile\Mir\CondOwn::isConditional($v) && !$this->own->condOwnedTemp($v)) {
                // an erased-array return takes no +1 on a conditional (returnCondNormalized): every arm gives its own, also
                // when the arms' shapes differ (`$this->p ?? parent::get()`: a borrowed property, a fresh call)
                $this->own->normalizedConds[MirFixups::note($v)] = true;
            }
            $r = $this->expr($v);
            // a word of its own: a cast of a local is the local's vreg, which the drops below may clear
            $r = $this->retCopy($r);
            $moved = $n->ownMove && $v instanceof LoadLocal ? $v->name : '';
            $rk = $this->own->returnRetain($v, $this->fd->returnType, false, Ownership::erasedArrayReturn($this->fd), $moved !== '' && isset($this->ownLocals[$moved]));
            if ($v instanceof Cast && $this->freshArr($v)) {
                // `(array) f()`: the call's +1 passes through the cast to the caller
                $rk = Ownership::RET_NONE;
            } elseif ($rk === Ownership::RET_NONE && (self::heldOffsetRead($v) || ($v instanceof LoadLocal && $this->isRef($v->name)))) {
                // (a referenced local whose elements the front end left untyped: its box keeps a count, given back on the way out)
                $rk = Ownership::RET_TYPED;
            }
            if ($rk === Ownership::RET_TYPED || $rk === Ownership::RET_OBJ || $rk === Ownership::RET_ERASED) {
                $this->call(ArrayRuntime::RETAIN, [$r], '');
            } elseif ($rk !== Ownership::RET_NONE) {
                $this->reject('array return retain kind ' . (string)$rk, '');
            }
            $en = self::cellElems($this->fd->returnType) && self::enumElems($v->type) && $v->type->element !== null ? self::enumOf($v->type->element) : null;
            if ($en !== null) {
                // an enum array (ordinals under an INT hint) out of a cell-element return: the case singletons, or a caller
                // reads the ordinals as ints. The conversion consumes a count: a borrow takes one first
                if ($rk === Ownership::RET_NONE && !$this->freshArr($v) && !($moved !== '' && isset($this->ownLocals[$moved]))) {
                    $this->call(ArrayRuntime::RETAIN, [$r], '');
                }
                $this->usedEnums[$en->name] = true;
                $r = $this->call(ArrayRuntime::ENUM_CELLS, [$r, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
            } elseif (self::cellElems($this->fd->returnType) && $v->type->isArray() && !self::cellElems($v->type) && self::typedElems($v->type)) {
                // a typed buffer out of a cell-element return (`mixed[]` answering a `vec[int]` pack): its elements boxed,
                // separated first when shared — a caller reads the words as cells
                $c = $this->call(ArrayRuntime::COPY, [$r], 'a');
                if ($rk !== Ownership::RET_NONE || $this->freshArr($v) || ($moved !== '' && isset($this->ownLocals[$moved]))) {
                    // the source's count is ours (retained above, a fresh value, a moved local): the copy replaces it.
                    // A borrow (`return $o->typedProp` — `needsCellify` answers RET_NONE: the copy is the +1) is not
                    $this->arrRelease($r);
                }
                $go = $this->f->newBlock();
                $un = $this->f->newBlock();
                $box = $this->f->newBlock();
                $done = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$c], 0, true, '', 'eq', $done->id, $go->id));
                $this->start($go);
                $h = $this->aluK('andi', $this->ldw($c, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
                $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $un->id, $box->id));
                $this->start($un);
                // an unstamped buffer (a literal): its class is the static element type
                $this->stamp($c, self::hintOf($v->type->element ?? Type::cell()));
                $this->br($box);
                $this->start($box);
                $this->call(StdRuntime::CELLIFY, [$c], '');
                $this->br($done);
                $this->start($done);
                $r = $c;
            }
            $this->holdForDrops($r, 'a');
            $this->retWord = $r;
            $this->ownDrops($n, $moved);
        } elseif ($k === 'o') {
            $r = $this->argFor('o', $v);
            // a word of its own: a cast of a local is the local's vreg, which the drops below may clear
            $r = $this->retCopy($r);
            $moved = $n->ownMove && $v instanceof LoadLocal ? $v->name : '';
            $rk = $this->own->returnRetain($v, $this->fd->returnType, false, false, $moved !== '' && isset($this->ownLocals[$moved]));
            if ($v instanceof \Compile\Mir\Closure_) {
                // a closure literal is a fresh +1 (the shared rule reads it as a borrow)
                $rk = Ownership::RET_NONE;
            }
            if ($rk === Ownership::RET_TYPED || $rk === Ownership::RET_OBJ) {
                $this->call(ObjectRuntime::RETAIN, [$r], '');
            } elseif ($rk !== Ownership::RET_NONE) {
                $this->reject('object return retain kind ' . (string)$rk, '');
            }
            $this->holdForDrops($r, 'o');
            $this->retWord = $r;
            $this->ownDrops($n, $moved);
        } elseif ($k === 's' && $v->kind === Node::KIND_NULL_CONST) {
            // `return null` from a `?string` function: the readable null string
            $r = $this->nullStr();
            $this->holdForDrops($r, 's');
            $this->retWord = $r;
            $this->ownDrops($n, '');
        } elseif ($k === 's' && ($v->type->kind === Type::KIND_NULL || $v->type->kind === Type::KIND_VOID)) {
            // a null value with effects (a void call's): evaluated; a `?string` returns the null string, a `string` one
            // raises php's TypeError
            $this->expr($v);
            if (!$this->fd->returnNullHinted) {
                $this->raise('TypeError', $this->lit($this->fnDisplay($this->fd) . '(): Return value must be of type string, null returned'), false);
                $this->start($this->f->newBlock());
            }
            $r = $this->nullStr();
            $this->holdForDrops($r, 's');
            $this->retWord = $r;
            $this->ownDrops($n, '');
        } elseif ($k === 's') {
            if (self::kind($v->type) !== 's') {
                $this->rejectNode($v);
            }
            $r = $this->expr($v);
            // a word of its own: a cast of a local is the local's vreg, which the drops below may clear
            $r = $this->retCopy($r);
            $moved = $n->ownMove && $v instanceof LoadLocal ? $v->name : '';
            $rk = $this->own->returnRetain($v, $this->fd->returnType, false, false, $moved !== '' && isset($this->ownLocals[$moved]));
            if ($rk === Ownership::RET_TYPED || $rk === Ownership::RET_OBJ) {
                $this->call(Runtime::RETAIN, [$r], '');
            } elseif ($rk !== Ownership::RET_NONE) {
                $this->reject('string return retain kind ' . (string)$rk, '');
            }
            $this->holdForDrops($r, 's');
            $this->retWord = $r;
            $this->ownDrops($n, $moved);
        } else {
            $this->scalar($v);
            $r = $this->expr($v);
        }
        if ($k !== 's' && $k !== 'a' && $k !== 'o' && !$dropped) {
            $this->retWord = $k === 'f' ? -1 : $r;
            $this->ownDrops($n, '');
        }
        $this->releaseIterOwned();
        $this->refExit();
        $this->leaveArena();
        $this->emit(new LirOp('ret', -1, [$r]));
    }

    private function leaveArena(): void
    {
        if ($this->hasArena) {
            $this->call(Runtime::ARENA_LEAVE, [], '');
        }
    }

    /**
     * A return's exit after its value: the finally bodies it leaves, then its drops. A drop whose destructor
     * throws leaves through a pad dropping the ones after it (and the held return value); nothing after the
     * drops owes the return statement's own set. A local in {@see Return_::$ownArms} waits for the returned
     * word ({@see $retWord}): the first whose payload is that word moves to the caller, the others drop
     * (EmitLlvmModule::ownReturnIr).
     */
    private function ownDrops(Return_ $n, string $moved): void
    {
        $this->leaveFinallys(0, true);
        // a float return moves no local's word to the caller: every arm drops
        $arms = $this->retWord < 0 && self::kind($this->fd->returnType) === 'f' ? [] : $n->ownArms;
        if ($arms !== [] && $this->retWord < 0) {
            $this->reject('conditional return arms', '');
        }
        // a destructor run by a return's drops throws out of the frame, past its own trys (php's leave helper)
        $hl = $this->hLanding;
        $he = $this->hExc;
        $ho = $this->hLoops;
        $this->hLanding = [];
        $this->hExc = [];
        $this->hLoops = [];
        /** @var MemoryOp_[] $ds */
        $ds = [];
        foreach ($n->ownDrops as $d) {
            if (!($d->target instanceof LoadLocal && $d->target->name === $moved)) {
                $ds[] = $d;
            }
        }
        $vm = -1;
        $taken = -1;
        foreach ($ds as $i => $d) {
            /** @var array<string, MemoryOp_> $rest */
            $rest = [];
            foreach (\array_slice($ds, $i + 1) as $r) {
                $t = $r->target;
                if ($t instanceof LoadLocal) {
                    $rest[$t->name] = $r;
                }
            }
            $this->stmtLive = $rest;
            if (!($d->target instanceof LoadLocal) || !isset($arms[$d->target->name]) || $this->ownSlot($d) < 0) {
                $this->memoryOpNoZero($d);
                continue;
            }
            if ($vm < 0) {
                $vm = $this->aluK('andi', $this->retWord, MemoryAbi::CELL_PAYLOAD_MASK);
                $taken = $this->kInt(0);
            }
            $eq = $this->f->newVreg();
            $this->emit(new LirOp('cset', $eq, [$this->aluK('andi', $this->ownSlot($d), MemoryAbi::CELL_PAYLOAD_MASK), $vm], 0, false, '', 'eq'));
            $free = $this->f->newVreg();
            $this->emit(new LirOp('cset', $free, [$taken], 0, true, '', 'eq'));
            $first = $this->alu('and', $eq, $free);
            $drop = $this->f->newBlock();
            $keep = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$first], 0, true, '', 'ne', $keep->id, $drop->id));
            $this->start($drop);
            $this->memoryOpNoZero($d);
            $this->start($keep);
            $this->emit(new LirOp('orr', $taken, [$taken, $first]));
        }
        $this->stmtLive = [];
        $this->hLanding = $hl;
        $this->hExc = $he;
        $this->hLoops = $ho;
    }

    /** Hold an owned value (a return value, a store's new value) while drops run, when one may throw. */
    private function retCopy(int $r): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('mov', $d, [$r]));
        return $d;
    }

    private function holdForDrops(int $r, string $k): void
    {
        if ($this->rt !== null && $this->rt->dtorsThrow) {
            $this->pushTmp($r, $k);
        }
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
        $arena = new ArenaContext();
        $reset = $arena->canResetPerIteration($cond, $body, $step, $this->fd->body, $this->fd->isGenerator, $this->paramNames);
        if (!$reset && $arena->holdsArena($cond, $body, $step)) {
            $this->reject('arena allocation in a loop without a reset', '');
        }
        $cur = -1;
        $used = -1;
        if ($reset) {
            $cur = $this->call(Runtime::ARENA_CUR, [], 'i');
            $used = $this->call(Runtime::ARENA_USED, [], 'i');
        }
        if (!$bodyFirst) {
            $this->br($testB);
        }
        if ($step !== null) {
            $this->markSafeStep($cond, $step, $body);
        } elseif (!$bodyFirst) {
            $this->markSafeWhileStep($cond, $body);
        }
        $this->start($bodyB);
        if ($reset && $bodyFirst) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $cont->id;
        $this->pushLoop($cur, $used, -1);
        $this->stmt($body);
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        if ($stepB !== null && $step !== null) {
            $this->start($stepB);
            $this->stmt($step);
        }
        $this->start($testB);
        if ($reset && !$bodyFirst) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        if ($cond === null) {
            $this->br($bodyB);
        } else {
            $this->cond($cond, $bodyB, $exit);
        }
        $this->start($exit);
        if ($reset) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
    }

    /** @var array<int, true> `++` / `--` step nodes of a counting loop whose test bounds the counter: no overflow check */
    private array $safeSteps = [];

    /**
     * `for (...; $i < N; $i++)` (or `<=` a constant below PHP_INT_MAX, `$i > N; $i--`): when the body never stores
     * `$i`, the step cannot overflow (the test just held), so it stays a plain add.
     */
    private function markSafeStep(?Node $cond, ?Node $step, Node $body): void
    {
        if ($step instanceof Block && \count($step->stmts) === 1) {
            $step = $step->stmts[0];
        }
        if (!($step instanceof IncDec) || $step->type->kind !== Type::KIND_INT || !($cond instanceof Cmp)
            || !($cond->left instanceof LoadLocal) || $cond->left->name !== $step->name || $this->isRef($step->name)) {
            return;
        }
        $up = $step->op === '+';
        $ok = $up ? ($cond->op === '<' || ($cond->op === '<=' && $cond->right instanceof IntConst && $cond->right->value < \PHP_INT_MAX))
            : ($cond->op === '>' || ($cond->op === '>=' && $cond->right instanceof IntConst && $cond->right->value > \PHP_INT_MIN));
        if ($ok && !self::stores($body, $step->name)) {
            $this->safeSteps[MirFixups::note($step)] = true;
        }
    }

    /**
     * `while ($i < N) { …; $i = $i + 1; … }` (or `$i++` / `++$i` / `$i += 1`): the one top-level statement of the
     * body that stores int `$i` steps it by one and nothing else in the body stores it, so the step cannot overflow
     * (the test held and `$i` is unchanged since). The step's add stays plain, as {@see markSafeStep}'s.
     */
    private function markSafeWhileStep(?Node $cond, Node $body): void
    {
        if (!($cond instanceof Cmp) || $cond->op !== '<' || !($cond->left instanceof LoadLocal)
            || $cond->left->type->kind !== Type::KIND_INT || $this->isRef($cond->left->name)) {
            return;
        }
        $name = $cond->left->name;
        $stmts = $body instanceof Block ? $body->stmts : [$body];
        $mark = null;
        foreach ($stmts as $s) {
            $m = null;
            if ($s instanceof IncDec && $s->name === $name && $s->op === '+' && $s->type->kind === Type::KIND_INT) {
                $m = $s;
            } elseif ($s instanceof StoreLocal && $s->name === $name && $s->value instanceof Add && $s->value->type->kind === Type::KIND_INT) {
                [$l, $r] = [$s->value->left, $s->value->right];
                if ($l instanceof IntConst) {
                    [$l, $r] = [$r, $l];
                }
                if ($l instanceof LoadLocal && $l->name === $name && $r instanceof IntConst && $r->value === 1) {
                    $m = $s->value;
                }
            }
            if ($m !== null && $mark === null) {
                $mark = $m;
            } elseif (self::stores($s, $name)) {
                return;
            }
        }
        if ($mark !== null) {
            $this->safeSteps[MirFixups::note($mark)] = true;
        }
    }

    /** Does `$n` assign, step, unset or bind local `$name`? */
    private static function stores(Node $n, string $name): bool
    {
        if (($n instanceof StoreLocal || $n instanceof IncDec) && $n->name === $name) {
            return true;
        }
        if ($n instanceof Foreach_ && ($n->valueVar === $name || $n->keyVar === $name)) {
            return true;
        }
        if ($n instanceof \Compile\Mir\Unset_ || $n instanceof \Compile\Mir\RefAlias_ || $n instanceof \Compile\Mir\RefBind_
            || $n instanceof \Compile\Mir\RefAddr_ || $n instanceof \Compile\Mir\TryCatch_) {
            return true;
        }
        foreach ($n->children() as $c) {
            if (self::stores($c, $name)) {
                return true;
            }
        }
        return false;
    }

    private function echo(Node $e): void
    {
        if ($e instanceof StringConst) {
            if ($e->value !== '') {
                $this->call(Runtime::OUT_STR, [$this->lit($e->value)], '');
            }
            return;
        }
        if ($e instanceof BoolConst) {
            if ($e->value) {
                $this->call(Runtime::OUT_STR, [$this->lit('1')], '');
            }
            return;
        }
        $k = self::kind($e->type);
        if ($k === 's') {
            $v = $this->expr($e);
            $this->call(Runtime::OUT_STR, [$v], '');
            if ($this->freshStr($e)) {
                $this->release($v);
            }
            return;
        }
        if ($k === 'f') {
            $this->call(Runtime::OUT_FLOAT, [$this->expr($e)], '');
            return;
        }
        if ($k === 'c' || ($k === 'o' && $e->type->kind !== Type::KIND_UNION)) {
            $this->cellEcho($e);
            return;
        }
        if ($k === 'a') {
            $this->arrToStr($e);
            return;
        }
        $this->scalar($e);
        $v = $this->expr($e);
        if ($e->type->kind === Type::KIND_INT) {
            $this->call(Runtime::OUT_INT, [$v], '');
            return;
        }
        $yes = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $yes->id, $join->id));
        $this->start($yes);
        $this->call(Runtime::OUT_STR, [$this->lit('1')], '');
        $this->start($join);
    }

    // ── conditions: branch, never materialize ─────────────────────────

    /**
     * The value of a condition the backend itself decides: `__unsafe_checked()`, `__native_backend()`, and `!` / `&&` / `||` over
     * them; null for any other. The dead arm is not lowered: its calls would keep the trace protocol in a body that makes none
     * at run time ({@see traceExit}, {@see leafBody}), the ops of `Runtime\Unsafe` first of all.
     */
    private static function backendTruth(Node $n): ?bool
    {
        if ($n instanceof Call && \count($n->args) === 0) {
            if ($n->function === '__unsafe_checked') {
                return \Compile\Debug::$unsafeCheck || Program::$check;
            }
            return $n->function === '__native_backend' ? true : null;
        }
        if ($n instanceof Not_) {
            $v = self::backendTruth($n->operand);
            return $v === null ? null : !$v;
        }
        if ($n instanceof Ternary && $n->then !== null) {
            // `a && b` is `a ? b : false`, `a || b` is `a ? true : b`
            $c = self::backendTruth($n->cond);
            if ($c === null) {
                return null;
            }
            $arm = $c ? $n->then : $n->else_;
            return $arm instanceof BoolConst ? $arm->value : self::backendTruth($arm);
        }
        return null;
    }

    private function cond(Node $n, LirBlock $t, LirBlock $f): void
    {
        if ($n instanceof BoolConst) {
            $this->br($n->value ? $t : $f);
            return;
        }
        if ($n instanceof \Compile\Mir\NullConst) {
            // a null arm of a tested conditional (`if ($t?->m())`): false
            $this->br($f);
            return;
        }
        if (($n->type->kind === Type::KIND_VOID || $n->type->kind === Type::KIND_NULL) && !($n instanceof Ternary)) {
            // a void call tested (`$p instanceof R && $p->reset()`): run for its effects, its null is false
            $this->expr($n);
            $this->br($f);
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
        if ($n instanceof Ternary && $n->then !== null && $this->neverInstance($n->cond)) {
            // `$x instanceof Undeclared && rest`: the rest never runs
            $this->cond($n->else_, $t, $f);
            return;
        }
        if ($n instanceof Ternary) {
            if (self::kind($n->type) !== 'c' && self::kind($n->type) !== 's' && $n->type->kind !== Type::KIND_UNKNOWN) {
                // (a cell / string conditional: each arm tested by its own truthiness below)
                $this->scalar($n);
            }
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
        if ($n instanceof Throw_) {
            // `$c ? $x : throw …` tested: the arm never completes
            $this->throwStmt($n);
            $this->start($this->f->newBlock());
            $this->br($f);
            return;
        }
        $k = self::kind($n->type);
        if ($k === 'c') {
            $this->cellCond($n, $t, $f);
            return;
        }
        if ($n->type->kind === Type::KIND_VOID) {
            // a void call tested (an arm of `C::$m()`'s dispatch over every method): run it, null is false
            $this->stmt($n);
            $this->br($f);
            return;
        }
        if ($k === '' && $n instanceof LoadLocal && isset($this->localKind[$n->name])) {
            // a local the front end left untyped (only nulled and passed to a by-ref `?array` param) is tested as its class here
            $n = clone $n;
            $n->type = ['c' => Type::cell(), 'a' => Type::vec(Type::cell()), 's' => Type::string_(), 'i' => Type::int_(), 'f' => Type::float_()][$this->localKind[$n->name]] ?? Type::unknown();
            $k = self::kind($n->type);
            if ($k === 'c') {
                $this->cellCond($n, $t, $f);
                return;
            }
        }
        if ($k === '') {
            $this->rejectNode($n);
        }
        // a string: php's truthiness ("" and "0" are false, a null string too); an array: its live count (an
        // allocated buffer emptied by shift / unset is still a non-null word)
        $v = $k === 's' ? $this->numOf($n, 'b') : ($k === 'a' ? $this->arrTruth($n) : $this->expr($n));
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $t->id, $f->id));
    }

    private const CONDS = ['<' => 'lt', '<=' => 'le', '>' => 'gt', '>=' => 'ge', '==' => 'eq', '===' => 'eq', '!=' => 'ne', '<>' => 'ne', '!==' => 'ne'];
    /** Float conditions false on NaN (unordered sets C and V), but `!=`. */
    private const FCONDS = ['<' => 'mi', '<=' => 'ls', '>' => 'gt', '>=' => 'ge', '==' => 'eq', '===' => 'eq', '!=' => 'ne', '<>' => 'ne', '!==' => 'ne'];
    private const SWAPPED = ['lt' => 'gt', 'le' => 'ge', 'gt' => 'lt', 'ge' => 'le', 'eq' => 'eq', 'ne' => 'ne'];

    /** `$dst` === '' → fused cbr to t1/t2; else a cset into a fresh vreg (returned). */
    private function cmp(Cmp $n, string $dst, int $t1, int $t2): int
    {
        $lk = self::kind($n->left->type);
        $rk = self::kind($n->right->type);
        if ((self::isNull($n->right) && $lk === 'i' && $n->left->type->class === 'Ffi\\Ptr') || (self::isNull($n->left) && $rk === 'i' && $n->right->type->class === 'Ffi\\Ptr')) {
            // an `Ffi\Ptr` is an address natively: null is address 0 (the LLVM path's `icmp eq ptr, null`)
            $p = self::isNull($n->right) ? $n->left : $n->right;
            $n = new Cmp($p, new IntConst(0, $p->type), $n->op);
            $lk = $rk = 'i';
        }
        if (($n->op === '===' || $n->op === '!==') && ((self::isNull($n->right) && $n->left instanceof LoadLocal && $n->left->type->class !== 'Ffi\\Ptr'
            && \in_array($n->left->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL], true))
            || (self::isNull($n->left) && $n->right instanceof LoadLocal && $n->right->type->class !== 'Ffi\\Ptr'
            && \in_array($n->right->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL], true)))) {
            // a local the front end typed int / float / bool against null (a nullable one is a cell): never identical
            $same = $n->op === '!==';
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, [$this->kInt($same ? 1 : 0)], 0, true, '', 'ne', $t1, $t2));
                return -1;
            }
            return $this->kInt($same ? 1 : 0);
        }
        if (($n->op === '===' || $n->op === '!==') && (($n->left->type->kind === Type::KIND_VOID && $n->right instanceof BoolConst) || ($n->right->type->kind === Type::KIND_VOID && $n->left instanceof BoolConst))) {
            // a void call's null against true / false (`$conn->commit() === false`): evaluated for its effects, never identical
            $this->stmt($n->left->type->kind === Type::KIND_VOID ? $n->left : $n->right);
            $same = $n->op === '!==';
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, [$this->kInt($same ? 1 : 0)], 0, true, '', 'ne', $t1, $t2));
                return -1;
            }
            return $this->kInt($same ? 1 : 0);
        }
        if (($n->op === '===' || $n->op === '!==') && (($n->right instanceof BoolConst && $n->left instanceof LoadLocal
            && \in_array($n->left->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_ARRAY], true))
            || ($n->left instanceof BoolConst && $n->right instanceof LoadLocal
            && \in_array($n->right->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_ARRAY], true)))) {
            // a local the front end typed int / float / string / array against true / false (`$n === false` after a
            // call narrowed to int): never identical
            $same = $n->op === '!==';
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, [$this->kInt($same ? 1 : 0)], 0, true, '', 'ne', $t1, $t2));
                return -1;
            }
            return $this->kInt($same ? 1 : 0);
        }
        if (($n->op === '===' || $n->op === '!==') && (($lk === 'a' && self::isNull($n->right)) || ($rk === 'a' && self::isNull($n->left)))) {
            // an array-typed value against null (a `?array` parameter, `stream_select`'s sets): null reaches an array
            // slot as the null buffer, the empty array's word. ponytail: `[] === null` is true here; a nullable array
            // representation distinct from `[]` lifts it
            $p = self::isNull($n->right) ? $n->left : $n->right;
            $a = $this->expr($p);
            $this->holdFreshArr($p, $a);
            $cond = $n->op === '===' ? 'eq' : 'ne';
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', $cond, $t1, $t2));
                return -1;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$a], 0, true, '', $cond));
            return $d;
        }
        if (self::numCmpNode($n)) {
            return $this->numCmp($n, $dst, $t1, $t2);
        }
        if ($lk === 'c' || $rk === 'c' || ($n->left->type->kind === Type::KIND_NULL && $n->right->type->kind === Type::KIND_NULL)) {
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if (($n->op === '===' || $n->op === '!==') && (($lk === 's' && ($rk === 'i' || $rk === 'f' || ($rk === 's' && !self::strLitSide($n)))) || ($rk === 's' && ($lk === 'i' || $lk === 'f'))) && !self::isNull($n->left) && !self::isNull($n->right)) {
            return $this->strictStrCmp($n, $dst, $t1, $t2);
        }
        if (($lk === 'o' && $rk === 's') || ($lk === 's' && $rk === 'o') || ($lk === 's' && $rk === 's')) {
            // an object against a string: php's `__toString` cast, in the cell helpers
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if (\in_array($n->op, ['==', '!=', '<>', '===', '!=='], true) && (($lk === 'o' && $rk === 'a') || ($lk === 'a' && $rk === 'o'))) {
            // an object against an array: never equal, in the cell helpers
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if ($lk === 'o' || $rk === 'o') {
            return $this->objCmp($n, $dst, $t1, $t2);
        }
        if ($lk === 'a' && $rk === 'a') {
            return $this->arrayCmp($n, $dst, $t1, $t2);
        }
        if (isset(self::CONDS[$n->op]) && (($lk === 'a' && \in_array($rk, ['s', 'i', 'f'], true)) || ($rk === 'a' && \in_array($lk, ['s', 'i', 'f'], true)))) {
            // an array against a scalar: php's juggling (bool / null compare as bools, else the array is greater)
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if (($lk === 's' || $rk === 's') && ($lk === 's' || $lk === 'i' || $lk === 'f' || self::isNull($n->left))
            && ($rk === 's' || $rk === 'i' || $rk === 'f' || self::isNull($n->right))) {
            // php 8's string comparisons (numeric strings numerically, else bytewise) are the cell helpers'
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if (isset(self::CONDS[$n->op]) && ((self::isNull($n->left) && ($rk === 'i' || $rk === 'f' || $rk === 'a')) || (self::isNull($n->right) && ($lk === 'i' || $lk === 'f' || $lk === 'a')))) {
            // null against a number / bool / array: php's juggling in the cell helpers
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        if ($lk === 's' || $rk === 's' || $lk === '' || $rk === '' || !isset(self::CONDS[$n->op])) {
            $this->reject('cmp ' . $n->op, $n->left->type->toString() . ', ' . $n->right->type->toString());
        }
        if ($lk === 'f' || $rk === 'f') {
            if ((($n->op === '===' || $n->op === '!==') && $lk !== $rk) || $n->left->type->kind === Type::KIND_BOOL || $n->right->type->kind === Type::KIND_BOOL) {
                // an int against a float: never identical (the cell helpers compare kinds first); a bool beside a float
                // compares as two bools
                return $this->cellCmp($n, $dst, $t1, $t2);
            }
            /** @var int[] $srcs */
            $srcs = [$this->asF($n->left), $this->asF($n->right)];
            $cond = self::FCONDS[$n->op];
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, $srcs, 0, false, '', $cond, $t1, $t2));
                return -1;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, $srcs, 0, false, '', $cond));
            return $d;
        }
        $ptrInt = ($n->left->type->class === 'Ffi\\Ptr' && $n->right->type->kind === Type::KIND_INT) || ($n->right->type->class === 'Ffi\\Ptr' && $n->left->type->kind === Type::KIND_INT);
        if ($n->left->type->kind !== $n->right->type->kind && !$ptrInt) {
            // (an `Ffi\Ptr` against an int compares the address, as the LLVM path's `ptrtoint`: `fgets(…) === 0`)
            // int / bool / null of different kinds: php's juggling (bool and null compare as bools) in the cell helpers
            return $this->cellCmp($n, $dst, $t1, $t2);
        }
        $cond = self::CONDS[$n->op];
        $le = self::enumOf($n->left->type);
        $re = self::enumOf($n->right->type);
        if ($le !== null && $re !== null && $le !== $re && \in_array($n->op, ['==', '===', '!=', '!==', '<>'], true)) {
            // cases of two enums share ordinals natively: never the same case
            $this->expr($n->left);
            $this->expr($n->right);
            $v = $this->kInt($n->op === '==' || $n->op === '===' ? 0 : 1);
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $t1, $t2));
                return -1;
            }
            return $v;
        }
        if (\in_array($n->op, ['<', '<=', '>', '>='], true) && $le !== null && $re !== null) {
            // enum cases are uncomparable: `<` / `>` never hold, `<=` / `>=` only for the same case (php's enum handler)
            $a = $this->expr($n->left);
            $b = $this->expr($n->right);
            /** @var int[] $srcs */
            $srcs = $n->op === '<' || $n->op === '>' ? [$a, $a] : [$a, $b];
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, $srcs, 0, false, '', $n->op === '<' || $n->op === '>' ? 'ne' : 'eq', $t1, $t2));
                return -1;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, $srcs, 0, false, '', $n->op === '<' || $n->op === '>' ? 'ne' : 'eq'));
            return $d;
        }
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
            $this->enumTouch($right);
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

    /** A side of `$n` is a string literal (the string `===` fast path, {@see cellCmp}). */
    private static function strLitSide(Cmp $n): bool
    {
        return self::under($n->left) instanceof StringConst || self::under($n->right) instanceof StringConst;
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

    /** `$n` as a float vreg: an int / bool operand converts (scvtf), as MIR's mixed arithmetic does. */
    private function asF(Node $n): int
    {
        $k = self::kind($n->type);
        if ($k === 'f') {
            return $this->expr($n);
        }
        if ($n instanceof Throw_) {
            // a raising arm of a float conditional (the dispatch chain of a dynamic call ends in php's Error)
            $this->throwStmt($n);
            $this->start($this->f->newBlock());
            return $this->fconst(0.0);
        }
        if ($n->type->isNumUnion()) {
            // an int|float read as a double: its arms converted (LowerNum)
            return $this->numFloat($this->numArms($n));
        }
        if ($k !== 'i') {
            $this->rejectNode($n);
        }
        if ($n instanceof IntConst) {
            return $this->fconst((float)$n->value);
        }
        if (($n instanceof Add || $n instanceof Sub || $n instanceof Mul) && $n->type->kind === Type::KIND_INT) {
            return $this->floatSink($n);
        }
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('i2f', $d, [$this->expr($n)]));
        return $d;
    }

    /**
     * An int `+ - *` consumed as a float (`EmitLlvmExpr::emitNodeFloatSink`): php promotes an overflow to float
     * instead of throwing, so the cold arm recomputes in double and the plain arm is the exact int as a double.
     */
    private function floatSink(Node $n): int
    {
        $this->scalar($n->left);
        $this->scalar($n->right);
        $a = $this->expr($n->left);
        $b = $this->expr($n->right);
        $op = $n instanceof Add ? 'add' : ($n instanceof Sub ? 'sub' : 'mul');
        $d = $this->f->newFvreg();
        $v = $this->f->newVreg();
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('ovf', $v, [$a, $b], 0, false, $op, '', $bad->id, $ok->id));
        $this->start($ok);
        $this->emit(new LirOp('i2f', $d, [$v]));
        $saved = $this->enterCold($bad);
        $fa = $this->f->newFvreg();
        $fb = $this->f->newFvreg();
        $this->emit(new LirOp('i2f', $fa, [$a]));
        $this->emit(new LirOp('i2f', $fb, [$b]));
        $this->emit(new LirOp('f' . $op, $d, [$fa, $fb]));
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        return $d;
    }

    /**
     * `a op b` over ints with php's overflow answered as the LLVM path does: ArithmeticError `Integer overflow`
     * (`emitCheckedInt`). `adds` / `subs` + b.vs, mul by `smulh`; the raise block is cold.
     */
    private function checkedInt(string $op, int $a, int $b): int
    {
        $d = $this->f->newVreg();
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('ovf', $d, [$a, $b], 0, false, $op, '', $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $this->raise('ArithmeticError', $this->lit('Integer overflow'), false);
        $this->cur = $saved;
        $this->start($ok);
        return $d;
    }

    private function fconst(float $v): int
    {
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('fconst', $d, [], \__float_bits($v)));
        return $d;
    }

    private static function nonZero(Node $n): bool
    {
        return ($n instanceof FloatConst && $n->value != 0.0) || ($n instanceof IntConst && $n->value !== 0);
    }

    /** Lowering recursion depth of {@see expr} (a guard: a deep expression is refused before the stack ends). */
    private int $exprDepth = 0;
    private const EXPR_DEPTH = 400;

    private function expr(Node $n): int
    {
        if (++$this->exprDepth > self::EXPR_DEPTH) {
            // a refusal, not a stack overflow that kills the compiler (a lowering worker) without a word
            $this->reject('expression nested deeper than ' . (string)self::EXPR_DEPTH . ' levels', $n->kind);
        }
        // (a refusal leaves it high: {@see lowerFunction} starts each body at 0)
        $kk = self::$attr ? $this->attrKey($n) : '';
        $a0 = self::$attr ? $this->attrEnter($kk) : [0, 0];
        if ($n->line <= 0 || $n->line === $this->curLine) {
            $r = $this->exprOf($n);
        } else {
            $saved = $this->curLine;
            $this->curLine = $n->line;
            $r = $this->exprOf($n);
            $this->curLine = $saved;
        }
        if (self::$attr) {
            $this->attrLeave($a0, $kk, $n->line);
        }
        $this->exprDepth--;
        foreach (self::consumedOperands($n) as $op) {
            $this->consumedSpillDrop($op);
        }
        return $r;
    }

    /** Does `$n` read local `$name`? */
    private static function readsLocal(?Node $n, string $name): bool
    {
        if ($n === null) {
            return false;
        }
        if ($n instanceof LoadLocal && $n->name === $name) {
            return true;
        }
        foreach ($n->children() as $c) {
            if ($c !== null && self::readsLocal($c, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The operands a scalar consumer reads and drops, where a fresh one was spilled into a hidden local
     * ({@see \Compile\Mir\Passes\SpillFreshBases::rewriteConsumed}): `(bool)`, `!`, a comparison, `instanceof`, a
     * one-argument call answering bool (EmitLlvm's `consumedOperands`).
     * @return Node[]
     */
    private static function consumedOperands(Node $n): array
    {
        if ($n instanceof Cast) {
            return $n->target === 'bool' ? [$n->operand] : [];
        }
        if ($n instanceof Not_ || $n instanceof Instanceof_) {
            return [$n->operand];
        }
        if ($n instanceof Cmp || $n instanceof \Compile\Mir\Spaceship) {
            return [$n->left, $n->right];
        }
        if ($n instanceof Call && $n->type->kind === Type::KIND_BOOL && \count($n->args) === 1) {
            return [$n->args[0]];
        }
        return [];
    }

    /**
     * php frees a consumed temporary as soon as the consumer has answered, not at the statement end:
     * `var_dump((bool)f(), new C)` hands the second object the first one's handle. The spill's slot is released and
     * zeroed, so the statement's own drop finds nothing (EmitLlvm's `consumedSpillDrop`).
     */
    private function consumedSpillDrop(Node $op): void
    {
        if (!($op instanceof StoreLocal) || !\str_starts_with($op->name, '__fb_') || $this->isRef($op->name)) {
            return;
        }
        $own = $this->ownLocalOps[$op->name] ?? null;
        if ($own === null || $own->flavor === '') {
            return;
        }
        $this->memoryOp(new MemoryOp_('drop', $own->flavor, $own->target, Type::void()));
    }

    private function exprOf(Node $n): int
    {
        if ($n instanceof IntConst || $n instanceof BoolConst) {
            $this->enumTouch($n);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('const', $d, [], self::constOf($n)));
            return $d;
        }
        if ($n instanceof FloatConst) {
            return $this->fconst($n->value);
        }
        if ($n instanceof StringConst) {
            return $this->lit($n->value);
        }
        if ($n instanceof \Compile\Mir\Yield_) {
            return $this->genYield($n);
        }
        if ($n instanceof LoadLocal && ($this->localKind[$n->name] ?? '') === 'n') {
            // an unboxed int|float local read where a cell is wanted (LowerNum)
            return $this->numBox($this->numArms($n));
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name) && $this->localKind[$n->name] === 'c'
            && (self::kind($n->type) === 'i' || self::kind($n->type) === 'f') && $n->type->kind !== Type::KIND_BOOL) {
            // a scalar read of a cell reference: php's int / float of what the slot holds now
            $f = self::kind($n->type) === 'f';
            return $this->call($f ? CellRuntime::TO_FLOAT : CellRuntime::TO_INT, [$this->refLoad($n->name)], $f ? 'f' : 'i');
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name) && $this->localKind[$n->name] === 'c' && !isset($this->rp->byRefParam[$n->name])
            && ($this->rp->trefType[$n->name] ?? null) !== null && self::kind($n->type) !== 'c' && self::kind($n->type) === self::kind($this->rp->trefType[$n->name])
            && ($n->type->kind === Type::KIND_BOOL) === ($this->rp->trefType[$n->name]->kind === Type::KIND_BOOL)) {
            // bound only to typed properties of this class: their type sources keep the value of it (§10)
            return $this->trefRead($n->type, $this->refLoad($n->name));
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name) && self::kind($n->type) === 'c'
            && ($this->localKind[$n->name] === 'i' || $this->localKind[$n->name] === 'f')) {
            // a scalar reference read as a cell (an argument of a dynamic call that may bind it by reference): boxed
            $v = $this->refLoad($n->name);
            if ($this->localKind[$n->name] === 'f') {
                return $this->boxFloat($v);
            }
            foreach ($this->fd->params as $p) {
                if ($p->name === $n->name && $p->type->kind === Type::KIND_BOOL) {
                    return $this->boxPayload($v, MemoryAbi::CELL_TAG_BOOL);
                }
            }
            return $this->boxInt($v);
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name) && self::kind($n->type) === 'c'
            && \in_array($this->localKind[$n->name], ['s', 'a', 'o'], true)) {
            // a string / array / object reference read as a cell (a `holds` param handed to a dynamic call): its
            // payload boxed, borrowed like the read
            $bt = $this->rp->binding[$n->name] ?? null;
            foreach ($this->fd->params as $p) {
                if ($p->name === $n->name) {
                    $bt = $p->type;
                }
            }
            if ($bt === null || self::kind($bt) !== $this->localKind[$n->name]) {
                // (no binding type of that class recorded: a foreach value a by-ref dynamic target may bind) its class's
                // own box, null kept null
                $bt = ['s' => Type::string_(), 'a' => Type::vec(Type::cell()), 'o' => Type::obj('stdClass')][$this->localKind[$n->name]];
            }
            $boxed = $this->boxTyped($this->refLoad($n->name), $bt);
            if ($boxed !== null) {
                return $boxed[0];
            }
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name) && $this->localKind[$n->name] === 'c' && self::enumOf($n->type) === null
            && $n->type->class !== 'Ffi\\Ptr' && \in_array(self::kind($n->type), ['i', 'f', 'o', 'a', 's'], true)) {
            // a cell reference the front end narrowed at this read (a by-ref out param, `while (($r = f($st)) > 0)`):
            // php's int / float of the cell, a pointer payload borrowed — as a cell local's read below
            $k = self::kind($n->type);
            $c = $this->refLoad($n->name);
            if ($k === 'i' || $k === 'f') {
                return $this->call($k === 'f' ? CellRuntime::TO_FLOAT : CellRuntime::TO_INT, [$c], $k);
            }
            return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if ($n instanceof LoadLocal && $this->isRef($n->name)) {
            if (self::kind($n->type) !== $this->localKind[$n->name]) {
                $this->reject('read of $' . $n->name, $n->type->toString());
            }
            return $this->refLoad($n->name);
        }
        if ($n instanceof LoadLocal && isset($this->locals[$n->name]) && ($this->localKind[$n->name] ?? '') === 'c'
            && self::enumOf($n->type) !== null) {
            // a cell local narrowed to an enum: the ordinal of the case singleton it points at
            return $this->enumOrdinal($this->aluK('andi', $this->locals[$n->name], MemoryAbi::CELL_PAYLOAD_MASK));
        }
        if ($n instanceof LoadLocal && isset($this->locals[$n->name]) && ($this->localKind[$n->name] ?? '') === 'c'
            && \in_array(self::kind($n->type), ['o', 'a', 's'], true) && $n->type->class !== 'Ffi\\Ptr') {
            // a cell local the front end narrowed (`instanceof`, `is_array`, `is_string`) at this read: its
            // pointer payload, borrowed
            return $this->aluK('andi', $this->locals[$n->name], MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if ($n instanceof LoadLocal && isset($this->locals[$n->name]) && ($this->localKind[$n->name] ?? '') === 'c'
            && (self::kind($n->type) === 'i' || self::kind($n->type) === 'f')) {
            // a scalar read of a cell local (see scan): php's int / float of the cell it holds
            $f = self::kind($n->type) === 'f';
            return $this->call($f ? CellRuntime::TO_FLOAT : CellRuntime::TO_INT, [$this->locals[$n->name]], $f ? 'f' : 'i');
        }
        if ($n instanceof LoadLocal) {
            if (!isset($this->locals[$n->name]) && self::kind($n->type) !== '' && self::kind($n->type) === ($this->localKind[$n->name] ?? '')) {
                // a loop body lowered before the condition that stores the local (`while (($r = f()) > 0) { … $r … }`)
                $this->local($n->name);
            }
            if (isset($this->locals[$n->name]) && (self::kind($n->type) === 'o' || isset(self::$closureNarrowed[\spl_object_id($n)])) && \in_array($this->localKind[$n->name] ?? '', ['s', 'i', 'f', 'a'], true)) {
                // a scalar / array local the front end narrowed to an object (`$rule instanceof \Transliterator` over a
                // string: symfony AbstractUnicodeString::ascii): the branch never runs
                $this->emit(new LirOp('trap'));
                $this->start($this->f->newBlock());
                return $this->kInt(0);
            }
            if (!isset($this->locals[$n->name]) || self::kind($n->type) !== ($this->localKind[$n->name] ?? '')) {
                $this->reject('read of $' . $n->name, $n->type->toString());
            }
            if ($n->ownShare !== null && $this->ownSlot($n->ownShare) >= 0) {
                $this->ownCall($this->ownHelper($n->ownShare), $this->locals[$n->name]);
            }
            return $this->locals[$n->name];
        }
        if ($n instanceof StoreLocal && ($this->localKind[$n->name] ?? '') === 'n') {
            return $this->numStore($n);
        }
        if ($n instanceof StoreLocal) {
            return $this->store($n);
        }
        if ($n instanceof ArrayLit) {
            return $this->arrayLit($n);
        }
        if ($n instanceof ArrayAccess_ && self::kind($n->array->type) === 's') {
            return $this->strAt($n);
        }
        if ($n instanceof ArrayAccess_) {
            return $this->arrayGet($n);
        }
        if ($n instanceof StoreElement && self::kind($n->array->type) === 's') {
            return $this->strSet($n);
        }
        if ($n instanceof StoreElement) {
            return $this->storeElement($n);
        }
        if ($n instanceof Isset_ || $n instanceof NullCoalesce_) {
            $mark = \count($this->tmpV);
            $held = $this->keysFirst($n);
            if ($held !== []) {
                $r = $this->expr($n);
                $this->keysDone($held, $mark);
                return $r;
            }
            return $n instanceof Isset_ ? $this->issetExpr($n) : $this->coalesce($n);
        }
        if ($n instanceof \Compile\Mir\ClassName_ && \in_array(self::kind($n->operand->type), ['o', 'c'], true)) {
            // `$o::class` on an object (php 8): its class name, get_class's
            $gc = new \Compile\Mir\Call('get_class', [$n->operand], Type::string_());
            $gc->line = $n->line;
            return $this->expr($gc);
        }
        if ($n instanceof Concat) {
            return $this->concat($n);
        }
        if ($n instanceof Add && $n->type->isArray()) {
            return $this->arrayUnion($n);
        }
        if ($n instanceof \Compile\Mir\CaughtValue_) {
            if ($this->caught < 0) {
                $this->rejectNode($n);
            }
            return $this->caught;
        }
        if ($n instanceof Throw_) {
            $this->throwStmt($n);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if ($n instanceof \Compile\Mir\Match_) {
            return $this->matchExpr($n);
        }
        if ($n instanceof NewObj) {
            return $this->newObj($n);
        }
        if ($n instanceof \Compile\Mir\NewDynObj) {
            return $this->newDyn($n);
        }
        if ($n instanceof \Compile\Mir\Clone_) {
            return $this->cloneExpr($n);
        }
        if ($n instanceof \Compile\Mir\Closure_) {
            return $this->closureNew($n);
        }
        if ($n instanceof \Compile\Mir\Invoke_ && Type::isClosureLike($n->callee->type) && self::kind($n->callee->type) === 'o') {
            return $this->invokeClosure($n);
        }
        if ($n instanceof \Compile\Mir\Invoke_ && \in_array(self::kind($n->callee->type), ['c', 's', 'a'], true)) {
            return $this->invokeDyn($n);
        }
        if ($n instanceof \Compile\Mir\Invoke_ && self::kind($n->callee->type) === 'o') {
            return $this->invokeObj($n);
        }
        if ($n instanceof PropertyAccess_) {
            return $this->propertyAccess($n);
        }
        if ($n instanceof StoreProperty) {
            return $this->storeProperty($n);
        }
        if ($n instanceof \Compile\Mir\DynProp_) {
            return $this->dynPropRead($n);
        }
        if ($n instanceof \Compile\Mir\StoreDynProp_) {
            return $this->dynPropStore($n);
        }
        if (($n instanceof MethodCall_ || $n instanceof StaticCall_) && $this->isClosureBind($n)) {
            return $this->closureBind($n);
        }
        if (($n instanceof MethodCall_ || $n instanceof StaticCall_) && self::hasSpread($n->args)) {
            $this->spreadByRef($this->refTargets($n));
        }
        if ($n instanceof MethodCall_ && self::hasSpread($n->args)) {
            return $this->spreadMethod($n->object, $n->method, $n->args, $n->type, $n->line, $n->ownLive);
        }
        if ($n instanceof MethodCall_) {
            $this->callDiag($n, false);
            return $this->methodCall($n);
        }
        if ($n instanceof StaticCall_ && self::hasSpread($n->args) && $this->ct->has($n->class) && $n->args[0] instanceof LoadLocal && $n->args[0]->name === 'this'
            && isset($this->locals['this']) && $this->ct->methodFn($n->class, $n->method) !== '' && self::takesThis($this->callee($this->ct->methodFn($n->class, $n->method)))) {
            // `parent::m(...$args)` / `self::m(...$args)` of an instance method: the method of THAT class on `$this` (php's `[$this, 'P::m']`), not the override
            // ponytail: runs P's own thunk, so `static::class` inside it reads P, not the called class (the direct call runs the lsb copy)
            return $this->spreadMethod($n->args[0], \ltrim($this->ct->classes[$n->class]->display(), '\\') . '::' . $n->method, \array_slice($n->args, 1), $n->type, $n->line, $n->ownLive);
        }
        if ($n instanceof StaticCall_ && self::hasSpread($n->args) && $this->ct->has($n->class)) {
            // (the called class, when it inherits this very body: `static::` in it reads that)
            $to = $this->ct->has($n->staticClass) && $this->ct->resolve($n->staticClass, $n->method) === $this->ct->resolve($n->class, $n->method) ? $n->staticClass : $n->class;
            $cls = new \Compile\Mir\StringConst(\ltrim($this->ct->classes[$to]->display(), '\\'), Type::string_());
            return $this->spreadMethod($cls, $n->method, $n->args, $n->type, $n->line, $n->ownLive);
        }
        if ($n instanceof StaticCall_) {
            $this->callDiag($n, false);
            return $this->staticCall($n);
        }
        if ($n instanceof Instanceof_) {
            $op = $n->operand;
            if (self::kind($op->type) === 'c' && !($op instanceof LoadLocal && ($this->localKind[$op->name] ?? '') === 'o')) {
                return $this->instanceOfCell($n);
            }
            return $this->instanceOf($n);
        }
        if ($n instanceof \Compile\Mir\StaticProp_) {
            return $this->staticProp($n);
        }
        if ($n instanceof \Compile\Mir\StoreStaticProp_) {
            return $this->storeStaticProp($n);
        }
        $cr = $this->cellExpr($n);
        if ($cr >= 0) {
            return $cr;
        }
        $fk = self::kind($n->type);
        if (($n instanceof Add || $n instanceof Sub || $n instanceof Mul || $n instanceof Div) && $fk === 'f') {
            $op = $n instanceof Add ? 'fadd' : ($n instanceof Sub ? 'fsub' : ($n instanceof Mul ? 'fmul' : 'fdiv'));
            $a = $this->asF($n->left);
            $b = $this->asF($n->right);
            if ($op === 'fdiv' && !self::nonZero($n->right)) {
                $this->raiseIf('eq', $b, 0, true, 'DivisionByZeroError', 'Division by zero');
            }
            $d = $this->f->newFvreg();
            $this->emit(new LirOp($op, $d, [$a, $b], $op === 'fdiv' ? 1 : 0));
            return $d;
        }
        if ($n instanceof Neg && $fk === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('fneg', $d, [$this->asF($n->operand)]));
            return $d;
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
                if (isset($this->safeSteps[\spl_object_id($n)])) {
                    return $this->aluK('addi', $a, $right->value);
                }
                return $this->checkedInt($isAdd ? 'add' : 'sub', $a, $this->kInt($right->value));
            }
            $a = $this->expr($left);
            return $this->checkedInt($isAdd ? 'add' : 'sub', $a, $this->expr($right));
        }
        if ($n instanceof Mul || $n instanceof Div || $n instanceof Mod) {
            $this->int($n);
            if (!($n instanceof Mod)) {
                $this->scalar($n->left);
                $this->scalar($n->right);
            }
            if ($n instanceof Mul) {
                $a = $this->expr($n->left);
                return $this->checkedInt('mul', $a, $this->expr($n->right));
            }
            if ($n instanceof Div) {
                return $this->intDiv($n->left, $n->right);
            }
            // php's `%` takes the int of a float / cell operand (`ceil($x) % $n`: symfony AbstractUnicodeString::pad)
            $a = $this->intOperand($n->left);
            $b = $this->intOperand($n->right);
            $r = $n->right;
            if (!($r instanceof IntConst) || $r->value === 0) {
                $this->raiseIf('eq', $b, 0, true, 'DivisionByZeroError', 'Modulo by zero');
            }
            // A divisor of -1 needs no guard: arm64 `sdiv` does not trap and `msub` then answers 0.
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mod', $d, [$a, $b], 1));
            return $d;
        }
        if (($n instanceof BitOp || $n instanceof BitNot_) && $n->type->kind === Type::KIND_STRING) {
            return $this->strBitop($n);
        }
        if ($n instanceof BitNot_ && $n->type->kind === Type::KIND_CELL && isset($this->callees['__nat_cell_bitnot'])) {
            $c = new Call('__nat_cell_bitnot', [$n->operand], Type::cell());
            $c->line = $n->line;
            return $this->userCall($c);
        }
        if ($n instanceof BitOp && $n->type->kind === Type::KIND_CELL && \in_array($n->op, ['and', 'or', 'xor'], true) && isset($this->callees[Routes::CELL_BITOP])) {
            // over mixed values: byte-wise for two strings, else over ints (prelude/native/strings.php)
            $c = new Call(Routes::CELL_BITOP, [$n->left, $n->right, new IntConst(['and' => 0, 'or' => 1, 'xor' => 2][$n->op], Type::int_())], Type::cell());
            $c->line = $n->line;
            return $this->userCall($c);
        }
        if ($n instanceof BitOp) {
            $this->int($n);
            if ($n->op === 'shl' || $n->op === 'shr') {
                $a = $this->intOperand($n->left);
                $b = $this->intOperand($n->right);
                $r = $n->right;
                $safe = $r instanceof IntConst && $r->value >= 0 && $r->value <= 63;
                if (!$safe && (!($r instanceof IntConst) || $r->value < 0)) {
                    $this->raiseIf('lt', $b, 0, true, 'ArithmeticError', 'Bit shift by negative number');
                }
                $d = $this->f->newVreg();
                $this->emit(new LirOp($n->op === 'shl' ? 'shl' : 'sar', $d, [$a, $b], $safe ? 1 : 2));
                return $d;
            }
            $ops = ['and' => 'and', 'or' => 'orr', 'xor' => 'eor'];
            if (!isset($ops[$n->op])) {
                $this->reject('bitop ' . $n->op, '');
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp($ops[$n->op], $d, [$this->intOperand($n->left), $this->intOperand($n->right)]));
            return $d;
        }
        if ($n instanceof Neg || $n instanceof BitNot_) {
            $this->int($n);
            if ($n instanceof Neg) {
                // an int-typed negation of a cell (`-$c` over a ?int the guard proved set): its int
                $a = $this->intOperand($n->operand);
            } elseif (self::kind($n->operand->type) === 'c') {
                // `~$c` over a ?int the guard proved set: an int cell, else php's TypeError
                $c = $this->cellOf($n->operand);
                $a = $this->unboxTo(Type::int_(), $c, 'Cannot perform bitwise not on a value other than int', ' given');
                if ($this->cellOwned($n->operand)) {
                    $this->cellDrop($c);
                }
            } else {
                // (a float operand: php's float → int, {@see intOperand})
                $a = $this->intOperand($n->operand);
            }
            if ($n instanceof Neg) {
                return $this->checkedInt('sub', $this->kInt(0), $a);
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('bnot', $d, [$a]));
            return $d;
        }
        if ($n instanceof Not_ && \in_array(self::kind($n->operand->type), ['s', 'c', 'o'], true)) {
            // php's truthiness of a string / mixed operand, negated
            $d = $this->f->newVreg();
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->cond($n->operand, $yes, $no);
            $this->start($yes);
            $this->emit(new LirOp('const', $d, [], 0));
            $this->br($join);
            $this->start($no);
            $this->emit(new LirOp('const', $d, [], 1));
            $this->start($join);
            return $d;
        }
        if ($n instanceof Not_) {
            if ($n->operand->type->kind === Type::KIND_VOID || ($n->operand->type->kind === Type::KIND_NULL && !($n->operand instanceof \Compile\Mir\NullConst))) {
                // `!$p->reset()` of a void call (`&&` lowered through `!`): run for its effects, its null negated is true
                $this->expr($n->operand);
                return $this->kInt(1);
            }
            if (self::kind($n->operand->type) === 'a') {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('cset', $d, [$this->arrTruth($n->operand)], 0, true, '', 'eq'));
                return $d;
            }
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
            return $this->cast($n);
        }
        if ($n instanceof Ternary) {
            // A string ternary only over literals: immortal arms, nothing to own.
            if ($fk === 'o' || $fk === 'a' || ($fk === 's' && !self::literalTree($n))) {
                return $this->rcTernary($n, $fk);
            }
            if ($fk === '' && $n->type->kind === Type::KIND_VOID && $n->then !== null) {
                // a void conditional reached as a value (the else arm of the dispatch `$obj::m()` lowers to, or a tail of one): its arms are statements
                $this->stmtInner($n);
                return $this->kInt(0);
            }
            if ($fk === '' || $fk === 'c') {
                $this->rejectNode($n);
            }
            $d = $fk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $join = $this->f->newBlock();
            $elseB = $this->f->newBlock();
            $spent = false;
            if ($n->then === null) {
                $this->scalar($n->cond);
                $this->emit(new LirOp('mov', $d, [$this->expr($n->cond)]));
                $this->emit(new LirOp('cbr', -1, [$d], 0, true, '', 'ne', $join->id, $elseB->id));
            } else {
                $thenB = $this->f->newBlock();
                $this->cond($n->cond, $thenB, $elseB);
                $this->start($thenB);
                // a spilled condition is spent once it has chosen an arm (unless an arm reads it)
                $spent = $n->cond instanceof StoreLocal && !self::readsLocal($n->then, $n->cond->name) && !self::readsLocal($n->else_, $n->cond->name);
                if ($spent) {
                    $this->consumedSpillDrop($n->cond);
                }
                $this->emit(new LirOp('mov', $d, [$fk === 'f' ? $this->asF($n->then) : $this->expr($n->then)]));
                $this->br($join);
            }
            $this->start($elseB);
            if ($spent) {
                $this->consumedSpillDrop($n->cond);
            }
            $this->emit(new LirOp('mov', $d, [$fk === 'f' ? $this->asF($n->else_) : $this->expr($n->else_)]));
            $this->start($join);
            return $d;
        }
        if ($n instanceof IncDec) {
            if ($this->isRef($n->name) && $this->localKind[$n->name] === 'c') {
                return $this->refIncDec($n, true);
            }
            if ($this->cellIncDecNode($n)) {
                $c = $this->cellIncDec($n);
                return $n->type->kind === Type::KIND_CELL ? $c
                    : ($n->type->kind === Type::KIND_FLOAT ? $this->call(CellRuntime::TO_FLOAT, [$c], 'f') : $this->call(CellRuntime::TO_INT, [$c], 'i'));
            }
            $fd = $this->floatIncDec($n);
            if ($fd >= 0) {
                return $fd;
            }
            $this->int($n);
            if ($this->isRef($n->name)) {
                return $this->refIncDec($n, true);
            }
            $l = $this->local($n->name);
            $op = $n->op === '+' ? 'add' : 'sub';
            if ($n->prefix) {
                $this->emit(new LirOp('mov', $l, [$this->checkedInt($op, $l, $this->kInt(1))]));
                return $l;
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$l]));
            $this->emit(new LirOp('mov', $l, [$this->checkedInt($op, $d, $this->kInt(1))]));
            return $d;
        }
        if ($n instanceof Call) {
            if (self::routeOf($n->function) !== '' && self::routeOf($n->function) !== $this->fn) {
                return $this->routed($n);
            }
            if ((isset(self::BUILTIN_SET[$n->function]) && !self::checkedKernel($n->function)) || self::reflNat($n->function) || isset(self::NAT[$n->function]) || isset(self::GEN_NAT[$n->function]) || isset(self::FIB_NAT[$n->function])) {
                return $this->builtin($n);
            }
            if (NbufRuntime::op($n->function) !== '' || HmapRuntime::op($n->function) !== '') {
                return $this->nbufCall($n);
            }
            if ($n->function === 'array_is_list' && \count($n->args) === 1 && self::kind($n->args[0]->type) === 'a') {
                // over a typed array: the buffer scan (ArrayRuntime::IS_LIST); any other argument takes the stdlib body
                $arr = $this->arrBase($n->args[0]);
                $r = $this->call(ArrayRuntime::IS_LIST, [$arr], 'i');
                $this->doneWith($n->args[0], $arr, $r);
                return $r;
            }
            $this->callDiag($n, false);
            return $this->userCall($n);
        }
        if ($n instanceof Block && \count($n->stmts) > 0) {
            $last = \count($n->stmts) - 1;
            for ($i = 0; $i < $last; $i++) {
                $this->stmt($n->stmts[$i]);
            }
            return $this->expr($n->stmts[$last]);
        }
        $this->rejectNode($n);
    }

    /**
     * `switch`: php's `==` of the subject against each case in order, then the bodies with fall-through; a
     * switch is a `break` / `continue` level (both leave it). ponytail: int subjects over int cases, and a
     * string local over non-numeric string literals (a plain byte compare is php's `==` there).
     */
    private function switchStmt(\Compile\Mir\Switch_ $n): void
    {
        $sk = self::kind($n->subject->type);
        $str = $sk === 's';
        $fast = ($sk === 'i' && $n->subject->type->kind !== Type::KIND_BOOL) || $str;
        foreach ($n->arms as $arm) {
            $v = $arm->value;
            if ($v !== null && ($str ? !($v instanceof StringConst) || \is_numeric($v->value) || $v->value === ''
                : self::kind($v->type) !== 'i' || $v->type->kind === Type::KIND_BOOL)) {
                $fast = false;
            }
        }
        $pure = ($n->subject instanceof LoadLocal && !$this->isRef($n->subject->name)) || $n->subject instanceof BoolConst
            || $n->subject instanceof IntConst || $n->subject instanceof StringConst;
        if (!$fast && $pure) {
            $this->switchLoose($n);
            return;
        }
        if (!$fast && \in_array($sk, ['c', 's', 'i', 'f'], true)) {
            // a computed cell subject (`switch ($o->p ?? null)`): evaluated once into a synthetic local, compared loosely,
            // an owned cell dropped on the way into the picked body. A computed string beside a non-literal arm (symfony
            // Yaml `switch ($line[$cursor])` with `case $quotation:`) goes the same way, boxed: the cell holds a fresh
            // string's count; so does a computed scalar compared loosely (Carbon `switch (round($fraction, 6))`)
            $c = $this->cellOf($n->subject);
            $own = $sk === 's' ? $this->freshStr($n->subject) : ($sk !== 'c' || $this->cellOwned($n->subject));
            $name = "\0swsub" . (string)$this->nCellRecv++;
            $this->locals[$name] = $c;
            $this->localKind[$name] = 'c';
            $sw = new \Compile\Mir\Switch_(new LoadLocal($name, $sk === 'c' ? $n->subject->type : Type::cell()), $n->arms);
            $this->switchLoose($sw, $own ? $c : -1);
            return;
        }
        if (!$fast) {
            $this->reject('switch subject', $n->subject->type->toString());
        }
        $s = $this->expr($n->subject);
        // a fresh string subject (`switch (strtolower($x))`) is released on the way into the picked body
        $fresh = $str && $this->freshStr($n->subject);
        $end = $this->f->newBlock();
        /** @var LirBlock[] $bodies */
        $bodies = [];
        $default = $end;
        foreach ($n->arms as $i => $arm) {
            $bodies[$i] = $this->f->newBlock();
            if ($arm->value === null) {
                $default = $bodies[$i];
            }
        }
        /** @var LirBlock[] $entry */
        $entry = $bodies;
        $defaultEntry = $default;
        /** @var array<int, LirBlock> $rel release block id → the body it enters */
        $rel = [];
        if ($fresh) {
            foreach ($bodies as $i => $b) {
                $entry[$i] = $this->f->newBlock();
                $rel[$entry[$i]->id] = $b;
            }
            $defaultEntry = $this->f->newBlock();
            $rel[$defaultEntry->id] = $default;
        }
        foreach ($n->arms as $i => $arm) {
            if ($arm->value === null) {
                continue;
            }
            $next = $this->f->newBlock();
            if ($str) {
                $eq = $this->strEqLit($s, $this->expr($arm->value), $arm->value instanceof StringConst ? $arm->value->value : null);
                $this->emit(new LirOp('cbr', -1, [$eq], 0, true, '', 'ne', $entry[$i]->id, $next->id));
            } else {
                $this->emit(new LirOp('cbr', -1, [$s, $this->expr($arm->value)], 0, false, '', 'eq', $bodies[$i]->id, $next->id));
            }
            $this->start($next);
        }
        $this->br($defaultEntry);
        foreach ($fresh ? [$defaultEntry, ...$entry] : [] as $rb) {
            $this->f->blocks[] = $rb;
            $this->cur = $rb;
            $this->release($s);
            $this->br($rel[$rb->id]);
        }
        $this->breakTo[] = $end->id;
        $this->continueTo[] = $end->id;
        $this->pushLoop(-1, -1, -1);
        foreach ($n->arms as $i => $arm) {
            $this->start($bodies[$i]);
            foreach ($arm->body as $st) {
                $this->stmt($st);
            }
        }
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($end);
    }

    /**
     * `switch` over a side-effect-free subject (a local, a literal) of any class: php's loose `==` against each case in
     * order (the subject re-read per case, as php compares its one evaluation), then the bodies fall through.
     */
    private function switchLoose(\Compile\Mir\Switch_ $n, int $dropCell = -1): void
    {
        $end = $this->f->newBlock();
        /** @var LirBlock[] $bodies */
        $bodies = [];
        $default = $end;
        foreach ($n->arms as $i => $arm) {
            $bodies[$i] = $this->f->newBlock();
            if ($arm->value === null) {
                $default = $bodies[$i];
            }
        }
        /** @var LirBlock[] $entry */
        $entry = $bodies;
        $defaultEntry = $default;
        if ($dropCell >= 0) {
            // (`$dropCell`: an owned subject cell, dropped on each edge out of the compares, not on a fall-through)
            foreach ($bodies as $i => $b) {
                $entry[$i] = $this->f->newBlock();
            }
            $defaultEntry = $this->f->newBlock();
        }
        foreach ($n->arms as $i => $arm) {
            if ($arm->value === null) {
                continue;
            }
            $next = $this->f->newBlock();
            $this->cond(new Cmp($n->subject, $arm->value, '=='), $entry[$i], $next);
            $this->start($next);
        }
        $this->br($defaultEntry);
        if ($dropCell >= 0) {
            foreach ($bodies as $i => $b) {
                $this->start($entry[$i]);
                $this->cellDrop($dropCell);
                $this->br($b);
            }
            $this->start($defaultEntry);
            $this->cellDrop($dropCell);
            $this->br($default);
        }
        $this->breakTo[] = $end->id;
        $this->continueTo[] = $end->id;
        $this->pushLoop(-1, -1, -1);
        foreach ($n->arms as $i => $arm) {
            $this->start($bodies[$i]);
            foreach ($arm->body as $st) {
                $this->stmt($st);
            }
        }
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($end);
    }

    /**
     * `match`: the subject once, php's `===` against each arm's conditions in order (the first hit picks the
     * arm: an index), the subject released, then the picked arm's body. An rc result follows the ternary rule
     * (every arm +1 when {@see Ownership::condOwnedTemp}); a body that throws gives no value.
     */
    private function matchExpr(\Compile\Mir\Match_ $n): int
    {
        $fk = self::kind($n->type);
        $void = $n->type->kind === Type::KIND_VOID || $n->type->kind === Type::KIND_NULL;
        $rc = $fk === 's' || $fk === 'o' || $fk === 'a' || $fk === 'c';
        if (!$void && $fk === '') {
            $this->rejectNode($n);
        }
        // an erased `Closure` match the plan borrowed: built owned, held by the site to the frame's exit (LowerCells::cellTernary)
        $erased = $fk === 'c' && isset($this->own->borrowedConds[\spl_object_id($n)]);
        if ($rc && !$erased && !$this->own->condOwnedTemp($n)) {
            $this->rejectNode($n);
        }
        $subj = $n->subject;
        $sk = self::kind($subj->type);
        $nullSubj = $sk === '' && ($subj->type->kind === Type::KIND_NULL || $subj->type->kind === Type::KIND_VOID);
        if ($sk === '' && !$nullSubj) {
            $this->reject('match subject', $subj->type->toString());
        }
        if ($sk === 'a') {
            // `match ([]) { array_filter(…) => … }`: the arms compare arrays, as cells
            $sk = 'c';
        }
        $mark = \count($this->tmpV);
        $sc = -1;
        $sOwn = false;
        if ($nullSubj) {
            // `match (null) { $host => …, default => … }`: null's cell (the subject's effects first)
            if ($subj->kind !== Node::KIND_NULL_CONST) {
                $this->expr($subj);
            }
            $sk = 'c';
            $sc = $this->cellConst(MemoryAbi::CELL_NULL);
        } elseif ($sk === 'c') {
            $sc = $this->cellOf($subj);
            $sOwn = $this->cellOwned($subj);
            if ($sOwn) {
                $this->pushTmp($sc, 'c');
            }
        } else {
            $sc = $sk === 'f' ? $this->asF($subj) : $this->expr($subj);
            $this->holdIfFresh($subj, $sc);
        }
        $sel = $this->f->newVreg();
        $this->emit(new LirOp('const', $sel, [], -1));
        $picked = $this->f->newBlock();
        foreach ($n->arms as $i => $arm) {
            if ($arm->conds === null) {
                continue;
            }
            foreach ($arm->conds as $c) {
                $hit = $this->f->newBlock();
                $next = $this->f->newBlock();
                $this->matchTest($sc, $subj, $sk, $c, $hit, $next);
                $this->start($hit);
                $this->emit(new LirOp('const', $sel, [], (int)$i));
                $this->br($picked);
                $this->start($next);
            }
        }
        foreach ($n->arms as $i => $arm) {
            if ($arm->conds === null) {
                $this->emit(new LirOp('const', $sel, [], (int)$i));
                break;
            }
        }
        $this->start($picked);
        $this->truncTmp($mark);
        if ($sk === 'c' && $sOwn) {
            $this->cellDrop($sc);
        } elseif ($sk === 's' && $this->freshStr($subj)) {
            $this->release($sc);
        } elseif ($sk === 'o' && $this->freshObj($subj)) {
            $this->objRelease($sc);
        }
        $fl = $rc && $fk !== 'c' ? $this->own->condFlavor($n->type) : '';
        $d = $void ? -1 : ($fk === 'c' ? $this->cellMark($this->f->newVreg()) : ($fk === 'f' ? $this->f->newFvreg() : $this->f->newVreg()));
        $join = $this->f->newBlock();
        foreach ($n->arms as $i => $arm) {
            $body = $this->f->newBlock();
            $skip = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$sel], (int)$i, true, '', 'eq', $body->id, $skip->id));
            $this->start($body);
            $v = $this->matchArmValue($arm->body);
            if ($v !== null) {
                if ($void) {
                    if ($v->kind !== Node::KIND_NULL_CONST) {
                        $this->stmt($v);
                    }
                } elseif ($v->type->kind === Type::KIND_VOID && $fk !== 'f') {
                    // a `@return never` call that is `void` natively: evaluated, its arm yields nothing php observes
                    $this->stmt($v);
                    $this->emit(new LirOp('const', $d, [], $fk === 'c' ? MemoryAbi::CELL_NULL : 0));
                } elseif ($fk === 'c') {
                    $this->cellArm($v, $d);
                } elseif ($rc) {
                    $this->ternArm($v, $fk, $fl, $d);
                } else {
                    $this->emit(new LirOp('mov', $d, [$fk === 'f' ? $this->asF($v) : $this->expr($v)]));
                }
                $this->br($join);
            }
            $this->start($skip);
        }
        // every arm was tested: a fall-through here is unreachable (the front end adds the throwing default)
        $this->emit(new LirOp('trap'));
        $this->start($join);
        if ($erased) {
            $this->holdFrameResult($d);
        }
        return $void ? $this->kInt(0) : $d;
    }

    /** Branch to `$hit` when subject value `$s` (class `$sk`) is `===` arm condition `$c`, else to `$miss`. */
    private function matchTest(int $s, Node $subj, string $sk, Node $c, LirBlock $hit, LirBlock $miss): void
    {
        $ck = self::kind($c->type);
        if ($sk === 'c' || $ck === 'c') {
            $mark = \count($this->tmpV);
            // (an int subject against a cell condition, `match ($option) { \STREAM_OPTION_BLOCKING => ...}`: boxed for the compare, an int past 48 bits a BIGINT dropped after it)
            $sBox = $sk === 'i' && $subj->type->kind === Type::KIND_INT && self::enumOf($subj->type) === null && !($subj instanceof IntConst && self::fits48($subj->value));
            $sv = $sk === 'c' ? $s : ($sBox ? $this->boxInt($s) : $this->cellOfVreg($subj, $s));
            $cc = $this->cellOf($c);
            $own = $this->cellOwned($c);
            $r = $this->call(CellRuntime::SAME, [$sv, $cc, $this->kInt(0)], 'i');
            if ($sBox) {
                $this->cellDrop($sv);
            }
            if ($own) {
                $this->cellDrop($cc);
            }
            $this->truncTmp($mark);
            $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'ne', $hit->id, $miss->id));
            return;
        }
        if ($ck !== $sk || ($sk === 'i' && ($subj->type->kind === Type::KIND_BOOL) !== ($c->type->kind === Type::KIND_BOOL))
            || ($sk === 'i' && (self::enumOf($subj->type) === null) !== (self::enumOf($c->type) === null))) {
            // different types are never `===` (evaluated for its effects)
            if ($ck !== '' && !($c instanceof IntConst || $c instanceof StringConst || $c instanceof BoolConst)) {
                $this->rejectNode($c);
            }
            $this->br($miss);
            return;
        }
        if ($sk === 's') {
            $v = $this->expr($c);
            $r = $this->strEqLit($s, $v, $c instanceof StringConst ? $c->value : null);
            if ($this->freshStr($c)) {
                $this->release($v);
            }
            $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'ne', $hit->id, $miss->id));
            return;
        }
        if ($sk === 'o' && $this->freshObj($c)) {
            $this->rejectNode($c);
        }
        $v = $sk === 'f' ? $this->asF($c) : $this->expr($c);
        $this->emit(new LirOp('cbr', -1, [$s, $v], 0, false, '', 'eq', $hit->id, $miss->id));
    }

    /** Typed value `$v` of node `$n` as a cell for a compare (a borrow; an int past 48 bits is refused). */
    private function cellOfVreg(Node $n, int $v): int
    {
        $k = self::kind($n->type);
        $e = self::enumOf($n->type);
        if ($e !== null) {
            return $this->boxPayload($this->enumCase($e, $v), MemoryAbi::CELL_TAG_OBJ);
        }
        if ($n->type->kind === Type::KIND_BOOL) {
            return $this->boxPayload($v, MemoryAbi::CELL_TAG_BOOL);
        }
        if ($k === 'i' && $n instanceof IntConst && self::fits48($n->value)) {
            // `match (1) { preg_match(...) => ...}`: the subject is a literal, its cell a constant word
            return $this->cellConst(($n->value & MemoryAbi::CELL_PAYLOAD_MASK) | MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT));
        }
        if ($k === 'i') {
            $this->reject('match of an int subject against a mixed condition', '');
        }
        if ($k === 'f') {
            return $this->boxFloat($v);
        }
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'o' => MemoryAbi::CELL_TAG_OBJ];
        if (!isset($tags[$k])) {
            $this->rejectNode($n);
        }
        return $k === 'o' ? $this->objCell($v) : $this->boxPayload($v, $tags[$k]);
    }

    /** A match arm body: its leading statements lowered, the value node returned (null when it throws). */
    private function matchArmValue(Node $body): ?Node
    {
        if ($body instanceof Throw_) {
            $this->stmt($body);
            return null;
        }
        if (!($body instanceof Block) || \count($body->stmts) === 0) {
            return $body;
        }
        $last = \count($body->stmts) - 1;
        for ($i = 0; $i < $last; $i++) {
            $st = $body->stmts[$i];
            $this->stmt($st);
            if ($st instanceof Throw_) {
                return null;
            }
        }
        return $body->stmts[$last];
    }

    /** A string literal, or a ternary whose every arm is one. */
    private static function literalTree(Node $n): bool
    {
        if ($n instanceof StringConst) {
            return true;
        }
        return $n instanceof Ternary && $n->then !== null && self::literalTree($n->then) && self::literalTree($n->else_);
    }

    private function binary(string $op, Node $l, Node $r): int
    {
        $a = $this->expr($l);
        $b = $this->expr($r);
        $d = $this->f->newVreg();
        $this->emit(new LirOp($op, $d, [$a, $b]));
        return $d;
    }

    private function cast(Cast $n): int
    {
        $to = self::kind($n->type);
        $from = self::kind($n->operand->type);
        if ($to === '' || $from === '') {
            $this->rejectNode($n);
        }
        if ($to === 'a' || $to === 'o' || $to === 'c') {
            return $this->containerCast($n);
        }
        if ($to === 's') {
            $v = $this->strOperand($n->operand, $n->allocKind === AllocationKind::ARENA);
            $op = $n->operand;
            // (a call's fresh result may be that null too: `(string)$this->getValue()` over a `?string` getter)
            if ($from === 's' && (!$this->freshStr($op) || $op instanceof \Compile\Mir\MethodCall_ || $op instanceof \Compile\Mir\StaticCall_
                || $op instanceof Call || $op instanceof \Compile\Mir\Invoke_) && !($op instanceof \Compile\Mir\StringConst)) {
                // `(string)$name` of a `?string` holding null: php's '' (the null string is only a distinct address, which a string argument check reads as null)
                $d = $this->f->newVreg();
                $null = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('mov', $d, [$v]));
                $zero = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$v, $this->nullStr()], 0, false, '', 'eq', $null->id, $zero->id));
                // (a `?string` never written is the word 0, not the null string's address)
                $this->start($zero);
                $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $null->id, $join->id));
                $this->start($null);
                $this->emit(new LirOp('mov', $d, [$this->lit('')]));
                $this->start($join);
                return $d;
            }
            return $v;
        }
        if ($from === 's' && ($to === 'i' || $to === 'f') && $n->type->kind !== Type::KIND_BOOL && \str_starts_with($n->typeErr, 'Cannot assign string')) {
            // a typed sink's coercion (TypeCheck::coerceScalar): a non-numeric string raises its TypeError, not 0
            $mark = \count($this->tmpV);
            [$cv, $raw] = $this->boxNode($n->operand);
            $fresh = $raw >= 0 && $this->freshStr($n->operand);
            if ($fresh) {
                $this->pushTmp($raw, 's');
            }
            $d = $this->unboxTo($n->type, $cv, 'Cannot assign ', \substr($n->typeErr, \strlen('Cannot assign string')));
            $this->truncTmp($mark);
            if ($fresh) {
                $this->release($raw);
            }
            return $d;
        }
        if ($from === 's') {
            return $this->numOf($n->operand, $n->type->kind === Type::KIND_BOOL ? 'b' : $to);
        }
        if ($from === 'o' && ($to === 'f' || $to === 'i') && $n->type->kind !== Type::KIND_BOOL && self::enumOf($n->operand->type) === null) {
            // php warns "Object of class C could not be converted to int|float" and answers 1; a warning is an Error here
            $this->expr($n->operand);
            $this->raise('Error', $this->lit('Object of class ' . \ltrim($n->operand->type->class ?? 'object', '\\') . ' could not be converted to ' . ($to === 'f' ? 'float' : 'int')), false);
            $this->start($this->f->newBlock());
            return $to === 'f' ? $this->fconst(0.0) : $this->kInt(0);
        }
        if ($to === 'f') {
            return $this->asF($n->operand);
        }
        if ($from === 'a' && $n->type->kind === Type::KIND_BOOL) {
            return $this->arrTruth($n->operand);
        }
        $a = $this->expr($n->operand);
        $isBool = $n->type->kind === Type::KIND_BOOL;
        if ($from === 'f') {
            $d = $this->f->newVreg();
            if ($isBool) {
                $this->emit(new LirOp('cset', $d, [$a], 0, true, '', 'ne'));
            } else {
                $this->emit(new LirOp('f2i', $d, [$a]));
            }
            return $d;
        }
        if (!$isBool || $n->operand->type->kind === Type::KIND_BOOL) {
            return $a;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('cset', $d, [$a], 0, true, '', 'ne'));
        return $d;
    }

    /** String store: value, then the flow's op on the OLD value, the move, then `ownNew`. */
    private function store(StoreLocal $n): int
    {
        if ($this->isRef($n->name)) {
            return $this->refStore($n);
        }
        $k = self::kind($n->type);
        if ($n->type->kind === Type::KIND_NULL) {
            $k = $this->localKind[$n->name] ?? '';
            // an int-class local (a `?Ffi\Ptr`: `$buf = null` before its calloc) takes 0 below
            if ($k === 's') {
                // a null-typed value into a string local (`?string` later): a call (every return a bare null) or a chained
                // `$a = $b = null` run for its effects, then the null string (below)
            } elseif ($k !== 'o' && $k !== 'c' && $k !== 'i') {
                $this->rejectNode($n);
            }
        }
        if ($k === 'a' && ($this->localKind[$n->name] ?? '') !== 'c') {
            return $this->storeArray($n);
        }
        if (($k === 'i' || $k === 'f') && ($this->localKind[$n->name] ?? '') === 'c' && !($n->value instanceof LoadLocal && $n->value->name === $n->name)) {
            // a scalar into a cell local: the assignment's value is the scalar (`$c->add($c = 6)` passes 6), the local its box
            $raw = $this->expr($n->value);
            $tmp = "\0sv" . (string)$this->kfN++;
            $this->locals[$tmp] = $raw;
            // the class the value was evaluated in (`$n += floor(…)` typed float over an int value: symfony ProgressBar)
            $this->localKind[$tmp] = self::kind($n->value->type);
            $m = clone $n;
            $m->value = new LoadLocal($tmp, $n->value->type);
            $this->storeCell($m);
            $vk = self::kind($n->value->type);
            if ($vk === 'i' && $k === 'f') {
                $d = $this->f->newFvreg();
                $this->emit(new LirOp('i2f', $d, [$raw]));
                return $d;
            }
            if ($vk === 'f' && $k === 'i') {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('f2i', $d, [$raw]));
                return $d;
            }
            return $raw;
        }
        if ($k === 'c' || (($k === 'i' || $k === 'f' || $k === 's' || $k === 'o' || $k === 'a') && ($this->localKind[$n->name] ?? '') === 'c')) {
            $l = $this->storeCell($n);
            if (($k === 'o' || $k === 'a') && self::enumOf($n->type) === null && $n->type->class !== 'Ffi\\Ptr') {
                // the assignment's value as the store types it (`($p = f()) ? $p->x : d` over a cell local): its payload
                return $this->aluK('andi', $l, MemoryAbi::CELL_PAYLOAD_MASK);
            }
            if ($k === 's') {
                // a string: its payload, the null string for a null cell
                $d = $this->f->newVreg();
                $isNull = $this->f->newBlock();
                $notNull = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$l, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $notNull->id));
                $this->start($isNull);
                $this->emit(new LirOp('mov', $d, [$this->nullStr()]));
                $this->br($join);
                $this->start($notNull);
                $this->emit(new LirOp('mov', $d, [$this->aluK('andi', $l, MemoryAbi::CELL_PAYLOAD_MASK)]));
                $this->start($join);
                return $d;
            }
            return $l;
        }
        if ($k === 's') {
            $app = $this->selfAppend($n);
            if ($app >= 0) {
                return $app;
            }
            $null = $n->value->kind === Node::KIND_NULL_CONST;
            if (!$null && $n->type->kind === Type::KIND_NULL) {
                $this->stmt($n->value);
                $null = true;
            }
            if (!$null && self::kind($n->value->type) === 'c' && !$this->cellOwned($n->value)) {
                // a borrowed cell the front end narrowed to a string (`$d = $x` after `if ($x === null) return`): its
                // payload, co-owned as an alias read is
                $v = $this->aluK('andi', $this->cellOf($n->value), MemoryAbi::CELL_PAYLOAD_MASK);
            } elseif (self::kind($n->value->type) !== 's' && !$null) {
                $this->rejectNode($n);
            } else {
                // null into a string local (a by-ref out argument's reset, `?string`): the null string
                $v = $null ? $this->nullStr() : $this->expr($n->value);
            }
            $this->elemReadCoOwn($n->value, $n->name, $v);
            $this->aliasCoOwn($n, $v, Runtime::RETAIN);
            $this->ownOp($n->ownOld);
            $l = $this->local($n->name);
            $this->emit(new LirOp('mov', $l, [$v]));
            $this->ownOp($n->ownNew);
            return $l;
        }
        if ($k === 'o') {
            $v = $this->argFor('o', $n->value);
            $this->elemReadCoOwn($n->value, $n->name, $v);
            $this->aliasCoOwn($n, $v, ObjectRuntime::RETAIN);
            $this->ownOld($n, $v, 'o');
            $l = $this->local($n->name);
            $this->emit(new LirOp('mov', $l, [$v]));
            $this->ownOp($n->ownNew);
            return $l;
        }
        if ($n->ownOld !== null || $n->ownNew !== null) {
            $this->rejectNode($n);
        }
        if ($k === 'i' && $n->value->kind === Node::KIND_NULL_CONST) {
            // null into a local the front end typed int (a by-ref out argument's reset, `?Ffi\Ptr`): 0
            $v = $this->kInt(0);
        } elseif (($k === 'i' || $k === 'f') && self::kind($n->value->type) === 'c' && $n->type->class !== 'Ffi\\Ptr') {
            // a cell the front end proved int / float (`$pos = $bar + 1` over a tested strpos): php's value, else its TypeError
            $c = $this->cellOf($n->value);
            $mark = \count($this->tmpV);
            if ($this->cellOwned($n->value)) {
                $this->pushTmp($c, 'c');
            }
            $v = $this->unboxTo($n->type, $c, 'Cannot assign ', ' to $' . $n->name . ' of type ' . $n->type->toString());
            $this->truncTmp($mark);
            if ($this->cellOwned($n->value)) {
                $this->cellDrop($c);
            }
        } else {
            $v = $k === 'f' ? $this->asF($n->value) : $this->expr($n->value);
            if ($k === 'i') {
                $this->scalar($n->value);
            }
        }
        $l = $this->local($n->name);
        $this->assign($l, $v);
        return $l;
    }

    /**
     * A store's release of the slot's old value (`ownOld`): when its destructor may throw, the new value
     * `$v` (+1, not yet in the slot) is held, so the pad releases it.
     */
    private function ownOld(StoreLocal $n, int $v, string $k): void
    {
        $mark = \count($this->tmpV);
        $this->holdForDrops($v, $k);
        $this->ownOp($n->ownOld);
        $this->truncTmp($mark);
    }

    /**
     * `$x = $y` / `$x = $o->p` of a string or object co-owns the value (`emitStoreLocal`'s
     * alias retain, {@see AliasOwn::coOwns} / {@see AliasOwn::strPropCoOwns} /
     * {@see Ownership::propReadCoOwns}: the release half the plan schedules reads the same predicates).
     */
    private function aliasCoOwn(StoreLocal $n, int $v, string $retain): void
    {
        $val = $n->value;
        if ($val instanceof LoadLocal && $val->name === $n->name) {
            return;
        }
        if (AliasOwn::coOwns($val) || AliasOwn::strPropCoOwns($val) || $this->own->propReadCoOwns($val)) {
            $this->call($retain, [$v], '');
        }
    }

    /**
     * `$s = $s . a . b …` → `reserve` (consumes the old reference, grows in place while it is
     * unique — {@see \Compile\Mir\Passes\EmitLlvmLocals::emitSelfAppend}), then every part is
     * written straight after the old bytes. A part that is the local itself (`reserve` may move
     * it) builds a fresh string and releases the old one instead. -1 when the store is not that shape.
     */
    private function selfAppend(StoreLocal $n): int
    {
        $ref = $this->isRef($n->name);
        if (!($n->value instanceof Concat) || (!$ref && !isset($this->locals[$n->name]))) {
            return -1;
        }
        /** @var Node[] $ops */
        $ops = [];
        $this->flatten($n->value, $ops);
        $ops = self::mergeLits($ops);
        $op0 = $ops[0];
        if (\count($ops) < 2 || !($op0 instanceof LoadLocal) || $op0->name !== $n->name || self::kind($op0->type) !== 's') {
            return -1;
        }
        $cnt = \count($ops);
        $alias = false;
        for ($j = 1; $j < $cnt; $j++) {
            $o = $ops[$j];
            if ($o instanceof LoadLocal && $o->name === $n->name) {
                $alias = true;
            }
        }
        if ($n->ownOld !== null && $n->ownOld->op === 'drop') {
            $this->reject('drop before a self-append', '');
        }
        $this->ownOp($n->ownOld);
        $l = $ref ? $this->refLoad($n->name) : $this->locals[$n->name];
        if ($alias) {
            $total = $this->evalParts($ops, false);
            $d = $this->call(Runtime::ALLOC, [$total], 's');
            $q = $this->f->newVreg();
            $this->emit(new LirOp('mov', $q, [$d]));
            $this->emitParts($q);
            $this->releaseParts();
            $this->release($l);
            $this->emit(new LirOp('mov', $l, [$d]));
            if ($ref) {
                $this->refPut($n->name, $l);
            }
            return $l;
        }
        $extra = $this->evalParts(\array_slice($ops, 1), false);
        $s = $this->call(Runtime::RESERVE, [$l, $extra], 's');
        $ls = $this->ldw($s, MemoryAbi::STRING_LEN_OFFSET);
        $p = $this->f->newVreg();
        $this->emit(new LirOp('add', $p, [$s, $ls]));
        $this->emitParts($p);
        $nl = $this->alu('add', $ls, $extra);
        $this->emit(new LirOp('st', -1, [$nl, $s], MemoryAbi::STRING_LEN_OFFSET));
        $this->emit(new LirOp('stb', -1, [$this->kInt(0), $this->alu('add', $s, $nl)]));
        $this->emit(StrHdr::mutatedOp($this->kInt(0), $s));
        $this->releaseParts();
        $this->emit(new LirOp('mov', $l, [$s]));
        if ($ref) {
            $this->refPut($n->name, $l);
        }
        return $l;
    }

    /** @param Node[] $ops */
    private function flatten(Node $n, array &$ops): void
    {
        if ($n instanceof Concat) {
            $this->flatten($n->left, $ops);
            $this->flatten($n->right, $ops);
            return;
        }
        $ops[] = $n;
    }

    /**
     * @param Node[] $ops
     * @return Node[]
     */
    private static function mergeLits(array $ops): array
    {
        /** @var Node[] $out */
        $out = [];
        foreach ($ops as $op) {
            $c = \count($out);
            if ($op instanceof StringConst && $c > 0 && $out[$c - 1] instanceof StringConst) {
                $out[$c - 1] = new StringConst($out[$c - 1]->value . $op->value, Type::string_());
                continue;
            }
            $out[] = $op;
        }
        return $out;
    }

    /**
     * Concat chain: two plain strings go through the runtime pair; anything else is fused like
     * EmitLlvm's `emitConcatFused` — total length, ONE allocation, every part copied in (an int
     * formatted straight into the buffer, a float through the scratch), then each fresh part
     * released.
     */
    private function concat(Concat $n): int
    {
        /** @var Node[] $ops */
        $ops = [];
        $this->flatten($n, $ops);
        $ops = self::mergeLits($ops);
        $arena = $n->allocKind === AllocationKind::ARENA;
        if (\count($ops) === 2 && self::kind($ops[0]->type) === 's' && self::kind($ops[1]->type) === 's'
            && !($ops[0] instanceof StringConst) && !($ops[1] instanceof StringConst)
            && !($ops[0] instanceof Call && $this->spanPart($ops[0])) && !($ops[1] instanceof Call && $this->spanPart($ops[1]))) {
            $mark = \count($this->tmpV);
            $x = $this->expr($ops[0]);
            $this->holdIfFresh($ops[0], $x);
            $y = $this->expr($ops[1]);
            $this->truncTmp($mark);
            $d = $this->call($arena ? Runtime::CONCAT_A : Runtime::CONCAT, [$x, $y], 's');
            if ($this->freshStr($ops[0])) {
                $this->release($x);
            }
            if ($this->freshStr($ops[1])) {
                $this->release($y);
            }
            return $d;
        }
        $total = $this->evalParts($ops, $arena);
        $d = $this->call($arena ? Runtime::ALLOC_A : Runtime::ALLOC, [$total], 's');
        $p = $this->f->newVreg();
        $this->emit(new LirOp('mov', $p, [$d]));
        $this->emitParts($p);
        $this->releaseParts();
        return $d;
    }

    /**
     * Evaluate every part (left to right), then size them: a string by its header length, an
     * int by `int_len`, a float by formatting it into its scratch slot (after ALL parts ran, so
     * a nested concat cannot clobber the slot). Fills `cp*` for {@see emitParts} / {@see releaseParts};
     * returns the summed length.
     * @param Node[] $ops
     */
    private function evalParts(array $ops, bool $arena): int
    {
        /** @var int[] $kind */
        $kind = [];
        /** @var int[] $val */
        $val = [];
        /** @var int[] $len */
        $len = [];
        /** @var bool[] $fresh */
        $fresh = [];
        /** @var string[] $lit */
        $lit = [];
        /** @var int[] $slot */
        $slot = [];
        /** @var int[] $rel */
        $rel = [];
        $nf = 0;
        $mark = \count($this->tmpV);
        foreach ($ops as $i => $op) {
            if ($i > 0 && $fresh[$i - 1]) {
                $this->pushTmp($val[$i - 1], 's');
            } elseif ($i > 0 && $rel[$i - 1] >= 0) {
                $this->pushTmp($rel[$i - 1], 's');
            }
            $k = self::kind($op->type);
            $kind[$i] = 0;
            $fresh[$i] = false;
            $lit[$i] = '';
            $slot[$i] = 0;
            $rel[$i] = -1;
            if ($op instanceof StringConst) {
                $val[$i] = $this->lit($op->value);
                $len[$i] = $this->kInt(\strlen($op->value));
                $lit[$i] = $op->value;
            } elseif ($op instanceof Call && $this->spanPart($op)) {
                $kind[$i] = 3;
                [$val[$i], $len[$i], $rel[$i]] = $this->substrSpan($op);
            } elseif ($k === 's') {
                $val[$i] = $this->expr($op);
                $len[$i] = $this->strLen($val[$i]);
                $fresh[$i] = $this->freshStr($op);
            } elseif ($k === 'f' && $nf < FloatRuntime::SLOTS) {
                $kind[$i] = 2;
                $val[$i] = $this->expr($op);
                $len[$i] = -1;
                $slot[$i] = $nf++;
            } elseif ($k === 'i' && $op->type->kind === Type::KIND_INT) {
                $kind[$i] = 1;
                $val[$i] = $this->expr($op);
                $len[$i] = $this->call(Runtime::INT_LEN, [$val[$i]], 'i');
            } else {
                $val[$i] = $this->strOperand($op, $arena);
                $len[$i] = $this->strLen($val[$i]);
                $fresh[$i] = $this->freshStr($op);
            }
        }
        $this->truncTmp($mark);
        $total = -1;
        foreach ($ops as $i => $op) {
            if ($kind[$i] === 2) {
                $sc = $this->f->newVreg();
                $this->emit(new LirOp('adr', $sc, [], FloatRuntime::SLOT * $slot[$i], false, FloatRuntime::SCRATCH));
                $len[$i] = $this->call(FloatRuntime::FTOA_BUF, [$val[$i], $sc], 'i');
                $val[$i] = $sc;
            }
            $total = $total < 0 ? $len[$i] : $this->alu('add', $total, $len[$i]);
        }
        $this->cpKind = $kind;
        $this->cpVal = $val;
        $this->cpLen = $len;
        $this->cpFresh = $fresh;
        $this->cpLit = $lit;
        $this->cpSpanRel = $rel;
        return $total;
    }

    /** `substr($s, $start[, $length])` of a plain string and ints inside a concat: copied from its source, never made. */
    private function spanPart(Call $n): bool
    {
        $a = $n->args;
        $c = \count($a);
        return $n->function === 'substr' && ($c === 2 || $c === 3) && !self::hasSpread($a) && self::kind($a[0]->type) === 's' && !$this->mayNullStr($a[0])
            && $a[1]->type->kind === Type::KIND_INT && ($c === 2 || $a[2]->type->kind === Type::KIND_INT);
    }

    /**
     * The span of a {@see spanPart}: [first byte, length, the source string to release (-1: borrowed)], clamped as
     * StdRuntime's `substr` clamps (a negative start from the end, past the end empty, a negative length from the end).
     * @return int[]
     */
    private function substrSpan(Call $n): array
    {
        $a = $n->args;
        $mark = \count($this->tmpV);
        $s = $this->expr($a[0]);
        $fresh = $this->holdIfFresh($a[0], $s);
        $st = $this->f->newVreg();
        $this->emit(new LirOp('mov', $st, [$this->expr($a[1])]));
        $ln = \count($a) === 3 ? $this->expr($a[2]) : -1;
        $this->truncTmp($mark);
        $l = $this->ldw($s, MemoryAbi::STRING_LEN_OFFSET);
        $neg = $this->f->newBlock();
        $lo = $this->f->newBlock();
        $hiChk = $this->f->newBlock();
        $over = $this->f->newBlock();
        $lenB = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$st], 0, true, '', 'lt', $neg->id, $hiChk->id));
        $this->start($neg);
        $this->emit(new LirOp('add', $st, [$st, $l]));
        $this->emit(new LirOp('cbr', -1, [$st], 0, true, '', 'lt', $lo->id, $hiChk->id));
        $this->start($lo);
        $this->emit(new LirOp('const', $st, [], 0));
        $this->br($hiChk);
        $this->start($hiChk);
        $this->emit(new LirOp('cbr', -1, [$st, $l], 0, false, '', 'gt', $over->id, $lenB->id));
        $this->start($over);
        $this->emit(new LirOp('mov', $st, [$l]));
        $this->br($lenB);
        $this->start($lenB);
        $rest = $this->alu('sub', $l, $st);
        $m = $this->f->newVreg();
        $this->emit(new LirOp('mov', $m, [$rest]));
        if ($ln >= 0) {
            $negL = $this->f->newBlock();
            $posL = $this->f->newBlock();
            $zero = $this->f->newBlock();
            $cap = $this->f->newBlock();
            $done = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ln], 0, true, '', 'lt', $negL->id, $posL->id));
            $this->start($negL);
            $this->emit(new LirOp('add', $m, [$rest, $ln]));
            $this->emit(new LirOp('cbr', -1, [$m], 0, true, '', 'lt', $zero->id, $done->id));
            $this->start($zero);
            $this->emit(new LirOp('const', $m, [], 0));
            $this->br($done);
            $this->start($posL);
            $this->emit(new LirOp('mov', $m, [$ln]));
            $this->emit(new LirOp('cbr', -1, [$m, $rest], 0, false, '', 'gt', $cap->id, $done->id));
            $this->start($cap);
            $this->emit(new LirOp('mov', $m, [$rest]));
            $this->br($done);
            $this->start($done);
        }
        return [$this->alu('add', $s, $st), $m, $fresh ? $s : -1];
    }

    /** Write the evaluated parts at `$p` (a mutable vreg, advanced past each part but the last). */
    private function emitParts(int $p): void
    {
        $n = \count($this->cpKind);
        for ($i = 0; $i < $n; $i++) {
            $lit = $this->cpLit[$i];
            $l = \strlen($lit);
            if ($this->cpKind[$i] === 1) {
                $this->call(Runtime::PUT_INT, [$p, $this->cpVal[$i], $this->cpLen[$i]], '');
            } elseif ($lit !== '' && $l <= 8) {
                for ($j = 0; $j < $l; $j++) {
                    $at = $j === 0 ? $p : $this->alu('add', $p, $this->kInt($j));
                    $this->emit(new LirOp('stb', -1, [$this->kInt(\ord($lit[$j])), $at]));
                }
            } else {
                $this->call('memcpy', [$p, $this->cpVal[$i], $this->cpLen[$i]], '');
            }
            if ($i < $n - 1) {
                $this->emit(new LirOp('add', $p, [$p, $this->cpLen[$i]]));
            }
        }
    }

    private function releaseParts(): void
    {
        $n = \count($this->cpKind);
        for ($i = 0; $i < $n; $i++) {
            if ($this->cpFresh[$i]) {
                $this->release($this->cpVal[$i]);
            } elseif ($this->cpSpanRel[$i] >= 0) {
                $this->release($this->cpSpanRel[$i]);
            }
        }
    }

    private function kInt(int $v): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], $v));
        return $d;
    }

    private function ldw(int $base, int $off): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('ld', $d, [$base], $off));
        return $d;
    }

    private function alu(string $op, int $a, int $b): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp($op, $d, [$a, $b]));
        return $d;
    }

    /** An operand as a string: int / float format to a fresh string, bool to an immortal "1" / "". */
    /** Is every atom of union `$t` an object class (`obj<Ref>|obj<TRef>`)? */
    private static function objAtoms(Type $t): bool
    {
        foreach ($t->atoms as $a) {
            if ($a->kind !== Type::KIND_OBJ || self::enumOf($a) !== null) {
                return false;
            }
        }
        return true;
    }

    private function strOperand(Node $n, bool $arena = false): int
    {
        $k = self::kind($n->type);
        if ($k === 's') {
            return $this->expr($n);
        }
        if ($k === 'f') {
            return $this->call($arena ? Runtime::FTOA_A : Runtime::FTOA, [$this->expr($n)], 's');
        }
        if ($k === 'c' || ($k === 'o' && ($n->type->kind !== Type::KIND_UNION || self::objAtoms($n->type))) || self::enumOf($n->type) !== null) {
            // (an enum value is its ordinal natively: boxed, it raises php's "could not be converted"; a union of classes
            // boxes as any object does)
            return $this->cellStrOf($n);
        }
        if ($k === 'a') {
            return $this->arrToStr($n);
        }
        if ($k === '' && ($n->type->kind === Type::KIND_NULL || $n->type->kind === Type::KIND_VOID)) {
            // a null value (a void call's): evaluated for its effects, then php's ''; a local read has none (a local the
            // front end types null at this site, `$m .= 'x'` of `$m = null`: its slot's kind may be a string's)
            if ($n->kind !== Node::KIND_NULL_CONST && !($n instanceof LoadLocal)) {
                $this->expr($n);
            }
            return $this->lit('');
        }
        if ($k !== 'i') {
            $this->rejectNode($n);
        }
        $v = $this->expr($n);
        if ($n->type->kind === Type::KIND_INT) {
            return $this->call($arena ? Runtime::ITOA_A : Runtime::ITOA, [$v], 's');
        }
        $d = $this->lit('');
        $yes = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $yes->id, $join->id));
        $this->start($yes);
        $this->emit(new LirOp('mov', $d, [$this->lit('1')]));
        $this->start($join);
        return $d;
    }

    /**
     * User call: args borrowed by the callee; a fresh string arg is freed after the call. By-ref args
     * are addresses ({@see refArg}), copied back on both edges of the exception check. A by-ref function answers a
     * box: `$raw` keeps it (`$r = &f()`), else its value is taken ({@see derefResult}).
     */
    /**
     * A spread into a callee with a by-ref parameter binds each spread element by reference (php): the next
     * {@see invokeArr} spreads a local's elements as references and keeps them in the argument vector, where the
     * target's thunk binds the by-ref parameter to the element's box ({@see thunkRefArg}).
     * @param FunctionDef[] $fds
     */
    private function spreadByRef(array $fds): void
    {
        foreach ($fds as $fd) {
            foreach ($fd->params as $p) {
                if ($p->byRef) {
                    $this->spreadRef = true;
                }
            }
        }
    }

    /** The next {@see invokeArr} reaches a by-ref parameter ({@see spreadByRef}). */
    private bool $spreadRef = false;

    /** @var array<string, bool> functions nothing defines, called under `--allow-undefined-traps` ({@see walk}) */
    public static array $undefinedFns = [];

    /** A manifest application build: a php builtin this compiler lacks traps at run time too, as the LLVM build's
     *  "undefined-function traps" (an optional extension's path: apcu, igbinary, pg). */
    public static bool $trapBuiltins = false;

    /** @var array<int, int[]> loop depth → the objects an IteratorAggregate foreach at that depth owns (released by a `break N` past it) */
    private array $loopHeld = [];

    private function userCall(Call $n, bool $raw = false): int
    {
        if (isset(self::$undefinedFns[$n->function])) {
            // php raises before it evaluates the arguments
            $this->raise('Error', $this->lit('Call to undefined function ' . \ltrim($n->function, '\\') . '()'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        if (isset($this->ffi[$n->function])) {
            return $this->ffiCall($n, $this->ffi[$n->function]);
        }
        if ($n->function === '__mc_scoped_object_vars' && NativeLib::$building) {
            // (the classes related to the scope, which the front end listed, are the program's to know)
            return $this->importCall('f', 'get_object_vars', [$n->args[0]], [], $n->type, $n, $this->scopeClass());
        }
        if (\str_starts_with($n->function, '__mc_fuse_ds') && \count($n->args) > 0 && $n->args[0] instanceof LoadLocal && self::kind($n->args[0]->type) === 'o') {
            // a fused Ds callback method (`$m->reduce(fn …)`, InlineClosures) stands in for a method call on its receiver
            // (EmitLlvmCalls::emitCall): a null receiver is php's Error
            $this->raiseIf('eq', $this->expr($n->args[0]), 0, true, 'Error',
                'Call to a member function ' . (string)\preg_replace('/^__mc_fuse_ds(.*)_[0-9]+$/', '$1', $n->function) . '() on null');
        }
        $fd = $this->callees[$n->function] ?? null;
        if ($fd !== null && self::hasSpread($n->args)) {
            $this->spreadByRef([$fd]);
            return $this->spreadCall($n);
        }
        if ($fd !== null && \count($n->args) > \count($fd->params) && isset(self::ARITY_ROUTES[$n->function])) {
            return $this->overArity($n);
        }
        $over = [];
        $drop = [];
        if ($fd !== null) {
            [$fargs, $over] = $this->faSplit($fd, 0, $n->args);
            // surplus arguments nothing reads: evaluated after the bound ones and dropped (php)
            [$fargs, $drop] = $this->surplusSplit($fd, 0, $fargs);
            if ($over !== [] || \count($fargs) !== \count($n->args)) {
                $m = new Call($n->function, $fargs, $n->type);
                $m->line = $n->line;
                $m->ownLive = $n->ownLive;
                $m->srcArgc = $n->srcArgc;
                $n = $m;
            }
        }
        if ($fd !== null && \count($n->args) < \count($fd->params)) {
            $n = $this->withDefaults($n, $fd);
        }
        if ($fd === null || \count($n->args) !== \count($fd->params)) {
            $this->reject('call ' . $n->function . ($fd === null ? ' (not compiled)' : ' with ' . (string)\count($n->args) . ' of ' . (string)\count($fd->params) . ' args'), $n->type->toString());
        }
        $mark = \count($this->tmpV);
        $post = \count($this->postName);
        $top = $this->slotTop;
        $args = $this->argVals($fd, 0, $n->args, $n->line, true);
        $this->dropSurplus($drop);
        $this->nullArgChecks($fd, $n, $args);
        $this->faPush($fd, $n->srcArgc, $over);
        $rk = RefPlan::retBox($fd) ? 'i' : self::kind($fd->returnType);
        $d = $this->call(self::symbol($fd->name), $args, $rk === '' ? 'i' : $rk);
        $this->refCheck($post, $top, $n->ownLive);
        $this->truncTmp($mark);
        $this->releaseArgs($n->args, $args);
        if (!RefPlan::retBox($fd) && $rk === 'a' && self::kind($n->type) === 'a' && self::typedElems($n->type) && self::cellsBelow($fd->returnType, $n->type)) {
            // a callee whose body answers cell elements (stdlib `range(): array`) where the front end typed the call's
            // elements (`vec[int]`, builtinReturnType): converted, as a cell array into a typed local is
            $t = $this->typedConv($d, $n->type, $this->convPre($n->type), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            $this->arrRelease($d);
            return $t;
        }
        return RefPlan::retBox($fd) && !$raw ? $this->derefResult($n, $d, $fd) : $d;
    }

    /** Byte-wise `& | ^ ~` of strings (EmitLlvm's `__mir_str_bitop`): the prelude {@see Routes::STR_BITOP}, a fresh string. */
    private function strBitop(Node $n): int
    {
        $ops = ['and' => 0, 'or' => 1, 'xor' => 2];
        $op = $n instanceof BitNot_ ? 3 : ($n instanceof BitOp ? ($ops[$n->op] ?? -1) : -1);
        $args = $n instanceof BitNot_ ? [$n->operand, new StringConst('', Type::string_()), new IntConst(3, Type::int_())]
            : ($n instanceof BitOp ? [$n->left, $n->right, new IntConst($op, Type::int_())] : []);
        if ($op < 0 || self::kind($args[0]->type) !== 's' || self::kind($args[1]->type) !== 's') {
            $this->rejectNode($n);
        }
        $c = new Call(Routes::STR_BITOP, $args, Type::string_());
        $c->line = $n->line;
        return $this->userCall($c);
    }

    /**
     * `intdiv(a, b)` / an int `/`: DivisionByZeroError on 0, ArithmeticError on PHP_INT_MIN / -1
     * (EmitLlvmBuiltins::intdiv), then a plain `sdiv`.
     */
    private function intDiv(Node $l, Node $r, string $frame = ''): int
    {
        $this->int($l);
        $this->int($r);
        $a = $this->expr($l);
        $b = $this->expr($r);
        // (`intdiv()`: its raises carry the builtin's frame, {@see captureSite})
        $this->raiseFrame = $frame;
        if (!($r instanceof IntConst) || $r->value === 0) {
            $this->raiseIf('eq', $b, 0, true, 'DivisionByZeroError', 'Division by zero');
        }
        if (!($r instanceof IntConst) || $r->value === -1) {
            $m1 = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$b, $this->kInt(-1)], 0, false, '', 'eq', $m1->id, $ok->id));
            $this->start($m1);
            $this->raiseIf('eq', $a, $this->kInt(\PHP_INT_MIN), false, 'ArithmeticError', 'Division of PHP_INT_MIN by -1 is not an integer');
            $this->start($ok);
        }
        $this->raiseFrame = '';
        $d = $this->f->newVreg();
        $this->emit(new LirOp('div', $d, [$a, $b], 1));
        return $d;
    }

    /**
     * A builtin that raises (intdiv, str_repeat, …) leaves with its call's drop set (`Call::$ownLive`, every
     * owned local but what the call consumes), not the leaf statement's, which omits the locals it names.
     */
    private function builtin(Call $n): int
    {
        $saved = $this->stmtLive;
        if ($n->ownLive !== []) {
            $this->stmtLive = $n->ownLive;
        }
        /** @var int[] $held */
        $held = [];
        $mark = \count($this->tmpV);
        $sig = $this->builtinSigs[$n->function] ?? null;
        if ($sig !== null) {
            // a cell argument into a scalar-typed parameter: php's coercion at the boundary (TypeError named after
            // the declaration), then the builtin takes the typed value
            $args = $n->args;
            foreach ($args as $i => $a) {
                $p = $sig->params[$i] ?? null;
                if ($p !== null && !$p->variadic && $p->type->kind === Type::KIND_ARRAY && $a->type->kind === Type::KIND_OBJ && (string)$a->type->class !== ''
                    && !self::hasSpread($args)) {
                    // an object into an array parameter (a monomorphized clone's arm no run reaches: `array_column` over
                    // enum cases): php's TypeError once the arguments are evaluated
                    foreach ($args as $x) {
                        $this->stmt($x);
                    }
                    $this->raiseUsed['TypeError'] = true;
                    $this->raise('TypeError', $this->lit($n->function . '(): Argument #' . (string)($i + 1) . ' ($' . $p->name . ') must be of type array, '
                        . \ltrim((string)$a->type->class, '\\') . ' given'), false);
                    $this->start($this->f->newBlock());
                    $this->stmtLive = $saved;
                    $k = self::kind($n->type);
                    return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($k === 's' ? $this->lit('') : $this->kInt(0)));
                }
                if ($p === null || $p->variadic || $p->byRef || self::kind($a->type) !== 'c' || !\in_array($p->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_BOOL, Type::KIND_ARRAY], true)) {
                    continue;
                }
                // line 0: php names no caller for an internal function
                $this->internalArg = true;
                $this->borrowStr = isset(self::BORROW_STR_FNS[$n->function]) && self::pureArgs($n->args);
                $v = $this->cellArg($sig, $i, $a, 0);
                $this->borrowStr = false;
                $this->internalArg = false;
                $held[] = $v;
                $tmp = '__bi' . (string)$this->biTmp++;
                $this->localKind[$tmp] = self::kind($p->type);
                $this->locals[$tmp] = $v;
                $args[$i] = new LoadLocal($tmp, $p->type);
            }
            if ($held !== []) {
                $line = $n->line;
                $n = new Call($n->function, $args, $n->type);
                $n->line = $line;
                $n->ownLive = $this->stmtLive;
            }
        }
        $r = $this->builtinOf($n);
        $this->truncTmp($mark);
        foreach ($held as $v) {
            $this->cellArgDone($v);
        }
        $this->stmtLive = $saved;
        return $r;
    }

    private function builtinOf(Call $n): int
    {
        $name = $n->function;
        $a = $n->args;
        $argc = \count($a);
        if ($argc > 1 && \in_array($name, ['strlen', 'ord', 'chr', 'array_key_first', 'array_key_last'], true) && !self::hasSpread($a)) {
            // a one-parameter internal function written with more: php's ArgumentCountError once the arguments are evaluated
            foreach ($a as $x) {
                $this->stmt($x);
            }
            $this->raise('ArgumentCountError', $this->lit($name . '() expects exactly 1 argument, ' . (string)$argc . ' given'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($k === 's' ? $this->lit('') : $this->kInt(0)));
        }
        if (NativeLib::$building && isset(self::PROGRAM_FNS[$name])) {
            return $this->importProgramFn($n);
        }
        $r = $this->stdBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        if ($name === '__mir_fa_take' || $name === '__mir_fa_takex') {
            return $this->faBuiltin($n);
        }
        $r = $this->objBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->reflBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->arrayBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->typeTest($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->cloBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->genBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        $r = $this->fibBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        if ($name === '__mc_run_shutdown') {
            // the LLVM path's drain (errors.php): natively the queue is prelude/native's ({@see SHUTDOWN})
            return $this->kInt(0);
        }
        if ($name === 'exit' || $name === 'die') {
            return $this->exitCall($n);
        }
        if ($name === 'set_exception_handler' || $name === 'restore_exception_handler') {
            return $this->exceptionHandler($n);
        }
        if ($argc === 1 && ($name === 'sqrt' || $name === 'floor' || $name === 'ceil')
            || ($name === 'abs' && $argc === 1 && self::kind($a[0]->type) === 'f')) {
            $op = ['sqrt' => 'fsqrt', 'floor' => 'frintm', 'ceil' => 'frintp', 'abs' => 'fabs'][$name];
            if (self::kind($a[0]->type) === 'c' && $name !== 'abs') {
                // a mixed operand: php's int|float parameter coercion (its TypeError otherwise)
                $c = $this->cellOf($a[0]);
                $x = $this->unboxTo(Type::float_(), $c, $name . '(): Argument #1 ($num) must be of type ' . ($name === 'sqrt' ? 'float' : 'int|float') . ', ', ' given');
                if ($this->cellOwned($a[0])) {
                    $this->cellDrop($c);
                }
            } else {
                $x = $this->asF($a[0]);
            }
            $d = $this->f->newFvreg();
            $this->emit(new LirOp($op, $d, [$x]));
            return $d;
        }
        if ($name === 'abs' && $argc === 1 && $a[0]->type->isNumUnion()) {
            return $this->numBox($this->numAbs($a[0]));
        }
        if ($name === 'abs' && $argc === 1 && self::kind($a[0]->type) === 'c') {
            // a cell keeps its int-or-float nature (the LLVM biAbs): fabs of a float, the int's abs, re-boxed
            $c = $this->cellOf($a[0]);
            $own = $this->cellOwned($a[0]);
            $d = $this->cellMark($this->f->newVreg());
            $fB = $this->f->newBlock();
            $iB = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'ls', $fB->id, $iB->id));
            $this->start($fB);
            $fa = $this->f->newFvreg();
            $this->emit(new LirOp('fabs', $fa, [$this->call(CellRuntime::TO_FLOAT, [$c], 'f')]));
            $this->emit(new LirOp('mov', $d, [$this->boxFloat($fa)]));
            $this->br($join);
            $this->start($iB);
            $this->emit(new LirOp('mov', $d, [$this->boxInt($this->absInt($this->call(CellRuntime::TO_INT, [$c], 'i')))]));
            $this->br($join);
            $this->start($join);
            if ($own) {
                $this->cellDrop($c);
            }
            return $d;
        }
        if ($name === 'abs' && $argc === 1 && $a[0]->type->kind === Type::KIND_INT) {
            return $this->absInt($this->expr($a[0]));
        }
        if ($name === 'strlen' && $argc === 1 && self::kind($a[0]->type) === 's') {
            $s = $this->expr($a[0]);
            $this->nullStrArg('strlen', 1, 'string', $s);
            $d = $this->strLen($s);
            if ($this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        if ($name === 'intdiv' && $argc === 2) {
            foreach ([0, 1] as $ai) {
                if (\in_array(self::kind($a[$ai]->type), ['f', 'c'], true)) {
                    // a float / cell argument (`intdiv(ceil($x), $n)`: symfony AbstractUnicodeString::pad): php's int
                    // parameter coercion, into a synthetic int local
                    $v = $this->intArg($a[$ai], 'intdiv(): Argument #' . (string)($ai + 1) . ' ($num' . (string)($ai + 1) . ')');
                    $tn = "\0idv" . (string)$this->kfN++;
                    $this->locals[$tn] = $v;
                    $this->localKind[$tn] = 'i';
                    $a[$ai] = new LoadLocal($tn, Type::int_());
                }
            }
            return $this->intDiv($a[0], $a[1], 'intdiv');
        }
        if ($name === '__mc_int_div' && $argc === 2) {
            return $this->numBox($this->numDiv($a[0], $a[1]));
        }
        if ($name === 'str_repeat' && $argc === 2 && \in_array(self::kind($a[0]->type), ['s', 'i', 'f'], true)) {
            $mark = \count($this->tmpV);
            // (an int / float / bool: its string form, the coercion of a non-strict call)
            $conv = self::kind($a[0]->type) !== 's';
            $s = $conv ? $this->strOperand($a[0]) : $this->expr($a[0]);
            if ($conv) {
                $this->pushTmp($s, 's');
            } else {
                $this->holdIfFresh($a[0], $s);
                $this->nullStrArg($name, 1, 'string', $s);
            }
            /** @var int[] $args */
            $args = [$s];
            $t = $this->intArg($a[1], 'str_repeat(): Argument #2 ($times)');
            $args[] = $t;
            $this->raiseIf('lt', $t, 0, true, 'ValueError', 'str_repeat(): Argument #2 ($times) must be greater than or equal to 0');
            $this->truncTmp($mark);
            $d = $this->call(Runtime::REPEAT, $args, 's');
            if ($conv || $this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        $this->reject('builtin ' . $name, $n->type->toString());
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
            if ($p->dst === $v && $p->op !== 'param') {
                $this->cur->ops[$n - 1] = new LirOp($p->op, $l, $p->srcs, $p->imm, $p->hasImm, $p->sym, $p->cond, $p->t1, $p->t2);
                return;
            }
        }
        $this->emit(new LirOp('mov', $l, [$v]));
    }
}
