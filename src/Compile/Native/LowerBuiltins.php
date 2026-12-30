<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArenaContext;
use Compile\Mir\BoolConst;
use Compile\Mir\Call;
use Compile\Mir\Foreach_;
use Compile\Mir\Instanceof_;
use Compile\Mir\IntConst;
use Compile\Mir\Node;
use Compile\Mir\NullConst;
use Compile\Mir\Type;

/**
 * Builtins for {@see Lower} whose native lowering is a call to PHP compiled by this backend
 * (`docs/design/native/stdlib.md`): a codegen builtin of the LLVM path that has no stdlib body
 * but ends in a prelude function ({@see Lower::ROUTES}) becomes a call to that function, its
 * argument boxed by the ordinary call path (`argVals` → the `mixed` parameter's cell).
 */
trait LowerBuiltins
{
    /** libm functions php exposes under the same name and ABI, by argument count */
    private const LIBM = ['fmod' => 2, 'atan2' => 2, 'hypot' => 2, 'sin' => 1, 'cos' => 1, 'tan' => 1, 'asin' => 1, 'acos' => 1, 'atan' => 1,
        'sinh' => 1, 'cosh' => 1, 'tanh' => 1, 'exp' => 1, 'log10' => 1, 'log1p' => 1, 'expm1' => 1, 'asinh' => 1, 'acosh' => 1, 'atanh' => 1];

    private function routed(Call $n): int
    {
        $name = $n->function;
        $argc = \count($n->args);
        if ($name === 'var_dump' && ($argc > 1 || self::hasSpread($n->args)) && isset($this->callees[Routes::VAR_DUMP_LIST])) {
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($n->args as $a) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            return $this->userCall($this->synth(Routes::VAR_DUMP_LIST, [new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], Type::void(), $n));
        }
        if ($name === 'var_dump' && $argc >= 1) {
            $r = -1;
            foreach ($n->args as $a) {
                $r = $this->userCall($this->synth(self::ROUTES['var_dump'], [$a, new IntConst(0, Type::int_())], Type::void(), $n));
            }
            return $r;
        }
        if (($name === 'print_r' || $name === 'var_export') && ($argc === 1 || ($argc === 2 && $n->args[1] instanceof BoolConst))) {
            $c = $this->synth($name === 'print_r' ? self::ROUTES['print_r'] : self::ROUTES['var_export'], [$n->args[0], new IntConst(0, Type::int_())], Type::string_(), $n);
            if ($argc === 2 && $n->args[1] instanceof BoolConst && $n->args[1]->value) {
                return $this->userCall($c);
            }
            $this->echo($c);
            return $this->kInt($name === 'print_r' ? 1 : 0);
        }
        if (($name === 'print_r' || $name === 'var_export') && $argc === 2) {
            // a run-time `$return`: the prelude helper branches on it
            $route = $name === 'print_r' ? '__nat_print_r_dyn' : '__nat_var_export_dyn';
            $fd = $this->callees[$route] ?? null;
            if ($fd === null) {
                $this->reject('builtin ' . $name . ' (no ' . $route . ')', '');
            }
            $d = $this->userCall($this->synth($route, $n->args, $fd->returnType, $n));
            return $this->invokeResult($n, $fd->returnType, $d);
        }
        if (($name === 'implode' || $name === 'join') && $argc === 2 && self::kind($n->args[0]->type) === 's') {
            if (self::elemKind($n->args[1]->type) === 's' || self::emptyLit($n->args[1]) || self::numElems($n->args[1]->type)) {
                return $this->arrayBuiltin(new Call('implode', $n->args, $n->type));
            }
            return $this->userCall($this->synth(self::ROUTES['implode'], $n->args, Type::string_(), $n));
        }
        if ($name === 'explode' && ($argc === 2 || $argc === 3)) {
            // the prelude body is a bootstrap twin without php's negative limit
            $c = $this->synth(self::ROUTES['explode'], $n->args, $n->type, $n);
            $fd = $this->callees[self::ROUTES['explode']] ?? null;
            return $this->userCall($fd === null ? $c : $this->withDefaults($c, $fd));
        }
        if (($name === 'sprintf' || $name === 'printf') && $argc >= 2 && $n->args[0] instanceof \Compile\Mir\StringConst) {
            $site = $this->formatSite($n->args[0]->value, \array_slice($n->args, 1));
            if ($site !== null) {
                $s = $this->expr($site);
                if ($name === 'sprintf') {
                    return $s;
                }
                $this->call(Runtime::OUT_STR, [$s], '');
                $len = $this->f->newVreg();
                $this->emit(new LirOp('ld', $len, [$s], MemoryAbi::STRING_LEN_OFFSET));
                $this->release($s);
                return $len;
            }
        }
        if (($name === 'sprintf' || $name === 'printf') && $argc >= 1 && $n->args[0] instanceof \Compile\Mir\Spread_) {
            // `sprintf(...$parts)`: every argument into one pack (a spread joins it as an array spread), whose first
            // element is the format (prelude/native/strings.php)
            if (!isset($this->callees['__nat_sprintf_pack'])) {
                $this->reject('builtin ' . $name . ' of a spread (no __nat_sprintf_pack)', '');
            }
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($n->args as $x) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $x);
            }
            $s = $this->userCall($this->synth('__nat_sprintf_pack', [new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], Type::string_(), $n));
            if ($name === 'sprintf') {
                return $s;
            }
            $this->call(Runtime::OUT_STR, [$s], '');
            $len = $this->f->newVreg();
            $this->emit(new LirOp('ld', $len, [$s], MemoryAbi::STRING_LEN_OFFSET));
            $this->release($s);
            return $len;
        }
        if (($name === 'sprintf' || $name === 'printf') && $argc >= 1) {
            // the stdlib's runtime format engine over the arguments packed as a list of cells
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            for ($i = 1; $i < $argc; $i++) {
                // a spread joins the pack as an array spread (`[$a, ...$xs]`)
                $els[] = new \Compile\Mir\ArrayElement_(null, $n->args[$i]);
            }
            $c = $this->synth(self::ROUTES['sprintf'], [$n->args[0], new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], Type::string_(), $n);
            if ($name === 'sprintf') {
                return $this->userCall($c);
            }
            $s = $this->userCall($c);
            $this->call(Runtime::OUT_STR, [$s], '');
            $len = $this->f->newVreg();
            $this->emit(new LirOp('ld', $len, [$s], MemoryAbi::STRING_LEN_OFFSET));
            $this->release($s);
            return $len;
        }
        if ($name === '__mir_float_repr' && $argc === 1) {
            // var_dump's float: serialize_precision -1 (Ryu shortest) by the stdlib's own `__mc_dtoa_core`
            $k = self::kind($n->args[0]->type);
            if ($k === 'c') {
                $c = $this->cellOf($n->args[0]);
                $f = $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
                if ($this->cellOwned($n->args[0])) {
                    $this->cellDrop($c);
                }
            } else {
                $f = $this->asF($n->args[0]);
            }
            $bits = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $bits, [$f]));
            $fd = $this->callees[self::ROUTES['__mir_float_repr']] ?? null;
            if ($fd === null) {
                $this->reject('builtin ' . $name . ' (no __mc_dtoa_core)', '');
            }
            $r = $this->call(self::symbol($fd->name), [$bits, $this->kInt(1), $this->kInt(0)], 's');
            $this->checkExc($n->ownLive);
            return $r;
        }
        if (($name === 'get_object_vars' && \str_starts_with($this->fn, '__closure_'))
            || ($name === 'get_class_methods' && (\str_contains($this->fn, '____') || \str_starts_with($this->fn, '__closure_')))) {
            // ponytail: the stand-ins answer from no class scope (get_object_vars: every property; get_class_methods: the
            // public ones); a call inside a class scope or a closure that may be bound to one needs that scope
            $this->reject('builtin ' . $name . ' in a class scope', '');
        }
        $route = self::routeOf($name);
        if ($route !== '' && isset($this->callees[$route])) {
            // a prelude function's native-side stand-in (prelude/native: the printers' guarded arms, …)
            $rt = $this->callees[$route]->returnType;
            $d = $this->userCall($this->synth($route, $n->args, $rt, $n));
            // the stand-in may declare a narrower result than the call site (a cell): boxed to the site's class
            return $this->invokeResult($n, $rt, $d);
        }
        $this->reject('builtin ' . $name, $n->type->toString());
    }

    /** `array_keys($a, $search[, $strict])`: the stdlib worker the LLVM builtin calls for the search form. */
    private function overArity(Call $n): int
    {
        $args = $n->args;
        if (\count($args) === 2) {
            $args[] = new BoolConst(false, Type::bool_());
        }
        return $this->userCall($this->synth(self::ARITY_ROUTES[$n->function], $args, $n->type, $n));
    }

    /**
     * A call the front end left unpadded because it took the name for a codegen builtin, to the PHP body
     * the native compile supplies instead (a stdlib twin, `prelude/native`): the omitted trailing arguments
     * from the parameters' constant defaults. Unchanged when a default is not a constant.
     */
    private function withDefaults(Call $n, \Compile\Mir\FunctionDef $fd): Call
    {
        $args = $n->args;
        for ($i = \count($args); $i < \count($fd->params); $i++) {
            $d = $fd->params[$i]->default;
            // (a constant expression too: `array $parameters = []`, `A | B`, as {@see argVals})
            if ($d === null || !self::pureConstExpr($d)) {
                return $n;
            }
            $args[] = $d;
        }
        return $this->synth($n->function, $args, $n->type, $n);
    }

    /**
     * A call to PHP function `$fn` standing in for builtin call `$n`: its line, and the locals an
     * unwind through it must drop.
     * @param \Compile\Mir\Node[] $args
     */
    /**
     * A literal sprintf format parsed here, once, into a concat of its literal runs and one conversion per argument:
     * `%d` of an int with at most a sign / width / zero or space pad → `__mc_fmt_d`, `%f` of an int or float with flags,
     * width and precision → `__mc_fmt_f` (C's snprintf by a format built here), `%s` alone of a string → the string; any
     * other conversion → the runtime engine over that one spec and its argument. Each conversion depends on its own
     * argument's value only (no `__toString`: a `%s` needs a string-typed argument for the bare arm), so converting
     * argument i before argument i + 1 is evaluated is not observable. null — the runtime engine over the whole call —
     * for a positional or custom-pad spec, a spread, an argument count the specs do not consume exactly, or a lone
     * borrowed piece (the call's result is a fresh string).
     * @param Node[] $args
     */
    private function formatSite(string $fmt, array $args): ?Node
    {
        foreach ($args as $a) {
            if ($a instanceof \Compile\Mir\Spread_) {
                return null;
            }
        }
        /** @var Node[] $parts */
        $parts = [];
        $lit = '';
        $n = \strlen($fmt);
        $i = 0;
        $seq = 0;
        $fresh = false;
        while ($i < $n) {
            $c = $fmt[$i];
            if ($c !== '%') {
                $lit .= $c;
                $i++;
                continue;
            }
            if ($i + 1 < $n && $fmt[$i + 1] === '%') {
                $lit .= '%';
                $i += 2;
                continue;
            }
            $j = $i + 1;
            $left = false;
            $plus = false;
            $zero = false;
            while ($j < $n && ($fmt[$j] === '-' || $fmt[$j] === '+' || $fmt[$j] === ' ' || $fmt[$j] === '0')) {
                $left = $left || $fmt[$j] === '-';
                $plus = $plus || $fmt[$j] === '+';
                $zero = $zero || $fmt[$j] === '0';
                $j++;
            }
            $width = 0;
            $wd = '';
            while ($j < $n && \ctype_digit($fmt[$j])) {
                $wd .= $fmt[$j];
                $j++;
            }
            if ($wd !== '') {
                if (\strlen($wd) > 6) {
                    return null;
                }
                $width = (int)$wd;
            }
            $prec = '';
            $hasPrec = false;
            if ($j < $n && $fmt[$j] === '.') {
                $hasPrec = true;
                $j++;
                while ($j < $n && \ctype_digit($fmt[$j])) {
                    $prec .= $fmt[$j];
                    $j++;
                }
            }
            // `N$` (positional), `'x` (custom pad), a trailing `%`: the runtime engine
            if ($j >= $n || $fmt[$j] === '$' || $fmt[$j] === "'" || $seq >= \count($args)) {
                return null;
            }
            $conv = $fmt[$j];
            $spec = \substr($fmt, $i, $j + 1 - $i);
            $i = $j + 1;
            $arg = $args[$seq++];
            $k = $arg->type->kind;
            $piece = null;
            if ($conv === 's' && $spec === '%s' && $k === Type::KIND_STRING) {
                $piece = $arg;
            } elseif (($conv === 'd' || $conv === 'i') && !$hasPrec && !($left && $zero) && $k === Type::KIND_INT) {
                $piece = new Call('__mc_fmt_d', [$arg, new IntConst($width, Type::int_()), new BoolConst($zero, Type::bool_()),
                    new BoolConst($left, Type::bool_()), new BoolConst($plus, Type::bool_())], Type::string_());
            } elseif (($conv === 'f' || $conv === 'F') && ($k === Type::KIND_INT || $k === Type::KIND_FLOAT)) {
                $core = '%' . ($left ? '-' : '') . ($plus ? '+' : '') . ($zero ? '0' : '') . (string)$width . ($hasPrec ? '.' . $prec : '') . $conv;
                $fv = $k === Type::KIND_FLOAT ? $arg : new \Compile\Mir\Cast('float', $arg, Type::float_());
                $piece = new Call('__mc_fmt_f', [new \Compile\Mir\StringConst($core, Type::string_()), $fv], Type::string_());
            } else {
                $piece = new Call(Routes::ROUTES['sprintf'], [new \Compile\Mir\StringConst($spec, Type::string_()),
                    new \Compile\Mir\ArrayLit([new \Compile\Mir\ArrayElement_(null, $arg)], Type::vec(Type::cell()))], Type::string_());
            }
            if ($lit !== '') {
                $parts[] = new \Compile\Mir\StringConst($lit, Type::string_());
                $lit = '';
            }
            $fresh = $fresh || $piece instanceof Call;
            $parts[] = $piece;
        }
        if ($seq !== \count($args)) {
            return null;
        }
        if ($lit !== '') {
            $parts[] = new \Compile\Mir\StringConst($lit, Type::string_());
        }
        if (\count($parts) === 1 && !$fresh) {
            return null;
        }
        $out = $parts[0];
        for ($p = 1; $p < \count($parts); $p++) {
            $out = new \Compile\Mir\Concat($out, $parts[$p]);
        }
        return $out;
    }

    /** @param Node[] $args */
    private function synth(string $fn, array $args, Type $t, Call $n): Call
    {
        $c = new Call($fn, $args, $t);
        $c->line = $n->line;
        $c->ownLive = $n->ownLive;
        return $c;
    }

    /** Builtins whose first parameter is a non-nullable string: name → its php parameter name. */
    private const NULL_STR_FNS = ['strlen' => 'string', 'substr' => 'string', 'str_repeat' => 'string', 'ord' => 'character'];

    /** The output-buffer primitives (prelude/ob.php): builtin → the runtime helper it calls. */
    private const OB_SYMS = [
        '__mir_ob_push' => Runtime::OB_PUSH, '__mir_ob_pop' => Runtime::OB_POP, '__mir_ob_level' => Runtime::OB_LEVEL,
        '__mir_ob_len' => Runtime::OB_LEN, '__mir_ob_peek' => Runtime::OB_PEEK, '__mir_ob_take' => Runtime::OB_TAKE,
        '__mir_ob_clean' => Runtime::OB_CLEAN, '__mir_ob_inuse' => Runtime::OB_INUSE, '__mir_ob_incb' => Runtime::OB_INCB,
        '__mir_ob_implicit' => Runtime::OB_IMPLICIT,
    ];
    /** How many arguments each takes. */
    private const OB_ARGC = [
        '__mir_ob_push' => 0, '__mir_ob_pop' => 0, '__mir_ob_level' => 0, '__mir_ob_len' => 1, '__mir_ob_peek' => 1,
        '__mir_ob_take' => 1, '__mir_ob_clean' => 1, '__mir_ob_inuse' => 2, '__mir_ob_incb' => 1, '__mir_ob_implicit' => 1,
    ];

    /** @param Node[] $a */
    private function obBuiltin(string $name, array $a): int
    {
        $sym = self::OB_SYMS[$name];
        if (\count($a) !== self::OB_ARGC[$name]) {
            $this->reject('builtin ' . $name . ' with ' . \count($a) . ' args', '');
        }
        /** @var int[] $v */
        $v = [];
        foreach ($a as $x) {
            $this->int($x);
            $v[] = $this->expr($x);
        }
        if ($sym === '') {
            return $this->kInt(0);
        }
        // peek / take / push / pop / level / len answer a word; the rest are statements
        if ($name === '__mir_ob_clean' || $name === '__mir_ob_inuse' || $name === '__mir_ob_incb' || $name === '__mir_ob_implicit') {
            $this->call($sym, $v, '');
            return $this->kInt(0);
        }
        return $this->call($sym, $v, 'i');
    }

    /**
     * Primitive builtins lowered inline or to a {@see StdRuntime} helper; -1 when `$n` is none of them
     * (or not in a lowered form: the caller goes on to the older builtins and finally refuses).
     */
    private function stdBuiltin(Call $n): int
    {
        $name = $n->function;
        $a = $n->args;
        $argc = \count($a);
        if ($argc >= 1 && $a[0]->type->kind === Type::KIND_NULL && isset(self::NULL_STR_FNS[$name])) {
            // a literal null into the string parameter: the project rule's TypeError ({@see nullStrArg}), raised at run time
            $this->raiseIf('eq', $this->kInt(0), 0, true, 'TypeError', $name . '(): Argument #1 ($' . self::NULL_STR_FNS[$name] . ') must be of type string, null given');
            return $name === 'strlen' || $name === 'ord' ? $this->kInt(0) : $this->nullStr();
        }
        if (isset(StdRuntime::CURSOR_MODES[$name]) && $argc === 1 && (self::kind($a[0]->type) === 'a'
            || (self::kind($a[0]->type) === 'c' && (($a[0] instanceof \Compile\Mir\LoadLocal && ($this->isRef($a[0]->name) || isset($this->locals[$a[0]->name])))
                || $a[0] instanceof \Compile\Mir\PropertyAccess_
                || ($a[0] instanceof \Compile\Mir\StaticProp_ && !isset($this->globalBinding[$a[0]->global]))
                || $a[0] instanceof \Compile\Mir\ArrayAccess_)))) {
            return $this->cursorOp($n);
        }
        if ($name === 'fn_to_ptr' && $argc === 1 && $a[0] instanceof \Compile\Mir\StringConst) {
            return $this->fnToPtr(\ltrim($a[0]->value, '\\'));
        }
        if ($name === '__ryu_msp' && $argc === 4) {
            /** @var int[] $v */
            $v = [];
            foreach ($a as $x) {
                $this->int($x);
                $v[] = $this->expr($x);
            }
            return $this->call(StdRuntime::RYU_MSP, $v, 'i');
        }
        if (($name === '__mc_fmt_int' || $name === '__mc_fmt_float' || $name === '__mc_fmt_str') && $argc === 2
            && self::kind($a[0]->type) === 's') {
            $mark = \count($this->tmpV);
            $cf = $this->expr($a[0]);
            $this->holdIfFresh($a[0], $cf);
            $rel = -1;
            if ($name === '__mc_fmt_str') {
                $v = $this->strOperand($a[1]);
                $rel = $this->freshStr($a[1]) ? $v : -1;
                $sym = StdRuntime::FMT_S;
            } elseif ($name === '__mc_fmt_float') {
                $v = self::kind($a[1]->type) === 'c' ? $this->numOf($a[1], 'f') : $this->asF($a[1]);
                $sym = StdRuntime::FMT_F;
            } else {
                $v = $this->numOf($a[1], 'i');
                $sym = StdRuntime::FMT_I;
            }
            $this->truncTmp($mark);
            $d = $this->call($sym, [$cf, $v], 's');
            if ($rel >= 0) {
                $this->release($rel);
            }
            if ($this->freshStr($a[0])) {
                $this->release($cf);
            }
            return $d;
        }
        if (($name === 'max' || $name === 'min') && $argc === 1 && !self::hasSpread($a) && self::kind($a[0]->type) !== '') {
            // the one-array form: the stdlib's php body (zend_hash_minmax; a non-array its TypeError), converted to the result's class
            $fn = '__mc_minmax_of';
            if (!isset($this->callees[$fn])) {
                $this->reject('builtin ' . $name . ' (' . $fn . ' not loaded)', $a[0]->type->toString());
            }
            return $this->cellResult($n->type, $this->userCall($this->synth($fn, [$a[0], new BoolConst($name === 'max', Type::bool_())], Type::cell(), $n)));
        }
        if (($name === 'max' || $name === 'min') && ((self::hasSpread($a) && !($a[0] instanceof \Compile\Mir\Spread_))
            || ($argc >= 2 && (self::kind($n->type) === 'c' || !$this->scalarMinMax($n))))) {
            // operands other than int / float scalars (strings, arrays, objects, mixed ones) and `max($x, ...$ys)`: the
            // stdlib's php bodies — two operands the two-argument one (its tie and uncomparable answers), more the
            // variadic loop over the packed operands (a leading positional keeps it two or more;
            // ponytail: an empty spread makes php's one-argument form an error, here the max of one)
            $isMax = new BoolConst($name === 'max', Type::bool_());
            if ($argc === 2 && !self::hasSpread($a)) {
                $fn = '__mc_minmax2';
                $args = [$a[0], $a[1], $isMax];
            } else {
                $fn = '__mc_minmax_n';
                /** @var \Compile\Mir\ArrayElement_[] $els */
                $els = [];
                foreach ($a as $x) {
                    $els[] = new \Compile\Mir\ArrayElement_(null, $x);
                }
                $args = [new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell())), $isMax];
            }
            if (!isset($this->callees[$fn])) {
                $this->reject('builtin ' . $name . ' (' . $fn . ' not loaded)', $n->type->toString());
            }
            return $this->cellResult($n->type, $this->userCall($this->synth($fn, $args, Type::cell(), $n)));
        }
        if (($name === 'max' || $name === 'min') && $argc >= 2) {
            // two or more int or float scalars (the result's class), inline
            $rk = self::kind($n->type);
            if (!$this->scalarMinMax($n)) {
                $this->reject('builtin ' . $name, $n->type->toString());
            }
            $f = $rk === 'f';
            $d = $f ? $this->f->newFvreg() : $this->f->newVreg();
            // a cell operand (the front end proved the result's class) converts like a typed boundary
            $this->emit(new LirOp('mov', $d, [self::kind($a[0]->type) === 'c' ? $this->numOf($a[0], $rk) : ($f ? $this->asF($a[0]) : $this->expr($a[0]))]));
            for ($i = 1; $i < $argc; $i++) {
                $v = self::kind($a[$i]->type) === 'c' ? $this->numOf($a[$i], $rk) : ($f ? $this->asF($a[$i]) : $this->expr($a[$i]));
                $take = $this->f->newBlock();
                $keep = $this->f->newBlock();
                if ($argc === 2) {
                    // php's two-argument body: max keeps the left when `l >= r`, min when `l < r` (a tie or a NaN hands
                    // back the right)
                    $this->emit(new LirOp('cbr', -1, [$d, $v], 0, false, '', $name === 'max' ? 'ge' : ($f ? 'mi' : 'lt'), $keep->id, $take->id));
                } else {
                    // the variadic loop keeps the earlier operand on a tie and when a NaN makes the comparison false
                    $this->emit(new LirOp('cbr', -1, [$v, $d], 0, false, '', $name === 'max' ? 'gt' : ($f ? 'mi' : 'lt'), $take->id, $keep->id));
                }
                $this->start($take);
                $this->emit(new LirOp('mov', $d, [$v]));
                $this->start($keep);
            }
            return $d;
        }
        if (($name === '__mc_fast_list' || $name === '__mc_fast_cat') && $argc === 1) {
            // the bulk-copy fast paths of the prelude array functions: never taken natively (their
            // stdlib twins answer the same `false`), so the generic walk runs
            if ($this->freshArr($a[0])) {
                $this->reject('builtin ' . $name . ' of a fresh array', '');
            }
            return $this->kInt(0);
        }
        if ($name === '__mc_str_keys_into' && $argc === 2) {
            // `$out` becomes the string-keyed `$arr` itself (copied on its first write), when both have one element
            // shape. In the builtin, not as `$out = $arr` in PHP: the other backend answers false and must not be
            // typed by an assignment it never runs
            [$out, $src] = $a;
            if (!($out instanceof \Compile\Mir\LoadLocal) || !($src instanceof \Compile\Mir\LoadLocal)
                || !$out->type->isArray() || !$src->type->isArray() || self::unionShape($out) !== self::unionShape($src)) {
                return $this->kInt(0);
            }
            $v = $this->expr($src);
            $hit = $this->call(ArrayRuntime::STR_KEYS, [$v], 'i');
            $take = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$hit], 0, true, '', 'ne', $take->id, $join->id));
            $this->start($take);
            $this->call(ArrayRuntime::RETAIN, [$v], '');
            $this->arrRelease($this->expr($out));
            $this->writeBack($out, $v);
            $this->br($join);
            $this->start($join);
            return $hit;
        }
        if (($name === '__mc_list_range_into' || $name === '__mc_list_cat_into')) {
            // only behind `__mc_fast_list` / `__mc_fast_cat`, which answer false here
            $this->emit(new LirOp('trap'));
            return $this->kInt(0);
        }
        if ($name === '__mc_errno' && $argc === 0) {
            // errno of this thread (fibers share it: no switch sits between a failing call and its read)
            $p = $this->call(Target::errnoFn(), [], 'i');
            return $this->peekNarrow($p, 4, true);
        }
        if (($name === '__mir_stdin' || $name === '__mir_stdout' || $name === '__mir_stderr') && $argc === 0) {
            $this->stdioData();
            return $this->call(StdRuntime::STDIO, [$this->kInt(['__mir_stdin' => 0, '__mir_stdout' => 1, '__mir_stderr' => 2][$name])], 'i');
        }
        if (($name === 'print' || $name === '__mir_out_write_str') && $argc === 1) {
            $this->echo($a[0]);
            return $this->kInt($name === 'print' ? 1 : 0);
        }
        if (\str_starts_with($name, '__mir_ob_') && isset(self::OB_SYMS[$name])) {
            return $this->obBuiltin($name, $a);
        }
        if ($name === 'gc_collect_cycles' && $argc === 0) {
            // the cycle collector (cycles.md); an exception a destructor threw during it is raised after
            $cnt = $this->call(CycleRuntime::COLLECT, [], 'i');
            if ($this->rt !== null && $this->rt->dtorsThrow) {
                $this->call(CycleRuntime::RAISE, [], '');
            }
            return $cnt;
        }
        if ($name === '__mc_gc_roots' && $argc === 0) {
            return $this->call(CycleRuntime::NROOTS, [], 'i');
        }
        if (($name === 'gc_enable' || $name === 'gc_disable') && $argc === 0) {
            // php's gc_disable() stops the automatic run only: roots are still buffered
            $this->call(CycleRuntime::SET, [$this->kInt(CycleRuntime::ST_OFF), $this->kInt($name === 'gc_disable' ? 1 : 0)], '');
            return $this->kInt(0);
        }
        if ($name === 'gc_enabled' && $argc === 0) {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$this->call(CycleRuntime::STATE, [$this->kInt(CycleRuntime::ST_OFF)], 'i')], 0, true, '', 'eq'));
            return $d;
        }
        if ($name === 'flush' && $argc === 0) {
            $this->call(Runtime::FLUSH, [], '');
            return $this->kInt(0);
        }
        if ($name === '__mir_clock_ns' && $argc === 1) {
            $this->int($a[0]);
            return $this->call(StdRuntime::CLOCK_NS, [$this->expr($a[0])], 'i');
        }
        if (($name === '__mir_env_count' && $argc === 0) || ($name === '__mir_env_at' && $argc === 1)) {
            // $_ENV / getenv(): libc's environ, "NAME=value" C strings up to a NULL (prelude/cli.php __mc_env)
            if (Target::$linux && !isset($this->ptrData[StdRuntime::ENVIRON_PTR])) {
                $this->ptrData[StdRuntime::ENVIRON_PTR] = \str_repeat("\0", 8);
                $this->relocs[StdRuntime::ENVIRON_PTR] = [0 => 'environ'];
            }
            $env = $this->call(StdRuntime::ENVIRON, [], 'i');
            if ($name === '__mir_env_at') {
                $this->int($a[0]);
                $d = $this->f->newVreg();
                $this->emit(new LirOp('ld', $d, [$this->alu('add', $env, $this->aluK('lsli', $this->expr($a[0]), 3))], 0));
                return $d;
            }
            $cnt = $this->f->newVreg();
            $this->emit(new LirOp('const', $cnt, [], 0));
            $loop = $this->f->newBlock();
            $more = $this->f->newBlock();
            $done = $this->f->newBlock();
            $this->br($loop);
            $this->start($loop);
            $w = $this->f->newVreg();
            $this->emit(new LirOp('ld', $w, [$this->alu('add', $env, $this->aluK('lsli', $cnt, 3))], 0));
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $done->id, $more->id));
            $this->start($more);
            $this->emit(new LirOp('mov', $cnt, [$this->aluK('addi', $cnt, 1)]));
            $this->br($loop);
            $this->start($done);
            return $cnt;
        }
        if ($name === '__mir_argc' && $argc === 0) {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('ld', $d, [$this->symAdr(StdRuntime::ARGC)], 0));
            return $d;
        }
        if ($name === '__mir_argv_at' && $argc === 1) {
            // the i-th raw C string, 0 past the end (prelude/cli.php copies it); a cell index (a dynamic call's thunk) converts
            if (self::kind($a[0]->type) === 'c') {
                $i = $this->numOf($a[0], 'i');
            } else {
                $this->int($a[0]);
                $i = $this->expr($a[0]);
            }
            $cnt = $this->f->newVreg();
            $this->emit(new LirOp('ld', $cnt, [$this->symAdr(StdRuntime::ARGC)], 0));
            $d = $this->f->newVreg();
            $this->emit(new LirOp('const', $d, [], 0));
            $in = $this->f->newBlock();
            $out = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$i, $cnt], 0, false, '', 'lo', $in->id, $out->id));
            $this->start($in);
            $v = $this->f->newVreg();
            $this->emit(new LirOp('ld', $v, [$this->symAdr(StdRuntime::ARGV)], 0));
            $w = $this->f->newVreg();
            $this->emit(new LirOp('ld', $w, [$this->alu('add', $v, $this->aluK('lsli', $i, 3))], 0));
            $this->emit(new LirOp('mov', $d, [$w]));
            $this->start($out);
            return $d;
        }
        if ($name === '__mc_pool_start' && $argc === 2) {
            // the async engine's blocking-offload thread ({@see OffloadRuntime}); the stdlib twin answers -1 (run inline)
            $this->int($a[0]);
            $this->int($a[1]);
            return $this->call(OffloadRuntime::START, [$this->expr($a[0]), $this->expr($a[1])], 'i');
        }
        if (isset(self::LIBM[$name]) && $argc === self::LIBM[$name]) {
            // php's math functions over libm (the LLVM path's intrinsics / libm calls): `double f(double[, double])`
            /** @var int[] $fv */
            $fv = [];
            foreach ($a as $x) {
                $fv[] = self::kind($x->type) === 'c' ? $this->numOf($x, 'f') : $this->asF($x);
            }
            $this->ffiLibs['m'] = true;
            return $this->call($name, $fv, 'f');
        }
        if ($name === 'log' && ($argc === 1 || $argc === 2)) {
            // log($x, $base) = ln x / ln base, as the LLVM path
            $this->ffiLibs['m'] = true;
            $lx = $this->call('log', [self::kind($a[0]->type) === 'c' ? $this->numOf($a[0], 'f') : $this->asF($a[0])], 'f');
            if ($argc === 1) {
                return $lx;
            }
            $lb = $this->call('log', [self::kind($a[1]->type) === 'c' ? $this->numOf($a[1], 'f') : $this->asF($a[1])], 'f');
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('fdiv', $d, [$lx, $lb]));
            return $d;
        }
        if ($name === 'pow' && $argc === 2) {
            // `**` too (the front end desugars it): a float result is libm pow; int ** int and the numeric-cell forms
            // are prelude/native's php rules
            $rk = self::kind($n->type);
            if ($rk === 'f') {
                /** @var int[] $fv */
                $fv = [];
                foreach ($a as $x) {
                    $fv[] = self::kind($x->type) === 'c' ? $this->numOf($x, 'f') : $this->asF($x);
                }
                $this->ffiLibs['m'] = true;
                return $this->call('pow', $fv, 'f');
            }
            $fn = $rk === 'i' && $n->type->kind === Type::KIND_INT && $a[0]->type->kind === Type::KIND_INT && $a[1]->type->kind === Type::KIND_INT ? Routes::IPOW : Routes::POW;
            $fd = $this->callees[$fn] ?? null;
            if ($fd === null) {
                $this->reject('builtin pow (no ' . $fn . ')', '');
            }
            return $this->invokeResult($n, $fd->returnType, $this->userCall($this->synth($fn, $a, $fd->returnType, $n)));
        }

        if (($name === 'is_a' || $name === 'is_subclass_of') && $argc === 3 && $a[2] instanceof BoolConst && $a[2]->value
            && self::kind($a[0]->type) === 's' && self::kind($a[1]->type) === 's') {
            // a class-name subject: the registry walks the parents and interfaces ({@see ReflData})
            return $this->userCall($this->synth('__nat_is_a_str', [$a[0], $a[1], new BoolConst($name === 'is_subclass_of', Type::bool_())], Type::bool_(), $n));
        }
        if ($name === 'is_a' && ($argc === 2 || ($argc === 3 && $a[2] instanceof BoolConst && !$a[2]->value)) && $a[1] instanceof \Compile\Mir\StringConst) {
            // a literal class and no class-string subject: `instanceof`
            return $this->expr(new Instanceof_($a[0], \ltrim($a[1]->value, '\\')));
        }
        if ($name === 'is_subclass_of' && ($argc === 2 || ($argc === 3 && $a[2] instanceof BoolConst)) && $a[1] instanceof \Compile\Mir\StringConst
            && self::kind($a[0]->type) === 'o') {
            // a literal class and an object subject: `instanceof` without the class itself
            return $this->instanceOf(new Instanceof_($a[0], \ltrim($a[1]->value, '\\')), true);
        }
        if (($name === 'is_a' || $name === 'is_subclass_of') && ($argc === 2 || ($argc === 3 && $a[2]->type->kind === Type::KIND_BOOL))
            && isset($this->callees[self::IS_A_ANY])) {
            // a runtime class (a string or an object: `$x instanceof $t`) or a run-time allow_string: the registry walks the
            // parents and interfaces
            $str = $argc === 3 ? $a[2] : new BoolConst($name === 'is_subclass_of', Type::bool_());
            return $this->userCall($this->synth(self::IS_A_ANY, [new \Compile\Mir\Box_($a[0], Type::cell()), new \Compile\Mir\Box_($a[1], Type::cell()),
                $str, new BoolConst($name === 'is_subclass_of', Type::bool_())], Type::bool_(), $n));
        }
        if ($name === '__float_bits' && $argc === 1) {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $d, [$this->asF($a[0])]));
            return $d;
        }
        if ($name === 'intval' && $argc === 2) {
            if ($a[1] instanceof IntConst && $a[1]->value === 10) {
                return $this->numOf($a[0], 'i');
            }
            $fd = $this->callees[Routes::INTVAL_BASE] ?? null;
            if ($fd === null) {
                $this->reject('builtin intval (no ' . Routes::INTVAL_BASE . ')', '');
            }
            return $this->userCall($this->synth(Routes::INTVAL_BASE, $a, Type::int_(), $n));
        }
        if (($name === 'intval' || $name === 'floatval') && $argc === 1) {
            return $this->numOf($a[0], $name === 'floatval' ? 'f' : 'i');
        }
        if ($name === '__mc_json_dec' && $argc === 3) {
            // the native json decoder (JsonRuntime): meaningful when `__mc_json_dec_ok()` answers 1 right after
            return $this->call(JsonRuntime::DEC, [$this->expr($a[0]), $this->expr($a[1]), $this->expr($a[2])], 'c');
        }
        if ($name === '__mc_json_dec_ok' && $argc === 0) {
            $p = $this->f->newVreg();
            $this->emit(new LirOp('adr', $p, [], 0, false, JsonRuntime::DOK));
            return $this->ldw($p, 0);
        }
        if ($name === '__mc_json_walk' && $argc === 4) {
            // the native json walker over an array (JsonRuntime): "" when the stdlib walks
            $this->late[self::JVIEW] = true;
            $c = $this->cellOf($a[0]);
            $d = $this->call(JsonRuntime::WALK, [$c, $this->expr($a[1]), $this->expr($a[2]), $this->expr($a[3])], 's');
            if ($this->cellOwned($a[0])) {
                $this->cellDrop($c);
            }
            return $d;
        }
        if ($name === '__mc_array_id' && $argc === 1) {
            // an array's buffer address (its identity while held), 0 for anything else (stdlib json_encode's recursion check)
            $k = self::kind($a[0]->type);
            if ($k === 'a') {
                return $this->expr($a[0]);
            }
            if ($k !== 'c') {
                return $this->kInt(0);
            }
            $c = $this->cellOf($a[0]);
            $p = $this->alu('and', $c, $this->kInt(MemoryAbi::CELL_PAYLOAD_MASK));
            $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $d = $this->f->newVreg();
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $yes->id, $no->id));
            $this->start($yes);
            $this->emit(new LirOp('mov', $d, [$p]));
            $this->br($join);
            $this->start($no);
            $this->emit(new LirOp('mov', $d, [$this->kInt(0)]));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        if ($name === 'spl_object_id' && $argc === 1 && self::kind($a[0]->type) === 'o') {
            $o = $this->expr($a[0]);
            $d = $this->objHandle($o);
            if ($this->freshObj($a[0])) {
                $this->objRelease($o);
            }
            return $d;
        }
        if ($name === '__mc_obj_addr' && $argc === 1 && \in_array(self::kind($a[0]->type), ['o', 'c'], true)) {
            // (prelude/weak.php) the object's address, unretained: what a WeakMap / WeakReference keeps
            if (self::kind($a[0]->type) === 'c') {
                $c = $this->cellOf($a[0]);
                $d = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
                if ($this->cellOwned($a[0])) {
                    $this->cellDrop($c);
                }
                return $d;
            }
            $o = $this->expr($a[0]);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$o]));
            if ($this->freshObj($a[0])) {
                $this->objRelease($o);
            }
            return $d;
        }
        if ($name === '__mc_weak_arm' && $argc === 0) {
            // point the free path's death hook at prelude/weak.php's forget ({@see ObjectRuntime::WEAK_HOOK})
            if ($this->rt->weakHook !== '') {
                $this->rt->bss[ObjectRuntime::WEAK_HOOK] = 8;
                $fa = $this->f->newVreg();
                $this->emit(new LirOp('adr', $fa, [], 0, false, $this->rt->weakHook));
                $ha = $this->f->newVreg();
                $this->emit(new LirOp('adr', $ha, [], 0, false, ObjectRuntime::WEAK_HOOK));
                $this->emit(new LirOp('st', -1, [$fa, $ha], 0));
            }
            return $this->kInt(0);
        }
        if ($name === '__nat_bt_objs' && $argc === 1) {
            // debug_backtrace's frame objects into a fresh Exception's trace vecs ({@see ObjectRuntime::BT_OBJS})
            $e = $this->expr($a[0]);
            if ($this->btEnt >= 0 && !$this->btPass && ObjectRuntime::$btShift === 6 && $this->ct->has('Exception')) {
                $cd = $this->ct->classes['Exception'];
                $this->call(ObjectRuntime::BT_OBJS, [$e, $this->btD, $this->kInt($cd->propertyOffset('traceNames')),
                    $this->kInt($cd->propertyOffset('traceLines'))], '');
            }
            return $this->kInt(0);
        }
        if ($name === '__mc_obj_from_addr' && $argc === 1) {
            // the live object at that address (the registry forgets it on the free path), retained and boxed
            $p = $this->intOperand($a[0]);
            $this->call(ObjectRuntime::RETAIN, [$p], '');
            return $this->boxPayload($p, MemoryAbi::CELL_TAG_OBJ);
        }
        if ($name === '__str_byte_at' && ($argc === 2 || $argc === 3) && self::kind($a[0]->type) === 's') {
            // the byte at an end-relative offset, 0 out of range; a third operand (a source read, #718) raises there
            $mark = \count($this->tmpV);
            $s = $this->expr($a[0]);
            $this->holdIfFresh($a[0], $s);
            // a cell index (`$pos = $eol + 2`, `$eol` from strpos tested against false) converted
            $i = $this->intOperand($a[1]);
            $this->truncTmp($mark);
            $len = $this->f->newVreg();
            $this->emit(new LirOp('ld', $len, [$s], MemoryAbi::STRING_LEN_OFFSET));
            $ix = $this->f->newVreg();
            $this->emit(new LirOp('mov', $ix, [$i]));
            $neg = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$i], 0, true, '', 'lt', $neg->id, $chk->id));
            $this->start($neg);
            $this->emit(new LirOp('add', $ix, [$i, $len]));
            $this->br($chk);
            $this->start($chk);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('const', $d, [], 0));
            $in = $this->f->newBlock();
            $join = $this->f->newBlock();
            $oob = $argc === 3 ? $this->f->newBlock() : $join;
            $this->emit(new LirOp('cbr', -1, [$ix, $len], 0, false, '', 'lo', $in->id, $oob->id));
            if ($argc === 3) {
                $saved = $this->enterCold($oob);
                $num = $this->call(Runtime::ITOA, [$i], 's');
                $msg = $this->call(Runtime::CONCAT, [$this->lit('Uninitialized string offset '), $num], 's');
                $this->release($num);
                $this->raise('OutOfBoundsException', $msg, true);
                $this->cur = $saved;
            }
            $this->start($in);
            $p = $this->f->newVreg();
            $this->emit(new LirOp('add', $p, [$s, $ix]));
            $this->emit(new LirOp('ldb', $d, [$p]));
            $this->br($join);
            $this->start($join);
            if ($this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        if ($name === 'strlen' && $argc === 1 && \in_array(self::kind($a[0]->type), ['c', 'i', 'f'], true)) {
            // php's string form of the cell (a TypeError for an array) or of a scalar (the coercion of a non-strict call), then its length
            $s = $this->strOperand($a[0]);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('ld', $d, [$s], MemoryAbi::STRING_LEN_OFFSET));
            $this->release($s);
            return $d;
        }
        if ($name === '__mir_return_value_type' && $argc === 1 && self::kind($a[0]->type) === 'c') {
            $cell = $this->cellOf($a[0]);
            $typeName = $this->call(CellRuntime::TYPENAME, [$cell, $this->kInt(CellRuntime::K_CELL)], 's');
            if ($this->cellOwned($a[0])) {
                $this->cellDrop($cell);
            }
            return $typeName;
        }
        if ($name === 'get_class' && $argc === 1 && self::kind($a[0]->type) === 'c') {
            // the class of an OBJ cell, php's TypeError for anything else
            $c = $this->cellOf($a[0]);
            $t = $this->f->newVreg();
            $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $tn = $this->call(CellRuntime::TYPENAME, [$c, $this->kInt(CellRuntime::K_CELL)], 's');
            $m1 = $this->call(Runtime::CONCAT, [$this->lit('get_class(): Argument #1 ($object) must be of type object, '), $tn], 's');
            $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' given')], 's');
            $this->release($m1);
            $this->raise('TypeError', $m2, true);
            $this->cur = $saved;
            $this->start($ok);
            $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            if ($this->rt !== null) {
                $this->rt->needsCname = true;
            }
            $s = $this->call(CellRuntime::CNAME, [$cid], 's');
            if ($this->cellOwned($a[0])) {
                $this->cellDrop($c);
            }
            return $s;
        }
        if ($name === 'get_class' && $argc === 1 && \in_array(self::kind($a[0]->type), ['s', 'a'], true)) {
            // a string / array never names a class: php's TypeError (the string arm of a `$c::m()` class-name join)
            $c = $this->cellOf($a[0]);
            $tn = $this->call(CellRuntime::TYPENAME, [$c, $this->kInt(CellRuntime::K_CELL)], 's');
            if ($this->cellOwned($a[0])) {
                $this->cellDrop($c);
            }
            $m1 = $this->call(Runtime::CONCAT, [$this->lit('get_class(): Argument #1 ($object) must be of type object, '), $tn], 's');
            $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' given')], 's');
            $this->release($m1);
            $this->raise('TypeError', $m2, true);
            $this->start($this->f->newBlock());
            return $this->nullStr();
        }
        if (($name === '__unsafe_checked' || $name === '__native_backend') && $argc === 0) {
            return $this->kInt(self::backendTruth($n) === true ? 1 : 0);
        }
        if (($name === '__unsafe_utf8_flags' || $name === '__unsafe_utf8_mark') && self::kind($a[0]->type) === 's' && !$this->freshStr($a[0])) {
            $s = $this->expr($a[0]);
            if ($name === '__unsafe_utf8_mark') {
                $this->call(Runtime::MARK, [$s, $this->intVal($a[1])], '');
                return $this->kInt(0);
            }
            $w = $this->f->newVreg();
            $this->emit(StrHdr::wordOp($w, $s));
            return $this->aluK('lsri', $w, MemoryAbi::STRING_UTF8_SHIFT);
        }
        if ($name === '__unsafe_str_alloc' && $argc === 1) {
            $this->intLike($a[0]);
            return $this->call(Runtime::ALLOC, [$this->expr($a[0])], 's');
        }
        if (($name === 'cstr_to_str' && $argc === 1) || ($name === 'str_from_buffer' && $argc === 2)) {
            // a C string / buffer copied into a fresh php string (`Ffi\Ptr` is an int-class value here)
            // (a cell: a `Ptr|false|null` union, a mixed slot — its address)
            $p = $this->intVal($a[0]);
            return $this->call(StdRuntime::STR_FROM, [$p, $argc === 2 ? $this->intVal($a[1]) : $this->kInt(-1)], 's');
        }
        if (($name === 'array_key_first' || $name === 'array_key_last') && $argc === 1 && self::kind($a[0]->type) === 'a') {
            $arr = $this->arrBase($a[0]);
            $k = $this->call(StdRuntime::KEY_END, [$arr, $this->kInt($name === 'array_key_last' ? 1 : 0)], 'c');
            $this->doneWith($a[0], $arr, $k);
            if (self::kind($n->type) !== 'c') {
                $this->reject('builtin ' . $name, $n->type->toString());
            }
            if (!$this->cellOwned($n)) {
                // the key is +1 (a big int is a box): a consumer the plan says borrows leaves it to the site
                $this->holdCellResult($k);
            }
            return $k;
        }
        if (($name === 'array_pop' || $name === 'array_shift' || $name === 'array_unshift') && $argc >= 1 && self::kind($a[0]->type) === 'a'
            && ($name === 'array_unshift' || $argc === 1)) {
            return $this->arrayEndOp($n);
        }
        $r = $this->ptrBuiltin($n);
        if ($r >= 0) {
            return $r;
        }
        if ($name === 'is_object' && $argc === 1) {
            return $this->isObject($a[0]);
        }
        if (($name === 'count' || $name === 'sizeof') && $argc === 1 && \in_array(self::kind($a[0]->type), ['c', 's', 'i', 'f'], true)) {
            return $this->cellCount($a[0]);
        }
        if ($name === 'ord' && $argc === 1 && self::kind($a[0]->type) === 's') {
            $s = $this->expr($a[0]);
            $this->nullStrArg('ord', 1, 'character', $s);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('ldb', $d, [$s]));
            if ($this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        if ($name === 'chr' && $argc === 1 && self::kind($a[0]->type) === 'i') {
            $this->data[StdRuntime::CHR_TABLE] = StdRuntime::chrTable();
            $v = $this->aluK('andi', $this->expr($a[0]), 255);
            $off = $this->f->newVreg();
            $this->emit(new LirOp('mul', $off, [$v, $this->kInt(StdRuntime::CHR_STRIDE)]));
            $t = $this->adrSym(StdRuntime::CHR_TABLE);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('add', $d, [$t, $off]));
            return $this->aluK('addi', $d, MemoryAbi::STRING_HEADER_SIZE);
        }
        if ($name === 'substr' && ($argc === 2 || $argc === 3) && \in_array(self::kind($a[0]->type), ['s', 'c', 'i', 'f'], true)
            && \in_array(self::kind($a[1]->type), ['i', 'c', 'f'], true) && ($argc === 2 || \in_array(self::kind($a[2]->type), ['i', 'c', 'f'], true)
                || $a[2] instanceof NullConst)) {
            $mark = \count($this->tmpV);
            $cellS = self::kind($a[0]->type) !== 's';
            // a cell / int / float subject (`substr($interval->f, 2)`): its php string form, a +1 this call gives back
            $s = $cellS ? $this->strOperand($a[0]) : $this->expr($a[0]);
            if ($cellS) {
                $this->pushTmp($s, 's');
            } else {
                $this->holdIfFresh($a[0], $s);
                $this->nullStrArg('substr', 1, 'string', $s);
            }
            $st = self::kind($a[1]->type) === 'c' ? $this->numOf($a[1], 'i') : $this->truncInt($a[1]);
            $has = $argc === 3 && !($a[2] instanceof NullConst);
            $hv = $this->kInt($has ? 1 : 0);
            if ($has && self::kind($a[2]->type) === 'c') {
                // a `?int` length: null means "to the end"
                $c = $this->cellOf($a[2]);
                $this->emit(new LirOp('cset', $hv, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
                $ln = $this->call(CellRuntime::TO_INT, [$c], 'i');
                if ($this->cellOwned($a[2])) {
                    $this->cellDrop($c);
                }
            } else {
                $ln = $has ? $this->truncInt($a[2]) : $this->kInt(0);
            }
            $this->truncTmp($mark);
            $d = $this->call(StdRuntime::SUBSTR, [$s, $st, $ln, $hv], 's');
            if ($cellS || $this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        return -1;
    }

    /** An int parameter's argument: a float (`substr($s, 0, floor($n / 2))`) is php's truncation toward zero. */
    private function truncInt(Node $n): int
    {
        $v = $this->expr($n);
        if (self::kind($n->type) !== 'f') {
            return $v;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('f2i', $d, [$v]));
        return $d;
    }

    /**
     * `__mc_nbuf_<op>(…)` ({@see NbufRuntime}) / `__mc_hmap_<op>(…)` ({@see HmapRuntime}): ints by php's coercion, a
     * cell operand borrowed (the runtime retains what it keeps).
     */
    private function nbufCall(Call $n): int
    {
        $hmap = HmapRuntime::op($n->function);
        $op = $hmap !== '' ? $hmap : NbufRuntime::op($n->function);
        $sig = $hmap !== '' ? \Compile\Mir\RuntimeLibrary::hmapSig($op) : \Compile\Mir\RuntimeLibrary::nbufSig($op);
        if (\strlen($sig) !== \count($n->args) + 1) {
            $this->reject('nbuf builtin arity', $n->function);
        }
        /** @var int[] $args */
        $args = [];
        /** @var int[] $drops */
        $drops = [];
        foreach ($n->args as $i => $a) {
            if ($sig[$i] === 'f') {
                $args[] = $this->asF($a);
            } elseif ($sig[$i] === 'c') {
                $c = $this->cellOf($a);
                $args[] = $c;
                if ($this->cellOwned($a)) {
                    $drops[] = $c;
                }
            } else {
                $args[] = $this->intArg($a, $n->function . '(): Argument #' . (string)($i + 1));
            }
        }
        $ret = $sig[\count($n->args)];
        $d = $this->call(($hmap !== '' ? '__nrt_hmap_' : '__nrt_nbuf_') . $op, $args, $ret === 'v' ? '' : $ret);
        foreach ($drops as $c) {
            $this->cellDrop($c);
        }
        return $ret === 'v' ? $this->kInt(0) : $d;
    }

    /**
     * `(int)` / `(float)` (`$to` i / f) of any scalar or cell (`intval` / `floatval` too): php's explicit cast —
     * a string by its leading numeric prefix, never a raise — through the cell cast helpers; `$to` b: a
     * string's or cell's truthiness.
     */
    private function numOf(\Compile\Mir\Node $a, string $to): int
    {
        $k = self::kind($a->type);
        if ($to === 'b' && $k !== 's' && $k !== 'c') {
            $this->reject('bool cast', $a->type->toString());
        }
        if ($k === $to && $a->type->kind !== Type::KIND_BOOL) {
            return $this->expr($a);
        }
        if ($k === 'i' && $to === 'f') {
            return $this->asF($a);
        }
        if ($k === 'i') {
            return $this->expr($a);
        }
        if ($k === 'f') {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('f2i', $d, [$this->expr($a)]));
            return $d;
        }
        if ($k !== 's' && $k !== 'c') {
            $this->reject('numeric cast', $a->type->toString());
        }
        $c = $this->cellOf($a);
        $r = $this->call($to === 'f' ? CellRuntime::TO_FLOAT : ($to === 'b' ? CellRuntime::TRUTHY : CellRuntime::TO_INT), [$c], $to === 'f' ? 'f' : 'i');
        if ($k === 's' ? $this->freshStr($a) : $this->cellOwned($a)) {
            if ($k === 's') {
                $this->release($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
            } else {
                $this->cellDrop($c);
            }
        }
        return $r;
    }

    private function isObject(\Compile\Mir\Node $a): int
    {
        $k = self::kind($a->type);
        if (self::enumOf($a->type) !== null) {
            // a typed enum value is its case's ordinal (0 for the first case): a case is an object
            $this->stmt($a);
            return $this->kInt(1);
        }
        if ($k === 'o') {
            $o = $this->expr($a);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$o], 0, true, '', 'ne'));
            if ($this->freshObj($a)) {
                $this->objRelease($o);
            }
            return $d;
        }
        if ($k !== 'c') {
            if (!self::isNull($a)) {
                $this->expr($a);
            }
            return $this->kInt(0);
        }
        $c = $this->cellOf($a);
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $d = $this->f->newVreg();
        $this->emit(new LirOp('cset', $d, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq'));
        if ($this->cellOwned($a)) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /** The array payload of cell `$c`, or php's TypeError `$site, <type> given` for anything else. */
    private function cellArrayOr(int $c, string $site): int
    {
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $tn = $this->call(CellRuntime::TYPENAME, [$c, $this->kInt(CellRuntime::K_CELL)], 's');
        $m1 = $this->call(Runtime::CONCAT, [$this->lit($site . ', '), $tn], 's');
        $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' given')], 's');
        $this->release($m1);
        $this->raise('TypeError', $m2, true);
        $this->cur = $saved;
        $this->start($ok);
        return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
    }

    private function cellCount(\Compile\Mir\Node $a): int
    {
        $c = $this->cellOf($a);
        $r = $this->f->newVreg();
        $arrB = $this->f->newBlock();
        $join = $this->f->newBlock();
        $h = $this->anyClassIs('Countable') ? $this->cellShareFor('c', 'count', false, null) : '';
        if ($h !== '') {
            // an array counts here; anything else (Countable by class, php's TypeError) is the shared helper's
            $objB = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $objB->id, $arrB->id));
            $this->start($objB);
            $this->emit(new LirOp('mov', $r, [$this->cellShareCall($h, $c, $a->line)]));
            $this->br($join);
            $this->start($arrB);
            $this->emit(new LirOp('mov', $r, [$this->call(ArrayRuntime::COUNT, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)], 'i')]));
            $this->start($join);
            if ($this->cellOwned($a)) {
                $this->cellDrop($c);
            }
            return $r;
        }
        if ($this->anyClassIs('Countable')) {
            // a Countable object (an ArrayObject in a `mixed`): its count() by class
            $ok = $this->instanceOfCell(new Instanceof_(new \Compile\Mir\LoadLocal($this->bindCellRecv($c), Type::cell()), 'Countable'));
            $objB = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ok], 0, true, '', 'ne', $objB->id, $arrB->id));
            $this->start($objB);
            $mc = new \Compile\Mir\MethodCall_(new \Compile\Mir\LoadLocal($this->bindCellRecv($c), Type::cell()), 'count', [], Type::int_());
            $mc->line = $a->line;
            // (only Countable classes: a `__call` class is not asked for count(), php's TypeError is)
            $this->emit(new LirOp('mov', $r, [$this->cellMethodCall($mc, 'Countable')]));
            $this->br($join);
        }
        $this->start($arrB);
        $arr = $this->cellArrayOr($c, 'count(): Argument #1 ($value) must be of type Countable|array');
        $this->emit(new LirOp('mov', $r, [$this->call(ArrayRuntime::COUNT, [$arr], 'i')]));
        $this->start($join);
        if ($this->cellOwned($a)) {
            $this->cellDrop($c);
        }
        return $r;
    }

    /**
     * The class ids that are-a `$class`, enum cases included: the one set both the cell test and the object test match.
     * `$strict` (is_subclass_of) leaves out `$class` itself.
     * @return int[]
     */
    private function instanceIds(string $class, bool $strict = false): array
    {
        /** @var array<int, bool> $want */
        $want = [];
        foreach ($this->ct->idsOf($class) as $id) {
            $want[$id] = true;
        }
        if ($strict && $this->ct->has($class) && !$this->ct->isInterface($class)) {
            unset($want[$this->ct->classId($class)]);
        }
        /** @var int[] $ids */
        $ids = [];
        foreach ($this->ct->concrete($class) as $k) {
            if (isset($want[$this->ct->classId($k)])) {
                $ids[] = $this->ct->classId($k);
            }
        }
        foreach (self::$enumDefs as $en) {
            // an enum case is an instance of `UnitEnum`, a backed one of `BackedEnum` (an enum without methods has
            // no ClassDef: its singletons carry its class id)
            $eid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            if ($this->enumIsA($en, $class) && !\in_array($eid, $ids, true)) {
                $ids[] = $eid;
            }
        }
        if (\strcasecmp(\ltrim($class, '\\'), 'Closure') === 0) {
            $ids[] = $this->ct->closureId;
        }
        return $ids;
    }

    /**
     * `$x instanceof T` on a cell: an OBJ atom whose class id is one of T's concrete classes. A class
     * the program never declares (`\Resource` without the resource prelude) answers false.
     */
    private function instanceOfCell(Instanceof_ $n): int
    {
        if (NativeLib::$building) {
            return $this->importInstanceOf($n);
        }
        $ids = $this->instanceIds($n->class);
        $c = $this->cellOf($n->operand);
        $own = $this->cellOwned($n->operand);
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        if (\count($ids) > 0) {
            $t = $this->f->newVreg();
            $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
            $test = $this->f->newBlock();
            $yes = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $test->id, $join->id));
            $this->start($test);
            $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            $this->cidIn($cid, $ids, $yes, $join, [(string)$n->class]);
            $this->start($yes);
            $this->emit(new LirOp('const', $d, [], 1));
            $this->start($join);
        }
        if ($own) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * By-value `foreach` over a cell (a `mixed` subject): php's TypeError unless it holds an array, then
     * the array walk of {@see foreachArray} with every value a cell made from the element by the buffer's
     * hint ({@see StdRuntime::ELEM_CELL}, a borrow) and every key a cell. ponytail: object subjects
     * (property iteration, Traversable) are refused at run time as the TypeError.
     */
    private function foreachCell(Foreach_ $fe): void
    {
        if ($fe->byRef) {
            $this->reject('foreach', $fe->array->type->toString());
        }
        $owned = false;
        $done = null;
        if (self::kind($fe->array->type) === 'o') {
            // a plain object walks its visible properties: php's `(array)` view, owned by the loop, keys php's property names
            $arr = $this->call(ArrayRuntime::NAME_KEYS, [$this->objPropsView($fe->array)], 'i');
            $owned = true;
            $this->iterOwned[] = $arr;
        } elseif (self::kind($fe->array->type) === 'a') {
            // foreachArray's subject rules: a fresh subject is owned by the loop, a body that writes it walks a copy
            $arr = $this->expr($fe->array);
            $owned = $this->freshArr($fe->array);
            if ($fe->array === $this->propWalkView) {
                // a cell's plain object ({@see LowerCellObjects::cellForeachObj}): its view, keys php's property names
                $arr = $this->call(ArrayRuntime::NAME_KEYS, [$arr], 'i');
            }
            if (!$owned && $this->bodyMutates($fe)) {
                $arr = $this->call(ArrayRuntime::COPY, [$arr], 'i');
                $owned = true;
            }
            if ($owned) {
                $this->iterOwned[] = $arr;
            }
        } else {
            $c = $this->cellOf($fe->array);
            if ($this->cellOwned($fe->array)) {
                // a fresh cell subject (a call's result, an erased receiver's typed-array read): held by the site, so
                // the loop walks a borrow and every exit of it is covered
                $this->holdCellResult($c);
            }
            if ($this->anyClassIs('Iterator') || $this->anyClassIs('IteratorAggregate')) {
                // an object subject walks its iterator ({@see LowerCellObjects::cellForeachObj})
                $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
                $ob = $this->f->newBlock();
                $nb = $this->f->newBlock();
                $done = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
                $this->start($ob);
                $this->cellForeachObj($fe, $c, $nb);
                $this->br($done);
                $this->start($nb);
            }
            // an array subject is retained for the loop; a plain object walks its `(array)` view (fresh)
            $arr = $this->f->newVreg();
            $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $ob = $this->f->newBlock();
            $ab = $this->f->newBlock();
            $sj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $ab->id));
            $this->start($ob);
            if (NativeLib::$building) {
                // (every object walked its iterator: {@see importIter})
                $this->emit(new LirOp('trap'));
            } else {
                $this->late[self::CARR] = true;
                $this->late[self::OVIEW] = true;
                $view = $this->call(self::CARR, [$c], 'i');
                $this->emit(new LirOp('mov', $arr, [$this->call(ArrayRuntime::NAME_KEYS, [$view], 'i')]));
                $this->br($sj);
            }
            $this->start($ab);
            // null or another scalar: php's warning text as the TypeError (warnings-are-exceptions)
            $this->emit(new LirOp('mov', $arr, [$this->cellArrayOr($c, 'foreach() argument must be of type array|object')]));
            $this->call(ArrayRuntime::RETAIN, [$arr], '');
            $this->start($sj);
            $owned = true;
            $this->iterOwned[] = $arr;
        }
        $len = $this->call(ArrayRuntime::LIVE_LEN, [$arr], 'i');
        $i = $this->f->newVreg();
        $this->emit(new LirOp('const', $i, [], 0));
        $base = $this->f->newVreg();
        $stride = $this->f->newVreg();
        $hs = $this->f->newVreg();
        $fl = $this->f->newVreg();
        $bodyB = $this->f->newBlock();
        $stepB = $this->f->newBlock();
        $exit = $this->f->newBlock();
        $setup = $this->f->newBlock();
        // the arena mark is taken before the empty-loop branch: the exit restores it on every path
        $arena = new ArenaContext();
        // one body behind one save (not LLVM's run-time classified arms, which canResetForeach refuses for an erased
        // base): the body's own verdict. A base the native fixups re-kinded to a cell after ApplyMemoryMode (a join of
        // differently represented arms) keeps the arena allocations that verdict let the body make
        $reset = !$fe->byRef && $arena->canResetPerIteration(null, $fe->body, null, $this->fd->body, $this->fd->isGenerator, $this->paramNames);
        if (!$reset && $arena->holdsArena(null, $fe->body, null)) {
            $this->reject('arena allocation in a foreach without a reset', '');
        }
        $cur = -1;
        $used = -1;
        if ($reset) {
            $cur = $this->call(Runtime::ARENA_CUR, [], 'i');
            $used = $this->call(Runtime::ARENA_USED, [], 'i');
        }
        $this->emit(new LirOp('cbr', -1, [$len], 0, true, '', 'eq', $exit->id, $setup->id));
        $this->start($setup);
        $this->emit(new LirOp('ld', $fl, [$arr], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $this->emit(new LirOp('andi', $hs, [$fl], MemoryAbi::ARRAY_FLAG_HASHED));
        $sh = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $sh, [$hs], 4));
        $this->emit(new LirOp('addi', $stride, [$sh], 8, true));
        $this->emit(new LirOp('add', $base, [$arr, $sh]));
        $this->emit(new LirOp('addi', $base, [$base], MemoryAbi::ARRAY_HEADER_SIZE, true));
        $this->br($bodyB);
        $this->start($bodyB);
        $e = $this->f->newVreg();
        $this->emit(new LirOp('mul', $e, [$i, $stride]));
        $this->emit(new LirOp('add', $e, [$e, $base]));
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$e], 0));
        $val = $this->call(StdRuntime::ELEM_CELL, [$w, $fl], 'c');
        if ($this->isRef($fe->valueVar)) {
            $this->refAssign($fe->valueVar, $val);
        } else {
            if ($fe->ownCoOwn && isset($this->ownLocals[$fe->valueVar])) {
                $this->call(CellRuntime::RETAIN, [$val], '');
            }
            $this->ownOp($fe->ownDropValue);
            $this->assign($this->local($fe->valueVar), $val);
        }
        if ($fe->keyVar !== null && $this->isRef((string)$fe->keyVar) && ($this->localKind[(string)$fe->keyVar] ?? '') === 'c') {
            $this->foreachKeyRef((string)$fe->keyVar, $arr, $i);
        } elseif ($fe->keyVar !== null) {
            $this->ownOp($fe->ownDropKey);
            $kl = $this->local((string)$fe->keyVar);
            if (($this->localKind[(string)$fe->keyVar] ?? '') === 'i') {
                // an int key the front end proved (a list): the index, or a hashed entry's int key word
                $this->emit(new LirOp('mov', $kl, [$i]));
                $hk = $this->f->newBlock();
                $kd = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$hs], 0, true, '', 'ne', $hk->id, $kd->id));
                $this->start($hk);
                $this->emit(new LirOp('ld', $kl, [$e], MemoryAbi::ARRAY_ENTRY_KEY_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
                $this->start($kd);
            } else {
                $this->assign($kl, $this->call(ArrayRuntime::KEY_CELL_AT, [$arr, $i], 'c'));
            }
        }
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $stepB->id;
        $this->pushLoop($cur, $used, $owned ? $arr : -1);
        $this->loopBody($fe->body);
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($stepB);
        $this->emit(new LirOp('addi', $i, [$i], 1, true));
        if ($reset) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        $this->emit(new LirOp('cbr', -1, [$i, $len], 0, false, '', 'lt', $bodyB->id, $exit->id));
        $this->start($exit);
        if ($reset) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        if ($owned) {
            \array_pop($this->iterOwned);
            $this->arrRelease($arr);
        }
        if ($done !== null) {
            $this->start($done);
        }
    }

    /**
     * A foreach the dynamic-element walk takes: over a cell, or over an array whose element type the
     * front end erased (a bare `array` parameter of a stdlib body) — native arrays always carry their
     * element hint, so the value is the cell {@see StdRuntime::ELEM_CELL} makes of it.
     */
    private static function dynForeach(Foreach_ $fe): bool
    {
        $k = self::kind($fe->array->type);
        $el = $fe->array->type->element;
        return $k === 'c' || ($k === 'a' && ($el === null || $el->kind === Type::KIND_UNKNOWN || $el->kind === Type::KIND_CELL))
            || ($k === 'o' && $fe->iterClass === '' && !$fe->array->type->isGenerator())
            // a scalar subject: the cell walk raises php's warning text as the TypeError
            || (($k === 's' || $k === 'i' || $k === 'f') && self::enumOf($fe->array->type) === null);
    }

    /** The key var's class on the dynamic walk: 'i' when every read of it is typed int, else 'c'. */
    private static function dynKeyKind(Foreach_ $fe): string
    {
        /** @var \Compile\Mir\Node[] $stack */
        $stack = [$fe->body];
        while (\count($stack) > 0) {
            $n = \array_pop($stack);
            if ($n instanceof \Compile\Mir\LoadLocal && $n->name === $fe->keyVar && $n->type->kind !== Type::KIND_INT) {
                return 'c';
            }
            foreach ($n->children() as $c) {
                $stack[] = $c;
            }
        }
        return 'i';
    }

    /**
     * An element read: a typed slot's word as its class; an element of an erased array (`array<unknown>`)
     * read as a cell, made from the word by the buffer's hint (never the word reinterpreted as a cell).
     */
    private function erasedRead(\Compile\Mir\ArrayAccess_ $n, int $a, int $w): int
    {
        $el = $n->array->type->element;
        $erased = $el === null || $el->kind === Type::KIND_UNKNOWN || $el->kind === Type::KIND_CELL;
        $want = self::kind($n->type);
        if ($erased && $want !== 'c' && $want !== '') {
            // a field the front end typed (a shape / literal key) over a cell buffer: the cell, then its payload
            $c = $this->erasedRead(new \Compile\Mir\ArrayAccess_($n->array, $n->index, Type::cell()), $a, $w);
            if ($n->shapeCheck !== 0) {
                $this->shapeGuard($n, $c);
            }
            $e = self::enumOf($n->type);
            if ($e !== null) {
                return $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
            }
            if ($want === 'i') {
                return $this->call($n->type->kind === Type::KIND_BOOL ? CellRuntime::TRUTHY : CellRuntime::TO_INT, [$c], 'i');
            }
            if ($want === 'f') {
                return $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
            }
            if ($want === 'a' && self::typedElems($n->type)) {
                // a typed array out of a cell buffer (`$r[2]` a `string[]` in a `vec[cell]` row) may be a cell-hinted
                // one: converted to the claim's class (the same buffer, retained, when its hint already is), held to
                // the end of the statement as the borrow the read answers
                $this->raiseUsed['TypeError'] = true;
                $v = $this->typedConv($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK), $n->type, $this->convPre($n->type), $this->lit(' given'));
                $this->checkExc($this->stmtLive);
                $this->holdCellResult($this->boxPayload($v, MemoryAbi::CELL_TAG_ARRAY));
                return $v;
            }
            return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if ($want === 'c' && ($erased || self::enumOf($el) === null)) {
            // a `cell` element type does not prove a CELL buffer (a typed array passed where the front end erased keeps
            // its raw words), nor does a typed one a raw read (`$byName[$k]->p` typed cell over FunctionDef words): the hint decides
            $fl = $this->f->newVreg();
            $this->emit(new LirOp('ld', $fl, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
            $h = $this->aluK('andi', $fl, MemoryAbi::ARRAY_ELEM_HINT_MASK);
            $d = $this->f->newVreg();
            $this->f->cellVregs[$d] = true;
            $this->f->cellVregs[$w] = true;
            $this->emit(new LirOp('mov', $d, [$w]));
            $slow = $this->f->newBlock();
            $done = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'ne', $slow->id, $done->id));
            $saved = $this->enterCold($slow);
            $this->emit(new LirOp('call', $d, [$w, $fl], 0, false, StdRuntime::ELEM_CELL));
            $this->holdMintedElem($d, $fl);
            $this->br($done);
            $this->cur = $saved;
            $this->start($done);
            // a CELL buffer's word goes through the one element read (a REF cell derefs; a boxed raw word never is one)
            return $this->cellElemRead($d);
        }
        return $this->fromWord($n->type, $w);
    }

    /**
     * A shape field read ({@see \Compile\Mir\ArrayAccess_::$shapeCheck}): the docblock claim is checked against the cell's
     * kind (an int passes a float claim, null only a nullable field), else php's TypeError naming the field
     * (EmitLlvmArrays' `__mir_elem_kind_is`).
     */
    private function shapeGuard(\Compile\Mir\ArrayAccess_ $n, int $c): void
    {
        $t = $n->type;
        $k = $t->kind;
        $tags = match (true) {
            $k === Type::KIND_BOOL => [MemoryAbi::CELL_TAG_BOOL],
            $k === Type::KIND_INT => [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT],
            $k === Type::KIND_FLOAT => [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, -1],
            $k === Type::KIND_STRING => [MemoryAbi::CELL_TAG_PTR],
            $t->isArray() => [MemoryAbi::CELL_TAG_ARRAY],
            $k === Type::KIND_OBJ => [MemoryAbi::CELL_TAG_OBJ],
            default => [],
        };
        if ($tags === []) {
            return;
        }
        if ($n->shapeCheck === 2) {
            $tags[] = MemoryAbi::CELL_TAG_NULL;
        }
        $ok = $this->f->newBlock();
        $tag = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        foreach ($tags as $tg) {
            $next = $this->f->newBlock();
            if ($tg === -1) {
                // a float: an untagged word
                $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'lo', $ok->id, $next->id));
            } else {
                $this->emit(new LirOp('cbr', -1, [$tag], MemoryAbi::cellHeader($tg) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ok->id, $next->id));
            }
            $this->start($next);
        }
        $key = $n->index instanceof \Compile\Mir\StringConst ? $n->index->value : ($n->index instanceof IntConst ? (string)$n->index->value : '?');
        $this->raiseUsed['TypeError'] = true;
        $tn = $this->call(CellRuntime::TYPENAME, [$c, $this->kInt(CellRuntime::K_CELL)], 's');
        $m1 = $this->call(Runtime::CONCAT, [$this->lit((MirFixups::$shapeWhere[\spl_object_id($n)] ?? $n->array->type->phpString()) . ' key ' . $key . ' must be of type ' . $t->phpString() . ', '), $tn], 's');
        $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' given')], 's');
        $this->release($m1);
        $this->raise('TypeError', $m2, true);
        $this->start($ok);
    }

    /** Does the inline `max` / `min` of two or more operands take `$n` (int / float scalars, or cells the front end proved numbers of the result's class)? */
    private function scalarMinMax(Call $n): bool
    {
        $rk = self::kind($n->type);
        foreach ($n->args as $x) {
            $xk = self::kind($x->type);
            if ($x->type->kind === Type::KIND_BOOL || !($xk === $rk || $xk === 'c' || ($rk === 'f' && $xk === 'i')) || ($rk !== 'i' && $rk !== 'f')) {
                return false;
            }
        }
        return true;
    }

    /**
     * `$s ?? $default` over a string value: the default when `$s` holds null (the null string or 0). Ownership
     * as {@see coalesceStr}: each arm +1 when the plan owns the result.
     */
    private function coalesceStrValue(\Compile\Mir\NullCoalesce_ $n): int
    {
        $owned = $this->own->tempStrOwned($n);
        $freshL = $this->freshStr($n->left);
        $freshR = $this->freshStr($n->right);
        if (!$owned && ($freshL || $freshR)) {
            $this->reject('?? with a fresh operand under a borrowed result', $n->type->toString());
        }
        $d = $this->f->newVreg();
        $quiet = $this->quietProp;
        $this->quietProp = $quiet || $n->left instanceof \Compile\Mir\PropertyAccess_;
        $v = $this->expr($n->left);
        $this->quietProp = $quiet;
        $this->emit(new LirOp('mov', $d, [$v]));
        $useR = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $keep = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $useR->id, $chk->id));
        $this->start($chk);
        $this->emit(new LirOp('cbr', -1, [$v, $this->nullStr()], 0, false, '', 'eq', $useR->id, $keep->id));
        $this->start($keep);
        if ($owned && !$freshL) {
            $this->call(Runtime::RETAIN, [$d], '');
        }
        $this->br($join);
        $this->start($useR);
        // (`$b->object->type->class ?? null`: a `?string` result, the null string)
        $r = self::isNull($n->right) ? $this->nullStr() : $this->expr($n->right);
        $this->emit(new LirOp('mov', $d, [$r]));
        if ($owned && !$freshR && !self::isNull($n->right)) {
            $this->call(Runtime::RETAIN, [$d], '');
        }
        $this->start($join);
        return $d;
    }

    /**
     * Array `$arr` (borrowed) against the docblock element claim of `$fd`'s param `$i` ({@see ArrayRuntime::CLAIM}):
     * php's TypeError for the first element that breaks it.
     * Run before a cell array is converted for an
     * unfloored param ({@see ArrayRuntime::TYPED}, which coerces scalars as a typed param does); a param a cell site
     * floored is not checked: its body reads cells, as php does.
     */
    private function claimCheck(\Compile\Mir\FunctionDef $fd, int $i, int $arr): void
    {
        $p = $fd->params[$i];
        $claim = $p->docClaim;
        if ($claim === null || !$p->docElemClaim || $p->byRef || $p->variadic || $claim->element === null || self::enumOf($claim->element) !== null) {
            return;
        }
        $el = $claim->element;
        $outer = self::hintOf($el);
        if ($outer < 0 || $outer === MemoryAbi::ARRAY_ELEM_HINT_CELL) {
            return;
        }
        $inner = 0;
        $want = $el;
        if ($el->kind === Type::KIND_ARRAY && !$el->isShape() && $el->element !== null && self::enumOf($el->element) === null) {
            $ic = self::hintOf($el->element);
            if ($ic >= 0 && $ic !== MemoryAbi::ARRAY_ELEM_HINT_CELL) {
                $inner = $ic;
                $want = $el->element;
            }
        }
        $bad = $this->call(ArrayRuntime::CLAIM, [$arr, $this->kInt($outer), $this->kInt($inner)], 'i');
        $k = $want->kind;
        $names = [Type::KIND_INT => 'int', Type::KIND_FLOAT => 'float', Type::KIND_STRING => 'string', Type::KIND_BOOL => 'bool', Type::KIND_ARRAY => 'array'];
        $name = $names[$k] ?? 'mixed';
        if ($k === Type::KIND_OBJ && $want->class !== null && $want->class !== '') {
            $name = \ltrim($want->class, '\\');
        }
        $self = \count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0;
        $disp = $this->fnDisplay($fd);
        $cut = \strpos($disp, '$');
        $head = ($cut === false ? $disp : \substr($disp, 0, $cut)) . '(): Argument #' . (string)($i + 1 - $self) . ' ($' . $p->name . ') must be of type ' . $name . ', ';
        foreach ([[1, 'int'], [2, 'bool'], [3, 'null'], [4, 'string'], [6, 'float'], [7, 'array'], [8, 'object']] as $g) {
            $this->raiseIf('eq', $bad, $g[0], true, 'TypeError', $head . $g[1] . ' given');
        }
    }

    /**
     * php's TypeError for null reaching a non-nullable parameter (`f(): Argument #1 ($x) must be of type string,
     * null given`; ` called in F on line N` for a user function). A string argument holding null is
     * {@see Runtime::NULL_STR} (a `?string` / never-written string); a cell argument holding CELL_NULL into a typed
     * non-nullable cell parameter (`int|float`) is the same mistake. For an INTERNAL function (stdlib, prelude) php
     * deprecates and coerces today; the project throws the TypeError php 9 will.
     * @param int[] $vals
     */
    private function nullArgChecks(\Compile\Mir\FunctionDef $fd, Call $n, array $vals): void
    {
        $name = $fd->name;
        $cut = \strpos($name, '$');
        $base = $cut === false ? $name : \substr($name, 0, $cut);
        $internal = $fd->isPrelude || isset(StdlibSource::$internal['f:' . \strtolower($base)]);
        $self = \count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0;
        foreach ($fd->params as $i => $p) {
            if ($p->byRef || $p->nullHinted || $p->default instanceof NullConst || !isset($vals[$i]) || $p->name === 'this') {
                continue;
            }
            $k = self::kind($p->type);
            $tt = $k === 's' ? 'string' : self::numericHint($p->type);
            if ($tt === '') {
                // ponytail: an erased union parameter (`array|string`) has no php spelling here; null passes
                continue;
            }
            $disp = $this->fnDisplay($fd);
            if (\str_starts_with($disp, '__nat_')) {
                // a native-only body standing in for the php function (`__nat_explode` for explode)
                $disp = \substr($disp, 6);
            }
            $site = $disp . '(): Argument #' . (string)($i + 1 - $self) . ' ($' . $p->name . ') must be of type '
                . $tt . ', null given'
                . (!$internal && $this->fd->file !== '' && $n->line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$n->line : '');
            $null = $k === 's' ? $this->nullStr() : $this->kInt(MemoryAbi::CELL_NULL);
            $this->raiseIf('eq', $vals[$i], $null, false, 'TypeError', $site);
        }
    }

    /** php's spelling of a non-nullable numeric cell parameter (`int|float`, …), '' for any other cell. */
    private static function numericHint(Type $t): string
    {
        if ($t->kind !== Type::KIND_CELL || !$t->numeric || ($t->numericAtoms & (Type::NUM_NULL | Type::NUM_OTHER)) !== 0) {
            return '';
        }
        $parts = [];
        foreach ([Type::NUM_INT => 'int', Type::NUM_FLOAT => 'float', Type::NUM_BOOL => 'bool'] as $bit => $name) {
            if (($t->numericAtoms & $bit) !== 0) {
                $parts[] = $name;
            }
        }
        return \implode('|', $parts);
    }

    /** A native builtin's string argument `$v` (#$pos, php's parameter `$param`) holding null: php 9's TypeError. */
    private function nullStrArg(string $fn, int $pos, string $param, int $v): void
    {
        $this->raiseIf('eq', $v, $this->nullStr(), false, 'TypeError', $fn . '(): Argument #' . (string)$pos . ' ($' . $param . ') must be of type string, null given');
    }

    /** The address of {@see Runtime::NULL_STR}'s data. */
    private function nullStr(): int
    {
        $this->data[Runtime::NULL_STR] = Runtime::literal('');
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], MemoryAbi::STRING_HEADER_SIZE, false, Runtime::NULL_STR));
        return $d;
    }

    /**
     * `===` / `!==` with a string operand: both sides boxed (a `?string` holding null boxes to null, so
     * `$s === ''` stays false for it), compared by the cell SAME helper.
     */
    private function strictStrCmp(\Compile\Mir\Cmp $n, string $dst, int $t1, int $t2): int
    {
        $mark = \count($this->tmpV);
        [$a, $ra] = $this->boxNode($n->left);
        $fa = self::kind($n->left->type) === 's' && $this->freshStr($n->left) ? $ra : -1;
        if ($fa >= 0) {
            $this->pushTmp($fa, 's');
        }
        $ca = $this->cellOwned($n->left) ? $a : -1;
        [$b, $rb] = $this->boxNode($n->right);
        $fb = self::kind($n->right->type) === 's' && $this->freshStr($n->right) ? $rb : -1;
        $cb = $this->cellOwned($n->right) ? $b : -1;
        $this->truncTmp($mark);
        $s = $this->call(CellRuntime::SAME, [$a, $b, $this->kInt(0)], 'i');
        foreach ([$fa, $fb] as $f) {
            if ($f >= 0) {
                $this->release($f);
            }
        }
        foreach ([$ca, $cb] as $c) {
            if ($c >= 0) {
                $this->cellDrop($c);
            }
        }
        $res = $this->f->newVreg();
        $this->emit(new LirOp('cset', $res, [$s], 0, true, '', $n->op === '===' ? 'ne' : 'eq'));
        return $this->branchOn($res, $dst, $t1, $t2);
    }

    /** The length of string `$s`, 0 for the null pointer a `?string` slot holds for null. */
    private function strLen(int $s): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        $has = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$s], 0, true, '', 'ne', $has->id, $join->id));
        $this->start($has);
        $this->emit(new LirOp('ld', $d, [$s], MemoryAbi::STRING_LEN_OFFSET));
        $this->start($join);
        return $d;
    }

    /**
     * `array_pop` / `array_shift` / `array_unshift` on an array lvalue (separated first, written back): pop
     * removes the last element in place (php's next-index rule), shift and unshift rebuild the array with int
     * keys renumbered and string keys kept, as php does. The removed element's +1 moves to the result.
     */
    private function arrayEndOp(Call $n): int
    {
        $name = $n->function;
        $base = $n->args[0];
        // array_pop / array_shift evaluate nothing past the (pure-keyed) base, so `separated` walks the reference's
        // current array (a static's `array_pop($data[$h])`); array_unshift's values could rebind it first
        if (self::rootIsRef($base, $this->rp) && !($base instanceof \Compile\Mir\LoadLocal) && $name === 'array_unshift') {
            $this->reject('builtin ' . $name . ' on an element of a reference', '');
        }
        $a = $this->separated($base);
        if ($name === 'array_unshift') {
            $fl = $this->f->newVreg();
            $cnt = $this->call(ArrayRuntime::COUNT, [$a], 'i');
            $nw = $this->call(ArrayRuntime::ALLOC, [$this->kInt(0), $this->kInt(0)], 'i');
            $slot = self::elemKind($base->type);
            $hint = -1;
            $packed = self::hasSpread($n->args);
            if ($packed) {
                // `array_unshift($a, $x, ...$ys)`: the values packed by the array spread, as the base's element class
                $el = $base->type->element !== null && $base->type->element->kind !== Type::KIND_UNKNOWN ? $base->type->element : null;
                /** @var \Compile\Mir\ArrayElement_[] $els */
                $els = [];
                /** @var array<string, Type> $vts the values' classes, when the base's element class is unknown (`$a = []`) */
                $vts = [];
                foreach (\array_slice($n->args, 1) as $v) {
                    $els[] = new \Compile\Mir\ArrayElement_(null, $v);
                    $vt = $v instanceof \Compile\Mir\Spread_ ? ($v->operand->type->element ?? Type::cell()) : $v->type;
                    $vts[$vt->toString()] = $vt;
                }
                if ($el === null) {
                    $el = \count($vts) === 1 && \reset($vts)->kind !== Type::KIND_UNKNOWN ? \reset($vts) : Type::cell();
                }
                $this->arrRelease($nw);
                $nw = $this->spreadLit(new \Compile\Mir\ArrayLit($els, Type::vec($el)));
                $hint = $this->storeHint($base->type, $el);
            }
            for ($i = 1; $i < \count($n->args) && !$packed; $i++) {
                $v = $n->args[$i];
                $hint = $this->storeHint($base->type, $v->type);
                $w = $this->slotWord($v, $slot);
                $this->emit(new LirOp('call', $nw, [$nw, $w], 0, false, ArrayRuntime::APPEND));
            }
            if ($hint === MemoryAbi::ARRAY_ELEM_HINT_CELL) {
                // a typed buffer the front end widened to cells (`$a` of a vec[int] clone stored as vec[cell]): its
                // words become cells before they join the cell values (the separated buffer is ours)
                $this->call(StdRuntime::CELLIFY, [$a], '');
            }
            $nw = $this->call(StdRuntime::REINDEX, [$a, $nw, $this->kInt(0)], 'i');
            if ($hint >= 0) {
                $this->stampNonNull($nw, $hint);
            }
            $this->arrRelease($a);
            $this->writeBack($base, $nw);
            unset($cnt, $fl);
            return $this->call(ArrayRuntime::COUNT, [$nw], 'i');
        }
        // the result: a cell (php's mixed), the element's own class, or nothing (a statement)
        $rk = self::kind($n->type);
        $ek = self::elemKind($base->type);
        if ($rk !== 'c' && $rk !== '' && $rk !== $ek) {
            $this->reject('builtin ' . $name, $n->type->toString());
        }
        $d = $rk === 'c' ? $this->cellMark($this->f->newVreg()) : ($rk === 'f' ? $this->f->newFvreg() : $this->f->newVreg());
        $cnt = $this->call(ArrayRuntime::COUNT, [$a], 'i');
        $empty = $this->f->newBlock();
        $some = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$cnt], 0, true, '', 'eq', $empty->id, $some->id));
        $this->start($empty);
        if ($rk === 'c') {
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        } elseif ($rk === 's') {
            $this->emit(new LirOp('mov', $d, [$this->nullStr()]));
        } elseif ($rk === 'f') {
            $this->emit(new LirOp('mov', $d, [$this->fconst(0.0)]));
        } elseif ($rk !== '') {
            // ponytail: an empty pop typed as a non-null int / array answers 0 / [] (the front end typed it so)
            $this->emit(new LirOp('const', $d, [], 0));
        }
        $this->br($join);
        $this->start($some);
        if ($name === 'array_shift') {
            // the first LIVE element: an unset head leaves a tombstone in slot 0 until a full walk compacts it
            $this->call(ArrayRuntime::LIVE_LEN, [$a], 'i');
        }
        $fl = $this->f->newVreg();
        $this->emit(new LirOp('ld', $fl, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        if ($name === 'array_pop') {
            $w = $this->call(StdRuntime::POP, [$a], 'i');
        } else {
            $w = $this->call(StdRuntime::WORD_AT, [$a, $this->kInt(0)], 'i');
            // a packed list slides in place (php's O(n) renumbering, no copy); a hashed one is rebuilt
            $slow = $this->f->newBlock();
            $fast = $this->f->newBlock();
            $after = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->call(StdRuntime::SHIFT_PACKED, [$a], 'i')], 0, true, '', 'eq', $slow->id, $fast->id));
            $this->start($fast);
            $this->writeBack($base, $a);
            $this->br($after);
            $this->start($slow);
            $this->call('__nrt_a_elem_retain', [$w, $fl], '');
            $nw = $this->call(ArrayRuntime::ALLOC, [$this->kInt(0), $this->kInt(0)], 'i');
            $nw = $this->call(StdRuntime::REINDEX, [$a, $nw, $this->kInt(1)], 'i');
            $this->stampFrom($nw, $fl);
            $this->arrRelease($a);
            $this->writeBack($base, $nw);
            $this->start($after);
        }
        if ($rk === 'c') {
            if (Program::$refCells) {
                // a REF cell taken off the array: its box's value (retained), the box's count given back
                $cell = $this->f->newBlock();
                $ref = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $fl, MemoryAbi::ARRAY_ELEM_HINT_MASK)], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $cell->id, $go->id));
                $this->start($cell);
                $this->refTest($w, $ref, $go);
                $this->start($ref);
                $v = $this->cellMark($this->ldw($this->refBoxOf($w), 0));
                $this->cellRetain($v);
                $this->call(RefRuntime::REL . '_c', [$this->refBoxOf($w)], '');
                $this->emit(new LirOp('mov', $w, [$v]));
                $this->start($go);
            }
            $this->emit(new LirOp('call', $d, [$w, $fl], 0, false, StdRuntime::ELEM_CELL));
        } elseif ($rk === '') {
            $this->call('__nrt_a_elem_drop', [$w, $fl], '');
        } else {
            $this->emit(new LirOp('mov', $d, [$this->fromWord($n->type, $w)]));
        }
        $this->start($join);
        return $rk === '' ? $this->kInt(0) : $d;
    }

    /** The element hint of a buffer that may still be NULL (empty): stamped when it exists. */
    private function stampNonNull(int $a, int $hint): void
    {
        $go = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'ne', $go->id, $done->id));
        $this->start($go);
        $this->stamp($a, $hint);
        $this->start($done);
    }

    /** Copy the element hint of flags word `$fl` onto buffer `$a` (NULL skipped). */
    private function stampFrom(int $a, int $fl): void
    {
        $go = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'ne', $go->id, $done->id));
        $this->start($go);
        $f = $this->f->newVreg();
        $this->emit(new LirOp('ld', $f, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $keep = $this->aluK('andi', $f, ~MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $h = $this->aluK('andi', $fl, MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $this->emit(new LirOp('st', -1, [$this->alu('orr', $keep, $h), $a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $this->start($done);
    }

    /**
     * The raw-memory builtins the libc-backed stdlib bodies use (`Ffi\Ptr` is an int-class word natively):
     * pointer / int conversions, `ptr_offset`, `str_bytes` (a string's data address), `peek_*` / `poke_*` of
     * 8 / 16 / 32 / 64-bit little-endian words and doubles at a byte offset. -1 when `$n` is none of them.
     */
    private function ptrBuiltin(Call $n): int
    {
        $name = $n->function;
        $mono = \strpos($name, '$mono$');
        if ($mono !== false) { $name = \substr($name, 0, $mono); }
        $a = $n->args;
        if (($name === 'int_to_ptr' || $name === 'ptr_to_int') && \count($a) === 1 && (self::kind($a[0]->type) === 'i' || self::kind($a[0]->type) === 'c')) {
            return $this->intVal($a[0]);
        }
        if (($name === 'str_bytes' || $name === 'manticore_raw_str_bytes') && \count($a) === 1 && self::kind($a[0]->type) === 's' && !$this->freshStr($a[0])) {
            return $this->expr($a[0]);
        }
        if ($name === 'str_bytes' && \count($a) === 1 && self::kind($a[0]->type) === 'c' && !$this->cellOwned($a[0])) {
            // a string the front end left in a cell (`if (!is_string($r)) return …;`): its data pointer, a borrow like the typed form
            $c = $this->cellOf($a[0]);
            $this->raiseIf('ne', $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true,
                'TypeError', 'str_bytes(): Argument #1 ($s) must be of type string');
            return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if (($name === 'Manticore\\wrapping_add' || $name === 'Manticore\\wrapping_sub' || $name === 'Manticore\\wrapping_mul') && \count($a) === 2) {
            // two's-complement `+ - *` (EmitLlvmBuiltins::biWrapping): the plain LIR op, no overflow branch
            return $this->alu(\substr($name, 19, 3), $this->intVal($a[0]), $this->intVal($a[1]));
        }
        if ($name === 'ptr_offset' && \count($a) === 2) {
            return $this->alu('add', $this->intVal($a[0]), $this->intVal($a[1]));
        }
        // the 16-byte block ops of the unsafe surface: one vector LirOp each (the PHP bodies are the LLVM path's)
        if (($name === 'Runtime\\Unsafe\\find16' || $name === 'Runtime\\Unsafe\\count16') && \count($a) === 3) {
            $at = $this->alu('add', $this->intVal($a[0]), $this->intVal($a[1]));
            $c = $this->intVal($a[2]);
            $d = $this->f->newVreg();
            $this->emit(new LirOp($name === 'Runtime\\Unsafe\\find16' ? 'vfindb' : 'vcntb', $d, [$at, $c]));
            return $d;
        }
        if ($name === 'Runtime\\Unsafe\\find_high16' && \count($a) === 2) {
            $at = $this->alu('add', $this->intVal($a[0]), $this->intVal($a[1]));
            $d = $this->f->newVreg();
            $this->emit(new LirOp('vhighb', $d, [$at]));
            return $d;
        }
        if ($name === 'Runtime\\Unsafe\\vec_find_set') {
            return $this->kInt(\Compile\Native\Target::$x64 ? 0 : 1);
        }
        if ($name === 'Runtime\\Unsafe\\find_set16' && \count($a) === 6) {
            $srcs = [$this->alu('add', $this->intVal($a[0]), $this->intVal($a[1]))];
            for ($k = 2; $k < 6; $k++) {
                $srcs[] = $this->intVal($a[$k]);
            }
            $d = $this->f->newVreg();
            $this->emit(new LirOp('vsetb', $d, $srcs));
            return $d;
        }
        if (($name === 'Runtime\\Unsafe\\replace16' || $name === 'Runtime\\Unsafe\\flip16') && \count($a) === 5) {
            $dst = $this->intVal($a[0]);
            $src = $this->intVal($a[1]);
            $off = $this->intVal($a[2]);
            $from = $this->intVal($a[3]);
            $to = $this->intVal($a[4]);
            $this->emit(new LirOp($name === 'Runtime\\Unsafe\\flip16' ? 'vflipb' : 'vrepb', -1, [$this->alu('add', $dst, $off), $this->alu('add', $src, $off), $from, $to]));
            return $this->kInt(0);
        }
        $mapOp = ['Runtime\\Unsafe\\reverse16' => 'vrev16b', 'Runtime\\Unsafe\\lookup16' => 'vtbl64b', 'Runtime\\Unsafe\\map16' => 'vtbl128b'][$name] ?? '';
        if ($mapOp !== '' && \count($a) === ($mapOp === 'vrev16b' ? 4 : 5)) {
            $dst = $this->intVal($a[0]);
            $src = $this->intVal($a[1]);
            $do = $this->intVal($a[2]);
            $so = $this->intVal($a[3]);
            /** @var int[] $srcs */
            $srcs = [$this->alu('add', $dst, $do), $this->alu('add', $src, $so)];
            if ($mapOp !== 'vrev16b') {
                $srcs[] = $this->intVal($a[4]);
            }
            $this->emit(new LirOp($mapOp, -1, $srcs));
            return $this->kInt(0);
        }
        if ($name === '__mc_str_cmp_bytes' && \count($a) === 4 && self::kind($a[0]->type) === 's' && self::kind($a[1]->type) === 's') {
            // strcmp & co.: one helper over the two byte buffers (StdRuntime::STR_CMP; the PHP body is the bootstrap twin)
            $mark = \count($this->tmpV);
            $x = $this->expr($a[0]);
            $this->holdIfFresh($a[0], $x);
            $y = $this->expr($a[1]);
            $this->holdIfFresh($a[1], $y);
            $lim = $this->intVal($a[2]);
            $fold = $this->intVal($a[3]);
            $this->truncTmp($mark);
            $d = $this->call(StdRuntime::STR_CMP, [$x, $y, $lim, $fold], 'i');
            if ($this->freshStr($a[1])) {
                $this->release($y);
            }
            if ($this->freshStr($a[0])) {
                $this->release($x);
            }
            return $d;
        }
        if ($name === '__mc_crc32b' && \count($a) === 1 && self::kind($a[0]->type) === 's') {
            // crc32() / hash('crc32b'): the CRC instructions (arm64) or zlib (x86_64), StdRuntime::CRC32
            if (Target::$x64) {
                $this->ffiLibs['z'] = true;
            }
            $s = $this->expr($a[0]);
            $d = $this->call(StdRuntime::CRC32, [$s, $this->ldw($s, MemoryAbi::STRING_LEN_OFFSET)], 'i');
            if ($this->freshStr($a[0])) {
                $this->release($s);
            }
            return $d;
        }
        if ($name === '__mc_array_has_refs' && \count($a) === 1) {
            return $this->call(ArrayRuntime::HAS_REFS, [$this->natArr($a[0])], 'i');
        }
        if ($name === '__mc_sort_ints_raw' && \count($a) === 1 && self::kind($a[0]->type) === 'a') {
            // sort() of a raw-int list: in place in the separated buffer (ArrayRuntime::SORT_INT)
            return $this->call(ArrayRuntime::SORT_INT, [$this->separated($a[0])], 'i');
        }
        if ($name === '__mc_sort_strs_raw' && \count($a) === 3 && self::kind($a[0]->type) === 'a' && $a[2] instanceof \Compile\Mir\IntConst) {
            // sort() / rsort() of a raw-string list under SORT_STRING [| SORT_FLAG_CASE] (ArrayRuntime::SORT_STR / RSORT_STR)
            $arr = $this->separated($a[0]);
            return $this->call($a[2]->value === 0 ? ArrayRuntime::SORT_STR : ArrayRuntime::RSORT_STR, [$arr, $this->intVal($a[1])], 'i');
        }
        if (!\str_starts_with($name, 'peek_') && !\str_starts_with($name, 'poke_')) {
            return -1;
        }
        $poke = \str_starts_with($name, 'poke_');
        if (\count($a) !== ($poke ? 3 : 2)) {
            return -1;
        }
        $ty = \substr($name, 5);
        $bytes = ['i64' => 8, 'f64' => 8, 'i32' => 4, 'u32' => 4, 'i16' => 2, 'u16' => 2, 'i8' => 1, 'u8' => 1][$ty] ?? 0;
        if ($bytes === 0) {
            return -1;
        }
        if ($bytes === 1 && !($a[1] instanceof \Compile\Mir\IntConst)) {
            // one byte at [ptr + off]: the indexed ldb / stb (the add folds into the addressing mode)
            $base = $this->intVal($a[0]);
            $off = $this->intVal($a[1]);
            if ($poke) {
                $this->emit(new LirOp('stb', -1, [$this->intVal($a[2]), $base, $off]));
                return $this->kInt(0);
            }
            $w = $this->f->newVreg();
            $this->emit(new LirOp('ldb', $w, [$base, $off]));
            return $ty === 'i8' ? $this->aluK('asri', $this->aluK('lsli', $w, 56), 56) : $w;
        }
        $p = $this->alu('add', $this->intVal($a[0]), $this->intVal($a[1]));
        if ($poke) {
            if ($ty === 'f64') {
                $v = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $v, [self::kind($a[2]->type) === 'c' ? $this->numOf($a[2], 'f') : $this->asF($a[2])]));
            } else {
                $v = $this->intVal($a[2]);
            }
            if ($bytes === 8) {
                $this->emit(new LirOp('st', -1, [$v, $p], 0));
            } else {
                for ($i = 0; $i < $bytes; $i++) {
                    $q = $i === 0 ? $p : $this->aluK('addi', $p, $i);
                    $this->emit(new LirOp('stb', -1, [$i === 0 ? $v : $this->aluK('lsri', $v, 8 * $i), $q]));
                }
            }
            return $this->kInt(0);
        }
        if ($bytes === 8) {
            $w = $this->f->newVreg();
            $this->emit(new LirOp('ld', $w, [$p], 0));
            if ($ty === 'f64') {
                $d = $this->f->newFvreg();
                $this->emit(new LirOp('bitsf', $d, [$w]));
                return $d;
            }
            return $w;
        }
        return $this->peekNarrow($p, $bytes, $ty[0] === 'i');
    }

    /** The address of data or function symbol `$sym`. */
    private function symAdr(string $sym): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], 0, false, $sym));
        return $d;
    }

    /** A 1..4-byte little-endian integer at `$p`, read bytewise (LIR has no narrow load but `ldb`), sign- or zero-extended. */
    private function peekNarrow(int $p, int $bytes, bool $signed): int
    {
        $w = -1;
        for ($i = 0; $i < $bytes; $i++) {
            $b = $this->f->newVreg();
            $this->emit(new LirOp('ldb', $b, [$i === 0 ? $p : $this->aluK('addi', $p, $i)]));
            $w = $w < 0 ? $b : $this->alu('orr', $w, $this->aluK('lsli', $b, 8 * $i));
        }
        if ($signed) {
            $sh = 64 - 8 * $bytes;
            $w = $this->aluK('asri', $this->aluK('lsli', $w, $sh), $sh);
        }
        return $w;
    }

    /** An int-class operand's word; a cell (an `Ffi\\Ptr` or int the front end left untyped: a mixed local, an erased element) by its int value. */
    private function intVal(\Compile\Mir\Node $x): int
    {
        if (self::kind($x->type) === 'c') {
            return $this->numOf($x, 'i');
        }
        $this->intLike($x);
        return $this->expr($x);
    }

    /** An int-class operand (an int, a bool, an `Ffi\\Ptr`), else the refusal. */
    private function intLike(\Compile\Mir\Node $x): void
    {
        if (self::kind($x->type) !== 'i') {
            $this->rejectNode($x);
        }
    }

    private function aluK(string $op, int $a, int $k): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp($op, $d, [$a], $k, true));
        return $d;
    }

    /**
     * A call to a `#[Ffi\Symbol]` binding: straight into the C symbol (AAPCS64; the system linker resolves
     * it in libc / libSystem). An int / bool / `Ffi\Ptr` argument goes in an X register, a string as its
     * data pointer (NUL-terminated by the MemoryAbi layout), a float in a d register. A narrow C return is
     * sign- or zero-extended as `#[CType]` says. A C variadic (`#[Variadic(n)]`) passes its trailing ints as the platform
     * passes variadics. ponytail: a variadic double and `float` (f32) are refused.
     */
    /**
     * current / pos / key read php's internal pointer of the array value; next / prev / reset / end move it, so their
     * lvalue is separated first and written back (php copies the pointer with the value: a COW clone keeps it).
     */
    private function cursorOp(Call $n): int
    {
        $mode = StdRuntime::CURSOR_MODES[$n->function];
        $base = $n->args[0];
        if (self::kind($n->type) !== 'c' && self::kind($n->type) !== '') {
            $this->reject('builtin ' . $n->function, $n->type->toString());
        }
        if (self::kind($base->type) === 'c') {
            // a cell local (`array|string $v` after its string arm): its array, else php's TypeError; a moving mode
            // separates the buffer and boxes it back into the local
            $this->raiseUsed['TypeError'] = true;
            $a = $this->unboxPtr(Type::vec(Type::cell()), $this->expr($base), $n->function . '(): Argument #1 ($array) must be of type array', ' given');
            if ($mode >= 2 && $base instanceof \Compile\Mir\ArrayAccess_ && (self::kind($base->array->type) === 'c' || self::erasedElems($base->array->type))) {
                // a cell element of a cell (`end($link['constraints'])` over a mixed row): the level opened through its cell parents, the
                // checked array separated, its box written back and the levels closed (the cursor moves in the buffer the box holds)
                $this->cellBaseCheck($base);
                $a = $this->call(CellRuntime::SEP, [$this->cellBaseRead($base)], 'i');
                $this->cellBaseWrite($base, $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY));
            } elseif ($mode >= 2 && $base instanceof \Compile\Mir\ArrayAccess_) {
                // a cell element (`end($m[1])` of a `preg_match_all` out array): its array separated in place, parents first
                $sep = clone $base;
                $sep->type = Type::vec(Type::cell());
                $a = $this->separated($sep);
            } elseif ($mode >= 2) {
                $go = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $join->id, $go->id));
                $this->start($go);
                $this->emit(new LirOp('call', $a, [$a], 0, false, ArrayRuntime::COW));
                $this->writeBack($base, $a);
                $this->br($join);
                $this->start($join);
            }
            $d = $this->call(StdRuntime::CURSOR, [$a, $this->kInt($mode)], 'c');
        } elseif ($mode >= 2) {
            $a = $this->separated($base);
            $d = $this->call(StdRuntime::CURSOR, [$a, $this->kInt($mode)], 'c');
        } else {
            $mark = \count($this->tmpV);
            $a = $this->expr($base);
            $fresh = $this->holdIfFresh($base, $a);
            $this->truncTmp($mark);
            $d = $this->call(StdRuntime::CURSOR, [$a, $this->kInt($mode)], 'c');
            if ($fresh) {
                $this->arrRelease($a);
            }
        }
        if (self::kind($n->type) === '') {
            $this->cellDrop($d);
            return $this->kInt(0);
        }
        return $d;
    }

    /** bss word: the exception a C callback's PHP body left, parked until C returns to the FFI call that reached it */
    private const CC_EXC = 'nrt_cc_exc';

    /** @var array<string, \Compile\Mir\FunctionDef> fn_to_ptr targets of this program → their trampolines ({@see ccTrampolines}) */
    private array $ccTramps = [];

    /**
     * `fn_to_ptr('f')`: the address of `f`'s C-callable trampoline. A native PHP function already takes integer / pointer
     * arguments in the C ABI's registers; what C does not keep is the pending-exception register (x28 / r15 is
     * callee-saved: inside the callback it holds whatever C put there). Signatures the int-register ABI cannot carry
     * are refused, as the LLVM path refuses them (EmitLlvmBuiltins::checkCallbackSignature).
     */
    private function fnToPtr(string $name): int
    {
        $fd = $this->callees[$name] ?? null;
        if ($fd === null) {
            $this->reject('fn_to_ptr of an unreached function ' . $name, '');
        }
        if ($fd->returnsByRef || ($fd->returnType->kind !== Type::KIND_VOID && self::kind($fd->returnType) !== 'i')) {
            $this->reject('fn_to_ptr of ' . $name . ' returning', $fd->returnType->toString());
        }
        foreach ($fd->params as $p) {
            if ($p->byRef || $p->variadic || self::kind($p->type) !== 'i' || \count($fd->params) > 8) {
                $this->reject('fn_to_ptr of ' . $name . ' taking', $p->type->toString());
            }
        }
        $this->ccTramps[$name] = $fd;
        return $this->symAdr(self::ccSym($name));
    }

    private static function ccSym(string $name): string
    {
        return 'nrt_cc_' . self::symbol($name);
    }

    /** What {@see StdRuntime::STDIO} reads: the C library's three streams. */
    private function stdioData(): void
    {
        if (NativeLib::$building) {
            NativeLib::$uses['stdio'] = true;
        } elseif (!isset($this->ptrData[StdRuntime::STDIO_PTRS])) {
            $this->ptrData[StdRuntime::STDIO_PTRS] = \str_repeat("\0", 24);
            $this->relocs[StdRuntime::STDIO_PTRS] = \array_combine([0, 8, 16], Target::stdioSyms());
        }
    }

    /**
     * One trampoline per fn_to_ptr target: keep C's x28 / r15, run the PHP body with the register clear unless an
     * earlier callback of the same C call threw (C keeps calling: a qsort comparator after a throw answers 0 without
     * running), park a throw in {@see CC_EXC} for the FFI call site, give C its register back, answer 0 on a throw.
     * @return LirFunc[]
     */
    public function ccTrampolines(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        foreach ($this->ccTramps as $name => $fd) {
            $b = new LirBuilder(self::ccSym($name));
            /** @var int[] $args */
            $args = [];
            foreach ($fd->params as $_) {
                $args[] = $b->param();
            }
            $saved = $b->takeexc();
            $w = $b->adr(self::CC_EXC);
            $skip = $b->block();
            $go = $b->block();
            $b->cbr('ne', $b->ld($w, 0), 0, true, $skip, $go);
            $b->at($go);
            $void = $fd->returnType->kind === Type::KIND_VOID;
            $r = $b->call(self::symbol($name), $args, !$void);
            $thrown = $b->block();
            $ok = $b->block();
            $b->chkexc($thrown, $ok);
            $b->at($ok);
            $b->setexc($saved);
            $b->ret($void ? $b->k(0) : $r);
            $b->at($thrown);
            $b->st($b->takeexc(), $w, 0);
            $b->setexc($saved);
            $b->ret($b->k(0));
            $b->at($skip);
            $b->setexc($saved);
            $b->ret($b->k(0));
            $out[] = $b->f;
        }
        return $out;
    }

    private function ffiCall(Call $n, \Compile\Mir\FunctionDef $fd): int
    {
        $sym = (string)$fd->ffiSymbol;
        if ($sym === 'manticore_cli_argc' || $sym === 'manticore_cli_argv') {
            // the process argc / argv(i) the LLVM preamble defines (the compiler's own `Manticore\argc()` / `argv()`):
            // the words main saved ({@see StdRuntime::START}), as `$argc` / `$argv` read them
            return $this->stdBuiltin(new Call($sym === 'manticore_cli_argc' ? '__mir_argc' : '__mir_argv_at', $n->args, $n->type));
        }
        if ($fd->ffiLibrary !== '') {
            $this->ffiLibs[$fd->ffiLibrary] = true;
        }
        if ($fd->ffiWeak && Target::lacks($sym)) {
            // a weak binding the target's libc has not (the LLVM path's null extern_weak): its OS test keeps it unreached
            $this->emit(new LirOp('trap'));
            return $this->kInt(-1);
        }
        $sym = Target::linkName($sym);
        if (\Manticore\is_icu_library($fd->ffiLibrary)) {
            // ICU's C symbols carry its major version (`u_errorName_79`), as on the LLVM path
            $sym .= \Manticore\icu_symbol_suffix();
        }
        $vfix = $fd->ffiVariadicFixed;
        if (\count($n->args) !== \count($fd->params)) {
            $this->reject('ffi call ' . $sym, '');
        }
        $mark = \count($this->tmpV);
        /** @var int[] $vals */
        $vals = [];
        /** @var int[] $rel */
        $rel = [];
        /** @var int[] $held */
        $held = [];
        foreach ($n->args as $i => $a) {
            $ct = $fd->ffiParamCTypes[$i] ?? 'i64';
            $k = self::kind($a->type);
            $pk = $fd->params[$i]->type->kind;
            $ptr = $pk === Type::KIND_OBJ && $fd->params[$i]->type->class === 'Ffi\\Ptr';
            if ($k === 'c' && $ct !== 'float' && ($ct === 'double' ? $pk === Type::KIND_FLOAT && !($vfix >= 0 && $i >= $vfix)
                : ($pk === Type::KIND_STRING || $pk === Type::KIND_INT || $pk === Type::KIND_BOOL || $ptr))) {
                // a cell into a scalar / `Ffi\Ptr` / double parameter of the binding (a dynamic call's thunk): php's coercion
                // at the boundary, then the typed word
                $this->internalArg = true;
                $v = $this->cellArg($fd, $i, $a, 0);
                $this->internalArg = false;
                $held[] = $v;
                $vals[] = $v;
                continue;
            }
            if ($ct === 'float' || ($k !== 'i' && $k !== 's' && $k !== 'f')) {
                $this->reject('ffi argument ' . $sym . ' #' . (string)$i, $a->type->toString());
            }
            if ($ct === 'double') {
                if ($vfix >= 0 && $i >= $vfix) {
                    // a variadic double: x86_64 SysV counts vector registers in al, not modelled
                    $this->reject('ffi variadic double ' . $sym, '');
                }
                $vals[] = $this->asF($a);
                continue;
            }
            if ($k === 'f') {
                $this->reject('ffi argument ' . $sym . ' #' . (string)$i, $a->type->toString());
            }
            $v = $this->expr($a);
            if ($this->holdIfFresh($a, $v)) {
                $rel[] = $v;
            }
            $vals[] = $v;
        }
        $this->truncTmp($mark);
        $rt = $fd->ffiRetCType;
        $f32 = $rt === 'float';
        if ($f32) {
            // an f32 result comes back in the low half of the first float register: read as a double, then widened
            $rt = 'double';
        }
        if ($sym === 'fwrite' || $sym === 'fputs' || $sym === 'fflush' || $sym === 'puts' || \in_array($sym, \Compile\Mir\RuntimeLibrary::OUT_SYNC_SYMS, true)) {
            // a stdio write (STDOUT, php://stdout, a file) keeps program order; a blocking or process-spawning call
            // must not hold printed bytes back: the echo buffer goes out first
            $this->call(Runtime::FLUSH, [], '');
        }
        if ($fd->ffiWeak) {
            $sym = Target::WEAK . $sym;
            $this->ffiLibs[$sym] = true;
        }
        if ($vfix >= 0) {
            // a C variadic: the trailing arguments as the platform passes them (Darwin arm64: stack slots)
            $d = $rt === 'void' ? -1 : ($rt === 'double' ? $this->f->newFvreg() : $this->f->newVreg());
            $this->emit(new LirOp('call', $d, $vals, $vfix, true, $sym));
        } else {
            $d = $this->call($sym, $vals, $rt === 'void' ? '' : ($rt === 'double' ? 'f' : 'i'));
        }
        if ($sym === 'puts') {
            // libc's own stdout buffer: out before the next echo writes fd 1
            $this->call('fflush', [$this->kInt(0)], '');
        }
        foreach ($n->args as $i => $a) {
            // C may have written into a string it was handed; an address of C memory (`Ffi\Ptr`, an int) has no header
            if ($fd->params[$i]->type->kind === Type::KIND_STRING && self::kind($a->type) !== 'i' && !($a instanceof \Compile\Mir\StringConst)) {
                $this->call(Runtime::MUTATED, [$vals[$i]], '');
            }
        }
        foreach ($rel as $v) {
            $this->release($v);
        }
        foreach ($held as $v) {
            $this->cellArgDone($v);
        }
        if (Lower::$ccTargets !== [] && $this->rt !== null) {
            // a C callback that threw parked its exception (fnToPtr's trampoline): delivered when C returns
            $this->rt->bss[self::CC_EXC] = 8;
            if (NativeLib::$building) {
                NativeLib::$uses['ccexc'] = true;
            }
            $cw = $this->symAdr(self::CC_EXC);
            $ce = $this->f->newVreg();
            $this->emit(new LirOp('ld', $ce, [$cw], 0));
            $got = $this->f->newBlock();
            $none = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ce], 0, true, '', 'eq', $none->id, $got->id));
            $this->start($got);
            $this->emit(new LirOp('st', -1, [$this->kInt(0), $cw], 0));
            $this->emit(new LirOp('setexc', -1, [$ce]));
            $this->br($none);
            $this->start($none);
            $this->checkExc($n->ownLive);
        }
        $w = ['i1' => 63, 'i8' => 56, 'i16' => 48, 'i32' => 32][$rt] ?? 0;
        if ($w > 0) {
            $d = $this->aluK($fd->ffiRetUnsigned || $rt === 'i1' ? 'lsri' : 'asri', $this->aluK('lsli', $d, $w), $w);
        }
        if ($f32) {
            $d = $this->f32ToF64($d);
        }
        return $rt === 'void' ? $this->kInt(0) : $d;
    }

    /**
     * A C `float` (its IEEE single bits in the low half of float register `$d`) as php's double: sign, exponent rebased
     * from 127 to 1023 and mantissa moved up 29 bits; infinity / NaN keep the all-ones exponent; a subnormal or zero is
     * its mantissa times 2^-149 (exact in a double).
     */
    private function f32ToF64(int $d): int
    {
        $raw = $this->f->newVreg();
        $this->emit(new LirOp('fbits', $raw, [$d]));
        $bits = $this->aluK('lsri', $this->aluK('lsli', $raw, 32), 32);
        $sign = $this->aluK('lsli', $this->aluK('lsri', $bits, 31), 63);
        $exp = $this->aluK('andi', $this->aluK('lsri', $bits, 23), 255);
        $mant = $this->aluK('andi', $bits, 0x7FFFFF);
        $r = $this->f->newVreg();
        $sub = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $inf = $this->f->newBlock();
        $norm = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$exp], 0, true, '', 'eq', $sub->id, $chk->id));
        $this->start($chk);
        $this->emit(new LirOp('cbr', -1, [$exp], 255, true, '', 'eq', $inf->id, $norm->id));
        $this->start($norm);
        $hi = $this->alu('orr', $sign, $this->aluK('lsli', $this->aluK('addi', $exp, 896), 52));
        $this->emit(new LirOp('mov', $r, [$this->alu('orr', $hi, $this->aluK('lsli', $mant, 29))]));
        $this->br($join);
        $this->start($inf);
        $hi2 = $this->alu('orr', $sign, $this->kInt(0x7FF0000000000000));
        $this->emit(new LirOp('mov', $r, [$this->alu('orr', $hi2, $this->aluK('lsli', $mant, 29))]));
        $this->br($join);
        $this->start($sub);
        $fm = $this->f->newFvreg();
        $this->emit(new LirOp('i2f', $fm, [$mant]));
        $scale = $this->f->newFvreg();
        $this->emit(new LirOp('bitsf', $scale, [$this->kInt(0x36A0000000000000)]));
        $prod = $this->f->newFvreg();
        $this->emit(new LirOp('fmul', $prod, [$fm, $scale]));
        $pb = $this->f->newVreg();
        $this->emit(new LirOp('fbits', $pb, [$prod]));
        $this->emit(new LirOp('mov', $r, [$this->alu('orr', $pb, $sign)]));
        $this->start($join);
        $out = $this->f->newFvreg();
        $this->emit(new LirOp('bitsf', $out, [$r]));
        return $out;
    }

    /**
     * `$s[$i]` on a string: the byte as an immortal one-byte string (no allocation). php warns and answers ""
     * for an offset past either end; here that is an OutOfBoundsException `Uninitialized string offset N`.
     */
    private function strAt(\Compile\Mir\ArrayAccess_ $n): int
    {
        $cellKey = $n->index->type->kind === Type::KIND_CELL;
        $preludeKey = $n->index->type->kind !== Type::KIND_INT && isset($this->callees['__mir_str_offset']);
        if (!$cellKey && !$preludeKey) {
            $this->int($n->index);
        }
        $mark = \count($this->tmpV);
        $s = $this->expr($n->array);
        $this->holdIfFresh($n->array, $s);
        $i = $preludeKey ? $this->strKey($n->index, $n->probe ? 'coalesce' : 'read') : ($cellKey ? $this->cellStrOffset($n->index) : $this->expr($n->index));
        $this->truncTmp($mark);
        $r = $this->call(StdRuntime::STR_AT, [$s, $i], 's');
        if (!$n->missThrows || $n->probe) {
            // a quiet read (`@$s[$i]`, a probe, a fetch the compiler made) answers ""
            $e = $this->f->newVreg();
            $this->emit(new LirOp('mov', $e, [$r]));
            $bad = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'eq', $bad->id, $join->id));
            $this->start($bad);
            $this->emit(new LirOp('mov', $e, [$this->lit('')]));
            $this->br($join);
            $this->start($join);
            $r = $e;
        } else {
            $this->offsetRaise($r, 'eq', $i, 'Uninitialized string offset ');
        }
        if ($this->freshStr($n->array)) {
            $this->release($s);
        }
        return $r;
    }

    /**
     * A cell string offset (a foreach key the front end typed a cell): an int cell's value; any other raises php's
     * TypeError (ponytail: php also takes an integer numeric string, and casts a float / bool / null with a warning).
     */
    private function cellStrOffset(Node $k): int
    {
        return $this->cellStrOffsetOf($this->cellOf($k));
    }

    /**
     * A string offset `$k` of another type than int as php uses it (EmitLlvmArrays::coerceStrOffset): `read` (a read /
     * write: an integer string, else php's TypeError), `isset` (isset / empty: a key php cannot use is PHP_INT_MIN,
     * outside every string), `coalesce` (`??`: a non-numeric string absent, "1x" throws), through the prelude.
     * -1 when the prelude bodies were not reached.
     */
    private function strKey(Node $k, string $mode): int
    {
        if ($k->type->kind === Type::KIND_INT) {
            return $this->expr($k);
        }
        $fn = $mode === 'isset' ? '__mir_str_offset_isset_key' : ($mode === 'coalesce' ? '__mir_str_offset_coalesce_key' : '__mir_str_offset');
        if (!isset($this->callees[$fn])) {
            return -1;
        }
        if ($k->type->kind === Type::KIND_NULL && ($k instanceof \Compile\Mir\LoadLocal || $k instanceof NullConst)) {
            // a key the front end proved null (`$k = null; $s[$k]`): php's null
            $k = new NullConst(Type::null_());
        }
        if ($k->type->kind === Type::KIND_CELL) {
            // an int cell inline, any other through the prelude
            $cv = $this->cellOf($k);
            $owned = $this->cellOwned($k);
            $d = $this->f->newVreg();
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('mov', $d, [$this->intPayloadOr($cv, $slow)]));
            $this->br($join);
            $this->start($slow);
            $in = "\0skey" . (string)$this->nCellRecv++;
            $this->locals[$in] = $cv;
            $this->localKind[$in] = 'c';
            $c = new Call($fn, [new \Compile\Mir\LoadLocal($in, Type::cell())], Type::int_());
            $c->line = $k->line;
            $mark = \count($this->tmpV);
            if ($owned) {
                $this->pushTmp($cv, 'c');
            }
            $this->emit(new LirOp('mov', $d, [$this->userCall($c)]));
            $this->truncTmp($mark);
            $this->start($join);
            if ($owned) {
                $this->cellDrop($cv);
            }
            return $d;
        }
        $c = new Call($fn, [$k], Type::int_());
        $c->line = $k->line;
        return $this->userCall($c);
    }

    /** `$l` (a string offset) with its key through {@see strKey} into an int temp, or null when that is not reached. */
    private function strKeyed(\Compile\Mir\ArrayAccess_ $l, string $mode): ?\Compile\Mir\ArrayAccess_
    {
        if ($l->index->type->kind === Type::KIND_INT && self::pureArith($l->index)) {
            return $l;
        }
        // (an int key that runs code is evaluated once here too)
        $iv = $l->index->type->kind === Type::KIND_INT ? $this->expr($l->index) : $this->strKey($l->index, $mode);
        if ($iv < 0) {
            return null;
        }
        $in = "\0sidx" . (string)$this->nCellRecv++;
        $this->locals[$in] = $iv;
        $this->localKind[$in] = 'i';
        $r = new \Compile\Mir\ArrayAccess_($l->array, new \Compile\Mir\LoadLocal($in, Type::int_()), $l->type);
        $r->line = $l->line;
        $r->probe = $l->probe;
        $r->missThrows = $l->missThrows;
        return $r;
    }

    /** {@see cellStrOffset} of an evaluated cell key. */
    private function cellStrOffsetOf(int $c): int
    {
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $this->raiseVal('TypeError', 'Cannot access offset of type ', $c, ' on string');
        $this->cur = $saved;
        $this->start($ok);
        return $this->call(CellRuntime::TO_INT, [$c], 'i');
    }

    /** OutOfBoundsException `$prefix<i>` when `r cond 0`. */
    private function offsetRaise(int $r, string $cond, int $i, string $prefix): void
    {
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', $cond, $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $num = $this->call(Runtime::ITOA, [$i], 's');
        $msg = $this->call(Runtime::CONCAT, [$this->lit($prefix), $num], 's');
        $this->release($num);
        $this->raise('OutOfBoundsException', $msg, true);
        $this->cur = $saved;
        $this->start($ok);
    }

    /**
     * `$s[$i] = $v` on a string local the frame owns: the first byte of `$v` at offset `$i` (php pads a gap
     * with spaces; an empty `$v` is php's Error), copy-on-write through {@see StdRuntime::STR_SET}.
     */
    private function strSet(\Compile\Mir\StoreElement $n): int
    {
        $base = $n->array;
        if ($base instanceof \Compile\Mir\ArrayAccess_ && self::kind($base->array->type) === 's' && self::kind($base->index->type) !== 'i') {
            // `$this->$name[$k][] = v` in the arm of a string property: the level `$s[$k]` is a string offset by a string key.
            // ponytail: php's text for a numeric-string key differs ("Cannot use string offset as an array")
            $this->stmt($base->index);
            $this->stmt($n->value);
            $this->raise('TypeError', $this->lit('Cannot access offset of type string on string'), false);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        // `$this->types[$i] = 'b'` over a string property: the slot owns its buffer as a local does
        $pa = $base instanceof \Compile\Mir\PropertyAccess_ && $base->object instanceof \Compile\Mir\LoadLocal && !$this->isRef($base->object->name)
            && self::kind($base->type) === 's' && self::kind($base->object->type) === 'o' ? $base : null;
        if ($n->index->kind === \Compile\Mir\Node::KIND_NULL_CONST || self::kind($n->value->type) !== 's'
            || ($pa === null && (!($base instanceof \Compile\Mir\LoadLocal) || $this->isRef($base->name) || !isset($this->locals[$base->name])
            || !$this->ownsBuffer($base->name, true)))) {
            $this->reject('string offset write', $base->type->toString());
        }
        $pc = '';
        if ($pa !== null) {
            $pc = $this->objClass($pa->object);
            $this->plainOf($pc, $pa->property);
            if (self::kind($this->plainType($pc, $pa->property)) !== 's') {
                $this->reject('string offset write', $base->type->toString());
            }
        }
        // a cell offset (a local re-kinded at a join): php's offset rules, as a read's ({@see strAt})
        $cellKey = $n->index->type->kind === Type::KIND_CELL;
        $preludeKey = $n->index->type->kind !== Type::KIND_INT && isset($this->callees['__mir_str_offset']);
        if (!$cellKey && !$preludeKey) {
            $this->int($n->index);
        }
        $mark = \count($this->tmpV);
        $i = $preludeKey ? $this->strKey($n->index, 'read') : ($cellKey ? $this->cellStrOffset($n->index) : $this->expr($n->index));
        $v = $this->expr($n->value);
        $this->holdIfFresh($n->value, $v);
        $this->truncTmp($mark);
        $vl = $this->f->newVreg();
        $this->emit(new LirOp('ld', $vl, [$v], MemoryAbi::STRING_LEN_OFFSET));
        $this->raiseIf('eq', $vl, 0, true, 'Error', 'Cannot assign an empty string to a string offset');
        $c = $this->f->newVreg();
        $this->emit(new LirOp('ldb', $c, [$v]));
        if ($pa !== null) {
            $po = $this->expr($pa->object);
            $this->readonlyGuard($pc, $pa->property, $po);
            $r = $this->call(StdRuntime::STR_SET, [$this->expr($pa), $i, $c], 's');
            $this->offsetRaise($r, 'eq', $i, 'Illegal string offset ');
            $off = $this->plainOf($pc, $pa->property);
            $put = function () use ($r, $po, $off): int {
                $this->emit(new LirOp('st', -1, [$r, $po], $off));
                return -1;
            };
            if (!$this->isBindable($pc, $pa->property)) {
                $put();
            } else {
                $this->slotArms($pc, $pa->property, $po, $put, function () use ($r, $po, $off): int {
                    $this->emit(new LirOp('st', -1, [$this->boxPayload($r, MemoryAbi::CELL_TAG_PTR), $this->boundAddr($po, $off)], 0));
                    return -1;
                }, null, '');
            }
            $res = $this->f->newVreg();
            $this->emit(new LirOp('mov', $res, [$v]));
            if ($this->freshStr($n->value)) {
                $this->release($v);
            }
            return $res;
        }
        $l = $this->locals[$base->name];
        // a cell local the front end narrowed to a string here: its payload, re-boxed after the write
        $cellLocal = ($this->localKind[$base->name] ?? '') === 'c';
        $r = $this->call(StdRuntime::STR_SET, [$cellLocal ? $this->aluK('andi', $l, MemoryAbi::CELL_PAYLOAD_MASK) : $l, $i, $c], 's');
        $this->offsetRaise($r, 'eq', $i, 'Illegal string offset ');
        $this->emit(new LirOp('mov', $l, [$cellLocal ? $this->boxPayload($r, MemoryAbi::CELL_TAG_PTR) : $r]));
        $res = $this->f->newVreg();
        $this->emit(new LirOp('mov', $res, [$v]));
        if ($this->freshStr($n->value)) {
            $this->release($v);
        }
        return $res;
    }

    /**
     * `$a[$k] ?? $default` over strings. When the plan owns the conditional ({@see Ownership::tempStrOwned}:
     * every arm hands out +1) the borrowed element and a borrowed default are retained; a borrowed result
     * with a fresh default would leak it, and is refused.
     */
    private function coalesceStr(\Compile\Mir\NullCoalesce_ $n, \Compile\Mir\ArrayAccess_ $l): int
    {
        $owned = $this->own->tempStrOwned($n);
        $freshR = $this->freshStr($n->right);
        if (!$owned && $freshR) {
            $this->reject('?? with a fresh default under a borrowed result', $n->type->toString());
        }
        $d = $this->f->newVreg();
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        $a = $this->arrBase($l->array);
        $this->holdFreshArr($l->array, $a);
        $kk = $this->keyKind($l->index);
        $key = $this->expr($l->index);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->freshKey($l->index, $kk, $key);
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($yes);
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$p], 0));
        $w = $this->typedElemWord($l, $a, $w, $no);
        // a `?string` element holding null (the null word, or the null string) is null to `??`
        $nz = $this->f->newBlock();
        $ns = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $no->id, $nz->id));
        $this->start($nz);
        $this->emit(new LirOp('cbr', -1, [$w, $this->nullStr()], 0, false, '', 'eq', $no->id, $ns->id));
        $this->start($ns);
        $this->emit(new LirOp('mov', $d, [$w]));
        if ($owned) {
            $this->call(Runtime::RETAIN, [$d], '');
        }
        $this->br($join);
        $this->start($no);
        $r = $this->expr($n->right);
        $this->emit(new LirOp('mov', $d, [$r]));
        if ($owned && !$freshR) {
            $this->call(Runtime::RETAIN, [$d], '');
        }
        $this->start($join);
        return $d;
    }

    /**
     * A cast to array / object / cell. `(array)` of an array is the array; of an enum case named at compile
     * time it is php's `['name' => …(, 'value' => …)]`. Anything else is refused (it used to fall through as
     * the operand's raw word).
     */
    private function containerCast(\Compile\Mir\Cast $n): int
    {
        $to = self::kind($n->type);
        $op = $n->operand;
        $from = self::kind($op->type);
        if ($to === $from && $to !== 'o') {
            return $this->expr($op);
        }
        $cls = $op->type->class ?? '';
        if ($to === 'o' && $from === 'a' && ($n->type->class ?? '') === 'stdClass') {
            return $this->arrayToObject($op);
        }
        if ($to === 'a' && ($from === 'o' || $from === 'c' || ($from === 'i' && self::enumOf($op->type) !== null && !($op instanceof IntConst)))) {
            return $this->arrayView($n);
        }
        if ($to === 'a' && $op instanceof IntConst && $cls !== '' && isset($this->enums[\ltrim($cls, '\\')])) {
            $e = $this->enums[\ltrim($cls, '\\')];
            $case = (string)($e->caseNames[$op->value] ?? '');
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [new \Compile\Mir\ArrayElement_(new \Compile\Mir\StringConst('name', Type::string_()), new \Compile\Mir\StringConst($case, Type::string_()))];
            if ($e->backing === 'int') {
                $els[] = new \Compile\Mir\ArrayElement_(new \Compile\Mir\StringConst('value', Type::string_()), new IntConst((int)($e->intValues[$op->value] ?? 0), Type::int_()));
            } elseif ($e->backing === 'string') {
                $els[] = new \Compile\Mir\ArrayElement_(new \Compile\Mir\StringConst('value', Type::string_()), new \Compile\Mir\StringConst((string)($e->strValues[$op->value] ?? ''), Type::string_()));
            }
            return $this->arrayLit(new \Compile\Mir\ArrayLit($els, Type::assoc(Type::string_(), Type::cell())));
        }
        if ($to === 'o' && $from === 'o' && self::enumOf($op->type) === null) {
            // `(object)$o` of an object: the object itself, retained unless the operand is already owned (a call's result;
            // {@see \Compile\Mir\Ownership}: the cast is owned on every path); a `?C` holding null is php's empty stdClass
            $fresh = !($op instanceof \Compile\Mir\LoadLocal || $op instanceof \Compile\Mir\PropertyAccess_) && $this->freshObj($op);
            if (!$fresh && !($op instanceof \Compile\Mir\LoadLocal || $op instanceof \Compile\Mir\PropertyAccess_)) {
                $this->reject('cast ' . $from . ' to ' . $to, $n->type->toString());
            }
            $v = $this->expr($op);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$v]));
            $nul = $this->f->newBlock();
            $obj = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $nul->id, $obj->id));
            $this->start($obj);
            if (!$fresh) {
                $this->call(ObjectRuntime::RETAIN, [$v], '');
            }
            $this->br($join);
            $this->start($nul);
            $this->emit(new LirOp('mov', $d, [$this->arrayToObject(new \Compile\Mir\ArrayLit([], Type::assoc(Type::string_(), Type::cell())))]));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        if ($to === 'o' && ($n->type->class ?? '') === 'stdClass' && \in_array($from, ['s', 'i', 'f'], true) && self::enumOf($op->type) === null) {
            // `(object)$scalar`: a stdClass whose `scalar` property holds it (php's rule)
            return $this->arrayToObject(new \Compile\Mir\ArrayLit([new \Compile\Mir\ArrayElement_(new \Compile\Mir\StringConst('scalar', Type::string_()), $op)],
                Type::assoc(Type::string_(), Type::cell())));
        }
        if ($to === 'a' && \in_array($from, ['s', 'i', 'f'], true) && self::enumOf($op->type) === null) {
            // `(array)$scalar`: a one-element list of it (php's rule; a fresh array, {@see \Compile\Mir\Ownership::castArrayMints})
            return $this->arrayLit(new \Compile\Mir\ArrayLit([new \Compile\Mir\ArrayElement_(null, $op)], Type::vec(Type::cell())));
        }
        $this->reject('cast ' . $from . ' to ' . $to, $n->type->toString());
    }
}
