<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Call;

/**
 * Reflection: the `__mc_refl_*` builtins of prelude/reflection.php over the {@see ReflData} records. Field reads
 * are loads (0 through a null handle, as on the LLVM path); the name lookups (`find`, `mrow`, `prow`, `member`,
 * `tramp`, `parent`) are routed to prelude/native/reflection.php ({@see Routes}); the indirect calls (`invoke`,
 * `call0`, `call1`, `prop_set`) are `calli` with a pending-exception check. Closure reflection (`clo_*`) raises an Error.
 */
trait LowerRefl
{
    /** The program reaches a `__mc_refl_*` builtin: {@see ReflData} is emitted and its functions are roots. */
    public static bool $reflUsed = false;

    /** builtin → [offset, string result (1), row stride (0: a handle field, null-guarded)] */
    private const REFL_FIELDS = [
        '__mc_refl_flags' => [MemoryAbi::RMETA_FLAGS_OFFSET, 0, 0],
        '__mc_refl_ctor' => [MemoryAbi::RMETA_CTOR_TRAMP_OFFSET, 0, 0],
        '__mc_refl_row_nparams' => [MemoryAbi::RMETA_ROW_NPARAMS_OFFSET, 0, 0],
        '__mc_refl_row_params' => [MemoryAbi::RMETA_ROW_PARAMS_OFFSET, 0, 0],
        '__mc_refl_row_arity' => [MemoryAbi::RMETA_ROW_ARITY_OFFSET, 0, 0],
        '__mc_refl_param_name' => [MemoryAbi::RMETA_PARAM_NAME_OFFSET, 1, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_param_type' => [MemoryAbi::RMETA_PARAM_TYPE_OFFSET, 1, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_param_flags' => [MemoryAbi::RMETA_PARAM_FLAGS_OFFSET, 0, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_param_nattrs' => [MemoryAbi::RMETA_PARAM_NATTRS_OFFSET, 0, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_param_attrs' => [MemoryAbi::RMETA_PARAM_ATTRS_OFFSET, 0, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_param_deffn' => [MemoryAbi::RMETA_PARAM_DEFFN_OFFSET, 0, MemoryAbi::RMETA_PARAM_SIZE],
        '__mc_refl_prow_type' => [0, 0, 0],
        '__mc_refl_prop_getter' => [8, 0, 0],
        '__mc_refl_prop_setter' => [16, 0, 0],
        '__mc_refl_nconsts' => [MemoryAbi::RMETA_NCONSTS_OFFSET, 0, 0],
        '__mc_refl_consts_base' => [MemoryAbi::RMETA_CONSTS_OFFSET, 0, 0],
        '__mc_refl_nprops' => [MemoryAbi::RMETA_NPROPS_OFFSET, 0, 0],
        '__mc_refl_props_base' => [MemoryAbi::RMETA_PROPS_OFFSET, 0, 0],
        '__mc_refl_nmethods' => [MemoryAbi::RMETA_NMETHODS_OFFSET, 0, 0],
        '__mc_refl_methods_base' => [MemoryAbi::RMETA_METHODS_OFFSET, 0, 0],
        '__mc_refl_row_name' => [MemoryAbi::RMETA_ROW_NAME_OFFSET, 1, MemoryAbi::RMETA_ROW_SIZE],
        '__mc_refl_class_nattrs' => [MemoryAbi::RMETA_NATTRS_OFFSET, 0, 0],
        '__mc_refl_class_attrs' => [MemoryAbi::RMETA_ATTRS_OFFSET, 0, 0],
        '__mc_refl_row_flags' => [MemoryAbi::RMETA_ROW_FLAGS_OFFSET, 0, 0],
        '__mc_refl_row_nattrs' => [MemoryAbi::RMETA_ROW_NATTRS_OFFSET, 0, 0],
        '__mc_refl_row_attrs' => [MemoryAbi::RMETA_ROW_ATTRS_OFFSET, 0, 0],
        '__mc_refl_attr_name' => [MemoryAbi::RMETA_ATTR_NAME_OFFSET, 1, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_attr_args' => [MemoryAbi::RMETA_ATTR_ARGS_OFFSET, 0, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_attr_new' => [MemoryAbi::RMETA_ATTR_NEW_OFFSET, 0, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_attr_target' => [MemoryAbi::RMETA_ATTR_TARGET_OFFSET, 0, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_attr_repeated' => [MemoryAbi::RMETA_ATTR_REPEATED_OFFSET, 0, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_attr_err' => [MemoryAbi::RMETA_ATTR_ERR_OFFSET, 1, MemoryAbi::RMETA_ATTR_SIZE],
        '__mc_refl_doc_fn' => [MemoryAbi::RMETA_DOC_FN_OFFSET, 0, 0],
        '__mc_refl_file_fn' => [MemoryAbi::RMETA_FILE_FN_OFFSET, 0, 0],
        '__mc_refl_consts_fn' => [MemoryAbi::RMETA_CONSTS_FN_OFFSET, 0, 0],
        '__mc_refl_ifaces_fn' => [MemoryAbi::RMETA_IFACES_FN_OFFSET, 0, 0],
        '__mc_refl_row_rettype' => [MemoryAbi::RMETA_ROW_RETTYPE_OFFSET, 1, 0],
        '__mc_refl_row_declclass' => [MemoryAbi::RMETA_ROW_DECLCLASS_OFFSET, 1, 0],
        '__mc_refl_row_tramp' => [MemoryAbi::RMETA_ROW_TRAMP_OFFSET, 0, 0],
        '__mc_refl_row_caps' => [MemoryAbi::RMETA_ROW_CAPS_OFFSET, 0, 0],
        '__mc_refl_caps_count' => [0, 0, 0],
        '__mc_refl_caps_name' => [0, 1, MemoryAbi::RMETA_CAP_ENTRY_SIZE],
        '__mc_refl_caps_kind' => [8, 0, MemoryAbi::RMETA_CAP_ENTRY_SIZE],
    ];

    /** Every `__mc_refl_*` builtin native lowers itself (the routed ones are in {@see Routes::ROUTES}). */
    public const REFL_NAT = ['__mc_refl_of' => true, '__mc_refl_name' => true, '__mc_refl_cap' => true, '__mc_refl_slot' => true,
        '__mc_refl_invoke' => true, '__mc_refl_call0' => true, '__mc_refl_call1' => true, '__mc_refl_prop_set' => true,
        '__mc_refl_row_at' => true, '__nat_refl_fn_n' => true, '__nat_refl_fn_slot' => true, '__nat_refl_str' => true, '__nat_refl_lcname' => true,
        '__nat_refl_fn_lcname' => true, '__nat_fn_name_n' => true, '__nat_fn_name' => true, '__nat_refl_word' => true, '__mc_refl_clo_find' => true, '__mc_refl_clo_this' => true,
        '__mc_refl_clo_cap' => true, 'class_exists' => true, '__mir_fn_exists' => true, 'enum_exists' => true, 'interface_exists' => true,
        'trait_exists' => true];

    /** Is `$name` a builtin {@see reflBuiltin} lowers? */
    public static function reflNat(string $name): bool
    {
        return isset(self::REFL_NAT[$name]) || isset(self::REFL_FIELDS[$name]);
    }

    /** class_exists & co.: `$kind` codes of {@see EXISTS} (the registry helper's). */
    public const EXISTS = ['class_exists' => 0, 'enum_exists' => 1, 'interface_exists' => 2, 'trait_exists' => 3];

    /**
     * `class_exists('C')` folds from the module's class tables (EmitLlvmBuiltins::biClassExists); a runtime name
     * asks the registry ({@see ReflData}, prelude/native/reflection.php). The autoload argument is evaluated, unused.
     */
    private function classExists(Call $n): int
    {
        $kind = self::EXISTS[$n->function];
        $a = $n->args;
        foreach (\array_slice($a, 1) as $x) {
            $this->stmt($x);
        }
        if ($a[0] instanceof \Compile\Mir\StringConst && !$this->module->hasClassAlias) {
            $want = \strtolower(\ltrim($a[0]->value, '\\'));
            $hit = static function (array $names) use ($want): bool {
                foreach ($names as $k => $_) {
                    if (\strtolower(\ltrim((string)$k, '\\')) === $want) {
                        return true;
                    }
                }
                return false;
            };
            $m = $this->module;
            $yes = match ($kind) {
                1 => $hit($m->enums),
                2 => $hit($m->interfaceNames),
                3 => $hit($m->traitNames),
                default => $hit($m->classes) || $hit($m->enums) || $want === 'closure' || $want === 'generator',
            };
            return $this->kInt($yes ? 1 : 0);
        }
        $call = new Call('__nat_class_exists', [$a[0], new \Compile\Mir\IntConst($kind, \Compile\Mir\Type::int_())], \Compile\Mir\Type::bool_());
        $call->line = $n->line;
        $call->ownLive = $n->ownLive;
        return $this->userCall($call);
    }

    public const NEW_DYN = '__nat_new_dyn';
    public const FN_EXISTS = '__nat_fn_exists';
    public const IS_A_ANY = '__nat_is_a_any';
    public const CLO_THIS = '__nat_clo_this';

    /**
     * `new $c(args)`: `__nat_new_dyn($c, [args], scope)` (prelude/native/reflection.php) over the registry — php's
     * Errors for an unknown / uninstantiable class, then the constructor trampoline with the arguments as a call to it.
     */
    private function newDyn(\Compile\Mir\NewDynObj $n): int
    {
        if (NativeLib::$building) {
            $spread = \count($n->args) === 1 && $n->args[0] instanceof \Compile\Mir\Spread_;
            $d = $this->importCall($spread ? 'nds' : 'nd', '', [$n->classExpr, ...($spread ? [$n->args[0]->operand] : $n->args)], [], self::kind($n->type) === 'o' ? $n->type : \Compile\Mir\Type::cell(), $n, $this->scopeClass());
            // (an exception: its place is this site)
            $this->call(ObjectRuntime::EXC_SITE, [self::kind($n->type) === 'o' ? $d : $this->aluK('andi', $d, MemoryAbi::CELL_PAYLOAD_MASK), $this->kInt($this->curLine), $this->fileLit()], '');
            return $d;
        }
        $fd = $this->callees[self::NEW_DYN] ?? null;
        if ($fd === null) {
            $this->reject('new of a runtime class (' . self::NEW_DYN . ' not loaded)', '');
        }
        /** @var \Compile\Mir\ArrayElement_[] $els */
        $els = [];
        foreach ($n->args as $a) {
            $els[] = new \Compile\Mir\ArrayElement_(null, $a);
        }
        $arr = new \Compile\Mir\ArrayLit($els, \Compile\Mir\Type::vec(\Compile\Mir\Type::cell()));
        $arr->line = $n->line;
        if (\count($n->args) === 1 && $n->args[0] instanceof \Compile\Mir\Spread_) {
            // `new $c(...$a)`: the array itself (a vec literal would drop its string keys: php binds them by name)
            $arr = $n->args[0]->operand;
        }
        $cls = $this->fnClass();
        $scope = new \Compile\Mir\StringConst($cls === '' ? '' : \ltrim($this->ct->classes[$cls]->display(), '\\'), \Compile\Mir\Type::string_());
        $ck = self::kind($n->classExpr->type);
        if ($n->args === [] && $n->classExpr instanceof \Compile\Mir\LoadLocal && !$this->isRef($n->classExpr->name) && ($ck === 's' || $ck === 'c')) {
            return $this->invokeResult($n, $fd->returnType, $this->newDynIc($n->classExpr, $arr, $scope->value, self::kind($fd->returnType) === 'c'));
        }
        $c = new Call(self::NEW_DYN, [$n->classExpr, $arr, $scope], $fd->returnType);
        $c->line = $n->line;
        return $this->invokeResult($n, $fd->returnType, $this->userCall($c));
    }

    /**
     * `new $c()` (no arguments, the class name in a local) through a per-site cache: four (name address, 0, constructor
     * trampoline, 0) entries in bss, the dynamic call sites' layout, filled by `__nat_new_dyn` (`__nat_ic_put`, which
     * holds the name while an entry names its address) once the class is instantiable from any scope. A hit calls the
     * trampoline with the empty argument list: no registry lookup, no binding. The new object, +1.
     */
    private function newDynIc(\Compile\Mir\LoadLocal $cls, \Compile\Mir\ArrayLit $arr, string $scope, bool $cellRet): int
    {
        $cv = $this->expr($cls);
        $ptrHdr = MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR);
        $k0 = $this->f->newVreg();
        $name = $cv;
        if (self::kind($cls->type) === 's') {
            $this->emit(new LirOp('mov', $k0, [$cv]));
            $name = $this->cellMark($this->alu('orr', $cv, $this->kInt($ptrHdr)));
        } else {
            $this->emit(new LirOp('const', $k0, [], 0));
            $str = $this->f->newBlock();
            $on = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $cv, MemoryAbi::CELL_TAG_SHIFT)], $ptrHdr >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $str->id, $on->id));
            $this->start($str);
            $this->emit(new LirOp('mov', $k0, [$this->aluK('andi', $cv, MemoryAbi::CELL_PAYLOAD_MASK)]));
            $this->br($on);
            $this->start($on);
        }
        $sym = 'nrt_nic_' . $this->f->symbol . '_' . (string)$this->f->nextVreg;
        $this->rt->bss[$sym] = 32 * 4 + 8;
        $ic = $this->adrSym($sym);
        $o = $cellRet ? $this->cellMark($this->f->newVreg()) : $this->f->newVreg();
        $join = $this->f->newBlock();
        $slow = $this->f->newBlock();
        $hit = $this->f->newBlock();
        $e = $this->f->newVreg();
        $probe = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$k0], 0, true, '', 'eq', $slow->id, $probe->id));
        $this->start($probe);
        for ($j = 0; $j < 4; $j++) {
            $k1Ok = $this->f->newBlock();
            $found = $this->f->newBlock();
            $next = $j < 3 ? $this->f->newBlock() : $slow;
            $this->emit(new LirOp('cbr', -1, [$this->ldw($ic, 32 * $j), $k0], 0, false, '', 'eq', $k1Ok->id, $next->id));
            $this->start($k1Ok);
            $this->emit(new LirOp('cbr', -1, [$this->ldw($ic, 32 * $j + 8)], 0, true, '', 'eq', $found->id, $next->id));
            $this->start($found);
            $this->emit(new LirOp('addi', $e, [$ic], 32 * $j, true));
            $this->br($hit);
            if ($j < 3) {
                $this->start($next);
            }
        }
        $mark = \count($this->tmpV);
        $this->start($hit);
        $a = $this->expr($arr);
        $this->pushTmp($a, 'a');
        $r = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('calli', $r, [$this->ldw($e, 16), $this->kInt(0), $a], 0, false, ''));
        $this->checkExc($this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshArr($arr) && $arr->elements !== []) {
            $this->arrRelease($a);
        }
        // (the trampoline answers a cell; the resolver an object cell or its pointer, as its return type says)
        $this->emit(new LirOp('mov', $o, [$cellRet ? $r : $this->aluK('andi', $r, MemoryAbi::CELL_PAYLOAD_MASK)]));
        $this->br($join);
        $this->start($slow);
        $a = $this->expr($arr);
        $this->pushTmp($a, 'a');
        $this->emit(new LirOp('call', $o, [$name, $a, $this->lit($scope), $this->adrSym($sym), $k0], 0, false, self::symbol(self::NEW_DYN)));
        $this->checkExc($this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshArr($arr) && $arr->elements !== []) {
            $this->arrRelease($a);
        }
        $this->br($join);
        $this->start($join);
        return $o;
    }

    /** A `__mc_refl_*` builtin; -1 when `$n` is none. */
    private function reflBuiltin(Call $n): int
    {
        $name = $n->function;
        if (isset(self::EXISTS[$name])) {
            return $this->classExists($n);
        }
        if ($name === '__mir_fn_exists') {
            // the reflection prelude's ReflectionFunction asks the reflection registry; php's function_exists of a
            // runtime name (every function, builtins included) asks the closed-world name table ({@see ReflData::NAMES})
            $h = isset($this->callees[self::FN_EXISTS]) || !$this->fd->isPrelude ? self::FN_EXISTS : '__nat_refl_fn_exists';
            if (!isset($this->callees[$h])) {
                $this->reject('function_exists of a runtime name (' . $h . ' not loaded)', '');
            }
            return $this->userCall($this->synth($h, $n->args, \Compile\Mir\Type::bool_(), $n));
        }
        if (!self::reflNat($name)) {
            return -1;
        }
        $a = $n->args;
        if ($name === '__mc_refl_clo_find') {
            // the closure descriptor's record word: its row ({@see reflRecords}), 0 without one
            $p = $this->objOperand($a[0]);
            $d = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_RMETA_OFFSET);
            $this->dropOperand($a[0], $p);
            return $d;
        }
        if ($name === '__mc_refl_clo_cap') {
            // (closure, kind, i): the row's kinds are the native capture codes
            return $this->cloCap([$a[0], $a[2], $a[1]]);
        }
        if ($name === '__mc_refl_clo_this') {
            if (!isset($this->callees[self::CLO_THIS])) {
                $this->reject('closure reflection (' . self::CLO_THIS . ' not loaded)', '');
            }
            return $this->userCall($this->synth(self::CLO_THIS, $a, \Compile\Mir\Type::cell(), $n));
        }
        $f = self::REFL_FIELDS[$name] ?? null;
        if ($f !== null) {
            [$off, $str, $stride] = $f;
            $h = $this->expr($a[0]);
            if ($stride > 0) {
                $at = $this->f->newVreg();
                $this->emit(new LirOp('mul', $at, [$this->expr($a[1]), $this->kInt($stride)]));
                return $this->ldw($this->alu('add', $h, $at), $off);
            }
            return $str === 1 ? $this->ldw($h, $off) : $this->guardedLd($h, $off);
        }
        if ($name === '__mc_refl_of') {
            $p = $this->objOperand($a[0]);
            $d = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_RMETA_OFFSET);
            $this->dropOperand($a[0], $p);
            return $d;
        }
        if ($name === '__mc_refl_name') {
            // a null handle names ''
            $h = $this->expr($a[0]);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$this->lit('')]));
            $go = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $join->id, $go->id));
            $this->start($go);
            $this->emit(new LirOp('ld', $d, [$h], MemoryAbi::RMETA_NAME_OFFSET));
            $this->start($join);
            return $d;
        }
        if ($name === '__mc_refl_row_at') {
            $at = $this->f->newVreg();
            $this->emit(new LirOp('mul', $at, [$this->expr($a[1]), $this->kInt(MemoryAbi::RMETA_ROW_SIZE)]));
            return $this->alu('add', $this->expr($a[0]), $at);
        }
        if ($name === '__mc_refl_cap' || $name === '__nat_refl_fn_n' || $name === '__nat_fn_name_n') {
            return $this->ldw($this->adrSym($name === '__mc_refl_cap' ? ReflData::TAB_N : ($name === '__nat_fn_name_n' ? ReflData::NAMES_N : ReflData::FNS_N)), 0);
        }
        if ($name === '__mc_refl_slot' || $name === '__nat_refl_lcname' || $name === '__nat_refl_fn_slot' || $name === '__nat_refl_fn_lcname' || $name === '__nat_fn_name') {
            $tab = $this->adrSym($name === '__mc_refl_slot' || $name === '__nat_refl_lcname' ? ReflData::TAB : ($name === '__nat_fn_name' ? ReflData::NAMES : ReflData::FNS));
            $at = $this->aluK('lsli', $this->expr($a[0]), 4);
            return $this->ldw($this->alu('add', $tab, $at), \str_contains($name, 'lcname') || $name === '__nat_fn_name' ? 8 : 0);
        }
        if ($name === '__nat_refl_str') {
            return $this->ldw($this->expr($a[0]), $this->constArg($a[1]));
        }
        if ($name === '__nat_refl_word') {
            return $this->guardedLd($this->expr($a[0]), $this->constArg($a[1]));
        }
        // the indirect calls: a 0 function word answers 0 (the null cell for a cell result), `prop_set` does nothing
        $fp = $this->expr($a[0]);
        $args = [];
        foreach (\array_slice($a, 1) as $i => $x) {
            $k = self::kind($x->type);
            // the receiver (and invoke's argument array) as an untagged pointer; prop_set's value stays a cell
            $raw = $i === 0 || $name === '__mc_refl_invoke';
            $args[] = $k === 'c' ? ($raw ? $this->aluK('andi', $this->cellOf($x), MemoryAbi::CELL_PAYLOAD_MASK) : $this->cellOf($x)) : $this->expr($x);
        }
        $cellRes = $name !== '__mc_refl_prop_set';
        $d = $cellRes ? $this->cellMark($this->f->newVreg()) : $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], $cellRes ? MemoryAbi::CELL_NULL : 0));
        $go = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$fp], 0, true, '', 'eq', $join->id, $go->id));
        $this->start($go);
        $r = $cellRes ? $this->cellMark($this->f->newVreg()) : -1;
        $this->emit(new LirOp('calli', $r, \array_merge([$fp], $args), 0, false, ''));
        $this->checkExc($n->ownLive !== [] ? $n->ownLive : $this->stmtLive);
        if ($cellRes) {
            $this->emit(new LirOp('mov', $d, [$r]));
        }
        $this->start($join);
        return $d;
    }

    /** `h == 0 ? 0 : *(h + off)`. */
    private function guardedLd(int $h, int $off): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        $go = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $join->id, $go->id));
        $this->start($go);
        $this->emit(new LirOp('ld', $d, [$h], $off));
        $this->start($join);
        return $d;
    }

    /** @var array<string, string> module function → the symbol a record names ({@see reflFnSym}) */
    private array $reflSyms = [];
    /** @var LirFunc[] the boxing wrappers {@see reflFnSym} made */
    private array $reflBoxFns = [];

    /**
     * The code symbol a record names for module function `$fn`: the function itself when it returns a cell (or
     * nothing), else a wrapper `nrt_rbox_*` boxing its result as the LLVM ABI's cell (the builtins call through an
     * i64-returning pointer; a native function returns its value in its own class). '' when `$fn` is not compiled.
     */
    private function reflFnSym(string $fn): string
    {
        if (isset($this->reflSyms[$fn])) {
            return $this->reflSyms[$fn];
        }
        $fd = $this->callees[$fn] ?? null;
        if ($fd === null || $fd->isExtern || \in_array($fd->name, self::$dead, true)) {
            return $this->reflSyms[$fn] = '';
        }
        $sym = self::symbol($fn);
        $rk = self::kind($fd->returnType);
        if ($rk === 'c' || $rk === '' || $fd->returnType->kind === \Compile\Mir\Type::KIND_VOID) {
            return $this->reflSyms[$fn] = $sym;
        }
        $b = new LirBuilder('nrt_rbox_' . $sym);
        $args = [];
        foreach ($fd->params as $p) {
            $args[] = self::kind($p->type) === 'f' ? $b->fparam() : $b->param();
        }
        [$sf, $sc, $sb, $sp] = [$this->f, $this->cur, $this->bt, $this->padList];
        $this->padList = [];
        $this->f = $b->f;
        $this->cidDesc = [];
        $this->cur = $b->cur;
        $this->bt = false;
        $r = $rk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
        $this->emit(new LirOp('call', $r, $args, 0, false, $sym));
        // a raise: the null cell, the exception left pending for the caller's check after the indirect call
        $exc = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $exc->id, $ok->id));
        $this->start($exc);
        $this->emit(new LirOp('ret', -1, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        $this->start($ok);
        $this->emit(new LirOp('ret', -1, [$this->ownedCell($r, $fd->returnType)]));
        foreach ($this->padList as $cold) {
            // the cold blocks boxing may open (a BIGINT box)
            $b->f->blocks[] = $cold;
        }
        [$this->f, $this->cur, $this->bt, $this->padList] = [$sf, $sc, $sb, $sp];
        $this->reflBoxFns[] = $b->f;
        return $this->reflSyms[$fn] = $b->f->symbol;
    }

    /**
     * The records, once the compiled function set is known: data, relocations, descriptor fields.
     * @return LirFunc[] the boxing wrappers they name
     */
    private function reflRecords(): array
    {
        if (!self::$reflUsed) {
            return [];
        }
        $rd = new ReflData($this->module, fn(string $f): string => $this->reflFnSym($f), fn(string $s): string => $this->tabStr($s));
        $rd->emit();
        foreach ($this->usedClosures as $id => $_) {
            // a reflected closure: its row in its descriptor's record word (`__mc_refl_clo_find`)
            $id = (int)$id;
            /** @var int[] $kinds */
            $kinds = [];
            foreach (self::$cloCaps[$id] ?? [] as $i => $t) {
                $code = self::enumOf($t) !== null ? 0 : (self::CAP_KINDS[$t->kind] ?? 0);
                $kinds[] = $code !== 0 && $this->cloRef($id, $i) ? $code + 8 : $code;
            }
            $row = $rd->closureRow('__closure_' . (string)$id, self::$cloMeta[$id][2] ?? [], $kinds);
            if ($row !== '') {
                $this->relocs[$this->cloDescSym($id)][MemoryAbi::DESCRIPTOR_RMETA_OFFSET] = $row;
            }
        }
        foreach ($rd->data as $sym => $bytes) {
            $this->ptrData[$sym] = $bytes;
        }
        foreach ($rd->relocs as $sym => $rel) {
            $this->relocs[$sym] = $rel;
        }
        foreach ($this->usedClasses as $c => $_) {
            if (isset($rd->rmetaOf[$c])) {
                $this->relocs[$this->ct->descSym($c)][MemoryAbi::DESCRIPTOR_RMETA_OFFSET] = $rd->rmetaOf[$c];
            }
        }
        return $this->reflBoxFns;
    }
}
