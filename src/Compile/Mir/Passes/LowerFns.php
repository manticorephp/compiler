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
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Parser\Ast\Program;

/**
 * Functions, closures and callables: signatures, default-arg filling, capture
 * analysis, the invoke path.
 *
 * A trait on the one {@see LowerFromAst} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait LowerFns
{
    private function lowerFunction(\Parser\Ast\FunctionDecl $decl): FunctionDef
    {
        if ($decl->body === null && $decl->lazyBody !== null) {
            $lazy = $decl->lazyBody;
            $decl->body = \Parser\Parser::materializeLazyBody($lazy);
            $decl->lazyBody = null;
        }
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        $this->constCallables = [];
        $this->setCurrentLowerParams($decl->params, $decl->returnType, (bool)($decl->returnsByRef ?? false));
        $this->scanStableCallables($decl->body->statements);
        $prevGuardLocals = $this->guardLocals;
        $this->noteGuardHelper('f:' . $decl->name, $this->bareName($decl->name), $decl->body);
        $this->guardLocals = $this->computeGuardLocals($decl->params, $decl->body);
        // `#[RefOut('a', 'b')]` names the pure-output by-ref params (portable
        // across .sig + self-host parse); `@param-out T $x` is the PHPStan-side
        // equivalent.
        $refOutNames = $this->refOutParamNames($decl->attributes);
        $cellArgNames = $this->cellArgParamNames($decl->attributes);
        // Parameter defaults lower under the function itself: their undeclared names run only when it does.
        $prevFnSym = $this->currentFnSym;
        $this->currentFnSym = $decl->name;
        $this->currentLowerFn = $decl->name;
        $params = [];
        foreach ($decl->params as $p) {
            $isVariadic = (bool)($p->variadic ?? false);
            // `T ...$xs` collects trailing args into a vec[T] the callee
            // sees as a single vec param (caller packs at the call site).
            $outType = $this->docTagType($decl->docComment, '@param-out', $p->name);
            $effHint = $this->observedCallableParam($p) ? 'mixed' : $this->effectiveHint(
                $p->typeHint,
                $outType ?? $this->paramDocType($decl->docComment, $p),
            );
            $pt = $isVariadic
                ? $this->variadicPackType($p)
                : $this->lowerParamType($effHint);
            $fp = new Param(
                name: $p->name,
                type: $pt,
                byRef: $this->paramBindsByRef($p),
                variadic: $isVariadic,
                default: $p->default !== null ? ConstFold::foldOne($this->lowerExpr($p->default)) : null,
            );
            $fp->arrayHinted = $this->isBareArrayHint($p->typeHint) || $this->isBareArrayHint($effHint) || $pt->isArray();
            $fp->nullHinted = $this->isNullableHint($p->typeHint);
            $fp->docOnly = ($p->typeHint === null || $p->typeHint === '') && !($p->variadic ?? false) && $pt->isArray();
            $fp->refPack = $this->paramIsRefPack($p);
            // A VARIADIC pack is genuinely 0..n — its vec is the compiler's own
            // and its keys are not in question.
            $fp->docList = !$isVariadic && $this->isElemOnlyArrayDoc($effHint);
            $fp->docElemClaim = !$isVariadic && $this->isDocElemClaim($p->typeHint, $effHint, $pt);
            $fp->docClaim = $fp->docElemClaim ? $pt : null;
            $fp->docClassClaim = $this->isDocClassClaim($p->typeHint, $pt, $fp->byRef, $isVariadic);
            $fp->refOut = $outType !== null || isset($refOutNames[$p->name])
                || $this->paramHasRefOutAttr($p);
            $fp->cellArg = isset($cellArgNames[$p->name]) || $this->paramHasCellArgAttr($p);
            $fp->nullRejectHint = self::nullRejectHint($p);
            $params[] = $fp;
        }
        // A synthesized parameter-default factory lowers in its declaring class's scope.
        $this->currentLowerClass = $this->synthFnScope[$decl->name] ?? \Compile\Native\NativeLib::$scope[$decl->name] ?? '';
        $this->currentTypeParams = [];
        $this->currentLowerFn = $decl->name;
        if ($decl->span->file !== '') { $this->module->loweringFile = $decl->span->file; }
        // FFI: `#[Symbol('cSym')]` makes this a thin extern forward — the
        // body (a stock-PHP fallback like `$GLOBALS['argc']`) is never
        // lowered; EmitLlvm emits a wrapper that calls the C symbol.
        $ffiSymbol = $this->ffiSymbolOf($decl->attributes);
        if ($ffiSymbol !== null) {
            $fn = new FunctionDef(
                name: $decl->name,
                params: $params,
                returnType: $this->lowerTypeHint($decl->returnType),
                body: new Block([], Type::void()),
                returnsByRef: false,
            );
            $fn->ffiSymbol = $ffiSymbol;
            $fn->ffiWeak = $this->ffiIsWeak($decl->attributes);
            $fn->ffiLibrary = $this->ffiLibraryOf($decl->attributes);
            $fn->ffiVariadicFixed = $this->ffiVariadicFixed(
                $decl->attributes, \count($decl->params), $decl->span, $decl->name);
            // A PARAMETER-level `#[Ffi\CType]` names the C prototype's own type
            // for that argument; the PHP hint is only the fallback, and `int`
            // cannot distinguish C's char/short/int/long. Getting it right
            // matters most for a VARIADIC arg, where the callee's `va_arg(ap, T)`
            // reads a fixed width off the stack rather than a register the ABI
            // was free to leave dirty.
            $ctypes = [];
            foreach ($decl->params as $p) {
                $where = 'parameter $' . $p->name . ' of ' . $decl->name . '()';
                $tok = $this->paramCTypeToken($p, $where);
                $llvm = '';
                if ($tok !== '') {
                    $llvm = $this->ffiResolveCType($tok, $p->typeHint, false,
                        $where, $p->span);
                }
                $ctypes[] = $llvm !== '' ? $llvm : $this->ffiCType($p->typeHint);
            }
            $fn->ffiParamCTypes = $ctypes;
            // A FUNCTION-level `#[Ffi\CType]` states the C RETURN's real type,
            // which the PHP hint cannot: `int` covers C's char/short/int/long
            // alike, and the wrapper has to know the width to extend correctly.
            // Without it a C function returning -1 in w0 (`mov w0, #-1` zeroes
            // the top half) reads as 4294967295 through an i64 declare.
            $retTok = $this->ffiCTypeToken($decl->attributes,
                $decl->name . '()', $decl->span);
            $retLlvm = '';
            if ($retTok !== '') {
                $retLlvm = $this->ffiResolveCType($retTok, $decl->returnType, true,
                    $decl->name . '()', $decl->span);
            }
            $fn->ffiRetCType = $retLlvm !== ''
                ? $retLlvm
                : $this->ffiCType($decl->returnType);
            $fn->ffiRetUnsigned = $retLlvm !== ''
                && \Compile\Mir\FfiCTypes::isUnsigned($retTok);
            // The declaration table keeps this object for call-site metadata
            // (parameters/defaults), but no later lowering path needs the
            // already-consumed AST body. Release it before returning so large
            // free-function files do not remain rooted through fnDecls.
            $decl->body = null;

            $this->currentFnSym = $prevFnSym;
            $this->guardLocals = $prevGuardLocals;
            return $fn;
        }
        $savedSawYield = $this->sawYield;
        $this->sawYield = false;
        $savedSawFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = false;
        $loweredBody = $this->withIntToFloatPrologue($this->lowerBlockNode($decl->body), $decl->params);
        $isGen = $this->sawYield;
        $this->sawYield = $savedSawYield;
        $usesFuncArgs = $this->sawFuncArgs;
        $this->sawFuncArgs = $savedSawFuncArgs;
        if ($usesFuncArgs) {
            $loweredBody = $this->withFuncArgsPrologue($loweredBody, \count($params));
        }
        $fn = new FunctionDef(
            name: $decl->name,
            params: $params,
            returnType: $this->lowerTypeHint($this->effectiveReturnHint(
                $decl->returnType,
                ($decl->returnsByRef ?? false) ? null : $this->docTagType($decl->docComment, '@return', ''),
            )),
            body: $loweredBody,
            returnsByRef: !$isGen && (bool)($decl->returnsByRef ?? false),
        );
        $fn->isGenerator = $isGen;
        $fn->yieldsByRef = $isGen && (bool)($decl->returnsByRef ?? false);
        $fn->usesFuncArgs = $usesFuncArgs;
        $fn->returnArrayHinted = $this->isBareArrayReturnHint($decl->returnType);
        $fn->returnNullHinted = $this->isNullableHint($decl->returnType);
        $fn->returnHint = (string)($decl->returnType ?? '');
        $this->recordClassTemplate($fn, $decl->docComment, $decl->params);
        if ($fn->isGenerator) {
            // A generator CALL returns a Generator (its frame ptr); type it so
            // foreach / InferTypes route through the iterator-protocol path.
            // Keep a declared `: Generator<V>` element as the seed; InferTypes
            // refines it from the yield expressions.
            $declared = $fn->returnType;
            $elem = $declared->isGenerator() ? $declared->element : null;
            $fn->returnType = Type::generator($elem);
        }
        // fnDecls remains available for names, parameter metadata and default
        // argument filling; the lowered body itself is no longer needed.
        $decl->body = null;

        $this->currentFnSym = $prevFnSym;
        $this->guardLocals = $prevGuardLocals;
        return $fn;
    }

    /**
     * The hint of a parameter that refuses null — `string`, `int`, `float` or `bool`,
     * with no null default — else '' ({@see \Parser\Ast\Param::$nullRejectHint}).
     */
    private static function nullRejectHint(\Parser\Ast\Param $p): string
    {
        $h = \strtolower(\trim($p->typeHint ?? ''));
        if ($h === '' || $p->byRef || $p->variadic) { return ''; }
        if ($p->default instanceof \Parser\Ast\Expr && $p->default->kind === 'NullLiteral') { return ''; }
        // ponytail: a single scalar only — a stdlib union (`int|string $key`) is often narrower than php's `mixed`.
        return $h === 'string' || $h === 'int' || $h === 'float' || $h === 'bool' ? $h : '';
    }

    /**
     * Build a SIGNATURE-ONLY {@see FunctionDef} from a bundled-stdlib decl:
     * params (with defaults, for call-site filling) + return type, but an
     * empty body. EmitLlvm renders it as a `declare`; the body comes from the
     * linked stdlib.o. The body is deliberately never lowered — that avoids
     * both the per-program-merge codegen hazard and any output bloat.
     */
    private function lowerFunctionSignature(\Parser\Ast\FunctionDecl $decl): FunctionDef
    {
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        $this->currentLowerClass = '';
        $this->currentTypeParams = [];
        $this->currentLowerFn = $decl->name;
        $prevFnSym = $this->currentFnSym;
        $this->currentFnSym = $decl->name;
        if ($decl->span->file !== '') { $this->module->loweringFile = $decl->span->file; }
        // `#[RefOut('a', 'b')]` on the function names its pure-output by-ref
        // params (survives the .sig + self-host parse; a param-position marker
        // does not). `@param-out T $x` is the PHPStan-compatible equivalent.
        $refOutNames = $this->refOutParamNames($decl->attributes);
        $cellArgNames = $this->cellArgParamNames($decl->attributes);
        $params = [];
        foreach ($decl->params as $p) {
            $isVariadic = (bool)($p->variadic ?? false);
            // EXTERN sig (from the stdlib .sig): an EMPTY type ("") means the
            // stdlib ERASED it to unknown (a genuine `mixed` serializes as
            // "mixed" → cell). Lower it to UNKNOWN via lowerTypeHint, NOT
            // lowerParamType (whose null→cell default makes the CALLER box an
            // array arg to a cell while the raw-walking stdlib callee reads it
            // as a plain array pointer → tag deref SIGSEGV: array_key_exists /
            // array_slice on a concrete assoc). A user function's own untyped
            // param still routes through lowerParamType (mixed) elsewhere.
            // `@param-out T $x` (PHPStan's ref-out tag) both types the OUT value
            // and marks the param `#[RefOut]` — and, unlike a param attribute,
            // survives the interface `.sig`, so it is the portable signal.
            $outType = $this->docTagType($decl->docComment, '@param-out', $p->name);
            $pt = $isVariadic
                ? $this->variadicPackType($p)
                : $this->lowerTypeHint($this->effectiveHint(
                    $p->typeHint,
                    $outType ?? $this->paramDocType($decl->docComment, $p),
                ));
            $fnp = new Param(
                name: $p->name,
                type: $pt,
                byRef: $this->paramBindsByRef($p),
                variadic: $isVariadic,
                default: $p->default !== null ? ConstFold::foldOne($this->lowerExpr($p->default)) : null,
            );
            $fnp->refOut = $outType !== null || isset($refOutNames[$p->name]);
            $fnp->refPack = $this->paramIsRefPack($p);
            // The `.sig`-carried CellArg flag (declsFromJson set $p->cellArg) is
            // the cross-module signal: a consumer sees only the interface, so this
            // is how fputcsv's element-consuming `$fields` reaches the caller.
            $fnp->cellArg = $this->paramCellArg($p) || isset($cellArgNames[$p->name]);
            $fnp->nullRejectHint = $p->nullRejectHint;
            $fnp->nullHinted = $this->isNullableHint($p->typeHint);
            $params[] = $fnp;
        }
        $ext = new FunctionDef(
            name: $decl->name,
            params: $params,
            returnType: $this->lowerTypeHint($this->effectiveReturnHint(
                $decl->returnType,
                ($decl->returnsByRef ?? false) ? null : $this->docTagType($decl->docComment, '@return', ''),
            )),
            body: new Block([], Type::void()),
            returnsByRef: (bool)($decl->returnsByRef ?? false),
        );
        $ext->returnArrayHinted = $this->isBareArrayReturnHint($decl->returnType);
        $this->currentFnSym = $prevFnSym;
        return $ext;
    }

    /**
     * True for a function name that {@see Passes\EmitLlvmBuiltins::emitBuiltin}
     * emits inline. Such a name must NOT be registered as a stdlib extern: the
     * builtin intercepts the call (so the extern declare would be dead) and,
     * worse, registering it would change default-arg filling at every call
     * site. Mirrors the emitBuiltin if-chain — keep in sync.
     */
    /**
     * A name `emitBuiltin` handles inline that {@see isCodegenBuiltin} does NOT
     * list — the two sets differ on purpose. isCodegenBuiltin decides whether to
     * skip injecting a stdlib extern; this one answers the different question
     * `function_exists` asks: will a call to this name resolve at all?
     *
     * Without it `function_exists('floor')`, `('var_dump')`, `('explode')`,
     * `('json_encode')` and forty others answered FALSE for functions that
     * plainly work, because a builtin is emitted inline and so is declared
     * nowhere. That is exactly the predicate the polyfill idiom tests.
     *
     * Internal names (`__mir_*`, `__mc_*`, `manticore_*`) are left out: nobody
     * writes them in a function_exists guard. `tools/audit/calibrate.sh` gates
     * the union of the two lists against the real dispatch, so adding a builtin
     * without updating one of them fails there rather than here.
     */
    /**
     * Function names the PRELUDE declares, whether or not this program pulled
     * the file in.
     *
     * The prelude is DEMAND-GATED on a mention that looks like use, and a name
     * appearing only inside `function_exists('x')` deliberately does not
     * count — injecting a whole prelude file because someone asked after it
     * would undo the gating. But then the answer must not be derived from
     * whether injection happened, or `function_exists('ob_start')` says false
     * in a program that would run ob_start perfectly well the moment it called
     * it. It measured its own gate. 23 names answered wrong that way, the whole
     * header/session/ob/error-handler surface among them.
     *
     * Answering true here is safe in the direction that matters: a program that
     * goes on to CALL the name makes a real mention, which injects the file.
     *
     * Hardcoded rather than scanned: listing prelude/ from inside the compiled
     * binary would add a cold-seed bootstrap dependency. `tools/audit/calibrate.sh`
     * derives this set from prelude/*.php and fails on drift — hardcode at
     * runtime, derive at gate time, the same contract {@see isEmitterInlineName}
     * has.
     */
    /** Whether the prelude declares $n (see {@see preludeProvidedNames}). */
    private function isPreludeProvidedName(string $n): bool
    {
        foreach ($this->preludeProvidedNames() as $k) {
            if ($k === $n) { return true; }
        }
        return false;
    }

    /** @return string[] */
    private function preludeProvidedNames(): array
    {
        return [
            'array_all', 'array_any', 'array_change_key_case', 'array_chunk', 'array_combine',
            'array_count_values', 'array_diff', 'array_diff_assoc', 'array_diff_key', 'array_diff_uassoc',
            'array_diff_ukey', 'array_fill_keys', 'array_filter', 'array_find', 'array_find_key',
            'array_flip', 'array_intersect', 'array_intersect_assoc', 'array_intersect_key', 'array_intersect_uassoc',
            'array_intersect_ukey', 'array_map', 'array_merge', 'array_merge_recursive', 'array_pad',
            'array_product', 'array_push', 'array_rand', 'array_reduce', 'array_replace',
            'array_replace_recursive', 'array_reverse', 'array_slice', 'array_splice', 'array_sum',
            'array_udiff', 'array_udiff_assoc', 'array_udiff_uassoc', 'array_uintersect', 'array_uintersect_assoc',
            'array_uintersect_uassoc', 'array_unique', 'array_walk', 'array_walk_recursive', 'arsort',
            'asort', 'assert', 'class_implements', 'date_add', 'date_create',
            'date_create_from_format', 'date_create_immutable', 'date_date_set', 'date_diff', 'date_format',
            'date_interval_create_from_date_string', 'date_interval_format', 'date_isodate_set', 'date_modify', 'date_offset_get',
            'date_parse', 'date_parse_from_format', 'date_sub', 'date_time_set', 'date_timestamp_get',
            'date_timestamp_set', 'date_timezone_get', 'date_timezone_set', 'error_get_last', 'error_reporting',
            'explode', 'get_declared_classes', 'get_declared_interfaces', 'get_declared_traits', 'get_defined_constants',
            'getopt', 'header', 'header_remove', 'headers_list', 'headers_sent',
            'http_response_code', 'is_uploaded_file', 'iterator_apply', 'iterator_count', 'iterator_to_array',
            'krsort', 'ksort', 'move_uploaded_file', 'ob_clean', 'ob_end_clean',
            'ob_end_flush', 'ob_flush', 'ob_get_clean', 'ob_get_contents', 'ob_get_flush',
            'ob_get_length', 'ob_get_level', 'ob_get_status', 'ob_implicit_flush', 'ob_list_handlers',
            'ob_start', 'pack', 'register_shutdown_function', 'restore_error_handler', 'restore_exception_handler',
            'rsort', 'serialize', 'session_abort', 'session_cache_expire', 'session_cache_limiter',
            'session_commit', 'session_create_id', 'session_decode', 'session_destroy', 'session_encode',
            'session_gc', 'session_get_cookie_params', 'session_id', 'session_module_name', 'session_name',
            'session_regenerate_id', 'session_register_shutdown', 'session_reset', 'session_save_path', 'session_set_cookie_params',
            'session_set_save_handler', 'session_start', 'session_status', 'session_unset', 'session_write_close',
            'set_error_handler', 'set_exception_handler', 'setcookie', 'setrawcookie', 'shuffle',
            'sort', 'spl_autoload_functions', 'spl_autoload_register', 'spl_autoload_unregister', 'str_split',
            'timezone_location_get', 'timezone_name_get', 'timezone_offset_get', 'timezone_open', 'timezone_transitions_get',
            'uasort', 'uksort', 'unpack', 'unserialize', 'usort',
        ];
    }

    /** Whether $n is emitted inline (see {@see emitterInlineNames}). */
    private function isEmitterInlineName(string $n): bool
    {
        foreach ($this->emitterInlineNames() as $k) {
            if ($k === $n) { return true; }
        }
        return false;
    }

    /** @return string[] */
    private function emitterInlineNames(): array
    {
        return [
            'acos', 'array_first', 'array_key_first', 'array_key_last',
            'array_keys', 'array_last', 'array_values', 'acosh', 'asin', 'asinh', 'atan', 'atanh', 'expm1', 'log1p',
            'atan2', 'ceil', 'cos', 'cosh', 'debug_backtrace', 'deg2rad',
            'exp', 'explode', 'floor', 'flush', 'fmod',
            'func_get_arg', 'func_get_args', 'func_num_args', 'hypot',
            'int_to_ptr', 'is_numeric', 'json_decode', 'json_encode', 'log',
            'log10', 'peek_f64', 'peek_i16', 'peek_i32', 'peek_i64', 'peek_i8',
            'peek_u16', 'peek_u32', 'peek_u8', 'pi', 'poke_f64', 'poke_i16', 'poke_i32',
            'poke_i64', 'poke_i8', 'print_r', 'ptr_offset',
            'ptr_to_int', 'rad2deg', 'round', 'sin', 'sinh', 'sqrt', 'tan',
            'tanh', 'var_dump',
            'array_key_exists', 'in_array', 'array_is_list', 'range', 'strrev', 'json_validate',
            'substr_count', 'class_alias',
        ];
    }

    private function isCodegenBuiltin(string $name): bool
    {
        $n = \strtolower($name);
        $pos = \strrpos($n, '\\');
        if ($pos !== false) { $n = \substr($n, $pos + 1); }
        return $n === 'strlen' || $n === 'count' || $n === 'sizeof'
            || $n === 'ord' || $n === 'chr' || $n === 'abs' || $n === 'pow'
            || $n === 'intdiv'
            || $n === 'intval' || $n === 'floatval'
            || $n === 'is_null' || $n === 'is_int' || $n === 'is_integer'
            || $n === 'is_long' || $n === 'is_string' || $n === 'is_float'
            || $n === 'is_double' || $n === 'is_bool' || $n === 'is_array'
            || $n === 'is_object' || $n === 'is_callable'
            || $n === 'gettype' || $n === 'get_debug_type'
            || $n === 'min' || $n === 'max' || $n === 'dechex'
            || $n === 'strcspn'
            || $n === '__float_bits' || $n === '__ugt' || $n === '__ryu_msp'
            || $n === 'substr' || $n === 'str_repeat'
            || $n === 'str_from_buffer' || $n === 'cstr_to_str' || $n === 'str_bytes'
            || $n === '__mir_stdin' || $n === '__mir_stdout' || $n === '__mir_stderr'
            || $n === '__mir_argc' || $n === '__mir_argv_at' || $n === '__mir_to_cell'
            || $n === '__mir_env_count' || $n === '__mir_env_at'
            || $n === '__mir_clock_ns' || $n === '__mc_pool_start'
            || $n === 'strtolower' || $n === 'strtoupper' || $n === 'strpos' || $n === 'stripos'
            || $n === 'implode' || $n === 'join'
            || $n === 'sprintf' || $n === 'printf'
            || $n === 'exit' || $n === 'die' || $n === 'error_log'
            || $n === 'gc_collect_cycles' || $n === 'gc_disable' || $n === 'gc_enable' || $n === 'gc_enabled' || $n === '__mc_gc_roots' || $n === 'spl_object_id' || $n === '__mc_obj_addr' || $n === '__mc_array_id'
            || $n === 'get_class' || $n === 'array_pop' || $n === 'array_shift'
            || $n === 'array_unshift' || $n === 'addslashes' || $n === 'getenv'
            || $n === 'putenv' || $n === '__mir_fn_exists'
            || $n === 'get_object_vars' || $n === 'var_export'
            || $n === 'class_exists' || $n === 'enum_exists'
            || $n === 'interface_exists' || $n === 'trait_exists'
            || $n === 'method_exists' || $n === 'property_exists'
            || $n === 'is_a' || $n === 'is_subclass_of'
            || $n === 'get_parent_class' || $n === 'get_class_methods'
            // The internal-pointer family. They read/write the cursor in the
            // array header, so they cannot be PHP helpers — and `reset`/`end`
            // are no longer stdlib functions for exactly that reason.
            || $n === 'current' || $n === 'pos' || $n === 'key'
            || $n === 'next' || $n === 'prev' || $n === 'reset' || $n === 'end'
            || $n === '__mir_float_repr';
    }

    /**
     * A closure param's default, lowered in the scope that declared it:
     * `$defaultScope` names the class of a forwarded method (`C::m(...)`,
     * `$o->m(...)`), whose `self::X` default is that class's, not the
     * caller's; null keeps the lexical scope of a closure literal.
     */
    private function lowerParamDefault(\Parser\Ast\Param $p, ?string $defaultScope): ?Node
    {
        if ($p->default === null) { return null; }
        if ($defaultScope === null || $defaultScope === '') { return ConstFold::foldOne($this->lowerExpr($p->default)); }
        $saved = $this->currentLowerClass;
        $this->currentLowerClass = $defaultScope;
        $d = ConstFold::foldOne($this->lowerExpr($p->default));
        $this->currentLowerClass = $saved;
        return $d;
    }

    /** The type `$this` has in a closure made here: the enclosing class, unknown where `$this` is only bound later. */
    private function lowerThisType(bool $isStatic): Type
    {
        $late = !$isStatic && !$this->currentLowerFnHasThis && !$this->bindLateThis;
        return $this->currentLowerClass !== '' && !$late ? Type::obj($this->currentLowerClass) : Type::unknown();
    }

    /**
     * @param string[]            $capNames
     * @param \Parser\Ast\Param[] $declParams
     * @param array<string,bool>  $capByRef  capture name → by-reference?
     */
    private function finishClosure(array $capNames, array $declParams, Block $body, ?string $retHint, array $capByRef = [], bool $isGenerator = false, bool $returnsByRef = false, bool $usesFuncArgs = false, ?string $defaultScope = null, bool $forwardsErasedArray = false, bool $isStatic = false): Node
    {
        // A closure / arrow fn in an instance method auto-binds `$this`
        // (PHP semantics — no `use ($this)` needed). If the body reads it
        // and it isn't already captured, prepend it so the closure fn gets
        // a `this` param; type it to the enclosing class so `$this->prop`
        // resolves inside the closure.
        $thisType = $this->lowerThisType($isStatic);
        $hasThis = false;
        foreach ($capNames as $cn) { if ($cn === 'this') { $hasThis = true; } }
        // A reflecting program also binds `$this` into a closure that never reads it,
        // as php does: ReflectionFunction::getClosureThis() answers from the env.
        $bindThis = ($this->includeReflection || $this->includeVarDump) && $this->currentLowerFnHasThis && !$isStatic
            && $this->currentLowerClass !== '';
        if (!$hasThis && ($bindThis || $this->nodeReadsThis($body))) {
            $prepended = ['this'];
            foreach ($capNames as $cn) { $prepended[] = $cn; }
            $capNames = $prepended;
        }
        $id = $this->allocClosureId();
        $fnName = '__closure_' . (string)$id;
        if ($this->lastClosureFrame !== '' && $this->diags !== null) { $this->diags->fnAlias[$this->lastClosureFrame] = $fnName; }
        $this->lastClosureFrame = '';
        $params = [];
        // A by-value capture the body writes THROUGH (append, element store,
        // array_pop($x), …) arrives borrowed: the environment keeps its own
        // count, and a copy-on-write on the borrowed name would take it. The body
        // works on a local of the same name instead, which owns its share.
        $mutated = $isGenerator ? [] : \Compile\Mir\VecCopyOnAssign::mutatedLocalsAnyType($body);
        $capCopies = [];
        foreach ($capNames as $cn) {
            $ptype = $cn === 'this' ? $thisType : Type::unknown();
            $pname = $cn;
            if ($cn !== 'this' && !($capByRef[$cn] ?? false) && isset($mutated[$cn]) && !$this->enclosingArrayName($cn)) {
                $pname = '__cap_' . $cn;
                $capCopies[] = new StoreLocal($cn, new LoadLocal($pname, Type::unknown()), Type::unknown());
            }
            // A by-ref capture is passed (and unpacked) as a slot address —
            // mark the param byRef so the closure body derefs it (refLocals).
            $capP = new Param(name: $pname, type: $ptype, byRef: $capByRef[$cn] ?? false, variadic: false);
            // A by-value capture of an array param is the env's word: the prologue copies it (php re-copies per call) when the body stores into it. The erased type says nothing, the enclosing hint does.
            if (!$capP->byRef && $this->enclosingArrayName($cn)) {
                $capP->arrayHinted = true;
            }
            $params[] = $capP;
        }
        if ($capCopies !== []) {
            $body = new Block(\array_merge($capCopies, $body->stmts), $body->type);
        }
        // Made straight in a static method and never bound, `$this` is null: php's Error, not a null access.
        // ponytail: checked on entry, so a body that only sometimes reads `$this` throws on every unbound call.
        if (!$isStatic && !$this->currentLowerFnHasThis && !$this->bindLateThis && $this->lowerClosureDepth === 0
            && $this->currentLowerClass !== '' && ($capNames[0] ?? '') === 'this') {
            $guard = new If_(new Not_(new LoadLocal('this', Type::unknown())),
                new Block([$this->throwErrorExpr('Using $this when not in object context')], Type::void()), null);
            $body = new Block(\array_merge([$guard], $body->stmts), $body->type);
        }
        foreach ($declParams as $p) {
            $cp = new Param(
                name: $p->name,
                // Untyped closure param → cell (NOT unknown), matching a regular
                // untyped param. The uniform closure ABI passes every arg as a
                // tagged cell (so a dynamic `callable` dispatch works), so an
                // untyped param must carry the tag; an unknown-typed param would
                // read the raw bits and a string arg renders as its pointer. A
                // variadic is ONE vec param, as for a named function.
                type: ($p->variadic ?? false)
                    ? $this->variadicPackType($p)
                    : $this->lowerParamType($p->typeHint),
                byRef: $this->paramBindsByRef($p),
                variadic: (bool)($p->variadic ?? false),
                // The call site pads an omitted trailing param from this: the
                // closure ABI carries no arity, so without it the entry read
                // whatever the register held.
                default: $this->lowerParamDefault($p, $defaultScope),
            );
            // The entry masks a bare-`array` param to its payload and copies it
            // when the body mutates it, as a named function's does: a cell
            // argument (`$f(mk())` with `mk(): mixed`) otherwise reached the
            // COW as a tagged word.
            $cp->arrayHinted = $this->isBareArrayHint($p->typeHint) || $cp->type->isArray();
            $cp->nullHinted = $this->isNullableHint($p->typeHint);
            $cp->refPack = $this->paramIsRefPack($p);
            $params[] = $cp;
        }
        $retType = $this->lowerTypeHint($retHint);
        if ($isGenerator) {
            // A generator closure CALL returns a Generator (its frame ptr);
            // type it so foreach / InferTypes route the iterator protocol.
            $elem = $retType->isGenerator() ? $retType->element : null;
            $retType = Type::generator($elem);
        }
        // `fn &()` / `function &()` returns by reference like the named form.
        // The callee half was always in place — {@see EmitLlvmModule::emitReturn}
        // yields `byRefAddrOf($v)` BEFORE the uniform-closure-ABI boxing — and
        // `$this->sigs->returnsByRef['__closure_N']` is recorded for every
        // FunctionDef, so what was missing sat at the CALL site: the invoke
        // return unboxed unconditionally ({@see EmitLlvmCalls::emitClosureStructInvoke}).
        $clFn = new FunctionDef(
            name: $fnName,
            params: $params,
            returnType: $retType,
            body: $body,
            returnsByRef: !$isGenerator && $returnsByRef,
        );
        $clFn->isGenerator = $isGenerator;
        $clFn->yieldsByRef = $isGenerator && $returnsByRef;
        $clFn->usesFuncArgs = $usesFuncArgs;
        $hasArrayReturnHint = $this->isBareArrayReturnHint($retHint);
        $clFn->returnArrayHinted = $forwardsErasedArray || $hasArrayReturnHint;
        if ($hasArrayReturnHint) {
            $clFn->returnHint = (string)$retHint;
            $clFn->returnNullHinted = $this->isNullableHint($retHint);
        }
        $this->module->addFunction($clFn);
        $this->module->closureCaptures[$fnName] = \count($capNames);
        if ($this->currentLowerClass === '') { $this->module->unscopedClosures[$fnName] = true; }
        if ($this->includeReflection) {
            $this->module->reflClosureMeta[$fnName] = $this->closureMethodMeta($fnName, $declParams, $retHint);
            $this->module->closureCapNames[$fnName] = $capNames;
            $this->queueClosureFactories($fnName, $declParams);
        }
        // Record whether capture slot 0 is `$this` — Closure::bind/->bindTo/
        // ->call inject the bound object there (see emit). Prepended first, so
        // it is always struct slot 1.
        $this->module->closureHasThis[$fnName] = ($capNames[0] ?? '') === 'this';
        $this->lastClosureShape = [$id, $capNames];
        return $this->closureValue($id, $capNames, $capByRef);
    }

    /**
     * The `Closure_` value of closure `$id`: its captures read in the scope being lowered.
     * @param string[]           $capNames
     * @param array<string,bool> $capByRef
     */
    private function closureValue(int $id, array $capNames, array $capByRef): Closure_
    {
        $fnName = '__closure_' . (string)$id;
        $thisType = $this->lowerThisType(false);
        $captures = [];
        $captureByRef = [];
        foreach ($capNames as $cn) {
            // (made straight in a static method there is no `$this` either; nested in a closure it takes that one's)
            if ($cn === 'this' && ($this->currentLowerClass === '' || $this->bindLateThis
                || (!$this->currentLowerFnHasThis && $this->lowerClosureDepth === 0))) {
                // A top-level closure that reads `$this` has no enclosing object
                // to capture — the slot is a LATE-BOUND placeholder filled by
                // Closure::bind / ->bindTo / ->call. Capture NULL (0) so no
                // dangling `$this` read is emitted at the definition site.
                $captures[] = new NullConst(Type::unknown());
                $captureByRef[] = false;
                continue;
            }
            $ctype = $cn === 'this' ? $thisType : Type::unknown();
            $captures[] = new LoadLocal($cn, $ctype);
            $captureByRef[] = $capByRef[$cn] ?? false;
        }
        return new Closure_($id, $captures, Type::obj($fnName), $captureByRef);
    }

    /**
     * A closure literal's declared shape (captures excluded) as a {@see MethodMeta},
     * so `ReflectionFunction($closure)` reuses the method row emission.
     *
     * @param \Parser\Ast\Param[] $declParams
     */
    private function closureMethodMeta(string $fnName, array $declParams, ?string $retHint): \Compile\Mir\MethodMeta
    {
        $params = [];
        foreach ($declParams as $p) {
            $params[] = new \Compile\Mir\ParamMeta(
                $p->name,
                $p->typeHint === null ? '' : $p->typeHint,
                $p->default !== null,
                $p->byRef,
                $p->variadic,
                '', $this->attrNames($p->attributes), $p->docComment ?? '');
        }
        return new \Compile\Mir\MethodMeta(
            $fnName, 'public', false, false, false,
            $retHint === null ? '' : $retHint, $params, [], '');
    }

    /**
     * The attribute and default-value factories of a closure's parameters, deferred
     * until the program is known to reflect a computed name ({@see collectReflFnNames}).
     * The site key is `<__closure_N>_<position>`, what the row emission rebuilds.
     *
     * @param \Parser\Ast\Param[] $declParams
     */
    private function queueClosureFactories(string $fnName, array $declParams): void
    {
        $out = [];
        $pi = -1;
        foreach ($declParams as $p) {
            $pi = $pi + 1;
            if ($p->attributes !== []) {
                $this->attrFactoriesFor('', 'a', $fnName . '_' . (string)$pi, $p->attributes, $out);
            }
            if ($p->default !== null) {
                $dbody = new \Parser\Ast\Block([
                    \Parser\Ast\Stmt::return_(
                        \Parser\Ast\Expr::call('__mir_to_cell', [$p->default], $p->default->span),
                        $p->default->span),
                ]);
                $out[] = new \Parser\Ast\FunctionDecl(
                    \Compile\Mir\Passes\ReflectSynth::paramDefaultFn('', $fnName, $pi),
                    [], 'mixed', $dbody, $p->default->span);
            }
        }
        foreach ($out as $fd) {
            $this->closureReflFactories[] = $fd;
            $this->closureReflFactoryScope[] = $this->currentLowerClass;
        }
    }

    /**
     * The id behind `__closure_<id>`. A user closure takes the next counter
     * value. A prelude closure's id is derived from where it is written
     * (enclosing class, function, ordinal) and lives above 2^53, far past any
     * counter: the counter runs through the prelude first, so a counter id
     * would shift with the set of injected prelude files and the same prelude
     * body would name a different closure in every program.
     */
    private function allocClosureId(): int
    {
        if (!$this->lowerInPrelude) {
            $scope = $this->currentLowerFile . '|' . $this->currentLowerClass . '::' . $this->currentLowerFn;
            $ord = $this->userClosureOrd[$scope] ?? 0;
            $this->userClosureOrd[$scope] = $ord + 1;
            $id = 281474976710656 + (int)\hexdec(\substr(\sha1($scope . '#' . (string)$ord), 0, 12));
            while (isset($this->userClosureIds[$id])) { $id = $id + 1; }
            $this->closureDisplay['__closure_' . (string)$id] = '__closure_' . (string)\count($this->userClosureIds);
            $this->module->closureDisplay['__closure_' . (string)$id] = $this->closureDisplay['__closure_' . (string)$id];
            $this->userClosureIds[$id] = true;
            return $id;
        }
        $scope = $this->currentLowerClass . '::' . $this->currentLowerFn;
        $ord = $this->preludeClosureOrd[$scope] ?? 0;
        $this->preludeClosureOrd[$scope] = $ord + 1;
        $id = 9007199254740992 + (int)\hexdec(\substr(\sha1($scope . '#' . (string)$ord), 0, 13));
        while (isset($this->preludeClosureIds[$id])) { $id = $id + 1; }
        $this->preludeClosureIds[$id] = true;
        return $id;
    }

    /**
     * Assemble a closure value: leading capture params (`$capNames`, bound to
     * `$capVals`) followed by the call params, with body `return <callNode>`.
     * Used by the method/static/builtin first-class-callable lowering.
     *
     * @param Param[]  $mirParams
     * @param string[] $capNames
     * @param Type[]   $capTypes
     * @param Node[]   $capVals
     * @param \Parser\Ast\Param[]|null $metaParams
     */
    private function buildClosureNode(array $mirParams, array $capNames, array $capTypes, array $capVals, Node $callNode, Type $ret, bool $forwardsErasedArray = false, ?array $metaParams = null): Node
    {
        $id = $this->allocClosureId();
        $fnName = '__closure_' . (string)$id;
        if ($this->lastClosureFrame !== '' && $this->diags !== null) { $this->diags->fnAlias[$this->lastClosureFrame] = $fnName; }
        $this->lastClosureFrame = '';
        $params = [];
        $i = 0;
        foreach ($capNames as $cn) {
            $params[] = new Param(name: $cn, type: $capTypes[$i], byRef: false, variadic: false);
            $i = $i + 1;
        }
        foreach ($mirParams as $mp) { $params[] = $mp; }
        $clFn = new FunctionDef(
            name: $fnName,
            params: $params,
            returnType: $ret,
            body: new Block([new Return_($callNode, Type::void())], Type::void()),
        );
        $clFn->returnArrayHinted = $forwardsErasedArray;
        $this->module->addFunction($clFn);
        $this->module->closureCaptures[$fnName] = \count($capNames);
        if ($this->includeReflection && $metaParams !== null) {
            /** @var \Parser\Ast\Param[] $metaParams */
            $this->module->reflClosureMeta[$fnName] = $this->closureMethodMeta($fnName, $metaParams, null);
            $this->queueClosureFactories($fnName, $metaParams);
        }
        $byRef = [];
        foreach ($capNames as $cn) { $byRef[] = false; }
        return new Closure_($id, $capVals, Type::obj($fnName), $byRef);
    }

    /**
     * Convert a callable LITERAL argument (`"fn"`, `"C::m"`, `[$o,"m"]`,
     * `["C","m"]`) bound to a `callable`-typed parameter into a closure value,
     * so the callee can invoke it uniformly (e.g. `array_map("strtoupper",…)`).
     * Returns null when no conversion applies.
     */
    private function coerceCallableArg(?Type $pt, \Parser\Ast\Expr $arg): ?Node
    {
        if ($pt === null || $pt->kind !== Type::KIND_CLOSURE) { return null; }
        if ($arg->kind === 'StringLiteral') {
            $name = $this->strLitValue($arg);
            $cc = \strpos($name, '::');
            if ($cc !== false && $cc > 0) {
                $cls = \ltrim(\substr($name, 0, $cc), '\\');
                return $this->synthStaticClosure($cls, \substr($name, $cc + 2), $cls);
            }
            return $this->lowerFcc($name);
        }
        if ($arg->kind === 'ArrayLit') {
            $els = $this->arrayLitElements($arg);
            if (\count($els) !== 2) { return null; }
            $recvE = $this->elemValue($els[0]);
            $methE = $this->elemValue($els[1]);
            if ($methE->kind !== 'StringLiteral') { return null; }
            $m = $this->strLitValue($methE);
            $cls = $this->callableClassOf($recvE);
            if ($cls !== null) {
                return $this->synthStaticClosure($cls, $m, $cls);
            }
            // A receiver whose class is unknown here leaves the arity unknown
            // too, and a one-param shim dropped every later argument. Keep the
            // ARRAY: an invoke of the `callable` slot dispatches it by name
            // ({@see EmitLlvmCalls::emitErasedInvoke}).
            $recvN = $this->lowerExpr($recvE);
            $rcls = $recvN->type->class ?? '';
            if ($rcls === '' || $this->resolveMethodParams($rcls, $m) === null) { return null; }
            return $this->synthMethodClosure($recvN, $m);
        }
        return null;
    }

    /** {@see coerceCallableArg} for an ARGUMENT: the closure stands in for the literal. */
    private function coerceCallableShim(?Type $pt, \Parser\Ast\Expr $arg): ?Node
    {
        $conv = $this->coerceCallableArg($pt, $arg);
        if ($conv instanceof Closure_) { $this->module->callableShims[$conv->type->class ?? ''] = true; }
        return $conv;
    }

    private function closureBodyYields(\Parser\Ast\Closure $c): bool
    {
        $w = new \Analyze\AstWalk(true);
        $w->stmts($c->body->statements);
        foreach ($w->exprs as $e) {
            if ($e instanceof \Parser\Ast\YieldExpr) { return true; }
        }
        return false;
    }

    /**
     * `f(a, ...$p, name: v)` is `f(a, ...[...$p, 'name' => v])`: php binds a string key of
     * an unpacked array by parameter name, and a named argument may follow a spread. Folded
     * to one trailing spread so every call path sees the shape it already expands; the
     * emitter binds the string keys ({@see EmitLlvmCalls::emitSpreadFill}). Anything else
     * comes back as given. `$all` folds a spread-free list too, for a callee only known at run time
     * (`$o->{$m}('a', boolean: 'or')`).
     *
     * @param \Parser\Ast\Expr[] $args
     * @return \Parser\Ast\Expr[]
     */
    private function foldSpreadNamed(array $args, ?\Parser\Ast\Span $span, bool $all = false): array
    {
        $first = -1;
        $named = false;
        foreach ($args as $i => $a) {
            if ($a->kind === 'Spread' && $first < 0) { $first = (int)$i; }
            if ($a->kind === 'NamedArg') { $named = true; }
        }
        if ($all) { $first = 0; }
        if ($first < 0 || !$named) { return $args; }
        $sp = $span ?? $args[$first]->span;
        $out = [];
        $els = [];
        foreach ($args as $i => $a) {
            if ($i < $first) { $out[] = $a; continue; }
            if ($a->kind === 'NamedArg') {
                $els[] = new \Parser\Ast\ArrayElement(\Parser\Ast\Expr::string($this->namedArgName($a), $sp), $this->namedArgValue($a));
            } else {
                $els[] = new \Parser\Ast\ArrayElement(null, $a);
            }
        }
        $out[] = \Parser\Ast\Expr::spread(\Parser\Ast\Expr::arrayLit($els, $sp), $sp);
        $this->module->namedSpread = true;
        return $out;
    }

    /** The invoke being lowered was spelled `call_user_func` ({@see Invoke_::$byValue}). */
    private bool $invokeByValue = false;

    private function lowerInvoke(\Parser\Ast\Invoke $expr): Node
    {
        $byValue = $this->invokeByValue;
        $this->invokeByValue = false;
        if (\Parser\Ast\Expr::isPartial($expr->args)) { return $this->lowerPartial($expr, null, null, ''); }
        // `$f($a, ...$b, $c)` / `$f(...$a, ...$b)`: the call paths take ONE trailing spread, so fold the
        // arguments into a single unpacking array literal, `$f(...[$a, ...$b, $c])`.
        $nSpread = 0;
        $lastSpread = -1;
        $named = false;
        foreach ($expr->args as $i => $a) {
            if ($a->kind === 'Spread') { $nSpread = $nSpread + 1; $lastSpread = $i; }
            if ($a->kind === 'NamedArg') { $named = true; }
        }
        if (($nSpread > 0 || $expr->callee->kind === 'DynProp') && $named) {
            $expr = new \Parser\Ast\Invoke($expr->callee, $this->foldSpreadNamed($expr->args, $expr->span, $nSpread === 0), $expr->span);
        } elseif ($nSpread > 1 || ($nSpread === 1 && $lastSpread !== \count($expr->args) - 1)) {
            $els = [];
            foreach ($expr->args as $a) { $els[] = new \Parser\Ast\ArrayElement(null, $a); }
            $expr = new \Parser\Ast\Invoke($expr->callee, [\Parser\Ast\Expr::spread(\Parser\Ast\Expr::arrayLit($els, $expr->span), $expr->span)], $expr->span);
        }
        // Literal string / array callable invoked directly: `"fn"(x)`,
        // `"C::m"(x)`, `[$o,"m"](x)`, `["C","m"](x)` → the matching call.
        $calleeAst = $expr->callee;
        $ck = $calleeAst->kind;
        // First-class callable on a value: `$code(...)` / `$obj->m(...)` reached
        // through Invoke. A string/array literal builds the concrete closure;
        // any other callable VALUE is already invokable, so it passes through
        // (identity for a closure — the common `$c(...)` normalise). NOTE: a raw
        // string/array callable held in a var stays that value rather than a
        // Closure object, so `instanceof Closure` on the result is not modelled.
        if (\count($expr->args) === 1 && $expr->args[0]->kind === 'Ellipsis') {
            // `$s(...)` on a local that holds a string-callable literal: build the closure
            $ci = $ck === 'Variable' ? ($this->constCallables[$this->varName($calleeAst)] ?? null) : null;
            if ($ci !== null && $ci['kind'] === 'str') {
                $nm = (string)$ci['name'];
                $dc = \strpos($nm, '::');
                if ($dc !== false && $dc > 0) {
                    $cls = \ltrim(\substr($nm, 0, $dc), '\\');
                    return $this->synthStaticClosure($cls, \substr($nm, $dc + 2), $cls);
                }
                return $this->lowerFcc($nm);
            }
            // `$o->$name(...)`: a METHOD closure over ($o, $name) — the callee's
            // DynProp would read a PROPERTY called $name.
            if ($ck === 'DynProp') {
                return $this->synthDynMethodClosure(
                    $this->lowerExpr($this->dynPropObject($calleeAst)),
                    $this->lowerExpr($this->dynPropName($calleeAst)),
                );
            }
            $cc = $this->coerceCallableArg(Type::closure(), $calleeAst);
            if ($cc !== null) { return $cc; }
            // A runtime callable VALUE becomes a real Closure, as php's `$c(...)` does
            // ({@see LowerFromAst::closureFromSource}); passing the value through left an
            // invokable object or an array where a Closure was promised.
            $this->needsClosureFrom = true;
            return new \Compile\Mir\Call('__mc_closure_from', [$this->lowerExpr($calleeAst)], Type::closure());
        }
        if ($ck === 'StringLiteral') {
            return $this->lowerStringCallable($this->strLitValue($calleeAst), $expr->args);
        }
        if ($ck === 'ArrayLit') {
            $node = $this->lowerArrayCallable($calleeAst, $expr->args);
            if ($node !== null) { return $node; }
        }
        // A local tracked as holding a callable literal (straight-line).
        if ($ck === 'Variable') {
            $vn = $this->varName($calleeAst);
            if (isset($this->constCallables[$vn])) {
                return $this->lowerConstCallable($vn, $this->constCallables[$vn], $expr->args);
            }
            // A body-stable `str_set` (`$fn = cond ? 'preg_match_all' : 'preg_match'`)
            // that survived an intervening if/try. Dispatch on `$fn`'s runtime
            // value into the two DIRECT calls — a dynamic invoke cannot carry a
            // by-ref out-param, so preg_match's `$matches` came back undefined.
            $stableName = $this->stableCallables[$vn] ?? '';
            if ($stableName !== '') {
                return $this->lowerStrSetCallable($vn, $stableName,
                    $this->stableCallablesAlt[$vn] ?? '', $expr->args);
            }
        }
        // Nullsafe `$obj?->$name(args)`: null short-circuits the whole call, args included.
        if ($ck === 'DynProp' && $this->dynPropNullsafe($calleeAst)) {
            $obj = $this->lowerExpr($this->dynPropObject($calleeAst));
            $tmp = '__ns_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $cond = new Cmp(new StoreLocal($tmp, $obj, $obj->type), new NullConst(Type::null_()), '===');
            $dyn = new DynProp_(new LoadLocal($tmp, $obj->type), $this->lowerExpr($this->dynPropName($calleeAst)), Type::cell());
            $dyn->scope = $this->currentLowerClass;
            $nsArgs = [];
            foreach ($expr->args as $a) { $nsArgs[] = $this->lowerExpr($a); }
            return new Ternary($cond, new NullConst(Type::null_()), new Invoke_($dyn, $nsArgs, Type::unknown()), Type::unknown());
        }
        $callee = $this->lowerExpr($calleeAst);
        // A closure LITERAL invoked in place: bind its env to a hidden local, so the
        // frame owns it and an unwind out of the call drops it like any local's.
        // A generator closure stays unbound — the Generator borrows the env.
        if ($callee->kind === Node::KIND_CLOSURE && $calleeAst instanceof \Parser\Ast\Closure
            && !$this->closureBodyYields($calleeAst)) {
            $tmp = '__iife_' . (string)$this->destrCounter;
            $this->destrCounter = $this->destrCounter + 1;
            $callee = new StoreLocal($tmp, $callee, $callee->type);
        }
        $args = [];
        $names = [];
        $anyNamed = false;
        /** @var Node[] $pro */
        $pro = [];
        foreach ($expr->args as $a) {
            // `$o->$m(...$xs)`: the callee is chosen at run time, so its by-ref
            // parameters are unknown here — unpack by reference always. Harmless
            // for a by-value callee: the boxes are `$xs`'s alone afterwards, and a
            // copy of `$xs` unwraps them (#548, #511). Only the promotion runs
            // ahead of the call; the argument stays the plain `...$xs` every
            // dynamic dispatch path reads.
            $ra = $ck === 'DynProp' && $a->kind === 'Spread' ? $this->lowerRefSpread($a) : null;
            if ($ra instanceof \Compile\Mir\Spread_ && $ra->operand instanceof Block) {
                $rs = $ra->operand->stmts;
                for ($pi = 0; $pi < \count($rs) - 1; $pi = $pi + 1) { $pro[] = $rs[$pi]; }
            }
            $args[] = $this->lowerExpr($a);
            if ($a->kind === 'NamedArg') {
                $names[] = $this->namedArgName($a);
                $anyNamed = true;
            } else {
                $names[] = '';
            }
        }
        $inv = new Invoke_($callee, $args, Type::unknown());
        $inv->byValue = $byValue;
        if ($anyNamed) {
            $inv->argNames = $names;
            $this->module->namedInvokes = true;
        }
        if ($pro !== []) {
            $pro[] = $inv;
            return new Block($pro, Type::unknown());
        }
        return $inv;
    }

    /**
     * Free `Variable` names referenced in an expression (best-effort
     * recursive walk over the common shapes). Returns a flat list;
     * caller de-dups.
     *
     * @return string[]
     */
    private function collectVars(\Parser\Ast\Expr $e): array
    {
        $k = $e->kind;
        if ($k === 'Variable') { return [$e->name]; }
        if ($k === 'BinaryOp') { return \array_merge($this->collectVars($e->left), $this->collectVars($e->right)); }
        if ($k === 'UnaryOp') { return $this->collectVars($e->operand); }
        if ($k === 'Ternary') {
            $out = $this->collectVars($e->condition);
            if ($e->then !== null) { $out = \array_merge($out, $this->collectVars($e->then)); }
            return \array_merge($out, $this->collectVars($e->else));
        }
        if ($k === 'ArrayAccess') {
            $out = $this->collectVars($e->array);
            if ($e->index !== null) { $out = \array_merge($out, $this->collectVars($e->index)); }
            return $out;
        }
        if ($k === 'PropertyAccess') { return $this->collectVars($e->object); }
        if ($k === 'Cast') { return $this->collectVars($e->operand); }
        if ($k === 'Call') {
            $out = [];
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        if ($k === 'MethodCall') {
            $out = $this->collectVars($e->object);
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        // Static call / `new` args carry free vars too — an arrow fn body of
        // `fn() => Helper::width(Helper::removeDecoration($formatter, $h))` captures
        // `$formatter` through the static-call argument (else it dangles).
        if ($k === 'StaticCall') {
            $out = [];
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        if ($k === 'New') {
            $out = [];
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        if ($k === 'Invoke') {
            $out = $this->collectVars($e->callee);
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        // A NESTED arrow fn contributes its OWN free vars (body vars minus its
        // params) to the enclosing scope — an inner `fn($c)=>$a+$b+$c` makes
        // `$a`/`$b` free in the middle `fn($b)=>…`, so 3+-level currying
        // captures the outer vars transitively instead of dangling.
        if ($k === 'ArrowFn') {
            $inner = [];
            foreach ($e->params as $p) { $inner[$p->name] = true; }
            $out = [];
            foreach ($this->collectVars($e->body) as $v) {
                if (!isset($inner[$v])) { $out[] = $v; }
            }
            return $out;
        }
        // `...$xs` in an argument list. Without this arm the spread OPERAND is
        // invisible to the free-variable scan, so `fn ($t) => $t->m(...$xs)`
        // captured nothing and `$xs` dangled inside the closure — symfony's
        // type-info spreads a VARIADIC parameter into exactly that shape
        // (`static fn (Type $t) => $t->isIdentifiedBy(...$identifiers)`).
        if ($k === 'Spread') { return $this->collectVars($e->value); }
        // A nested `function () use ($x) {}` makes each explicitly-captured var
        // free in the enclosing scope (its body runs in an isolated scope).
        if ($k === 'Closure') {
            $out = [];
            foreach ($e->uses as $u) { $out[] = $u->name; }
            return $out;
        }
        if ($k === 'NullCoalesce') {
            return \array_merge($this->collectVars($e->left), $this->collectVars($e->right));
        }
        if ($k === 'Instanceof') { return $this->collectVars($e->operand); }
        // ⚠ A plain `$x = …` target is a WRITE, and php captures nothing for it:
        // an arrow fn assigning to a name the enclosing scope does not have
        // simply creates its own local. Collecting the target made
        // `fn ($m) => ($parent = $c->getParentClass()) ? … : …` capture a
        // variable that never existed. A COMPLEX target still reads its base
        // (`$a[$k] = v` needs `$a`), and a COMPOUND assign reads the variable
        // itself, so those keep the target.
        if ($k === 'Assign') {
            $out = [];
            if ($e->target->kind !== 'Variable') { $out = $this->collectVars($e->target); }
            return \array_merge($out, $this->collectVars($e->value));
        }
        if ($k === 'CompoundAssign') {
            return \array_merge($this->collectVars($e->target), $this->collectVars($e->value));
        }
        if ($k === 'RefAssign') {
            $out = [];
            if ($e->target->kind !== 'Variable') { $out = $this->collectVars($e->target); }
            return \array_merge($out, $this->collectVars($e->source));
        }
        if ($k === 'IncDec') { return $this->collectVars($e->operand); }
        // `fn () => [$a, $b]` had NO arm at all and silently captured nothing.
        if ($k === 'ArrayLit') {
            $out = [];
            foreach ($e->elements as $el) {
                if ($el->key !== null) { $out = \array_merge($out, $this->collectVars($el->key)); }
                $out = \array_merge($out, $this->collectVars($el->value));
            }
            return $out;
        }
        if ($k === 'DynProp') {
            return \array_merge($this->collectVars($e->object), $this->collectVars($e->name));
        }
        if ($k === 'NewDyn') {
            $out = $this->collectVars($e->classExpr);
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        if ($k === 'Clone') {
            $out = $this->collectVars($e->object);
            if ($e->withProps !== null) { $out = \array_merge($out, $this->collectVars($e->withProps)); }
            return $out;
        }
        if ($k === 'Match') {
            $out = $this->collectVars($e->subject);
            foreach ($e->arms as $arm) {
                foreach ($arm->conds ?? [] as $c) { $out = \array_merge($out, $this->collectVars($c)); }
                $out = \array_merge($out, $this->collectVars($arm->body));
            }
            return $out;
        }
        if ($k === 'NamedArg') { return $this->collectVars($e->value); }
        if ($k === 'Yield') {
            $out = [];
            if ($e->key !== null) { $out = \array_merge($out, $this->collectVars($e->key)); }
            if ($e->value !== null) { $out = \array_merge($out, $this->collectVars($e->value)); }
            return $out;
        }
        if ($k === 'DynamicStaticAccess') { return $this->collectVars($e->receiver); }
        if ($k === 'DynamicStaticCall') {
            $out = $this->collectVars($e->receiver);
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        if ($k === 'DynamicStaticProp' || $k === 'VarVar') { return $this->collectVars($e->nameExpr); }
        if ($k === 'DynamicStaticMethodCall') {
            $out = $this->collectVars($e->nameExpr);
            foreach ($e->args as $a) { $out = \array_merge($out, $this->collectVars($a)); }
            return $out;
        }
        // Leaves — nothing to collect, named so the dispatch below can be
        // exhaustive.
        if ($k === 'IntLiteral' || $k === 'FloatLiteral' || $k === 'StringLiteral'
            || $k === 'BoolLiteral' || $k === 'NullLiteral' || $k === 'Identifier'
            || $k === 'MagicConstant' || $k === 'StaticAccess' || $k === 'Ellipsis' || $k === 'Placeholder') {
            return [];
        }
        // ⚠ EXHAUSTIVE ON PURPOSE. This used to `return []` for anything it did
        // not recognise, which is silent capture LOSS: an arrow fn whose body
        // held an unlisted shape compiled to a closure missing a capture, and
        // the failure surfaced far away as `MIR.verify: dangling local`. An
        // array literal — `fn () => [$a, $b]` — was one such shape for as long
        // as the list existed. Same lesson as NodeClone: a dispatch nobody can
        // forget to extend is the only kind worth having.
        throw new \RuntimeException(
            'MIR.lower: free-variable scan has no rule for expression kind ' . $k);
    }

    private function paramByRefDecl(\Parser\Ast\Param $p): bool { return (bool)($p->byRef ?? false); }

    /**
     * One argument of a by-ref variadic pack: a reference to the caller's
     * variable, property or element (`[&$x]`, the array-literal ref cell), so
     * a write through `$xs[$i]` or a by-ref `foreach` over the pack reaches it.
     * Anything else is no lvalue and php refuses it; it rides as a value.
     */
    private function lowerRefPackElem(\Parser\Ast\Expr $a): Node
    {
        $k = $a->kind;
        if (\Compile\Debug::$refCells && ($k === 'Variable' || $k === 'PropertyAccess' || $k === 'ArrayAccess')) {
            $lv = $this->lowerExpr($a);
            $this->module->hasRefCells = true;
            return new \Compile\Mir\RefCell_($lv, Type::cell());
        }
        if ($k === 'Spread') {
            $rs = $this->lowerRefSpread($a, true);
            if ($rs !== null) { return $rs; }
        }
        return $this->lowerExpr($a);
    }

    /**
     * `...$xs` into a by-ref parameter: php makes every element of `$xs` a
     * reference and passes those, so the callee's writes land in `$xs`. Lowered
     * as `$t = []; foreach ($xs as $k => &$v) { $t[$k] = &$v; }` and `...$t`:
     * the spread keeps a reference another binding still names. Only a plain
     * variable is unpacked by reference — php passes any other operand's values.
     *
     * `$intoPack`: the elements land in a by-ref variadic PACK, whose literal
     * keeps a REF element only while another binding names it — `$t` is that
     * binding and stays to the end of the scope (an alias left behind, the
     * #548 shape, until the pack can take the references unconditionally).
     */
    private function lowerRefSpread(\Parser\Ast\Expr $a, bool $intoPack = false): ?Node
    {
        if (!\Compile\Debug::$refCells) { return null; }
        $sv = $this->spreadValueOf($a);
        if ($sv->kind !== 'Variable' || $this->varName($sv) === 'this') { return null; }
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $span = $a->span;
        $t = \Parser\Ast\Expr::variable('__rsp_' . $id, $span);
        $kn = '__rspk_' . $id;
        $vn = '__rspv_' . $id;
        $bind = $this->lowerExpr(new \Parser\Ast\RefAssign(
            \Parser\Ast\Expr::arrayAccess($t, \Parser\Ast\Expr::variable($kn, $span), $span),
            \Parser\Ast\Expr::variable($vn, $span), $span));
        $loop = $this->foreachBindRef($this->lowerExpr($sv), $kn, $vn, new Block([$bind], Type::void()));
        $this->module->hasRefCells = true;
        // The loop promotes every element of `$xs` to a reference box in place;
        // `$t` and `$v` are dropped before the call, so `$xs` is the boxes' only
        // holder and the spread of `$xs` itself binds each by-ref parameter to
        // one. A temp still holding them would keep every element shared after
        // the call, and the next copy of `$xs` would alias it (#548).
        $vLoad = $this->lowerExpr(\Parser\Ast\Expr::variable($vn, $span));
        return new \Compile\Mir\Spread_(new Block([
            $this->lowerExpr(\Parser\Ast\Expr::assign($t, \Parser\Ast\Expr::arrayLit([], $span), $span)),
            $loop,
            new \Compile\Mir\Unset_($intoPack ? [$vLoad] : [$this->lowerExpr($t), $vLoad], Type::void()),
            $this->lowerExpr($intoPack ? $t : $sv),
        ], Type::unknown()), Type::unknown());
    }

    /**
     * An argument against its parameter list: a spread that reaches a by-ref
     * parameter ({@see lowerRefSpread}) or the plain lowering.
     *
     * @param \Parser\Ast\Param[] $params
     */
    private function lowerSpreadArg(array $params, int $from, \Parser\Ast\Expr $a): ?Node
    {
        if ($a->kind !== 'Spread') { return null; }
        $n = \count($params);
        for ($j = $from; $j < $n; $j = $j + 1) {
            if ($this->paramByRefDecl($params[$j])) { return $this->lowerRefSpread($a); }
        }
        return null;
    }

    /**
     * `f($this->$name)` into a by-ref parameter: the argument must be the property
     * SLOT, which a computed name only has once it selects a declared property.
     * Bind a temp reference first ({@see lowerDynPropRef}, queued ahead of the
     * statement) and pass the temp; null when the argument is no such shape.
     */
    private function lowerDynPropByRefArg(\Parser\Ast\Param $p, \Parser\Ast\Expr $a): ?Node
    {
        if ($a->kind !== 'DynProp' || !$this->paramByRefDecl($p) || !$this->isBareArrayHint($this->paramTypeHint($p))) { return null; }
        $dp = $this->dynPropBase($a);
        if ($dp === null) { return null; }
        $tmp = '__dynr' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $tv = \Parser\Ast\Expr::variable($tmp, $a->span);
        $this->pendingCallInits[] = $this->lowerDynPropRef($dp, new \Parser\Ast\RefAssign($tv, $a, $a->span));
        return $this->lowerExpr($tv);
    }

    /**
     * Lower one argument, converting a callable LITERAL into a closure when the
     * parameter at this position is `callable`-typed. lowerCallArgs does this on
     * its fast positional path, but every call that omits a DEFAULTED parameter
     * lands here instead — and then a string like `"strlen"` was passed through
     * as a plain string. The callee invokes a `callable` param through the
     * closure ABI, so it jumped to the address of the string's own bytes:
     * `array_filter($a, "strlen")` (three params, two arguments — symfony's
     * InputOption constructor) crashed on the literal "strlen".
     */
    private function lowerArgForParam(?\Parser\Ast\Param $p, \Parser\Ast\Expr $a): Node
    {
        if ($p !== null) {
            $dyn = $this->lowerDynPropByRefArg($p, $a);
            if ($dyn !== null) { return $dyn; }
            $conv = $this->coerceCallableShim($this->lowerParamType($this->paramTypeHint($p)), $a);
            if ($conv !== null) { return $conv; }
        }
        return $this->lowerExpr($a);
    }

    /**
     * The synthetic local holding this frame's real argument count, taken off
     * the side channel by the prologue. A plain local name (not an `@`-prefixed
     * emitter temp) so InferTypes types it and the usual local machinery
     * allocates it.
     */
    private function argcLocalName(): string { return '__mc_argc'; }

    /** Companion local holding the overflow arguments — those written past this
     *  frame's declared parameters, which have no local of their own. */
    private function argxLocalName(): string { return '__mc_argx'; }

    /**
     * `[$p0, $p1, …]` over the declared parameters of the body being lowered —
     * the argument vector `func_get_args()` / `func_get_arg($i)` index into.
     * Boxed to cells: the parameters are heterogeneously typed and a PHP
     * argument list is a `mixed` array.
     */
    private function funcArgsVector(): Node
    {
        $elems = [];
        $i = 0;
        // A variadic parameter is the arguments past the fixed ones, each one of the vector (there is no
        // surplus past it): joined as the tail, not as one array element.
        $tail = new LoadLocal($this->argxLocalName(), Type::vec(Type::cell()));
        foreach ($this->currentLowerParams as $pn) {
            $hint = $this->currentLowerParamHints[$i] ?? '';
            $pt = $hint !== '' ? $this->lowerParamType($hint) : Type::cell();
            $i = $i + 1;
            if ($pn === $this->currentLowerVariadic) {
                $tail = new LoadLocal($pn, Type::vec($hint !== '' ? $pt : Type::cell()));
                continue;
            }
            $elems[] = new ArrayElement_(null, new LoadLocal($pn, $pt));
        }
        $declared = new ArrayLit($elems, Type::vec(Type::cell()));
        // The parameters answer for the arguments that HAVE a local — and they
        // answer with the parameter's CURRENT value, which is what php >= 7
        // reports. Anything the caller wrote past them arrives separately.
        return new Call('__mc_func_args_join', [$declared, $tail], Type::vec(Type::cell()));
    }

    /**
     * The statement that opens any body using the func-args family:
     * `$__mc_argc = __mir_argc_take(<declared count>)`.
     *
     * It must run BEFORE the body's first nested call, which is what makes a
     * single global slot safe — nothing can execute between a call site's push
     * and this take, so generators and fibers need no per-frame stack. The
     * declared count is the fallback the builtin returns when the channel is
     * empty (-1), i.e. when this frame was entered from a call site that did
     * not push; that degrades to exactly the old declared-count answer rather
     * than to garbage.
     */
    private function funcArgsPrologue(int $declared): Node
    {
        return new StoreLocal(
            $this->argcLocalName(),
            new Call('__mir_fa_take', [new IntConst($declared, Type::int_())], Type::int_()),
            Type::int_(),
        );
    }

    /** `$body` with {@see funcArgsPrologue} spliced in as its first statements. */
    private function withFuncArgsPrologue(Block $body, int $declared): Block
    {
        $stmts = [
            $this->funcArgsPrologue($declared),
            // Taken in the same breath as the count, and for the same reason:
            // both slots must be emptied before anything else can run.
            new StoreLocal(
                $this->argxLocalName(),
                new Call('__mir_fa_takex', [], Type::vec(Type::cell())),
                Type::vec(Type::cell()),
            ),
        ];
        if ($this->currentLowerVariadic !== '') {
            // php counts the positional arguments a variadic body got (named extras never); a site entered through a
            // thunk pushes no count at all
            $stmts[] = new StoreLocal($this->argcLocalName(), new Call('__mc_variadic_argc', [
                new LoadLocal($this->argcLocalName(), Type::int_()), new IntConst($declared - 1, Type::int_()),
                new LoadLocal($this->currentLowerVariadic, Type::vec(Type::cell()))], Type::int_()), Type::int_());
        }
        foreach ($body->stmts as $s) { $stmts[] = $s; }
        return new Block($stmts, $body->type);
    }

    /**
     * `if (is_int($p)) { $p = (float)$p; }` for each parameter whose hint turns an
     * int into a float ({@see TypeCheck::intToFloatHint}). Callee-side, so a dynamic call, a
     * default and a by-ref argument convert as php does.
     *
     * @param \Parser\Ast\Param[] $params
     * @return Node[]
     */
    private function intToFloatPrologue(array $params): array
    {
        $out = [];
        foreach ($params as $p) {
            if ($p->byRef && $p->variadic || !TypeCheck::intToFloatHint($p->typeHint)) { continue; }
            $sp = $p->span;
            $v = \Parser\Ast\Expr::variable($p->variadic ? '__i2f_v' : $p->name, $sp);
            $target = $v;
            if ($p->variadic) {
                $target = \Parser\Ast\Expr::arrayAccess(\Parser\Ast\Expr::variable($p->name, $sp),
                    \Parser\Ast\Expr::variable('__i2f_k', $sp), $sp);
            }
            $if = \Parser\Ast\Stmt::if_(
                \Parser\Ast\Expr::call('is_int', [$v], $sp),
                new \Parser\Ast\Block([\Parser\Ast\Stmt::expression(
                    \Parser\Ast\Expr::assign($target, \Parser\Ast\Expr::cast('float', $v, $sp), $sp), $sp)]),
                [], null, $sp);
            if ($p->variadic) {
                $if = \Parser\Ast\Stmt::foreach_(\Parser\Ast\Expr::variable($p->name, $sp),
                    \Parser\Ast\Expr::variable('__i2f_k', $sp), $v, false, new \Parser\Ast\Block([$if]), $sp);
            }
            $out[] = $this->lowerStmt($if);
        }
        return $out;
    }

    /** @param \Parser\Ast\Param[] $params */
    private function withIntToFloatPrologue(Block $body, array $params): Block
    {
        $stmts = $this->intToFloatPrologue($params);
        if ($stmts === []) { return $body; }
        foreach ($body->stmts as $s) { $stmts[] = $s; }
        return new Block($stmts, $body->type);
    }

    /** A `return`ed value, converted int → float when the declared return type asks ({@see TypeCheck::intToFloatHint}). */
    private function lowerReturnValue(\Parser\Ast\Expr $e): Node
    {
        if (!$this->currentRetToFloat) { return $this->lowerExpr($e); }
        $k = $e->kind;
        if ($k === 'FloatLiteral' || $k === 'StringLiteral' || $k === 'NullLiteral' || $k === 'BoolLiteral' || $k === 'ArrayLit') {
            return $this->lowerExpr($e);
        }
        $sp = $e->span;
        if ($k === 'IntLiteral') { return $this->lowerExpr(\Parser\Ast\Expr::cast('float', $e, $sp)); }
        // one temp per return site (named by its position, the same text in every program): a shared name joined every
        // return's type (`array|float`'s array return read as the float arm's cast)
        $v = $k === 'Variable' ? $e : \Parser\Ast\Expr::variable('__i2f' . (string)$sp->line . '_' . (string)$sp->column, $sp);
        $first = $k === 'Variable' ? $e : \Parser\Ast\Expr::assign($v, $e, $sp);
        return $this->lowerExpr(\Parser\Ast\Expr::ternary(
            \Parser\Ast\Expr::call('is_int', [$first], $sp),
            \Parser\Ast\Expr::cast('float', $v, $sp), $v, $sp));
    }

    /**
     * Lower AST call args against a known parameter signature, filling
     * omitted trailing params with their default expression (or null),
     * reordering named args, and packing a trailing variadic into a vec.
     * Critical for `new`/method/static calls: the callee reads one slot
     * per param, so an omitted obj-typed default left uninitialized makes
     * the callee retain stack garbage.
     * @param \Parser\Ast\Param[] $params
     * @param \Parser\Ast\Expr[]  $astArgs
     * @return Node[]
     */
    private function defaultFillArgs(array $params, array $astArgs, string $selfClass = ''): array
    {
        $astArgs = $this->foldSpreadNamed($astArgs, null);
        $hasNamed = false;
        foreach ($astArgs as $a) {
            if ($a->kind === 'NamedArg') { $hasNamed = true; break; }
        }
        // Variadic last param: pack trailing positional args into a vec.
        $np = \count($params);
        // Any other `...$arr` ahead of the variadic covers fixed params AND the pack, a
        // run-time split the emitter makes against the signature
        // ({@see EmitLlvmCalls::emitSpreadFill}); an eager empty pack here became a
        // stray extra argument.
        $spreadAt = -1;
        foreach ($astArgs as $si => $sa) {
            if ($sa->kind === 'Spread') { $spreadAt = $si; break; }
        }
        if ($np > 0 && $this->paramVariadic($params[$np - 1]) && ($spreadAt < 0 || $spreadAt >= $np - 1)) {
            $vidx = $np - 1;
            $refPack = $this->paramByRefDecl($params[$vidx]);
            $out = [];
            $packed = [];
            $i = 0;
            // A NAMED argument binds the fixed parameter of that name; one that matches none is
            // collected by the variadic UNDER ITS NAME (`g(b: 1)` packs ['b' => 1], not [1]).
            // Dense parallel slots: a sparse int-key isset is unreliable in self-host.
            $fixedNode = [];
            $fixedSet = [];
            for ($j = 0; $j < $vidx; $j = $j + 1) {
                $fixedNode[] = new NullConst(Type::null_());
                $fixedSet[] = false;
            }
            foreach ($astArgs as $a) {
                if ($a->kind === 'NamedArg') {
                    $an = $this->namedArgName($a);
                    $av = $this->namedArgValue($a);
                    $hit = -1;
                    for ($j = 0; $j < $vidx; $j = $j + 1) {
                        if ($this->paramName($params[$j]) === $an) { $hit = $j; break; }
                    }
                    if ($hit >= 0) {
                        $fixedNode[$hit] = $this->lowerArgForParam($params[$hit], $av);
                        $fixedSet[$hit] = true;
                    } elseif ($refPack) {
                        $packed[] = new ArrayElement_(new StringConst($an, Type::string_()), $this->lowerRefPackElem($av));
                    } else {
                        $packed[] = new ArrayElement_(new StringConst($an, Type::string_()), $this->lowerExpr($av));
                    }
                    continue;
                }
                if ($i < $vidx) {
                    $fixedNode[$i] = $this->lowerArgForParam($params[$i] ?? null, $a);
                    $fixedSet[$i] = true;
                    $i = $i + 1;
                } elseif ($refPack) { $packed[] = new ArrayElement_(null, $this->lowerRefPackElem($a)); }
                else { $packed[] = new ArrayElement_(null, $this->lowerExpr($a)); }
            }
            for ($j = 0; $j < $vidx; $j = $j + 1) {
                $out[] = $fixedSet[$j] ? $fixedNode[$j] : $this->lowerOmittedParam($params[$j], $selfClass, $params, $astArgs);
            }
            $i = $vidx;
            // A FIXED param the call omitted still owns its slot. Without this
            // the pack landed in the FIRST omitted one instead of the variadic's:
            // `PDO::query($sql)` — `?int $fetchMode = null` ahead of
            // `mixed ...$args` — received the empty pack AS $fetchMode, so
            // `$fetchMode !== null` held, setFetchMode() ran with an array
            // POINTER, and every default fetch() came back as an object.
            while ($i < $vidx) {
                $out[] = $this->lowerOmittedParam($params[$i], $selfClass, $params, $astArgs);
                $i = $i + 1;
            }
            $out[] = new ArrayLit($packed, Type::unknown());
            return $out;
        }
        // A `...$arr` covers every parameter from its own position on, and how
        // many that is is a RUN-TIME property — the emitter expands it against
        // the callee's signature. Padding the params behind it with nulls added
        // arguments the site never wrote: the call carried [$this, null, null,
        // e0, e1, e2] for a three-param callee, which read the two nulls as its
        // first two params.
        foreach ($astArgs as $a) {
            if ($a->kind === 'Spread') {
                $out = [];
                $i = 0;
                foreach ($astArgs as $x) {
                    $out[] = $this->lowerSpreadArg($params, $i, $x) ?? $this->lowerArgForParam($params[$i] ?? null, $x);
                    $i = $i + 1;
                }
                return $out;
            }
        }
        // Resolve against the signature only when something is missing /
        // reordered; otherwise lower positionally.
        if (!$hasNamed && \count($astArgs) >= \count($params)) {
            $out = [];
            $i = 0;
            foreach ($astArgs as $a) {
                $out[] = $this->lowerArgForParam($params[$i] ?? null, $a);
                $i = $i + 1;
            }
            // Surplus arguments stay on the call — see lowerCallArgs for why
            // diverting them here was a regression.
            return $out;
        }
        // Dense parallel slots (sparse int-key isset is unreliable in
        // self-host, so pre-fill both lists to param count first).
        $slotNode = [];
        $slotSet = [];
        foreach ($params as $p) {
            $slotNode[] = new NullConst(Type::null_());
            $slotSet[] = false;
        }
        $pos = 0;
        foreach ($astArgs as $a) {
            if ($a->kind === 'NamedArg') {
                // `$a` is a base-Expr-typed loop var; NamedArg's `name` /
                // `value` sit at subclass offsets, so read them through a
                // typed param (self-host offset, T5 pattern).
                $an = $this->namedArgName($a);
                $av = $this->namedArgValue($a);
                $idx = 0;
                foreach ($params as $p) {
                    if ($this->paramName($p) === $an) {
                        $slotNode[$idx] = $this->lowerArgForParam($p, $av);
                        $slotSet[$idx] = true;
                        break;
                    }
                    $idx = $idx + 1;
                }
                continue;
            }
            $slotNode[$pos] = $this->lowerArgForParam($params[$pos] ?? null, $a);
            $slotSet[$pos] = true;
            $pos = $pos + 1;
        }
        $out = [];
        $i = 0;
        foreach ($params as $p) {
            $out[] = $slotSet[$i] ? $slotNode[$i] : $this->lowerOmittedParam($p, $selfClass, $params, $astArgs);
            $i = $i + 1;
        }
        return $out;
    }

    private function spreadValueOf(\Parser\Ast\Spread $s): \Parser\Ast\Expr { return $s->value; }

    /**
     * The value an OMITTED parameter's slot gets: its default expression, or a
     * null when it has none. A `self::CONST` / `parent::` / `static::` default
     * resolves against the callee's DECLARING class and not the call site, so
     * `self` is bound to it while lowering (an empty `$selfClass` — a plain
     * function — keeps the caller's context).
     */
    /**
     * @param \Parser\Ast\Param[] $params
     * @param \Parser\Ast\Expr[] $astArgs
     */
    private function lowerOmittedParam(\Parser\Ast\Param $p, string $selfClass, array $params, array $astArgs): Node
    {
        $pd = $this->paramDefault($p);
        if ($pd === null) {
            // A REQUIRED parameter the call left out: php's ArgumentCountError, raised
            // when the call is reached (the argument expression throws).
            $req = 0;
            $exact = true;
            foreach ($params as $q) {
                if ($this->paramVariadic($q)) { $exact = false; continue; }
                if ($this->paramDefault($q) === null) { $req = $req + 1; } else { $exact = false; }
            }
            return new Call('__mir_throw_argcount_error', [
                new StringConst('Too few arguments: ' . (string)\count($astArgs) . ' passed and '
                    . ($exact ? 'exactly ' : 'at least ') . (string)$req . ' expected', Type::string_()),
            ], Type::cell());
        }
        if ($selfClass === '') { return $this->lowerExpr($pd); }
        $prevSelf = $this->currentLowerClass;
        $this->currentLowerClass = $selfClass;
        $n = $this->lowerExpr($pd);
        $this->currentLowerClass = $prevSelf;
        return $n;
    }
}
