<?php

namespace Compile\Native;

use Lexer\TokenKind;

/**
 * The native lowering's routing knowledge, in ONE place: which builtin / construct is lowered to which
 * prelude or stdlib helper. Lowering reads its helper names from here ({@see Lower::ROUTES}, ARITY_ROUTES,
 * {@see Routes::REACH}); the stdlib demand ({@see StdlibSource::source}) closes the program's mentions over
 * the same tables BEFORE the first front-end round, so a native compile normally needs one round
 * (`docs/design/native/stdlib.md` §1). A helper the lowering reaches that this table misses costs one more round
 * (the fallback loop) and fails under `NBE_ROUNDS=1` (the native test runner sets it).
 */
final class Routes
{
    /**
     * Codegen builtins with no stdlib body that native lowers as a call to the prelude function
     * EmitLlvm's builtin also ends in ({@see LowerBuiltins::routed}).
     * @var array<string, string>
     */
    public const ROUTES = ['var_dump' => '__nat_var_dump', 'print_r' => '__mir_print_r_str', 'var_export' => '__mir_var_export',
        '__mir_float_repr' => '__mc_dtoa_core', 'sprintf' => '__mc_format', 'printf' => '__mc_format',
        'implode' => '__nat_implode', 'join' => '__nat_implode', 'explode' => '__nat_explode',
        '__mir_dump_object' => '__nat_dump_object', '__mir_print_r_object' => '__nat_print_r_object',
        '__mir_export_object' => '__nat_export_object', '__mc_unhandled_match_msg' => '__nat_unhandled_match_msg',
        'iterator_to_array' => '__nat_iterator_to_array', 'iterator_count' => '__nat_iterator_count',
        'register_shutdown_function' => '__nat_register_shutdown', 'getenv' => '__nat_getenv', 'putenv' => '__nat_putenv',
        '__mc_ob_call' => '__nat_ob_call',
        '__mc_refl_find' => '__nat_refl_find', '__mc_refl_fn_find' => '__nat_refl_fn_find', '__mc_refl_parent' => '__nat_refl_parent',
        '__mc_refl_mrow' => '__nat_refl_mrow', '__mc_refl_prow' => '__nat_refl_prow', '__mc_refl_member' => '__nat_refl_member',
        '__mc_refl_tramp' => '__nat_refl_tramp',
        'property_exists' => '__nat_property_exists', 'get_object_vars' => '__nat_object_vars',
        'get_parent_class' => '__nat_get_parent_class', 'get_class_methods' => '__nat_get_class_methods',
        'class_alias' => '__nat_class_alias'];

    /**
     * A stdlib function whose php signature has a form its PHP body lacks: past the body's arity the call
     * goes to the worker the LLVM builtin calls for that form ({@see LowerBuiltins::overArity}).
     * @var array<string, string>
     */
    public const ARITY_ROUTES = ['array_keys' => '__mc_array_keys_search'];

    public const VAR_DUMP_LIST = '__nat_var_dump_list';
    /** `pow` / `**` over ints and over numeric cells ({@see LowerBuiltins::stdBuiltin}) */
    public const IPOW = '__nat_ipow';
    public const POW = '__nat_pow';
    /** `intval($v, $base)` with a base other than 10 */
    public const INTVAL_BASE = '__nat_intval_base';
    public const DYN_CALL = '__nat_call_dyn';
    public const ITER_OF = '__nat_iter_of';
    /** the Iterator a cell `foreach` drives, or null for a non-Traversable (prelude/native/iterators.php; LowerCellObjects::cellForeachObj) */
    public const TRAV_ITER = '__nat_trav_iter';
    /** byte-wise `& | ^ ~` of strings (prelude/native/strings.php) */
    public const STR_BITOP = '__nat_str_bitop';
    /** `$a ^ $b` over mixed values (prelude/native/strings.php). */
    public const CELL_BITOP = '__nat_cell_bitop';

    /**
     * Helpers a name's native lowering reaches that no body names: trigger (a builtin, or a helper) → helpers.
     * @var array<string, string[]>
     */
    public const REACH = [
        'var_dump' => ['__mc_dtoa_core', '__nat_dump_object', self::VAR_DUMP_LIST, '__mir_var_dump'],
        // LowerExprs: the checked argument of `getenv($name)` / `putenv($assignment)`
        'getenv' => ['__mc_env_name'],
        'putenv' => ['__mc_env_assignment'],
        'var_export' => ['__mc_dtoa_core', '__mc_var_export_qstr', '__nat_export_object', '__nat_var_export_dyn'],
        'print_r' => ['__nat_print_r_object', '__nat_print_r_dyn', '__nat_debug_info'],
        'set_exception_handler' => ['__nat_call_dyn', '__nat_xh_dispatch', '__nat_xh_stack'],
        // LowerExprs: the name is checked for a NUL before the builtin
        'getenv' => ['__mc_env_name'],
        'putenv' => ['__mc_env_assignment'],
        'register_shutdown_function' => ['__nat_call_dyn', '__nat_call_arr', '__nat_spread', '__nat_named', '__nat_rest_extra', '__nat_shutdown', '__nat_is_callable'],
        // the buffers drain after the shutdown queue on every way out; a handler is a callable
        'ob_start' => ['__nat_shutdown', '__mc_ob_shutdown', '__nat_ob_call', '__nat_call_dyn', '__nat_call_arr', '__nat_spread', '__nat_named', '__nat_rest_extra', '__nat_is_callable'],
        // LowerExprs / ExtractScope rewrite these into calls of the helpers (and call_user_func into a dynamic call)
        'extract' => ['__mc_extract_plan', '__mc_extract_count'],
        'call_user_func' => self::DYN,
        'call_user_func_array' => ['__nat_call_dyn', '__nat_call_arr', '__nat_spread', '__nat_named', '__nat_rest_extra', '__nat_spread_ref', '__nat_call_arr_ref', '__nat_spread_bound'],
        'forward_static_call_array' => ['__nat_call_dyn', '__nat_call_arr', '__nat_spread', '__nat_named', '__nat_rest_extra', '__nat_spread_ref', '__nat_call_arr_ref', '__nat_spread_bound'],
        'is_callable' => ['__nat_is_callable', '__nat_callable_name', '__nat_is_callable_syntax', '__nat_call_dyn'],
        'in_array' => ['__mc_search', '__nat_in_array', 'array_search'],
        'max' => ['__mc_minmax_of', '__mc_minmax2', '__mc_minmax_n', '__mc_minmax_spread'],
        'array_sum' => ['__nat_array_sum'],
        // the free path's weak-reference death hook (ObjectRuntime::WEAK_HOOK) is the prelude's forget
        '__mc_weak_arm' => ['__mc_weak_forget'],
        // the native json walker (JsonRuntime) calls these stdlib bodies
        '__mc_json_walk' => ['__mc_json_escape', '__mc_json_float', '__mc_json_enc', '__mc_json_props'],
        // the native json decoder makes a stdClass through this one
        '__mc_json_dec' => ['__mc_json_object'],
        // a literal format's conversions ({@see LowerBuiltins::formatSite})
        'sprintf' => ['__mc_fmt_d', '__mc_fmt_f', '__nat_sprintf_pack'],
        // LowerExprs: `sscanf($s, $f, $a, …)` with output variables is `__mc_scanf_vals` + `__mc_scanf_ret`
        'sscanf' => ['__mc_scanf_vals', '__mc_scanf_ret'],
        'printf' => ['__mc_fmt_d', '__mc_fmt_f', '__nat_sprintf_pack'],
        // of a cell lvalue (MirFixups)
        'array_shift' => ['__nat_array_shift_ref'],
        'array_pop' => ['__nat_array_pop_ref'],
        'array_unshift' => ['__nat_array_unshift_ref'],
        'min' => ['__mc_minmax_of', '__mc_minmax2', '__mc_minmax_n', '__mc_minmax_spread'],
        'array_search' => ['__mc_search'],
        'explode' => ['__mir_str_replace_one'],
        // unserialize allocates any loaded class by name: Openssl\Session's methods are reachable
        'unserialize' => ['__mc_ossl_sess_convert', '__mc_ossl_sess_info'],
        'pow' => [self::IPOW, self::POW],
        'intval' => [self::INTVAL_BASE],
        // InlineClosures: `microtime(true)` / `hrtime(true)` → the concretely typed helper
        'microtime' => ['__mc_microtime_f'],
        'hrtime' => ['__mc_hrtime_i'],
        'exit' => ['__nat_exit_arg'],
        'die' => ['__nat_exit_arg'],
        // a run-time class turns reflection on (the routed lookups of its prelude: REFL_ROUTED)
        'is_a' => ['__nat_is_a_any', '__nat_is_a_str', '__nat_refl_find', '__nat_refl_fn_find', '__nat_refl_parent', '__nat_refl_mrow', '__nat_refl_prow',
            '__nat_refl_member', '__nat_refl_tramp', 'is_scalar'],
        'is_subclass_of' => ['__nat_is_a_any', '__nat_is_a_str', '__nat_refl_find', '__nat_refl_fn_find', '__nat_refl_parent', '__nat_refl_mrow', '__nat_refl_prow',
            '__nat_refl_member', '__nat_refl_tramp', 'is_scalar'],
        'class_alias' => ['__nat_class_alias', '__nat_refl_find'],
        'method_exists' => ['__nat_method_exists_cls', '__nat_method_exists_dyn'],
        'class_exists' => ['__nat_class_exists', '__nat_refl_find'],
        'enum_exists' => ['__nat_class_exists', '__nat_refl_find'],
        'interface_exists' => ['__nat_class_exists', '__nat_refl_find'],
        'trait_exists' => ['__nat_class_exists', '__nat_refl_find'],
        // the func-args family's helpers (LowerFns: `__mc_func_args_join` & co.)
        'func_get_args' => ['__mc_func_args_join', '__mc_func_get_arg', '__mc_func_get_args', '__mc_variadic_argc'],
        'func_get_arg' => ['__mc_func_args_join', '__mc_func_get_arg', '__mc_func_get_args', '__mc_variadic_argc'],
        'func_num_args' => ['__mc_func_args_join', '__mc_func_get_arg', '__mc_func_get_args', '__mc_variadic_argc'],
        // ExtractScope: `get_defined_vars()` → `__mc_gdv_filter([…], […])`
        'get_defined_vars' => ['__mc_gdv_filter'],
    ];

    /** The parenthesis opened at token `$i` holds a top-level comma. @param \Lexer\Token[] $toks */
    private static function twoArgs(array $toks, int $i, int $n): bool
    {
        $depth = 0;
        for (; $i < $n; $i++) {
            $k = $toks[$i]->kind;
            if ($k === TokenKind::OpenParen || $k === TokenKind::OpenBracket || $k === TokenKind::OpenBrace) {
                $depth++;
            } elseif ($k === TokenKind::CloseParen || $k === TokenKind::CloseBracket || $k === TokenKind::CloseBrace) {
                $depth--;
                if ($depth === 0) {
                    return false;
                }
            } elseif ($k === TokenKind::Comma && $depth === 1) {
                return true;
            }
        }
        return false;
    }

    /** The reflection prelude's routed lookups: a construct that turns reflection on (`new $c`, `instanceof $t`) reaches them. */
    private const REFL_ROUTED = ['__nat_refl_find', '__nat_refl_fn_find', '__nat_refl_parent', '__nat_refl_mrow', '__nat_refl_prow', '__nat_refl_member', '__nat_refl_tramp', '__nat_is_a_str',
        // TypeCheck's guard of a cell stored into an `array` property, in the constructor trampolines it roots
        'is_scalar'];

    /** The dynamic-call family ({@see LowerClosures::callableRound}). */
    private const DYN = ['__nat_call_dyn', '__mc_finally_chain', self::PARENT_CLASS];
    /** `__mc_static_callable` (TrampolineSynth: a run-time `[class, method]` pair invoked, `$c::$m()`) climbs to the parent class */
    private const PARENT_CLASS = '__nat_get_parent_class';
    /** Callback-taking builtins whose run-time pair argument makes the front end synthesize `__mc_static_callable` (LowerFromAst::CALLBACK_TAKING) */
    private const PAIR_TAKING = ['array_map' => true, 'array_filter' => true, 'array_walk' => true, 'array_reduce' => true, 'usort' => true, 'uasort' => true,
        'uksort' => true, 'iterator_apply' => true, 'preg_replace_callback' => true, 'register_shutdown_function' => true];
    /** Builtins a run-time name may call whose php signature has optional / variadic parameters: `__nat_bi_<name>` wrappers (prelude/native/callables.php). */
    public const BI_WRAPS = ['max', 'min', 'count', 'sizeof', 'sprintf', 'substr', 'implode', 'join', 'intval', 'round', 'pow'];
    /** A call of a computed callee: the dynamic-call family and the wrappers a name it builds may reach. */
    private const DYN_VAR = ['__nat_call_dyn', '__mc_finally_chain', self::PARENT_CLASS, '__nat_bi_max', '__nat_bi_min', '__nat_bi_count', '__nat_bi_sizeof', '__nat_bi_sprintf',
        '__nat_bi_substr', '__nat_bi_implode', '__nat_bi_join', '__nat_bi_intval', '__nat_bi_round', '__nat_bi_pow', '__nat_ipow', '__nat_pow', '__mc_count_mode', '__mc_count_recursive'];
    private const DYN_ALL = ['__nat_call_dyn', '__nat_call_arr', '__nat_spread', '__nat_spread_set', '__nat_named', '__nat_rest_extra', '__nat_spread_ref', '__nat_call_arr_ref'];

    /** Helpers demanded by name `$name` (lowercase, bare): its route, its over-arity worker, what it reaches. @return string[] */
    public static function helpers(string $name): array
    {
        $out = self::REACH[$name] ?? [];
        if (isset(self::ROUTES[$name])) {
            $out[] = self::ROUTES[$name];
        }
        if (isset(self::ARITY_ROUTES[$name])) {
            $out[] = self::ARITY_ROUTES[$name];
        }
        if (isset(self::PAIR_TAKING[$name])) {
            $out[] = self::PARENT_CLASS;
        }
        return $out;
    }

    /**
     * Helpers a SYNTAX construct at token `$i` needs: the front end / lowering emit calls to them without the
     * source naming any (`match` → the unhandled-match message, `$f(...)` → the dynamic-call family, …).
     * An over-approximation is cheap (the reachable walk prunes), a miss costs a front-end round.
     * @param \Lexer\Token[] $toks
     * @return string[]
     */
    public static function constructHelpers(array $toks, int $i, int $n): array
    {
        $out = self::syntaxHelpers($toks, $i, $n);
        $t = $toks[$i];
        if ($t->kind === TokenKind::Identifier && $i > 0 && $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::OpenParen
            && ($toks[$i - 1]->kind === TokenKind::Arrow || $toks[$i - 1]->kind === TokenKind::NullsafeArrow)) {
            // `$o->m(args)`: on a cell receiver, through the method-name table (LowerCellObjects::cellTabCall)
            $out[] = Lower::MRES;
            $out[] = Lower::MMSG;
            $out[] = Lower::MMISS;
            $out[] = Lower::MMAGIC;
        }
        return $out;
    }

    /**
     * Does the `)` at token `$i` close a cast (`(int)($x + 1)`)? Not when `(int)` is an argument list: a constant of that name
     * passed to a call whose result is called (`f(INT)($x)`).
     * @param \Lexer\Token[] $toks
     */
    private static function castEnd(array $toks, int $i): bool
    {
        if ($i < 2 || $toks[$i - 2]->kind !== TokenKind::OpenParen
            || \preg_match('/^(int|integer|bool|boolean|float|double|real|string|binary|array|object|unset|void)$/i', $toks[$i - 1]->lexeme) !== 1) {
            return false;
        }
        $before = $i > 2 ? $toks[$i - 3]->kind : '';
        return !\in_array($before, [TokenKind::Identifier, TokenKind::Variable, TokenKind::CloseParen, TokenKind::CloseBracket,
            TokenKind::CloseBrace, TokenKind::StringLiteral], true);
    }

    /**
     * @param \Lexer\Token[] $toks
     * @return string[]
     */
    private static function syntaxHelpers(array $toks, int $i, int $n): array
    {
        $t = $toks[$i];
        $nk = $i + 1 < $n ? $toks[$i + 1]->kind : '';
        if ($t->kind === TokenKind::OpenBrace && $i > 0 && ($toks[$i - 1]->kind === TokenKind::Arrow || $toks[$i - 1]->kind === TokenKind::NullsafeArrow)) {
            // `$o->{expr}(args)` / `$o->{expr}`: a dynamic member, the call through the visibility check (MirFixups)
            return \array_merge(self::DYN, ['__nat_dyn_vis', '__nat_call_meth']);
        }
        if (\in_array($t->kind, [TokenKind::Caret, TokenKind::CaretEquals, TokenKind::Pipe, TokenKind::PipeEquals,
            TokenKind::AmpersandEquals, TokenKind::Tilde], true)) {
            // a bitwise operator may be byte-wise over strings
            return [self::STR_BITOP, self::CELL_BITOP, '__nat_bitop_int', '__nat_cell_bitnot'];
        }
        if ($t->kind === TokenKind::Identifier && $nk === TokenKind::OpenParen && $i + 2 < $n && $toks[$i + 2]->kind === TokenKind::StringLiteral
            && \strtolower(\ltrim($t->lexeme, '\\')) === 'fn_to_ptr') {
            // `fn_to_ptr('f')`: the C callback's body (LowerBuiltins::fnToPtr)
            return [\strtolower(\ltrim(\substr($toks[$i + 2]->lexeme, 1, -1), '\\'))];
        }
        if ($t->kind === TokenKind::StarStar || $t->kind === TokenKind::StarStarEquals) {
            // `**` is `pow` to the front end
            return [self::IPOW, self::POW];
        }
        if ($t->kind === TokenKind::Variable) {
            if ($t->lexeme === '$argv') {
                // LowerPrelude: the script's `$argv` is `__mc_argv()`
                return ['__mc_argv'];
            }
            if ($t->lexeme === '$_SERVER') {
                // LowerSuperglobals: the cell is seeded by `__mc_server()` (and `$_ENV` by `__mc_env_mixed()`)
                return ['__mc_server'];
            }
            if ($t->lexeme === '$_ENV') {
                return ['__mc_env_mixed'];
            }
            if ($t->lexeme === '$') {
                // `$$name` / `${expr}`: ExtractScope compares `strval(name)` against each candidate local
                return ['strval'];
            }
            if ($nk === TokenKind::OpenParen && $i > 0 && ($toks[$i - 1]->kind === TokenKind::Arrow || $toks[$i - 1]->kind === TokenKind::NullsafeArrow)) {
                // `$o->$m(args)`: the callee goes through the visibility check (MirFixups)
                return \array_merge(self::DYN, ['__nat_dyn_vis', '__nat_call_meth']);
            }
            return $nk === TokenKind::OpenParen ? self::DYN_VAR : [];
        }
        if ($t->kind === TokenKind::Ampersand && ($nk === TokenKind::Variable || ($nk === TokenKind::Identifier && $i > 0 && $toks[$i - 1]->kind === TokenKind::Keyword && \strtolower($toks[$i - 1]->lexeme) === 'function'))) {
            // `function &f()`: a by-ref return of a property slot hands out a typed property's box too
            // a reference (`&$o->p`, `= &$x`, a by-ref param): typed-property references' checks (prelude/native/refs.php)
            return ['__nat_tref_assign', '__nat_tref_bind', '__nat_tref_prop', '__nat_tref_step', '__nat_tref_init', self::STR_BITOP];
        }
        if ($t->kind === TokenKind::Ampersand) {
            return [self::STR_BITOP];
        }
        if ($t->kind === TokenKind::Ellipsis) {
            $pk = $i > 0 ? $toks[$i - 1]->kind : '';
            if ($pk === TokenKind::OpenParen && $nk === TokenKind::CloseParen) {
                // a first-class callable `f(...)` of a computed callee
                return self::DYN_ALL;
            }
            return $pk === TokenKind::OpenParen || $pk === TokenKind::Comma || $pk === TokenKind::OpenBracket ? self::DYN_ALL : [];
        }
        if ($t->kind === TokenKind::Keyword && \in_array(\strtolower($t->lexeme), ['require', 'require_once', 'include', 'include_once'], true)) {
            // a path no compile unit names: the run-time data-file reader (Main's `__mc_native_incl_resolve`)
            return ['__mc_require_runtime', 'realpath'];
        }
        if ($t->kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'instanceof' && $nk !== TokenKind::Identifier) {
            // `$x instanceof $cls` / `static::$cls`: the front end's `is_a` with a run-time class (LowerBuiltins)
            return self::REACH['is_a'];
        }
        if ($t->kind === TokenKind::CloseParen && $nk === TokenKind::OpenParen && !self::castEnd($toks, $i)) {
            // `(expr)(args)` / `f()(args)`: the result of an expression is invoked
            return self::DYN;
        }
        if ($t->kind === TokenKind::Identifier) {
            $lw = \strtolower($t->lexeme);
            if (($lw === 'count' || $lw === 'sizeof') && $nk === TokenKind::OpenParen && self::twoArgs($toks, $i + 1, $n)) {
                // LowerExprs: `count($x, $mode)` is the mode walkers
                return ['__mc_count_mode', '__mc_count_recursive'];
            }
            if ($lw === 'stdin' || $lw === 'stdout' || $lw === 'stderr') {
                // LowerPrelude: the constant is `__mc_std_res(n, __mir_stdX())`
                return ['__mc_std_res'];
            }
            if ($lw === '__invoke') {
                return self::DYN;
            }
            if ($lw === 'php_sapi') {
                // LowerPrelude: the PHP_SAPI constant is `php_sapi_name()` (the built-in server answers 'cli-server')
                return ['php_sapi_name'];
            }
            if ($lw === 'getiterator') {
                // a foreach over an aggregate whose getIterator() is not typed an Iterator (LowerObjects::foreachIter)
                return [self::ITER_OF];
            }
            if ($lw === 'reflectionfunction') {
                // its constructor's `__mir_fn_exists` asks the reflection registry (LowerRefl)
                return ['__nat_refl_fn_exists', '__nat_refl_fn_find', '__nat_fn_exists', '__nat_clo_this'];
            }
            if ($lw === 'getpathinfo' || $lw === 'getfileinfo' || $lw === 'openfile') {
                // SplFileInfo's `new $c` over its info / file class: the registry builds it
                return \array_merge(['__nat_new_dyn'], self::REFL_ROUTED);
            }
            if (\str_starts_with($lw, 'reflection')) {
                // reflection roots whole classes: a prelude method among them may `new $c` (SplFileInfo::getFileInfo)
                return \array_merge(['__nat_new_dyn'], self::REFL_ROUTED);
            }
            if ($lw === 'getdoccomment' || $lw === 'getstartline' || $lw === 'getendline' || $lw === 'gettraits' || $lw === 'gettraitnames'
                || $lw === 'isreadonly') {
                // Main's doc-factory trigger: every class's `__mc_cdoc_` decodes its blob (LowerFromAst::synthDocFactories)
                return ['__mc_unser_native', '__mc_unser_ok'];
            }
            if ($lw === 'function_exists' || $lw === 'is_callable') {
                // a runtime name: the closed-world table (LowerRefl::FN_EXISTS)
                return ['__nat_fn_exists'];
            }
            if ($lw === 'bindto' || $lw === 'bind' || $lw === 'call') {
                $pk = $i > 0 ? $toks[$i - 1]->kind : '';
                if ($nk === TokenKind::OpenParen && ($pk === TokenKind::Arrow || $pk === TokenKind::DoubleColon)) {
                    return ['__nat_closure_bind', '__nat_call_dyn'];
                }
            }
            return [];
        }
        if ($t->kind !== TokenKind::Keyword) {
            return [];
        }
        $lw = \strtolower($t->lexeme);
        if ($lw === 'instanceof' && ($nk === TokenKind::Variable || $nk === TokenKind::OpenParen)) {
            // `$x instanceof $t`: is_a of a runtime class (LowerBuiltins)
            return \array_merge(['__nat_is_a_any'], self::REFL_ROUTED);
        }
        if ($lw === 'new' && ($nk === TokenKind::Variable || $nk === TokenKind::OpenParen)) {
            // `new $c(...)` / `new (expr)`: LowerRefl::newDyn
            return \array_merge(['__nat_new_dyn'], self::REFL_ROUTED);
        }
        if ($lw === 'match') {
            return ['__mc_unhandled_match_msg'];
        }
        if ($lw === 'foreach') {
            // over a plain object: EmitLlvmControl rewrites the base to the public-properties array
            // (and a cell subject: its Iterator by one run-time unwrap, LowerCellObjects::cellForeachObj)
            return ['__mc_public_object_vars', 'array_keys', '__nat_obj_scope_view', self::TRAV_ITER, self::ITER_OF];
        }
        if ($lw === 'finally') {
            return ['__mc_finally_chain'];
        }
        if ($lw === 'int') {
            // an int sink (parameter, property, return) a float / string reaches (TypeCheck::intSink)
            return ['__mir_float_int_sink', '__mir_string_int_sink'];
        }
        return [];
    }
}
