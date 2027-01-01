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
 * Expressions → MIR nodes.
 *
 * A trait on the one {@see LowerFromAst} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait LowerExprs
{
    private function lowerExpr(\Parser\Ast\Expr $expr): Node
    {
        $node = $this->lowerExprInner($expr);
        // Stamp the source line centrally (0 = not yet set) so a later
        // diagnostic can point at this expression. Nested lowerExpr calls
        // already stamped their own sub-nodes; only fill an unset one.
        if ($node->line === 0) { $node->line = $expr->span->line; }
        return $node;
    }

    /** Does a user function carry exactly this (lowercased, namespace-qualified) name? */
    private function declaresFnCi(string $lower): bool
    {
        foreach ($this->fnDecls as $declName => $_decl) {
            if (\strtolower((string)$declName) === $lower) {
                return true;
            }
        }
        return false;
    }

    private function hasNamespacedGetenv(): bool
    {
        // Keyed by the declaration count: a call lowered while fnDecls is still
        // filling (a property default, a synthesized prelude body) must not
        // freeze the answer before the user's `ns\getenv` registers.
        $n = \count($this->fnDecls);
        if ($this->hasNamespacedGetenvCache !== null && $this->hasNamespacedGetenvAt === $n) {
            return $this->hasNamespacedGetenvCache;
        }
        $this->hasNamespacedGetenvAt = $n;
        foreach ($this->fnDecls as $declName => $_decl) {
            $dp = \strrpos($declName, \chr(92));
            if ($dp !== false && \substr($declName, $dp + 1) === 'getenv') {
                $this->hasNamespacedGetenvCache = true;
                return true;
            }
        }
        $this->hasNamespacedGetenvCache = false;
        return false;
    }

    private function lowerCallExpr(\Parser\Ast\CallExpr $expr): Node
    {
        $canon = $this->canonFunctionName($expr->function);
        if ($canon !== $expr->function) {
            return $this->lowerCallExpr(new \Parser\Ast\CallExpr($canon, $expr->args, $expr->span, $expr->qualified));
        }
        if (\Parser\Ast\Expr::isPartial($expr->args)) { return $this->lowerPartialFunction($expr); }
            $fn = \strtolower($expr->function);
            // Every desugaring below matches the BARE name. A namespaced file
            // QUALIFIES an unqualified call ({@see Parser::resolveClassName}),
            // so `compact(` inside `namespace App;` arrives here as
            // `App\compact` — and each gate that asked `$fn` instead saw no
            // match, fell through to an ordinary call, and died at emit with
            // "Call to undefined function compact()". Every one of these names
            // is a php builtin with no user definition anywhere, which is why
            // the fall-through had nowhere to land.
            //
            // A user function that shadows one of these names inside its own
            // namespace loses to the desugaring. php would prefer the
            // namespaced declaration; nothing in the corpus does that, and the
            // gates that were already bare (func_get_args, sscanf, …) have
            // always made the same trade.
            $fnBare = $this->bareName($fn);
            // php's ZIP form: the prelude `array_map` is single-array on purpose (a variadic
            // pack destabilised the self-host), so N arrays go to the zip helper.
            if ($fnBare === 'array_map' && \count($expr->args) >= 3) {
                $zip = true;
                foreach ($expr->args as $a) {
                    if ($a->kind === 'NamedArg' || $a->kind === 'Spread') { $zip = false; }
                }
                if ($zip) {
                    $els = [];
                    $zi = 1;
                    while ($zi < \count($expr->args)) {
                        $els[] = new \Parser\Ast\ArrayElement(null, $expr->args[$zi]);
                        $zi = $zi + 1;
                    }
                    return $this->lowerCallExpr(\Parser\Ast\Expr::call('__mc_array_map_zip',
                        [$expr->args[0], \Parser\Ast\Expr::arrayLit($els, $expr->span)], $expr->span, true));
                }
            }
            // `__mc_raw_prop_store($obj, 'prop', $v)` — ReflectSynth's set-hook-bypassing
            // write (`ReflectionProperty::setRawValue`): the store itself, hook skipped.
            if ($fnBare === '__mc_raw_prop_store' && \count($expr->args) === 3
                && $expr->args[1]->kind === 'StringLiteral') {
                $rv = $this->lowerExpr($expr->args[2]);
                return new StoreProperty($this->lowerExpr($expr->args[0]), $this->stringLitValue($expr->args[1]), $rv, $rv->type, true);
            }
            // `call_user_func($cb, ...$rest)` → invoke $cb with the rest args,
            // reusing the Invoke path (literal / FCC / const-callable dispatch).
            // `forward_static_call` is the same call, and forwards the called class ({@see forwardStaticCall}).
            if (($fnBare === 'forward_static_call' || $fnBare === 'forward_static_call_array') && \count($expr->args) >= 1) {
                $fwd = $this->forwardStaticCall($expr, $fnBare === 'forward_static_call_array');
                if ($fwd !== null) { return $fwd; }
            }
            if (($fnBare === 'call_user_func' || $fnBare === 'forward_static_call') && \count($expr->args) >= 1) {
                $rest = [];
                $ci = 1;
                while ($ci < \count($expr->args)) { $rest[] = $expr->args[$ci]; $ci = $ci + 1; }
                $this->invokeByValue = true;
                return $this->lowerInvoke(new \Parser\Ast\Invoke($expr->args[0], $rest, $expr->span));
            }
            // `call_user_func_array($cb, [$a, $b])` — a LITERAL array spreads
            // into clean fixed positional args (avoids the runtime element
            // loop). A RUNTIME array is forwarded as a single `...$arr` spread,
            // which lowerInvoke routes to the string/const-callable path (→ a
            // Call that emitCall expands) or the known-closure invoke path.
            // Array/static/method callable + a runtime array remains
            // unsupported (StaticCall_/MethodCall_ don't expand a spread).
            if (($fnBare === 'call_user_func_array' || $fnBare === 'forward_static_call_array') && \count($expr->args) === 2) {
                if ($expr->args[1]->kind === 'ArrayLit') {
                    // a string key names the parameter (php's named argument); anything else rides the runtime spread.
                    // A positional `&$v` entry is the variable itself: a by-ref parameter binds it, a by-value one reads it.
                    $spread = [];
                    $named = false;
                    foreach ($this->arrayLitElements($expr->args[1]) as $el) {
                        $v = $this->elemValue($el);
                        $k = $el->key;
                        if (($el->byRef && ($k !== null || $named)) || $v->kind === 'Spread' || ($k !== null && $k->kind !== 'StringLiteral' && $k->kind !== 'IntLiteral')) {
                            $spread = null;
                            break;
                        }
                        $ks = $k !== null && $k->kind === 'StringLiteral' ? $this->stringLitValue($k) : '';
                        if ($ks !== '' && \preg_match('/^(0|-?[1-9][0-9]*)$/', $ks) !== 1) {
                            $named = true;
                            $spread[] = new \Parser\Ast\NamedArg($ks, $v, $expr->span);
                        } elseif ($named && ($k === null || $k->kind === 'IntLiteral' || $ks !== '')) {
                            // php binds call_user_func_array's array before the call: a positional entry after a named one
                            // is its own Error, not the unpacking one a spread raises; the literal is evaluated first
                            $evals = [];
                            foreach ($this->arrayLitElements($expr->args[1]) as $el2) {
                                $evals[] = $this->lowerExpr($this->elemValue($el2));
                            }
                            $evals[] = $this->lowerExpr(\Parser\Ast\Expr::call('__mir_throw_error',
                                [\Parser\Ast\Expr::string('Cannot use positional argument after named argument', $expr->span)], $expr->span));
                            return new Block($evals, Type::unknown());
                        } elseif ($named || ($k !== null && $ks === '' && $k->kind === 'StringLiteral')) {
                            $spread = null;
                            break;
                        } else {
                            $spread[] = $v;
                        }
                    }
                    if ($spread !== null) {
                        return $this->lowerInvoke(new \Parser\Ast\Invoke($expr->args[0], $spread, $expr->span));
                    }
                }
                $spreadArg = new \Parser\Ast\Spread($expr->args[1], $expr->span);
                $this->boundSpreads[\spl_object_id($spreadArg)] = true;
                return $this->lowerInvoke(new \Parser\Ast\Invoke($expr->args[0], [$spreadArg], $expr->span));
            }
            // `array_map($cb, $a, $b, ...)` — the zip form; the prelude array_map
            // takes one array only.
            if ($fnBare === 'array_map' && \count($expr->args) >= 3) {
                $plainMap = true;
                foreach ($expr->args as $a) {
                    if ($a->kind === 'NamedArg' || $a->kind === 'Spread') { $plainMap = false; }
                }
                if ($plainMap) {
                    $packed = [];
                    $mi = 1;
                    while ($mi < \count($expr->args)) {
                        $packed[] = new \Parser\Ast\ArrayElement(null, $expr->args[$mi]);
                        $mi = $mi + 1;
                    }
                    return $this->lowerExpr(\Parser\Ast\Expr::call('__mc_array_map_zip',
                        [$expr->args[0], \Parser\Ast\Expr::arrayLit($packed, $expr->span)], $expr->span));
                }
            }
            if ($fn === 'isset') {
                $ts = [];
                foreach ($expr->args as $a) {
                    if ($a->kind === 'Variable' && $a->name === 'this' && $this->currentLowerClass !== '' && !$this->currentLowerFnHasThis) {
                        return new BoolConst(false, Type::bool_());
                    }
                    $ts[] = $this->markProbe($this->lowerExpr($a), true);
                }
                // php stops at the first unset operand: `isset($a[0], $a[0]->m())` never calls m()
                // on the missing element, so chain the operands instead of testing all of them.
                $chain = new Isset_([$ts[\count($ts) - 1]], Type::bool_());
                $ti = \count($ts) - 2;
                while ($ti >= 0) {
                    $chain = new Ternary(new Isset_([$ts[$ti]], Type::bool_()), $chain, new BoolConst(false, Type::bool_()), Type::bool_());
                    $ti = $ti - 1;
                }
                return $chain;
            }
            if ($fn === 'unset') {
                foreach ($expr->args as $a) { $this->checkConstWrite($a); }
                // `unset($GLOBALS['x'])` nulls the module cell — Unset_ itself has
                // no idea what a cell is and silently no-ops on one.
                $ts = [];
                $cells = [];
                foreach ($expr->args as $a) {
                    if ($this->isGlobalsAccess($a)) {
                        $cells[] = $this->unsetGlobalsCell($a);
                        continue;
                    }
                    if ($a->kind === 'ArrayAccess' && $a->array->kind === 'DynProp' && $a->index !== null) {
                        $cells[] = $this->unsetDimOfDynProp($a);
                        continue;
                    }
                    $dyn = $this->dynStaticElem($a);
                    if ($dyn !== null) {
                        $cells[] = $this->dynStaticElemChain($dyn, $a, null);
                        continue;
                    }
                    $ts[] = $this->lowerExpr($a);
                }
                if ($cells === []) { return new Unset_($ts, Type::void()); }
                if ($ts !== []) { $cells[] = new Unset_($ts, Type::void()); }
                return \count($cells) === 1 ? $cells[0] : new Block($cells, Type::void());
            }
            // `empty($x)` → falsiness test (carrier == 0). Matches the
            // self-host usage (bool / null / `?? false` flags); the
            // string-"0"/"" subtlety is not exercised by the compiler.
            if ($fn === 'empty' && \count($expr->args) === 1) {
                // An element read is an isset-then-read, as php's has_dimension
                // with check_empty: ArrayAccess answers offsetExists() first and
                // offsetGet() only when that says yes. Only over a side-effect-free
                // subscript, which is read twice here.
                $arg = $expr->args[0];
                // `empty($o->p)` is `!($o->p ?? false)`: `__isset` before `__get`, the receiver once.
                if (($arg instanceof \Parser\Ast\PropertyAccess && !$arg->nullsafe) || $arg->kind === 'DynProp') {
                    return new Not_($this->lowerNullCoalesce(new \Parser\Ast\NullCoalesce($arg,
                        new \Parser\Ast\BoolLiteral(false, $arg->span), $arg->span)));
                }
                // `empty($a[$k]->p)` over a missing element is true, not an Error: a property behind a chain probes the same way.
                if (($arg->kind === 'ArrayAccess' || ($arg instanceof \Parser\Ast\PropertyAccess && $arg->object->kind !== 'Variable'))
                    && $this->astIsPlainRead($arg)) {
                    return new Ternary(
                        new Isset_([$this->markProbe($this->lowerExpr($arg))], Type::bool_()),
                        new Not_($this->markProbe($this->lowerExpr($arg))),
                        new BoolConst(true, Type::bool_()),
                        Type::bool_(),
                    );
                }
                return new Not_($this->markProbe($this->lowerExpr($arg)));
            }
            // A NUL in the name is php's ValueError; the builtin below would cut the C string there.
            if (($fnBare === 'getenv' || $fnBare === 'putenv') && \count($expr->args) > 0 && $expr->args[0]->kind !== 'Spread'
                && ($fn === $fnBare || !$this->declaresFnCi($fn))) {
                $args = [new Call($fnBare === 'getenv' ? '__mc_env_name' : '__mc_env_assignment',
                    [$this->lowerExpr($expr->args[0])], Type::string_())];
                for ($i = 1; $i < \count($expr->args); $i++) { $args[] = $this->lowerExpr($expr->args[$i]); }
                return new Call($fnBare, $args, Type::unknown());
            }
            // By-ref `sscanf($str, $fmt, $a, $b, …)` — the array-return form
            // (`$r = sscanf($s, $f)`) is a plain stdlib call; the trailing-lvalue
            // form assigns each parsed field into a variable and returns the count.
            // Desugar to: tmp = __mc_sscanf($s, $f); $a = tmp[0]; $b = tmp[1]; …;
            // count(tmp). (php returns the number of assigned values; a full match
            // makes that the field count — the partial-match tail is not modelled.)
            // `getenv()` with NO argument returns the whole environment as an
            // assoc array — the same value as `$_ENV`. Reading the superglobal (not
            // a bare `__mc_env` call) lets injectSuperglobals seed + keep the
            // builder; a direct call would be tree-shaken (undefined at link). The
            // single-arg `getenv($name)` stays the codegen builtin.
            if ($fnBare === 'getenv' && \count($expr->args) === 0 && ($fn === 'getenv' || !$this->declaresFnCi($fn))) {
                return new LoadLocal('_ENV', Type::assoc(Type::string_(), Type::cell()));
            }
            if ($fnBare === 'sscanf' && \count($expr->args) > 2) {
                $s = $this->lowerExpr($expr->args[0]);
                $fmt = $this->lowerExpr($expr->args[1]);
                $tmp = '__sscanf_' . (string)$this->destrCounter;
                $this->destrCounter = $this->destrCounter + 1;
                $vecT = Type::vec(Type::cell());
                // __mc_scanf_vals, not __mc_sscanf: the latter answers NULL for a
                // subject that never matched, and indexing a null handed the
                // caller's variable a denormal 0.0 where php leaves NULL.
                $stmts = [new StoreLocal($tmp, new Call('__mc_scanf_vals', [$s, $fmt], $vecT), $vecT)];
                $n = \count($expr->args);
                for ($i = 2; $i < $n; $i = $i + 1) {
                    $val = new ArrayAccess_(new LoadLocal($tmp, $vecT), new IntConst($i - 2, Type::int_()), Type::cell());
                    $stmts[] = $this->storeToTarget($expr->args[$i], $val);
                }
                // php returns the number of values ASSIGNED and -1 when nothing
                // matched. This used to be `count($tmp)` — the SPECIFIER count —
                // so `sscanf("5", "%d %d", $y, $z)` answered 2 where php answers
                // 1, and `sscanf("", "%d", $w)` answered 0 where php answers -1.
                // A second parse of a short subject is the price of keeping the
                // count and the values in separately typed results; flattening
                // them into one array mixes a raw int with cells and every value
                // comes back a denormal.
                $stmts[] = new Call('__mc_scanf_ret',
                    [$this->lowerExpr($expr->args[0]), $this->lowerExpr($expr->args[1])], Type::int_());
                return new Block($stmts, Type::int_());
            }
            // `get_called_class()` is `static::class`.
            if ($fnBare === 'get_called_class' && \count($expr->args) === 0) {
                return $this->lowerExpr(\Parser\Ast\Expr::staticAccess('static', 'class', $expr->span));
            }
            // An AOT binary has no include graph: the script itself is the one
            // file php would list (every `require` is inlined at build time).
            if (($fnBare === 'get_included_files' || $fnBare === 'get_required_files')
                && \count($expr->args) === 0) {
                $real = \realpath($this->lowerSourceFile);
                return new ArrayLit([new ArrayElement_(null,
                    new StringConst($real === false ? $this->lowerSourceFile : $real, Type::string_()))],
                    Type::unknown());
            }
            // `compact('a', 'b', ...)` with STRING-LITERAL names → an assoc array
            // built from the named locals (`['a' => $a, 'b' => $b]`). PHP resolves
            // the names from the runtime symbol table; AOT has no runtime name→slot
            // map, so only the literal-name form is supported (dynamic / nested-
            // array names fall through to the stdlib). An undefined var is not
            // skipped (yields its null slot) — the common "compact vars you just
            // set" usage matches PHP.
            // `extract($a, $flags, $prefix)` writes locals by RUNTIME name. The
            // marker is expanded once the whole function is lowered and every
            // name it can write is known ({@see ExtractScope}).
            $exN = \count($expr->args);
            if ($fnBare === 'extract' && $exN >= 1 && $exN <= 3) {
                $plain = true;
                foreach ($expr->args as $a) {
                    if ($a->kind === 'NamedArg' || $a->kind === 'Spread') { $plain = false; }
                }
                if ($plain) {
                    $this->sawExtract = true;
                    $exArgs = [
                        $this->lowerExpr($expr->args[0]),
                        $exN >= 2 ? $this->lowerExpr($expr->args[1]) : new IntConst(0, Type::int_()),
                        $exN >= 3 ? $this->lowerExpr($expr->args[2]) : new StringConst('', Type::string_()),
                        new BoolConst($exN >= 3, Type::bool_()),
                    ];
                    return new Block([new Call(ExtractScope::SITE, $exArgs, Type::int_())], Type::int_());
                }
            }
            // `include` inside a function of a file that is no compile unit (a
            // template) runs it HERE, in this scope.
            // composer's generated files are built in under `composer: true`: nothing to load, answers true.
            if ($fnBare === '__mc_require_value' && \Manticore\CompileArgs::$composerBuild
                    && $expr->args[0]->kind === 'StringLiteral'
                    && \Parser\IncludePath::isComposerGenerated($this->stringLitValue($expr->args[0]))) {
                return new BoolConst(true, Type::bool_());
            }
            if ($fnBare === '__mc_require_value' && \count($expr->args) === 2 && !$this->lowerInMain) {
                $inl = $this->lowerScopedInclude($expr->args[0], $expr->args[1]);
                if ($inl !== null) { return $inl; }
            }
            if ($fnBare === 'get_defined_vars' && \count($expr->args) === 0) {
                $this->sawExtract = true;
                // A bare call, not a site block: every ownership predicate must see the +1 it returns.
                return new Call(ExtractScope::GDV_SITE, [], Type::assoc(Type::string_(), Type::cell()));
            }
            if ($fnBare === 'compact' && \count($expr->args) >= 1) {
                $names = [];
                $litOnly = true;
                foreach ($expr->args as $a) {
                    if ($a->kind !== 'StringLiteral') { $litOnly = false; break; }
                    $names[] = $this->stringLitValue($a);
                }
                if ($litOnly) {
                    $elems = [];
                    foreach ($names as $nm) {
                        $key = new StringConst($nm, Type::string_());
                        $val = $this->lowerExpr(\Parser\Ast\Expr::variable($nm, $expr->span));
                        $elems[] = new ArrayElement_($key, $val);
                    }
                    return new ArrayLit($elems, Type::unknown());
                }
                // A name held in a variable (`compact($pieces)`): pick from the
                // scope's own symbol table.
                $cnames = [];
                foreach ($expr->args as $a) { $cnames[] = new \Parser\Ast\ArrayElement(null, $a); }
                return $this->lowerExpr(\Parser\Ast\Expr::call('__mc_compact', [
                    \Parser\Ast\Expr::call('get_defined_vars', [], $expr->span),
                    \Parser\Ast\Expr::arrayLit($cnames, $expr->span),
                ], $expr->span));
            }
            // `get_class_vars($c)` / `get_object_vars($o)` answer by the CALLING scope's
            // visibility. The scope is known here and nowhere later, so pass it on (`''` =
            // no class) to the helper that filters; runtime-internal helpers (`__mc_*`,
            // `get_mangled_object_vars`) want every property and keep the plain builtin.
            if ($fnBare === 'get_class_vars' && \count($expr->args) === 1) {
                return new Call('__mc_get_class_vars', [
                    $this->lowerExpr($expr->args[0]),
                    new StringConst($this->currentLowerClass, Type::string_()),
                ], Type::assoc(Type::string_(), Type::cell()));
            }
            if ($fnBare === 'get_object_vars' && \count($expr->args) === 1
                && $this->currentLowerClass === ''
                && \strncmp($this->currentLowerFn, '__mc_', 5) !== 0
                && $this->currentLowerFn !== 'get_mangled_object_vars') {
                return new Call('__mc_public_object_vars', [$this->lowerExpr($expr->args[0])],
                    Type::assoc(Type::string_(), Type::cell()));
            }
            // Inside a class any object answers by that class's visibility, and by its RUNTIME
            // class (an inherited method lists the subclass's properties). `$this` in a closure
            // keeps the plain builtin: the closure may be bound to any object.
            // ponytail: a closure's scope is taken as lexical; `Closure::bind(fn ($o) => get_object_vars($o), null, C::class)`
            // over another object sees C's lexical scope, not C. Carry the bound scope when a program needs it.
            if ($fnBare === 'get_object_vars' && \count($expr->args) === 1
                && $this->currentLowerClass !== ''
                && !($this->classTable[$this->currentLowerClass]->isPreludeClass ?? false)
                && !($this->closureMagic !== '' && $expr->args[0]->kind === 'Variable' && $expr->args[0]->name === 'this')) {
                // the classes whose objects show the protected members: the scope, its parents and the classes
                // below it (php: the property's class and the scope are related), known here from the class table
                $related = [];
                foreach ($this->classTable as $cn => $_) {
                    $lc = (string)$cn;
                    $guard = 0;
                    while ($lc !== '' && $guard < 256) {
                        if ($lc === $this->currentLowerClass) {
                            $related[\ltrim((string)$cn, '\\')] = true;
                            break;
                        }
                        $lc = isset($this->classTable[$lc]) ? $this->classTable[$lc]->parent : '';
                        $guard++;
                    }
                }
                $lc = $this->currentLowerClass;
                $guard = 0;
                while ($lc !== '' && $guard < 256) {
                    $related[\ltrim($lc, '\\')] = true;
                    $lc = isset($this->classTable[$lc]) ? $this->classTable[$lc]->parent : '';
                    $guard++;
                }
                $lineage = [];
                foreach ($related as $rn => $_) {
                    $lineage[] = new ArrayElement_(null, new StringConst((string)$rn, Type::string_()));
                }
                // a class off the lineage (a sibling) shows the protected members a common ancestor declares (php's
                // check is against the property's declaring class): `C::p` per such member of its nearest lineage ancestor
                foreach ($this->classTable as $cn => $cdef) {
                    $bare = \ltrim((string)$cn, '\\');
                    if (isset($related[$bare])) {
                        continue;
                    }
                    $anc = $cdef->parent;
                    $guard = 0;
                    while ($anc !== '' && !isset($related[\ltrim($anc, '\\')]) && $guard < 256) {
                        $anc = isset($this->classTable[$anc]) ? $this->classTable[$anc]->parent : '';
                        $guard++;
                    }
                    if ($anc === '' || !isset($this->classTable[$anc])) {
                        continue;
                    }
                    foreach ($this->classTable[$anc]->propertyMeta as $pn => $pm) {
                        if ($pm->visibility === 'protected' && !$pm->isStatic) {
                            $lineage[] = new ArrayElement_(null, new StringConst($bare . '::' . (string)$pn, Type::string_()));
                        }
                    }
                }
                return new Call('__mc_scoped_object_vars', [
                    $this->lowerExpr($expr->args[0]),
                    new StringConst($this->currentLowerClass, Type::string_()),
                    new ArrayLit($lineage, Type::vec(Type::string_())),
                ], Type::assoc(Type::string_(), Type::cell()));
            }
            // `array_multisort($a, SORT_DESC, $b, …)` — every array argument is
            // BY REF and the SORT_* flags are interleaved positionally, which
            // needs a by-ref VARIADIC pack; that does not exist (the caller
            // packs trailing args into one array_lit, so the pack is a VALUE and
            // the callee's writes land in a throwaway alloca). Zend special-
            // cases this function in the engine for the same reason, so we
            // desugar it at the call site, where the arguments are still real
            // lvalues: compute the row permutation once, then rebuild each
            // column through a plain assignment. The call itself yields `true`.
            if ($fnBare === 'array_multisort' && \count($expr->args) >= 1) {
                $ms = $this->lowerMultisort($expr);
                if ($ms !== null) { return $ms; }
            }
            // `__mc_new_uninit('C')` — internal: allocate an instance WITHOUT
            // running __construct, which is what php's unserialize does. Written
            // only by the generated `__mc_unser_alloc`, never in src/, so this
            // costs the bootstrapping compiler nothing. Desugared to a NewObj so
            // it reuses the whole allocation path (per-slot zero-init by repr,
            // the bag, a reified specialization) instead of a second emitter.
            if ($fnBare === '__mc_new_uninit' && \count($expr->args) === 1) {
                $lit = $this->lowerExpr($expr->args[0]);
                if ($lit->kind === Node::KIND_STRING_CONST) {
                    $cls = $lit->value;
                    $no = new NewObj($cls, [], Type::obj($cls));
                    $no->bare = true;
                    return $no;
                }
            }
            // `count($x, COUNT_RECURSIVE)` — the codegen builtin reads the live
            // length out of the array header and has no notion of a mode, so a
            // non-zero mode is rewritten to the stdlib walker instead. A literal
            // COUNT_NORMAL (0) keeps the fast path.
            //
            // $fnBare, not $fn: an unqualified name inside `namespace App;` is
            // resolved to `App\count` ({@see Parser::resolveClassName}), and the
            // qualified name matched neither arm — a namespaced
            // `count($x, COUNT_RECURSIVE)` silently answered the SHALLOW count.
            //
            // A mode that is not an int literal cannot be folded here, and
            // assuming recursion was equally wrong the other way (a runtime
            // COUNT_NORMAL still walked the tree), so it goes to the two-arm
            // stdlib entry that picks at runtime.
            if (($fnBare === 'count' || $fnBare === 'sizeof') && \count($expr->args) === 2) {
                $mode = $this->lowerExpr($expr->args[1]);
                if ($mode->kind !== Node::KIND_INT_CONST) {
                    return new Call('__mc_count_mode', [
                        $this->lowerExpr($expr->args[0]),
                        $mode,
                    ], Type::int_());
                }
                if ($mode->value !== 0) {
                    return new Call('__mc_count_recursive', [
                        $this->lowerExpr($expr->args[0]),
                    ], Type::int_());
                }
            }
            // `define("NAME", v)` — registered in the run() pre-pass; the call
            // itself is a no-op yielding true (define's bool return).
            if ($fnBare === 'define') {
                $d0 = $expr->args[0] ?? null;
                $d0Name = $d0 !== null ? $this->foldDefineName($d0) : '';
                if ($d0 !== null && $d0Name === '') { $this->sawDynConstant = true; }
                if ($d0Name !== '' && \count($expr->args) >= 2) {
                    $dn = $this->constBareName($d0Name);
                    if (isset($this->runtimeConstants[$dn])) {
                        $dv = $this->lowerExpr($expr->args[1]);
                        $cell = $this->runtimeConstants[$dn];
                        return new Block([
                            new StoreStaticProp_($cell . '_set', new IntConst(1, Type::int_()), Type::int_(), Type::int_()),
                            new StoreStaticProp_($cell, $dv, $dv->type, Type::cell()),
                            new BoolConst(true, Type::bool_()),
                        ], Type::bool_());
                    }
                }
                return new BoolConst(true, Type::bool_());
            }
            // `defined("NAME")` → compile-time bool against predefined +
            // user constants. A non-literal name asks {@see dynConstantSrc}'s
            // table at run time: folding it false answered no for every name.
            // (a native library's call: in its adapter with the whole scope, in its own code with the called class)
            if (($fnBare === 'constant' || $fnBare === 'defined')
                && (\count($expr->args) === 4 && \str_starts_with($this->currentLowerFn, \Compile\Native\NativeLib::PREFIX)
                    || \count($expr->args) === 2 && \Compile\Native\NativeLib::$building && $this->currentLowerClass !== '')) {
                $this->sawDynConstant = true;
                $scoped = [];
                foreach ($expr->args as $a) { $scoped[] = $this->lowerExpr($a); }
                if (\count($scoped) === 2) {
                    $scoped = [$scoped[0], new StringConst($this->currentLowerClass, Type::string_()), $scoped[1],
                        new BoolConst($this->lowerClosureDepth > 0, Type::bool_())];
                }
                return new Call('__mc_' . $fnBare, $scoped, $fnBare === 'defined' ? Type::bool_() : Type::cell());
            }
            if ($fnBare === 'defined' && \count($expr->args) === 1) {
                $a0 = $expr->args[0];
                if ($a0->kind !== 'StringLiteral' || \strpos($this->stringLitValue($a0), '::') !== false) {
                    $this->sawDynConstant = true;
                    return new Call('__mc_defined', $this->constNameArgs($a0), Type::bool_());
                }
                $nm = $this->constBareName($this->stringLitValue($a0));
                if (isset($this->runtimeConstants[$nm])) {
                    return new Cmp(new StaticProp_($this->runtimeConstants[$nm] . '_set', Type::int_()), new IntConst(0, Type::int_()), '!=');
                }
                $known = $this->predefinedConstant($nm) !== null
                    || isset($this->userConstants[$nm]);
                if (!$known && \Compile\Native\NativeLib::$building) {
                    $this->sawDynConstant = true;
                    return new Call('__mc_defined', [$this->lowerExpr($a0)], Type::bool_());
                }
                return new BoolConst($known, Type::bool_());
            }
            // `constant("NAME")` → the resolved constant value. A non-literal
            // name is looked up at run time ({@see dynConstantSrc}) — it folded
            // to null, and php-cs-fixer's `constant('T_ARRAY')` keyword table
            // came out empty.
            if ($fnBare === 'constant' && \count($expr->args) === 1) {
                $a0 = $expr->args[0];
                if ($a0->kind !== 'StringLiteral' || \strpos($this->stringLitValue($a0), '::') !== false) {
                    $this->sawDynConstant = true;
                    return new Call('__mc_constant', $this->constNameArgs($a0), Type::cell());
                }
                if ($a0->kind === 'StringLiteral') {
                    $nm = $this->constBareName($this->stringLitValue($a0));
                    $pre = $this->predefinedConstant($nm);
                    if ($pre !== null) { return $pre; }
                    if (isset($this->runtimeConstants[$nm])) { return new StaticProp_($this->runtimeConstants[$nm], Type::cell()); }
                    if (isset($this->userConstants[$nm])) {
                        return $this->lowerExpr($this->userConstants[$nm]);
                    }
                    if (\Compile\Native\NativeLib::$building) {
                        // (one a native library lacks may be the program's)
                        $this->sawDynConstant = true;
                        return new Call('__mc_constant', [$this->lowerExpr($a0)], Type::cell());
                    }
                }
                return new NullConst(Type::null_());
            }
            // `func_num_args()` / `func_get_arg($k)` / `func_get_args()`.
            //
            // The count Zend reports is what the CALLER wrote, and the callee
            // cannot see it directly: an omitted optional arrives already
            // filled from its default ({@see LowerFns::defaultFillArgs}), so by
            // the time the body runs every argument list is exactly arity-many.
            // It travels on a side channel instead — the call site pushes its
            // as-written count and {@see prologueFuncArgs} takes it off into
            // `__mc_argc` before the body's first nested call can overwrite it.
            //
            // The VALUES come from the parameter locals: PHP >= 7 hands back a
            // parameter's CURRENT value, not the one originally passed, so the
            // locals are the correct source and no separate argument buffer is
            // needed. Args past the declared list have no local and ride the
            // overflow channel `__mc_argx`.
            //
            if ($fnBare === 'func_num_args' && \count($expr->args) === 0) {
                $this->sawFuncArgs = true;
                return new LoadLocal($this->argcLocalName(), Type::int_());
            }
            if ($fnBare === 'func_get_args' && \count($expr->args) === 0) {
                $this->sawFuncArgs = true;
                return new Call('__mc_func_get_args',
                    [$this->funcArgsVector(), new LoadLocal($this->argcLocalName(), Type::int_())],
                    Type::vec(Type::cell()));
            }
            if ($fnBare === 'func_get_arg' && \count($expr->args) === 1) {
                $this->sawFuncArgs = true;
                // Any index expression, not just a literal: the idiomatic
                // `for ($i = 0; $i < func_num_args(); $i++) func_get_arg($i)`
                // passes a loop variable, which used to fall through to an
                // undefined `@manticore_func_get_arg` and fail the link.
                return new Call('__mc_func_get_arg',
                    [
                        $this->funcArgsVector(),
                        new LoadLocal($this->argcLocalName(), Type::int_()),
                        $this->lowerExpr($expr->args[0]),
                    ],
                    Type::cell());
            }
            // `trigger_error($msg[, $level])` → `__mc_trigger_error($msg,
            // $level, <file>, <line>, <silenced>)`. A prelude function cannot
            // see its caller's position, and php's diagnostic names the CALL
            // SITE, so the file and line are threaded in from the span here.
            // The last argument is 1 when the call was written `@trigger_error`
            // ({@see lowerUnary}) — the one thing `@` has to mean now that a
            // diagnostic can actually be printed.
            if (($fnBare === 'trigger_error' || $fnBare === 'user_error') && \count($expr->args) >= 1
                && \count($expr->args) <= 2) {
                $msg = $this->lowerExpr($expr->args[0]);
                $lvl = \count($expr->args) > 1
                    ? $this->lowerExpr($expr->args[1])
                    : new IntConst(1024, Type::int_());   // E_USER_NOTICE
                return new Call('__mc_trigger_error', [
                    $msg,
                    $lvl,
                    new StringConst($this->lowerSourceFile, Type::string_()),
                    new IntConst($expr->span->line, Type::int_()),
                    new IntConst($this->silenceDepth > 0 ? 1 : 0, Type::int_()),
                ], Type::bool_());
            }
            // `is_callable("name")` of a function the closed-world table knows
            // (a codegen builtin included) is true; any value that is not an
            // array literal may be a name built at run time, so the runtime
            // `__mir_fn_exists` table must exist ({@see EmitLlvm::emitIsCallableDyn}).
            if ($fnBare === 'is_callable' && \count($expr->args) >= 1) {
                $a0 = $expr->args[0];
                if ($a0->kind === 'StringLiteral') {
                    $lit = $this->stringLitValue($a0);
                    if (\count($expr->args) === 1 && !\str_contains($lit, '::') && $this->functionIsKnown($lit)) {
                        return new IntConst(1, Type::bool_());
                    }
                } elseif ($a0->kind !== 'ArrayLit') {
                    $this->sawDynFnExists = true;
                }
            }
            // `function_exists("Name")` → compile-time 1/0 against the
            // declared functions (incl. FFI externs / use-function
            // aliases). A non-literal arg conservatively folds to false.
            // Shares functionIsKnown with the statement-position guard fold, so
            // the two can never disagree — and so a HIDDEN function (a
            // link-only Windows stub) reads absent in both.
            if ($fnBare === 'function_exists' && \count($expr->args) === 1) {
                $a0 = $expr->args[0];
                if ($a0->kind === 'StringLiteral') {
                    // Declared in a file that has not run yet: answer at run time.
                    $doneKey = $this->lazyFnDoneKey($this->stringLitValue($a0));
                    if ($doneKey !== '') {
                        return $this->lowerExpr(\Parser\Ast\Expr::call('isset', [\Parser\Ast\Expr::arrayAccess(
                            \Parser\Ast\Expr::variable('GLOBALS', $a0->span),
                            \Parser\Ast\Expr::string($doneKey, $a0->span),
                            $a0->span,
                        )], $a0->span));
                    }
                    $known = $this->functionIsKnown($this->stringLitValue($a0));
                    // (one a native library lacks may be the program's)
                    if ($known || !\Compile\Native\NativeLib::$building) { return new IntConst($known ? 1 : 0, Type::bool_()); }
                }
                // A NON-literal argument used to fold to false, described as
                // conservative. Conservative is the wrong word for an answer
                // that is simply wrong: a loop over a list of names reported
                // strlen, count and floor all missing, and it is what made this
                // project's own SAPI presence probe claim trigger_error was
                // absent. The function set is CLOSED at compile time, so the
                // honest answer is a lookup — the same name-table-and-scan shape
                // the dynamic function-name dispatch and the include resolver
                // already use.
                $this->sawDynFnExists = true;
                return new Call('__mir_fn_exists', [$this->lowerExpr($a0)], Type::bool_());
            }
            // The function set is closed at compile time: a literal, built once
            // every declaration is known ({@see definedFunctionsSource}).
            if ($fnBare === 'get_defined_functions') {
                $this->sawGetDefinedFns = true;
                return new Call('__mc_defined_functions', [], Type::assoc(Type::string_(), Type::vec(Type::string_())));
            }
            // `var_dump($a, $b, …)` stays a `var_dump` call — EmitLlvm's biVarDump
            // dumps each arg by its static type (a typed FLOAT goes straight to a
            // shortest-round-trip format instead of through the lossy cell box;
            // everything else recurses through `__mir_var_dump`).
            if ($fnBare === 'var_dump' && \count($expr->args) >= 1) {
                $vdArgs = [];
                foreach ($expr->args as $a) { $vdArgs[] = $this->lowerExpr($a); }
                return new Call('var_dump', $vdArgs, Type::void());
            }
            // `fopen('php://stdout', …)` → the same cached \Resource the STDOUT
            // constant lowers to. It cannot be done in the stdlib's fopen: the
            // FILE* has to come from the `__mir_std*` BUILTIN emitted at the
            // MENTION, because resolving those platform globals needs host_os(),
            // and a stdlib function that mentioned them would make the
            // compiler's own src/ use a stream and kill the Zend cold seed (see
            // LowerPrelude's STDIN/STDOUT/STDERR). Doing it here keeps that
            // invariant and still answers the literal every console app opens
            // with — symfony's ConsoleOutput is fopen('php://stdout', 'w').
            if ($fnBare === 'fopen' && \count($expr->args) >= 1
                && $expr->args[0]->kind === 'StringLiteral') {
                $stdRes = $this->stdStreamResource($this->stringLitValue($expr->args[0]));
                if ($stdRes !== null) { return $stdRes; }
            }
            // First-class callable: `foo(...)` → a closure wrapping foo.
            if (\count($expr->args) === 1 && $expr->args[0]->kind === 'Ellipsis') {
                return $this->lowerFcc($expr->function);
            }
            $callee = $this->resolveCallName($expr->function, $expr->qualified);
            $mm = $this->minMaxSpreadCall($callee, $expr->args);
            if ($mm !== null) { return $this->lowerExpr($mm); }
            $savedPost = $this->pendingCallPost;
            $this->pendingCallPost = [];
            $args = $this->lowerCallArgs($callee, $expr->args);
            $posts = $this->pendingCallPost;
            $this->pendingCallPost = $savedPost;
            $sited = $this->asyncSiteCallee($callee);
            if ($sited !== '') {
                $site = $this->callSite($expr->span);
                if ($site !== '') {
                    $withSite = [new StringConst($site, Type::string_())];
                    foreach ($args as $a) { $withSite[] = $a; }
                    return $this->wrapCallPost(new Call($sited, $withSite, Type::unknown()), $posts);
                }
            }
            $call = new Call($callee, $args, Type::unknown());
            $this->noteUserCall($callee, $expr->span);
            // Before defaultFillArgs padded it — the callee's func_num_args()
            // needs what the SOURCE wrote, and this is the last point that
            // knows it. The overflow is read here and nowhere later: the next
            // lowering of any call overwrites it.
            $call->srcArgc = \count($expr->args);
            return $this->wrapCallPost($call, $posts);
    }

    /**
     * The arguments of `__mc_constant` / `__mc_defined`: the name, and in a class
     * the scope that `self::X`, `static::X`, `parent::X` and a private constant are
     * read from.
     *
     * @return Node[]
     */
    private function constNameArgs(\Parser\Ast\Expr $name): array
    {
        $args = [$this->lowerExpr($name)];
        if ($this->currentLowerClass === '') { return $args; }
        $args[] = new StringConst($this->currentLowerClass, Type::string_());
        // Reading the called class makes a static method compile once per descendant,
        // so only for a name that may begin with `static::`.
        $lead = $args[0];
        while ($lead instanceof \Compile\Mir\Concat) { $lead = $lead->left; }
        $late = !($lead instanceof StringConst)
            || \strncasecmp(\ltrim($lead->value, '\\'), 'static::', \min(8, \strlen(\ltrim($lead->value, '\\')))) === 0;
        $args[] = $late
            ? $this->lowerExpr(new \Parser\Ast\StaticAccess('static', 'class', $name->span))
            : new StringConst($this->currentLowerClass, Type::string_());
        $args[] = new BoolConst($this->lowerClosureDepth > 0, Type::bool_());
        return $args;
    }

    private function lowerStaticAccessExpr(\Parser\Ast\StaticAccess $expr): ?Node
    {
            // `$expr` is base-Expr-typed; StaticAccess's `class` / `name`
            // collide with other subclasses' same-named fields at different
            // offsets, so read them through a typed param (T5 pattern) — else
            // a garbage class/name misses the enum table and falls through to
            // the "unsupported expression" throw (uncaught → fatal).
            $saClass = $this->staticAccessClass($expr);
            $saName = $this->staticAccessName($expr);
            // `Class::class` / `self::class` / `parent::class` → the fully
            // qualified name as a compile-time string. `static::class` under
            // inheritance needs the runtime called-class (handled in lowerStatic
            // ClassName below); here it folds to the lexical class, which is
            // correct when the method isn't reached through a subclass.
            if (\strtolower($saName) === 'class') {
                if (\strtolower($saClass) === 'static' && $this->currentLowerFnHasThis && $this->lowerClosureDepth === 0
                    && !isset($this->enumTable[$this->currentLowerClass]) && !($this->classTable[$this->currentLowerClass]->isStruct ?? true)) {
                    // in an instance method `static` is the object's class: read off `$this`, the method needs no
                    // per-descendant copy for it (Twig's Node::__toString had one per node class, 10 MB of copies)
                    return new Call('get_class', [new LoadLocal('this', Type::unknown())], Type::string_());
                }
                return new StringConst($this->resolveStaticClass($saClass), Type::string_());
            }
            // EnumName::Case → ordinal int carrying the enum type. A non-case
            // name (ordinal -1) is an enum CONSTANT — fall through to the
            // const lookup below. Resolve `self`/`static`/`parent` first so a
            // `self::Case` inside an enum method finds its own case table.
            $ecls = \ltrim($this->resolveStaticClass($saClass), '\\');
            $this->noteStaticClassRef($ecls);
            if (isset($this->enumTable[$ecls])) {
                $ord = $this->enumTable[$ecls]->ordinalOf($saName);
                if ($ord >= 0) {
                    $this->noteDeprecatedConstUse($ecls . '::' . $saName, $expr->span->line);
                    return new IntConst($ord, Type::obj($ecls));
                }
            }
            // Class::$prop → load the static-property global.
            $sp = $this->staticPropRef($saClass, $saName);
            if ($sp !== null) {
                $den = $this->staticPropAccessError($saClass, $saName);
                return $den !== '' ? $this->throwErrorExpr($den) : $sp;
            }
            // Class::CONST → inline the constant's initializer. Lower it
            // with the owning class as `self` so a `self::OTHER` inside
            // the initializer (e.g. `COLOR_CLEAR_MASK = ~self::COLOR_MASK`)
            // resolves against the declaring class, not the caller's.
            $cname = $this->resolveStaticClass($saClass);
            $cv = $this->findClassConst($cname, $saName);
            if ($cv !== null) {
                $den = $this->classConstAccessError($cname, $saName);
                if ($den !== '') { return $this->throwErrorExpr($den); }
                $this->noteDeprecatedConstUse($cname . '::' . $saName, $expr->span->line);
                $prevC = $this->currentLowerClass;
                $this->currentLowerClass = $cname;
                $lowered = $this->lowerExpr($cv);
                $this->currentLowerClass = $prevC;
                return $lowered;
            }
            // Nothing matched — fall through. It does NOT reach the generic
            // "unsupported expression kind" throw: the StaticAccess arm at that
            // fallthrough converts an unresolvable class constant into php's own
            // runtime Error (`Class "C" not found` / `Undefined constant C::K`),
            // which is where php raises it and why symfony/cache can name
            // `PDO::CASE_LOWER` in an adapter that never runs.
            //
            // ⚠ A build-time throw HERE was reintroduced by a merge from main,
            // which had added it independently as a better diagnostic than
            // "unsupported expression kind StaticAccess". Git saw "deleted on one
            // side, added on the other" and kept the addition — no conflict, and
            // undefined_constant_throws went red. The runtime rule wins; main's
            // intent (say whether the CLASS or the CONSTANT is missing) is
            // already served below, in php's own wording.
        return null;
    }

    /** php's run-time Error for `C::K` / `C::$p` naming a member (or class) that is not there. */
    private function undeclaredStaticMemberError(\Parser\Ast\StaticAccess $expr): Node
    {
        $cls = $this->resolveStaticClass($this->staticAccessClass($expr));
        $name = $this->staticAccessName($expr);
        if (!isset($this->classTable[$cls]) && !isset($this->enumTable[$cls]) && !isset($this->classDecls[$cls])) {
            $this->noteClassRef($cls, $expr->span);
            return $this->throwErrorExpr('Class "' . $cls . '" not found');
        }
        return $this->throwErrorExpr(\str_starts_with($name, '$')
            ? 'Access to undeclared static property ' . $cls . '::' . $name
            : 'Undefined constant ' . $cls . '::' . $name);
    }

    private function lowerDynamicStaticAccessExpr(\Parser\Ast\DynamicStaticAccess $expr): Node
    {
            // `$obj::class` → the operand's class name as a string. Read the
            // subclass `name` / `receiver` through a typed param (T5 offset).
            if ($this->dynStaticName($expr) === 'class') {
                return new ClassName_($this->lowerExpr($this->dynStaticReceiver($expr)), Type::string_());
            }
            return $this->lowerDynStaticAccess($expr);
    }

    private function lowerExprInner(\Parser\Ast\Expr $expr): Node
    {
        if ($expr->kind === 'IntLiteral') {
            return new IntConst($expr->value, Type::int_());
        }
        if ($expr->kind === 'FloatLiteral') {
            // Pin to the FloatLiteral subclass so `->value` is FLOAT-typed: a
            // base-`Expr` read of `value` borrows a subclass type and resolves to
            // INT (IntLiteral's `value`). The double's bits then ride an i64
            // carrier TYPED int — harmless on its own (a bitcast round-trips it),
            // but a float-param ctor coercion (`new FloatConst(float)`) would
            // sitofp those bits to garbage. Type-pinned read keeps it float.
            return new FloatConst($expr->value, Type::float_());
        }
        if ($expr->kind === 'StringLiteral') {
            return new StringConst($expr->value, Type::string_());
        }
        if ($expr->kind === 'BoolLiteral') {
            return new BoolConst($expr->value, Type::bool_());
        }
        if ($expr->kind === 'NullLiteral') {
            return new NullConst(Type::null_());
        }
        if ($expr->kind === 'Variable') {
            // A BARE `$GLOBALS` — every legal use ($GLOBALS['x']) is intercepted
            // at the ArrayAccess above it, so reaching here means the whole array
            // was read (foreach/count) or handed to a by-ref parameter.
            if ($this->isGlobalsVar($expr)) { $this->rejectGlobalsRead($expr->span); }
            // (a non-static closure in a static method has a late-bound `$this`: `Closure::bind` supplies it)
            if ($expr->name === 'this' && $this->currentLowerClass !== '' && !$this->currentLowerFnHasThis
                && ($this->lowerClosureDepth === 0 || $this->lowerInStaticClosure)) {
                return $this->throwErrorExpr('Using $this when not in object context');
            }
            return new LoadLocal($expr->name, Type::unknown());
        }
        if ($expr->kind === 'Assign') { return $this->lowerAssign($expr); }
        if ($expr->kind === 'RefAssign') { return $this->lowerRefAssign($expr); }
        if ($expr->kind === 'CompoundAssign') { return $this->lowerCompoundAssign($expr); }
        if ($expr->kind === 'IncDec') { return $this->lowerIncDec($expr); }
        if ($expr->kind === 'Ternary') { return $this->lowerTernary($expr); }
        if ($expr->kind === 'Cast') { return $this->lowerCast($expr); }
        if ($expr->kind === 'NullCoalesce') { return $this->lowerNullCoalesce($expr); }
        if ($expr->kind === 'Instanceof') { return $this->lowerInstanceof($expr); }
        if ($expr->kind === 'Match') { return $this->lowerMatch($expr); }
        if ($expr->kind === 'MagicConstant') {
            $mn = $expr->name;
            if ($mn === '__LINE__') { return new IntConst($expr->span->line, Type::int_()); }
            if ($mn === '__CLASS__') { return new StringConst($this->currentLowerClass, Type::string_()); }
            if ($mn === '__FUNCTION__') { return new StringConst($this->closureMagic !== '' ? $this->closureMagic : $this->currentLowerFn, Type::string_()); }
            if ($mn === '__METHOD__') {
                if ($this->closureMagic !== '') { return new StringConst($this->closureMagic, Type::string_()); }
                $m = $this->currentLowerClass !== '' && $this->currentLowerFn !== ''
                    ? $this->currentLowerClass . '::' . $this->currentLowerFn
                    : $this->currentLowerFn;
                return new StringConst($m, Type::string_());
            }
            return new StringConst('', Type::string_());
        }
        if ($expr->kind === 'Closure') { return $this->lowerClosure($expr); }
        if ($expr->kind === 'ArrowFn') { return $this->lowerArrowFn($expr); }
        if ($expr->kind === 'Invoke') { return $this->lowerInvoke($expr); }
        if ($expr->kind === 'Clone')  { return $this->lowerClone($expr); }
        if ($expr->kind === 'StaticAccess') {
            $static = $this->lowerStaticAccessExpr($expr);
            if ($static !== null) { return $static; }
        }
        if ($expr->kind === 'DynamicStaticProp') {
            // `Class::${expr}` in VALUE position. The candidate set is closed at
            // compile time, so this is a chain over the concrete slots; an index
            // chain above it (`self::${$p}[$k]`) lowers on top of the chain's
            // value and needs nothing of its own, and so does `isset(...)`.
            return $this->lowerDynStaticPropRead($this->asDynStaticProp($expr));
        }
        if ($expr->kind === 'DynamicStaticAccess') { return $this->lowerDynamicStaticAccessExpr($expr); }
        if ($expr->kind === 'VarVar') {
            // `$$n` READ: a marker, expanded to a chain over the function's locals ({@see ExtractScope}).
            $this->sawExtract = true;
            return new Block([new Call(ExtractScope::VV_READ, [$this->lowerExpr($this->asVarVar($expr)->nameExpr)], Type::unknown())], Type::unknown());
        }
        if (($expr->kind === 'DynamicStaticCall' || $expr->kind === 'DynamicStaticMethodCall')
            && \Parser\Ast\Expr::isPartial($expr->args)) {
            return $this->lowerPartial($expr, null, null, '');
        }
        if ($expr->kind === 'DynamicStaticCall') {
            return $this->lowerDynStaticCall($expr);
        }
        if ($expr->kind === 'DynamicStaticMethodCall') {
            return $this->lowerDynStaticMethodCall($expr);
        }
        if ($expr->kind === 'BinaryOp') {
            return $this->lowerBinary($expr);
        }
        if ($expr->kind === 'UnaryOp') {
            return $this->lowerUnary($expr);
        }
        if ($expr->kind === 'Call') { return $this->lowerCallExpr($expr); }
        if ($expr->kind === 'Spread') {
            $sp = new Spread_($this->lowerExpr($expr->value), Type::unknown());
            $sp->bound = isset($this->boundSpreads[\spl_object_id($expr)]);
            return $sp;
        }
        if ($expr->kind === 'ArrayLit')       { return $this->lowerArrayLit($expr); }
        if ($expr->kind === 'ArrayAccess')    { return $this->lowerArrayAccess($expr); }
        if ($expr->kind === 'New')            { return $this->lowerNewExpr($expr); }
        if ($expr->kind === 'NewDyn')         { return $this->lowerNewDynExpr($expr); }
        if ($expr->kind === 'PropertyAccess') {
            // Pin to PropertyAccess before reading `nullsafe`: on the base `Expr`
            // the field offset is the load-bearing subclass's (poly-prop trap) —
            // PropertyAccess holds `nullsafe` at a different slot than MethodCall,
            // so a base read returns garbage and routes EVERY `->prop` through the
            // nullsafe desugar.
            $pa = $expr;
            if ($pa->nullsafe) { return $this->lowerNullsafeProp($pa); }
            $chainTail = $this->nullsafeChainTail($pa);
            return $chainTail !== null ? $chainTail : $this->lowerPropertyAccess($pa);
        }
        if ($expr->kind === 'DynProp') {
            $dyn = new DynProp_($this->lowerExpr($this->dynPropObject($expr)), $this->lowerExpr($this->dynPropName($expr)), Type::cell());
            $dyn->scope = $this->currentLowerClass;
            return $dyn;
        }
        if ($expr->kind === 'MethodCall')     { return $this->lowerMethodCall($expr); }
        if ($expr->kind === 'StaticCall')     { return $this->lowerStaticCall($expr); }
        // A `name: value` arg that reached here wasn't reordered by
        // lowerCallArgs (i.e. a `new` / method / static call arg).
        // Unwrap positionally for now — full reordering against the
        // callee's params on those paths is a TODO.
        if ($expr->kind === 'NamedArg')       { return $this->lowerExpr($this->namedArgValue($expr)); }
        // A bare `exit;` / `die;` (no parentheses) is the exit construct, not a constant.
        if ($expr->kind === 'Identifier' && $this->identIsExit($expr)) { return $this->lowerCallExpr(new \Parser\Ast\CallExpr(\strtolower($this->constBareName($expr->name)), [], $expr->span)); }
        if ($expr->kind === 'Identifier')     { return $this->lowerIdentifier($expr->name, $expr->span->line, $expr->span, $expr->qualified); }
        if ($expr->kind === 'Yield') {
            // Read subclass fields through a YieldExpr-typed param (the kind
            // check above proves the shape) — a base-`Expr` read picks the
            // wrong offset under self-host (T5), faulting on `key`/`value`.
            $yk = $this->yieldKey($expr);
            $yv = $this->yieldValue($expr);
            $this->sawYield = true;
            if ($this->yieldFrom($expr)) {
                // `yield from $src` desugars to `foreach ($src as $k => $v) {
                // yield $k => $v; }` — reuses the foreach+yield machinery
                // (which frame-backs its iterator state across the inner
                // yield) and works uniformly for arrays and sub-generators.
                $src = $yv !== null ? $this->lowerExpr($yv) : new LoadLocal('this', Type::unknown());
                // Anything but a literal array goes through the prelude's
                // normaliser: a foreach whose body yields cannot take the erased
                // Generator/Traversable dispatch (it would emit the yield twice),
                // so an erased source degraded to the array-only walk.
                if ($yv !== null && $yv->kind !== 'ArrayLit' && $this->splIteratorsSrc !== '') {
                    $src = new \Compile\Mir\Call('__mc_yf_gen', [$src], Type::obj('Generator'));
                }
                $n = $this->yieldFromCounter;
                $this->yieldFromCounter = $n + 1;
                $kv = '__yf_k' . (string)$n;
                $vv = '__yf_v' . (string)$n;
                $inner = new Yield_(
                    new LoadLocal($kv, Type::unknown()),
                    new LoadLocal($vv, Type::unknown()),
                    false,
                    Type::cell(),
                );
                if ($src instanceof \Compile\Mir\Call && $src->function === '__mc_yf_gen') {
                    // The expression's value is the inner generator's return value.
                    $gv = '__yf_g' . (string)$n;
                    $gt = Type::obj('Generator');
                    return new Block([
                        new StoreLocal($gv, $src, $gt),
                        new Foreach_(new LoadLocal($gv, $gt), $kv, $vv, false, new Block([$inner], Type::void())),
                        new \Compile\Mir\MethodCall_(new LoadLocal($gv, $gt), 'getReturn', [], Type::cell()),
                    ], Type::cell());
                }
                return new Foreach_($src, $kv, $vv, false, new Block([$inner], Type::void()));
            }
            $key = $yk !== null ? $this->lowerExpr($yk) : null;
            $value = $yv !== null ? $this->lowerExpr($yv) : null;
            return new Yield_($key, $value, false, Type::cell());
        }
        // An unresolvable CLASS CONSTANT is php's runtime Error, not a compile
        // error — same rule as a bare undefined constant, and it reaches here
        // for the same real reason: symfony/cache names `PDO::CASE_LOWER` in a
        // PdoAdapter that only runs when ext-pdo is there. php reports the two
        // cases differently, so the message is chosen by whether the CLASS is
        // known at all.
        //
        // Deliberately narrow: only a StaticAccess whose class or constant
        // genuinely is not there converts. Anything else still hits the throw
        // below, because this fallthrough is what catches a construct the
        // compiler simply failed to route, and turning that into a runtime
        // error would hide compiler gaps instead of reporting them.
        if ($expr->kind === 'StaticAccess') {
            $saName = $this->staticAccessName($expr);
            if ($saName !== '' && \strtolower($saName) !== 'class') {
                return $this->undeclaredStaticMemberError($expr);
            }
        }
        $extra = '';
        if ($expr->kind === 'StaticAccess') { $extra = ' (' . $this->staticAccessClass($expr) . '::' . $this->staticAccessName($expr) . ')'; }
        if ($expr->kind === 'Identifier') { $extra = ' (' . ($expr->name ?? '?') . ')'; }
        return $this->lowerFail('lower.unsupported', 'unsupported expression kind ' . $expr->kind . $extra, $expr->span,
            'MIR.lower: unsupported expression kind ' . $expr->kind . $extra
            . ' at line ' . (string)$expr->span->line);
    }

    /**
     * Desugar `array_multisort($a, SORT_DESC, $b, …)`.
     *
     * Every array argument is BY REF and the `SORT_*` settings are interleaved
     * positionally — a by-ref variadic pack, which the compiler does not have
     * (trailing args are packed into one array_lit, i.e. a VALUE, so a callee's
     * writes would land in a throwaway alloca and vanish silently). Zend
     * special-cases the function in the engine for the same reason. Here the
     * arguments are still real lvalues, so the whole thing lowers to
     *
     *     $__mc_msN = __mc_multisort_order([$a, $b], [orders], [flags]);
     *     $a = __mc_multisort_apply($a, $__mc_msN);
     *     $b = __mc_multisort_apply($b, $__mc_msN);
     *
     * queued on {@see LowerFromAst::$pendingCallInits} (flushed immediately
     * before the statement that uses them, the `#[RefOut]` auto-viv path), with
     * the call itself yielding `true` — array_multisort's return value.
     *
     * Classification is syntactic: a plain `$var` starts a new column, anything
     * else is one of that column's two settings. Zend decides by runtime TYPE
     * and accepts the order/flag pair in either sequence, so the settings are
     * told apart by VALUE — SORT_ASC (4) / SORT_DESC (3) are the order, every
     * other constant is the flags. A shape this cannot classify (a non-variable
     * column, a non-constant setting, a setting before any column) returns null
     * and falls through to the normal call path, which reports the function as
     * unresolved rather than compiling something silently wrong.
     */
    private function lowerMultisort(\Parser\Ast\CallExpr $expr): ?Node
    {
        $names = [];
        $orders = [];
        $flags = [];
        $cur = -1;
        foreach ($expr->args as $a) {
            if ($a->kind === 'Variable') {
                $names[] = $this->variableName($a);
                $orders[] = 4;                       // SORT_ASC
                $flags[] = 0;                        // SORT_REGULAR
                $cur = $cur + 1;
                continue;
            }
            if ($cur < 0) { return null; }           // a setting before any column
            $lv = $this->lowerExpr($a);
            if ($lv->kind !== Node::KIND_INT_CONST) { return null; }
            $v = $lv->value;
            if ($v === 3 || $v === 4) { $orders[$cur] = $v; } else { $flags[$cur] = $v; }
        }
        if (\count($names) === 0) { return null; }

        $colEls = [];
        $ordEls = [];
        $flgEls = [];
        $i = 0;
        foreach ($names as $nm) {
            $colEls[] = new ArrayElement_(null, new LoadLocal($nm, Type::unknown()));
            $ordEls[] = new ArrayElement_(null, new IntConst($orders[$i], Type::int_()));
            $flgEls[] = new ArrayElement_(null, new IntConst($flags[$i], Type::int_()));
            $i = $i + 1;
        }
        $permName = '__mc_ms' . (string)$this->multisortSeq;
        $this->multisortSeq = $this->multisortSeq + 1;
        $order = new Call('__mc_multisort_order', [
            new ArrayLit($colEls, Type::unknown()),
            new ArrayLit($ordEls, Type::unknown()),
            new ArrayLit($flgEls, Type::unknown()),
        ], Type::unknown());
        $this->pendingCallInits[] = new StoreLocal($permName, $order, Type::unknown());
        foreach ($names as $nm) {
            // A plain CALL, not an assignment: `__mc_multisort_apply` takes its
            // column BY REF, so each one keeps its own element repr (the store-
            // back of a cell-element return into a `vec[string]` slot made the
            // slot's release read cell bits as string pointers). By-ref-ness is
            // resolved at emit from the callee's signature, and a LoadLocal is
            // addressable, so nothing extra is needed at the call site.
            $this->pendingCallInits[] = new Call('__mc_multisort_apply', [
                new LoadLocal($nm, Type::unknown()),
                new LoadLocal($permName, Type::unknown()),
            ], Type::void());
        }
        return new BoolConst(true, Type::bool_());
    }

    /**
     * The internal twin that carries a call site, for the three `Async\` entry
     * points that CREATE a task — or '' for everything else.
     *
     * A parked task otherwise reports `#3 io-read fd=7`: an fd number, when what
     * a hang needs is a line of code. `Task::named()` exists but nobody annotates
     * before the hang, so the site is folded in at the one stage that still knows
     * which file a call came from (lowering sees statements flattened across the
     * whole build — the same reason `__FILE__` folds at parse time).
     *
     * Only the NAMESPACED functions are rewritten, so a program's own `spawn()`
     * is untouched; `resolveCallName` has already mapped `use function
     * Async\spawn` to its FQN by the time we get here.
     */
    private function asyncSiteCallee(string $callee): string
    {
        // No async prelude in this build ⇒ the twins do not exist to call.
        if ($this->asyncSrc === '') { return ''; }
        if ($callee === 'Async\\spawn')   { return 'Async\\__spawnAt'; }
        if ($callee === 'Async\\async')   { return 'Async\\__asyncAt'; }
        if ($callee === 'Async\\timeout') { return 'Async\\__timeoutAt'; }
        if ($callee === 'Async\\group')   { return 'Async\\__groupAt'; }
        return '';
    }

    /**
     * `file:line` for a call, relative to the compiling directory when it sits
     * under it — an absolute path is machine-specific noise in a task dump, and
     * the relative form is what the test expectations can pin.
     *
     * '' when the span has no file: a synthesized node, or the prelude blob,
     * which is parsed as one source with no path. That is also what keeps the
     * rewrite from firing on `prelude/async.php`'s own internal calls.
     */
    private function closureMagicName(\Parser\Ast\Span $span): string
    {
        $scope = $this->closureMagic !== '' ? $this->closureMagic . '()'
            : ($this->currentLowerFn === '' ? $span->file
                : ($this->currentLowerClass !== '' ? $this->currentLowerClass . '::' : '') . $this->currentLowerFn . '()');
        return '{closure:' . $scope . ':' . (string)$span->line . '}';
    }

    private function callSite(\Parser\Ast\Span $span): string
    {
        $file = $span->file;
        if ($file === '') { return ''; }
        if ($this->siteCwd === '') {
            $cwd = \getcwd();
            $this->siteCwd = $cwd === false ? '-' : ($cwd . '/');
        }
        $n = \strlen($this->siteCwd);
        if ($this->siteCwd !== '-' && \substr($file, 0, $n) === $this->siteCwd) {
            $file = \substr($file, $n);
        }
        return $file . ':' . (string)$span->line;
    }

    /** Cached `getcwd()` with a trailing slash for {@see callSite()}; '-' = none. */
    private string $siteCwd = '';

    /** `unset($o->{$n}[i])`: take the property out, unset in the copy, put it back. */
    private function unsetDimOfDynProp(\Parser\Ast\ArrayAccess $a): Node
    {
        $dp = $a->array;
        $tmp = '__dpu_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $ct = Type::cell();
        $idx = $this->foldNumericKey($this->lowerExpr($a->index));
        return new Block([
            new StoreLocal($tmp, $this->lowerExpr($dp), $ct),
            new Unset_([new ArrayAccess_(new LoadLocal($tmp, $ct), $idx, Type::cell())], Type::void()),
            new StoreDynProp_(
                $this->lowerExpr($this->dynPropObject($dp)),
                $this->lowerExpr($this->dynPropName($dp)),
                new LoadLocal($tmp, $ct),
                $ct,
            ),
        ], Type::void());
    }

    /**
     * `$o->{$n}[i] = v`: a dynamic property read is a COPY, so the element store
     * lands in a temp. Take the property out, store into it, put it back; the
     * expression still yields v.
     */
    private function storeDimOfDynProp(\Parser\Ast\ArrayAccess $target, Node $value): Node
    {
        $dp = $target->array;
        $tmp = '__dpw_' . (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $vtmp = $tmp . 'v';
        $ct = Type::cell();
        $idx = $target->index === null
            ? new NullConst(Type::null_())
            : $this->foldNumericKey($this->lowerExpr($target->index));
        return new Block([
            new StoreLocal($vtmp, $value, $value->type),
            new StoreLocal($tmp, $this->lowerExpr($dp), $ct),
            new StoreElement(new LoadLocal($tmp, $ct), $idx, new LoadLocal($vtmp, $value->type), $value->type),
            new StoreDynProp_(
                $this->lowerExpr($this->dynPropObject($dp)),
                $this->lowerExpr($this->dynPropName($dp)),
                new LoadLocal($tmp, $ct),
                $ct,
            ),
            new LoadLocal($vtmp, $value->type),
        ], $value->type);
    }

    /** Build the store node for an assignment target + already-lowered value. */
    private function storeToTarget(\Parser\Ast\Expr $target, Node $value): Node
    {
        if ($target->kind === 'Variable') {
            // `$GLOBALS = […]` / `$GLOBALS += […]` — a php 8.1 fatal, and silently
            // accepting it wrote a bogus local named GLOBALS while the real globals
            // sat untouched. {@see rejectGlobalsWrite}
            if ($this->isGlobalsVar($target)) { $this->rejectGlobalsWrite($target->span); }
            return new StoreLocal($target->name, $value, $value->type);
        }
        if ($target->kind === 'ArrayAccess') {
            $dyn = $this->dynStaticElem($target);
            if ($dyn !== null) { return $this->dynStaticElemChain($dyn, $target, $value); }
            $g = $this->storeToGlobals($target, $value);
            if ($g !== null) { return $g; }
            if ($target->array->kind === 'DynProp') { return $this->storeDimOfDynProp($target, $value); }
            $arr = $this->lowerExpr($target->array);
            $idx = $target->index === null
                ? new NullConst(Type::null_())
                : $this->foldNumericKey($this->lowerExpr($target->index));
            // A right-hand side that runs code may write the very container this
            // store loads (`self::$m[$k] = self::build($k)`, `$this->c[$k] ??= $this->mk($k)`):
            // the load happens before the value is emitted, so the store would
            // go through a buffer the callee already grew or replaced. php
            // evaluates the value first and reads the container after it.
            if ($this->runsCode($value) && !$this->dimRootIsLocal($target)) {
                // A REF-cell value must stay the store's own operand: the
                // emitter REBINDS the slot only for that node, and a temp
                // holding the REF made it write the new reference THROUGH the
                // old one (`$this->p[$k] = &$a[array_key_last($a)]`). Only the
                // source's key runs code; that is what goes first.
                if ($value->kind === Node::KIND_REF_CELL) {
                    $src = \Compile\Mir\Walk::children($value)[0];
                    if ($src->kind === Node::KIND_ARRAY_ACCESS) {
                        $sk = \Compile\Mir\Walk::children($src);
                        if ($this->runsCode($sk[1])) {
                            $name = '__lv_' . (string)$this->lvCounter;
                            $this->lvCounter = $this->lvCounter + 1;
                            $this->valueTemps[] = $name;
                            $tmp = new StoreLocal($name, $sk[1], $sk[1]->type);
                            $ref = new \Compile\Mir\RefCell_(
                                new ArrayAccess_($sk[0], new LoadLocal($name, Type::unknown()), $src->type),
                                $value->type,
                            );
                            return new Block([$tmp, new StoreElement($arr, $idx, $ref, $value->type)], $value->type);
                        }
                    }
                    return new StoreElement($arr, $idx, $value, $value->type);
                }
                $name = '__lv_' . (string)$this->lvCounter;
                $this->lvCounter = $this->lvCounter + 1;
                $this->valueTemps[] = $name;
                $tmp = new StoreLocal($name, $value, $value->type);
                $store = new StoreElement($arr, $idx, new LoadLocal($name, Type::unknown()), $value->type);
                return new Block([$tmp, $store], $value->type);
            }
            return new StoreElement($arr, $idx, $value, $value->type);
        }
        if ($target->kind === 'PropertyAccess') {
            $obj = $this->lowerExpr($target->object);
            return new StoreProperty($obj, $target->property, $value, $value->type);
        }
        if ($target->kind === 'DynProp') {
            return new StoreDynProp_(
                $this->lowerExpr($this->dynPropObject($target)),
                $this->lowerExpr($this->dynPropName($target)),
                $value,
                $value->type,
            );
        }
        if ($target->kind === 'StaticAccess') {
            $ref = $this->staticPropRef($this->staticAccessClass($target), $this->staticAccessName($target));
            if ($ref !== null) {
                $den = $this->staticPropAccessError($this->staticAccessClass($target), $this->staticAccessName($target));
                if ($den !== '') { return $this->throwErrorExpr($den); }
                if ($this->staticPropIntToFloat($this->staticAccessClass($target), $this->staticAccessName($target))) { $value = TypeCheck::intToFloatValue($value, false); }
                return new StoreStaticProp_($ref->global, $value, $value->type, $ref->type);
            }
            // `static::$p = v` in a parent whose subclasses alone declare `$p`: the
            // parent-scope body is reached only by a direct call, where php throws.
            if (\str_starts_with($this->staticAccessName($target), '$')) {
                return new Block([$value, $this->undeclaredStaticMemberError($target)], $value->type);
            }
            $this->noteClassRef($this->resolveStaticClass($this->staticAccessClass($target)), $target->span);
        }
        if ($target->kind === 'ArrayLit') {
            return $this->lowerDestructure($target, $value);
        }
        if ($target->kind === 'DynamicStaticAccess') {
            return $this->storeDynStaticProp($target, $value);
        }
        // Name the FILE, not just the line. A whole-program build merges
        // thousands of files into one module, so "at line 25" sent three
        // separate searches to the wrong file before this was added — the
        // parse error has always named its file and this had no reason not to.
        return $this->lowerFail('lower.unsupported', 'unsupported assign target kind ' . $target->kind, $target->span,
            'MIR.lower: unsupported assign target kind ' . $target->kind
            . ' at ' . ($this->lowerSourceFile !== '' ? $this->lowerSourceFile : ($target->span->file !== '' ? $target->span->file : '<source>'))
            . ':' . (string)$target->span->line);
    }

    /** The dim chain bottoms out in a plain local: no call can reach its buffer. */
    private function dimRootIsLocal(\Parser\Ast\Expr $e): bool
    {
        while ($e->kind === 'ArrayAccess') { $e = $e->array; }
        return $e->kind === 'Variable';
    }

    private function runsCode(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_INVOKE || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_NEW_DYN_OBJ) {
            return true;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($this->runsCode($c)) { return true; }
        }
        return false;
    }

    private function buildBinop(string $op, Node $left, Node $right): Node
    {
        if ($op === '==' || $op === '!=' || $op === '===' || $op === '!=='
            || $op === '<' || $op === '<=' || $op === '>' || $op === '>=') {
            return new Cmp($left, $right, $op);
        }
        if ($op === '.') {
            return new Concat($left, $right);
        }
        // Spaceship: a primitive that evaluates each operand ONCE. The old
        // `($a > $b) - ($a < $b)` expansion ran both twice (side effects
        // included) and could not express PHP's uncomparable answer.
        if ($op === '<=>') {
            return new \Compile\Mir\Spaceship($left, $right);
        }
        $type = ($left->type->kind === Type::KIND_FLOAT
            || $right->type->kind === Type::KIND_FLOAT)
            ? Type::float_()
            : Type::int_();
        if ($op === '+') { return new Add($left, $right, $type); }
        if ($op === '-') { return new Sub($left, $right, $type); }
        if ($op === '*') { return new Mul($left, $right, $type); }
        // `$a ** $b` → pow() builtin (int^int via __mir_ipow, else
        // llvm.pow.f64). InferTypes::builtinReturnType re-types it.
        if ($op === '**') { return new Call('pow', [$left, $right], $type); }
        if ($op === '/') { return new Div($left, $right, Type::float_()); }
        if ($op === '%') { return new Mod($left, $right, Type::int_()); }
        // Integer bitwise ops (incl. their compound forms `<<=` etc.,
        // which route here after stripping the trailing `=`).
        if ($op === '<<') { return new BitOp('shl', $left, $right, Type::int_()); }
        if ($op === '>>') { return new BitOp('shr', $left, $right, Type::int_()); }
        if ($op === '&')  { return new BitOp('and', $left, $right, Type::int_()); }
        if ($op === '|')  { return new BitOp('or',  $left, $right, Type::int_()); }
        if ($op === '^')  { return new BitOp('xor', $left, $right, Type::int_()); }
        return $this->lowerFail('lower.unsupported', 'unsupported binary op ' . $op, null,
            'MIR.lower: unsupported binary op ' . $op);
    }

    /** A variable / literal / property / element read chain: re-evaluating it has no effect. */
    private function astIsPlainRead(\Parser\Ast\Expr $e): bool
    {
        $k = $e->kind;
        if ($k === 'Variable' || $k === 'IntLiteral' || $k === 'StringLiteral' || $k === 'FloatLiteral'
            || $k === 'BoolLiteral' || $k === 'NullLiteral') {
            return true;
        }
        if ($e instanceof \Parser\Ast\ArrayAccess) {
            return $e->index !== null && $this->astIsPlainRead($e->array) && $this->astIsPlainRead($e->index);
        }
        if ($e instanceof \Parser\Ast\PropertyAccess) {
            return $this->astIsPlainRead($e->object);
        }
        return false;
    }

    /**
     * `include <path>` inside a function, where the path can name files that
     * are no compile unit (templates: the build compiles declarations and data
     * files, never a script). php runs such a file in the INCLUDER's scope —
     * its variables are the function's, `$this` included — so each candidate
     * is lowered right here as one arm of a chain on the resolved path:
     *
     *     $p = <path>; $r = realpath($p);
     *     if ($r === '/abs/a.php') { <a's statements>; $v = 1; } elseif …
     *     else { $v = __mc_require_value($p); }    // the eager model, as before
     *
     * The candidate set is the build-time view of the path: a constant path,
     * or every file under the constant directory prefix of a concatenation
     * (`__DIR__ . '/views/' . $name`); both arms of a ternary. Null when no
     * candidate is inlinable, which keeps the site exactly as it was.
     */
    private function lowerScopedInclude(\Parser\Ast\Expr $path, \Parser\Ast\Expr $required): ?Node
    {
        if ($path instanceof \Parser\Ast\Variable && \str_starts_with($path->name, '__mc_inc_p')) {
            return null;
        }
        $files = [];
        $this->scopedIncludeCandidates($path, $files);
        $arms = [];
        foreach ($files as $abs => $_f) {
            if (isset($this->scopedIncludeStack[$abs])) { continue; }
            $stmts = $this->scopedIncludeStmts($abs);
            if ($stmts !== []) { $arms[$abs] = $stmts; }
        }
        if ($arms === []) { return null; }
        $id = (string)$this->destrCounter;
        $this->destrCounter = $this->destrCounter + 1;
        $sp = $path->span;
        $p = '__mc_inc_p' . $id;
        $r = '__mc_inc_r' . $id;
        $v = '__mc_inc_v' . $id;
        $one = \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable($v, $sp),
            \Parser\Ast\Expr::call('__mir_to_cell', [\Parser\Ast\Expr::int(1, $sp)], $sp), $sp), $sp);
        $else = new \Parser\Ast\Block([\Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(
            \Parser\Ast\Expr::variable($v, $sp),
            \Parser\Ast\Expr::call('__mc_require_value', [\Parser\Ast\Expr::variable($p, $sp), $required], $sp), $sp), $sp)]);
        $first = null;
        $firstBody = new \Parser\Ast\Block([]);
        $elseifs = [];
        $hasThis = $this->currentLowerClass !== '' && $this->currentLowerFnHasThis;
        foreach ($arms as $abs => $stmts) {
            $cond = \Parser\Ast\Expr::binary('===', \Parser\Ast\Expr::variable($r, $sp),
                \Parser\Ast\Expr::string($abs, $sp), $sp);
            $body = $stmts;
            $body[] = $one;
            // A template reading `$this` from a scope that has none: php
            // throws when it gets there, and so does this arm.
            if (!$hasThis && isset($this->scopedIncludeThis[$abs])) {
                $body = [\Parser\Ast\Stmt::throw_(\Parser\Ast\Expr::new_('Error',
                    [\Parser\Ast\Expr::string('Using $this when not in object context', $sp)], $sp), $sp)];
            }
            if ($first === null) {
                $first = $cond;
                $firstBody = new \Parser\Ast\Block($body);
            } else {
                $elseifs[] = new \Parser\Ast\ElseIfArm($cond, new \Parser\Ast\Block($body));
            }
        }
        $out = [
            $this->lowerStmt(\Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(
                \Parser\Ast\Expr::variable($p, $sp), $path, $sp), $sp)),
            $this->lowerStmt(\Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(
                \Parser\Ast\Expr::variable($r, $sp),
                \Parser\Ast\Expr::call('realpath', [\Parser\Ast\Expr::variable($p, $sp)], $sp), $sp), $sp)),
        ];
        foreach ($arms as $abs => $_s) { $this->scopedIncludeStack[$abs] = true; }
        $out[] = $this->lowerStmt(\Parser\Ast\Stmt::if_($first, $firstBody, $elseifs, $else, $sp));
        foreach ($arms as $abs => $_s) { unset($this->scopedIncludeStack[$abs]); }
        $out[] = new LoadLocal($v, Type::cell());
        return new Block($out, Type::cell());
    }

    /**
     * The build-time candidates of an include path, by absolute path.
     * @param array<string, bool> $out
     */
    private function scopedIncludeCandidates(\Parser\Ast\Expr $e, array &$out): void
    {
        if ($e instanceof \Parser\Ast\Ternary) {
            $this->scopedIncludeCandidates($e->then ?? $e->condition, $out);
            $this->scopedIncludeCandidates($e->else, $out);
            return;
        }
        $full = $this->constIncludePath($e);
        if ($full !== null) {
            $real = \realpath($full);
            if ($real !== false && \is_file($real)) { $out[$real] = true; }
            return;
        }
        $prefix = $this->constIncludePrefix($e);
        if ($prefix === null) { return; }
        $slash = \strrpos($prefix, '/');
        if ($slash === false || $slash === 0) { return; }
        $dir = \substr($prefix, 0, $slash);
        $found = [];
        // ponytail: a directory of more than 64 files is not a template set;
        // such a site keeps the eager model rather than inlining a tree.
        if (!$this->scopedIncludeScan($dir, $prefix, $found, 0)) { return; }
        foreach ($found as $f => $_b) {
            $real = \realpath($f);
            if ($real !== false) { $out[$real] = true; }
        }
    }

    /** @param array<string, bool> $found */
    private function scopedIncludeScan(string $dir, string $prefix, array &$found, int $depth): bool
    {
        if ($depth > 4 || !\is_dir($dir)) { return true; }
        $ents = \scandir($dir);
        if ($ents === false) { return true; }
        foreach ($ents as $ent) {
            if ($ent === '.' || $ent === '..') { continue; }
            $p = $dir . '/' . $ent;
            if (\is_dir($p)) {
                if (!$this->scopedIncludeScan($p, $prefix, $found, $depth + 1)) { return false; }
                continue;
            }
            if (!\str_starts_with($p, $prefix)) { continue; }
            $found[$p] = true;
            if (\count($found) > 64) { return false; }
        }
        return true;
    }

    /** An include path folded to a string at build time, or null. */
    private function constIncludePath(\Parser\Ast\Expr $e): ?string
    {
        if ($e instanceof \Parser\Ast\StringLiteral) { return $e->value; }
        if ($e instanceof \Parser\Ast\BinaryOp) {
            if ($e->op !== '.') { return null; }
            $l = $this->constIncludePath($e->left);
            $r = $l === null ? null : $this->constIncludePath($e->right);
            return $r === null ? null : $l . $r;
        }
        if ($e instanceof \Parser\Ast\CallExpr) {
            $fn = \strtolower($e->function);
            $bs = \strrpos($fn, '\\');
            if ($bs !== false) { $fn = \substr($fn, $bs + 1); }
            $n = \count($e->args);
            if ($fn !== 'dirname' || $n < 1 || $n > 2) { return null; }
            $a = $this->constIncludePath($e->args[0]);
            if ($a === null) { return null; }
            if ($n === 1) { return \dirname($a); }
            $lv = $e->args[1];
            return $lv instanceof \Parser\Ast\IntLiteral && $lv->value >= 1 ? \dirname($a, $lv->value) : null;
        }
        return null;
    }

    /** The constant leading part of a `.`-concatenated include path, or null. */
    private function constIncludePrefix(\Parser\Ast\Expr $e): ?string
    {
        $full = $this->constIncludePath($e);
        if ($full !== null) { return $full; }
        if ($e instanceof \Parser\Ast\BinaryOp && $e->op === '.') {
            $l = $this->constIncludePath($e->left);
            if ($l === null) { return $this->constIncludePrefix($e->left); }
            $r = $this->constIncludePrefix($e->right);
            return $l . ($r ?? '');
        }
        return null;
    }

    /**
     * The statements of an inlinable include target: a file that is no compile
     * unit, parses, declares nothing and has no top-level `return` (whose value
     * the chain does not carry). Empty when it is not inlinable.
     * @return \Parser\Ast\Stmt[]
     */
    private function scopedIncludeStmts(string $abs): array
    {
        if (isset($this->scopedIncludeAst[$abs])) { return $this->scopedIncludeAst[$abs]; }
        $this->scopedIncludeAst[$abs] = [];
        // A DEMAND-LOADED unit keeps only its declarations; one that declares
        // nothing (a template whose markup trips the build's literal `class `
        // scan) contributes nothing there and is still a script to inline.
        if (isset($this->compileUnitFiles[$abs]) && !isset($this->demandLoadedFiles[$abs])) { return []; }
        $size = \filesize($abs);
        if ($size === false || $size > 262144) { return []; }
        $src = \file_get_contents($abs);
        if ($src === false || $src === '') { return []; }
        try {
            $program = \Parser\Parser::parseSource($src, $abs, false);
        } catch (\Throwable $e) {
            return [];
        }
        /** @var \Parser\Ast\Stmt[] $stmts */
        $stmts = $program->statements;
        foreach ($stmts as $s) {
            if (\Manticore\__mc_stmt_declares($s)) { return []; }
        }
        if (\Manticore\__mc_file_return_kind($stmts) > 0) { return []; }
        $this->scopedIncludeAst[$abs] = $stmts;
        if (\str_contains($src, '$this')) { $this->scopedIncludeThis[$abs] = true; }
        return $stmts;
    }
}
