<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\StringConst;
use Compile\Mir\Walk;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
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
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;

/**
 * Call sites: resolving the callee, its return type, generics substitution and
 * the builtin signature table.
 *
 * A trait on the one {@see InferTypes} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait InferCalls
{
    /**
     * An array LITERAL handed to a parameter whose ELEMENT CHANNEL is `cell`
     * must be BUILT in that channel.
     *
     * {@see InferNodes::inferArrayLit} types a literal from its own values and
     * nothing else, so a HOMOGENEOUS one keeps a concrete element even when the
     * callee declared `array<K, mixed>` — and then the callee's every read goes
     * through `__mir_array_get_cell` over slots holding RAW words. php:
     *
     *     class Bag { public function __construct(private array $d) {}          // @param array<string, mixed>
     *                 public function offsetGet(mixed $o): mixed { return $this->d[$o]; } }
     *     new Bag(['name' => 'bob'])   // all strings -> raw elements -> reads back an ADDRESS
     *     new Bag(['name' => 'bob', 'n' => 1])   // heterogeneous -> cells -> correct
     *
     * One int in the literal was the difference between `string(3) "bob"` and
     * `int(4334798736)`. This is the PRODUCER half of "cell is a static claim,
     * not a runtime guarantee" for the one channel a call can see: the callee's
     * declared parameter. The literal's own elements are already inferred when
     * this runs, so retyping the literal is enough — the emitter decides per
     * element from `$al->type->element` ({@see EmitLlvmArrays::litBoxesValues}).
     *
     * `$paramOffset` is 1 for a method or constructor, whose params[0] is
     * `%this`. A variadic parameter is left alone: the literal is then an
     * ELEMENT of the pack, not the pack.
     *
     * @param Node[] $args
     */
    private function adoptLitParamElem(array $args, string $fnName, int $paramOffset): void
    {
        $fn = $this->fnByName[$fnName] ?? null;
        if ($fn === null) { return; }
        $np = \count($fn->params);
        $i = 0;
        foreach ($args as $a) {
            $pi = $i + $paramOffset;
            $i = $i + 1;
            if ($pi >= $np) { break; }
            if ($a->kind !== Node::KIND_ARRAY_LIT) { continue; }
            $p = $fn->params[$pi];
            if ($p->variadic || $p->byRef) { continue; }
            $pt = $p->type;
            if (!$pt->isArray()) { continue; }
            $pe = $pt->element;
            // A SHAPED parameter types its literal argument as the shape when the
            // two agree on the buffer repr: a cell-element shape takes any array
            // literal (the boxed store makes the buffer a cell buffer), a raw
            // shape takes only a literal whose inferred array already IS that
            // repr. A literal that disagrees keeps its own type and the call
            // boundary coerces as it always did (or TypeCheck refuses it). A
            // parameter that only CONTAINS a shape (`vec[array{…}]`) adopts the
            // same way — `[[new Node(1), true], …]` is `vec[vec[cell]]`, the
            // identical repr, and without the adoption the mono clone's foreach
            // value is a field-blind `vec[cell]`.
            if ($pt->hasShape()) {
                $at = $a->type;
                if (!$at->isArray()) { continue; }
                if (($pe !== null && $pe->kind === Type::KIND_CELL)
                    || $at->toString() === $pt->toString()) {
                    // The fields, but a container field's element claim only as
                    // deep as the literal's own elements prove it.
                    $a->type = $pt->proveShapeFields(TypeCheck::givenShape($a)) ?? $pt;
                }
                continue;
            }
            if ($pe === null || $pe->kind !== Type::KIND_CELL) { continue; }
            $at = $a->type;
            if (!$at->isArray()) { continue; }
            $ae = $at->element;
            if ($ae === null || $ae->kind === Type::KIND_CELL) { continue; }
            // Only a POINTER payload actually needs the tag. Under NaN-boxing a raw
            // int IS its own cell, so re-channelling `vec[int]` buys nothing and
            // MOVES THE MONOMORPHIZATION LADDER: `Async\mapSettled([10,20,30], …)`
            // picked the `p0_vec_cell` specialization, whose $k then typed an
            // unrelated `vec[obj<Task>]` as `assoc[string, obj<Task>]`, and
            // `__mir_array_get_str` walked a PACKED array — SIGSEGV in two async
            // tests. String / object / array / closure elements are the ones a raw
            // slot cannot round-trip through a cell read.
            $ek = $ae->kind;
            if ($ek !== Type::KIND_STRING && $ek !== Type::KIND_OBJ
                && $ek !== Type::KIND_ARRAY && $ek !== Type::KIND_CLOSURE) { continue; }
            // Keep the SHAPE: a shape is the same memory as its array and only
            // `fields` is extra, so re-channelling must not throw it away.
            $a->type = $at->withElement(Type::cell());
        }
    }

    private function inferCall(Call $node): Type
    {
        $argTypes = [];
        foreach ($node->args as $a) {
            $argTypes[] = $this->inferNode($a);
        }
        $callee = $node->function;
        if ($callee === 'pow' && \count($argTypes) === 2) {
            $hook = $this->operatorHookType($argTypes[0], $argTypes[1]);
            if ($hook !== null) { $node->type = $hook; return $hook; }
        }
        $this->adoptLitParamElem($node->args, $callee, 0);
        $this->inferUnshiftElem($node);
        // A tagged-cell builtin (`strpos` → int|false, `getenv` →
        // string|false) is emitted by EmitLlvm as the NaN-boxed builtin
        // even when a same-named stdlib function is in scope (emitBuiltin
        // wins in emitCall). Type it as the builtin (cell) FIRST so the
        // stdlib sig's plain `: int` / `: string` doesn't mask the tag —
        // otherwise `strpos(...) > 0` compares raw NaN-boxed bits and a
        // `=== false` miss-check never fires. Same for a cell-ARRAY builtin
        // (`array_keys` → vec[cell]): the codegen result carries per-element
        // NaN tags the stdlib sig's plain `array` erases (→ keys render as
        // raw int). Other builtins agree with their stdlib sig, so the
        // user-sig path below still wins for them.
        $bt = $this->builtinReturnType($callee, $node->args);
        if ($bt !== null && ($bt->kind === Type::KIND_CELL
            || ($bt->kind === Type::KIND_ARRAY && $bt->element !== null
                && $bt->element->kind === Type::KIND_CELL))) {
            $node->type = $bt;
            return $node->type;
        }
        // A `mixed` stdlib twin says nothing about what the builtin emits: `array_first($cases)`
        // answers the enum ORDINAL its builtin types, not a cell.
        if (isset($this->sigs[$callee]) && !($bt !== null && $this->sigs[$callee]->kind === Type::KIND_CELL)) {
            $node->type = $this->sigs[$callee];
            return $node->type;
        }
        if ($bt !== null) { $node->type = $bt; }
        return $node->type;
    }

    /**
     * `array_unshift($local, $v)` teaches `$local` its element type, exactly as
     * `$local[] = $v` does ({@see InferNodes::inferStoreElement}'s vec arm).
     *
     * A codegen builtin has NO SIGNATURE, so none of the by-ref machinery that
     * covers `array_push` / `array_splice` (php bodies whose `&$arr` parameter
     * the call-site scans read) can see this one. Left out, `$f = [];
     * array_unshift($f, "a");` kept `$f` a `vec[unknown]` — the READ side
     * decodes an unknown element as a tagged cell while the emitter stored the
     * string raw, so `implode` printed `2.15E-314`. push, append and splice all
     * printed `x`; unshift alone was wrong, which is what pointed at the
     * missing signature rather than at the parked element-repr gap.
     */
    private function inferUnshiftElem(Call $node): void
    {
        $n = $node->function;
        $bs = \strrpos($n, '\\');
        if ($bs !== false) { $n = \substr($n, $bs + 1); }
        if ($n !== 'array_unshift' || \count($node->args) < 2) { return; }
        $arr = $node->args[0];
        if ($arr->kind !== Node::KIND_LOAD_LOCAL) { return; }
        $at = $this->localTypes[$arr->name] ?? $arr->type;
        // A vec, or a still-unknown local. An ASSOC is left alone: unshift
        // renumbers its int keys and says nothing about the key channel.
        if (!$at->isVec() && $at->kind !== Type::KIND_UNKNOWN) { return; }
        $elem = $at->element ?? null;
        $i = 1;
        while ($i < \count($node->args)) {
            $a = $node->args[$i];
            // `...$pack` contributes its ELEMENT type, not the pack.
            $vt = $a->kind === Node::KIND_SPREAD
                ? ($a->type->element ?? Type::cell())
                : $a->type;
            $elem = $this->arrayElemMerge($elem, $vt);
            $i = $i + 1;
        }
        $this->localTypes[$arr->name] = Type::vec(
            isset($this->cellElemLocals[$arr->name]) ? Type::cell() : $elem
        );
    }

    /**
     * Return type of a recognised builtin (see EmitLlvm::emitBuiltin),
     * or null for an unknown / user function. Keeps echo + coercion
     * formatting correct (int → %lld, float → %g, string → %s).
     *
     * @param Node[] $args
     */
    private function builtinReturnType(string $name, array $args): ?Type
    {
        $n = \strtolower($name);
        // A leading slash denotes PHP's explicit global-namespace spelling.
        // Any other namespace segment denotes a distinct user function, not a
        // global builtin with the same short name. Keep this decision identical
        // to EmitLlvmBuiltins::emitBuiltin so the ABI sees the inferred type.
        if (\str_contains($n, '\\')) {
            $separator = \strrpos($n, '\\');
            if ($separator !== 0) { return null; }
            $n = \substr($n, 1);
        }
        // CLI / stdio primitives: the `__mir_std*` BUILTINS load libc's FILE*
        // globals and a raw argv entry is a char* — both obj<Ffi\Ptr>; the
        // captured argc is a plain int. NOTE the STDIN/STDOUT/STDERR CONSTANTS
        // are no longer these: LowerPrelude lowers them to
        // `__mc_std_res(N, __mir_std*())`, an obj<Resource> wrapping the FILE*
        // handed in here — the f* family is typed \Resource and would reject a
        // bare Ptr.
        if ($n === '__mir_stdin' || $n === '__mir_stdout'
            || $n === '__mir_stderr' || $n === '__mir_argv_at'
            || $n === '__mir_env_at' || $n === 'ptr_offset'
            || $n === 'int_to_ptr'
            // fn_to_ptr: the address of a compiled PHP function, handed to a C
            // library as a callback ({@see EmitLlvmBuiltins::biFnToPtr}).
            || $n === 'fn_to_ptr') {
            return Type::obj('Ffi\\Ptr');
        }
        if ($n === '__mir_argc' || $n === '__mir_env_count'
            || $n === '__mir_clock_ns' || $n === '__mc_errno'
            || $n === '__mc_pool_start') { return Type::int_(); }
        if ($n === '__mir_to_cell') { return Type::cell(); }
        // Never actually returns — it throws php's `Undefined constant` Error.
        // Typed CELL so whatever position the constant stood in accepts it: the
        // value is unreachable, but the type has to be one every consumer takes.
        if ($n === '__mir_throw_error' || $n === '__mir_throw_type_error' || $n === '__mir_throw_argcount_error') { return Type::cell(); }
        // `print` always yields int 1 in PHP — that is what makes it usable in
        // `$c and print "x"` and `$ok = print "y"`.
        if ($n === 'print') { return Type::int_(); }
        // Output-buffer primitives ({@see EmitLlvmBuiltins::biOb}). peek/take
        // answer an OWNED string — peek retained it, take moved it — so both
        // must type `string`, or the result is flavoured obj and released as one.
        if ($n === '__mir_ob_peek' || $n === '__mir_ob_take') { return Type::string_(); }
        if ($n === '__mir_ob_push' || $n === '__mir_ob_pop'
            || $n === '__mir_ob_level' || $n === '__mir_ob_len') { return Type::int_(); }
        if ($n === '__mir_ob_clean' || $n === '__mir_ob_inuse'
            || $n === '__mir_ob_implicit' || $n === '__mir_ob_incb'
            || $n === '__mir_out_write_str'
            || $n === 'flush') { return Type::void(); }
        // The string behind an erased carrier ({@see EmitLlvmBuiltins::biUntagStr}).
        if ($n === '__mir_untag_str') { return Type::string_(); }
        // The bag holds NaN-boxed values under string keys — the same shape a
        // `(array)` cast of a bag-only object used to answer.
        if ($n === '__mir_obj_bag') { return Type::assoc(Type::string_(), Type::cell()); }
        // Fiber switch intrinsics: fctx/stack handles are raw addresses carried
        // as ints; current-fiber is a \Fiber obj (0 = none); the setters are void.
        if ($n === '__mir_fiber_make' || $n === '__mir_fiber_jump'
            || $n === '__mir_fiber_stack_alloc' || $n === '__mir_fiber_ctx_new'
            || $n === '__mir_fiber_main_ctx') { return Type::int_(); }
        if ($n === '__mir_fiber_current') { return Type::obj('Fiber'); }
        if ($n === '__mir_fiber_has_current') { return Type::bool_(); }
        if ($n === '__mir_fiber_set_current' || $n === '__mir_fiber_stack_free'
            || $n === '__mir_fiber_ctx_save' || $n === '__mir_fiber_ctx_load'
            || $n === '__mir_fiber_ctx_free' || $n === '__mir_fiber_guard_set'
            || $n === '__mir_fiber_guard_install') { return Type::void(); }
        if ($n === '__mir_object_class_id') { return Type::int_(); }
        if ($n === '__mir_prop_inited') { return Type::bool_(); }
        if ($n === '__mir_init_map_ptr' || $n === '__mir_init_map_words') { return Type::int_(); }
        if ($n === '__mir_enum_name') { return Type::string_(); }
        // Reflection Tier-2: an rmeta HANDLE is a raw address carried as an int
        // (the Ffi\Ptr::$address idiom), never an obj — nothing may retain,
        // release or drop it. 0 means "no metadata".
        if ($n === '__mc_refl_of' || $n === '__mc_refl_find'
            || $n === '__mc_refl_cap' || $n === '__mc_refl_slot'
            || $n === '__mc_refl_member' || $n === '__mc_refl_parent'
            || $n === '__mc_refl_flags'
            || $n === '__mc_refl_tramp' || $n === '__mc_refl_ctor'
            || $n === '__mc_refl_mrow' || $n === '__mc_refl_row_nparams'
            || $n === '__mc_refl_row_params' || $n === '__mc_refl_row_arity'
            || $n === '__mc_refl_prow' || $n === '__mc_refl_prop_getter'
            || $n === '__mc_refl_prop_setter'
            || $n === '__mc_refl_row_at' || $n === '__mc_refl_nconsts' || $n === '__mc_refl_consts_base' || $n === '__mc_refl_nprops' || $n === '__mc_refl_props_base'
            || $n === '__mc_refl_nmethods' || $n === '__mc_refl_methods_base'
            || $n === '__mc_refl_class_nattrs' || $n === '__mc_refl_class_attrs'
            || $n === '__mc_refl_row_nattrs' || $n === '__mc_refl_row_attrs'
            || $n === '__mc_refl_row_flags'
            || $n === '__mc_refl_attr_args' || $n === '__mc_refl_attr_new'
            || $n === '__mc_refl_attr_target' || $n === '__mc_refl_attr_repeated'
            || $n === '__mc_refl_consts_fn' || $n === '__mc_refl_ifaces_fn' || $n === '__mc_refl_file_fn' || $n === '__mc_refl_doc_fn'
            || $n === '__mc_refl_fn_find' || $n === '__mc_refl_clo_find' || $n === '__mc_refl_row_tramp'
            || $n === '__mc_refl_param_flags'
            || $n === '__mc_refl_row_caps' || $n === '__mc_refl_caps_count' || $n === '__mc_refl_caps_kind'
            || $n === '__mc_refl_param_nattrs' || $n === '__mc_refl_param_attrs'
            || $n === '__mc_refl_param_deffn') { return Type::int_(); }
        if ($n === '__mc_refl_name'
            || $n === '__mc_refl_param_name' || $n === '__mc_refl_param_type'
            || $n === '__mc_refl_row_name' || $n === '__mc_refl_attr_name' || $n === '__mc_refl_caps_name'
            || $n === '__mc_refl_attr_err'
            || $n === '__mc_refl_row_rettype' || $n === '__mc_refl_row_declclass'
            || $n === '__mc_refl_prow_type') { return Type::string_(); }
        // The boxed result of an indirect trampoline call — a mixed cell the
        // prelude's ReflectionMethod::invoke / newInstance hand back to the user.
        if ($n === '__mc_refl_invoke' || $n === '__mc_refl_call1'
            || $n === '__mc_refl_call0' || $n === '__mc_refl_clo_this' || $n === '__mc_refl_clo_cap') { return Type::cell(); }
        if ($n === '__mc_clo_view') { return Type::string_(); }
        if ($n === '__mc_refl_prop_set') { return Type::void(); }
        // the native json decoder's builtins (Compile\Native\JsonRuntime)
        if ($n === '__mc_json_dec') { return Type::cell(); }
        if ($n === '__mc_json_dec_ok') { return Type::int_(); }
        // ptr_to_int: a Ptr's raw address (the mirror of int_to_ptr above).
        if ($n === 'ptr_to_int') { return Type::int_(); }
        // str_bytes: the raw address of a headered string's DATA bytes (i.e. the
        // same pointer C sees when a `string` is passed through an FFI `char *`
        // parameter). Used to poke an iovec.iov_base for a writev syscall
        // without materialising a Ptr handle. Returns i64.
        if ($n === 'str_bytes' || $n === 'manticore_raw_str_bytes') { return Type::int_(); }
        // the raw tagged-word box: a cell (a value word, an inline int or a counted BIGINT)
        if ($n === 'manticore_box_int') { return Type::cell(); }

        if ($n === 'strlen' || $n === 'count' || $n === 'sizeof'
            || $n === 'ord' || $n === '__mc_str_cmp_bytes' || $n === '__mc_mb_ascii_run' || $n === 'intval' || $n === 'intdiv'
            || $n === 'printf' || $n === 'spl_object_id' || $n === '__mc_obj_addr' || $n === '__mc_array_id' || $n === 'gc_collect_cycles' || $n === '__mc_gc_roots'
            || $n === 'strcspn' || $n === '__mc_crc32b'
            || $n === '__mc_b64_ok' || $n === '__mc_hex_ok'
            || $n === '__float_bits' || $n === '__ryu_msp'
            || $n === 'peek_i64' || $n === 'peek_i32' || $n === 'peek_i16'
            || $n === 'peek_i8' || $n === 'manticore_tag' || $n === 'manticore_unbox_int'
            || $n === 'peek_u32' || $n === 'peek_u16' || $n === 'peek_u8'
            || $n === 'poke_i64' || $n === 'poke_i32' || $n === 'poke_i16'
            || $n === 'poke_i8' || $n === 'poke_f64' || $n === '__unsafe_utf8_flags' || $n === '__unsafe_utf8_mark'
            || $n === 'array_unshift' || $n === '__str_byte_at') {
            return Type::int_();
        }
        if ($n === '__ugt' || $n === '__unsafe_checked' || $n === '__native_backend') { return Type::bool_(); }
        if ($n === 'min' || $n === 'max') {
            // Mirrors {@see EmitLlvmBuiltins::biMinMax}: one argument is the
            // array form (an erased element); all ints / all floats / all
            // strings compare inline and keep that type; anything else is
            // php's comparison in the stdlib, whose winner is any operand.
            if (\count($args) === 1) { return Type::cell(); }
            $allStr = true;
            $allFloat = true;
            $allInt = true;
            foreach ($args as $a) {
                $k = $a->type->kind;
                if ($k !== Type::KIND_STRING) { $allStr = false; }
                if ($k !== Type::KIND_FLOAT) { $allFloat = false; }
                if ($k !== Type::KIND_INT) { $allInt = false; }
            }
            if ($allInt) { return Type::int_(); }
            if ($allFloat) { return Type::float_(); }
            if ($allStr) { return Type::string_(); }
            return Type::cell();
        }
        // pow / `**`: php answers an int for int operands only when the exponent
        // is non-negative (`2 ** -1` is 0.5). A constant exponent decides it
        // here; any other int exponent is decided at run time, so int|float.
        if ($n === 'pow') {
            $bothInt = \count($args) === 2
                && $args[0]->type->kind === Type::KIND_INT
                && $args[1]->type->kind === Type::KIND_INT;
            if (!$bothInt) {
                $ka = $args[0]->type->kind ?? '';
                $kb = $args[1]->type->kind ?? '';
                $cellPow = $ka !== Type::KIND_FLOAT && $kb !== Type::KIND_FLOAT
                    && ($ka === Type::KIND_CELL || $ka === Type::KIND_INT || $ka === Type::KIND_STRING)
                    && ($kb === Type::KIND_CELL || $kb === Type::KIND_INT || $kb === Type::KIND_STRING);
                return $cellPow ? Type::numericCell() : Type::float_();
            }
            if (!\Compile\Mir\IntConst::isConstInt($args[1])) { return Type::numericCell(); }
            return \Compile\Mir\IntConst::valueOf($args[1]) >= 0 ? Type::int_() : Type::float_();
        }
        // is_* type predicates return bool — echo prints "1"/"" (not "0"),
        // var_dump renders bool(...). Without this they type unknown → render
        // as int.
        if ($n === 'is_null' || $n === 'is_int' || $n === 'is_integer'
            || $n === 'is_long' || $n === 'is_string' || $n === 'is_float'
            || $n === 'is_double' || $n === 'is_bool' || $n === 'is_array'
            || $n === 'is_object' || $n === 'is_callable' || $n === 'is_numeric') {
            return Type::bool_();
        }
        if ($n === 'get_class') { return Type::string_(); }
        // Reflection Tier-1: existence/relationship queries fold to bool;
        // get_parent_class is string|false (cell); get_class_methods a
        // vec[cell] of name strings (mirrors array_keys).
        if ($n === 'class_alias') { return Type::bool_(); }
        if ($n === 'class_exists' || $n === 'enum_exists'
            || $n === 'interface_exists' || $n === 'trait_exists'
            || $n === 'method_exists' || $n === 'property_exists'
            || $n === 'is_a' || $n === 'is_subclass_of') {
            return Type::bool_();
        }
        if ($n === 'get_parent_class') { return Type::cell(); }
        if ($n === 'get_class_methods') { return Type::vec(Type::cell()); }
        // array_keys → a fresh PACKED list of NaN-boxed keys (codegen builtin
        // {@see EmitLlvmBuiltins::biArrayKeys}); uniform cell elements work for
        // both a plain and a cell/`mixed` source.
        if ($n === 'array_keys') { return Type::vec(Type::cell()); }
        // debug_backtrace → a list of PHP-shaped frame assocs
        // ({file,line,function[,class,type]}, mixed values — `line` is an int),
        // built by the prelude `__mir_bt_frames` (codegen builtin
        // {@see EmitLlvmBuiltins::biDebugBacktrace}). Cell values match the frame
        // assoc's mixed int/string layout.
        if ($n === 'debug_backtrace') { return Type::vec(Type::assoc(Type::string_(), Type::cell())); }
        // The internal-pointer family (codegen builtin
        // {@see EmitLlvmBuiltins::biArrayCursor}). Every one yields a tagged
        // cell: the element value, or `false` past the end — and `key` the
        // int|string key or null. Only the 1-arg array forms are builtins.
        if (($n === 'current' || $n === 'pos' || $n === 'key' || $n === 'next'
            || $n === 'prev' || $n === 'reset' || $n === 'end')
            && \count($args) === 1) {
            return Type::cell();
        }
        // array_first/array_last (8.5) + array_key_first/array_key_last — the
        // first/last value or key as a tagged cell, null on empty (codegen
        // builtin {@see EmitLlvmBuiltins::biArrayEndpoint}). A cell result lets
        // the key variants carry the full int|string|null union.
        if ($n === 'array_is_list' && \count($args) === 1) { return Type::bool_(); }
        if ($n === '__mc_array_has_refs' && \count($args) === 1) { return Type::bool_(); }
        if ($n === '__mc_array_reindex' && \count($args) === 1) { return Type::void(); }
        // List bulk-copy builtins (prelude/array_fns.php): in place on their first
        // argument.
        if ($n === '__mc_str_keys_into') { return Type::bool_(); }
        if (($n === '__mc_list_range_into' && \count($args) === 5) || ($n === '__mc_list_cat_into' && \count($args) === 2)) { return Type::void(); }
        if ($n === 'range' && InlineClosures::rangeIntShape($args)) { return Type::vec(Type::int_()); }
        if ($n === '__mc_sort_native' && \count($args) === 1) { return Type::bool_(); }
        if ($n === '__mc_search' && \count($args) === 2) { return Type::cell(); }
        if ($n === '__mc_sort_assoc' && \count($args) === 3) { return Type::bool_(); }
        if ($n === '__mc_int_seq' && \count($args) === 3) { return Type::vec(Type::int_()); }
        if (($n === '__mc_fast_cat' || $n === '__mc_fast_list') && \count($args) === 1) { return Type::bool_(); }
        // prelude/weak.php: arm the free-path death hook; an address back to
        // the object it names, retained and boxed.
        if ($n === '__mc_weak_arm' && $args === []) { return Type::void(); }
        if ($n === '__mc_json_ser' && \count($args) === 1) { return Type::cell(); }
        if (\strncmp($n, '__mc_nbuf_', 10) === 0) {
            $nbufSig = \Compile\Mir\RuntimeLibrary::nbufSig(\substr($n, 10));
            if (\strlen($nbufSig) === \count($args) + 1) {
                $nbufRet = $nbufSig[\count($args)];
                if ($nbufRet === 'v') { return Type::void(); }
                if ($nbufRet === 'f') { return Type::float_(); }
                if ($nbufRet === 'c') { return Type::cell(); }
                return Type::int_();
            }
        }
        if (\strncmp($n, '__mc_hmap_', 10) === 0) {
            $hmapSig = \Compile\Mir\RuntimeLibrary::hmapSig(\substr($n, 10));
            if (\strlen($hmapSig) === \count($args) + 1) {
                $hmapRet = $hmapSig[\count($args)];
                if ($hmapRet === 'v') { return Type::void(); }
                if ($hmapRet === 'c') { return Type::cell(); }
                return Type::int_();
            }
        }
        if ($n === '__mc_obj_from_addr' && \count($args) === 1) { return Type::cell(); }
        if (($n === 'array_first' || $n === 'array_last'
            || $n === 'array_key_first' || $n === 'array_key_last')
            && \count($args) === 1) {
            // A homogeneous ENUM-case array: return the enum type (not a cell) so
            // `array_first($cases)->name` dispatches through emitEnumProp — an
            // enum case is an ordinal, not a boxable object cell.
            if ($n === 'array_first' || $n === 'array_last') {
                $at = $args[0]->type;
                $el = ($at->isVec() || $at->isAssoc()) ? $at->element : null;
                if ($el !== null && $el->kind === Type::KIND_OBJ
                    && $el->class !== null && isset($this->enums[$el->class])) {
                    return $el;
                }
            }
            return Type::cell();
        }
        // explode → a fresh vec of string segments (codegen builtin
        // {@see EmitLlvmBuiltins::biExplode}); the string element keeps implode /
        // foreach on the fast (non-cell) path.
        if ($n === 'explode') { return Type::vec(Type::string_()); }
        // array_values is a codegen builtin ({@see EmitLlvmBuiltins::biArrayValues})
        // for a CELL/`mixed` source OR a typed array with a concrete element
        // kind → vec[cell]. An unknown-element source falls through to the
        // stdlib; mirror the dispatch's gate so the types agree.
        if ($n === 'array_values' && \count($args) >= 1) {
            $at = $args[0]->type;
            if ($at->kind === Type::KIND_CELL) { return Type::vec(Type::cell()); }
            if ($at->kind === Type::KIND_ARRAY && $at->element !== null) {
                $ek = $at->element->kind;
                if ($ek === Type::KIND_INT || $ek === Type::KIND_STRING
                    || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL
                    || $ek === Type::KIND_OBJ || $ek === Type::KIND_CELL) {
                    return Type::vec(Type::cell());
                }
            }
        }
        // array_pop/array_shift yield the vec's element type so the
        // popped value echoes / flavours correctly.
        if ($n === 'array_pop' || $n === 'array_shift') {
            if (\count($args) >= 1 && $args[0]->type->element !== null) {
                // An int/float/bool slot has no NULL: an empty array answers php's NULL
                // only as a self-describing cell ({@see EmitLlvmBuiltins::takeSymbol}).
                $ek = $args[0]->type->element->kind;
                // An erased element (`[]`, a bare `array`) is taken by the `_cell` variant too
                // ({@see EmitLlvmBuiltins::takeSymbol}): the node says so.
                if ($ek === Type::KIND_INT || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL || $ek === Type::KIND_UNKNOWN) {
                    return Type::cell();
                }
                if ($ek === Type::KIND_ARRAY && \Manticore\CompileArgs::$backend === 'native') {
                    // natively `[]` is the null buffer, so an array slot has no NULL either: the empty pop is a cell
                    return Type::cell();
                }
                return $args[0]->type->element;
            }
            // A CELL container (a `mixed` slot holding an array, e.g.
            // `$_SERVER['argv']`) has no static element, but its slots DO carry
            // NaN-boxed cells — so the popped value is a cell, not a raw i64.
            // Left unknown it read back as the tagged word's integer value.
            // An erased (bare `array`) container answers through the same `_cell` take.
            if (\count($args) >= 1 && ($args[0]->type->kind === Type::KIND_CELL || $args[0]->type->kind === Type::KIND_UNKNOWN)) {
                return Type::cell();
            }
            return null;
        }
        // strpos is `int|false` — a tagged cell (Zend-faithful miss).
        if ($n === 'strpos' || $n === 'stripos') {
            return Type::cell();
        }
        // getenv is `string|false` — a tagged cell. With NO argument it is php's
        // whole environment instead ({@see EmitLlvmBuiltins::biGetenv}).
        if ($n === 'getenv') {
            return \count($args) === 0
                ? Type::assoc(Type::string_(), Type::string_())
                : Type::cell();
        }
        if ($n === 'putenv') {
            return Type::bool_();
        }
        if ($n === '__mir_fn_exists' || $n === 'gc_enabled') {
            return Type::bool_();
        }
        // `require`/`include` evaluates to whatever the target file returned —
        // an array, a closure, a scalar, or php's int(1) when it returned
        // nothing. Nothing static covers that, so it stays self-describing.
        if ($n === '__mc_require_value') {
            return Type::cell();
        }
        // Math: floor/ceil/round/sqrt/fmod all return float in PHP (e.g.
        // floor(4.5) === 4.0). Emitted as LLVM intrinsics — no libm link.
        if ($n === 'floatval' || $n === 'floor' || $n === 'ceil'
            || $n === 'round' || $n === 'sqrt' || $n === 'fmod'
            || $n === 'sin' || $n === 'cos' || $n === 'tan'
            || $n === 'asin' || $n === 'acos' || $n === 'atan' || $n === 'atan2'
            || $n === 'sinh' || $n === 'cosh' || $n === 'tanh'
            || $n === 'log1p' || $n === 'expm1' || $n === 'asinh' || $n === 'acosh' || $n === 'atanh'
            || $n === 'exp' || $n === 'log' || $n === 'log10'
            || $n === 'hypot' || $n === 'pi' || $n === 'deg2rad' || $n === 'rad2deg'
            || $n === 'peek_f64') {
            return Type::float_();
        }
        if ($n === 'chr' || $n === 'dechex' || $n === 'substr'
            || $n === 'str_repeat' || $n === 'strtolower' || $n === 'strtoupper'
            || $n === 'sprintf' || $n === 'implode' || $n === 'join'
            || $n === '__mc_fmt_int' || $n === '__mc_fmt_float' || $n === '__mc_fmt_str'
            || $n === 'addslashes' || $n === 'strrev' || $n === 'var_export' || $n === '__mc_json_escape' || $n === '__mc_json_walk'
            || $n === '__mc_b64_enc' || $n === '__mc_b64_dec' || $n === '__mc_bin2hex' || $n === '__mc_hex2bin'
            || $n === '__mir_str_replace_one' || $n === '__mc_url_encode' || $n === '__mc_url_decode' || $n === '__mc_str_ireplace_one'
            || $n === 'str_from_buffer' || $n === 'cstr_to_str' || $n === '__unsafe_str_alloc'
            || $n === 'gettype' || $n === 'get_debug_type'
            || $n === '__mir_float_repr') {
            return Type::string_();
        }
        if ($n === 'get_object_vars') {
            return Type::assoc(Type::string_(), Type::cell());
        }
        if ($n === '__mc_int_div') {
            // int / int: int when exact, else float — the stdlib signature erases \`int|float\` to a plain cell
            return Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT);
        }
        if ($n === 'abs') {
            // abs preserves the argument's numeric type.
            if (\count($args) === 1 && $args[0]->type->kind === Type::KIND_FLOAT) {
                return Type::float_();
            }
            // A CELL (a `?float`/`float|false` value) keeps its int-or-float
            // nature at runtime — biAbs dispatches by tag and re-boxes, so the
            // result is a numeric cell, not a bare int.
            if (\count($args) === 1 && $args[0]->type->isNumUnion()) {
                // an int|float stays one (abs(PHP_INT_MIN) is a float); the backends keep it unboxed
                return Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT);
            }
            if (\count($args) === 1 && $args[0]->type->kind === Type::KIND_CELL) {
                return Type::numericCell();
            }
            return Type::int_();
        }
        // print_r's mode is its second argument, php's: the echo form yields
        // `true`, the return form the rendered text. A runtime flag picks at
        // runtime, so the value is self-describing. {@see Node::literalBool} is
        // the SAME predicate {@see EmitLlvmBuiltins::biPrintR} emits from —
        // typing `string` while the emitter prints would flavour the `i64 1` an
        // owned string and release it.
        if ($n === 'print_r') {
            if (!isset($args[1])) { return Type::bool_(); }
            $want = Node::literalBool($args[1]);
            if ($want === null) { return Type::cell(); }
            return $want ? Type::string_() : Type::bool_();
        }
        return null;
    }

    private function inferClosure(Closure_ $node): Type
    {
        foreach ($node->captures as $c) { $this->inferNode($c); }
        // Record the node so the second pass can type the closure body's
        // capture locals from these (now inferred) capture values. Just an
        // object-handle store (like fnByName) — no snapshot, no Type[] map.
        $this->closureNodeByName['__closure_' . (string)$node->id] = $node;
        $this->sawClosures = true;
        return $node->type;
    }

    private function inferInvoke(Invoke_ $node): Type
    {
        $ct = $this->inferNode($node->callee);
        foreach ($node->args as $a) { $this->inferNode($a); }
        // `$o->$m(args)` parses as Invoke(DynProp) — a DYNAMIC METHOD call, not a
        // property-then-invoke. Type it as a cell (the emitter dispatches on the
        // runtime method name and boxes each arm's result), so echo / var_dump /
        // string reads see the tagged value instead of a raw pointer.
        if ($node->callee instanceof DynProp_) {
            $node->type = Type::cell();
            return $node->type;
        }
        // A string-typed callee names a free function at runtime; the emitter
        // dispatches on the name and boxes each arm's result, so the invoke is a
        // cell (echo / var_dump read the tag instead of a raw pointer).
        if ($ct->kind === Type::KIND_STRING) {
            $node->type = Type::cell();
            return $node->type;
        }
        // An ERASED callee — a `mixed`/`callable` param, an element out of a
        // vec[cell], a static-prop slot. {@see EmitLlvmCalls::emitErasedInvoke}
        // branches on the runtime tag and BOTH arms leave a tagged cell, so the
        // invoke is a cell. Typing it `unknown` (the old fall-through) meant a
        // `: string` caller returned the tagged word raw and the reader took the
        // length header off the tag bits.
        //
        // The same shape reaches here as a closure parked in an untyped slot —
        // `\Runtime\AsyncHook::readable()` is the canonical one. It says nothing
        // about its return type, but the uniform closure ABI BOXES whatever the
        // callee returns, so leaving the invoke untyped made every caller read a
        // tagged word RAW: `$h = Hook::get(); $b = $h(…);` var_dumped a bool as
        // int(-3940649673949183), `$b === true` was false, and an array/object
        // return failed is_array()/is_object(). Type it by its actual repr.
        // ⚠ An OBJECT return still rides RAW (the ABI note in {@see
        // EmitLlvm::isCellBoxableArg}), so `is_object()`/`get_debug_type()` on the
        // result of an untyped callable that returns an object still lie. Property
        // and method access work — the cell path masks the low 48 bits, which is
        // identity for a real heap pointer. Boxing objects at the closure return
        // would have to be matched by an unmask in every typed callee path.
        // `$c::$m()` and `[$c, $m]()`: an array callable takes the same erased invoke, and left
        // `unknown` its +1 had no owner: every Carbon::now() through DateFactory::__call stayed alive.
        // (so is a union of closures, `match ($sort) { 'name' => static fn …, 'path' => static fn … }`: which one is a
        // run-time fact, and the uniform ABI hands back a tagged cell)
        if ($ct->kind === Type::KIND_CELL || $ct->kind === Type::KIND_UNKNOWN || $ct->isArray() || $ct->kind === Type::KIND_UNION) {
            $node->type = Type::cell();
            return $node->type;
        }
        // callee type obj<__closure_N> → that fn's return type.
        if ($ct->class !== null && isset($this->sigs[$ct->class])) {
            $node->type = $this->sigs[$ct->class];
        } elseif ($ct->kind === Type::KIND_OBJ && $ct->class === 'Closure') {
            // Narrowed by `instanceof Closure`: which closure is unknown, and the
            // uniform ABI hands back a tagged cell.
            $node->type = Type::cell();
        } elseif ($ct->kind === Type::KIND_CLOSURE) {
            // A `callable(int): string` states its return type, so the invoke can
            // be typed concretely — the value still ARRIVES as a tagged cell under
            // the uniform closure ABI, and the emitter unboxes it to this type.
            //
            // A bare `callable` (an array_map / usort `$cb` param) says nothing:
            // the concrete closure isn't known, so the result stays a cell and the
            // caller reads it by tag.
            $node->type = $ct->closureReturn() ?? Type::cell();
        }
        // An invokable object (`$obj(...)` on a class with __invoke) → its
        // __invoke return type (the reroute happens in EmitLlvm).
        if ($ct->kind === Type::KIND_OBJ && $ct->class !== null
            && isset($this->classes[$ct->class])
            && $this->classDefinesMagic($ct->class, '__invoke')) {
            $rt = $this->magicReturnType($ct->class, '__invoke');
            $node->type = $rt ?? Type::cell();
        }
        return $node->type;
    }

    /** Whether `$cls` or an ancestor declares magic method `$m` (e.g. '__get'). */
    private function classDefinesMagic(string $cls, string $m): bool
    {
        $c = $cls;
        while ($c !== '' && isset($this->classes[$c])) {
            if (isset($this->classes[$c]->methodNames[$m])) { return true; }
            $c = $this->classes[$c]->parent;
        }
        return false;
    }

    /** Resolved return type of magic method `$m` on `$cls`/ancestor, or null. */
    private function magicReturnType(string $cls, string $m): ?Type
    {
        $c = $cls;
        while ($c !== '' && isset($this->classes[$c])) {
            $key = $c . '__' . $m;
            if (isset($this->sigs[$key])) { return $this->sigs[$key]; }
            $c = $this->classes[$c]->parent;
        }
        return null;
    }

    /** Return type of a concrete implementation of `$base::$method` (in `$base`
     *  itself, a subclass, or an interface implementer), or null. Types a call
     *  whose static class declares the method without a body — an abstract
     *  method or an interface. */
    private function concreteOverrideSig(string $base, string $method): ?Type
    {
        if ($this->overrideCandsAt !== \count($this->sigs)) {
            $this->overrideCands = [];
            $this->overrideCandsAt = \count($this->sigs);
        }
        if (!isset($this->overrideCands[$method])) {
            $cands = [];
            foreach ($this->classes as $cd) {
                if (isset($this->sigs[$cd->name . '__' . $method])) { $cands[] = $cd->name; }
            }
            $this->overrideCands[$method] = $cands;
        }
        foreach ($this->overrideCands[$method] as $cn) {
            if ($cn === $base || $this->classImplementsT($cn, $base)) {
                return $this->sigs[$cn . '__' . $method];
            }
        }
        return null;
    }

    /**
     * The concrete return type of `$cls::$method` for a receiver that bound the
     * class's `@template` parameters (`Box<Tag>` → `@return T` becomes `Tag`).
     *
     * Null when the class is not generic, the receiver carries no binding, or
     * the method's return mentions no type variable — every one of which leaves
     * the existing erased sig in place, so a program that uses no generics is
     * completely unaffected.
     */
    /** Whether a value of this type travels as a boxed (tagged) cell. */
    private function isCellBoxed(Type $t): bool
    {
        return $t->kind === Type::KIND_CELL;
    }

    /**
     * The concrete return type of `$method` for a receiver that bound its class's
     * `@template` parameters (`Box<Tag>` → `@return T` becomes `Tag`).
     *
     * Climbs the inheritance chain: the generic method is often declared on a
     * generic BASE (`/** @extends Base<T> *\/ class Bag extends Base {}`), while
     * the receiver binds BAG's parameters. Each `@extends` re-maps the arguments
     * on the way up, so `Bag<float>` reaches `Base` as `Base<float>`.
     *
     * Null when nothing along the chain is generic — which leaves the erased
     * signature in place, so a program using no generics is untouched.
     */
    private function genericReturnType(string $cls, string $method, Type $recv): ?Type
    {
        $decl = $recv->class ?? '';
        $args = $recv->typeArgs;
        // No `<…>` at the use site: fall back to `@template T = int` defaults, so a
        // plain `Box` still types as the author said it should rather than erasing.
        if ($args === [] && isset($this->classes[$decl])) {
            $args = $this->defaultTypeArgs($this->classes[$decl]);
        }
        // A class with no parameters of its own can still bind its parent's
        // (`/** @extends SplFixedArray<Token> */ class Tokens extends SplFixedArray`):
        // the walk below translates them, so only a class with neither is a dead end.
        if ($args === [] && !(isset($this->classes[$decl]) && $this->classes[$decl]->parentTypeArgs !== [])) { return null; }
        $seen = [];
        while ($decl !== '' && isset($this->classes[$decl]) && !isset($seen[$decl])) {
            $seen[$decl] = true;
            $cd = $this->classes[$decl];
            $bindings = $this->bindTypeParams($cd->typeParams, $args);
            if (isset($cd->genericReturns[$method])) {
                if ($bindings === []) { return null; }
                $g = $cd->genericReturns[$method];
                // An unbound leftover stays erased rather than leaking a typevar
                // into codegen, which knows nothing about KIND_TYPEVAR.
                return $g->substitute($bindings)->eraseTypeVars();
            }
            // Declared further up. Translate our arguments into the parent's.
            if ($cd->parent === '' || $cd->parentTypeArgs === []) { return null; }
            $next = [];
            foreach ($cd->parentTypeArgs as $pa) { $next[] = $pa->substitute($bindings); }
            $decl = $cd->parent;
            $args = $next;
        }
        return null;
    }

    /**
     * A generic class's `@template T = X` defaults, in parameter order. Empty
     * unless EVERY parameter has one — a partial default list cannot be matched
     * positionally against the parameters.
     *
     * @return Type[]
     */
    private function defaultTypeArgs(\Compile\Mir\ClassDef $cd): array
    {
        if ($cd->typeParams === []) { return []; }
        $out = [];
        foreach ($cd->typeParams as $p) {
            if (!isset($cd->typeParamDefaults[$p])) { return []; }
            $out[] = $cd->typeParamDefaults[$p];
        }
        return $out;
    }

    /**
     * Bind a class's type parameters to a use site's arguments, positionally.
     *
     * @param string[] $params
     * @param Type[]   $args
     * @return array<string, Type>
     */
    private function bindTypeParams(array $params, array $args): array
    {
        $out = [];
        $i = 0;
        $n = \count($args);
        foreach ($params as $p) {
            if ($i >= $n) { break; }
            $out[$p] = $args[$i];
            $i = $i + 1;
        }
        return $out;
    }

    /**
     * Lowering packs a variadic only when it can name the method: by the receiver's class, or
     * by a name every declaration agrees on. Past that the receiver's class is known here, and
     * the arguments still have to become the one vec the callee reads:
     * `$em->createQueryBuilder()->select($alias)` handed ORM's `select(mixed ...)` a bare string.
     */
    private function packLateVariadic(MethodCall_ $node, string $fn): void
    {
        if (!$node->argsUnbound) { return; }
        $target = $this->fnByName[$fn] ?? null;
        if ($target === null) { return; }
        $ps = $target->params;
        $np = \count($ps);
        if ($np < 2 || $ps[0]->name !== 'this' || !$ps[$np - 1]->variadic || $ps[$np - 1]->byRef) { return; }
        $k = $np - 2;
        $argc = \count($node->args);
        if ($argc < $k) { return; }
        foreach ($node->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return; }
        }
        $els = [];
        $args = [];
        foreach ($node->args as $i => $a) {
            if ($i < $k) { $args[] = $a; } else { $els[] = new \Compile\Mir\ArrayElement_(null, $a); }
        }
        $pack = new ArrayLit($els, Type::unknown());
        $this->inferNode($pack);
        $args[] = $pack;
        $node->args = $args;
        // only now: past a non-variadic target the arguments are still as written, and an arm of another class may pack them
        $node->argsUnbound = false;
        $node->packedFixed = $k;
    }

    private function inferMethodCall(MethodCall_ $node): Type
    {
        $objType = $this->inferNode($node->object);
        foreach ($node->args as $a) {
            $this->inferNode($a);
        }
        // Routed to the origin's erased body ({@see MethodCall_::$direct}): its
        // return is what the call yields, not the reified method's.
        if ($node->direct !== '') {
            $node->type = $this->sigs[$node->direct] ?? Type::cell();
            return $node->type;
        }
        // `\Ffi\Ptr` members (isNull / offset) are inline address arithmetic, see emitPtrMember.
        if ($objType->kind === Type::KIND_OBJ && $objType->class === 'Ffi\\Ptr' && !isset($this->classes['Ffi\\Ptr'])) {
            if ($node->method === 'isNull') { $node->type = Type::bool_(); return $node->type; }
            if ($node->method === 'offset') { $node->type = $objType; return $node->type; }
        }
        // A method call on a scalar (`$cb->m()` in the object arm of an array-callable dispatch whose receiver is a class
        // string) always raises "Call to a member function m() on string": no value is produced, and a cell joins with
        // any sibling arm instead of erasing the join to `unknown`.
        $sk = $objType->kind;
        if (($sk === Type::KIND_STRING || $sk === Type::KIND_INT || $sk === Type::KIND_FLOAT || $sk === Type::KIND_BOOL) && $objType->typeDefClass() === null) {
            $node->type = Type::cell();
            return $node->type;
        }
        $mcCls = $objType->class;
        if ($mcCls !== null && $mcCls !== '') {
            $this->adoptLitParamElem($node->args, $mcCls . '__' . $node->method, 1);
        }
        // A method on a `#[TypeDef]` receiver is a plain function of the scalar —
        // no dispatch, no vtable, nothing to be virtual over (the class is final
        // and has no runtime identity). Its return type comes from the same
        // `Class__method` signature every other call reads.
        $tdRecv = $objType->typeDefClass();
        if ($tdRecv !== null && isset($this->typeDefs[$tdRecv])) {
            $sig = $this->sigs[$tdRecv . '__' . $node->method] ?? null;
            $node->type = $sig ?? Type::unknown();
            return $node->type;
        }
        // Closure methods on a closure receiver: `->bindTo()` yields a (rebound)
        // closure; `->call()` invokes it and returns a tagged cell (uniform ABI).
        $recvCls = $objType->class ?? '';
        if ($objType->kind === Type::KIND_CLOSURE || $recvCls === 'Closure' || \str_starts_with($recvCls, '__closure_')) {
            if ($node->method === 'bindTo') { $node->type = Type::closure(); return $node->type; }
            if ($node->method === 'call' || \strtolower($node->method) === '__invoke') { $node->type = Type::cell(); return $node->type; }
        }
        // Generator iterator protocol: current()/send() yield the value type
        // (the Generator's element); key() and getReturn() a cell; valid() a
        // bool. next()/rewind() are left as-is (void).
        //
        // No declared element means CELL, not unknown: `current`@16 holds a
        // shallow-boxed cell ({@see EmitLlvmGenerator::emitYield}), so a bare
        // `Generator` hint's reader must be told it is getting one. Same rule as
        // the foreach value var ({@see InferNodes::inferForeach}).
        if ($objType->isGenerator()) {
            $m = $node->method;
            if ($m === 'current' || $m === 'send' || $m === 'throw') {
                $et = $objType->element;
                if ($et === null || $et->kind === Type::KIND_UNKNOWN) { $et = Type::cell(); }
                // Null once the generator finished — which a raw int / float /
                // bool cannot carry (it read 0 / 0.0 / false); a string or an
                // object is a null pointer already.
                $ek = $et->kind;
                if ($ek === Type::KIND_INT || $ek === Type::KIND_FLOAT) { $et = Type::numericCell(); }
                if ($ek === Type::KIND_BOOL) { $et = Type::cell(); }
                $node->type = $et;
            } elseif ($m === 'key') {
                // `key`@24 is stored BOXED — a generator's keys have no single
                // static type (`yield "a" => 1` beside the auto-incrementing
                // int), which is why the yield boxes them. Typed int, `$g->key()`
                // handed back the tag bits as an integer. The foreach key var is
                // already cell ({@see InferNodes::inferForeach}); this is the
                // method form of the same channel.
                $node->type = Type::cell();
            } elseif ($m === 'valid') {
                $node->type = Type::bool_();
            } elseif ($m === 'getReturn') {
                // `retval`@48 is a tagged cell, like `key`.
                $node->type = Type::cell();
            }
            return $node->type;
        }
        // `Iterator::valid(): bool` — the interface has no ClassDef to borrow a
        // sig from, and the receiver may hold a Generator frame, which answers
        // the same raw bool.
        if ($objType->kind === Type::KIND_OBJ && $node->method === 'valid'
            && \strtolower(\ltrim($objType->class ?? '', '\\')) === 'iterator') {
            $node->type = Type::bool_();
            return $node->type;
        }
        // Resolve the method's declared return type via the class
        // table — `Class__method` was registered with that type as
        // its sig during the function pre-pass.
        if ($objType->kind === Type::KIND_OBJ && $objType->class !== null) {
            // Method overloading: an unresolved instance method on a class with
            // __call → __call's return type (the reroute happens in EmitLlvm).
            if ($this->resolveMethodClass($objType->class, $node->method) === ''
                && $this->classDefinesMagic($objType->class, '__call')) {
                $rt = $this->magicReturnType($objType->class, '__call');
                $node->type = $rt ?? Type::cell();
                return $node->type;
            }
            $cls = $this->resolveMethodClass($objType->class, $node->method);
            // The static class has no such method but a subclass answers it through
            // `__call` (`Carbon::setTimestamp()` is typed `DateTime`, and
            // `->setMicroseconds()` is Carbon's magic): the emitter dispatches on
            // the runtime class and the answer is a boxed cell, not whatever word
            // `unknown` would read.
            if ($cls === '' && $this->subclassAnswersByMagicCall($objType->class, $node->method)) {
                $node->type = Type::cell();
                return $node->type;
            }
            // Interface-typed receiver (e.g. `\Throwable $e`): the interface has
            // no ClassDef, so borrow a return signature from an IMPLEMENTING
            // class. Matching on the method NAME alone picks whichever unrelated
            // class happens to declare one first and adopts ITS return type — a
            // `get()` colliding with some other class's `get(): float` typed every
            // result as a float, so a string came out as a double's bit pattern.
            if ($cls === '') {
                $recvIface = $objType->class;
                if (\Compile\Stats::$on) {
                    \Compile\Stats::bump('inferCalls.iface_scan_sites', 1);
                    \Compile\Stats::bump('inferCalls.iface_scan_classes', \count($this->classes));
                }
                foreach ($this->declarersOf($node->method) as $cn) {
                    if ($this->classImplementsT($cn, $recvIface)) { $cls = $cn; break; }
                }
            }
            // The declarer scan above only sees classes that DECLARE the method. An
            // implementer that INHERITS it (`App extends Container implements
            // Application`) is invisible to it, and the name-only fallback below
            // then adopted an unrelated `Signals::instance(): Signals` as the
            // result type of `$app->instance(...)`. Resolve through the subtypes.
            if ($cls === '') {
                if (!$this->subtypeIndexBuilt) { $this->buildSubtypeIndex(); }
                foreach ($this->subtypesOf[$objType->class] ?? [] as $sub) {
                    $b = $this->resolveMethodClass($sub, $node->method);
                    if ($b !== '') { $cls = $b; break; }
                }
            }
            // No implementing class in this module (a cross-module interface, or
            // a built-in like \Throwable) — fall back to the old name-only match.
            if ($cls === '') {
                foreach ($this->declarersOf($node->method) as $cn) { $cls = $cn; break; }
            }
            if ($cls !== '') {
                $mangled = $cls . '__' . $node->method;
                $this->packLateVariadic($node, $mangled);
                $joined = $this->virtualReturnJoin($objType->class, $node->method);
                if ($joined !== null) {
                    $node->type = $joined;
                } elseif (isset($this->sigs[$mangled])) {
                    $node->type = $this->sigs[$mangled];
                } else {
                    // Abstract method (declared, no body → no sig of its own):
                    // adopt a concrete override's return type so the call result
                    // is typed (e.g. an abstract `: float` rendering raw bits).
                    $rt = $this->concreteOverrideSig($cls, $node->method);
                    if ($rt !== null) { $node->type = $rt; }
                }
                // Generic receiver (`Box<Tag>`): the sig above is the ERASED one
                // the shared body compiles against. Re-type the RESULT from the
                // method's un-erased `@return T` under this receiver's binding —
                // without it the call erases to unknown and `+` / `.` / echo take
                // the integer path, silently printing a pointer or a double's bits.
                // Generic receiver (`Box<float>`): the sig above is the ERASED
                // one the shared body compiles against — a boxed `cell`. Re-type
                // the RESULT from the method's un-erased `@return T` under this
                // receiver's binding, and mark it so the emitter unboxes.
                //
                // The cell alone is already CORRECT for strings/objects/ints (the
                // tag carries them), but a plain mixed cell keeps the INTEGER
                // path in arithmetic, so a `Box<float>` sum came back 0. Knowing
                // T here is what recovers the float.
                $gen = $this->genericReturnType($cls, $node->method, $objType);
                if ($gen !== null && $this->isCellBoxed($node->type)) {
                    // The value IS a cell — the shared body boxed it — and the
                    // cell already carries its tag, so strings / objects / ints
                    // come back right. What the binding adds is the cell's
                    // FLAVOR: a NUMERIC cell promotes by tag in arithmetic, while
                    // a plain mixed cell keeps the integer path (which read a
                    // float's tag as an int and produced 0). Retyping the result
                    // to the raw concrete type instead would be wrong — a string
                    // in a cell is tagged, not a bare pointer.
                    if ($gen->kind === Type::KIND_INT || $gen->kind === Type::KIND_FLOAT) {
                        $node->type = Type::numericCell();
                    }
                }
            }
        }
        // A cell/mixed receiver (`(A&B)|null`, a `mixed` holding an object) has
        // no static class — resolve the method's return type when every class
        // that declares it agrees, so `$cell->name()` reads its string result
        // correctly instead of as a raw pointer. Dispatch unboxes + class_id's
        // at runtime (EmitLlvm); a disagreement leaves the type unresolved.
        // KIND_UNKNOWN is the same situation with less evidence — the element of
        // a HETEROGENEOUS literal (`[new Arg(…), new Opt(…)]`) lands there, and
        // `$item->getName()` then typed unknown even though every candidate
        // declares `: string`. The caller read the result through the integer
        // channel, so `$m[$item->getName()] = …` stored the string POINTER as an
        // int key — symfony's InputDefinition::setDefinition, which is why every
        // argument lookup missed. Dispatch is unaffected; only the caller's view
        // of the result changes, and the per-arm boxing already agrees when the
        // candidates agree.
        if ($objType->kind === Type::KIND_CELL || $objType->kind === Type::KIND_UNKNOWN) {
            $rt = $this->cellMethodReturn($node->method);
            // Nothing declares it, but something declares __call: the emitter
            // reroutes the whole call there, so take __call's return type. Left
            // unknown, the RESULT (a cell) would be re-boxed by the consumer's
            // boxToCell(UNKNOWN) and a returned string read back as an int.
            if ($rt === null) { $rt = $this->erasedMagicCallReturn($node->method); }
            // a Closure method no class declares (`$cell->__invoke()`, `->call()`, `->bindTo()`): the uniform closure
            // ABI hands back a tagged cell (bindTo's null too)
            if ($rt === null && \in_array(\strtolower($node->method), ['__invoke', 'call', 'bindto', 'bind'], true)) { $rt = Type::cell(); }
            // no class declares it (an uninstalled package's `$this->bus->dispatch()`): php's "undefined method" when it
            // runs; its never-produced value is a cell, a type every backend can carry
            if ($rt === null && $this->declarersOf($node->method) === []) { $rt = Type::cell(); }
            // (every candidate void: a run-time dispatch's value is php's null, which a consumer can carry; `void` is no value)
            if ($rt !== null && $rt->kind === Type::KIND_VOID) { $rt = Type::null_(); }
            if ($rt !== null) { $node->type = $rt; }
        }
        // a receiver of a class nothing declares (`$p = $this->run(); $p->isSuccessful()` with `run(): Process` of an
        // uninstalled symfony/process): php's Error before any value; the never-produced value is a cell
        if ($objType->kind === Type::KIND_OBJ && $node->type->kind === Type::KIND_UNKNOWN && ($objType->class ?? '') !== '' && $objType->class !== 'Ffi\\Ptr'
            && !isset($this->classes[$objType->class]) && !isset($this->interfaceNames[$objType->class]) && !isset($this->typeDefs[$objType->class])) {
            $node->type = Type::cell();
        }
        // A union receiver (`B|C`): resolve the method's return type from the
        // ATOMS — when every member agrees on the kind, the result is typed (so
        // a string-returning base method on `$union->name()` reads its pointer as
        // a string, not a raw int). Dispatch is the runtime class_id switch.
        if ($objType->kind === Type::KIND_UNION) {
            $rt = $this->unionMethodReturn($objType, $node->method);
            if ($rt !== null) { $node->type = $rt; }
        }
        return $node->type;
    }

    /** Does a class below `$class` answer `$method` ONLY through `__call` (the class itself neither declares nor inherits it)? */
    private function subclassAnswersByMagicCall(string $class, string $method): bool
    {
        if (!isset($this->classes[$class])) { return false; }
        if (!$this->subtypeIndexBuilt) { $this->buildSubtypeIndex(); }
        foreach ($this->subtypesOf[$class] ?? [] as $sub) {
            if ($sub === $class) { continue; }
            if ($this->resolveMethodClass($sub, $method) === '' && $this->classDefinesMagic($sub, '__call')) { return true; }
        }
        return false;
    }

    /**
     * The return type of an erased-receiver call that NO class declares but some
     * class answers through __call — the shape EmitLlvm rewrites the call into.
     * Null when any class declares the method (that is ordinary dispatch) or
     * when nothing declares __call.
     */
    private function erasedMagicCallReturn(string $method): ?Type
    {
        $known = $this->erasedMagicAnswers[$method] ?? null;
        if ($known !== null) { return $known ? Type::cell() : null; }
        $magic = false;
        foreach ($this->classes as $cd) {
            if ($this->resolveMethodClass($cd->name, $method) !== '') {
                $this->erasedMagicAnswers[$method] = false;
                return null;
            }
            $magic = $magic || $this->classDefinesMagic($cd->name, '__call');
        }
        $this->erasedMagicAnswers[$method] = $magic;
        // Any value may sit behind an erased receiver (a closure, null): __call answers only some.
        return $magic ? Type::cell() : null;
    }

    /** Whether `$class` (or an ancestor) implements `$iface`, transitively
     *  through the parent chain and interface inheritance. */
    /**
     * The result type of a VIRTUAL call when the bodies it can reach disagree.
     * Each body's return is narrowed on its own (NarrowReturns), so an
     * interface's `k(): mixed` came back `int` from one implementer and a
     * boxed string from another — and the call adopted whichever was found
     * first: `(string)$iface->k()` printed a string's tag bits as a number.
     * The dispatch boxes each arm into the answer this returns. Null when every
     * reachable body agrees (or there is only one).
     */
    private function virtualReturnJoin(string $recv, string $method): ?Type
    {
        $key = $recv . '::' . $method;
        $bodies = $this->virtualBodies[$key] ?? null;
        if ($bodies === null) {
            if (!$this->subtypeIndexBuilt) { $this->buildSubtypeIndex(); }
            $bodies = [];
            $seen = [];
            foreach ($this->subtypesOf[$recv] ?? [] as $sub) {
                $b = $this->resolveMethodClass($sub, $method);
                if ($b === '' || isset($seen[$b])) { continue; }
                $seen[$b] = true;
                $bodies[] = $b;
            }
            $this->virtualBodies[$key] = $bodies;
        }
        if (\count($bodies) < 2) { return null; }
        $first = null;
        $acc = null;
        $shapeDiffers = false;
        $numeric = true;
        $differ = false;
        /** @var array<string, bool> $objClasses */
        $objClasses = [];
        $allObj = true;
        foreach ($bodies as $b) {
            $t = $this->sigs[$b . '__' . $method] ?? null;
            if ($t === null) { continue; }
            if ($t->kind === Type::KIND_OBJ && $t->class !== null && $t->class !== '') { $objClasses[$t->class] = true; }
            else { $allObj = false; }
            if ($t->kind !== Type::KIND_INT && $t->kind !== Type::KIND_FLOAT) { $numeric = false; }
            if ($first === null) { $first = $t; $acc = $t; continue; }
            if ($t->kind === Type::KIND_ARRAY && $acc !== null && $acc->kind === Type::KIND_ARRAY) {
                if ($this->elemReprShape($t) !== $this->elemReprShape($first)) { $shapeDiffers = true; }
                $acc = $acc->unionWith($t);
            }
            // Only a different KIND changes how the word is read. Bodies that agree
            // on it (arrays of different elements, objects of different classes)
            // share the representation; boxing them into a cell cost every call a
            // box and leaked it — the compiler compiling itself grew 1.3 GB → 8 GB.
            if ($t->kind !== $first->kind) { $differ = true; }
        }
        if (!$differ) {
            // Objects of different CLASSES share the representation but not the
            // class: adopting the first body's `obj<S>` told every consumer the
            // result IS an `S` — `get_class()` folded to it and a method call on
            // the result bound to `S`'s body (phpoption's `Result::map` answered
            // a `Success` for an `Error`). The call's type is the nearest common
            // ancestor of what the bodies return.
            if ($allObj && \count($objClasses) > 1) {
                $anc = $this->commonAncestorClass(\array_keys($objClasses));
                if ($anc !== '') { return Type::obj($anc); }
                return Type::cell();
            }
            // Arrays of different ELEMENT shapes share a representation but not a
            // view: the call must read the join, not whichever body came first.
            // The join's element is ERASED: unionWith takes an unrefined element
            // for a bottom, so a bare-`array` body's `vec[unknown]` let the other
            // body's `vec[obj]` win and its strings were read as objects.
            return $shapeDiffers && $acc !== null ? $acc->withElement(Type::unknown()) : null;
        }
        return $numeric ? Type::numericCell() : Type::cell();
    }

    /** The nearest class every one of `$classes` descends from (itself included), '' when they share none. @param string[] $classes */
    private function commonAncestorClass(array $classes): string
    {
        $first = $classes[0];
        for ($c = $first, $d = 0; $c !== '' && $d < 64; $d = $d + 1) {
            $all = true;
            foreach ($classes as $k) {
                $x = $k;
                $hit = false;
                for ($e = 0; $x !== '' && $e < 64; $e = $e + 1) {
                    if ($x === $c) { $hit = true; break; }
                    $cd = $this->classes[$x] ?? null;
                    $x = $cd === null ? '' : $cd->parent;
                }
                if (!$hit) { $all = false; break; }
            }
            if ($all) { return $c; }
            $cd0 = $this->classes[$c] ?? null;
            $c = $cd0 === null ? '' : $cd0->parent;
        }
        return '';
    }

    /** How an array's elements are laid out, ignoring which class an object is: two arrays that differ here are read differently. */
    private function elemReprShape(Type $t): string
    {
        $e = $t->element;
        if ($e === null) { return '?'; }
        $k = $e->kind;
        if ($k === Type::KIND_ARRAY) { return 'arr(' . $this->elemReprShape($e) . ')'; }
        if ($k === Type::KIND_UNKNOWN) { return Type::KIND_CELL; }
        return $k;
    }

    /**
     * Every class under each class/interface name, itself included — built in
     * ONE pass per InferTypes run. Asking classImplementsT per candidate instead
     * walked every class for every (receiver, method) pair: on php-cs-fixer's
     * 7000 classes that was the whole compile's memory, gigabytes a run.
     */
    private function buildSubtypeIndex(): void
    {
        $this->subtypeIndexBuilt = true;
        foreach ($this->classes as $cd) {
            $name = $cd->name;
            $seen = [];
            $stack = [$name];
            while ($stack !== []) {
                $c = \array_pop($stack);
                if ($c === '' || isset($seen[$c])) { continue; }
                $seen[$c] = true;
                $this->subtypesOf[$c][] = $name;
                $pcd = $this->classes[$c] ?? null;
                if ($pcd === null) { continue; }
                if ($pcd->parent !== '') { $stack[] = $pcd->parent; }
                foreach ($pcd->interfaces as $i) { $stack[] = $i; }
            }
        }
    }

    private function classImplementsT(string $class, string $iface): bool
    {
        $seen = [];
        $stack = [$class];
        while ($stack !== []) {
            $c = \array_pop($stack);
            if ($c === '' || isset($seen[$c])) { continue; }
            $seen[$c] = true;
            if ($c === $iface) { return true; }
            $cd = $this->classes[$c] ?? null;
            // An interface has no ClassDef: its `extends` list is the ancestor
            // map the emitter walks too ({@see EmitLlvm::classImplements}). Left
            // out, `foreach` over an `Aware extends \Iterator` slot found no
            // iterator class here while the emitter drove the protocol, and the
            // binding was typed erased over the tagged cell `current()` answers.
            if ($cd === null) {
                foreach ($this->interfaceAncestors[$c] ?? [] as $ia) { $stack[] = $ia; }
                continue;
            }
            if ($cd->parent !== '') { $stack[] = $cd->parent; }
            foreach ($cd->interfaces as $i) { $stack[] = $i; }
        }
        return false;
    }

    /** Walk the parent chain for the class declaring `$method`. */
    private function resolveMethodClass(string $class, string $method): string
    {
        $c = $class;
        while ($c !== '') {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { return ''; }
            if (isset($cd->methodNames[$method])) { return $c; }
            $c = $cd->parent;
        }
        return '';
    }

    /** Does `$class` or a class up its parent chain go undeclared (an uninstalled package's)? */
    private function chainHitsUndeclared(string $class): bool
    {
        $c = \ltrim($class, '\\');
        for ($g = 0; $c !== '' && $g < 64; $g++) {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) {
                return !isset($this->interfaceNames[$c]) && !isset($this->enums[$c]);
            }
            $c = $cd->parent;
        }
        return false;
    }

    private function inferStaticCall(StaticCall_ $node): Type
    {
        foreach ($node->args as $a) {
            $this->inferNode($a);
        }
        // `parent::m()` in a closure whose class has no parent (`fn ($n) => parent::get($n)` rebound with
        // `bindTo($bag, $bag::class)`): the body is the bound scope's parent's, a run-time fact; its value a cell
        if ($node->class === '') {
            $node->type = Type::cell();
            return $node->type;
        }
        // Closure::bind($fn, $obj, $scope?) → a (rebound) closure value.
        if (\strtolower(\ltrim($node->class, '\\')) === 'closure' && $node->method === 'bind') {
            $node->type = Type::closure();
            return $node->type;
        }
        // Enum built-in `cases()` → list<Enum> (an enum value is carried as its
        // ordinal, so obj<Enum> is the right element type). from()/tryFrom() are
        // not yet implemented (throw / null-sentinel semantics).
        if (isset($this->enums[$node->class]) && $node->method === 'cases') {
            $node->type = Type::vec(Type::obj($node->class));
            return $node->type;
        }
        // `Enum::from($v)` → the enum (raw ordinal); `Enum::tryFrom($v)` → a
        // NULLABLE enum carried as a cell (box_null on miss, box_object(singleton)
        // on hit) — null can't be a raw ordinal (0 is a valid case).
        if (isset($this->enums[$node->class])
            && ($node->method === 'from' || $node->method === 'tryFrom')) {
            $node->type = $node->method === 'from'
                ? Type::obj($node->class)
                : new Type(Type::KIND_CELL, class: $node->class);
            return $node->type;
        }
        // Method overloading: an unresolved static method on a class with
        // __callStatic → __callStatic's return type (reroute is in EmitLlvm).
        if ($this->resolveMethodClass($node->class, $node->method) === ''
            && $this->classDefinesMagic($node->class, '__callStatic')) {
            $rt = $this->magicReturnType($node->class, '__callStatic');
            $node->type = $rt ?? Type::cell();
            return $node->type;
        }
        $cls = $this->resolveMethodClass($node->class, $node->method);
        if ($cls === '' && $this->chainHitsUndeclared($node->class)) {
            // `parent::m()` whose parent chain reaches a class nothing declares (KernelBrowser over an uninstalled
            // symfony/browser-kit): php cannot even load the class; the never-produced value is a cell
            $node->type = Type::cell();
            return $node->type;
        }
        if ($cls === '') { $cls = $node->class; }
        $sym = $cls . '__' . $node->method;
        if (isset($this->sigs[$sym])) { $node->type = $this->sigs[$sym]; }
        return $node->type;
    }
}
