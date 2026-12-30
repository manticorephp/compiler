<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Call;
use Compile\Mir\Node;
use Compile\Mir\Type;

/**
 * PHP-builtin call emitters extracted from {@see EmitLlvm}: emitBuiltin's
 * dispatch plus every `bi*` handler and their cell-boxing / string-literal
 * helpers. Pure $this-bound methods; behaviour unchanged (compile-time
 * textual include). Split out 2026-06-08.
 */
trait EmitLlvmBuiltins
{
    /**
     * Recognise + emit a PHP builtin call. Returns null for an
     * unknown / user function so {@see emitCall} falls through to a
     * normal `@manticore_*` call. Builtins stay `Call` MIR nodes; only
     * inference ({@see InferTypes::builtinReturnType}) + this emitter
     * special-case them. Semantics track Zend where cheap.
     */
    /** Pending fresh array-temp POINTER regs, innermost builtin last.
     *  ⚠ TWO parallel string arrays, never one array of pairs: a nested array
     *  element comes back ERASED, and concatenating that cell renders its raw
     *  word — `ptrtoint ptr 44565160096`, which is not even valid IR. The same
     *  reason `$rcArgRegs` / `$rcArgFlavs` are parallel in emitCall.
     *  @var string[] */
    private array $arrArgTempRegs = [];

    /** Release flavor per {@see $arrArgTempRegs} entry. @var string[] */
    private array $arrArgTempFlavors = [];

    /**
     * The registers of the ARRAY-typed elements of an array LITERAL being
     * emitted as a call ARGUMENT, and the flavor each is released with after
     * the call — two parallel arrays, never an array of pairs (a nested
     * element comes back ERASED).
     *
     * A literal OWNS its elements: {@see EmitLlvmArrays::emitArrayLitValue}
     * adopts a fresh one and RETAINS a borrowed one. Its own release drops
     * them for every element kind that has a flavor — vecstr, vecobj,
     * veccell — but an ARRAY element has none ({@see
     * EmitLlvm::discardReleaseFlavor} falls through to a plain `vec`, the repr
     * walk, and a literal stamps no ownership repr), so the buffer was freed
     * and everything inside it stranded.
     *
     * A VARIADIC call is where that shape is unavoidable: `array_merge($a,
     * $b)` packs its arguments into one `vec[vec[…]]` literal, so the whole of
     * both arguments leaked on every call — 62.6 MB in the ownership table.
     * Which flavor each element gets, and why a BORROWED one is buffer-only,
     * is the comment at the collection site.
     * @var string[]
     */
    private array $litElemDropRegs = [];

    /** Release flavor per {@see $litElemDropRegs} entry. @var string[] */
    private array $litElemDropFlavors = [];

    /** Collect {@see $litElemDropRegs} while emitting an argument literal. */
    private bool $litElemCollect = false;

    /**
     * The CALLEE's declared element type for the parameter that literal is
     * being emitted for — null when the callee's parameter is a bare
     * `array`. The literal's element release is only sound if the callee
     * CO-OWNS what it copies out, and a callee whose parameter is erased
     * cannot: its entry retain is the runtime repr walk over bits a
     * literal never stamps. {@see EmitLlvmArrays::emitArrayLitValue}.
     */
    private ?Type $litElemCalleeElem = null;

    /**
     * The next cellify rebuild MOVES the source's array elements instead of
     * co-owning them ({@see litOwnsArrayElems}). Read and cleared on entry to
     * {@see emitAssocToCellArrayUnified}, so a nested rebuild never inherits it.
     */
    private bool $cellifyMove = false;

    /**
     * Set around the boxing of an argument for an ERASED `mixed` parameter:
     * that rebuild is a temporary dropped right after the call, and the callee
     * may keep an element without a reference of its own — `array_splice`'s
     * `$replacement` appends each row into a shape-typed buffer so — so a
     * rebuild that MOVED the literal's rows ({@see litOwnsArrayElems}) freed
     * what the callee had just inserted. Everywhere else the rebuild is the
     * rows' next owner (a literal's element, a stored value, a `mixed[]`
     * parameter that co-owns by tag) and takes them over.
     */
    private bool $cellifyMoveBlocked = false;

    /** Line of the builtin call being emitted: the line its trace frame reports. */
    private int $btCallLine = 0;

    /**
     * A spread into a builtin that has a same-named PHP body: the builtin emitters
     * index their arguments positionally and cannot read a pack, the body binds it
     * like any call (defaults, variadics, names). Lowering already expands the
     * fixed-arity ones ({@see \Compile\Mir\Passes\LowerFromAst::expandBuiltinSpread}).
     */
    private function spreadIntoBodiedBuiltin(Call $c): bool
    {
        $name = $c->function;
        if (!isset($this->allTwinTot[$name]) && !isset($this->sigs->paramTypes[$name])) { return false; }
        foreach ($c->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return true; }
        }
        return false;
    }

    private function emitBuiltin(Call $c): ?string
    {
        if ($c === $this->builtinDeclined || $this->spreadIntoBodiedBuiltin($c)) { return null; }
        $this->btCallLine = $c->line;
        $mark = \count($this->arrArgTempRegs);
        $ir = $this->emitBuiltinDispatch($c);
        // A builtin shadows its same-named PHP body (the bootstrap twin) at every direct call, and so
        // at a call Monomorphize repointed to a `$mono$` clone of that body: `__mc_sort_native` →
        // `__mc_sort_native$mono$p0_vec_str` ran the twin (always false) and sent sort() down its
        // fallback path. Ask the dispatch under the base name; the args are the same.
        $mono = \strpos($c->function, '$mono$');
        if ($ir === null && $mono !== false) {
            $this->dropArrArgTempsFrom($mark);
            $full = $c->function;
            $c->function = \substr($full, 0, $mono);
            $ir = $this->emitBuiltinDispatch($c);
            $c->function = $full;
        }
        if ($ir === null) { $this->dropArrArgTempsFrom($mark); return null; }
        return $ir . $this->freeArrArgTempsFrom($mark);
    }

    /**
     * A builtin's ARRAY operand, left in lastValue as a raw pointer — and
     * REGISTERED when it is a fresh, owned temp, so {@see emitBuiltin} frees it
     * once the builtin has read it.
     *
     * ── The nature of the problem ──
     * A user call has both halves of the ownership contract: `emitCall`
     * releases a fresh rc arg temp after the call ({@see
     * EmitLlvm::freshRcArgFlavor}) and the callee retains what it keeps
     * (a store or a return of a param retains). A CODEGEN BUILTIN has neither.
     * It reads the buffer inline and returns, so `count(explode($d, $s))`
     * stranded the exploded vec on every call — and the ones that looked fine
     * (`implode`, `in_array`) were only saved by a cellify rebuild whose
     * `cellifySourceFlavor` frees the source as a side effect.
     *
     * Freeing it is NOT unconditionally sound, which is why this is opt-in per
     * emitter rather than a blanket release at the dispatcher:
     *
     *   A. the result cannot reference the argument at all — a scalar, or a
     *      string built byte by byte. `count`, `in_array`, `implode`. SAFE.
     *   B. the result is a fresh ARRAY built by copying element WORDS with no
     *      retain (`__mir_array_append` of a raw `value_at`) — so it BORROWS
     *      the source's elements. `array_values`, `array_keys`,
     *      `array_reverse`, `array_slice`. Safe only once the copy CO-OWNS,
     *      which is the retain those emitters now take: retain and release are
     *      one change, never one without the other.
     *   C. the result IS an element or a key of the argument. `max`, `min`,
     *      `current`, `key`, `reset`, `end`, `array_pop`, `array_search`,
     *      `array_key_first`. Safe only once the builtin retains what it hands
     *      back AND {@see EmitLlvm::isFreshCellTemp} names it, so a consumer
     *      gives that reference back.
     *
     * Anything not converted keeps the old behaviour — a leak, never a UAF.
     */
    private function emitArrPtrArg(Node $a): string
    {
        $out = $this->emitNode($a);
        // The TAGGED word, kept before the mask: `__mir_cell_drop` dispatches on
        // the tag, and handing it the payload makes it a no-op — the release was
        // emitted and freed nothing.
        $cellWord = $a->type->kind === Type::KIND_CELL ? $this->lastValue : '';
        if ($a->type->kind === Type::KIND_CELL) {
            $out .= $this->cellToPtr();
        } else {
            $out .= $this->coerceToPtr();
        }
        $f = $this->freshRcArgFlavor($a);
        $reg = $this->lastValue;
        // Only an SSA REGISTER can be released: a const-folded array literal is
        // emitted as a global address LITERAL, and `ptrtoint ptr 53270227616`
        // is not even valid IR.
        if ($f === 'cell' && \str_starts_with($reg, '%')) {
            // INVARIANT: a 'cell' temp is registered as an i64. The tagged word
            // when this operand had one, otherwise the pointer converted here —
            // never a `ptr`, because {@see freeArrArgTempsFrom} hands it
            // straight to `__mir_cell_drop(i64)`.
            $reg = $cellWord;
            if ($reg === '') {
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            }
        }
        if ($f !== '' && \str_starts_with($reg, '%')) {
            $this->arrArgTempRegs[] = $reg;
            $this->arrArgTempFlavors[] = $f;
        }
        return $out;
    }

    /**
     * A fresh OBJECT argument a builtin only inspects (`gettype(mk())`): registered
     * so it is given back right after the builtin, as php does, not at statement end.
     * Call straight after emitting `$a`; leaves lastValue the same word as a ptr.
     */
    private function regFreshObjArg(Node $a): string
    {
        if ($a->type->kind !== Type::KIND_OBJ || $this->freshRcArgFlavor($a) !== 'obj') { return ''; }
        $out = $this->coerceToPtr();
        if (\str_starts_with($this->lastValue, '%')) {
            $this->arrArgTempRegs[] = $this->lastValue;
            $this->arrArgTempFlavors[] = 'obj';
        }
        return $out;
    }

    /** Release every array temp registered above `$mark`, innermost call first. */
    private function freeArrArgTempsFrom(int $mark): string
    {
        $out = '';
        while (\count($this->arrArgTempRegs) > $mark) {
            $reg = (string)\array_pop($this->arrArgTempRegs);
            $flavor = (string)\array_pop($this->arrArgTempFlavors);
            // A CELL temp is registered as the TAGGED i64 word, not as a
            // pointer: `__mir_cell_drop` dispatches on the tag, and the two
            // registrars ({@see emitArrPtrArg}, {@see biCount}) keep that word
            // from before the mask. Every other flavor registers a `ptr`.
            if ($flavor === 'cell') {
                $out .= $this->rcReleaseReg($reg, $flavor);
                continue;
            }
            // A fresh cell behind an {@see emitPtrArg} payload: dropped by its
            // tagged word, unless the builtin already did ({@see freeStrTemp}).
            if ($flavor === 'cellptr') {
                $cw = $this->ssa->takeCell($reg);
                if ($cw !== '') {
                    $out .= $this->rcReleaseReg($cw, 'cell');
                }
                continue;
            }
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = ptrtoint ptr ' . $reg . " to i64\n";
            $out .= $this->rcReleaseReg($r, $flavor);
        }
        return $out;
    }

    /** Forget every array temp registered above `$mark` without freeing it —
     *  the dispatch answered "not a builtin" and its IR was thrown away. */
    private function dropArrArgTempsFrom(int $mark): void
    {
        while (\count($this->arrArgTempRegs) > $mark) {
            \array_pop($this->arrArgTempRegs);
            \array_pop($this->arrArgTempFlavors);
        }
    }

    private function emitBuiltinDispatch(Call $c): ?string
    {
        $name = \strtolower($c->function);
        if ($name === "runtime\\libc\\strlen") {
            $name = "strlen";
        } elseif ($name === "manticore\\wrapping_add" || $name === "manticore\\wrapping_sub" || $name === "manticore\\wrapping_mul") {
            return $this->biWrapping(\substr($name, 19), $c->args);
        } elseif (\str_contains($name, '\\')) {
            // A leading slash is PHP's explicit global-namespace spelling.
            // Any other namespace segment denotes a distinct user function.
            $separator = \strrpos($name, '\\');
            if ($separator !== 0) { return null; }
            $name = \substr($name, 1);
        }
        $args = $c->args;
        // Routed to one `bi*` emitter per builtin. NB: a `match ($name)`
        // would read cleaner, but the self-host AST backend compares
        // `match` string arms by identity, so a computed subject
        // (`strtolower(...)` → fresh heap string) never matches a string
        // literal and always hits `default`. The `===` operator does a
        // value compare, so an if-chain is the working dispatch until
        // the self-host match string-compare bug is fixed.
        if ($name === 'manticore_box_int')            { return $this->biTaggedCall('__manticore_box_int', $args); }
        if ($name === 'manticore_unbox_int')          { return $this->biTaggedCall('__manticore_unbox_int', $args); }
        if ($name === 'manticore_tag')                { return $this->biTaggedCall('__manticore_tag', $args); }
        if ($name === 'strlen')                       { return $this->biStrlen($args); }
        if ($name === '__str_byte_at')                { return $this->biStrByteAt($args); }
        if ($name === 'str_from_buffer')              { return $this->biStrFromBuffer($args); }
        if ($name === '__unsafe_str_alloc')           { return $this->biUnsafeStrAlloc($args); }
        if ($name === '__unsafe_utf8_flags')          { return $this->biUnsafeUtf8Flags($args); }
        if ($name === '__unsafe_utf8_mark')           { return $this->biUnsafeUtf8Mark($args); }
        if ($name === '__unsafe_checked')             { return $this->finishI64('', \Compile\Debug::$unsafeCheck ? '1' : '0'); }
        if ($name === '__native_backend')             { return $this->finishI64('', '0'); }
        if ($name === 'str_bytes')                    { return $this->biStrBytes($args); }
        if ($name === 'manticore_str_bytes')                    { return $this->biStrBytes($args); }
        if ($name === 'manticore_raw_str_bytes')     { return $this->biRawStrBytes($args); }
        if ($name === 'cstr_to_str')                  { return $this->biCstrToStr($args); }
        if ($name === 'ptr_offset')                   { return $this->biPtrOffset($args); }
        if ($name === 'int_to_ptr')                   { return $this->biIntToPtr($args); }
        if ($name === 'ptr_to_int')                   { return $this->biPtrToInt($args); }
        if ($name === 'fn_to_ptr')                    { return $this->biFnToPtr($args); }
        if ($name === 'peek_i64')                     { return $this->biPeek($args, 64, true); }
        if ($name === 'peek_i32')                     { return $this->biPeek($args, 32, true); }
        if ($name === 'peek_i16')                     { return $this->biPeek($args, 16, true); }
        if ($name === 'peek_i8')                      { return $this->biPeek($args, 8, true); }
        if ($name === 'peek_u32')                     { return $this->biPeek($args, 32, false); }
        if ($name === 'peek_u16')                     { return $this->biPeek($args, 16, false); }
        if ($name === 'peek_u8')                      { return $this->biPeek($args, 8, false); }
        if ($name === 'peek_f64')                     { return $this->biPeekF64($args); }
        if ($name === 'poke_f64')                     { return $this->biPokeF64($args); }
        if ($name === 'poke_i64')                     { return $this->biPoke($args, 64); }
        if ($name === 'poke_i32')                     { return $this->biPoke($args, 32); }
        if ($name === 'poke_i16')                     { return $this->biPoke($args, 16); }
        if ($name === 'poke_i8')                      { return $this->biPoke($args, 8); }
        if ($name === '__mc_errno')                   { return $this->biErrno(); }
        if ($name === '__mir_stdin')                  { return $this->biStdStream('stdin'); }
        if ($name === '__mir_stdout')                 { return $this->biStdStream('stdout'); }
        if ($name === '__mir_stderr')                 { return $this->biStdStream('stderr'); }
        if ($name === '__mir_argc')                   { return $this->biCliArgc(); }
        if ($name === '__mc_require_value')           { return $this->biRequireValue($args); }
        if ($name === '__mir_fn_exists')              { return $this->biFnExists($args); }
        if ($name === '__mir_fa_take')                { return $this->biFuncArgsTake($args); }
        if ($name === '__mir_fa_takex')               { return $this->biFuncArgsTakeExtra(); }
        if ($name === '__mir_argv_at')                { return $this->biCliArgvAt($args); }
        if ($name === '__mir_env_count')              { return $this->biEnvCount(); }
        if ($name === '__mir_env_at')                 { return $this->biEnvAt($args); }
        if ($name === '__mir_clock_ns')               { return $this->biClockNs($args); }
        if ($name === '__mc_pool_start')              { return $this->biPoolStart($args); }
        if ($name === '__mir_to_cell')                { return $this->biToCell($args); }
        if ($name === '__mir_throw_error')     { return $this->biThrowError($args); }
        if ($name === '__mir_member_call_error') { return $this->biMemberCallError($args); }
        if ($name === '__mir_throw_type_error') { return $this->biThrowError($args, 'TypeError'); }
        if ($name === '__mir_throw_argcount_error') { return $this->biThrowError($args, 'ArgumentCountError'); }
        if ($name === '__mir_untag_str')              { return $this->biUntagStr($args); }
        if ($name === '__mir_obj_bag')                { return $this->biObjBag($args); }
        if ($name === '__mir_name_keys')              { return $this->biNameKeys($args); }
        if ($name === '__mir_fiber_make')             { return $this->biFiberMake($args); }
        if ($name === '__mir_fiber_jump')             { return $this->biFiberJump($args); }
        if ($name === '__mir_fiber_current')          { return $this->biFiberCurrent($args); }
        if ($name === '__mir_fiber_set_current')      { return $this->biFiberSetCurrent($args); }
        if ($name === '__mir_fiber_stack_alloc')      { return $this->biFiberStackAlloc($args); }
        if ($name === '__mir_fiber_stack_free')       { return $this->biFiberStackFree($args); }
        if ($name === '__mir_fiber_guard_set')        { return $this->biFiberGuardSet($args); }
        if ($name === '__mir_fiber_guard_install')    { return $this->biFiberGuardInstall($args); }
        if ($name === '__mir_fiber_ctx_new')          { return $this->biFiberCtxNew($args); }
        if ($name === '__mir_fiber_ctx_save')         { return $this->biFiberCtxSave($args); }
        if ($name === '__mir_fiber_ctx_load')         { return $this->biFiberCtxLoad($args); }
        if ($name === '__mir_fiber_has_current')      { return $this->biFiberHasCurrent($args); }
        if ($name === '__mir_fiber_ctx_free')         { return $this->biFiberCtxFree($args); }
        if ($name === '__mir_fiber_main_ctx')         { return $this->biFiberMainCtx($args); }
        if ($name === 'count' || $name === 'sizeof')  { return $this->biCount($args); }
        if ($name === 'array_key_exists') {
            $ake = $this->biArrayKeyExists($args);
            if ($ake !== null) { return $ake; }
        }
        // NOT builtins — the two stdlib entries LowerExprs rewrites a moded
        // `count()` into. They are intercepted here only to answer a COUNTABLE
        // receiver, which php resolves through `->count()` for EVERY mode and
        // the walkers would have iterated as a plain object. A non-countable
        // receiver returns null and the ordinary call is emitted.
        if ($name === '__mc_count_recursive' || $name === '__mc_count_mode') {
            $cm = $this->biCountableModeCall($c);
            if ($cm !== null) { return $cm; }
        }
        if ($name === 'ord')                          { return $this->biOrd($args); }
        if ($name === '__mc_str_cmp_bytes')           { return $this->biStrCmpBytes($args); }
        if ($name === '__mc_mb_ascii_run')            { return $this->biMbAsciiRun($args); }
        if ($name === 'chr')                          { return $this->biChr($args); }
        if ($name === 'abs')                          { return $this->biAbs($args); }
        if ($name === 'pow')                          { return $this->biPow($args); }
        if ($name === 'intdiv')                       { return $this->biIntdiv($args); }
        if ($name === '__mc_int_div')                 { return $this->biIntDiv($args); }
        if ($name === 'floor')                        { return $this->biFloatUnary($args, 'llvm.floor.f64'); }
        if ($name === 'ceil')                         { return $this->biFloatUnary($args, 'llvm.ceil.f64'); }
        if ($name === 'sqrt')                         { return $this->biFloatUnary($args, 'llvm.sqrt.f64'); }
        if ($name === 'round')                        { return $this->biRound($args); }
        if ($name === 'fmod')                         { return $this->biFmod($args); }
        // Trig / exp / log. LLVM has intrinsics for sin/cos/exp/log/log10/log2;
        // the rest (tan, inverse trig, hyperbolic) are plain libm calls — same
        // `double NAME(double)` ABI, so biFloatUnary handles both by name.
        if ($name === 'sin')                          { return $this->biFloatUnary($args, 'llvm.sin.f64'); }
        if ($name === 'cos')                          { return $this->biFloatUnary($args, 'llvm.cos.f64'); }
        if ($name === 'tan')                          { return $this->biFloatUnary($args, 'tan'); }
        if ($name === 'asin')                         { return $this->biFloatUnary($args, 'asin'); }
        if ($name === 'acos')                         { return $this->biFloatUnary($args, 'acos'); }
        if ($name === 'atan')                         { return $this->biFloatUnary($args, 'atan'); }
        if ($name === 'sinh')                         { return $this->biFloatUnary($args, 'sinh'); }
        if ($name === 'cosh')                         { return $this->biFloatUnary($args, 'cosh'); }
        if ($name === 'tanh')                         { return $this->biFloatUnary($args, 'tanh'); }
        if ($name === 'log1p')                      { return $this->biFloatUnary($args, 'log1p'); }
        if ($name === 'expm1')                      { return $this->biFloatUnary($args, 'expm1'); }
        if ($name === 'asinh')                      { return $this->biFloatUnary($args, 'asinh'); }
        if ($name === 'acosh')                      { return $this->biFloatUnary($args, 'acosh'); }
        if ($name === 'atanh')                      { return $this->biFloatUnary($args, 'atanh'); }
        if ($name === 'exp')                          { return $this->biFloatUnary($args, 'llvm.exp.f64'); }
        if ($name === 'log10')                        { return $this->biFloatUnary($args, 'llvm.log10.f64'); }
        if ($name === 'log')                          { return $this->biLog($args); }
        if ($name === 'atan2')                        { return $this->biFloatBinary($args, 'atan2'); }
        if ($name === 'hypot')                        { return $this->biFloatBinary($args, 'hypot'); }
        if ($name === 'pi')                           { return $this->biPi(); }
        if ($name === 'deg2rad')                      { return $this->biFloatScale($args, '0x3F91DF46A2529D39'); }
        if ($name === 'rad2deg')                      { return $this->biFloatScale($args, '0x404CA5DC1A63C1F8'); }
        if ($name === 'intval')                       { return $this->biIntval($args); }
        if ($name === 'floatval')                     { return $this->biFloatval($args); }
        if ($name === '__mir_float_repr')             { return $this->biFloatRepr($args); }
        if ($name === 'is_null')                      { return $this->biIsType($args, 3, Type::KIND_NULL); }
        if ($name === 'is_int' || $name === 'is_integer' || $name === 'is_long') { return $this->biIsType($args, 1, Type::KIND_INT); }
        if ($name === 'is_string')                    { return $this->biIsType($args, 4, Type::KIND_STRING); }
        if ($name === 'is_float' || $name === 'is_double') { return $this->biIsType($args, 6, Type::KIND_FLOAT); }
        if ($name === 'is_numeric')                    { return $this->biIsNumeric($args); }
        if ($name === 'is_bool')                      { return $this->biIsType($args, 2, Type::KIND_BOOL); }
        if ($name === 'is_array')                     { return $this->biIsType($args, 7, Type::KIND_ARRAY); }
        if ($name === 'is_object')                    { return $this->biIsType($args, 8, Type::KIND_OBJ); }
        if ($name === 'is_callable')                  { return $this->biIsCallable($args); }
        if ($name === 'gettype')                      { return $this->biGettype($args, false); }
        if ($name === 'get_debug_type' || $name === '__mir_return_value_type')               { return $this->biGettype($args, true); }
        if ($name === 'min')                          { return $this->biMinMax($args, 'slt'); }
        if ($name === 'max')                          { return $this->biMinMax($args, 'sgt'); }
        if ($name === 'dechex')                       { return $this->biDechex($args); }
        if ($name === 'substr')                       { return $this->biSubstr($args); }
        if ($name === 'str_repeat')                   { return $this->biStrRepeat($args); }
        if ($name === 'strtolower')                   { return $this->biCaseConv($args, '__mir_strtolower'); }
        if ($name === 'strtoupper')                   { return $this->biCaseConv($args, '__mir_strtoupper'); }
        if ($name === 'strpos')                       { return $this->biStrpos($args); }
        if ($name === 'stripos' && \count($args) >= 2) { return $this->biStrpos($args, true); }
        if ($name === '__mc_str_ireplace_one' && \count($args) === 3) { return $this->biStrReplaceOne($args, true); }
        if ($name === 'strcspn' && \count($args) >= 2) { return $this->biStrcspn($args); }
        if ($name === '__mc_crc32b' && \count($args) === 1) { return $this->biCrc32b($args); }
        if (\count($args) === 1 && \str_starts_with($name, '__mc_') && $this->codecFn($name) !== '') { return $this->biCodec($args, $this->codecFn($name)); }
        if ($name === 'strtr__bytes' && \count($args) === 3) { return $this->biStrtrBytes($args); }
        if ($name === '__float_bits')                 { return $this->biFloatBits($args); }
        if ($name === '__ugt')                        { return $this->biUgt($args); }
        if ($name === '__ryu_msp')                    { return $this->biRyuMsp($args); }
        if ($name === 'explode' && \count($args) >= 2) { return $this->biExplode($args); }
        if ($name === 'print' && \count($args) === 1)  { return $this->biPrint($args); }
        // Output-buffer primitives. Thin wrappers over the funnel's own state
        // ({@see EmitLlvmRuntime::obApiRuntime}) — they hold BYTES; the handler
        // callables live in prelude/ob.php, which cannot be here because a
        // callable does not survive the stdlib.o boundary.
        if ($name === 'flush' && $args === [])        { return $this->biOb('flush', []); }
        if (\str_starts_with($name, '__mir_ob_') || $name === '__mir_out_write_str') {
            return $this->biOb($name, $args);
        }
        if ($name === 'print_r' && \count($args) >= 1) { return $this->biPrintR($args); }
        if ($name === 'implode' || $name === 'join')  { return $this->biImplode($args); }
        if ($name === 'in_array') {
            $shape = $this->inArrayShape($args);
            if ($shape === 'str') { return $this->biInArrayStr($args); }
            if ($shape !== '') { return $this->biInArrayWord($args, $shape); }
        }
        if ($name === '__mc_search' && \count($args) === 2
            && $args[1]->type->kind === Type::KIND_ARRAY
            && InlineClosures::nativeScanShape($args[0]->type, $args[1]->type->element ?? null, true) !== '') {
            return $this->biSearch($args);
        }
        if ($name === 'sprintf')                      { return $this->biSprintf($args, false); }
        if ($name === 'printf')                       { return $this->biSprintf($args, true); }
        if ($name === '__mc_fmt_int')                 { return $this->biFmt1($args, 'i'); }
        if ($name === '__mc_fmt_float')               { return $this->biFmt1($args, 'f'); }
        if ($name === '__mc_fmt_str')                 { return $this->biFmt1($args, 's'); }
        if ($name === 'exit' || $name === 'die')      { return $this->biExit($args); }
        if ($name === 'error_log')                    { return $this->biErrorLog($args); }
        if ($name === 'gc_collect_cycles')            { return $this->biGcCollect(); }
        if ($name === 'gc_disable')                   { return $this->biGcSwitch(1); }
        if ($name === 'gc_enable')                    { return $this->biGcSwitch(0); }
        if ($name === 'gc_enabled')                   { return $this->biGcEnabled(); }
        if ($name === '__mc_gc_roots')                { return $this->biGcRoots(); }
        if ($name === 'spl_object_id')                { return $this->biSplObjectId($args); }
        if ($name === '__mc_obj_addr')               { return $this->biObjAddr($args); }
        if ($name === '__mc_array_id' && \count($args) === 1) { return $this->biArrayId($args); }
        // Reflection Tier-2 metadata reads. Internal (`__mc_` prefix) — the
        // public surface is prelude/reflection.php, which is generic code over
        // the data these return.
        if ($name === '__mc_refl_of')                 { return $this->biMcReflOf($args); }
        if ($name === '__mc_refl_name')               { return $this->biMcReflName($args); }
        if ($name === '__mc_refl_find')               { return $this->biMcReflFind($args); }
        if ($name === '__mc_refl_cap')                { return $this->biMcReflCap($args); }
        if ($name === '__mc_refl_slot')               { return $this->biMcReflSlot($args); }
        if ($name === '__mc_refl_member')             { return $this->biMcReflMember($args); }
        if ($name === '__mc_refl_parent')             { return $this->biMcReflParent($args); }
        if ($name === '__mc_refl_flags')              { return $this->biMcReflFlags($args); }
        if ($name === '__mc_refl_tramp')              { return $this->biMcReflTramp($args); }
        if ($name === '__mc_refl_ctor')               { return $this->biMcReflCtor($args); }
        if ($name === '__mc_refl_invoke')             { return $this->biMcReflInvoke($args); }
        if ($name === '__mc_refl_mrow')               { return $this->biMcReflMrow($args); }
        if ($name === '__mc_refl_row_nparams')        { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_NPARAMS_OFFSET, false); }
        if ($name === '__mc_refl_row_params')         { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_PARAMS_OFFSET, true); }
        if ($name === '__mc_refl_row_arity')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_ARITY_OFFSET, false); }
        if ($name === '__mc_refl_param_name')         { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_NAME_OFFSET, true); }
        if ($name === '__mc_refl_param_type')         { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_TYPE_OFFSET, true); }
        if ($name === '__mc_refl_param_flags')        { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_FLAGS_OFFSET, false); }
        // A PARAMETER's own attribute rows — the same RMETA_ATTR_* shape a class
        // or method site has, so ReflectionParameter::getAttributes() reuses the
        // reader ReflectionMethod already uses.
        if ($name === '__mc_refl_param_nattrs')       { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_NATTRS_OFFSET, false); }
        if ($name === '__mc_refl_param_attrs')        { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_ATTRS_OFFSET, true); }
        // The parameter's default-value factory, 0 when it has none. Called
        // through `__mc_refl_call0`, exactly as a class-constants factory is.
        if ($name === '__mc_refl_param_deffn')        { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_PARAM_DEFFN_OFFSET, true); }
        if ($name === '__mc_refl_prow')               { return $this->biMcReflProw($args); }
        if ($name === '__mc_refl_prow_type')          { return $this->emitReflFieldI64($args, 0, true); }
        if ($name === '__mc_refl_prop_getter')        { return $this->emitReflFieldI64($args, 8, true); }
        if ($name === '__mc_refl_prop_setter')        { return $this->emitReflFieldI64($args, 16, true); }
        if ($name === '__mc_refl_call1')              { return $this->biMcReflCall1($args); }
        if ($name === '__mc_refl_prop_set')           { return $this->biMcReflPropSet($args); }
        if ($name === '__mc_refl_row_at')            { return $this->biMcReflRowAt($args); }
        if ($name === '__mc_refl_nconsts')            { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_NCONSTS_OFFSET, false); }
        if ($name === '__mc_refl_consts_base')        { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_CONSTS_OFFSET, true); }
        if ($name === '__mc_refl_nprops')             { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_NPROPS_OFFSET, false); }
        if ($name === '__mc_refl_props_base')         { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_PROPS_OFFSET, true); }
        if ($name === '__mc_refl_nmethods')           { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_NMETHODS_OFFSET, false); }
        if ($name === '__mc_refl_methods_base')       { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_METHODS_OFFSET, true); }
        if ($name === '__mc_refl_row_name')           { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ROW_NAME_OFFSET, true, \Compile\MemoryAbi::RMETA_ROW_SIZE); }
        if ($name === '__mc_refl_class_nattrs')       { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_NATTRS_OFFSET, false); }
        if ($name === '__mc_refl_class_attrs')        { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ATTRS_OFFSET, true); }
        if ($name === '__mc_refl_row_flags')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_FLAGS_OFFSET, false); }
        if ($name === '__mc_refl_row_nattrs')         { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_NATTRS_OFFSET, false); }
        if ($name === '__mc_refl_row_attrs')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_ATTRS_OFFSET, true); }
        if ($name === '__mc_refl_attr_name')          { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_NAME_OFFSET, true, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_attr_args')          { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_ARGS_OFFSET, true, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_attr_new')           { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_NEW_OFFSET, true, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_attr_target')        { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_TARGET_OFFSET, false, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_attr_repeated')      { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_REPEATED_OFFSET, false, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_attr_err')           { return $this->emitReflParamField($args, \Compile\MemoryAbi::RMETA_ATTR_ERR_OFFSET, true, \Compile\MemoryAbi::RMETA_ATTR_SIZE); }
        if ($name === '__mc_refl_call0')              { return $this->biMcReflCall0($args); }
        if ($name === '__mc_refl_doc_fn')             { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_DOC_FN_OFFSET, true); }
        if ($name === '__mc_refl_file_fn')            { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_FILE_FN_OFFSET, true); }
        if ($name === '__mc_refl_consts_fn')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_CONSTS_FN_OFFSET, true); }
        if ($name === '__mc_refl_ifaces_fn')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_IFACES_FN_OFFSET, true); }
        if ($name === '__mc_refl_row_rettype')        { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_RETTYPE_OFFSET, true); }
        if ($name === '__mc_refl_row_declclass')     { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_DECLCLASS_OFFSET, true); }
        if ($name === '__mc_refl_row_tramp')          { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_TRAMP_OFFSET, true); }
        if ($name === '__mc_refl_fn_find')            { return $this->biMcReflFnFind($args); }
        if ($name === '__mc_clo_view')                { return $this->biMcCloView($args); }
        if ($name === '__mc_refl_clo_find')           { return $this->biMcReflCloFind($args); }
        if ($name === '__mc_refl_row_caps')           { return $this->emitReflFieldI64($args, \Compile\MemoryAbi::RMETA_ROW_CAPS_OFFSET, true); }
        if ($name === '__mc_refl_caps_count')         { return $this->emitReflFieldI64($args, 0, false); }
        if ($name === '__mc_refl_caps_name')          { return $this->emitReflParamField($args, 0, true, \Compile\MemoryAbi::RMETA_CAP_ENTRY_SIZE); }
        if ($name === '__mc_refl_caps_kind')          { return $this->emitReflParamField($args, 8, false, \Compile\MemoryAbi::RMETA_CAP_ENTRY_SIZE); }
        if ($name === '__mc_refl_clo_cap')            { return $this->biMcReflCloCap($args); }
        if ($name === '__mc_refl_clo_this')           { return $this->biMcReflCloThis($args); }
        if ($name === 'var_dump')                     { return $this->biVarDump($args); }
        if ($name === '__mir_object_class_id')          { return $this->biObjectClassId($args); }
        if ($name === '__mir_prop_inited')             { return $this->biPropInited($args); }
        if ($name === '__mir_init_map_ptr')            { return $this->biInitMap($args, true); }
        if ($name === '__mir_init_map_words')          { return $this->biInitMap($args, false); }
        if ($name === '__mir_enum_name')              { return $this->biEnumName($args); }
        if ($name === 'get_class')                    { return $this->biGetClass($args); }
        if ($name === 'array_keys') {
            return \count($args) >= 2 ? $this->biArrayKeysSearch($args) : $this->biArrayKeys($args);
        }
        if ($name === 'debug_backtrace')              { return $this->biDebugBacktrace($args); }
        if ($name === 'array_first' && \count($args) === 1)     { return $this->biArrayEndpoint($args, false, false); }
        if ($name === 'array_last' && \count($args) === 1)      { return $this->biArrayEndpoint($args, true, false); }
        if ($name === 'array_is_list' && \count($args) === 1) { return $this->biArrayIsList($args); }
        if ($name === '__mc_array_has_refs' && \count($args) === 1) { return $this->biArrayHasRefs($args); }
        if ($name === '__mc_array_reindex' && \count($args) === 1) { return $this->biArrayReindex($args); }
        if ($name === '__mc_list_range_into' && \count($args) === 5) { return $this->biListRangeInto($args); }
        if ($name === 'range' && InlineClosures::rangeIntShape($args)) { return $this->biRangeInt($args); }
        if ($name === '__mc_sort_native' && \count($args) === 1) { return $this->biSortNative($args); }
        if ($name === '__mc_sort_assoc' && \count($args) === 3) { return $this->biSortNative($args); }
        if ($name === '__mc_int_seq' && \count($args) === 3) { return $this->biIntSeq($args); }
        if ($name === '__mc_fast_list' && \count($args) === 1) { return $this->biFastList($args); }
        if ($name === '__mc_fast_cat' && \count($args) === 1) { return $this->biFastCat($args); }
        if ($name === '__mc_list_cat_into' && \count($args) === 2) { return $this->biListCatInto($args); }
        if ($name === '__mc_weak_arm' && $args === []) { return $this->biWeakArm(); }
        if (\strncmp($name, '__mc_nbuf_', 10) === 0) {
            $nbufSig = \Compile\Mir\RuntimeLibrary::nbufSig(\substr($name, 10));
            if (\strlen($nbufSig) === \count($args) + 1) { return $this->biNbuf('nbuf', \substr($name, 10), $nbufSig, $args); }
        }
        if (\strncmp($name, '__mc_hmap_', 10) === 0) {
            $hmapSig = \Compile\Mir\RuntimeLibrary::hmapSig(\substr($name, 10));
            if (\strlen($hmapSig) === \count($args) + 1) {
                $fast = $this->emitHmapBuiltin(\substr($name, 10), $args);
                if ($fast !== null) { return $fast; }
                return $this->biNbuf('hmap', \substr($name, 10), $hmapSig, $args);
            }
        }
        if ($name === '__mc_obj_from_addr' && \count($args) === 1) { return $this->biObjFromAddr($args); }
        if ($name === 'array_key_first' && \count($args) === 1) { return $this->biArrayEndpoint($args, false, true); }
        if ($name === 'current' && \count($args) === 1) { return $this->biArrayCursor($args, 'current'); }
        if ($name === 'pos' && \count($args) === 1)     { return $this->biArrayCursor($args, 'current'); }
        if ($name === 'key' && \count($args) === 1)     { return $this->biArrayCursor($args, 'key'); }
        if ($name === 'next' && \count($args) === 1)    { return $this->biArrayCursor($args, 'next'); }
        if ($name === 'prev' && \count($args) === 1)    { return $this->biArrayCursor($args, 'prev'); }
        if ($name === 'reset' && \count($args) === 1)   { return $this->biArrayCursor($args, 'reset'); }
        if ($name === 'end' && \count($args) === 1)     { return $this->biArrayCursor($args, 'end'); }
        if ($name === 'array_key_last' && \count($args) === 1)  { return $this->biArrayEndpoint($args, true, true); }
        if ($name === 'array_values') {
            $vt = $args[0]->type;
            if ($vt->kind === Type::KIND_CELL) { return $this->biArrayValues($args, null); }
            if ($vt->kind === Type::KIND_ARRAY && $vt->element !== null
                && $this->isConcreteCellKind($vt->element->kind)) {
                return $this->biArrayValues($args, $vt->element);
            }
            return null;
        }
        if ($name === 'array_pop')                    { return $this->biArrayPop($c); }
        if ($name === 'array_shift')                  { return $this->biArrayShift($c); }
        if ($name === 'array_unshift')                { return $this->biArrayUnshift($c); }
        if ($name === 'addslashes')                   { return $this->biAddslashes($args); }
        if ($name === 'strrev' && \count($args) === 1) { return $this->biStrrev($args); }
        // ONE argument only. The builtin reads args[0] and nothing else, so
        // firing it on `__mc_json_escape($s, $flags)` would drop the flags
        // silently — a builtin shadowing its own bootstrap body with WEAKER
        // semantics, which is how the compiled-PHP encoder came to behave as if
        // JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE were always set.
        if ($name === '__mc_json_escape' && \count($args) === 1) { return $this->biJsonEscape($args); }
        if ($name === '__mc_json_ser' && \count($args) === 1) { return $this->biJsonSer($args); }
        if ($name === '__mc_json_encode_native' && \count($args) === 3) { return $this->biJsonEncodeNative($args); }
        if ($name === '__mc_ser_native' && \count($args) === 1) { return $this->biSerNative($args); }
        if ($name === '__mc_unser_native' && \count($args) === 1) { return $this->biUnserNative($args); }
        if ($name === '__mc_unser_ok' && \count($args) === 0) { return $this->biUnserOk(); }
        if ($name === 'json_encode' && $this->jsonInline($args, 3, false)) { return $this->biJsonEncode($args); }
        if ($name === 'json_decode' && $this->jsonInline($args, 4, true)
            && $this->jsonDepthOk($args, 2)) { return $this->biJsonDecode($args); }
        if ($name === 'json_validate' && $this->jsonInline($args, 3, false) && $this->jsonDepthOk($args, 1)
            && \in_array(Node::literalInt($args[2] ?? null) ?? 0, [0, 1048576], true)
            && (!isset($args[2]) || Node::literalInt($args[2]) !== null)) { return $this->biJsonValidate($args); }
        if ($name === '__mir_str_replace_one' && \count($args) === 3) { return $this->biStrReplaceOne($args); }
        if (($name === '__mc_url_encode' || $name === '__mc_url_decode') && \count($args) === 2) { return $this->biUrlCodec($args, $name === '__mc_url_encode' ? '__mir_url_enc' : '__mir_url_dec'); }
        if ($name === 'substr_count' && $this->substrCountPlain($args)) { return $this->biSubstrCount($args); }
        if ($name === 'getenv')                       { return $this->biGetenv($args); }
        if ($name === 'putenv')                       { return $this->biPutenv($args); }
        if ($name === 'get_object_vars')              { return $this->biGetObjectVars($args); }
        if ($name === 'var_export')                   { return $this->biVarExport($args); }
        // Reflection Tier-1: compile-time class queries folded from the static
        // class/enum table — no runtime metadata. Fold ONLY when the class (+
        // member name) is statically known (obj<C> type / string literal);
        // a dynamic arg conservatively folds to the not-found answer.
        if ($name === 'class_exists')                 { return $this->biClassExists($args, 'class'); }
        if ($name === 'class_alias')                  { return $this->biClassAlias($args); }
        if ($name === 'enum_exists')                  { return $this->biClassExists($args, 'enum'); }
        if ($name === 'interface_exists')             { return $this->biClassExists($args, 'interface'); }
        if ($name === 'trait_exists')                 { return $this->biClassExists($args, 'trait'); }
        if ($name === 'method_exists')                { return $this->biMethodExists($args); }
        if ($name === '__mir_callable_method_exists') { return $this->biMethodExistsDynamic($args, true); }
        if ($name === 'property_exists')              { return $this->biPropertyExists($args); }
        // The third argument is `allow_string`, and php gives the two functions
        // OPPOSITE defaults: is_a false, is_subclass_of true.
        if ($name === 'is_a')                         { return $this->biIsA($args, false, $this->allowStringArg($args, false)); }
        if ($name === 'is_subclass_of')               { return $this->biIsA($args, true, $this->allowStringArg($args, true)); }
        if ($name === 'get_parent_class')             { return $this->biGetParentClass($args); }
        if ($name === 'get_class_methods')            { return $this->biGetClassMethods($args); }
        return null;
    }

    /** @param Node[] $args */
    /**
     * NaN-box `$this->lastValue` (current type $t) into a tagged cell;
     * result i64 left in lastValue. Returns the IR.
     */
    /**
     * `__mir_enum_name($v)` — internal, called from the var_dump object prelude.
     * If the cell `$v` is an enum-case singleton, return its "<Enum>::<Case>"
     * string (so var_dump renders `enum(Enum::Case)`); else the empty string.
     * Reads the object's class descriptor (data+0 → class_id) and matches it
     * against each enum's stable class_id, then indexes `<Enum>__fqns[ordinal]`.
     * @param Node[] $args
     */
    private function biEnumName(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $cell = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca ptr\n";
        $out .= '  store ptr ' . $this->strSymBytes('@.cstr.empty') . ', ptr ' . $res . "\n";
        $out .= $this->cellTagIr($cell);
        $tag = $this->cellTagReg;
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ", 8\n";
        $objL = $this->ssa->allocLabel('en.obj');
        $doneL = $this->ssa->allocLabel('en.done');
        $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $doneL . "\n";
        $out .= $objL . ":\n";
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = and i64 ' . $cell . ", 281474976710655\n";
        $dp = $this->ssa->allocReg();
        $out .= '  ' . $dp . ' = inttoptr i64 ' . $m . " to ptr\n";
        $descI = $this->ssa->allocReg();
        $out .= '  ' . $descI . ' = load i64, ptr ' . $dp . "\n";
        $descP = $this->ssa->allocReg();
        $out .= '  ' . $descP . ' = inttoptr i64 ' . $descI . " to ptr\n";
        $cid = $this->ssa->allocReg();
        $out .= '  ' . $cid . ' = load i64, ptr ' . $descP . "\n";
        foreach ($this->enums as $ename => $ed) {
            $ct = (string)\count($ed->caseNames);
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $cid . ', ' . (string)$ed->classId . "\n";
            $hitL = $this->ssa->allocLabel('en.hit');
            $nextL = $this->ssa->allocLabel('en.next');
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $og = $this->ssa->allocReg();
            $out .= '  ' . $og . ' = getelementptr i8, ptr ' . $dp . ", i64 16\n";
            $ord = $this->ssa->allocReg();
            $out .= '  ' . $ord . ' = load i64, ptr ' . $og . "\n";
            $fg = $this->ssa->allocReg();
            $out .= '  ' . $fg . ' = getelementptr [' . $ct . ' x ptr], ptr @' . $this->mangle($ename) . '__fqns, i64 0, i64 ' . $ord . "\n";
            $fp = $this->ssa->allocReg();
            $out .= '  ' . $fp . ' = load ptr, ptr ' . $fg . "\n";
            $out .= '  store ptr ' . $fp . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $doneL . "\n";
            $out .= $nextL . ":\n";
        }
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load ptr, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** Return an object's exact runtime class_id, or zero for non-objects. */
    /**
     * `__mir_prop_inited($o, 'p'): bool` — has typed property `p` of the object
     * been written ({@see \Compile\MemoryAbi::INIT_MAP_SLOT_BYTES})? True for a
     * property no init bit tracks. The generated var_dump / print_r / serialize /
     * var_export walkers ask it before they read a slot php starts uninitialized.
     * @param Node[] $args
     */
    private function biPropInited(array $args): string
    {
        $prop = $args[1]->kind === Node::KIND_STRING_CONST ? (string)$args[1]->value : '';
        $cls = $args[0]->type->kind === Type::KIND_OBJ ? \ltrim((string)($args[0]->type->class ?? ''), '\\') : '';
        $cd = ($cls !== '' && isset($this->classes[$cls])) ? $this->classes[$cls] : null;
        if ($cd === null || $prop === '' || $cd->initMapBit($prop) < 0) {
            $this->lastValue = '1';
            $this->lastValueType = 'i64';
            return '';
        }
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToPtr();
        $ini = $this->emitInitTest($this->lastValue, $cd, $prop, $cd->propertyOffset($prop), '', $out);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = zext i1 ' . $ini . " to i64\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mir_init_map_ptr($o)` the address of the object's init bitmap, `__mir_init_map_words($o)`
     * its length; 0 for a class without one. By runtime class: lazy objects are made through a
     * base-typed reflection call.
     * @param Node[] $args
     */
    private function biInitMap(array $args, bool $wantPtr): string
    {
        $out = $this->emitObjPtrOf($args[0]);
        $p = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n  store i64 0, ptr " . $res . "\n";
        $out .= $this->emitLoadClassId($p);
        $end = $this->ssa->allocLabel('imap.end');
        $switch = '  switch i64 ' . $this->classIdReg . ', label %' . $end . " [\n";
        $bodies = '';
        foreach ($this->classes as $cd) {
            if ($cd->initMapWords <= 0) { continue; }
            $l = $this->ssa->allocLabel('imap.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $l . "\n";
            $bodies .= $l . ":\n";
            if ($wantPtr) {
                $g = $this->ssa->allocReg();
                $i = $this->ssa->allocReg();
                $bodies .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $p . ', i64 ' . (string)$cd->initMapOffset . "\n";
                $bodies .= '  ' . $i . ' = ptrtoint ptr ' . $g . " to i64\n";
                $bodies .= '  store i64 ' . $i . ', ptr ' . $res . "\n";
            } else {
                $bodies .= '  store i64 ' . (string)$cd->initMapWords . ', ptr ' . $res . "\n";
            }
            $bodies .= '  br label %' . $end . "\n";
        }
        $out .= $switch . "  ]\n" . $bodies . $end . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = load i64, ptr ' . $res . "\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * @param Node[] $args
     */
    private function biObjectClassId(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $cell = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $out .= $this->cellTagIr($cell);
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
        $objL = $this->ssa->allocLabel('cid.obj');
        $doneL = $this->ssa->allocLabel('cid.done');
        $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $doneL . "\n";
        $out .= $objL . ":\n";
        $masked = $this->ssa->allocReg();
        $out .= '  ' . $masked . ' = and i64 ' . $cell . ", 281474976710655\n";
        $objp = $this->ssa->allocReg();
        $out .= '  ' . $objp . ' = inttoptr i64 ' . $masked . " to ptr\n";
        $descI = $this->ssa->allocReg();
        $out .= '  ' . $descI . ' = load i64, ptr ' . $objp . "\n";
        $descP = $this->ssa->allocReg();
        $out .= '  ' . $descP . ' = inttoptr i64 ' . $descI . " to ptr\n";
        $cid = $this->ssa->allocReg();
        $out .= '  ' . $cid . ' = load i64, ptr ' . $descP . "\n";
        $out .= '  store i64 ' . $cid . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }
    /**
     * Box for a slot that must be SELF-DESCRIBING without changing what it
     * holds: tag the value, never rebuild it.
     *
     * {@see boxToCell} rebuilds a homogeneous array with every element boxed,
     * which is right when the consumer walks the elements as cells (var_dump,
     * json_encode, a `mixed` field) and WRONG when the value is merely passing
     * through a carrier — the elements' repr changes under readers that still
     * take the raw path. That is what sank the two earlier attempts at boxing
     * `yield`: symfony's Table went from denormal cells to blank ones, `implode`
     * over a yielded row returned '' and `count()` on one faulted.
     *
     * Here the payload is untouched, so unboxing at the consumer hands back
     * exactly the word that would have been stored raw — a generator with a
     * concrete element type round-trips to a no-op, and only an erased or
     * cell-typed channel changes behaviour.
     */
    private function boxToCellShallow(Type $t): string
    {
        if ($t->isVec() || $t->isAssoc() || $t->isArray()) {
            $this->rt->needsTagged = true;
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($t->kind === Type::KIND_UNKNOWN) { return $this->boxUnknownShallowIr(); }
        return $this->boxToCell($t);
    }

    /**
     * Tag an ERASED i64 carrier when — and only when — the runtime can say what
     * it is. `boxToCell` sends KIND_UNKNOWN to `__manticore_box_int`, which
     * mis-tags an object or an array as an integer; the honest answer is to
     * probe.
     *
     * Already NaN-boxed passes through. A raw word is only identifiable as a
     * CONTAINER: the allocator stamps a magic at `ptr-8`, and nothing does for a
     * raw string vs a raw int ({@see biIsType} says the same). An unidentifiable
     * word is left exactly as it is — which is today's behaviour for the whole
     * erased case, so this only ever adds information.
     *
     * The pointer bounds are the house predicate ({@see plausiblePtrIr}).
     */
    private function boxUnknownShallowIr(): string
    {
        // ONE copy per module, CALLED. The body reads ONE i64 and nothing
        // else — no class table, no site metadata — and it was spliced at
        // every erased boxing site: `bx.*` was 119.1 MB across 2.9M lines of
        // a 1.46 GB symfony-demo T5 module.
        //
        // `noinline` WITHOUT `optnone`, unlike the reflective dispatchers:
        // those are cold by construction, this one is not, so the single body
        // is worth optimizing even though the call must not be inlined back
        // into its callers.
        $this->rt->needsTagged = true;
        $out = $this->coerceToI64();
        $v = $this->lastValue;
        $this->needsBoxUnknownFn = true;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @' . $this->mirHelperSym('__mir_box_unknown')
              . '(i64 ' . $v . ")\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellProbed($this->lastValue);
        return $ret;
    }

    /**
     * A RAW container word the probe just wrapped into an array / object cell:
     * the erased slot says nothing about who owns it (a foreach value is a
     * borrow), and the new cell is dropped by its receiver. Take the +1 that
     * drop gives back — at worst one leaked reference, never a stolen one.
     * An already-tagged word or a scalar comes back unchanged or reference-free.
     */
    private function retainIfProbeBoxed(string $raw, string $boxed): string
    {
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $c = $this->ssa->allocReg();
        $yes = $this->ssa->allocLabel('bxr.own');
        $end = $this->ssa->allocLabel('bxr.end');
        return '  ' . $c . ' = icmp ne i64 ' . $boxed . ', ' . $raw . "\n"
            . '  br i1 ' . $c . ', label %' . $yes . ', label %' . $end . "\n"
            . $yes . ":\n  call void @__mir_cell_retain(i64 " . $boxed . ")\n"
            . '  br label %' . $end . "\n" . $end . ":\n";
    }

    /** The one shared body {@see boxUnknownShallowIr} calls. */
    private function emitBoxUnknownFn(): string
    {
        $this->ssa->reset();
        $body = $this->boxUnknownShallowInlineIr('%bxf.v');
        return 'define linkonce_odr i64 @' . $this->mirHelperSym('__mir_box_unknown')
            . "(i64 %bxf.v) noinline {\nentry:\n" . $body . '  ret i64 ' . $this->lastValue . "\n}\n\n";
    }

    private function boxUnknownShallowInlineIr(string $v): string
    {
        $this->rt->needsTagged = true;
        $out = '';
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 ' . $v . ', ptr ' . $slot . "\n";
        $rawL = $this->ssa->allocLabel('bx.raw');
        $probeL = $this->ssa->allocLabel('bx.probe');
        $arrL = $this->ssa->allocLabel('bx.arr');
        $objL = $this->ssa->allocLabel('bx.obj');
        $endL = $this->ssa->allocLabel('bx.end');
        // The INTEGER answer, for a word that is neither already boxed nor a
        // recognisable container: box_int's own 48-bit fit test decides. A raw
        // DOUBLE fails it (its exponent bits make it huge) and is left alone —
        // an untagged double already IS a valid cell — and so does a tagged
        // word, which never reaches here. Without this arm every erased int
        // crossing into a cell channel arrived as a denormal double
        // (`fact()`'s result through a `mixed` return).
        $ish = $this->ssa->allocReg();
        $out .= '  ' . $ish . ' = shl i64 ' . $v . ", 16\n";
        $ise = $this->ssa->allocReg();
        $out .= '  ' . $ise . ' = ashr i64 ' . $ish . ", 16\n";
        $isInt = $this->ssa->allocReg();
        $out .= '  ' . $isInt . ' = icmp eq i64 ' . $ise . ', ' . $v . "\n";
        // box_int only on a word that FITS: called unconditionally (its answer
        // then dropped by a select), a tagged word or a wide raw int took its
        // heap arm and leaked the 8-byte box on every pass-through.
        $biL = $this->ssa->allocLabel('bx.int');
        $nbL = $this->ssa->allocLabel('bx.noint');
        $bjL = $this->ssa->allocLabel('bx.intj');
        $out .= '  br i1 ' . $isInt . ', label %' . $biL . ', label %' . $nbL . "\n";
        $out .= $biL . ":\n";
        $bi = $this->ssa->allocReg();
        $out .= '  ' . $bi . ' = call i64 @__manticore_box_int(i64 ' . $v . ")\n";
        $out .= '  br label %' . $bjL . "\n";
        $out .= $nbL . ":\n";
        $out .= '  br label %' . $bjL . "\n";
        $out .= $bjL . ":\n";
        $intB = $this->ssa->allocReg();
        $out .= '  ' . $intB . ' = phi i64 [ ' . $bi . ', %' . $biL . ' ], [ ' . $v . ', %' . $nbL . " ]\n";
        // "Already a cell" = the NaN header AND a tag nibble the ABI assigns
        // (1..8): a raw negative int carries the header too (nibble 15) and
        // must still take the integer arm.
        $hdr = $this->ssa->allocReg();
        $out .= '  ' . $hdr . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $v . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $sh . ", 15\n";
        $lo = $this->ssa->allocReg();
        $out .= '  ' . $lo . ' = icmp uge i64 ' . $nib . ", 1\n";
        $hiN = $this->ssa->allocReg();
        $out .= '  ' . $hiN . ' = icmp ule i64 ' . $nib . ", 8\n";
        $rng = $this->ssa->allocReg();
        $out .= '  ' . $rng . ' = and i1 ' . $lo . ', ' . $hiN . "\n";
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = and i1 ' . $hdr . ', ' . $rng . "\n";
        $out .= '  br i1 ' . $isBox . ', label %' . $endL . ', label %' . $rawL . "\n";
        $out .= $rawL . ":\n";
        $out .= '  store i64 ' . $intB . ', ptr ' . $slot . "\n";
        $out .= $this->plausiblePtrIr($v);
        $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $probeL
              . ', label %' . $endL . "\n";
        $out .= $probeL . ":\n";
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = inttoptr i64 ' . $v . " to ptr\n";
        $tp = $this->ssa->allocReg();
        $out .= '  ' . $tp . ' = getelementptr inbounds i8, ptr ' . $rp . ", i64 -8\n";
        $tw = $this->ssa->allocReg();
        $out .= '  ' . $tw . ' = load i64, ptr ' . $tp . "\n";
        $isArr = $this->magicMatchIr($tw, [\Compile\MemoryAbi::ARRAY_TAG_MAGIC,
            \Compile\MemoryAbi::ARRAY_TAG_ARENA, \Compile\MemoryAbi::ASSOC_TAG_MAGIC]);
        $out .= $this->magicMatchOut;
        $out .= '  br i1 ' . $isArr . ', label %' . $arrL . ', label %' . $objL . "\n";
        $out .= $arrL . ":\n";
        $ab = $this->ssa->allocReg();
        $out .= '  ' . $ab . ' = call i64 @__manticore_box_array(ptr ' . $rp . ")\n";
        $out .= '  store i64 ' . $ab . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $objL . ":\n";
        $isObj = $this->magicMatchIr($tw, [\Compile\MemoryAbi::RC_TAG_MAGIC,
            \Compile\MemoryAbi::ENUM_TAG_MAGIC, \Compile\MemoryAbi::STRUCT_TAG_MAGIC]);
        $out .= $this->magicMatchOut;
        $ob = $this->ssa->allocReg();
        $out .= '  ' . $ob . ' = call i64 @__manticore_box_object(ptr ' . $rp . ")\n";
        $sel = $this->ssa->allocReg();
        $out .= '  ' . $sel . ' = select i1 ' . $isObj . ', i64 ' . $ob . ', i64 ' . $intB . "\n";
        $out .= '  store i64 ' . $sel . ', ptr ' . $slot . "\n";
        // A closure env has a plain rc at -8 and CLOSURE_TAG_MAGIC at -32; it is
        // boxed the way a closure literal is (tag 8). Left to the int arm, a raw
        // env from `$a->bindTo(null)` became an INT cell and lost `instanceof
        // Closure`. -32 is read only when -8 carried no allocator magic.
        $cloChk = $this->ssa->allocLabel('bx.clochk');
        $hi = $this->ssa->allocReg();
        $out .= '  ' . $hi . ' = lshr i64 ' . $tw . ", 48\n";
        $anyMagic = $this->ssa->allocReg();
        $out .= '  ' . $anyMagic . ' = icmp eq i64 ' . $hi . ', '
              . (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48) . "\n";
        $out .= '  br i1 ' . $anyMagic . ', label %' . $endL . ', label %' . $cloChk . "\n";
        $out .= $cloChk . ":\n";
        $cp = $this->ssa->allocReg();
        $out .= '  ' . $cp . ' = getelementptr inbounds i8, ptr ' . $rp . ', i64 '
              . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
        $cw = $this->ssa->allocReg();
        $out .= '  ' . $cw . ' = load i64, ptr ' . $cp . "\n";
        $cwm = $this->ssa->allocReg();
        $out .= '  ' . $cwm . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
        $isClo = $this->ssa->allocReg();
        $out .= '  ' . $isClo . ' = icmp eq i64 ' . $cwm . ', '
              . (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC . "\n";
        // A Generator frame (string-shaped header, GENERATOR_TAG_MAGIC@-24) is an
        // object too; left as an int it was never counted, so a cell holding the
        // generator a closure returned leaked it.
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr inbounds i8, ptr ' . $rp . ", i64 -24\n";
        $gw = $this->ssa->allocReg();
        $out .= '  ' . $gw . ' = load i64, ptr ' . $gp . "\n";
        $isGen = $this->ssa->allocReg();
        $out .= '  ' . $isGen . ' = icmp eq i64 ' . $gw . ', ' . (string)\Compile\MemoryAbi::GENERATOR_TAG_MAGIC . "\n";
        $isObjLike = $this->ssa->allocReg();
        $out .= '  ' . $isObjLike . ' = or i1 ' . $isClo . ', ' . $isGen . "\n";
        $cb = $this->ssa->allocReg();
        $out .= '  ' . $cb . ' = select i1 ' . $isObjLike . ', i64 ' . $ob . ', i64 ' . $intB . "\n";
        $out .= '  store i64 ' . $cb . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
        return $this->finishI64($out, $r);
    }

    /** `tw == m0 || tw == m1 || …` — returns the i1 reg; the IR is left in the
     *  host's {@see EmitLlvm::$magicMatchOut} (no by-ref out-param — that pattern
     *  miscompiles under self-host, {@see plausiblePtrIr}).
     *  @param int[] $magics */
    private function magicMatchIr(string $tw, array $magics): string
    {
        $out = '';
        $prev = '';
        foreach ($magics as $magic) {
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $tw . ', ' . (string)$magic . "\n";
            if ($prev === '') { $prev = $eq; continue; }
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $prev . ', ' . $eq . "\n";
            $prev = $or;
        }
        $this->magicMatchOut = $out;
        return $prev;
    }

    /** True when `$t` is an enum-case type — an OBJ type whose class is an enum,
     *  and so travels as an ORDINAL, not as an object pointer. */
    private function isEnumType(Type $t): bool
    {
        return $t->kind === Type::KIND_OBJ && $t->class !== null && isset($this->enums[$t->class]);
    }

    /**
     * An array holding enum ORDINALS, at any nesting depth. An ordinal has no
     * element hint ({@see EmitLlvmArrays::elementHintCodeForType}), so the buffer
     * is not self-describing: a reader that knows only the hint decodes a tag-0
     * word (`float(5.0E-324)`, #513).
     */
    private function holdsEnumOrdinals(Type $t): bool
    {
        if (!$t->isArray() || $t->element === null) { return false; }
        return $this->isEnumType($t->element) || $this->holdsEnumOrdinals($t->element);
    }

    /**
     * `$val` holds enum ordinals and crosses into a bare-`array` slot — erased
     * (`KIND_UNKNOWN`) or with an unknown element — whose every reader decodes
     * by the buffer's hint.
     */
    private function enumOrdinalsIntoErased(Type $val, ?Type $slot): bool
    {
        if ($slot === null || !$this->holdsEnumOrdinals($val)) { return false; }
        if ($slot->kind === Type::KIND_UNKNOWN) { return true; }
        return $slot->isArray() && $slot->element !== null && $slot->element->kind === Type::KIND_UNKNOWN;
    }

    /**
     * Rebuild the enum-ordinal array in lastValue into a FRESH cell-element
     * array, each ordinal resolved to its singleton, left raw on the i64
     * carrier. An owned-temp source is consumed ({@see boxToCell}).
     */
    private function rebuildEnumOrdinals(Node $value): string
    {
        $out = $this->boxToCell($value->type, $value);
        $out .= $this->unboxCellToType(Type::vec(Type::unknown()));
        return $out . $this->coerceToI64();
    }

    /**
     * IR loading enum `$cls`'s per-case singleton object for the ordinal in
     * register `$ord`; the object POINTER register is written to `$ptrReg`.
     *
     * The ONE owner of "an enum ordinal becomes an object": `boxToCell` boxes a
     * scalar enum value with it, and the cell-array rebuild boxes each ELEMENT
     * with it. The rebuild used to `box_object` the raw word, so an enum case
     * inside an array reached var_dump as tag-8-payload-0 — it printed NULL and
     * then dereferenced null.
     */
    private function emitEnumSingletonPtr(string $cls, string $ord, string &$ptrReg): string
    {
        $tbl = '@' . $this->mangle($cls) . '__cases';
        $ct = (string)\count($this->enums[$cls]->caseNames);
        $g = $this->ssa->allocReg();
        $out = '  ' . $g . ' = getelementptr [' . $ct . ' x i64], ptr ' . $tbl . ', i64 0, i64 ' . $ord . "\n";
        $dp = $this->ssa->allocReg();
        $out .= '  ' . $dp . ' = load i64, ptr ' . $g . "\n";
        $pp = $this->ssa->allocReg();
        $out .= '  ' . $pp . ' = inttoptr i64 ' . $dp . " to ptr\n";
        $ptrReg = $pp;
        return $out;
    }

    /**
     * Box the value in lastValue to a NaN-tagged cell.
     *
     * `$src` is the NODE that produced it, when the caller has it. It is used
     * for exactly one thing: a concrete-element array is REBUILT here into a
     * fresh cell array, and if the source was an owned temp it must be released
     * ({@see EmitLlvm::cellifySourceFlavor}). Passing it is optional only
     * because a handful of sites box a synthesized value with no node; every
     * site that has one should pass it, or that source leaks.
     */
    /**
     * Drop the array {@see boxToCell} REBUILT for a read-only consumer.
     *
     * Boxing a concrete-element vec/assoc is not a tag change: it walks the
     * source into a FRESH cell-array that co-owns every element it took
     * ({@see emitAssocToCellArrayUnified}). A consumer that only reads the cell
     * — json_encode, print_r, var_export, implode — keeps nothing, so that
     * whole rebuilt tree is dead the moment the call returns, and dropping it
     * is what the +1 was for. `json_encode` of a 2000-row list leaked **337 KB
     * per call** without this; a flat `vec[int]` of the same length, 16 KB.
     *
     * Anything else answers '': an already-CELL argument boxes to itself (a
     * borrow of the caller's value), a bare `array` (unknown element) is the
     * same pointer re-tagged, and a scalar box allocates nothing — dropping any
     * of those frees a value the caller still owns. `__mir_cell_drop` is
     * tag-dispatched, so it stays correct for whichever of the two array
     * flavors the rebuild produced.
     */
    private function cellBoxTempDrop(Type $t, string $cellReg, ?Node $src = null): string
    {
        if ($t->kind === Type::KIND_CELL) {
            // An already-a-cell argument is a borrow of the caller's value —
            // unless it is a FRESH +1 (a call returning `mixed`, a normalized
            // conditional…): nobody owns that but this site, and the callee only
            // co-owns what it keeps. `__mir_cell_drop` is tag-dispatched.
            if ($src === null || $this->freshRcArgFlavor($src) !== 'cell') { return ''; }
            $this->rt->needsRc = true;
            $this->rt->needsStrRc = true;
            return '  call void @__mir_cell_drop(i64 ' . $cellReg . ")\n";
        }
        // An INT box is the call site's own: inline it owns nothing, past the
        // 48-bit form it is a counted heap block ({@see
        // \Compile\MemoryAbi::CELL_TAG_BIGINT}) the callee co-owns if it keeps it.
        if ($t->kind === Type::KIND_INT) { return $this->rcReleaseReg($cellReg, 'cell'); }
        // ★ A STRING box allocates NOTHING — it re-tags the same pointer — so a
        // FRESH temp handed to a cell-taking builtin has no owner but this call
        // site: `json_encode($s . $i)` / `print_r($a . $b)` leaked the whole
        // argument, 375 B a call and every json bench row. Untag before the
        // release: the cell reg carries the tag bits in the high half.
        if ($t->kind === Type::KIND_STRING) {
            if ($src === null || !$this->isFreshStringTemp($src)) { return ''; }
            $this->rt->needsStrRc = true;
            $raw = $this->ssa->allocReg();
            $p = $this->ssa->allocReg();
            return '  ' . $raw . ' = and i64 ' . $cellReg . ", 281474976710655\n"
                 . '  ' . $p . ' = inttoptr i64 ' . $raw . " to ptr\n"
                 . '  call void @__mir_rc_release_str(ptr ' . $p . ")\n";
        }
        // …and so does an OBJECT box: the same pointer under the object tag. A
        // fresh one (`new`, a call's +1) handed to a `mixed` parameter had no
        // owner but this site — `$fixed->offsetSet($i, new Token($t))` kept
        // every token of every file php-cs-fixer ever tokenized.
        if ($t->kind === Type::KIND_OBJ) {
            if ($src === null) { return ''; }
            // A fresh closure env (a literal, a call's +1) boxes the same way:
            // `set_error_handler(fn () => …)` kept one env per call.
            if ($this->isClosureValueType($t)) {
                if ($this->freshRcArgFlavor($src) !== 'closure') { return ''; }
                $raw = $this->ssa->allocReg();
                return '  ' . $raw . ' = and i64 ' . $cellReg . ", 281474976710655\n"
                     . $this->rcReleaseReg($raw, 'closure');
            }
            if ($this->freshRcArgFlavor($src) !== 'obj') { return ''; }
            $this->rt->needsRc = true;
            $this->rt->needsStrRc = true;
            return '  call void @__mir_cell_drop(i64 ' . $cellReg . ")\n";
        }
        if (!$t->isVec() && !$t->isAssoc()) { return ''; }
        $el = $t->element;
        if ($el === null || $el->kind === Type::KIND_CELL
            || $el->kind === Type::KIND_UNKNOWN) {
            // Boxed flat — the same buffer under a tag. A borrow of the
            // caller's value stays the caller's, but a FRESH one (a literal, a
            // call's return) had no owner but this call site, exactly as the
            // string arm above says: `f(['k', new D])` into a `mixed` param
            // leaked the literal and everything in it.
            if ($src === null || $this->freshRcArgFlavor($src) === '') { return ''; }
        }
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        return '  call void @__mir_cell_drop(i64 ' . $cellReg . ")\n";
    }

    /**
     * Box a concrete-element array WITHOUT rebuilding it: the same buffer under
     * the array tag, described by its element HINT so every cell reader decodes
     * its raw words ({@see UnifiedArrayRuntime} W4 channel) and the last
     * owner's `__mir_cell_drop` releases them by hint. The rebuild — a fresh
     * cell array with every element boxed — was the cost of every array handed
     * to a `mixed` parameter (php-cs-fixer's `Token::isGivenKind($kinds)`: 30 ns
     * a call, six times the call itself). The cell owns one count exactly as the
     * rebuilt copy did: a FRESH source hands over its own, a borrowed one is
     * retained. The hint is stamped only on an unstamped, non-empty buffer — a
     * set hint is already the truth, and the empty singleton stays pristine.
     * null when the element kind has no hint (enum, closure, struct): those
     * still rebuild.
     */
    private function boxArrayShallow(Type $elem, string $srcFlavor): ?string
    {
        // Flat elements only. A BOOL hint decodes as an int, an enum case is an
        // ordinal only a rebuild turns into its singleton, and a NESTED array
        // carries its own raw words that no hint on this buffer describes —
        // the rebuild recurses, a tag does not.
        $ek = $elem->kind;
        if ($ek !== Type::KIND_STRING && $ek !== Type::KIND_INT && $ek !== Type::KIND_FLOAT
            && $ek !== Type::KIND_OBJ) { return null; }
        if ($this->isEnumType($elem)) { return null; }
        $code = $this->elementHintCodeForType($elem);
        if ($code === null) { return null; }
        $this->rt->needsRc = true;
        $out = $this->coerceToPtr();
        $p = $this->lastValue;
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr inbounds i8, ptr ' . $p . ', i64 ' . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $p . ", null\n";
        $chkL = $this->ssa->allocLabel('bsh.chk');
        $stL = $this->ssa->allocLabel('bsh.stamp');
        $endL = $this->ssa->allocLabel('bsh.end');
        $out .= '  br i1 ' . $isNull . ', label %' . $endL . ', label %' . $chkL . "\n";
        $out .= $chkL . ":\n";
        $fl = $this->ssa->allocReg();
        $out .= '  ' . $fl . ' = load i64, ptr ' . $fp . "\n";
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = and i64 ' . $fl . ', ' . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = load i64, ptr ' . $p . "\n";
        $h0 = $this->ssa->allocReg();
        $out .= '  ' . $h0 . ' = icmp eq i64 ' . $h . ", 0\n";
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp sgt i64 ' . $len . ", 0\n";
        $do = $this->ssa->allocReg();
        $out .= '  ' . $do . ' = and i1 ' . $h0 . ', ' . $nz . "\n";
        $out .= '  br i1 ' . $do . ', label %' . $stL . ', label %' . $endL . "\n";
        $out .= $stL . ":\n";
        $nf = $this->ssa->allocReg();
        $out .= '  ' . $nf . ' = or i64 ' . $fl . ', ' . (string)$code . "\n";
        $out .= '  store i64 ' . $nf . ', ptr ' . $fp . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        if ($srcFlavor === '' && !$this->boxSelfMove) {
            $out .= '  call void @__mir_array_retain(ptr ' . $p . ")\n";
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $p . ")\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    private function boxToCell(Type $t, ?Node $src = null): string
    {
        $this->rt->needsTagged = true;
        $k = $t->kind;
        $srcFlavor = $src !== null ? $this->cellifySourceFlavor($src) : '';
        // Already a tagged cell — don't double-box. A pass-through TRANSMITS
        // provenance, it does not create it: the incoming register's claim
        // (boxed / opaque / raw) is what this arm hands onward, unchanged.
        if ($k === Type::KIND_CELL) {
            $inReg = $this->lastValue;
            $ret = $this->coerceToI64();
            $this->propagateCellProvenance($inReg, $this->lastValue);
            return $ret;
        }
        if ($k === Type::KIND_FLOAT) {
            $out = $this->coerceTo('double');
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_float(double ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($k === Type::KIND_STRING) {
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_ptr(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($k === Type::KIND_NULL || $k === Type::KIND_VOID) {
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . " = call i64 @__manticore_box_null()\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($t->isVec()) {
            $elem = $t->element;
            // A cell-wrapped array must carry cell elements. A homogeneous
            // vec (vec[int] etc.) is rebuilt with each element boxed so the
            // recursive consumers (var_dump / json_encode) see tagged cells.
            if ($elem !== null && $elem->kind !== Type::KIND_CELL
                && $elem->kind !== Type::KIND_UNKNOWN) {
                $sh = $this->boxArrayShallow($elem, $srcFlavor);
                if ($sh !== null) { return $sh; }
                $this->cellifyMove = !$this->cellifyMoveBlocked && $this->litOwnsArrayElems($src, $srcFlavor);
                $ret = $this->emitVecToCellArray($elem, $srcFlavor);
                $this->markCellBoxed($this->lastValue);
                return $ret;
            }
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($t->isAssoc()) {
            $elem = $t->element;
            // A homogeneous-valued assoc (assoc[string,int] etc.) stores RAW
            // values; a cell consumer (var_dump / json_encode / a `mixed`
            // field) reads each as a tagged cell → a raw int has tag 0 → it
            // mis-dispatches (is_* all false → count() on an int → SIGSEGV).
            // Rebuild as a cell-assoc, boxing each value but keeping the keys
            // (mirrors the vec branch above).
            if ($elem !== null && $elem->kind !== Type::KIND_CELL
                && $elem->kind !== Type::KIND_UNKNOWN) {
                $sh = $this->boxArrayShallow($elem, $srcFlavor);
                if ($sh !== null) { return $sh; }
                $this->cellifyMove = !$this->cellifyMoveBlocked && $this->litOwnsArrayElems($src, $srcFlavor);
                $ret = $this->emitAssocToCellArrayUnified($elem, false, $srcFlavor);
                $this->markCellBoxed($this->lastValue);
                return $ret;
            }
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($this->isEnumType($t)) {
            // An enum case is an ORDINAL — box the per-case SINGLETON (carrying
            // class identity), NOT the raw ordinal (box_object of a tiny int
            // faults every generic object consumer). See emitEnumCellSingletons.
            $out = $this->coerceToI64();
            $pp = '';
            $out .= $this->emitEnumSingletonPtr((string)$t->class, $this->lastValue, $pp);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $pp . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        if ($k === Type::KIND_CLOSURE) { return $this->boxCallableSlotIr(); }
        if ($k === Type::KIND_OBJ || $k === Type::KIND_UNION) {
            // A union arm is a bare object pointer (all-object union) — box it as
            // an object cell so a tagged consumer (var_dump / a mixed param)
            // dispatches on the object tag and the class_id resolves the type.
            // A KIND_CLOSURE value (a `callable` param) is the closure struct a
            // literal already boxes this way under `obj<__closure_N>`; falling
            // through to box_int handed the erased consumer an INTEGER cell
            // wrapping the struct address.
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        // An ERASED word is NOT an int. box_int's 48-bit fit test fails on an
        // already-tagged one, so it took the HEAP arm — malloc(8), store the
        // word, hand back a pointer to that — and every erased→cell boundary
        // (an argument bound to a `mixed`/cell param, a return, implode's
        // subject) got an integer cell wrapping a fresh 8-byte block. Probe
        // instead: an already-boxed word passes through, a raw container is
        // identified from its allocator magic, and anything else is left exactly
        // as it was, which is what the whole erased path does today.
        if ($k === Type::KIND_UNKNOWN) {
            // A bare `?array` param rides as a raw pointer: its null is the word 0, which the probe below
            // would take for the INT 0 (`$a ??= $_SERVER['argv']` then never saw null).
            if ($src !== null && $src->kind === Node::KIND_LOAD_LOCAL && isset($this->arrayHintedParams[$src->name])) {
                $out = $this->coerceToI64();
                $raw = $this->lastValue;
                $out .= $this->boxUnknownShallowIr();
                $boxed = $this->lastValue;
                $nl = $this->ssa->allocReg();
                $isz = $this->ssa->allocReg();
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $nl . " = call i64 @__manticore_box_null()\n";
                $out .= '  ' . $isz . ' = icmp eq i64 ' . $raw . ", 0\n";
                $out .= '  ' . $sel . ' = select i1 ' . $isz . ', i64 ' . $nl . ', i64 ' . $boxed . "\n";
                $ret = $this->finishI64($out, $sel);
                // Same provenance as the probe it wraps: the owner retains what the probe boxed.
                $this->markCellProbed($this->lastValue);
                return $ret;
            }
            return $this->boxUnknownShallowIr();
        }
        $helper = ($k === Type::KIND_BOOL) ? '__manticore_box_bool' : '__manticore_box_int';
        $out = $this->coerceToI64();
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @' . $helper . '(i64 ' . $this->lastValue . ")\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    /**
     * A `callable` slot's word as a cell. The slot holds a closure env — boxed
     * as an object, as a literal's `obj<__closure_N>` is — but also a callable
     * ARRAY raw (identified by its allocator magic) or a value already boxed:
     * boxing every word as an object handed `[$obj, 'm']` to a `mixed` consumer
     * as an object whose class descriptor was the array header.
     */
    private function boxCallableSlotIr(): string
    {
        $out = $this->coerceToI64();
        $w = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $boxedL = $this->ssa->allocLabel('cbox.boxed');
        $rawL = $this->ssa->allocLabel('cbox.raw');
        $chkL = $this->ssa->allocLabel('cbox.chk');
        $objL = $this->ssa->allocLabel('cbox.obj');
        $arrL = $this->ssa->allocLabel('cbox.arr');
        $endL = $this->ssa->allocLabel('cbox.end');
        $isB = $this->ssa->allocReg();
        $out .= '  ' . $isB . ' = icmp ugt i64 ' . $w . ", -4503599627370496\n";
        $out .= '  br i1 ' . $isB . ', label %' . $boxedL . ', label %' . $rawL . "\n";
        $out .= $boxedL . ":\n  store i64 " . $w . ', ptr ' . $res . "\n  br label %" . $endL . "\n";
        $out .= $rawL . ":\n";
        $out .= $this->plausiblePtrIr($w);
        $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $chkL . ', label %' . $objL . "\n";
        $out .= $chkL . ":\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $w . " to ptr\n";
        $g = $this->ssa->allocReg();
        $out .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $p . ", i64 -8\n";
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = load i64, ptr ' . $g . "\n";
        $isArr = $this->magicMatchIr($m, [\Compile\MemoryAbi::ARRAY_TAG_MAGIC,
            \Compile\MemoryAbi::ARRAY_TAG_ARENA, \Compile\MemoryAbi::ASSOC_TAG_MAGIC]);
        $out .= $this->magicMatchOut;
        $out .= '  br i1 ' . $isArr . ', label %' . $arrL . ', label %' . $objL . "\n";
        $out .= $arrL . ":\n";
        $ap = $this->ssa->allocReg();
        $out .= '  ' . $ap . ' = inttoptr i64 ' . $w . " to ptr\n";
        $ab = $this->ssa->allocReg();
        $out .= '  ' . $ab . ' = call i64 @__manticore_box_array(ptr ' . $ap . ")\n";
        $out .= '  store i64 ' . $ab . ', ptr ' . $res . "\n  br label %" . $endL . "\n";
        $out .= $objL . ":\n";
        $op = $this->ssa->allocReg();
        $out .= '  ' . $op . ' = inttoptr i64 ' . $w . " to ptr\n";
        $ob = $this->ssa->allocReg();
        $out .= '  ' . $ob . ' = call i64 @__manticore_box_object(ptr ' . $op . ")\n";
        $out .= '  store i64 ' . $ob . ', ptr ' . $res . "\n  br label %" . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    /**
     * Strip a NaN-boxed cell (current lastValue, i64) to its payload
     * pointer: `(v & PAYLOAD_MASK)` then inttoptr. lastValue ← ptr.
     */
    private function cellToPtr(): string
    {
        $out = $this->coerceToI64();
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $m . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Rebuild a homogeneous vec (ptr in lastValue) into a fresh
     * vec[cell], boxing each element per $elem; result boxed as an
     * ARRAY cell in lastValue.
     */
    /**
     * A fresh array LITERAL whose elements are arrays is released BUFFER-ONLY
     * ({@see EmitLlvm::freshRcArgFlavor}): its reference on each element is
     * given back by whoever the literal was handed to. A cellify rebuild of it
     * is that taker — it must MOVE each element's reference into the rebuilt
     * array, not take a second one. Co-owning left the literal's reference on
     * every inner array unreleased: `$tok->equalsAny([[T_STRING, 'get'],
     * [T_STRING, 'set']])` into a `mixed[]` parameter leaked both per call.
     */
    private function litOwnsArrayElems(?Node $src, string $srcFlavor): bool
    {
        if ($src === null || $src->kind !== Node::KIND_ARRAY_LIT) { return false; }
        if ($srcFlavor !== 'vecbuf' && $srcFlavor !== 'assocbuf') { return false; }
        $el = $src->type->element;
        return $el !== null && $el->isArray();
    }

    private function emitVecToCellArray(Type $elem, string $srcFlavor = ''): string
    {
        return $this->emitVecToCellArrayUnified($elem, $srcFlavor);
    }

    /**
     * Unified PhpArray variant of {@see emitVecToCellArray} (--array=unified).
     *
     * A statically-"vec" array can be HASHED at runtime with sparse int keys
     * (`$o=[]; $o[1]=…; $o[3]=…` promotes via set_int, and array_filter keeps the
     * source indices) — a positional append rebuild would renumber those to
     * 0,1,2… So the rebuild preserves keys via the key-aware assoc path: for a
     * genuinely packed source the keys are 0..n and set_cell re-appends them
     * (the buffer stays packed), so this is correct AND no slower for the common
     * case. The two paths are identical now; vec delegates to assoc.
     */
    private function emitVecToCellArrayUnified(Type $elem, string $srcFlavor = ''): string
    {
        return $this->emitAssocToCellArrayUnified($elem, false, $srcFlavor);
    }

    /**
     * Rebuild a homogeneous-valued assoc (assoc[K,$elem], $elem a concrete
     * non-cell kind) into a fresh cell-assoc: each value boxed per $elem, KEYS
     * preserved (read NaN-boxed via `__mir_array_key_cell_at`, re-set via
     * `__mir_array_set_cell` which dispatches int/string by tag). Result boxed
     * as an ARRAY cell in lastValue. The assoc analogue of
     * {@see emitVecToCellArrayUnified}; without it a raw-valued assoc reaching
     * a cell consumer (var_dump) mis-dispatches each entry.
     *
     * `$srcFlavor` is the release flavor of the SOURCE array when the caller
     * knows it is an owned temp ({@see EmitLlvm::cellifySourceFlavor}). The
     * rebuild is a fresh +1 that co-owns every element it took, so a temp source
     * is dead the moment the walk ends — and it used to be dropped on the floor
     * instead: `$row = ["tags" => ["a","b","c"]]` leaked the inner `vec[string]`
     * AND one ref on each of its strings, once per evaluation. '' keeps the
     * historical borrow (a LoadLocal source, whose owner releases it).
     */
    private function emitAssocToCellArrayUnified(Type $elem, bool $raw = false, string $srcFlavor = ''): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsCellKey = true;
        $move = $this->cellifyMove && $elem->isArray();
        $this->cellifyMove = false;
        $out = $this->coerceToPtr();
        $rawSrc = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = call ptr ' . $this->cellifyHelper($elem, $move) . '(ptr ' . $rawSrc . ")\n";
        // The walk is over and every element the rebuild keeps is co-owned, so an
        // OWNED-TEMP source dies here — the helper read it until its last entry.
        if ($srcFlavor !== '') {
            $si = $this->ssa->allocReg();
            $out .= '  ' . $si . ' = ptrtoint ptr ' . $rawSrc . " to i64\n";
            $out .= $this->rcReleaseReg($si, $srcFlavor);
        }
        if ($raw) {
            // The cell-element array itself, unboxed: a `vec[cell]` slot is
            // KIND_ARRAY and travels RAW, so a return/store boundary wants this
            // pointer, not a cell wrapping it. {@see emitCellifyArrayRaw}
            $this->lastValue = $res;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $res . ")\n";
        // Every element was boxed to a cell by the rebuild, and this boxes the
        // ARRAY ITSELF — boxed by construction on every path into $r.
        $this->markCellBoxed($r);
        return $this->finishI64($out, $r);
    }

    /**
     * The cellify rebuild as ONE body per element type, called: inline it was a
     * ~45-line loop at every boundary — 2 650 copies in the compiler's own
     * module, ~6% of its instructions. Nothing in the loop depends on the site
     * but the element type, so the body is keyed by its own text.
     */
    private function cellifyHelper(Type $elem, bool $move = false): string
    {
        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $this->ssa = new \Compile\Mir\SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $body = $this->cellifyLoopIr($elem, '%src', $move);
        $res = $this->lastValue;
        $key = '__mc_cellify_' . \dechex(\crc32($body)) . '_' . (string)\strlen($body);
        $sym = '@manticore_' . $key;
        if (!isset($this->propertyReadHelpers[$key])) {
            $this->propertyReadHelpers[$key] = 'define linkonce_odr ptr ' . $sym . "(ptr %src) {\nentry:\n"
                . $body . '  ret ptr ' . $res . "\n}\n\n";
        }
        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    /** The rebuild loop over the array at `$rawSrc`; the result pointer (null
     *  for a null source) is left in lastValue. */
    private function cellifyLoopIr(Type $elem, string $rawSrc, bool $move = false): string
    {
        $out = '';
        // Empty `[]` → null ptr; redirect to the zero-word so len reads 0.
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        // Compact out tombstones first (null-safe on the raw ptr): the cellify
        // walk copies each entry by physical index, so a hole would otherwise be
        // resurrected into the rebuilt cell-array (a var_dump / json of an
        // unset-then-boxed map showed the dead entry with a garbage key).
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $rawSrc . ")\n";
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        $nv = $this->ssa->allocReg();
        $out .= '  ' . $nv . ' = call ptr @__mir_array_alloc(i64 ' . $len . ")\n";
        $out .= '  store ptr ' . $nv . ', ptr ' . $slot . "\n";
        $iSlot = $this->ssa->allocReg();
        $out .= '  ' . $iSlot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $iSlot . "\n";
        // The buffer's own element hint outranks the static element type: a
        // `vec[string]` slot may hold a buffer another writer cellified in place
        // (`natsort($v)` hands the caller's `assoc[string,string]` back as
        // cells), and boxing THOSE words as pointers double-tags them and
        // retains through the tag bits. Hint 0 (unstamped) or the static kind's
        // own code takes the static path below; any other hint decodes by
        // `__mir_box_by_repr` and co-owns by tag. Read off $src, which is the
        // zero-word for a null source and so always has a flags word.
        $hfp = $this->ssa->allocReg();
        $out .= '  ' . $hfp . ' = getelementptr inbounds i8, ptr ' . $src . ', i64 '
              . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $hfl = $this->ssa->allocReg();
        $out .= '  ' . $hfl . ' = load i64, ptr ' . $hfp . "\n";
        $hint = $this->ssa->allocReg();
        $out .= '  ' . $hint . ' = and i64 ' . $hfl . ', ' . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
        $staticCode = $this->elementHintCodeForType($elem) ?? 0;
        $hIsZero = $this->ssa->allocReg();
        $out .= '  ' . $hIsZero . ' = icmp eq i64 ' . $hint . ", 0\n";
        $hIsStatic = $this->ssa->allocReg();
        $out .= '  ' . $hIsStatic . ' = icmp eq i64 ' . $hint . ', ' . (string)$staticCode . "\n";
        $useStatic = $this->ssa->allocReg();
        $out .= '  ' . $useStatic . ' = or i1 ' . $hIsZero . ', ' . $hIsStatic . "\n";
        $bSlot = $this->ssa->allocReg();
        $out .= '  ' . $bSlot . " = alloca i64\n";
        $cond = $this->ssa->allocLabel('uac.cond');
        $body = $this->ssa->allocLabel('uac.body');
        $end  = $this->ssa->allocLabel('uac.end');
        $out .= '  br label %' . $cond . "\n" . $cond . ":\n";
        $i = $this->ssa->allocReg();
        $out .= '  ' . $i . ' = load i64, ptr ' . $iSlot . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp slt i64 ' . $i . ', ' . $len . "\n";
        $out .= '  br i1 ' . $c . ', label %' . $body . ', label %' . $end . "\n";
        $out .= $body . ":\n";
        $kb = $this->ssa->allocReg();
        $out .= '  ' . $kb . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        $ev = $this->ssa->allocReg();
        $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        $statL = $this->ssa->allocLabel('uac.stat');
        $dynL = $this->ssa->allocLabel('uac.dyn');
        $joinL = $this->ssa->allocLabel('uac.join');
        $out .= '  br i1 ' . $useStatic . ', label %' . $statL . ', label %' . $dynL . "\n";
        $out .= $statL . ":\n";
        $boxed = $this->ssa->allocReg();
        $ek = $elem->kind;
        // ⚠ OWNERSHIP. A pointer-shaped element is boxed BY POINTER into the fresh cell array,
        // so that array becomes a co-owner and must take a reference — its own
        // release runs __mir_cell_drop per element. Without it the rebuild
        // borrowed: `$out = ['iov' => $iovOut]` (a `mixed`-valued literal) boxed
        // socket_recvmsg's vec[string], the source local's scope-exit release
        // freed the bytes, and the caller var_dumped `string(0) ""`. It survived
        // only on the double retain the append site used to pay for a string
        // ternary. A RECURSIVELY rebuilt nested array is fresh (+1) — not
        // retained; scalars have nothing to own. `array_merge([['p','q']], $keep)`
        // is the other witness: the Sep boxed out of `$keep` into the variadic
        // pack was freed by the pack's release and the merged array's copy
        // pointed at freed memory (descriptor 0 → SIGSEGV in the next
        // `instanceof`).
        $elemRetain = '';
        if ($ek === Type::KIND_STRING) {
            $elemRetain = $this->discardReleaseFlavor($elem);
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_ptr(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_FLOAT) {
            $ed = $this->ssa->allocReg();
            $out .= '  ' . $ed . ' = bitcast i64 ' . $ev . " to double\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_float(double ' . $ed . ")\n";
        } elseif ($ek === Type::KIND_BOOL) {
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_bool(i64 ' . $ev . ")\n";
        } elseif ($this->isClosureValueType($elem)) {
            // A closure ELEMENT is an env pointer: an OBJECT cell, whose
            // `__mir_cell_drop` reaches `__mir_closure_release`. The rebuilt
            // array co-owns it through the helper that leaves any non-env word
            // (a callable string / array in a `callable` slot) alone — and a
            // `KIND_CLOSURE` element used to fall to `box_int` below.
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
            $elemRetain = 'closure';
        } elseif ($this->isEnumType($elem)) {
            // An enum ELEMENT is an ordinal, exactly like a scalar enum value —
            // resolve the singleton before boxing. `box_object` on the raw word
            // made an object cell with payload 0: var_dump printed NULL for it
            // and then dereferenced null.
            $ep = '';
            $out .= $this->emitEnumSingletonPtr((string)$elem->class, $ev, $ep);
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_UNION && $this->own->condFlavor($elem) === 'obj') {
            // An all-object UNION element is a bare object pointer like `obj<C>`:
            // boxed and co-owned the same way. It fell to `box_int` below, so
            // the rebuilt array (`[...$v, ...$u]` over a `list<A|C>`) dropped a
            // count it never took and freed `$u`'s object while `$y` held it.
            $elemRetain = 'obj';
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_OBJ || $ek === Type::KIND_CLOSURE) {
            // discardReleaseFlavor answers '' for the header-less classes (a
            // #[Struct] / enum ordinal / Ffi\Ptr) — never rc-touch those. A
            // closure env is counted, and the rebuilt array's __mir_cell_drop
            // releases it (tag 8, closure header): without this +1 each cellify
            // of `[static function …]` handed away one count it never took, and
            // the literal's own release double-freed the env (php-cs-fixer
            // FinalInternalClassFixer).
            $elemRetain = ($ek === Type::KIND_CLOSURE || $this->isClosureClass($elem->class ?? ''))
                ? 'closure' : $this->discardReleaseFlavor($elem);
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_ARRAY) {
            $nestElem = $elem->element ?? Type::unknown();
            if ($nestElem->kind === Type::KIND_CELL) {
                // The inner array is ALREADY cell-repr (its values are boxed
                // cells) — box it as a plain array cell. Rebuilding would re-box
                // each already-boxed cell (else-branch box_int) → double-box
                // garbage (a vec of mixed assocs read raw by var_dump/json).
                // Boxed by pointer ⇒ co-owned, at the depth its drop walks —
                // or MOVED out of a literal that owned it, and not retained.
                $elemRetain = $move ? '' : $this->discardReleaseFlavor($elem);
                $ep = $this->ssa->allocReg();
                $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
                $out .= '  ' . $boxed . ' = call i64 @__manticore_box_array(ptr ' . $ep . ")\n";
            } else {
                // Nested array value → recursively rebuild as a cell-array (see
                // the vec variant) so its own concrete elements render. A MOVED
                // inner array is dead once copied: the literal's reference on
                // it goes with the rebuild.
                $nestSrc = $move ? $this->discardReleaseFlavor($elem) : '';
                $this->lastValue = $ev;
                $this->lastValueType = 'i64';
                $out .= $elem->isAssoc()
                    ? $this->emitAssocToCellArrayUnified($nestElem, false, $nestSrc)
                    : $this->emitVecToCellArrayUnified($nestElem, $nestSrc);
                $boxed = $this->lastValue;
            }
        } else {
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_int(i64 ' . $ev . ")\n";
        }
        if ($elemRetain !== '') { $out .= $this->rcRetainReg($ev, $elemRetain); }
        $out .= '  store i64 ' . $boxed . ', ptr ' . $bSlot . "\n";
        $out .= '  br label %' . $joinL . "\n";
        $out .= $dynL . ":\n";
        $dynBoxed = $this->ssa->allocReg();
        $out .= '  ' . $dynBoxed . ' = call i64 @__mir_box_by_repr(i64 ' . $ev . ', i64 ' . $hint . ")\n";
        // Co-own exactly what the static arm would have: an rc-carrying element
        // kind takes its +1 through the tag (`__mir_cell_retain` is the mirror of
        // the `__mir_cell_drop` the rebuilt array's release runs per element);
        // a scalar kind owns nothing on either arm. Whatever the static arm
        // retains, this one does too: an all-object UNION element (symfony's
        // `VirtualStub|UninitializedStub` map) retained there and borrowed here,
        // so the rebuilt array's release freed stubs a static cache still held.
        if ($elemRetain !== '' || $ek === Type::KIND_STRING || $ek === Type::KIND_OBJ
            || ($ek === Type::KIND_ARRAY && !$move) || $ek === Type::KIND_CLOSURE) {
            $this->rt->needsRc = true;
            $this->rt->needsStrRc = true;
            $out .= '  call void @__mir_cell_retain(i64 ' . $dynBoxed . ")\n";
        }
        $out .= '  store i64 ' . $dynBoxed . ', ptr ' . $bSlot . "\n";
        $out .= '  br label %' . $joinL . "\n";
        $out .= $joinL . ":\n";
        $boxedJ = $this->ssa->allocReg();
        $out .= '  ' . $boxedJ . ' = load i64, ptr ' . $bSlot . "\n";
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
        $nx = $this->ssa->allocReg();
        $out .= '  ' . $nx . ' = call ptr @__mir_array_set_cell(ptr ' . $cur . ', i64 ' . $kb . ', i64 ' . $boxedJ . ")\n";
        $out .= '  store ptr ' . $nx . ', ptr ' . $slot . "\n";
        $i2 = $this->ssa->allocReg();
        $out .= '  ' . $i2 . ' = add i64 ' . $i . ", 1\n";
        $out .= '  store i64 ' . $i2 . ', ptr ' . $iSlot . "\n";
        $out .= '  br label %' . $cond . "\n" . $end . ":\n";
        $dst = $this->ssa->allocReg();
        $out .= '  ' . $dst . ' = load ptr, ptr ' . $slot . "\n";
        // Every value is a boxed cell now — self-describing.
        $out .= $this->emitElemHintStamp($dst, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        // A NULL source is a `?array`'s null, not an empty array: the rebuild
        // above read it through the zero-word and would hand back `array(0) {}`,
        // which is what php prints for `[]` — not for NULL. Carry the null
        // through AS a null; `box_array` below already answers `box_null` for
        // ptr 0. `$isNull` is computed in the entry block, which dominates here,
        // so the select needs no extra control flow.
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = select i1 ' . $isNull
              . ', ptr null, ptr ' . $dst . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Cellify a concrete-element array and leave the result RAW — the same
     * rebuild as {@see emitAssocToCellArrayUnified}, stopping before the box.
     *
     * The boundary case: a function whose returns disagree on the element type
     * (`return [false,'loc']` beside `return ['body','']`) types `vec[cell]`, so
     * the arm that is still `vec[string]` must be rebuilt with every element
     * boxed — otherwise the reader unboxes a raw string pointer by tag.
     */
    private function emitCellifyArrayRaw(Type $elem, string $srcFlavor = ''): string
    {
        // Returns a raw array POINTER (its elements are boxed cells, the
        // array word itself is not a tagged cell) — opaque, not boxed.
        $ret = $this->emitAssocToCellArrayUnified($elem, true, $srcFlavor);
        $this->markCellOpaque($this->lastValue);
        return $ret;
    }

    /**
     * The REVERSE of {@see emitAssocToCellArrayUnified}: rebuild a cell-repr
     * array (its values boxed cells) into a fresh CONCRETE array of `$arrType`
     * — each value UNBOXED to the target element's raw representation, keys
     * preserved. Used at a store where a cell-element array is bound to a slot
     * whose declared type is a concrete-element array (the de-cellify boundary —
     * e.g. `uasort`'s `$arr = $new` writeback restoring the byref param's typed
     * representation). lastValue holds the source array cell/ptr on entry; the
     * boxed concrete array on exit.
     *
     * ⚠ OWNERSHIP. By default the rebuild MOVES each value out of the source:
     * right for an owned temp whose bare buffer the caller then frees. `$coOwn`
     * is for a source that keeps its elements (a named local that is released
     * at its own scope exit): the rebuild then takes a reference per element,
     * or both arrays release the same payload — `$astArgs = $expanded` in
     * LowerFromAst::lowerCallArgs freed each spread-expanded ArrayAccess twice
     * and the self-built compiler crashed on `method_exists(...$pack)`.
     * @param string[]|null $keyedSkip
     */
    private function emitCellArrayToTyped(Type $arrType, bool $coOwn = false, string $from = '', string $into = '', ?array $keyedSkip = null): string
    {
        // `$keyedSkip` (with `$from`): the rest of an unpacked argument array for a variadic —
        // positional entries from `$from` on, renumbered, plus every string-keyed entry under its
        // own key except those naming one of these (fixed) parameters.
        $keyed = $keyedSkip !== null && $from !== '';
        $this->rt->needsTagged = true;
        $this->rt->needsCellKey = true;
        $elem = $arrType->element ?? Type::unknown();
        $isAssoc = $arrType->isAssoc();
        $out = $this->coerceToPtr();
        $rawSrc = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $src . ")\n";
        // The read half of the element-channel rule: a cell-typed source may be
        // backed by a RAW-hinted buffer (a `vec[int]` literal handed to a param
        // its sibling call sites floored to `vec[cell]`), so each word is boxed
        // by the buffer's own hint before it is unboxed to the target — a
        // CELL-hinted or unstamped buffer passes through untouched. Unboxed as
        // a cell, a raw int read as a double's bits and a raw bool as garbage.
        // $src is the zero-word for a null source and so has a flags word.
        $hfp = $this->ssa->allocReg();
        $out .= '  ' . $hfp . ' = getelementptr inbounds i8, ptr ' . $src . ', i64 '
              . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $hfl = $this->ssa->allocReg();
        $out .= '  ' . $hfl . ' = load i64, ptr ' . $hfp . "\n";
        $hint = $this->ssa->allocReg();
        $out .= '  ' . $hint . ' = and i64 ' . $hfl . ', ' . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        // `$into`: an array the appended values extend instead of a fresh one.
        $nv = $into;
        if ($nv === '') {
            $nv = $this->ssa->allocReg();
            $out .= '  ' . $nv . ' = call ptr @__mir_array_alloc(i64 ' . $len . ")\n";
        }
        $out .= '  store ptr ' . $nv . ', ptr ' . $slot . "\n";
        $iSlot = $this->ssa->allocReg();
        $out .= '  ' . $iSlot . " = alloca i64\n";
        $out .= '  store i64 ' . ($from !== '' && !$keyed ? $from : '0') . ', ptr ' . $iSlot . "\n";
        $cond = $this->ssa->allocLabel('uct.cond');
        $body = $this->ssa->allocLabel('uct.body');
        $end  = $this->ssa->allocLabel('uct.end');
        $next = $this->ssa->allocLabel('uct.next');
        $out .= '  br label %' . $cond . "\n" . $cond . ":\n";
        $i = $this->ssa->allocReg();
        $out .= '  ' . $i . ' = load i64, ptr ' . $iSlot . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp slt i64 ' . $i . ', ' . $len . "\n";
        $out .= '  br i1 ' . $c . ', label %' . $body . ', label %' . $end . "\n";
        $out .= $body . ":\n";
        $kKey = '';
        if ($keyed) {
            $keep = $this->ssa->allocLabel('uct.keep');
            $strL = $this->ssa->allocLabel('uct.str');
            $posL = $this->ssa->allocLabel('uct.pos');
            $kc = $this->ssa->allocReg();
            $out .= '  ' . $kc . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src . ', i64 ' . $i . ")\n";
            $top = $this->ssa->allocReg();
            $out .= '  ' . $top . ' = lshr i64 ' . $kc . ", 48\n";
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $top . ", 65524\n";
            $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $posL . "\n" . $strL . ":\n";
            $kw = $this->ssa->allocReg();
            $out .= '  ' . $kw . ' = and i64 ' . $kc . ", 281474976710655\n";
            $out .= $this->strIsOneOfIr($kw, $keyedSkip);
            $out .= '  br i1 ' . $this->lastValue . ', label %' . $next . ', label %' . $keep . "\n" . $posL . ":\n";
            $early = $this->ssa->allocReg();
            $out .= '  ' . $early . ' = icmp slt i64 ' . $i . ', ' . $from . "\n";
            $out .= '  br i1 ' . $early . ', label %' . $next . ', label %' . $keep . "\n" . $keep . ":\n";
            // A positional entry is renumbered from 0; a named one keeps its key.
            $ri = $this->ssa->allocReg();
            $out .= '  ' . $ri . ' = sub i64 ' . $i . ', ' . $from . "\n";
            $rm = $this->ssa->allocReg();
            $out .= '  ' . $rm . ' = and i64 ' . $ri . ", 281474976710655\n";
            $rk = $this->ssa->allocReg();
            $out .= '  ' . $rk . ' = or i64 ' . $rm . ", -4222124650659840\n";
            $kKey = $this->ssa->allocReg();
            $out .= '  ' . $kKey . ' = select i1 ' . $isStr . ', i64 ' . $kc . ', i64 ' . $rk . "\n";
        }
        $ev0 = $this->ssa->allocReg();
        $out .= '  ' . $ev0 . ' = call i64 @__mir_array_value_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        $ev = $this->ssa->allocReg();
        $out .= '  ' . $ev . ' = call i64 @__mir_box_by_repr(i64 ' . $ev0 . ', i64 ' . $hint . ")\n";
        // Unbox the boxed cell value to the element's raw representation.
        $raw = $this->ssa->allocReg();
        if ($elem->kind === Type::KIND_ARRAY && ($elem->element->kind ?? '') !== Type::KIND_CELL) {
            // Nested concrete array: recursively de-cellify. The element read
            // out of a cell-element array is a BOXED array cell, and this
            // function inttoptr's what it is handed — strip the container tag
            // first or the recursion dereferences the tag bits.
            // Only the pointer: the recursion decodes the inner buffer by its own hint into the copy.
            // Unboxed by the claim, the inner buffer was first conformed IN PLACE — the source's,
            // which its owner still holds: a claim the values do not meet rewrote them for the owner.
            $this->lastValue = $ev;
            $this->lastValueType = 'i64';
            if ($this->rt->needsRefCells) {
                $this->rt->needsTagged = true;
                $dr = $this->ssa->allocReg();
                $out .= '  ' . $dr . ' = call i64 @__manticore_deref(i64 ' . $ev . ")\n";
                $this->lastValue = $dr;
            }
            $pm = $this->ssa->allocReg();
            $out .= '  ' . $pm . ' = and i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $this->lastValue = $pm;
            $out .= $this->emitCellArrayToTyped($elem, $coOwn);
            $raw = $this->lastValue;
        } else {
            if ($coOwn) {
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= '  call void @__mir_cell_retain(i64 ' . $ev . ")\n";
            }
            $this->lastValue = $ev;
            $this->lastValueType = 'i64';
            $out .= $this->unboxCellToType($elem);
            if ($this->lastValueType === 'double') {
                $bc = $this->ssa->allocReg();
                $out .= '  ' . $bc . ' = bitcast double ' . $this->lastValue . " to i64\n";
                $raw = $bc;
            } else {
                $raw = $this->lastValue;
            }
        }
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
        $nx = $this->ssa->allocReg();
        // KEYS preserved for a `vec` target too, as the forward rebuild does
        // ({@see emitVecToCellArrayUnified}): the static `vec` is a hint, and
        // the buffer may be hashed with string or sparse keys at run time. An
        // append renumbered them — `array_filter(['|' => …, '&' => …])` stored
        // into a `vec[bool]` local answered key 0, and php-cs-fixer's
        // TypeExpression glued `null|Expr[]` as `null0Expr[]`.
        $kb = $this->ssa->allocReg();
        $out .= '  ' . $kb . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        if ($keyed) { $kb = $kKey; }
        $out .= $from !== '' && !$keyed
            ? '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $raw . ")\n"
            : '  ' . $nx . ' = call ptr @__mir_array_set_cell(ptr ' . $cur . ', i64 ' . $kb . ', i64 ' . $raw . ")\n";
        $out .= '  store ptr ' . $nx . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $next . "\n" . $next . ":\n";
        $i2 = $this->ssa->allocReg();
        $out .= '  ' . $i2 . ' = add i64 ' . $i . ", 1\n";
        $out .= '  store i64 ' . $i2 . ', ptr ' . $iSlot . "\n";
        $out .= '  br label %' . $cond . "\n" . $end . ":\n";
        $dst = $this->ssa->allocReg();
        $out .= '  ' . $dst . ' = load ptr, ptr ' . $slot . "\n";
        // The rebuild wrote RAW values of the element type — record the shape.
        $eHint = $this->elementHintCodeForType($elem);
        if ($eHint !== null) { $out .= $this->emitElemHintStamp($dst, $eHint); }
        // Leave the RAW array pointer (concrete-array slot repr — arrays pass
        // raw), NOT a boxed array cell.
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = ptrtoint ptr ' . $dst . " to i64\n";
        return $this->finishI64($out, $r);
    }

    /** True when a store of a cell-element array into a `$slotType`-declared slot
     *  needs de-cellifying: the slot is a CONCRETE-element array (scalar/obj/
     *  nested-concrete element) while the value carries boxed cells. */
    private function needsDeCellify(Type $slotType, Type $valueType): bool
    {
        if (!$slotType->isArray() || !$valueType->isArray()) { return false; }
        $se = $slotType->element;
        $ve = $valueType->element;
        if ($se === null || $ve === null) { return false; }
        if ($ve->kind !== Type::KIND_CELL) { return false; }
        $sk = $se->kind;
        return $sk === Type::KIND_INT || $sk === Type::KIND_FLOAT
            || $sk === Type::KIND_STRING || $sk === Type::KIND_BOOL
            || $sk === Type::KIND_OBJ || $sk === Type::KIND_ARRAY;
    }

    /** The mirror of {@see needsDeCellify}: a CONCRETE-element array value bound
     *  to a CELL-element array slot (a local whose element a reference or a
     *  by-ref sink promoted, a by-value param converted at entry). */
    private function needsForwardCellify(Type $slotType, Type $valueType): bool
    {
        return \Compile\Mir\Ownership::forwardCellifies($slotType, $valueType);
    }

    /** A concrete OBJECT-element array being written back through a by-ref
     *  out-param whose element repr the `.sig` erased — the caller can only read
     *  cells, so box each element on store. Restricted to OBJ elements: a raw
     *  object pointer is the one concrete element the caller CANNOT interpret
     *  (it reads as a NaN-double). Scalar-element arrays round-trip raw and are
     *  left alone; a cell/unknown element is already self-describing. */
    private function needsRefOutCellify(Type $valueType): bool
    {
        if (!$valueType->isArray()) { return false; }
        $ve = $valueType->element;
        return $ve !== null && $ve->kind === Type::KIND_OBJ;
    }

    /**
     * A concrete-element array written through a by-ref param whose DECLARED
     * type carries a CELL element channel — the caller reads self-describing
     * cells, so raw elements come back as denormal doubles.
     *
     * This is the write-back half of the by-ref array contract. The read half
     * is {@see Passes\Monomorphize}, which specializes a by-ref param to the
     * caller's actual slot type: `function f(array &$o)` called with an `$a =
     * []` (`vec[cell]`) local clones to `f$mono$p1_vec_cell`, and the clone's
     * `$o = [1, 2]` must then BUILD cells rather than store `vec[int]` raw.
     * Retyping the parameter without coercing the store was the whole bug: the
     * caller printed `float(5.0E-324)` for `int(1)`.
     *
     * Only the cell direction is handled here; the reverse (a cell-element
     * value into a concrete-element slot) is `needsDeCellify`, already applied
     * above.
     */
    private function refStoreNeedsCellify(string $name, Type $valueType): bool
    {
        if (!$valueType->isArray()) { return false; }
        $ve = $valueType->element;
        if ($ve === null) { return false; }
        $vk = $ve->kind;
        // Already self-describing — nothing to box.
        if ($vk === Type::KIND_CELL || $vk === Type::KIND_UNKNOWN) { return false; }
        $pt = $this->locals->refParamTypes[$name] ?? null;
        if ($pt === null || !$pt->isArray()) { return false; }
        $pe = $pt->element;
        return $pe !== null && ($pe->kind === Type::KIND_CELL || $pe->kind === Type::KIND_UNKNOWN);
    }

    /**
     * The debug-backtrace builtin — a packed list of the active call frames'
     * NAMES, innermost first (from the runtime call-stack {@see needsBacktrace}).
     * V1 returns vec[string] of names (not PHP's assoc frames); count() and
     * `[0]` work. Reads @__mir_bt_depth / @__mir_bt_name filled by btPush.
     */
    /** @param Node[] $args */
    private function biDebugBacktrace(array $args): string
    {
        // Build the raw name + line vecs (innermost first), then hand them to
        // the prelude frame builder so the result matches getTrace()/PHP:
        // a list of {file, line, function[, class, type]} assoc frames.
        $out = '';
        $flags = '1';
        $limit = '0';
        foreach ($args as $i => $a) {
            $out .= $this->emitNode($a);
            if ($i > 1) { continue; }
            if ($a->type->kind === Type::KIND_CELL) { $out .= $this->coerceToI64() . $this->unboxCellToType(Type::int_()); }
            $out .= $this->coerceToI64();
            if ($i === 0) { $flags = $this->lastValue; } else { $limit = $this->lastValue; }
        }
        $out .= $this->emitBtVec('@__mir_bt_name');
        $names = $this->lastValue;
        $out .= $this->emitBtVec('@__mir_bt_line');
        $lines = $this->lastValue;
        $out .= $this->emitBtVec('@__mir_bt_file', true);
        $files = $this->lastValue;
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = ptrtoint ptr '
              . $this->strLitId($this->pool->intern($this->sourceFile)) . " to i64\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mir_bt_frames(i64 '
              . $names . ', i64 ' . $lines . ', i64 ' . $fp . ', i64 ' . $files . ', i64 ' . $limit . ")\n";
        // DEBUG_BACKTRACE_PROVIDE_OBJECT (php's default): each method frame's `$this`.
        $vecs = [$names, $lines, $files];
        if (\Compile\Debug::$btObjects) {
            $out .= $this->emitBtVec('@__mir_bt_obj');
            $ow = $this->lastValue;
            $out .= $this->emitBtVec('@__mir_bt_objn');
            $onw = $this->lastValue;
            $r2 = $this->ssa->allocReg();
            $out .= '  ' . $r2 . ' = call i64 @manticore___mir_bt_with_objects(i64 ' . $r . ', i64 ' . $names
                  . ', i64 ' . $ow . ', i64 ' . $onw . ', i64 ' . $flags . ")\n";
            // The callee borrowed the frames and returned its own (counted) array.
            $out .= $this->rcReleaseReg($r, $this->own->releaseFlavor(Type::vec(Type::assoc(Type::string_(), Type::cell()))));
            $r = $r2;
            $vecs[] = $ow;
            $vecs[] = $onw;
        }
        // The frames copied what they read, and the vecs' elements are uncounted words.
        foreach ($vecs as $v) { $out .= $this->rcReleaseReg($v, 'vecbuf'); }
        return $this->finishI64($out, $r);
    }

    /** @param Node[] $args  NaN-boxing helper call: i64 -> i64. */
    private function biTaggedCall(string $helper, array $args): string
    {
        $this->rt->needsTagged = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @' . $helper . '(i64 ' . $this->lastValue . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * Emit a `\Ffi\Ptr` argument of a raw-memory builtin (ptr_to_int, peek_*,
     * poke_*, cstr_to_str, str_from_buffer, ptr_offset). A Ptr that crossed a
     * cell — a `Ptr|false|null` result, a mixed slot — is boxed as an object
     * cell, and these builtins used the tagged word as the address. Strip the
     * tag; a null cell strips to address 0, as a null Ptr is. Not
     * {@see emitPtrArg}: that one is the STRING pointer read (null → "").
     */
    private function emitFfiPtrArg(Node $arg): string
    {
        $out = $this->emitNode($arg);
        $k = $arg->type->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $out .= $this->unboxCellToType(Type::obj('Ffi\\Ptr'));
        }
        return $out;
    }

    /**
     * Emit `$arg` leaving a raw pointer in lastValue. A `mixed`/cell value
     * (NaN-boxed) used where a string/array/object pointer is expected is
     * unboxed (tag stripped) first — else a builtin like strlen derefs the
     * boxed bits → SIGSEGV. A non-cell coerces as usual.
     */
    private function emitPtrArg(Node $arg, bool $objOk = false): string
    {
        $out = $this->emitNode($arg);
        // Keep the TAGGED word of a fresh cell temp: the payload pointer below
        // cannot be released on its own (a `string|false` result may carry a
        // boxed bool, whose untagged word is not an address). The consumer
        // reads this immediately, like lastValue.
        $cellTemp = '';
        if ($this->isFreshCellTemp($arg)) {
            $out .= $this->coerceToI64();
            $cellTemp = $this->lastValue;
        }
        if ($arg->type->kind === Type::KIND_CELL || $arg->type->kind === Type::KIND_UNKNOWN) {
            // A cell (or an ERASED arg carrying one) is unboxed the way the
            // call-arg boundary unboxes a cell bound to a string param
            // ({@see EmitLlvmExpr::unboxCellArg}): a pointer-shaped payload is
            // stripped, an INT / BOOL tag is RENDERED as php's coercion does.
            // The plain strip handed the int itself to the builtin as a string
            // pointer: `strlen($k)` over a generator's auto key SIGSEGVd (#102).
            // A rendered string is fresh and is given back after the builtin.
            $out .= $this->coerceToI64();
            $cw = $this->lastValue;
            $this->rt->needsCellToStrPtr = true;
            $this->rt->needsTaggedToStr = true;
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = call ptr @__manticore_cell_to_strptr' . ($objOk ? '' : '_s') . '(i64 ' . $cw . ")\n";
            $pm = $this->ssa->allocReg();
            $out .= '  ' . $pm . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
            $rn = $this->ssa->allocReg();
            $out .= '  ' . $rn . ' = icmp ne ptr ' . $sp . ', ' . $pp . "\n";
            $own = $this->ssa->allocReg();
            $out .= '  ' . $own . ' = select i1 ' . $rn . ', ptr ' . $sp . ", ptr null\n";
            $this->arrArgTempRegs[] = $own;
            $this->arrArgTempFlavors[] = 'str';
            $this->lastValue = $sp;
            $this->lastValueType = 'ptr';
        } elseif ($arg->type->kind === Type::KIND_INT || $arg->type->kind === Type::KIND_FLOAT
            || $arg->type->kind === Type::KIND_BOOL) {
            // A scalar where a string is expected is RENDERED, as php does in
            // coercive mode (`strlen(12345)` is 5): `inttoptr` made the number
            // an address, and symfony's progress bar `str_pad($bar->getProgress(),
            // …)` faulted on the first file.
            $out .= $this->coerceToStr($arg, false);
        } else {
            $out .= $this->coerceToPtr();
        }
        // A null `?string` rides as ptr 0 (a NULL cell unboxes to payload 0);
        // string builtins must not deref it. Map a null ptr to the empty
        // string — PHP coerces null to "" for these (strlen("")=0, substr=").
        $ptr = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $ptr . ", null\n";
        $safe = $this->ssa->allocReg();
        $out .= '  ' . $safe . ' = select i1 ' . $isNull
              . ', ptr ' . $this->strSymBytes('@.cstr.empty') . ', ptr ' . $ptr . "\n";
        if ($cellTemp !== '') {
            // A string builtin gives the cell back itself ({@see freeStrTemp});
            // every other consumer left it stranded. The deferred entry drops
            // it after the builtin unless that already happened.
            $this->ssa->parkCell($safe, $cellTemp);
            $this->arrArgTempRegs[] = $safe;
            $this->arrArgTempFlavors[] = 'cellptr';
        }
        // An OWNED object temp (`get_class(mk())`, `spl_object_id(self::key($o))`)
        // is given back after the builtin, like an array temp ({@see
        // emitArrPtrArg}): a builtin reads an object argument, and one that
        // keeps it retains it. Every one of them stranded the object — WeakMap's
        // offsetExists kept each key alive.
        if ($arg->type->kind === Type::KIND_OBJ && \str_starts_with($ptr, '%')
            && $this->freshRcArgFlavor($arg) === 'obj') {
            $this->arrArgTempRegs[] = $ptr;
            $this->arrArgTempFlavors[] = 'obj';
        }
        $this->lastValue = $safe;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mir_name_keys($view)`: a plain object's walk view (fresh, consumed) with its int keys made string keys,
     * php's property names (#770). Only the emitter makes the call ({@see EmitLlvmControl::emitForeach}).
     *
     * @param Node[] $args
     */
    private function biNameKeys(array $args): string
    {
        $out = $this->emitNode($args[0]) . $this->coerceToPtr();
        return $out . $this->nameKeysIr($this->lastValue);
    }

    /** `$arr` (an owned view) through `__mir_array_name_keys`; the result in lastValue. */
    private function nameKeysIr(string $arr): string
    {
        $this->needsNameKeysFn = true;
        $this->rt->needsIntStr = true;
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return '  ' . $r . ' = call ptr @__mir_array_name_keys(ptr ' . $arr . ")\n";
    }

    /**
     * `__mir_untag_str($v): string` — the STRING behind an erased carrier,
     * whatever shape it arrived in: a NaN-boxed cell strips to its payload, a
     * scalar tag renders, and an already-raw pointer passes through unchanged
     * (the identity). The result is OWNED — a stdlib function that hands it on
     * (`preg_grep` stores it into a `string[]`) must not give away a borrow.
     *
     * The point is that a stdlib body cannot ask what its caller's array holds:
     * `array_keys()` answers boxed cells while a literal answers raw pointers,
     * and a `string[]` param reads both raw — `preg_grep(…, array_keys($a))`
     * dereferenced the NaN tag, so `./app <unknown-command>` SIGSEGV'd.
     *
     * @param Node[] $args
     */
    /**
     * `__mir_obj_bag($o): array` — an object's DYNAMIC-property bag alone, at
     * the offset its own class puts it (a class-id switch, {@see
     * EmitLlvmExpr::emitBagOfUnknownClass}).
     *
     * The printers (`__mir_dump_object` and the serialize / var_export walks
     * {@see LowerPrelude} generates) print the declared slots themselves and then
     * append what is left, so they need the bag and NOT php's `(array)` answer —
     * which is declared AND dynamic, and is what the cast now returns. Reading
     * the bag through the cast made every one of them print the declared set
     * twice and drop every dynamic property.
     *
     * @param Node[] $args
     */
    private function biObjBag(array $args): string
    {
        $a = $args[0];
        $out = $this->emitNode($a);
        $k = $a->type->kind;
        $out .= ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN)
            ? $this->cellToPtr()
            : $this->coerceToPtr();
        $out .= $this->emitBagOfUnknownClass($this->lastValue);
        // A CALL result is owned by convention — the caller's release runs on it.
        // The bag belongs to the object, so hand back a co-owned reference or the
        // first `$bag = __mir_obj_bag($v);` frees the object's own properties.
        $bagP = $this->lastValue;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        // At the DEPTH the caller will release by. The bag is typed
        // `assoc<string, cell>` ({@see InferCalls}), so the caller's release is
        // `__mir_array_release_cell` — a plain repr retain co-owns the elements
        // only when the buffer happens to carry repr bits, and the difference
        // stayed dormant only because that release never reached rc → 0. It is
        // not dormant for a symmetric release: `var_export($o)` twice printed an
        // EMPTY nested array the second time, the bag's cells having been
        // dropped by a release that never retained them.
        $out .= '  call void @__mir_array_retain_cell(ptr ' . $bagP . ")\n";
        $this->lastValue = $bagP;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * @param Node[] $args
     */
    private function biUntagStr(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $p = $this->lastValue;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_rc_retain_str(ptr ' . $p . ")\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `str_from_buffer(\Ffi\Ptr $p, int $n): string` — the explicit raw-buffer
     * → headered-string conversion (known length, binary-safe). The ONLY way a
     * raw libc buffer (calloc/read) becomes a manticore string. Routes through
     * the central factory {@see stringCoreRuntime}.
     * @param Node[] $args
     */
    private function biStrFromBuffer(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $n = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_str_new(ptr ' . $p . ', i64 ' . $n . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__unsafe_str_alloc(int $len): string` — a fresh rc-1 string of `$len`
     * unspecified bytes, filled through its address (docs/design/native/unsafe-stdlib.md).
     * @param Node[] $args
     */
    private function biUnsafeStrAlloc(array $args): string
    {
        $out = $this->emitIntArg($args[0]);
        // __mir_str_alloc counts the NUL: len = n - 1
        $n = $this->ssa->allocReg();
        $out .= '  ' . $n . ' = add i64 ' . $this->lastValue . ", 1\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_str_alloc(i64 ' . $n . ")\n";
        $e = $this->ssa->allocReg();
        $out .= '  ' . $e . ' = getelementptr i8, ptr ' . $r . ', i64 ' . $this->lastValue . "\n";
        $out .= '  store i8 0, ptr ' . $e . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__unsafe_utf8_flags(string $s): int` — what the string's header knows about its bytes ({@see \Runtime\Unsafe\utf8_flags}).
     * @param Node[] $args
     */
    private function biUnsafeUtf8Flags(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $r = $this->ssa->allocReg();
        return $this->finishI64($out . '  ' . $r . ' = call i64 @__mir_str_utf8(ptr ' . $this->lastValue . ")\n", $r);
    }

    /**
     * `__unsafe_utf8_mark(string $s, int $flags): void`
     * @param Node[] $args
     */
    private function biUnsafeUtf8Mark(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        return $this->finishI64($out . '  call void @__mir_str_utf8_mark(ptr ' . $s . ', i64 ' . $this->lastValue . ")\n", '0');
    }

    /**
     * `str_bytes(string $s): int` — the raw address of $s's DATA bytes as an
     * i64. A headered string's runtime pointer already points AT the data (the
     * rc/len header sits at negative offsets, see `__mir_strlen`), so this is a
     * representation-level ptr→i64 cast. Purpose: fill an `iovec.iov_base` in a
     * PHP-built `writev()` iov array without allocating a `\Ffi\Ptr` handle for
     * every string. Analogous to `ptr_to_int(\Ffi\Ptr)` but with a string input
     * that the type system would otherwise reject there.
     * @param Node[] $args
     */
    private function biStrBytes(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $out .= $this->coerceToI64();
        $this->lastValueType = 'i64';
        return $out;
    }
    /**
     * Raw data address of a string, preserving a null data pointer.
     *
     * Unlike `str_bytes`, this is an internal representation probe: it must
     * not map null to the immortal empty-string sentinel. The self-hosted
     * compiler uses it when rendering compile-time string literals, where an
     * empty host string is represented by a null data pointer.
     *  Node[] $args
     * @param Node[] $args
     */
    private function biRawStrBytes(array $args): string
    {
        $out = $this->emitNode($args[0]);
        if ($args[0]->type->kind === Type::KIND_CELL) {
            $out .= $this->cellToPtr();
        } elseif ($args[0]->type->kind === Type::KIND_UNKNOWN) {
            $out .= $this->unboxCellToType(Type::string_());
            $out .= $this->coerceToPtr();
        } else {
            $out .= $this->coerceToPtr();
        }
        $out .= $this->coerceToI64();
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `ptr_offset(\Ffi\Ptr $p, int $n): \Ffi\Ptr` — the address $n bytes past
     * $p. The emitter-side counterpart of Ffi\Ptr::offset(): that method lives
     * in src/Ffi, which is outside the src/Runtime tree the stdlib library is
     * built from, so stdlib code cannot call it. Needed to reach an interior C
     * struct member (utsname.machine, dirent.d_name). Unsafe: no bounds check.
     * @param Node[] $args
     */
    /**
     * `int_to_ptr(int $addr): \Ffi\Ptr` — a raw address as a Ptr handle.
     * The inverse of reading `Ffi\Ptr::$address`, for a C struct member that is
     * ITSELF a pointer: glob_t.gl_pathv is a `char **`, so walking it means
     * turning two levels of i64 back into handles. ptr_offset cannot do this —
     * it only moves within a handle you already hold.
     * A Ptr is an i64 at runtime, so this is a representation-level no-op.
     * Unsafe: the address is not validated.
     * @param Node[] $args
     */
    /**
     * `ptr_to_int(\Ffi\Ptr $p): int` — a Ptr's raw address. The mirror of
     * int_to_ptr, and the reason a `\Resource` can hold its backing handle as a
     * plain int: `Ffi\Ptr::$address` is not reachable from the stdlib (src/Ffi
     * is outside the src/Runtime tree the library is built from), and a
     * Ptr-typed property would drag the foreign-handle rc exclusions into every
     * path that touches the object.
     * A Ptr is an i64 at runtime, so this is a representation-level no-op.
     * @param Node[] $args
     */
    private function biPtrToInt(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToI64();
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `fn_to_ptr('name'): \Ffi\Ptr` — the ADDRESS of a compiled PHP function, so
     * a C library can call back into PHP (qsort's comparator, libxml2's
     * structured error handler, sqlite3's user functions, curl's write callback).
     *
     * This works at all because every PHP function is emitted as
     * `define i64 @manticore_<name>(i64, i64, …)`, and on both arm64 and x86_64
     * that is EXACTLY the C ABI for integer and pointer arguments — same
     * registers, same order. A C callee reading `int` truncates our i64 return,
     * which is what it would do to any `long`-returning function.
     *
     * The name must be a STRING LITERAL: the address is a relocation, so it has
     * to be resolved now, and a typo has to be a compile error rather than a
     * link error. That reference is also what keeps the function alive — the
     * only dead-stripping here is the linker's, and `ptrtoint @sym` is a real
     * reference to it.
     *
     * Everything the uniform i64 ABI cannot carry is REFUSED rather than
     * miscompiled; see {@see checkCallbackSignature}.
     *
     * @param Node[] $args
     */
    private function biFnToPtr(array $args): string
    {
        $a0 = $args[0];
        if ($a0->kind !== Node::KIND_STRING_CONST) {
            throw new \RuntimeException(
                'fn_to_ptr() needs a string LITERAL function name — the address is '
                . 'a relocation resolved at compile time, not a runtime lookup');
        }
        $name = \ltrim($a0->value, '\\');
        $sym = $this->callbackTarget($name);
        $target = '@manticore_' . $this->mangle($sym);
        // C may call it: an exception it leaves set is polled after every FFI call ({@see \Compile\Mir\EhLowerIr}).
        $this->libcExtra['ccallable:' . $sym] = '; mc.ccallable ' . $target;
        // C gets a trampoline, not the function: C keeps calling (qsort calls
        // the comparator again after it threw), so a call that finds an
        // exception pending does nothing, and one that leaves it pending answers
        // 0, never undef. EhLowerIr leaves `@__mc_cc.*` unlowered.
        $n = \count($this->sigs->paramTypes[$sym] ?? []);
        $ps = [];
        $as = [];
        for ($i = 0; $i < $n; $i++) { $ps[] = 'i64 %a' . (string)$i; $as[] = 'i64 %a' . (string)$i; }
        $tramp = '@"__mc_cc.' . \substr($target, 1) . '"';
        $this->libcExtra['cctramp:' . $sym] = 'define i64 ' . $tramp . '(' . \implode(', ', $ps) . ") {\nentry:\n"
            . "  %p = load ptr, ptr @__mc_exc\n  %pn = icmp ne ptr %p, null\n  br i1 %pn, label %skip, label %go\n"
            . "go:\n  %r = call i64 " . $target . '(' . \implode(', ', $as) . ")\n"
            . "  %q = load ptr, ptr @__mc_exc\n  %qn = icmp ne ptr %q, null\n"
            . "  %v = select i1 %qn, i64 0, i64 %r\n  ret i64 %v\n"
            . "skip:\n  ret i64 0\n}";
        $this->lastValue = $tramp;
        $this->lastValueType = 'ptr';
        return '';
    }

    /**
     * Resolve `$name` to the symbol `fn_to_ptr` should take the address of, or
     * throw with the reason it cannot be a C callback.
     */
    private function callbackTarget(string $name): string
    {
        $sig = $this->sigs->paramTypes[$name] ?? null;
        if ($sig === null) {
            throw new \RuntimeException(
                'fn_to_ptr(): no such function `' . $name . '`');
        }
        $this->checkCallbackSignature($name, $sig);
        return $name;
    }

    /**
     * A C callback rides the uniform i64 ABI, so its signature has to fit in it.
     *
     * REFUSED, each for a reason that would otherwise be a silent miscompile:
     *  - `float` param or return — floats travel in FP registers under both
     *    AAPCS and SysV, and this ABI puts every argument in a GP register. The
     *    callee would read an unrelated register.
     *  - `string` / `array` param — a C caller passes a bare `char *` or struct
     *    pointer, and those types mean a HEADERED string / our array layout. Take
     *    `\Ffi\Ptr` and convert with `cstr_to_str` / `str_from_buffer`.
     *  - by-reference param — there is no caller variable to write back to.
     *  - variadic — a C varargs callback cannot be expressed as a PHP function.
     *
     * @param array<int,\Compile\Mir\Type|null> $params
     */
    private function checkCallbackSignature(string $name, array $params): void
    {
        $where = 'fn_to_ptr(): `' . $name . '` cannot be a C callback — ';
        if ($this->sigs->returnsByRef[$name] ?? false) {
            throw new \RuntimeException($where . 'it returns by reference');
        }
        $rt = $this->sigs->returnType[$name] ?? null;
        if ($rt !== null && $rt->kind === Type::KIND_FLOAT) {
            throw new \RuntimeException($where . 'a float return travels in an FP '
                . 'register, which the uniform i64 ABI does not use');
        }
        $refs = $this->sigs->refParams[$name] ?? [];
        foreach ($params as $i => $pt) {
            if ($refs[$i] ?? false) {
                throw new \RuntimeException($where . 'parameter #' . ($i + 1)
                    . ' is by reference, and a C caller has no variable to bind');
            }
            if ($pt === null) {
                continue;
            }
            if ($pt->kind === Type::KIND_FLOAT) {
                throw new \RuntimeException($where . 'parameter #' . ($i + 1)
                    . ' is a float, which travels in an FP register');
            }
            if ($pt->kind === Type::KIND_STRING || $pt->isArray()) {
                throw new \RuntimeException($where . 'parameter #' . ($i + 1)
                    . ' is a ' . ($pt->kind === Type::KIND_STRING ? 'string' : 'array')
                    . ' — a C caller passes a bare pointer, not our layout. Take '
                    . '\\Ffi\\Ptr and convert with cstr_to_str / str_from_buffer');
            }
        }
    }

    /**
     * @param Node[] $args
     */
    private function biIntToPtr(array $args): string
    {
        $out = $this->emitIntArg($args[0]);
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * @param Node[] $args
     */
    private function biPtrOffset(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $off = $this->lastValue;
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i8, ptr ' . $p . ', i64 ' . $off . "\n";
        $this->lastValue = $gp;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `peek_iN(\Ffi\Ptr $p, int $off): int` — load a native integer of $bits
     * width from a raw address at a byte offset, widened to i64 ($signed →
     * sext, else zext). The read boundary for FFI out-params, pointer-array
     * results (a PCRE2 ovector of size_t pairs) and C struct fields, whose
     * widths vary per member and per host (`struct stat`'s st_mode is 2 bytes
     * on Darwin and 4 on Linux). Unsafe: no bounds check.
     * @param Node[] $args
     */
    private function biPeek(array $args, int $bits, bool $signed): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $off = $this->lastValue;
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i8, ptr ' . $p . ', i64 ' . $off . "\n";
        $ty = 'i' . $bits;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load ' . $ty . ', ptr ' . $gp . "\n";
        if ($bits < 64) {
            $w = $this->ssa->allocReg();
            $out .= '  ' . $w . ' = ' . ($signed ? 'sext' : 'zext') . ' ' . $ty
                  . ' ' . $r . " to i64\n";
            $r = $w;
        }
        return $this->finishI64($out, $r);
    }

    /**
     * `poke_iN(\Ffi\Ptr $p, int $off, int $v): int` — store the low $bits of
     * $v at a byte offset. The write counterpart of {@see biPeek}: the only
     * way to build a C struct (timeval, sockaddr, pollfd) for an FFI call,
     * since the FFI wrapper passes scalars only. Yields 0. Unsafe: no bounds
     * check.
     * @param Node[] $args
     */
    private function biPoke(array $args, int $bits): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $off = $this->lastValue;
        $out .= $this->emitIntArg($args[2]);
        $v = $this->lastValue;
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i8, ptr ' . $p . ', i64 ' . $off . "\n";
        $ty = 'i' . $bits;
        $sv = $v;
        if ($bits < 64) {
            $sv = $this->ssa->allocReg();
            $out .= '  ' . $sv . ' = trunc i64 ' . $v . ' to ' . $ty . "\n";
        }
        $out .= '  store ' . $ty . ' ' . $sv . ', ptr ' . $gp . "\n";
        return $this->finishI64($out, '0');
    }

    /**
     * `peek_f64(\Ffi\Ptr $p, int $off): float` — the C `double` at a byte offset.
     * @param Node[] $args
     */
    private function biPeekF64(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $off = $this->lastValue;
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i8, ptr ' . $p . ', i64 ' . $off . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load double, ptr ' . $gp . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'double';
        return $out;
    }

    /**
     * `poke_f64(\Ffi\Ptr $p, int $off, float $v): int` — store a C `double` at a
     * byte offset (a va_list slot, a struct field). Yields 0.
     * @param Node[] $args
     */
    private function biPokeF64(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $off = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceDoubleOperand($args[2]);
        $v = $this->lastValue;
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr i8, ptr ' . $p . ', i64 ' . $off . "\n";
        $out .= '  store double ' . $v . ', ptr ' . $gp . "\n";
        return $this->finishI64($out, '0');
    }

    /**
     * `cstr_to_str(\Ffi\Ptr $p): string` — NUL-terminated raw C-string →
     * headered string (the single libc-strlen boundary, in the central core).
     * For OS/FFI char* (argv entries, uname buffer) whose length isn't known.
     * @param Node[] $args
     */
    private function biCstrToStr(array $args): string
    {
        $out = $this->emitFfiPtrArg($args[0]);
        $out .= $this->coerceToPtr();
        $p = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_str_from_cstr(ptr ' . $p . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `STDIN` / `STDOUT` / `STDERR` → libc's own FILE* global (a resource,
     * obj<Ffi\Ptr>). The `manticore_std*` accessor is emitted in the preamble
     * (needsStdStreams) loading the platform symbol.
     */
    private function biStdStream(string $stream): string
    {
        $this->rt->needsStdStreams = true;
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . ' = call ptr @manticore_' . $stream . "()\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_errno()` → the current thread's errno as an int.
     *
     * errno is not a symbol — it is `*<accessor>()`, and the accessor is named per
     * host: Darwin `__error()`, glibc/musl `__errno_location()`, both `int*`.
     * Binding both by name fails AT LINK on whichever host lacks the other, so the
     * choice moves to runtime via `extern_weak`: declare BOTH (an absent one's
     * address is null in the loaded image), null-test `@__error`, and call whichever
     * is present. One binary, both hosts, no per-target build and no C shim — the
     * mechanism that also closes the stat/__xstat gap on glibc < 2.33.
     */
    private function biErrno(): string
    {
        $this->libcExtra['__error'] = 'declare extern_weak ptr @__error()';
        $this->libcExtra['__errno_location'] = 'declare extern_weak ptr @__errno_location()';
        // These two are extern_weak without an `#[Ffi\Weak]` binding behind them,
        // which is why the driver's `-Wl,-U` set is collected from the EMITTER
        // rather than from FunctionDef: a set derived from the attribute alone
        // would silently drop the errno pair.
        $this->weakSyms['__error'] = true;
        $this->weakSyms['__errno_location'] = true;
        $slot = $this->ssa->allocReg();
        $out = '  ' . $slot . " = alloca ptr\n";
        $has = $this->ssa->allocReg();
        $out .= '  ' . $has . " = icmp ne ptr @__error, null\n";
        $dar = $this->ssa->allocLabel('errno.darwin');
        $gli = $this->ssa->allocLabel('errno.glibc');
        $done = $this->ssa->allocLabel('errno.done');
        $out .= '  br i1 ' . $has . ', label %' . $dar . ', label %' . $gli . "\n";
        $out .= $dar . ":\n";
        $p1 = $this->ssa->allocReg();
        $out .= '  ' . $p1 . " = call ptr @__error()\n";
        $out .= '  store ptr ' . $p1 . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $gli . ":\n";
        $p2 = $this->ssa->allocReg();
        $out .= '  ' . $p2 . " = call ptr @__errno_location()\n";
        $out .= '  store ptr ' . $p2 . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $done . ":\n";
        $ep = $this->ssa->allocReg();
        $out .= '  ' . $ep . ' = load ptr, ptr ' . $slot . "\n";
        $ev = $this->ssa->allocReg();
        $out .= '  ' . $ev . ' = load i32, ptr ' . $ep . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = sext i32 ' . $ev . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mir_to_cell($v)` → NaN-box $v to a tagged cell by its static type. Used
     * to store a nested array as a proper array-cell into an erased (`array`)
     * container — the raw store path keeps the boxed i64 intact, so a read-back
     * sees the ARRAY tag (getopt repeats: `$o[$k] = [$o[$k], $v]`).
     * @param Node[] $args
     */
    private function biToCell(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        return $out;
    }

    /**
     * `__mir_fa_take($declared)` — the func-args prologue. Takes this frame's
     * argument count off the side channel and empties it, falling back to the
     * declared parameter count when no call site pushed one.
     *
     * Emitted as a CALL to the shared `@__mir_fa_take` (not inlined here): the
     * global it clears is `linkonce_odr`, so user.o and stdlib.o must reach the
     * same slot through the same body.
     * @param Node[] $args
     */
    private function biFuncArgsTake(array $args): string
    {
        $this->rt->needsFuncArgs = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_fa_take(i64 ' . $this->lastValue . ")\n";
        return $this->finishI64($out, $r);
    }

    /**
     * `function_exists($var)` with a non-literal name — a scan of the
     * closed-world table ({@see EmitLlvmModule}). The literal form still folds
     * at compile time; both are decided by the same predicate, so they agree.
     * @param Node[] $args
     */
    private function biFnExists(array $args): string
    {
        $this->rt->needsFnExists = true;
        $out = $this->emitPtrArg($args[0]);
        $nm = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_fn_exists(ptr ' . $nm . ")\n";
        $out .= $this->freeStrTemp($args[0], $nm);
        return $this->finishI64($out, $r);
    }

    /**
     * `require`/`include <path>` — what the expression EVALUATES to.
     *
     * Whole-program AOT already compiled the target's declarations in, and its
     * top-level statements already ran inline; what was missing is the value a
     * file ending in `return [...]` / `return function (…) {…}` hands back.
     * Each such file stores that value in a global ({@see
     * \Manticore\__mc_include_slot}), and this resolves a path to the right one.
     *
     * A chain rather than a table because the set is closed and small, and it
     * is the same shape the dynamic function-name dispatch uses. The path is
     * compared RESOLVED — a program reaches one file by several spellings
     * (`__DIR__ . '/x.php'`, `./x.php`), and the slot is keyed on the real path.
     *
     * Three answers, matching php's three: a compile unit that returned a value
     * gives it; one that returned nothing gives `int(1)`; a path that is not a
     * compile unit at all gives `false`, which is what php's `include` of a
     * missing file gives. The middle and the last are only distinguishable
     * because every compiled path is registered, not just the ones that return.
     * @param Node[] $args
     */
    private function biRequireValue(array $args): string
    {
        $req = (isset($args[1]) && \Compile\Mir\IntConst::isConstInt($args[1]) && \Compile\Mir\IntConst::valueOf($args[1]) === 1) ? '1' : '0';
        $out = $this->emitNode($args[0]);
        // A path built on an erased channel is a string CELL (symfony's
        // polyfill-mbstring `require $file` in getData), and realpath read its
        // tag bits — the same unbox {@see emitNewDynObj} takes for a class name.
        $ak = $args[0]->type->kind;
        if ($ak === Type::KIND_CELL || $ak === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $out .= $this->unboxCellToType(Type::string_());
        }
        $out .= $this->coerceToPtr();
        $pathP = $this->lastValue;
        $slots = $this->includeSlots;
        if (\count($slots) === 0 && !isset($this->definedFns[$this->mangle('__mc_require_runtime')])) {
            $this->rt->needsTagged = true;
            $f = $this->ssa->allocReg();
            $out .= '  ' . $f . " = call i64 @__manticore_box_bool(i64 0)\n";
            $this->markCellBoxed($f);
            return $this->finishI64($out, $f);
        }
        // ONE copy per module, CALLED — not spliced into every site. The chain has
        // one arm per COMPILE UNIT (a strcmp, an icmp, a branch and two labels),
        // so a site costs O(files) and a program costs O(sites x files): symfony's
        // 556 `require`/`include` sites over 6592 units is ~3.7 M arms, on the
        // order of a gigabyte of IR from this construct alone. Same shape, and the
        // same fix, as the class-table walk {@see emitObjectVarsFn}.
        $this->needsInclResolveFn = true;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @' . $this->mirHelperSym('__mir_incl_resolve') . '(ptr ' . $pathP . ', i64 ' . $req . ")\n";
        return $this->finishI64($out, $r);
    }

    /** The one shared body {@see biRequireValue} calls. Emitted beside the
     *  function bodies (not the preamble) when a site asked for it. */
    private function emitInclResolveFn(): string
    {
        $body = $this->emitInclResolveInline('%incl.path', '%incl.req');
        // `optnone` for the same reason as {@see emitObjectVarsFn}: a linear
        // strcmp walk over the include table is cold by construction — each
        // `require` of a given file runs once — and optimization cost grows
        // faster than function size.
        return 'define linkonce_odr i64 @' . $this->mirHelperSym('__mir_incl_resolve') . "(ptr %incl.path, i64 %incl.req) noinline optnone {\n"
            . "entry:\n" . $body . '  ret i64 ' . $this->lastValue . "\n}\n\n";
    }

    /**
     * The chain itself, specialized from THIS module's include-slot table — which
     * is why the body is `internal` and not `linkonce_odr`: a shared symbol would
     * let the linker pick another module's table.
     */
    private function emitInclResolveInline(string $pathP, string $req): string
    {
        $out = '';
        $slots = $this->includeSlots;
        $this->rt->needsTagged = true;
        $this->rt->needsStrcmp = true;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $notFound = $this->ssa->allocReg();
        $out .= '  ' . $notFound . " = call i64 @__manticore_box_bool(i64 0)\n";
        $out .= '  store i64 ' . $notFound . ', ptr ' . $res . "\n";
        // Resolve the incoming path the same way the keys were resolved, so a
        // relative spelling still matches. A NULL result (the file is gone)
        // leaves the original pointer, which then simply matches nothing.
        $this->libcExtra['realpath'] = 'declare ptr @realpath(ptr, ptr)';
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = call ptr @realpath(ptr ' . $pathP . ", ptr null)\n";
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rp . ", null\n";
        $keyP = $this->ssa->allocReg();
        $out .= '  ' . $keyP . ' = select i1 ' . $isNull . ', ptr ' . $pathP . ', ptr ' . $rp . "\n";
        $endL = $this->ssa->allocLabel('incl.end');
        foreach ($slots as $absPath => $slot) {
            $hitL = $this->ssa->allocLabel('incl.hit');
            $nextL = $this->ssa->allocLabel('incl.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr '
                  . $this->litStr($absPath) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            if ($slot === '') {
                // A compile unit with no top-level return — php's int(1).
                $one = $this->ssa->allocReg();
                $out .= '  ' . $one . " = call i64 @__manticore_box_int(i64 1)\n";
                $out .= '  store i64 ' . $one . ', ptr ' . $res . "\n";
            } elseif (isset($this->includeUnits[$absPath]) && isset($this->definedFns[$this->mangle($this->includeUnits[$absPath])])) {
                // A file whose top level runs when it is first required.
                $v = $this->ssa->allocReg();
                $out .= '  ' . $v . ' = call i64 @manticore_' . $this->mangle($this->includeUnits[$absPath]) . "()\n";
                $out .= '  store i64 ' . $v . ', ptr ' . $res . "\n";
            } else {
                $v = $this->ssa->allocReg();
                $out .= '  ' . $v . ' = load i64, ptr @g_' . $slot . "\n";
                // A call result is +1 for every consumer (Ownership::storedOwned); the
                // slot keeps its own count, so hand out a retained copy.
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= '  call void @__mir_cell_retain(i64 ' . $v . ")\n";
                $out .= '  store i64 ' . $v . ', ptr ' . $res . "\n";
            }
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        $out .= $this->inclRuntimeFallback($pathP, $res, $req);
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        // realpath(.., NULL) mallocs its answer; every call leaked it.
        $this->libcExtra['free'] = 'declare void @free(ptr)';
        $out .= '  call void @free(ptr ' . $rp . ")\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        // NOT marked. Two of three stores into $res box by construction
        // (box_bool/box_int, right above), but the third — a compile unit
        // WITH a return — loads `@g_<slot>`, an existing global whose own
        // provenance this function does not construct; $loaded merges all
        // three through one alloca, so it inherits the least-proven of them.
        // Marking it boxed would assert something not established here.
        return $this->finishI64($out, $loaded);
    }

    /**
     * A path that is no compile unit: a file the program WROTE at run time
     * (symfony's router cache, `require`d back). `__mc_require_runtime` reads it
     * when it is pure data and answers false otherwise — php's answer for a
     * missing file, and what this chain answered for every such path.
     */
    private function inclRuntimeFallback(string $pathP, string $res, string $req): string
    {
        if (!isset($this->definedFns[$this->mangle('__mc_require_runtime')])) { return ''; }
        $pi = $this->ssa->allocReg();
        $out = '  ' . $pi . ' = ptrtoint ptr ' . $pathP . " to i64\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = call i64 @manticore___mc_require_runtime(i64 ' . $pi . ', i64 ' . $req . ")\n";
        return $out . '  store i64 ' . $v . ', ptr ' . $res . "\n";
    }

    /**
     * `__mir_fa_takex()` — the overflow half of the func-args prologue: the
     * vec[cell] of arguments written past this frame's parameter list, or a
     * null vec when the caller wrote none.
     */
    private function biFuncArgsTakeExtra(): string
    {
        $this->rt->needsFuncArgs = true;
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . " = call i64 @__mir_fa_takex()\n";
        return $this->finishI64($out, $r);
    }

    /** `$argc` source: the captured process argc (preamble cli_argv block). */
    private function biCliArgc(): string
    {
        $this->rt->needsCliArgv = true;
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . " = call i64 @manticore_cli_argc()\n";
        return $this->finishI64($out, $r);
    }

    /**
     * `__mir_argv_at($i)` → the i-th raw libc C-string (no rc header); the
     * caller copies it via cstr_to_str. NULL out of bounds.
     * @param Node[] $args
     */
    private function biCliArgvAt(array $args): string
    {
        $this->rt->needsCliArgv = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $i = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @manticore_cli_argv(i64 ' . $i . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `$s[$i]` read as a raw byte — what {@see Passes\DemoteCharLocals} rewrites a
     * character read to once it has proved the character is never observed AS a
     * string. Not user-callable: the pass synthesizes it.
     *
     * @param \Compile\Mir\Node[] $args
     */
    private function biStrByteAt(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        // The OFFSET, so a tagged index has to leave its box — same rule as the
        // undemoted `$s[$i]` ({@see Passes\EmitLlvmArrays::emitArrayAccess}).
        // Missing it here was invisible in every obvious way: the demotion only
        // fires when the character is compared to one-char literals and never
        // used AS a string, so ADDING a `. $c .` to a debug line disables the
        // pass and the bug with it.
        $out .= $this->coerceIntArg($args[1]);
        $i = $this->lastValue;
        if (\count($args) === 3) { $out .= $this->strOffsetRangeCheck($s, $i); }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_str_byte_at(ptr ' . $s
              . ', i64 ' . $i . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        return $this->finishI64($out, $reg);
    }

    /** `$_ENV` / `$_SERVER` source: how many "KEY=VALUE" entries `environ` has. */
    private function biEnvCount(): string
    {
        $this->rt->needsEnviron = true;
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . " = call i64 @manticore_env_count()\n";
        return $this->finishI64($out, $r);
    }

    /**
     * `__mir_env_at($i)` → the i-th raw "KEY=VALUE" C-string (no rc header);
     * the caller copies it via cstr_to_str. Bounded by __mir_env_count().
     * @param Node[] $args
     */
    private function biEnvAt(array $args): string
    {
        $this->rt->needsEnviron = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $i = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @manticore_env_at(i64 ' . $i . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mir_clock_ns($clock)` → nanoseconds off a POSIX clock. The argument is a
     * LOGICAL clock (0 wall-clock, else monotonic); the runtime wrapper maps it to
     * the host's own id. Deliberately NOT resolved here: `host_os()` rides the
     * libc uname/calloc bindings, whose bodies are empty under the Zend seed, so
     * an emitter that calls it crashes the cold bootstrap.
     * @param Node[] $args
     */
    private function biClockNs(array $args): string
    {
        $this->rt->needsClock = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $id = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore_clock_ns(i64 ' . $id . ")\n";
        return $this->finishI64($out, $r);
    }

    /**
     * `__mc_pool_start($submitFd, $doneFd)` → starts one detached blocking-offload
     * worker thread ({@see EmitLlvmModule::offloadRuntime}); 0 or the pthread errno.
     * @param Node[] $args
     */
    private function biPoolStart(array $args): string
    {
        $this->rt->needsPool = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $sub = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $done = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mc_pool_start(i64 ' . $sub . ', i64 ' . $done . ")\n";
        return $this->finishI64($out, $r);
    }

    /**
     * @param Node[] $args
     */
    private function biMbAsciiRun(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $from = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceToI64();
        $to = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_ascii_run(ptr ' . $s . ', i64 ' . $from . ', i64 ' . $to . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        return $this->finishI64($out, $reg);
    }

    /**
     * @param Node[] $args
     */
    private function biStrCmpBytes(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $a = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $b = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceToI64();
        $lim = $this->lastValue;
        $out .= $this->emitNode($args[3]);
        $out .= $this->coerceToI64();
        $fold = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_str_cmp_bytes(ptr ' . $a . ', ptr ' . $b . ', i64 ' . $lim . ', i64 ' . $fold . ")\n";
        $out .= $this->freeStrTemp($args[0], $a);
        $out .= $this->freeStrTemp($args[1], $b);
        return $this->finishI64($out, $reg);
    }

    /**
     * @param Node[] $args
     */
    private function biStrlen(array $args): string
    {
        // Binary-safe O(1): the central reader loads len@-16 (null-safe). Every
        // `string` is headered by construction (raw buffers are \Ffi\Ptr and
        // reach a string only via str_from_buffer / cstr_to_str).
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_strlen(ptr ' . $a0 . ")\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        return $this->finishI64($out, $reg);
    }

    /** @param Node[] $args  count/sizeof — vec length at byte offset 0. */
    private function biCount(array $args): string
    {
        // `count($obj)` on a Countable object → `$obj->count()`.
        if ($args[0]->type->kind === Type::KIND_OBJ
            && $this->classImplements($args[0]->type->class ?? '', 'Countable')) {
            $mc = new \Compile\Mir\MethodCall_($args[0], 'count', [], Type::int_());
            return $this->emitMethodCall($mc);
        }
        // The same dispatch with the receiver ERASED. `count($sxe->book)` and
        // every count() over a `X|false` loader result arrive here as a cell, and
        // the array path below loaded the OBJECT HEADER as a vec length.
        if (($args[0]->type->kind === Type::KIND_CELL
                || $args[0]->type->kind === Type::KIND_UNKNOWN)
            && $this->ifaceMethodHolders('Countable', 'count') !== []) {
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToI64();
            return $this->emitCountableOrArray($out, $this->lastValue, $args[0], '', '', $this->freshRcArgFlavor($args[0]));
        }
        $out = $this->emitArrOrEmptyArg($args[0]);
        $out .= $this->arrayCountFromPtrIr($this->lastValue);
        return $this->finishI64($out, $this->lastValue);
    }

    /**
     * `array_key_exists($k, $a)` → one hash probe: `__mir_array_isset_int` /
     * `_str` / `_cell`, which answer KEY presence (a NULL value counts) and fold
     * a canonical decimal string onto its int key; a null / bool / float key
     * takes php's key cast. An erased operand that holds no array answers
     * false; an object operand or a key of any other kind is left to the
     * stdlib body (null).
     *
     * @param Node[] $args
     */
    private function biArrayKeyExists(array $args): ?string
    {
        if (\count($args) !== 2) { return null; }
        $kk = $args[0]->type->kind;
        $ak = $args[1]->type->kind;
        if ($ak !== Type::KIND_ARRAY && $ak !== Type::KIND_CELL && $ak !== Type::KIND_UNKNOWN) { return null; }
        if ($kk === Type::KIND_INT) {
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToI64();
            $key = $this->lastValue;
            $out .= $this->emitArrOrEmptyArg($args[1]);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__mir_array_isset_int(ptr ' . $this->lastValue . ', i64 ' . $key . ")\n";
            return $this->finishI64($out, $r);
        }
        if ($kk === Type::KIND_STRING) {
            $out = $this->emitPtrArg($args[0]);
            $key = $this->lastValue;
            $out .= $this->emitArrOrEmptyArg($args[1]);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__mir_array_isset_str(ptr ' . $this->lastValue . ', ptr ' . $key . ", i64 0, i64 0)\n";
            $out .= $this->freeStrTemp($args[0], $key);
            return $this->finishI64($out, $r);
        }
        $scalar = $kk === Type::KIND_NULL || $kk === Type::KIND_BOOL || $kk === Type::KIND_FLOAT;
        if ($kk !== Type::KIND_CELL && !$scalar) { return null; }
        // A `mixed` key, or a null / bool / float one boxed to its cell:
        // `__mir_array_isset_cell` applies php's key cast.
        $this->rt->needsCellKey = true;
        $out = $this->emitNode($args[0]);
        $fresh = !$scalar && $this->isFreshCellTemp($args[0]);
        $out .= $scalar ? $this->boxToCell($args[0]->type) : $this->coerceToI64();
        $key = $this->lastValue;
        $out .= $this->emitArrOrEmptyArg($args[1]);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_array_isset_cell(ptr ' . $this->lastValue . ', i64 ' . $key . ")\n";
        if ($fresh) { $out .= $this->rcReleaseReg($key, 'cell'); }
        return $this->finishI64($out, $r);
    }

    /**
     * Emit an array operand of a builtin that only INSPECTS it, leaving the
     * buffer pointer in lastValue (`ptr`). An erased operand not holding an
     * array reads as the empty array. A fresh temp is registered for release.
     */
    private function emitArrOrEmptyArg(Node $a): string
    {
        $out = $this->emitNode($a);
        $arrPtrCellWord = $this->lastValue;
        if ($a->type->kind === Type::KIND_CELL) {
            $out .= $this->cellToPtr();
        } elseif ($a->type->kind === Type::KIND_UNKNOWN) {
            // An ERASED operand is not known to be an array, and `inttoptr` of a
            // tagged word read its tag bits as a length — `count()` over a value
            // yielded by a generator behind an `iterable` answered garbage. Same
            // classification `foreach` makes ({@see arrayPtrOrEmptyIr}): a boxed
            // array is untagged, a raw one is accepted on its allocator magic,
            // and anything else counts as the empty array (php counts a
            // non-countable as 1 and warns; 0 is the direction the rest of the
            // erased handling already takes).
            $out .= $this->coerceToI64();
            $out .= $this->arrayPtrOrEmptyIr($this->lastValue);
            $this->lastValue = $this->arrayPtrReg;
            $this->lastValueType = 'ptr';
        } else {
            $out .= $this->coerceToPtr();
        }
        $arrPtr = $this->lastValue;
        // A 'cell' release wants the TAGGED word; handing it the masked payload
        // makes `__mir_cell_drop` a no-op, so the release was emitted and freed
        // nothing ({@see emitArrPtrArg}, which had the same hole).
        $cellWord = $a->type->kind === Type::KIND_CELL ? $arrPtrCellWord : '';
        // ★ A FRESH array temp dies after the builtin. Only for a builtin whose
        // result cannot reference an element (`count`, `array_key_exists`).
        // `count(explode($d, $s))` leaked the whole exploded vec on every call.
        $af = $this->freshRcArgFlavor($a);
        $relReg = $arrPtr;
        // The same i64 invariant {@see emitArrPtrArg} keeps.
        if ($af === 'cell' && \str_starts_with($relReg, '%')) {
            $relReg = $cellWord;
            if ($relReg === '') {
                $relReg = $this->ssa->allocReg();
                $out .= '  ' . $relReg . ' = ptrtoint ptr ' . $arrPtr . " to i64\n";
            }
        }
        if ($af !== '' && \str_starts_with($relReg, '%')) {
            $this->arrArgTempRegs[] = $relReg;
            $this->arrArgTempFlavors[] = $af;
        }
        $this->lastValue = $arrPtr;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `count($x, $mode)` after LowerExprs rewrote it to `__mc_count_recursive`
     * / `__mc_count_mode`: answer a COUNTABLE receiver here instead of letting
     * the walker run. php ignores the mode for a Countable and always returns
     * `->count()`; the walker would have `foreach`ed the object — its public
     * properties, or a Traversable's yields — and answered a different number.
     *
     * Returns null for everything else, which is emitCall's "not a builtin"
     * answer, so the ordinary stdlib call is emitted unchanged.
     */
    private function biCountableModeCall(Call $c): ?string
    {
        if ($c->args === []) { return null; }
        $arg = $c->args[0];
        // A statically known Countable — identical to {@see biCount}'s first arm.
        if ($arg->type->kind === Type::KIND_OBJ
            && $this->classImplements($arg->type->class ?? '', 'Countable')) {
            // The mode is evaluated for its side effects and discarded: php
            // evaluates every argument before it looks at the receiver.
            $pre = '';
            if (\count($c->args) === 2) {
                $pre = $this->emitNode($c->args[1]);
                $pre .= $this->coerceToI64();
            }
            $mc = new \Compile\Mir\MethodCall_($arg, 'count', [], Type::int_());
            return $pre . $this->emitMethodCall($mc);
        }
        // The receiver ERASED. Same tag dispatch as `count($erased)`, except the
        // non-object arm is the walker call rather than a header read.
        if (($arg->type->kind !== Type::KIND_CELL && $arg->type->kind !== Type::KIND_UNKNOWN)
            || $this->ifaceMethodHolders('Countable', 'count') === []) {
            return null;
        }
        $out = $this->emitNode($arg);
        $af = $this->freshRcArgFlavor($arg);
        $out .= $this->boxToCell($arg->type, $arg);
        $cv = $this->lastValue;
        $modeReg = '';
        if (\count($c->args) === 2) {
            $out .= $this->emitNode($c->args[1]);
            $out .= $this->coerceToI64();
            $modeReg = $this->lastValue;
        }
        return $this->emitCountableOrArray($out, $cv, $arg, $c->function, $modeReg, $af);
    }

    /**
     * The live element count of the array at `$ptr` — physical length minus the
     * tombstone counter. lastValue ← the i64 count.
     *
     * Split out of {@see biCount} so the erased Countable path
     * ({@see emitCountableOrArray}) can reuse the identical arithmetic in its
     * non-object arm instead of restating it.
     */
    private function arrayCountFromPtrIr(string $ptr): string
    {
        $out = '';
        // An empty `[]` vec/assoc literal lowers to a null ptr; redirect a
        // null base to the zero-word so the length load reads 0 rather than
        // dereferencing address 0.
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $ptr . ", null\n";
        $safe = $this->ssa->allocReg();
        $out .= '  ' . $safe . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $ptr . "\n";
        $physlen = $this->ssa->allocReg();
        $out .= '  ' . $physlen . ' = load i64, ptr ' . $safe . "\n";
        // count() is the LIVE element count: physical entries minus the
        // tombstone counter in the flags word (bits 8-35). A never-unset array
        // has 0 there, so count == physical len as before. The flags load off
        // the zero-word (null path) is same-page and its value is discarded by
        // the select — count of an empty array stays 0.
        // MASKED: the internal pointer sits above the tombstone field, so an
        // unmasked shift would subtract the cursor position from the length.
        $flp = $this->ssa->allocReg();
        $out .= '  ' . $flp . ' = getelementptr inbounds i8, ptr ' . $safe . ', i64 '
              . (string) \Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $flags = $this->ssa->allocReg();
        $out .= '  ' . $flags . ' = load i64, ptr ' . $flp . "\n";
        $tombSh = $this->ssa->allocReg();
        $out .= '  ' . $tombSh . ' = lshr i64 ' . $flags . ', '
              . (string) \Compile\MemoryAbi::ARRAY_TOMB_SHIFT . "\n";
        $tomb0 = $this->ssa->allocReg();
        $out .= '  ' . $tomb0 . ' = and i64 ' . $tombSh . ', '
              . (string) \Compile\MemoryAbi::ARRAY_TOMB_VALUE_MASK . "\n";
        $tomb = $this->ssa->allocReg();
        $out .= '  ' . $tomb . ' = select i1 ' . $isNull . ', i64 0, i64 ' . $tomb0 . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = sub i64 ' . $physlen . ', ' . $tomb . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `count($erased)` where some class in the table is Countable: branch on the
     * runtime tag. An object cell (nibble 8) dispatches count() on its class_id;
     * anything else keeps the ordinary array count.
     *
     * `$walkerFn` swaps that non-object arm for a call to the moded stdlib entry
     * ({@see biCountableModeCall}) — emitted HERE, from the cell already in
     * `$cv`, rather than by re-entering emitCall, which would evaluate the
     * receiver expression a second time. `$modeReg` is the walker's second
     * argument when it takes one.
     */
    private function emitCountableOrArray(string $out, string $cv, Node $arg,
                                          string $walkerFn = '', string $modeReg = '', string $argFlavor = ''): string
    {
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $cv . ", -4503599627370496\n";
        $ts = $this->ssa->allocReg();
        $out .= '  ' . $ts . ' = lshr i64 ' . $cv . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $ts . ", 15\n";
        $isObjNib = $this->ssa->allocReg();
        $out .= '  ' . $isObjNib . ' = icmp eq i64 ' . $nib . ", 8\n";
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = and i1 ' . $isBox . ', ' . $isObjNib . "\n";
        $objL = $this->ssa->allocLabel('cnt.obj');
        $arrL = $this->ssa->allocLabel('cnt.arr');
        $endL = $this->ssa->allocLabel('cnt.end');
        $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $arrL . "\n";

        $out .= $objL . ":\n";
        $pm = $this->ssa->allocReg();
        $out .= '  ' . $pm . ' = and i64 ' . $cv . ", 281474976710655\n";
        $pp = $this->ssa->allocReg();
        $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
        $out .= $this->emitErasedIfaceCall($pp, 'Countable', 'count', []);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $arrL . ":\n";
        if ($walkerFn === '') {
            $out .= $this->arrayPtrOrEmptyIr($cv);
            $out .= $this->arrayCountFromPtrIr($this->arrayPtrReg);
        } else {
            $mangled = $this->mangle($walkerFn);
            if (!isset($this->definedFns[$mangled])) {
                $this->libcExtra['manticore_' . $mangled] =
                    'declare i64 @manticore_' . $mangled
                    . ($modeReg === '' ? '(i64)' : '(i64, i64)');
            }
            $wr = $this->ssa->allocReg();
            $out .= '  ' . $wr . ' = call i64 @manticore_' . $mangled . '(i64 ' . $cv
                  . ($modeReg === '' ? '' : ', i64 ' . $modeReg) . ")\n";
            $this->lastValue = $wr;
            $this->lastValueType = 'i64';
        }
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
        // A fresh operand (`count($bag->all())` over an erased `array` return) dies here.
        if ($argFlavor !== '') { $out .= $this->rcReleaseReg($cv, $argFlavor); }
        return $this->finishI64($out, $r);
    }

    /** @param Node[] $args */
    private function biArrayHasRefs(array $args): string
    {
        $out = $this->emitArrPtrArg($args[0]);
        $has = $this->ssa->allocReg();
        $out .= '  ' . $has . ' = call i1 @__mir_array_has_refs(ptr ' . $this->lastValue . ")\n";
        $result = $this->ssa->allocReg();
        $out .= '  ' . $result . ' = zext i1 ' . $has . " to i64\n";
        return $this->finishI64($out, $result);
    }

    /**
     * `__mc_array_reindex($arr)` — php's sort family renumbers the values of a
     * sparse or string-keyed array. A codegen builtin, not a PHP-level
     * `$arr = array_values($arr)`: rebinding the by-ref `$arr` inside the sort
     * bodies changed how every one of them co-owned its elements (a closure
     * list leaked per sort). Separates a shared buffer and writes the clone
     * back, exactly as a cursor move does ({@see biArrayCursor}), then
     * renumbers in place ({@see UnifiedArrayRuntime::emitArrayReindexInplace}).
     * The stdlib body of the same name is the bootstrap twin.
     * @param Node[] $args
     */
    private function biArrayReindex(array $args): string
    {
        $arrNode = $args[0];
        $arrT = $arrNode->type;
        $out = $this->emitArrPtrArg($arrNode);
        $p = $this->lastValue;
        if ($arrNode->kind === Node::KIND_LOAD_LOCAL
            || $arrNode->kind === Node::KIND_PROPERTY_ACCESS
            || $arrNode->kind === Node::KIND_STATIC_PROP) {
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $this->cowSymbolFor($arrT, $arrNode) . '(ptr ' . $p . ")\n";
            $out .= $this->vecWriteBack($arrNode, $cow, $arrT->kind === Type::KIND_CELL);
            $p = $cow;
        }
        $out .= '  call void @__mir_array_reindex_inplace(ptr ' . $p . ")\n";
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_nbuf_<op>` — one native fixed-width buffer op ({@see
     * \Compile\Mir\RuntimeLibrary::nbuf}); the stdlib bodies of the same names
     * (src/Runtime/Stdlib/Buf.php) are the bootstrap twins. `$sig`: {@see
     * \Compile\Mir\RuntimeLibrary::nbufSig}. A cell operand is retained by
     * the runtime when it is kept; a cell result is the caller's +1.
     * @param Node[] $args
     */
    private function biNbuf(string $prefix, string $op, string $sig, array $args): string
    {
        if ($prefix === 'hmap') { $this->rt->needsHmap = true; } else { $this->rt->needsBuf = true; }
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $n = \count($args);
        $out = '';
        $list = '';
        $after = '';
        for ($i = 0; $i < $n; $i++) {
            $a = $args[$i];
            $c = $sig[$i];
            if ($i > 0) { $list .= ', '; }
            if ($c === 'f') {
                $out .= $this->emitNode($a);
                $out .= $this->coerceTo('double');
                $list .= 'double ' . $this->lastValue;
            } elseif ($c === 'c') {
                $out .= $this->emitNode($a);
                $out .= $this->boxToCell($a->type, $a);
                $list .= 'i64 ' . $this->lastValue;
                $after .= $this->cellBoxTempDrop($a->type, $this->lastValue, $a);
            } else {
                $out .= $this->emitIntArg($a);
                $list .= 'i64 ' . $this->lastValue;
            }
        }
        $ret = $sig[$n];
        $call = 'call ' . ($ret === 'v' ? 'void' : ($ret === 'f' ? 'double' : 'i64')) . ' @__mir_' . $prefix . '_' . $op . '(' . $list . ")\n";
        if ($ret === 'v') {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out . '  ' . $call . $after;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = ' . $call . $after;
        $this->lastValue = $r;
        $this->lastValueType = $ret === 'f' ? 'double' : 'i64';
        if ($ret === 'c') { $this->markCellBoxed($r); }
        return $out;
    }

    /**
     * `__mc_weak_arm()` — point the free path's death hook
     * ({@see dropRuntimeBody}) at the prelude's `__mc_weak_forget`. Emitted
     * only from prelude/weak.php, the module that defines the target. The
     * stdlib no-op is the bootstrap twin.
     */
    private function biWeakArm(): string
    {
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        // The stdlib twin compiled into the program still gets a name trampoline, which reaches here
        // without prelude/weak.php: a no-op then, like the twin.
        if (!isset($this->definedFns[$this->mangle('__mc_weak_forget')])) { return ''; }
        return '  store ptr @manticore_' . $this->mangle('__mc_weak_forget') . ", ptr @__mc_weak_hook\n";
    }

    /**
     * `__mc_obj_from_addr($a)` — the live object at address `$a` (an
     * `spl_object_id`), retained and boxed: the one way back from the
     * unretained address a WeakMap / WeakReference keeps. The caller vouches
     * the object is alive (the registry forgets it on the free path).
     * @param Node[] $args
     */
    private function biObjFromAddr(array $args): string
    {
        $this->rt->needsTagged = true;
        $out = $this->emitIntArg($args[0]);
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
        $out .= '  call void @__mir_rc_retain(ptr ' . $p . ")\n";
        $bx = $this->ssa->allocReg();
        $out .= '  ' . $bx . ' = call i64 @__manticore_box_object(ptr ' . $p . ")\n";
        $this->lastValue = $bx;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($bx);
        return $out;
    }
    /**
     * `array_is_list($a)` — a key walk in the runtime ({@see
     * UnifiedArrayRuntime::emitArrayIsList}); class A ({@see emitArrPtrArg}):
     * the result references nothing of the argument. The stdlib body stays
     * as the bootstrap twin.
     * @param Node[] $args
     */
    private function biArrayIsList(array $args): string
    {
        $out = $this->emitArrPtrArg($args[0]);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_array_is_list(ptr ' . $this->lastValue . ")\n";
        return $this->finishI64($out, $r);
    }
    /**
     * The element hint a list of `$t`'s elements carries at run time, for the
     * bulk-copy predicates; -1 (never equal to a stamped hint) when the static
     * element has no raw hint or is a nested array, -2 for "any self-describing
     * hint" (a cell channel).
     */
    private function bulkHint(?Type $t): int
    {
        $el = $t !== null && $t->kind === Type::KIND_ARRAY ? $t->element : null;
        // An element read through a cell / unknown channel is decoded by the
        // buffer's own hint, so any hinted non-array buffer will do (-2).
        if ($el !== null && ($el->kind === Type::KIND_CELL || $el->kind === Type::KIND_UNKNOWN)) { return -2; }
        $h = $this->elementHintCodeForType($el);
        if ($h === null || $h === \Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR) { return -1; }
        return $h;
    }

    /**
     * `__mc_list_range_into($out, $list, $from, $to, $reverse)` — replace the
     * local `$out` with a fresh list of the values at positions [from, to) of
     * `$list`, optionally reversed: one memcpy in the runtime ({@see
     * UnifiedArrayRuntime::emitListRange}) instead of a per-element append loop.
     * In place on `$out` so the calling body keeps ONE local of ONE type (an
     * assigned builtin result widened it). The caller proved `__mc_fast_list`
     * and the bounds. The stdlib body of the same name is the bootstrap twin.
     * @param Node[] $args
     */
    private function biListRangeInto(array $args): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out = $this->emitArrPtrArg($args[1]);
        $arr = $this->lastValue;
        $ints = [];
        for ($k = 2; $k <= 4; $k++) {
            $out .= $this->emitNode($args[$k]) . $this->coerceToI64();
            $ints[] = $this->lastValue;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_array_list_range(ptr ' . $arr . ', i64 ' . $ints[0]
              . ', i64 ' . $ints[1] . ', i64 ' . $ints[2] . ")\n";
        $out .= $this->vecWriteBack($args[0], $r, $args[0]->type->kind === Type::KIND_CELL);
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }
    /**
     * Integer `range`: `|b - a| / step + 1` ints from `a` toward `b`
     * ({@see UnifiedArrayRuntime::emitIntSeq}). A span php could not hold as an
     * array throws ValueError, as php does.
     * @param Node[] $args
     */
    private function biRangeInt(array $args): string
    {
        $step = \count($args) === 3 ? \abs((int)Node::literalInt($args[2])) : 1;
        $out = $this->emitNode($args[0]) . $this->coerceToI64();
        $a = $this->lastValue;
        $out .= $this->emitNode($args[1]) . $this->coerceToI64();
        $b = $this->lastValue;
        $up = $this->ssa->allocReg();
        $out .= '  ' . $up . ' = icmp sle i64 ' . $a . ', ' . $b . "\n";
        $d1 = $this->ssa->allocReg();
        $d2 = $this->ssa->allocReg();
        $span = $this->ssa->allocReg();
        $out .= '  ' . $d1 . ' = sub i64 ' . $b . ', ' . $a . "\n";
        $out .= '  ' . $d2 . ' = sub i64 ' . $a . ', ' . $b . "\n";
        $out .= '  ' . $span . ' = select i1 ' . $up . ', i64 ' . $d1 . ', i64 ' . $d2 . "\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = icmp ugt i64 ' . $span . ", 4294967295\n";
        $out .= $this->emitThrowIf($bad, 'ValueError', 'The supplied range exceeds the maximum array size', 'range');
        $q = $this->ssa->allocReg();
        $n = $this->ssa->allocReg();
        $out .= '  ' . $q . ' = udiv i64 ' . $span . ', ' . (string)$step . "\n";
        $out .= '  ' . $n . ' = add i64 ' . $q . ", 1\n";
        $st = $this->ssa->allocReg();
        $out .= '  ' . $st . ' = select i1 ' . $up . ', i64 ' . (string)$step . ', i64 ' . (string)(-$step) . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_array_int_seq(i64 ' . $a . ', i64 ' . $st . ', i64 ' . $n . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_sort_native($arr)` — sort a by-ref list of raw ints or strings in
     * place ({@see UnifiedArrayRuntime::emitSortWords}); false (nothing sorted)
     * for any other shape. Separates a shared buffer first and writes the clone
     * back, like {@see biArrayReindex}. The stdlib body is the bootstrap twin
     * and answers false.
     * @param Node[] $args
     */
    private function biSortNative(array $args): string
    {
        $arrNode = $args[0];
        $arrT = $arrNode->type;
        $out = $this->emitArrPtrArg($arrNode);
        $p = $this->lastValue;
        if ($arrNode->kind === Node::KIND_LOAD_LOCAL
            || $arrNode->kind === Node::KIND_PROPERTY_ACCESS
            || $arrNode->kind === Node::KIND_STATIC_PROP) {
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $this->cowSymbolFor($arrT, $arrNode) . '(ptr ' . $p . ")\n";
            $out .= $this->vecWriteBack($arrNode, $cow, $arrT->kind === Type::KIND_CELL);
            $p = $cow;
        }
        $r = $this->ssa->allocReg();
        if (\count($args) === 3) {
            // __mc_sort_assoc($arr, byValue, reverse): the mode word is bit 0 | bit 1.
            $out .= $this->emitNode($args[1]) . $this->coerceToI64();
            $bv = $this->lastValue;
            $out .= $this->emitNode($args[2]) . $this->coerceToI64();
            $rv = $this->lastValue;
            $rs = $this->ssa->allocReg();
            $out .= '  ' . $rs . ' = shl i64 ' . $rv . ", 1\n";
            $md = $this->ssa->allocReg();
            $out .= '  ' . $md . ' = or i64 ' . $bv . ', ' . $rs . "\n";
            $out .= '  ' . $r . ' = call i1 @__mir_array_sort_assoc(ptr ' . $p . ', i64 ' . $md . ")\n";
        } else {
            $out .= '  ' . $r . ' = call i1 @__mir_array_sort_words(ptr ' . $p . ")\n";
        }
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
        return $this->finishI64($out, $z);
    }

    /**
     * `__mc_int_seq($from, $step, $n)` — `$n` ints `$from + i * $step` in a fresh
     * INT-stamped list ({@see UnifiedArrayRuntime::emitIntSeq}). The stdlib body
     * of the same name is the bootstrap twin.
     * @param Node[] $args
     */
    private function biIntSeq(array $args): string
    {
        $out = '';
        $v = [];
        foreach ($args as $a) {
            $out .= $this->emitNode($a) . $this->coerceToI64();
            $v[] = $this->lastValue;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_array_int_seq(i64 ' . $v[0] . ', i64 ' . $v[1] . ', i64 ' . $v[2] . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_fast_list($a)` — a list the bulk copies may take ({@see UnifiedArrayRuntime::emitFastList}).
     * @param Node[] $args
     */
    private function biFastList(array $args): string
    {
        $out = $this->emitArrPtrArg($args[0]);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i1 @__mir_array_fastlist(ptr ' . $this->lastValue . ', i64 ' . (string)$this->bulkHint($args[0]->type) . ")\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
        return $this->finishI64($out, $z);
    }

    /**
     * `__mc_fast_cat($arrays)` — may {@see biListCat} merge these? Every member
     * a packed list, the non-empty ones agreeing on their element hint.
     * @param Node[] $args
     */
    private function biFastCat(array $args): string
    {
        $out = $this->emitArrPtrArg($args[0]);
        $inner = $args[0]->type->kind === Type::KIND_ARRAY ? $args[0]->type->element : null;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i1 @__mir_array_fastcat(ptr ' . $this->lastValue . ', i64 ' . (string)$this->bulkHint($inner) . ")\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
        return $this->finishI64($out, $z);
    }

    /**
     * `__mc_list_cat_into($out, $arrays)` — array_merge of lists: replace the
     * local `$out` with every member's values in one fresh list. Only after
     * `__mc_fast_cat` said yes.
     * @param Node[] $args
     */
    private function biListCatInto(array $args): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out = $this->emitArrPtrArg($args[1]);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call ptr @__mir_array_list_cat(ptr ' . $this->lastValue . ")\n";
        $out .= $this->vecWriteBack($args[0], $r, $args[0]->type->kind === Type::KIND_CELL);
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }
    /**
     * `array_first` / `array_last` (PHP 8.5) and `array_key_first` /
     * `array_key_last`: the first/last VALUE (or KEY) of `$a` as a tagged cell,
     * `null` (box_null) on an empty array. A codegen builtin — it sees the
     * concrete array type at the call site, so the returned VALUE is boxed by the
     * source's static element kind. An erased PHP-level helper would box every
     * element as int (the reason the stdlib `array_key_last` was omitted); here
     * KEY variants read `__mir_array_key_cell_at`, already a NaN-boxed int|string,
     * so the full int|string|null union renders correctly. Result type is
     * `mixed`/cell ({@see InferTypes::builtinReturnType}).
     *
     * @param Node[] $args
     */
    private function biArrayEndpoint(array $args, bool $last, bool $wantKey): string
    {
        $this->rt->needsTagged = true;
        if ($wantKey) { $this->rt->needsCellKey = true; }
        $arrT = $args[0]->type;
        // CLASS C ({@see emitArrPtrArg}): the result IS an element or a key of
        // the argument, so the endpoint must be RETAINED below before the
        // fresh temp this registers is released — `array_first(explode($d,
        // $s))` stranded the whole exploded vec on every call.
        $out = $this->emitArrPtrArg($args[0]);
        // Empty `[]` → null ptr; redirect to the zero-word so len reads 0
        // (mirrors biCount / biArrayKeys).
        $rawSrc = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $src . ")\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $empty = $this->ssa->allocLabel('ae.empty');
        $take  = $this->ssa->allocLabel('ae.take');
        $done  = $this->ssa->allocLabel('ae.done');
        $isEmpty = $this->ssa->allocReg();
        $out .= '  ' . $isEmpty . ' = icmp eq i64 ' . $len . ", 0\n";
        $out .= '  br i1 ' . $isEmpty . ', label %' . $empty . ', label %' . $take . "\n";
        // Empty → null cell.
        $out .= $empty . ":\n";
        $bn = $this->ssa->allocReg();
        $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $bn . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        // Non-empty → index 0 (first) or len-1 (last).
        $out .= $take . ":\n";
        if ($last) {
            $idx = $this->ssa->allocReg();
            $out .= '  ' . $idx . ' = sub i64 ' . $len . ", 1\n";
        } else {
            $idx = '0';
        }
        if ($wantKey) {
            $boxed = $this->ssa->allocReg();
            $out .= '  ' . $boxed . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src . ', i64 ' . $idx . ")\n";
            $out .= $this->cellEndpointRetain($boxed);
        } else {
            $ev = $this->ssa->allocReg();
            $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $src . ', i64 ' . $idx . ")\n";
            $out .= $this->boxErasedOrRawElem($ev, $src, $arrT);
            $boxed = $this->lastValue;
            if ($this->boxRawValueBorrows($this->elemTypeOf($arrT))) {
                $out .= $this->cellEndpointRetain($boxed);
            }
        }
        $out .= '  store i64 ' . $boxed . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        if ($wantKey) {
            // Both stores into $res box by construction when $wantKey: the
            // empty arm is box_null, the take arm is __mir_array_key_cell_at
            // (UnifiedArrayRuntime::emitKeyCellAt — every `ret` tags, no
            // passthrough). NOT marked when !$wantKey: that arm instead runs
            // boxRawElem/boxRawValue, which for a CELL/UNKNOWN element passes
            // the raw carrier through untouched — $r would not be uniformly
            // boxed on that path, so it is left for boxRawValue's own,
            // narrower marking (or no marking) to decide.
            $this->markCellBoxed($r);
        }
        return $this->finishI64($out, $r);
    }

    /**
     * The INTERNAL-POINTER family — `current` / `key` / `next` / `prev` /
     * `reset` / `end`. php keeps a cursor per array (`nInternalPointer`); here
     * it lives in bits 36-63 of the flags word ({@see MemoryAbi::ARRAY_PTR_SHIFT}),
     * so a COW clone's header memcpy carries the position with the value exactly
     * as Zend does.
     *
     * A codegen builtin rather than a PHP helper for the same reason as
     * array_first/last: it sees the array's CONCRETE element type at the call
     * site, so the value is boxed by that kind. An erased PHP-level version
     * would box every element as int. KEY reads `__mir_array_key_cell_at`,
     * already a tagged int|string.
     *
     * Out of range yields `false` (php's "no more elements"), except `key`,
     * which yields `null`.
     *
     * MOVING the cursor is a WRITE, so `next`/`prev`/`reset`/`end` COW a shared
     * buffer first and thread the clone back through the array's slot — exactly
     * what an element store does. Without that, `$b = $a; next($a);` moved
     * `$b`'s cursor too, where php separates. `current`/`key` only read and
     * never COW.
     *
     * @param Node[] $args
     */
    private function biArrayCursor(array $args, string $mode): string
    {
        $this->rt->needsTagged = true;
        $wantKey = $mode === 'key';
        if ($wantKey) { $this->rt->needsCellKey = true; }
        $moves = $mode !== 'current' && $mode !== 'key';
        $arrNode = $args[0];
        $arrT = $arrNode->type;
        $baseCell = $arrT->kind === Type::KIND_CELL;
        // CLASS C, as biArrayEndpoint: the cursor hands back an element the
        // argument still holds, so it is retained below and the argument — a
        // fresh temp in `current(explode($d, $s))` — is freed after the read.
        // A cursor MOVE takes a local / property / static prop, never a temp,
        // so the COW arm below registers nothing.
        $out = $this->emitArrPtrArg($arrNode);
        // A cursor move must not be seen through another name for the same
        // buffer: separate first, then write the clone back into the slot.
        if ($moves
            && ($arrNode->kind === Node::KIND_LOAD_LOCAL
                || $arrNode->kind === Node::KIND_PROPERTY_ACCESS
                || $arrNode->kind === Node::KIND_STATIC_PROP)) {
            $cowFn = $this->cowSymbolFor($arrT, $arrNode);
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $cowFn . '(ptr ' . $this->lastValue . ")\n";
            $out .= $this->vecWriteBack($arrNode, $cow, $baseCell);
            $this->lastValue = $cow;
        }
        // Empty `[]` lowers to a null ptr — redirect to the zero word so the
        // length load reads 0 instead of dereferencing address 0 (biCount /
        // biArrayEndpoint do the same).
        $rawSrc = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        // live_len BEFORE any cursor access: it compacts a tombstoned buffer,
        // and compaction RENUMBERS the entries (and the cursor with them).
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $src . ")\n";

        $pos = $this->ssa->allocReg();
        if ($mode === 'next' || $mode === 'prev') {
            $delta = $mode === 'next' ? '1' : '-1';
            $out .= '  ' . $pos . ' = call i64 @__mir_array_ptr_seek(ptr ' . $src
                  . ', i64 ' . $delta . ")\n";
        } elseif ($mode === 'reset') {
            $out .= '  call void @__mir_array_ptr_set(ptr ' . $src . ", i64 0)\n";
            $out .= '  ' . $pos . " = add i64 0, 0\n";
        } elseif ($mode === 'end') {
            $last = $this->ssa->allocReg();
            $out .= '  ' . $last . ' = sub i64 ' . $len . ", 1\n";
            $out .= '  call void @__mir_array_ptr_set(ptr ' . $src . ', i64 ' . $last . ")\n";
            $out .= '  ' . $pos . ' = add i64 ' . $last . ", 0\n";
        } else {
            $out .= '  ' . $pos . ' = call i64 @__mir_array_ptr_get(ptr ' . $src . ")\n";
        }

        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $oob  = $this->ssa->allocLabel('ac.oob');
        $take = $this->ssa->allocLabel('ac.take');
        $done = $this->ssa->allocLabel('ac.done');
        $lo = $this->ssa->allocReg();
        $out .= '  ' . $lo . ' = icmp slt i64 ' . $pos . ", 0\n";
        $hi = $this->ssa->allocReg();
        $out .= '  ' . $hi . ' = icmp sge i64 ' . $pos . ', ' . $len . "\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = or i1 ' . $lo . ', ' . $hi . "\n";
        $out .= '  br i1 ' . $bad . ', label %' . $oob . ', label %' . $take . "\n";
        // Past either end: `false`, or `null` for key().
        $out .= $oob . ":\n";
        $bn = $this->ssa->allocReg();
        if ($wantKey) {
            $out .= '  ' . $bn . " = call i64 @__manticore_box_null()\n";
        } else {
            $out .= '  ' . $bn . " = call i64 @__manticore_box_bool(i64 0)\n";
        }
        $out .= '  store i64 ' . $bn . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $take . ":\n";
        if ($wantKey) {
            $boxed = $this->ssa->allocReg();
            $out .= '  ' . $boxed . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src
                  . ', i64 ' . $pos . ")\n";
            $out .= $this->cellEndpointRetain($boxed);
        } else {
            $ev = $this->ssa->allocReg();
            $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $src
                  . ', i64 ' . $pos . ")\n";
            $elem = ($arrT->isVec() || $arrT->isAssoc()) ? $arrT->element : null;
            if ($elem === null || $elem->kind === Type::KIND_UNKNOWN || $elem->kind === Type::KIND_CELL) {
                $flp = $this->ssa->allocReg();
                $out .= "  " . $flp . " = getelementptr inbounds i8, ptr " . $src . ", i64 " . (string) \Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
                $flags = $this->ssa->allocReg();
                $out .= "  " . $flags . " = load i64, ptr " . $flp . "\n";
                $hint = $this->ssa->allocReg();
                $out .= "  " . $hint . " = and i64 " . $flags . ", " . (string) \Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
                $boxed = $this->ssa->allocReg();
                $out .= "  " . $boxed . " = call i64 @__mir_box_by_repr(i64 " . $ev . ", i64 " . $hint . ")\n";
                $this->lastValue = $boxed;
                $this->lastValueType = "i64";
                $out .= $this->cellEndpointRetain($boxed);
            } else {
                $out .= $this->boxRawElem($ev, $arrT);
                $boxed = $this->lastValue;
                if ($this->boxRawValueBorrows($this->elemTypeOf($arrT))) {
                    $out .= $this->cellEndpointRetain($boxed);
                }
            }
        }
        $out .= '  store i64 ' . $boxed . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        if ($wantKey) {
            // As biArrayEndpoint: both arms box by construction when
            // $wantKey (box_null/box_bool, __mir_array_key_cell_at). NOT
            // marked when !$wantKey — that branch's CELL/UNKNOWN-element arm
            // goes through __mir_box_by_repr, which passes its raw carrier
            // through UNCHANGED when the array's runtime element-hint nibble
            // is 0 (UnifiedArrayRuntime::emitBoxByRepr's `asis` arm) — not
            // boxed by construction, so $r must not be asserted boxed here.
            $this->markCellBoxed($r);
        }
        return $this->finishI64($out, $r);
    }

    /**
     * As {@see boxRawElem}, but an erased / CELL element channel is decoded by
     * the BUFFER's hint (`__mir_elem_decode`), not passed through: a cell-typed
     * base (`array|string $v` after `$v = explode(…)`) may hold a raw-hinted
     * buffer, and its words are untagged payloads — array_first handed the
     * string pointer out as a denormal float.
     */
    private function boxErasedOrRawElem(string $ev, string $arr, Type $arrT): string
    {
        $elem = $this->elemTypeOf($arrT);
        if ($elem === null || $elem->kind === Type::KIND_UNKNOWN || $elem->kind === Type::KIND_CELL) {
            $dec = $this->ssa->allocReg();
            $out = '  ' . $dec . ' = call i64 @__mir_elem_decode(ptr ' . $arr . ', i64 ' . $ev . ")\n";
            $this->lastValue = $dec;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $this->boxRawValue($ev, $elem);
    }

    /**
     * Box a raw element value (i64 SSA `$ev`, as stored by __mir_array_value_at)
     * into a tagged cell per the source array's STATIC element kind; lastValue ←
     * the boxed i64. An already-cell element (heterogeneous / `mixed` source)
     * passes through untouched. Mirrors the element switch in
     * {@see emitAssocToCellArrayUnified}.
     */
    private function boxRawElem(string $ev, Type $arrT): string
    {
        $elem = ($arrT->isVec() || $arrT->isAssoc()) ? $arrT->element : null;
        return $this->boxRawValue($ev, $elem);
    }

    /**
     * Box a raw i64 value (`$ev`) into a tagged cell per its static Type `$t`;
     * lastValue ← the boxed i64. A cell/unknown/null type (untyped or already-
     * boxed value) passes through untouched. Shared by array_first/last element
     * boxing and cell-receiver property reads.
     */
    /**
     * Does {@see boxRawValue} hand back a BORROWED payload for this slot type,
     * rather than minting a fresh +1?
     *
     * One predicate, read off boxRawValue's own branches, so a container that
     * takes ownership of what it boxes cannot drift from the boxer. False for a
     * scalar (nothing to own), for an enum case (a bare ORDINAL — no header at
     * all, and `__mir_cell_retain` must never see it as a pointer), and for a
     * nested CONCRETE array, which boxRawValue rebuilds fresh.
     */
    /**
     * The RETAIN half of class C: a builtin whose result IS an element or a
     * key of its argument hands back a +1, so the argument may be freed the
     * instant the read is done ({@see emitArrPtrArg}) and a consumer gives the
     * reference back ({@see EmitLlvm::isFreshCellTemp}). Never one without the
     * others: the retain alone is a leak, the release alone a use-after-free.
     *
     * `__mir_cell_retain` dispatches on the tag, so a packed int key, a bool
     * and a null are no-ops — only a string/object/array payload counts.
     */
    private function cellEndpointRetain(string $boxed): string
    {
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        return '  call void @__mir_cell_retain(i64 ' . $boxed . ")\n";
    }

    /** The element Type of a vec/assoc, or null for anything else (an erased
     *  or CELL base), which {@see boxRawValueBorrows} reads as borrowed. */
    private function elemTypeOf(Type $arrT): ?Type
    {
        return ($arrT->isVec() || $arrT->isAssoc()) ? $arrT->element : null;
    }

    private function boxRawValueBorrows(?Type $t): bool
    {
        $k = ($t !== null) ? $t->kind : Type::KIND_UNKNOWN;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) { return true; }
        if ($k === Type::KIND_STRING) { return true; }
        if ($k === Type::KIND_OBJ) {
            $c = $t->class ?? '';
            return !($c !== '' && isset($this->enums[$c]));
        }
        if ($k === Type::KIND_ARRAY) {
            $el = $t->element ?? null;
            return $el === null || $el->kind === Type::KIND_CELL
                || $el->kind === Type::KIND_UNKNOWN;
        }
        return false;
    }

    private function boxRawValue(string $ev, ?Type $t): string
    {
        $ek = ($t !== null) ? $t->kind : Type::KIND_UNKNOWN;
        // A `void` callee's word is no value at all: its cell is null (a dispatch
        // arm for `Iterator::next(): void` beside a valued sibling boxed it int 0).
        if ($ek === Type::KIND_VOID) {
            $this->lastValue = (string)\Compile\MemoryAbi::CELL_NULL;
            $this->lastValueType = 'i64';
            return '';
        }
        // Already a tagged cell (heterogeneous / `mixed` / untyped) — passthrough.
        if ($ek === Type::KIND_CELL || $ek === Type::KIND_UNKNOWN) {
            $this->lastValue = $ev;
            $this->lastValueType = 'i64';
            // A pass-through TRANSMITS provenance, it does not create it —
            // KIND_CELL propagates whatever $ev's own claim already was
            // (same register in and out, so this is a no-op by construction;
            // the point is that it no longer ASSERTS boxed).
            // KIND_UNKNOWN is an erased word merely ASSUMED cell here; no
            // claim to propagate either way — that assumption is exactly
            // what cellguard exists to check, not to launder.
            if ($ek === Type::KIND_CELL) { $this->propagateCellProvenance($ev, $this->lastValue); }
            return '';
        }
        // An enum case is an ORDINAL, not an object cell — pass it through raw
        // so `->name` / `->value` dispatch via emitEnumProp (the caller types the
        // result as the enum). box_object would tag the ordinal as a pointer.
        if ($ek === Type::KIND_OBJ && $t->class !== null && isset($this->enums[$t->class])) {
            $this->lastValue = $ev;
            $this->lastValueType = 'i64';
            return '';
        }
        // A Closure / callable slot holds an env pointer (or a callable array):
        // box_int below would wrap its address as an INTEGER cell.
        if ($ek === Type::KIND_CLOSURE) {
            $this->lastValue = $ev;
            $this->lastValueType = 'i64';
            return $this->boxCallableSlotIr();
        }
        $elem = $t;
        $this->rt->needsTagged = true;
        $boxed = $this->ssa->allocReg();
        $out = '';
        if ($ek === Type::KIND_STRING) {
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_ptr(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_FLOAT) {
            $ed = $this->ssa->allocReg();
            $out .= '  ' . $ed . ' = bitcast i64 ' . $ev . " to double\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_float(double ' . $ed . ")\n";
        } elseif ($ek === Type::KIND_BOOL) {
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_bool(i64 ' . $ev . ")\n";
        } elseif ($ek === Type::KIND_OBJ) {
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
        } elseif ($ek === Type::KIND_ARRAY) {
            $nestElem = $elem->element ?? Type::unknown();
            if ($nestElem->kind === Type::KIND_CELL || $nestElem->kind === Type::KIND_UNKNOWN) {
                // Inner array already cell-repr (or erased) — box as a plain
                // array cell (mirrors emitAssocToCellArrayUnified's array branch).
                $ep = $this->ssa->allocReg();
                $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
                $out .= '  ' . $boxed . ' = call i64 @__manticore_box_array(ptr ' . $ep . ")\n";
            } else {
                // Nested concrete array → recursively rebuild as a cell-array so
                // its own elements render (else var_dump reads raw ints as float).
                $this->lastValue = $ev;
                $this->lastValueType = 'i64';
                $out .= $elem->isAssoc()
                    ? $this->emitAssocToCellArrayUnified($nestElem)
                    : $this->emitVecToCellArrayUnified($nestElem);
                $boxed = $this->lastValue;
            }
        } else {
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_int(i64 ' . $ev . ")\n";
        }
        $this->lastValue = $boxed;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($this->lastValue);
        return $out;
    }

    /**
     * @param Node[] $args
     *
     * `array_keys($a)` — a fresh PACKED list of the source's keys, each
     * NaN-boxed via `__mir_array_key_cell_at` so the result is uniform for
     * BOTH a plain array (int indices → boxed int) and a cell/`mixed` array
     * (int-or-string keys → boxed int/ptr). This sidesteps the bare-`array`
     * type-erasure that made the stdlib `array_keys(array $a)` mis-coerce a
     * cell-backed `mixed` argument (the .sig encodes the lowered `unknown`
     * param, so the call site never strips the NaN tag → inttoptr fault).
     * Result type is `vec[cell]` ({@see InferTypes::builtinReturnType}).
     */
    /**
     * `array_keys($arr, $search_value, $strict)` — the keys whose value matches.
     * The all-keys form stays the inline builtin below; this form defers to the
     * stdlib `__mc_array_keys_search`, which does the element compare in PHP
     * (and so rides the same juggling table as `==` / `===`). `$strict` is always
     * passed explicitly, so no default padding is needed here.
     * @param Node[] $args
     */
    private function biArrayKeysSearch(array $args): string
    {
        // Declare the extern ONLY when this module does not itself define it (a
        // self-contained build embeds the define; a second declare is a
        // redefinition error). Same discipline as the decbin bridge.
        if (!isset($this->definedFns[$this->mangle('__mc_array_keys_search')])) {
            $this->libcExtra['manticore___mc_array_keys_search'] =
                'declare i64 @manticore___mc_array_keys_search(i64, i64, i64)';
        }
        $out = $this->emitNode($args[0]);
        // boxToCell rebuilds a RAW vec (vec[int]) into a cell vec — the callee
        // walks it as cells, so a raw buffer would be misread element by element.
        $out .= $this->boxToCell($args[0]->type);
        $arr = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->boxToCell($args[1]->type);
        $needle = $this->lastValue;
        $strict = '0';
        if (isset($args[2])) {
            $out .= $this->emitNode($args[2]);
            $out .= $this->coerceToI64();
            $strict = $this->lastValue;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mc_array_keys_search(i64 ' . $arr
              . ', i64 ' . $needle . ', i64 ' . $strict . ")\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * @param Node[] $args
     */
    private function biArrayKeys(array $args): string
    {
        $this->rt->needsTagged = true;
        $out = $this->emitArrPtrArg($args[0]);
        // An empty `[]` literal lowers to a null ptr; redirect to the
        // zero-word so the length load reads 0 (mirrors biCount).
        $rawSrc = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        // live_len compacts out tombstones (null-safe on the raw ptr) so the
        // walk emits only live keys; the redirected %src is used only in the
        // loop body, which never runs when len==0 (the null case).
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $rawSrc . ")\n";
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        $nv = $this->ssa->allocReg();
        $out .= '  ' . $nv . ' = call ptr @__mir_array_alloc(i64 ' . $len . ")\n";
        $out .= '  store ptr ' . $nv . ', ptr ' . $slot . "\n";
        $iSlot = $this->ssa->allocReg();
        $out .= '  ' . $iSlot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $iSlot . "\n";
        $cond = $this->ssa->allocLabel('akeys.cond');
        $body = $this->ssa->allocLabel('akeys.body');
        $end  = $this->ssa->allocLabel('akeys.end');
        $out .= '  br label %' . $cond . "\n" . $cond . ":\n";
        $i = $this->ssa->allocReg();
        $out .= '  ' . $i . ' = load i64, ptr ' . $iSlot . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp slt i64 ' . $i . ', ' . $len . "\n";
        $out .= '  br i1 ' . $c . ', label %' . $body . ', label %' . $end . "\n";
        $out .= $body . ":\n";
        $kb = $this->ssa->allocReg();
        $out .= '  ' . $kb . ' = call i64 @__mir_array_key_cell_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        // The copy takes element WORDS out of the source, so it must CO-OWN
        // them — the pair of the source release {@see emitArrPtrArg} registers.
        // Unconditional: when the source is a live local rather than a temp, the
        // result array gives this reference back at its own rc -> 0.
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_cell_retain(i64 ' . $kb . ")\n";
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
        $nx = $this->ssa->allocReg();
        $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $kb . ")\n";
        $out .= '  store ptr ' . $nx . ', ptr ' . $slot . "\n";
        $i2 = $this->ssa->allocReg();
        $out .= '  ' . $i2 . ' = add i64 ' . $i . ", 1\n";
        $out .= '  store i64 ' . $i2 . ', ptr ' . $iSlot . "\n";
        $out .= '  br label %' . $cond . "\n" . $end . ":\n";
        $dst = $this->ssa->allocReg();
        $out .= '  ' . $dst . ' = load ptr, ptr ' . $slot . "\n";
        // The keys came back NaN-boxed (key_cell_at) — self-describing.
        $out .= $this->emitElemHintStamp($dst, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $this->lastValue = $dst;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** A value kind that NaN-boxes to a single cell (so `array_values` can
     *  uniformly re-box a typed source's elements). Excludes UNKNOWN/NULL/etc. */
    private function isConcreteCellKind(string $k): bool
    {
        return $k === Type::KIND_INT || $k === Type::KIND_STRING
            || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || $k === Type::KIND_OBJ || $k === Type::KIND_CELL;
    }

    /**
     * @param Node[] $args
     *
     * `array_values($a)` — a fresh PACKED, re-indexed list of the source's
     * values as `vec[cell]`. Two compile-time shapes (see the dispatch):
     *   - CELL/`mixed` source ($boxElem === null): values are decoded by the
     *     source buffer's hint (a cell channel may hold a raw buffer). Fixes the stdlib mis-coerce on a cell-backed argument
     *     (bare-`array` .sig erasure), the gap that drove the array_keys builtin.
     *   - typed array source ($boxElem = the element type): each raw value is
     *     re-boxed per its kind, so a `vec[int]`/`assoc[string,string]` etc.
     *     var_dumps correctly (the stdlib path returns an unknown-element
     *     `array` that the recursive var_dump can't render → SIGSEGV).
     * An unknown-element source is not routed here (→ stdlib).
     * Result type is `vec[cell]` ({@see InferTypes::builtinReturnType}).
     */
    private function biArrayValues(array $args, ?Type $boxElem): string
    {
        $this->rt->needsTagged = true;
        $out = $this->emitArrPtrArg($args[0]);
        // An empty `[]` literal lowers to a null ptr; redirect to the
        // zero-word so the length load reads 0 (mirrors biArrayKeys).
        $rawSrc = $this->lastValue;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $rawSrc . ", null\n";
        $src = $this->ssa->allocReg();
        $out .= '  ' . $src . ' = select i1 ' . $isNull
              . ', ptr @__mir_zero_word, ptr ' . $rawSrc . "\n";
        // live_len compacts out tombstones (null-safe on the raw ptr).
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $rawSrc . ")\n";
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        $nv = $this->ssa->allocReg();
        $out .= '  ' . $nv . ' = call ptr @__mir_array_alloc(i64 ' . $len . ")\n";
        $out .= '  store ptr ' . $nv . ', ptr ' . $slot . "\n";
        $iSlot = $this->ssa->allocReg();
        $out .= '  ' . $iSlot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $iSlot . "\n";
        $cond = $this->ssa->allocLabel('avals.cond');
        $body = $this->ssa->allocLabel('avals.body');
        $end  = $this->ssa->allocLabel('avals.end');
        $out .= '  br label %' . $cond . "\n" . $cond . ":\n";
        $i = $this->ssa->allocReg();
        $out .= '  ' . $i . ' = load i64, ptr ' . $iSlot . "\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp slt i64 ' . $i . ', ' . $len . "\n";
        $out .= '  br i1 ' . $c . ', label %' . $body . ', label %' . $end . "\n";
        $out .= $body . ":\n";
        $ev = $this->ssa->allocReg();
        $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $src . ', i64 ' . $i . ")\n";
        // A cell source ($boxElem null) or a CELL-element typed source is only
        // STATICALLY a cell channel: the buffer behind it may be raw-hinted
        // (`$v = explode(…)` into an `array|string` param), so each word is
        // decoded by the buffer's hint. A typed source re-boxes each raw value
        // per its kind.
        $bv = $ev;
        if ($boxElem === null || $boxElem->kind === Type::KIND_CELL) {
            $bv = $this->ssa->allocReg();
            $out .= '  ' . $bv . ' = call i64 @__mir_elem_decode(ptr ' . $src . ', i64 ' . $ev . ")\n";
        } else {
            $bv = $this->ssa->allocReg();
            $ek = $boxElem->kind;
            if ($ek === Type::KIND_STRING) {
                $ep = $this->ssa->allocReg();
                $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_ptr(ptr ' . $ep . ")\n";
            } elseif ($ek === Type::KIND_FLOAT) {
                $ed = $this->ssa->allocReg();
                $out .= '  ' . $ed . ' = bitcast i64 ' . $ev . " to double\n";
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_float(double ' . $ed . ")\n";
            } elseif ($ek === Type::KIND_BOOL) {
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_bool(i64 ' . $ev . ")\n";
            } elseif ($this->isEnumType($boxElem)) {
                // An enum element travels as an ordinal — resolve the singleton
                // (see emitEnumSingletonPtr) before boxing it as an object.
                $ep = '';
                $out .= $this->emitEnumSingletonPtr((string)$boxElem->class, $ev, $ep);
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
            } elseif ($ek === Type::KIND_OBJ) {
                $ep = $this->ssa->allocReg();
                $out .= '  ' . $ep . ' = inttoptr i64 ' . $ev . " to ptr\n";
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_object(ptr ' . $ep . ")\n";
            } else {
                $out .= '  ' . $bv . ' = call i64 @__manticore_box_int(i64 ' . $ev . ")\n";
            }
        }
        // The copy takes element WORDS out of the source, so it must CO-OWN
        // them — the pair of the source release {@see emitArrPtrArg} registers.
        // Unconditional: when the source is a live local rather than a temp, the
        // result array gives this reference back at its own rc -> 0.
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_cell_retain(i64 ' . $bv . ")\n";
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
        $nx = $this->ssa->allocReg();
        $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $bv . ")\n";
        $out .= '  store ptr ' . $nx . ', ptr ' . $slot . "\n";
        $i2 = $this->ssa->allocReg();
        $out .= '  ' . $i2 . ' = add i64 ' . $i . ", 1\n";
        $out .= '  store i64 ' . $i2 . ', ptr ' . $iSlot . "\n";
        $out .= '  br label %' . $cond . "\n" . $end . ":\n";
        $dst = $this->ssa->allocReg();
        $out .= '  ' . $dst . ' = load ptr, ptr ' . $slot . "\n";
        // Every element was re-boxed above — say so, so an erased reader
        // decodes them as cells instead of guessing ({@see elementHintCodeForType}).
        $out .= $this->emitElemHintStamp($dst, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $this->lastValue = $dst;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args */
    private function biOrd(array $args): string
    {
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $byte = $this->ssa->allocReg();
        $out .= '  ' . $byte . ' = load i8, ptr ' . $a0 . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = zext i8 ' . $byte . " to i64\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        return $this->finishI64($out, $reg);
    }

    /** @param Node[] $args */
    private function biChr(array $args): string
    {
        // The interned single-byte string ({@see RuntimeLibrary::stringCore}) —
        // `chr()` used to malloc a 34-byte buffer per call, and there are only
        // 256 possible answers. The `and 255` inside the helper is php's own
        // wrap, which the old `trunc i64 to i8` performed here.
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr @__mir_char_of(i64 ' . $this->lastValue . ")\n";
        $this->lastValue = $buf; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Coerce a just-emitted BUILTIN ARGUMENT to i64.
     *
     * `coerceToI64()` decides from the LLVM type of the value, which cannot
     * tell an i64 holding an int from an i64 holding a TAGGED CELL. So a
     * numericCell argument — anything typed `?int`/`int|float`, e.g. the
     * `$x = $t === null ? 0 : $t;` an optional-parameter idiom produces —
     * reached the arithmetic as its raw tag bits, and intdiv/abs/pow/dechex/
     * str_repeat/strpos/explode/strcspn silently computed on nonsense
     * (str_repeat SIGSEGV'd on the bogus count).
     *
     * Arithmetic OPERATORS never had this bug because they route operands
     * through `coerceArithOperand`, which unboxes a cell (and PHP-coerces a
     * numeric string). Builtins now share exactly that path.
     */
    private function coerceIntArg(Node $arg): string
    {
        // An `int` parameter takes a CELL by php's coercive rules — a float
        // truncates, a numeric string parses. `__manticore_unbox_int` reads an
        // int payload only, so `str_repeat('-', max(0, 27.0))` repeated zero
        // times (symfony's ProgressBar drew an empty bar).
        if ($arg->type->kind === Type::KIND_CELL) {
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedToInt = true;
            $this->rt->needsStrtol = true;
            $out = $this->coerceToI64();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__manticore_tagged_to_int(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $this->coerceArithOperand($arg, false);
    }

    /**
     * `Manticore\wrapping_{add,sub,mul}(int, int): int` — the plain two's-complement
     * instruction, which the checked `+ - *` deliberately is not. Each has a same-named
     * stdlib body ({@see src/Runtime/Stdlib/Wrapping.php}) the previous compiler links.
     * @param Node[] $args
     */
    private function biWrapping(string $op, array $args): string
    {
        $out = $this->emitIntArg($args[0]);
        $a = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $b = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = ' . $op . ' i64 ' . $a . ', ' . $b . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args */
    private function biAbs(array $args): string
    {
        if (\count($args) === 1 && $args[0]->type->isNumUnion()) {
            return $this->numBoxLast($this->numAbs($args[0]));
        }
        $isFloat = $args[0]->type->kind === Type::KIND_FLOAT;
        $out = $this->emitNode($args[0]);
        if ($isFloat) {
            $this->libcExtra['llvm.fabs.f64'] = 'declare double @llvm.fabs.f64(double)';
            $out .= $this->coerceTo('double');
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call double @llvm.fabs.f64(double ' . $this->lastValue . ")\n";
            $this->lastValue = $reg; $this->lastValueType = 'double';
            return $out;
        }
        // A CELL (`?float` / `float|false`) keeps its int-or-float nature only
        // at runtime — the int path below would read a boxed double's bits as an
        // int. Dispatch by tag: fabs on a float payload, integer abs on an int,
        // re-boxing each so the result is a numeric cell (see InferCalls abs).
        if ($args[0]->type->kind === Type::KIND_CELL) {
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedToFloat = true;
            $this->rt->needsTaggedToInt = true;
            $this->rt->needsStrtod = true;
            $this->rt->needsStrtol = true;
            $this->libcExtra['llvm.fabs.f64'] = 'declare double @llvm.fabs.f64(double)';
            $out .= $this->coerceToI64();
            $cell = $this->lastValue;
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= $this->cellTagIr($cell);
            $tag = $this->cellTagReg;
            $isFloat = $this->ssa->allocReg();
            $out .= '  ' . $isFloat . ' = icmp eq i64 ' . $tag . ", 6\n";
            $fL = $this->ssa->allocLabel('abs.f');
            $iL = $this->ssa->allocLabel('abs.i');
            $dL = $this->ssa->allocLabel('abs.done');
            $out .= '  br i1 ' . $isFloat . ', label %' . $fL . ', label %' . $iL . "\n";
            $out .= $fL . ":\n";
            $fd = $this->ssa->allocReg();
            $out .= '  ' . $fd . ' = call double @__manticore_tagged_to_double(i64 ' . $cell . ")\n";
            $fa = $this->ssa->allocReg();
            $out .= '  ' . $fa . ' = call double @llvm.fabs.f64(double ' . $fd . ")\n";
            $this->lastValue = $fa; $this->lastValueType = 'double';
            $out .= $this->boxToCell(Type::float_());
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $dL . "\n";
            $out .= $iL . ":\n";
            $iv = $this->ssa->allocReg();
            $out .= '  ' . $iv . ' = call i64 @__manticore_tagged_to_int(i64 ' . $cell . ")\n";
            $out .= $this->emitCheckedInt('sub', '0', $iv, false);
            $ineg = $this->lastValue;
            $ilt = $this->ssa->allocReg();
            $out .= '  ' . $ilt . ' = icmp slt i64 ' . $iv . ", 0\n";
            $ia = $this->ssa->allocReg();
            $out .= '  ' . $ia . ' = select i1 ' . $ilt . ', i64 ' . $ineg . ', i64 ' . $iv . "\n";
            $this->lastValue = $ia; $this->lastValueType = 'i64';
            $out .= $this->boxToCell(Type::int_());
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $dL . "\n";
            $out .= $dL . ":\n";
            $rv = $this->ssa->allocReg();
            $out .= '  ' . $rv . ' = load i64, ptr ' . $slot . "\n";
            $this->lastValue = $rv; $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->coerceIntArg($args[0]);
        $v = $this->lastValue;
        $out .= $this->emitCheckedInt('sub', '0', $v, false);
        $neg = $this->lastValue;
        $isNeg = $this->ssa->allocReg();
        $out .= '  ' . $isNeg . ' = icmp slt i64 ' . $v . ", 0\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = select i1 ' . $isNeg . ', i64 ' . $neg . ', i64 ' . $v . "\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `intdiv($a, $b)` → integer division truncating toward zero (LLVM `sdiv`
     * matches PHP's truncation). Both operands coerce to i64.
     *
     * @param Node[] $args
     */
    private function biIntdiv(array $args): ?string
    {
        if (\count($args) !== 2) { return null; }
        $out = $this->emitNode($args[0]); $out .= $this->coerceIntArg($args[0]); $a = $this->lastValue;
        $out .= $this->emitNode($args[1]); $out .= $this->coerceIntArg($args[1]); $b = $this->lastValue;
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = icmp eq i64 ' . $b . ", 0\n";
        $out .= $this->emitThrowIf($z, 'DivisionByZeroError', 'Division by zero', 'intdiv');
        $m1 = $this->ssa->allocReg();
        $out .= '  ' . $m1 . ' = icmp eq i64 ' . $b . ", -1\n";
        $mn = $this->ssa->allocReg();
        $out .= '  ' . $mn . ' = icmp eq i64 ' . $a . ", -9223372036854775808\n";
        $ovf = $this->ssa->allocReg();
        $out .= '  ' . $ovf . ' = and i1 ' . $m1 . ', ' . $mn . "\n";
        $out .= $this->emitThrowIf($ovf, 'ArithmeticError', 'Division of PHP_INT_MIN by -1 is not an integer', 'intdiv');
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = sdiv i64 ' . $a . ', ' . $b . "\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `$a / $b` over two ints (`__mc_int_div`): an int when exact, else a float — the pair division of
     * {@see EmitLlvmNum::numDiv}, boxed for a caller that wants the cell.
     *
     * @param Node[] $args
     */
    private function biIntDiv(array $args): ?string
    {
        if (\count($args) !== 2) { return null; }
        return $this->numBoxLast($this->numDiv($args[0], $args[1]));
    }

    /**
     * `pow($a, $b)` / `$a ** $b`. Both args int → integer power
     * (`__mir_ipow`, matching PHP's int result for a non-negative int
     * exponent; a negative int exponent yields 0 here vs PHP's float — a
     * documented edge). Otherwise → `llvm.pow.f64` on doubles.
     *
     * @param Node[] $args
     */
    private function biPow(array $args): ?string
    {
        if (\count($args) !== 2) { return null; }
        $bothInt = $args[0]->type->kind === Type::KIND_INT
            && $args[1]->type->kind === Type::KIND_INT;
        if ($bothInt && !\Compile\Mir\IntConst::isConstInt($args[1])) { return $this->biPowIntRuntime($args); }
        if ($bothInt && \Compile\Mir\IntConst::valueOf($args[1]) >= 0) {
            $this->rt->needsIpow = true;
            $this->libcExtra['llvm.smul.with.overflow.i64'] = 'declare {i64, i1} @llvm.smul.with.overflow.i64(i64, i64)';
            $out = $this->emitNode($args[0]); $out .= $this->coerceIntArg($args[0]); $b = $this->lastValue;
            $out .= $this->emitNode($args[1]); $out .= $this->coerceIntArg($args[1]); $e = $this->lastValue;
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__mir_ipow(i64 ' . $b . ', i64 ' . $e . ")\n";
            return $this->finishI64($out, $reg);
        }
        if ($this->powCellShape($args)) { return $this->biPowCell($args); }
        // A numericCell operand lands here (it is not KIND_INT), so the double
        // conversion must UNBOX it via tagged_to_double rather than bitcast its
        // tagged bits — coerceDoubleOperand, the same path float arithmetic uses.
        $this->libcExtra['llvm.pow.f64'] = 'declare double @llvm.pow.f64(double, double)';
        $out = $this->emitNode($args[0]); $out .= $this->coerceDoubleOperand($args[0]); $b = $this->lastValue;
        $out .= $this->emitNode($args[1]); $out .= $this->coerceDoubleOperand($args[1]); $e = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call double @llvm.pow.f64(double ' . $b . ', double ' . $e . ")\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /**
     * `**` over cells, numeric strings and ints (no float operand): `"9" ** 2` is int(81), so the result
     * is php's run-time answer (int for int operands with a non-negative
     * exponent, else float); InferCalls types the call as the numeric cell.
     * @param Node[] $args
     */
    private function powCellShape(array $args): bool
    {
        $a = $args[0]->type->kind;
        $b = $args[1]->type->kind;
        return !($a === Type::KIND_INT && $b === Type::KIND_INT)
            && ($a === Type::KIND_CELL || $a === Type::KIND_INT || $a === Type::KIND_STRING)
            && ($b === Type::KIND_CELL || $b === Type::KIND_INT || $b === Type::KIND_STRING);
    }

    /** @param Node[] $args */
    private function biPowCell(array $args): string
    {
        $this->rt->needsIpow = true;
        $this->rt->needsTagged = true;
        $this->rt->needsTaggedArith = true;
        $this->rt->needsTaggedToInt = true;
        $this->rt->needsStrtol = true;
        $this->rt->needsTaggedToFloat = true;
        $this->rt->needsStrtod = true;
        $this->libcExtra['llvm.pow.f64'] = 'declare double @llvm.pow.f64(double, double)';
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $l = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->boxToCell($args[1]->type);
        $r = $this->lastValue;
        $afl = $this->ssa->allocReg();
        $bfl = $this->ssa->allocReg();
        $isf = $this->ssa->allocReg();
        $out .= '  ' . $afl . ' = call i1 @__mir_cell_num_is_float(i64 ' . $l . ")\n";
        $out .= '  ' . $bfl . ' = call i1 @__mir_cell_num_is_float(i64 ' . $r . ")\n";
        $out .= '  ' . $isf . ' = or i1 ' . $afl . ', ' . $bfl . "\n";
        $ia = $this->ssa->allocReg();
        $ib = $this->ssa->allocReg();
        $out .= '  ' . $ia . ' = call i64 @__manticore_tagged_to_int(i64 ' . $l . ")\n";
        $out .= '  ' . $ib . ' = call i64 @__manticore_tagged_to_int(i64 ' . $r . ")\n";
        $neg = $this->ssa->allocReg();
        $out .= '  ' . $neg . ' = icmp slt i64 ' . $ib . ", 0\n";
        $useF = $this->ssa->allocReg();
        $out .= '  ' . $useF . ' = or i1 ' . $isf . ', ' . $neg . "\n";
        $lInt = $this->ssa->allocLabel('powc.int');
        $lFlt = $this->ssa->allocLabel('powc.flt');
        $lEnd = $this->ssa->allocLabel('powc.end');
        $out .= '  br i1 ' . $useF . ', label %' . $lFlt . ', label %' . $lInt . "\n";
        $out .= $lInt . ":\n";
        $ri = $this->ssa->allocReg();
        $bi = $this->ssa->allocReg();
        $out .= $this->ipowOvfIr($ia, $ib, $ri, $lFlt, 'powc.ok');
        $out .= '  ' . $bi . ' = call i64 @__manticore_box_int(i64 ' . $ri . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lFlt . ":\n";
        $da = $this->ssa->allocReg();
        $db = $this->ssa->allocReg();
        $rf = $this->ssa->allocReg();
        $bf = $this->ssa->allocReg();
        $out .= '  ' . $da . ' = call double @__manticore_tagged_to_double(i64 ' . $l . ")\n";
        $out .= '  ' . $db . ' = call double @__manticore_tagged_to_double(i64 ' . $r . ")\n";
        $out .= '  ' . $rf . ' = call double @llvm.pow.f64(double ' . $da . ', double ' . $db . ")\n";
        $out .= '  ' . $bf . ' = call i64 @__manticore_box_float(double ' . $rf . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = phi i64 [ ' . $bi . ', %' . $this->ipowOkLbl . ' ], [ ' . $bf . ', %' . $lFlt . " ]\n";
        $out .= $this->dropOperandCell($args[0], $l);
        $out .= $this->dropOperandCell($args[1], $r);
        $ret = $this->finishI64($out, $res);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    /**
     * `int ** int` with an exponent only known at run time: php's int for a
     * non-negative exponent, its float otherwise — boxed into the numeric cell
     * InferCalls typed the call as.
     *
     * @param Node[] $args
     */
    private function biPowIntRuntime(array $args): string
    {
        $this->rt->needsIpow = true;
        $this->rt->needsTagged = true;
        $this->libcExtra['llvm.pow.f64'] = 'declare double @llvm.pow.f64(double, double)';
        $out = $this->emitNode($args[0]); $out .= $this->coerceIntArg($args[0]); $b = $this->lastValue;
        $out .= $this->emitNode($args[1]); $out .= $this->coerceIntArg($args[1]); $e = $this->lastValue;
        $neg = $this->ssa->allocReg();
        $lInt = $this->ssa->allocLabel('pow.int');
        $lFlt = $this->ssa->allocLabel('pow.flt');
        $lEnd = $this->ssa->allocLabel('pow.end');
        $out .= '  ' . $neg . ' = icmp slt i64 ' . $e . ", 0\n";
        $out .= '  br i1 ' . $neg . ', label %' . $lFlt . ', label %' . $lInt . "\n";
        $out .= $lInt . ":\n";
        $ri = $this->ssa->allocReg();
        $bi = $this->ssa->allocReg();
        $out .= $this->ipowOvfIr($b, $e, $ri, $lFlt, 'pow.ok');
        $out .= '  ' . $bi . ' = call i64 @__manticore_box_int(i64 ' . $ri . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lFlt . ":\n";
        $db = $this->ssa->allocReg();
        $de = $this->ssa->allocReg();
        $rf = $this->ssa->allocReg();
        $bf = $this->ssa->allocReg();
        $out .= '  ' . $db . ' = sitofp i64 ' . $b . " to double\n";
        $out .= '  ' . $de . ' = sitofp i64 ' . $e . " to double\n";
        $out .= '  ' . $rf . ' = call double @llvm.pow.f64(double ' . $db . ', double ' . $de . ")\n";
        $out .= '  ' . $bf . ' = call i64 @__manticore_box_float(double ' . $rf . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi i64 [ ' . $bi . ', %' . $this->ipowOkLbl . ' ], [ ' . $bf . ', %' . $lFlt . " ]\n";
        $ret = $this->finishI64($out, $r);
        $this->markCellBoxed($this->lastValue);
        return $ret;
    }

    private string $ipowOkLbl = '';

    /**
     * `$dst = $b ** $e` (exp >= 0) through `__mir_ipow_ovf`; an overflow branches to `$flt`, php's float answer
     * (#823). Leaves the block `ipowOkLbl` names open.
     */
    private function ipowOvfIr(string $b, string $e, string $dst, string $flt, string $okName): string
    {
        $this->libcExtra['llvm.smul.with.overflow.i64'] = 'declare {i64, i1} @llvm.smul.with.overflow.i64(i64, i64)';
        $pr = $this->ssa->allocReg();
        $ov = $this->ssa->allocReg();
        $ok = $this->ssa->allocLabel($okName);
        $out = '  ' . $pr . ' = call {i64, i1} @__mir_ipow_ovf(i64 ' . $b . ', i64 ' . $e . ")\n";
        $out .= '  ' . $dst . ' = extractvalue {i64, i1} ' . $pr . ", 0\n";
        $out .= '  ' . $ov . ' = extractvalue {i64, i1} ' . $pr . ", 1\n";
        $out .= '  br i1 ' . $ov . ', label %' . $flt . ', label %' . $ok . "\n";
        $out .= $ok . ":\n";
        $this->ipowOkLbl = $ok;
        return $out;
    }

    /** A unary float→float math builtin via an LLVM intrinsic (floor / ceil /
     *  sqrt). No libm link — clang lowers the intrinsic.
     *  @param Node[] $args */
    private function biFloatUnary(array $args, string $intrinsic): string
    {
        $this->libcExtra[$intrinsic] = 'declare double @' . $intrinsic . '(double)';
        $out = $this->emitNode($args[0]);
        // coerceDoubleOperand (not coerceTo('double')): a CELL arg (a
        // `float|false`/`?float` value) must be tag-decoded via tagged_to_double,
        // not sitofp'd — the raw NaN-boxed carrier is a garbage integer.
        $out .= $this->coerceDoubleOperand($args[0]);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call double @' . $intrinsic . '(double ' . $this->lastValue . ")\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /**
     * `round($x [, $precision])`. `llvm.round.f64` is round-half-away-from-zero,
     * matching PHP `round()` exactly at precision 0. Non-zero precision scales
     * by 10^p, rounds, and unscales (best-effort; the FP-edge correction PHP
     * applies is not replicated).
     * @param Node[] $args
     */
    private function biRound(array $args): string
    {
        $this->libcExtra['llvm.round.f64'] = 'declare double @llvm.round.f64(double)';
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceDoubleOperand($args[0]);
        $x = $this->lastValue;
        if (\count($args) < 2) {
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call double @llvm.round.f64(double ' . $x . ")\n";
            $this->lastValue = $reg; $this->lastValueType = 'double';
            return $out;
        }
        $this->libcExtra['llvm.pow.f64'] = 'declare double @llvm.pow.f64(double, double)';
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceDoubleOperand($args[1]);
        $p = $this->lastValue;
        $scale = $this->ssa->allocReg();
        $out .= '  ' . $scale . ' = call double @llvm.pow.f64(double 1.000000e+01, double ' . $p . ")\n";
        $scaled = $this->ssa->allocReg();
        $out .= '  ' . $scaled . ' = fmul double ' . $x . ', ' . $scale . "\n";
        // Pre-round the scaled value at 15 significant digits (snprintf+strtod)
        // to cancel the binary representation error before the final round —
        // PHP's php_round pre-rounding, so round(1.005, 2) → 1.01 not 1.
        $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
        $this->libcExtra['strtod'] = \Compile\Mir\RuntimeLibrary::strtodDecl();
        $pbuf = $this->ssa->allocReg();
        $out .= '  ' . $pbuf . " = alloca [40 x i8]\n";
        $out .= '  call i32 (ptr, i64, ptr, ...) @snprintf(ptr ' . $pbuf
              . ', i64 40, ptr @.fmt.p15, double ' . $scaled . ")\n";
        $cleaned = $this->ssa->allocReg();
        $out .= '  ' . $cleaned . ' = call double @__mir_php_strtod(ptr ' . $pbuf . ", ptr null)\n";
        $rounded = $this->ssa->allocReg();
        $out .= '  ' . $rounded . ' = call double @llvm.round.f64(double ' . $cleaned . ")\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = fdiv double ' . $rounded . ', ' . $scale . "\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /** `fmod($x, $y)` — float remainder via the LLVM `frem` instruction.
     *  @param Node[] $args */
    private function biFmod(array $args): string
    {
        $out = $this->emitNode($args[0]); $out .= $this->coerceDoubleOperand($args[0]); $x = $this->lastValue;
        $out .= $this->emitNode($args[1]); $out .= $this->coerceDoubleOperand($args[1]); $y = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = frem double ' . $x . ', ' . $y . "\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /** Two-arg float function (`atan2`, `hypot`) → `double NAME(double, double)`.
     * @param Node[] $args */
    private function biFloatBinary(array $args, string $fn): string
    {
        $this->libcExtra[$fn] = 'declare double @' . $fn . '(double, double)';
        $out = $this->emitNode($args[0]); $out .= $this->coerceDoubleOperand($args[0]); $x = $this->lastValue;
        $out .= $this->emitNode($args[1]); $out .= $this->coerceDoubleOperand($args[1]); $y = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call double @' . $fn . '(double ' . $x . ', double ' . $y . ")\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /**
     * `log($x)` natural log; `log($x, $base)` = log(x)/log(base).
     * @param Node[] $args
     */
    private function biLog(array $args): string
    {
        $this->libcExtra['llvm.log.f64'] = 'declare double @llvm.log.f64(double)';
        $out = $this->emitNode($args[0]); $out .= $this->coerceDoubleOperand($args[0]); $x = $this->lastValue;
        $lx = $this->ssa->allocReg();
        $out .= '  ' . $lx . ' = call double @llvm.log.f64(double ' . $x . ")\n";
        if (\count($args) < 2) {
            $this->lastValue = $lx; $this->lastValueType = 'double';
            return $out;
        }
        $out .= $this->emitNode($args[1]); $out .= $this->coerceDoubleOperand($args[1]); $b = $this->lastValue;
        $lb = $this->ssa->allocReg();
        $out .= '  ' . $lb . ' = call double @llvm.log.f64(double ' . $b . ")\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = fdiv double ' . $lx . ', ' . $lb . "\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /** `pi()` → the M_PI constant (no libm call). */
    private function biPi(): string
    {
        $reg = $this->ssa->allocReg();
        $out = '  ' . $reg . ' = fadd double 0x400921FB54442D18, 0.000000e+00' . "\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /** `deg2rad`/`rad2deg` — multiply by a constant (pi/180 or 180/pi).
     * @param Node[] $args */
    private function biFloatScale(array $args, string $hexConst): string
    {
        $out = $this->emitNode($args[0]); $out .= $this->coerceDoubleOperand($args[0]); $x = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = fmul double ' . $x . ', ' . $hexConst . "\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /** @param Node[] $args */
    private function biIntval(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $ok = $args[0]->type->kind;
        if ($ok === Type::KIND_FLOAT) {
            $out .= $this->coerceTo('double');
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = fptosi double ' . $this->lastValue . " to i64\n";
            return $this->finishI64($out, $reg);
        }
        if ($ok === Type::KIND_STRING) {
            $this->rt->needsStrtol = true;
            $out .= $this->coerceToPtr();
            $strPtr = $this->lastValue;
            // `intval($s, $base)` — strtol handles every base natively (2/8/16,
            // and base 0 = auto-detect `0x`/`0` prefixes), matching PHP. Default
            // base 10 when the arg is omitted.
            // With the default base 10 the cast rule applies (`intval("1e3")` is
            // 1000 — a float-literal prefix is parsed as a double); an explicit
            // base is strtol's own.
            if (\count($args) < 2) {
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call i64 @__mir_str_to_int(ptr ' . $strPtr . ")\n";
                // A fresh operand is dead once parsed ({@see EmitLlvmExpr::emitCast}).
                $out .= $this->freeStrTemp($args[0], $strPtr);
                return $this->finishI64($out, $reg);
            }
            $out .= $this->emitNode($args[1]);
            $out .= $this->coerceIntArg($args[1]);
            $reg = $this->intvalStrBase($strPtr, $this->lastValue, $out);
            $out .= $this->freeStrTemp($args[0], $strPtr);
            return $this->finishI64($out, $reg);
        }
        // A `mixed` value with a base: only a STRING honours it (php ignores the
        // base for every other type), so branch on the tag.
        if ($ok === Type::KIND_CELL && \count($args) > 1) {
            $this->rt->needsTaggedToInt = true;
            $this->rt->needsTagged = true;
            $this->rt->needsStrtol = true;
            $out .= $this->coerceToI64();
            $cw = $this->lastValue;
            $out .= $this->emitNode($args[1]);
            $out .= $this->coerceIntArg($args[1]);
            $base = $this->lastValue;
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = call i64 @__manticore_tag(i64 ' . $cw . ")\n";
            $isS = $this->ssa->allocReg();
            $out .= '  ' . $isS . ' = icmp eq i64 ' . $tg . ", 4\n";
            $lS = $this->ssa->allocLabel('iv.str');
            $lO = $this->ssa->allocLabel('iv.oth');
            $lE = $this->ssa->allocLabel('iv.end');
            $out .= '  br i1 ' . $isS . ', label %' . $lS . ', label %' . $lO . "\n";
            $out .= $lS . ":\n";
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = and i64 ' . $cw . ", 281474976710655\n";
            $spp = $this->ssa->allocReg();
            $out .= '  ' . $spp . ' = inttoptr i64 ' . $sp . " to ptr\n";
            $rs = $this->intvalStrBase($spp, $base, $out);
            $out .= '  br label %' . $lE . "\n";
            $out .= $lO . ":\n";
            $ro = $this->ssa->allocReg();
            $out .= '  ' . $ro . ' = call i64 @__manticore_tagged_to_int(i64 ' . $cw . ")\n";
            $out .= '  br label %' . $lE . "\n";
            $out .= $lE . ":\n";
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . ' = phi i64 [ ' . $rs . ', %' . $lS . ' ], [ ' . $ro . ', %' . $lO . " ]\n";
            return $this->finishI64($out, $res);
        }
        // A CELL / UNKNOWN (a `mixed` arg) must be DECODED by tag, not read raw:
        // the i64 carrier is a NaN-boxed value, so coerceToI64 alone would return
        // the tagged bits. `__manticore_tagged_to_int` dispatches int/float/bool/
        // string (a string cell parses via strtol, hence needsStrtol) — the int
        // mirror of biFloatval's tagged_to_double arm.
        if ($ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN) {
            $this->rt->needsTaggedToInt = true;
            $this->rt->needsStrtol = true;
            $out .= $this->coerceToI64();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__manticore_tagged_to_int(i64 ' . $this->lastValue . ")\n";
            return $this->finishI64($out, $reg);
        }
        $out .= $this->coerceToI64();
        return $this->finishI64($out, $this->lastValue);
    }

    /**
     * `intval($str, $base)` over a string pointer: base 10 is the cast rule
     * (`"1e3"` is 1000), any other base is strtol's own. Appends the IR to $out.
     */
    private function intvalStrBase(string $strPtr, string $base, string &$out): string
    {
        $this->rt->needsStrtol = true;
        $b32 = $this->ssa->allocReg();
        $out .= '  ' . $b32 . ' = trunc i64 ' . $base . " to i32\n";
        $st = $this->ssa->allocReg();
        $out .= '  ' . $st . ' = call i64 @strtol(ptr ' . $strPtr . ', ptr null, i32 ' . $b32 . ")\n";
        $ci = $this->ssa->allocReg();
        $out .= '  ' . $ci . ' = call i64 @__mir_str_to_int(ptr ' . $strPtr . ")\n";
        $is10 = $this->ssa->allocReg();
        $out .= '  ' . $is10 . ' = icmp eq i64 ' . $base . ", 10\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = select i1 ' . $is10 . ', i64 ' . $ci . ', i64 ' . $st . "\n";
        return $reg;
    }

    /** @param Node[] $args */
    private function biFloatval(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $ak = $args[0]->type->kind;
        if ($ak === Type::KIND_FLOAT) {
            $out .= $this->coerceTo('double');
            $this->lastValueType = 'double';
            return $out;
        }
        // A STRING parses via strtod (`floatval("1.5")` → 1.5) — sitofp of the
        // raw string POINTER would hand back garbage. A CELL/UNKNOWN routes
        // through the tagged decoder (which itself strtod's a string cell).
        if ($ak === Type::KIND_STRING) {
            $this->libcExtra['strtod'] = \Compile\Mir\RuntimeLibrary::strtodDecl();
            $out .= $this->coerceToPtr();
            $sp = $this->lastValue;
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call double @__mir_php_strtod(ptr ' . $sp . ", ptr null)\n";
            $out .= $this->freeStrTemp($args[0], $sp);
            $this->lastValue = $reg; $this->lastValueType = 'double';
            return $out;
        }
        if ($ak === Type::KIND_CELL || $ak === Type::KIND_UNKNOWN) {
            $this->rt->needsTaggedToFloat = true;
            $out .= $this->coerceToI64();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $reg; $this->lastValueType = 'double';
            return $out;
        }
        $out .= $this->coerceToI64();
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = sitofp i64 ' . $this->lastValue . " to double\n";
        $this->lastValue = $reg; $this->lastValueType = 'double';
        return $out;
    }

    /**
     * @param Node[] $args
     * Statically resolvable: the arg's MIR type tells `null` apart from
     * int 0 (both i64 0 in the carrier at runtime).
     */
    private function biIsNull(array $args): string
    {
        $this->lastValue = $args[0]->type->kind === Type::KIND_NULL ? '1' : '0';
        $this->lastValueType = 'i64';
        return '';
    }

    /** Data-bytes ptr for an interned string literal (header is 8B). */
    private function strRef(string $s): string
    {
        return $this->strLitId($this->pool->intern($s));
    }

    /**
     * Constant-expr pointer to the data bytes of literal `@.str.<id>`.
     * Every string literal global carries the full 24-byte string header
     * `[cap, len, rc(-1 immortal)]`; the value everything sees is
     * `global + 24`. Opaque-pointer gep so no array length is needed at the
     * use site.
     */
    private function strLitId(int $id): string
    {
        return $this->strSymBytes($this->pool->sym($id));
    }

    /** Data ptr (`global + STRING_HEADER_SIZE`) for any headered string-literal symbol. */
    private function strSymBytes(string $sym): string
    {
        return 'getelementptr inbounds (i8, ptr ' . $sym
            . ', i64 ' . (string)\Compile\MemoryAbi::STRING_HEADER_SIZE . ')';
    }

    /**
     * Definition of a headered string-literal global:
     * `{ i64 cap, i64 len, i64 rc, [L x i8] }` with rc `-1` (immortal —
     * retain/release skip it) and a binary-safe `len` (the content length,
     * read by strlen() / compare). Data bytes start at offset 24, reached via
     * {@see strSymBytes}.
     */
    private function strGlobalDef(string $sym, string $value, bool $empty = false): string
    {
        if ($empty) {
            $bytes = '';
            $content = 0;
            $hash = \Compile\MemoryAbi::stringHeaderWord('');
        } else {
            if (\getenv('MANTICORE_STRING_GLOBAL_TRACE') !== false) {
                \error_log('str-global: ' . $sym . ' type=' . \gettype($value));
            }
            $bytes = $this->llvmStringBytes($value);
            $content = \strlen($value);
            $hash = \Compile\MemoryAbi::stringHeaderWord($value);
        }
        $len = $content + 1;
        return $sym . ' = private unnamed_addr constant { i64, i64, i64, i64, ['
            . (string)$len . ' x i8] } { i64 ' . (string)$hash . ', i64 '
            . (string)$content . ', i64 ' . (string)$content . ', i64 ' . (string)\Compile\MemoryAbi::STRING_RC_IMMORTAL . ', ['
            . (string)$len . ' x i8] c"' . $bytes . '\\00" }, align 8' . "\n";
    }

    /**
     * The string bytes of one immortal global per distinct `$value`, named by its
     * content so linkonce tables naming it stay identical across modules; defined
     * once at the end of the preamble. Reflection and dynamic-method tables
     * repeat the same names (a declaring class, a type, a parameter): on
     * symfony-demo 360k strings had 37k distinct values, 64 MB against 6.
     */
    private function metaStrRef(string $value): string
    {
        $sym = $this->metaStrSyms[$value] ?? '';
        if ($sym === '') {
            $base = '@.mstr.' . (string)$this->fnvHash64($value);
            $sym = $base;
            $k = 0;
            while (isset($this->metaStrTaken[$sym])) {
                $k = $k + 1;
                $sym = $base . '.' . (string)$k;
            }
            $this->metaStrTaken[$sym] = true;
            $this->metaStrSyms[$value] = $sym;
            $this->metaStrDefs .= $this->strGlobalDef($sym, $value);
        }
        return $this->strSymBytes($sym);
    }

    /**
     * is_int / is_string / … — runtime tag compare on a tagged cell
     * arg, else a compile-time constant from the static type.
     * @param Node[] $args
     */
    /** `is_numeric($v)` — int/float → true; a string → numeric-format check
     *  (`__mir_is_numeric_str`); a cell dispatches on its tag; else false.
     *  @param Node[] $args */
    private function biIsNumeric(array $args): string
    {
        $a = $args[0];
        $k = $a->type->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT) {
            $this->lastValue = '1'; $this->lastValueType = 'i64'; return '';
        }
        if ($k === Type::KIND_STRING) {
            $this->rt->needsTaggedEq = true; // emits __mir_is_numeric_str
            $out = $this->emitNode($a);
            $out .= $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i1 @__mir_is_numeric_str(ptr ' . $this->lastValue . ")\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
            return $this->finishI64($out, $z);
        }
        if ($k === Type::KIND_CELL) {
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedEq = true;
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = call i64 @__manticore_tag(i64 ' . $v . ")\n";
            $isI = $this->ssa->allocReg();
            $out .= '  ' . $isI . ' = icmp eq i64 ' . $tg . ", 1\n";
            $isF = $this->ssa->allocReg();
            $out .= '  ' . $isF . ' = icmp eq i64 ' . $tg . ", 6\n";
            $isNum = $this->ssa->allocReg();
            $out .= '  ' . $isNum . ' = or i1 ' . $isI . ', ' . $isF . "\n";
            $isS = $this->ssa->allocReg();
            $out .= '  ' . $isS . ' = icmp eq i64 ' . $tg . ", 4\n";
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = and i64 ' . $v . ", 281474976710655\n";
            $spp = $this->ssa->allocReg();
            $out .= '  ' . $spp . ' = inttoptr i64 ' . $sp . " to ptr\n";
            // The result was masked by the tag AFTER the call, but the call
            // still ran: a NULL cell has payload 0, and symfony's
            // `is_numeric($statusCode)` in Command::run dereferenced it.
            // Feed the scanner the empty string (never numeric) unless the tag
            // really says string — a non-string payload is not a C string.
            $nz = $this->ssa->allocReg();
            $out .= '  ' . $nz . ' = icmp ne i64 ' . $sp . ", 0\n";
            $can = $this->ssa->allocReg();
            $out .= '  ' . $can . ' = and i1 ' . $isS . ', ' . $nz . "\n";
            $safe = $this->ssa->allocReg();
            $out .= '  ' . $safe . ' = select i1 ' . $can . ', ptr ' . $spp
                  . ', ptr getelementptr inbounds (i8, ptr @.cstr.empty, i64 32)' . "\n";
            $sn = $this->ssa->allocReg();
            $out .= '  ' . $sn . ' = call i1 @__mir_is_numeric_str(ptr ' . $safe . ")\n";
            $strNum = $this->ssa->allocReg();
            $out .= '  ' . $strNum . ' = and i1 ' . $isS . ', ' . $sn . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = or i1 ' . $isNum . ', ' . $strNum . "\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
            return $this->finishI64($out, $z);
        }
        $this->lastValue = '0'; $this->lastValueType = 'i64'; return '';
    }

    /**
     * @param Node[] $args
     */
    private function biIsType(array $args, int $wantTag, string $kind): string
    {
        $a = $args[0];
        // An object union is an object, whichever it holds.
        if ($a->type->kind === Type::KIND_UNION && $kind === Type::KIND_OBJ) {
            $out = $this->emitNode($a);
            $this->lastValue = '1';
            $this->lastValueType = 'i64';
            return $out;
        }
        // Kinds a RAW carrier can be identified as, from the allocator tag at
        // ptr-8. Only containers stamp one, so a raw string / int / null cannot
        // be told apart and keeps the constant answer.
        $rawMagics = [];
        if ($kind === Type::KIND_ARRAY) {
            $rawMagics = [\Compile\MemoryAbi::ARRAY_TAG_MAGIC, \Compile\MemoryAbi::ARRAY_TAG_ARENA,
                          \Compile\MemoryAbi::ASSOC_TAG_MAGIC];
        } elseif ($kind === Type::KIND_OBJ) {
            $rawMagics = [\Compile\MemoryAbi::RC_TAG_MAGIC, \Compile\MemoryAbi::ENUM_TAG_MAGIC];
        }
        // A CELL slot does NOT guarantee a boxed value — that is the standing
        // repr gap: a `vec[cell]` param is routinely handed a `vec[vec[string]]`
        // whose elements ride RAW. Pure tag dispatch reads such a pointer as tag
        // 6 (an unboxed word IS a double under NaN boxing) and answers "float".
        // So when the kind is one a raw carrier can be identified as, take the
        // classify-at-runtime path below instead.
        if ($a->type->kind === Type::KIND_CELL && $rawMagics === []) {
            $this->rt->needsTagged = true;
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = call i64 @__manticore_tag(i64 ' . $this->lastValue . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $tg . ', ' . (string)$wantTag . "\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $eq . " to i64\n";
            return $this->finishI64($out, $z);
        }
        // An object/closure value can be a null (0) pointer at runtime — a plain
        // ternary null arm keeps the obj type (`$c ? new P() : null`), so both
        // is_null and is_object must runtime-check the pointer instead of
        // short-circuiting on the static obj type (which would answer null=never,
        // object=always). is_null → ptr==0; is_object → ptr!=0. An ARRAY and a
        // STRING are the same kind of carrier: their null rides the slot as ptr
        // 0 (a `?array` return, `null ∪ string`, a null-seeded loop array), and
        // `=== null` already answers it that way.
        $ak = $a->type->kind;
        // A static enum type carries the case ORDINAL (0 is a real case, not a
        // null pointer), and a nullable enum is a cell — so it is never null.
        if ($this->isEnumType($a->type) && ($kind === Type::KIND_OBJ || $kind === Type::KIND_NULL)) {
            $out = $a->kind === Node::KIND_LOAD_LOCAL ? '' : $this->emitNode($a);
            $this->lastValue = $kind === Type::KIND_OBJ ? '1' : '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        if ((($ak === Type::KIND_OBJ || $ak === Type::KIND_ARRAY || $ak === Type::KIND_STRING)
                && ($kind === Type::KIND_NULL || $kind === $ak))
            || ($ak === Type::KIND_CLOSURE && $kind === Type::KIND_NULL)) {
            $out = $this->emitNode($a);
            $out .= $this->regFreshObjArg($a);
            $out .= $this->coerceToI64();
            $pred = $kind === Type::KIND_NULL ? 'eq' : 'ne';
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = icmp ' . $pred . ' i64 ' . $this->lastValue . ", 0\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $cmp . " to i64\n";
            return $this->finishI64($out, $z);
        }
        // Any `is_*` over an ERASED or CELL value: the static type says nothing
        // about the repr, and answering a flat false is what made symfony's Table
        // treat a row array as a scalar. A BOXED carrier answers on its cell tag,
        // which works for every kind. A RAW one can only be identified positively
        // from the allocator tag at ptr-8 — that names arrays and objects and
        // nothing else, so a raw string / int / null keeps the constant `false`
        // rather than a guess. (Raw null vs raw int 0 is genuinely undecidable
        // here; do not extend the erasure by guessing.)
        // A `callable` slot too: it holds a closure env, a callable ARRAY or
        // an invokable object, and only the header tells them apart.
        if ($a->type->kind === Type::KIND_UNKNOWN || $a->type->kind === Type::KIND_CELL
            || $a->type->kind === Type::KIND_CLOSURE) {
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            // A fresh `mixed` result tested for object-ness is given back right after
            // the test ({@see SpillFreshBases::emitterReleasesObjArg}).
            if ($kind === Type::KIND_OBJ && $a->type->kind === Type::KIND_CELL
                && \str_starts_with($v, '%') && $this->freshRcArgFlavor($a) === 'cell') {
                $this->arrArgTempRegs[] = $v;
                $this->arrArgTempFlavors[] = 'cell';
            }
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $slot . "\n";
            $isBox = $this->ssa->allocReg();
            $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
            $boxL = $this->ssa->allocLabel('ia.box');
            $rawL = $this->ssa->allocLabel('ia.raw');
            $chkL = $this->ssa->allocLabel('ia.rawchk');
            $endL = $this->ssa->allocLabel('ia.end');
            $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
            $out .= $boxL . ":\n";
            $out .= $this->cellTagIr($v);
            $isArr = $this->ssa->allocReg();
            $out .= '  ' . $isArr . ' = icmp eq i64 ' . $this->cellTagReg
                  . ', ' . (string)$wantTag . "\n";
            $bz = $this->ssa->allocReg();
            $out .= '  ' . $bz . ' = zext i1 ' . $isArr . " to i64\n";
            $out .= '  store i64 ' . $bz . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $rawL . ":\n";
            if ($rawMagics === []) {
                // Nothing positively identifies a raw carrier of this kind —
                // keep the old constant false rather than guess.
                $out .= '  br label %' . $endL . "\n";
            } else {
                $out .= $this->plausiblePtrIr($v);
                $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $chkL
                      . ', label %' . $endL . "\n";
                $out .= $chkL . ":\n";
                $rp = $this->ssa->allocReg();
                $out .= '  ' . $rp . ' = inttoptr i64 ' . $v . " to ptr\n";
                $tp = $this->ssa->allocReg();
                $out .= '  ' . $tp . ' = getelementptr inbounds i8, ptr ' . $rp . ", i64 -8\n";
                $tw = $this->ssa->allocReg();
                $out .= '  ' . $tw . ' = load i64, ptr ' . $tp . "\n";
                $prev = null;
                foreach ($rawMagics as $magic) {
                    $eq = $this->ssa->allocReg();
                    $out .= '  ' . $eq . ' = icmp eq i64 ' . $tw . ', ' . (string)$magic . "\n";
                    if ($prev === null) { $prev = $eq; continue; }
                    $or = $this->ssa->allocReg();
                    $out .= '  ' . $or . ' = or i1 ' . $prev . ', ' . $eq . "\n";
                    $prev = $or;
                }
                $rz = $this->ssa->allocReg();
                $out .= '  ' . $rz . ' = zext i1 ' . $prev . " to i64\n";
                $out .= '  store i64 ' . $rz . ', ptr ' . $slot . "\n";
                if ($kind === Type::KIND_OBJ) {
                    // A raw closure env is an object too: a plain rc at -8,
                    // CLOSURE_TAG_MAGIC at -32 (read only when -8 is no magic).
                    $cloL = $this->ssa->allocLabel('ia.clo');
                    $hi = $this->ssa->allocReg();
                    $out .= '  ' . $hi . ' = lshr i64 ' . $tw . ", 48\n";
                    $anyM = $this->ssa->allocReg();
                    $out .= '  ' . $anyM . ' = icmp eq i64 ' . $hi . ', '
                          . (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48) . "\n";
                    $out .= '  br i1 ' . $anyM . ', label %' . $endL . ', label %' . $cloL . "\n";
                    $out .= $cloL . ":\n";
                    $cp = $this->ssa->allocReg();
                    $out .= '  ' . $cp . ' = getelementptr inbounds i8, ptr ' . $rp . ', i64 '
                          . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
                    $cw = $this->ssa->allocReg();
                    $out .= '  ' . $cw . ' = load i64, ptr ' . $cp . "\n";
                    $cwm = $this->ssa->allocReg();
                    $out .= '  ' . $cwm . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
                    $isClo = $this->ssa->allocReg();
                    $out .= '  ' . $isClo . ' = icmp eq i64 ' . $cwm . ', '
                          . (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC . "\n";
                    $cz = $this->ssa->allocReg();
                    $out .= '  ' . $cz . ' = zext i1 ' . $isClo . " to i64\n";
                    $out .= '  store i64 ' . $cz . ', ptr ' . $slot . "\n";
                }
                $out .= '  br label %' . $endL . "\n";
            }
            $out .= $endL . ":\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
            return $this->finishI64($out, $r);
        }
        // The answer folds from the static type, but the operand still RUNS:
        // `is_string($t = $recv)` (a runtime callable array's receiver probe)
        // lost its assignment, and the method call read `$t` unset.
        $out = $a->kind === Node::KIND_LOAD_LOCAL ? '' : $this->emitNode($a);
        $this->lastValue = ($a->type->kind === $kind) ? '1' : '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * gettype / get_debug_type. Tagged cell → runtime tag→name select
     * chain; otherwise the name folds from the static type.
     * @param Node[] $args
     */
    private function biGettype(array $args, bool $debug): string
    {
        $a = $args[0];
        $nInt   = $debug ? 'int'    : 'integer';
        $nBool  = $debug ? 'bool'   : 'boolean';
        $nNull  = $debug ? 'null'   : 'NULL';
        $nFloat = $debug ? 'float'  : 'double';
        $nStr   = 'string';
        $nArr   = 'array';
        $nObj   = 'object';
        $nUnk   = $debug ? 'unknown' : 'unknown type';
        if ($a->type->kind === Type::KIND_CELL) {
            $this->rt->needsTagged = true;
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = call i64 @__manticore_tag(i64 ' . $this->lastValue . ")\n";
            $e1 = $this->ssa->allocReg(); $out .= '  ' . $e1 . ' = icmp eq i64 ' . $tg . ", 1\n";
            $e2 = $this->ssa->allocReg(); $out .= '  ' . $e2 . ' = icmp eq i64 ' . $tg . ", 2\n";
            $e3 = $this->ssa->allocReg(); $out .= '  ' . $e3 . ' = icmp eq i64 ' . $tg . ", 3\n";
            $e4 = $this->ssa->allocReg(); $out .= '  ' . $e4 . ' = icmp eq i64 ' . $tg . ", 4\n";
            $e6 = $this->ssa->allocReg(); $out .= '  ' . $e6 . ' = icmp eq i64 ' . $tg . ", 6\n";
            $e7 = $this->ssa->allocReg(); $out .= '  ' . $e7 . ' = icmp eq i64 ' . $tg . ", 7\n";
            $e8 = $this->ssa->allocReg(); $out .= '  ' . $e8 . ' = icmp eq i64 ' . $tg . ", 8\n";
            // The object arm goes through a prelude fn: a \Resource is an object
            // to us but "resource" to php, and only a runtime CLASS check can
            // tell them apart — a tag-select chain cannot. Called unconditionally
            // (select evaluates both arms), which is safe: instanceof on a
            // non-object cell is false and the answer falls back to "object".
            $objName = $this->ssa->allocReg();
            $out .= '  ' . $objName . ' = call i64 @manticore___mir_obj_type_name(i64 '
                  . $this->lastValue . ', i64 ' . ($debug ? '1' : '0') . ")\n";
            $objPtr = $this->ssa->allocReg();
            $out .= '  ' . $objPtr . ' = inttoptr i64 ' . $objName . " to ptr\n";
            $r8 = $this->ssa->allocReg(); $out .= '  ' . $r8 . ' = select i1 ' . $e8 . ', ptr ' . $objPtr . ', ptr ' . $this->strRef($nUnk) . "\n";
            $r7 = $this->ssa->allocReg(); $out .= '  ' . $r7 . ' = select i1 ' . $e7 . ', ptr ' . $this->strRef($nArr) . ', ptr ' . $r8 . "\n";
            $r6 = $this->ssa->allocReg(); $out .= '  ' . $r6 . ' = select i1 ' . $e6 . ', ptr ' . $this->strRef($nFloat) . ', ptr ' . $r7 . "\n";
            $r4 = $this->ssa->allocReg(); $out .= '  ' . $r4 . ' = select i1 ' . $e4 . ', ptr ' . $this->strRef($nStr) . ', ptr ' . $r6 . "\n";
            $r3 = $this->ssa->allocReg(); $out .= '  ' . $r3 . ' = select i1 ' . $e3 . ', ptr ' . $this->strRef($nNull) . ', ptr ' . $r4 . "\n";
            $r2 = $this->ssa->allocReg(); $out .= '  ' . $r2 . ' = select i1 ' . $e2 . ', ptr ' . $this->strRef($nBool) . ', ptr ' . $r3 . "\n";
            $r1 = $this->ssa->allocReg(); $out .= '  ' . $r1 . ' = select i1 ' . $e1 . ', ptr ' . $this->strRef($nInt) . ', ptr ' . $r2 . "\n";
            $this->lastValue = $r1;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $k = $a->type->kind;
        // An object union: the object's own answer, as for a cell holding it.
        if ($k === Type::KIND_UNION) {
            $this->rt->needsTagged = true;
            $out = $this->emitNode($a);
            $out .= $this->boxToCell($a->type, $a);
            $uName = $this->ssa->allocReg();
            $out .= '  ' . $uName . ' = call i64 @manticore___mir_obj_type_name(i64 ' . $this->lastValue . ', i64 ' . ($debug ? '1' : '0') . ")\n";
            $uPtr = $this->ssa->allocReg();
            $out .= '  ' . $uPtr . ' = inttoptr i64 ' . $uName . " to ptr\n";
            $this->lastValue = $uPtr;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // A string or an array slot holds its null as ptr 0 ({@see biIsType}).
        if ($k === Type::KIND_STRING || $k === Type::KIND_ARRAY) {
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $isN = $this->ssa->allocReg();
            $out .= '  ' . $isN . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $isN . ', ptr ' . $this->strRef($nNull) . ', ptr '
                  . $this->strRef($k === Type::KIND_STRING ? $nStr : $nArr) . "\n";
            $this->lastValue = $sel;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $name = $nUnk;
        if ($k === Type::KIND_INT) { $name = $nInt; }
        elseif ($k === Type::KIND_STRING) { $name = $nStr; }
        elseif ($k === Type::KIND_FLOAT) { $name = $nFloat; }
        elseif ($k === Type::KIND_BOOL) { $name = $nBool; }
        elseif ($k === Type::KIND_NULL) { $name = $nNull; }
        elseif ($k === Type::KIND_ARRAY) { $name = $nArr; }
        // An obj value may be a null (0) pointer at runtime (a plain-ternary null
        // arm keeps the obj type) — runtime-select "NULL" over the object name.
        elseif ($k === Type::KIND_OBJ) {
            // php's get_debug_type of an object is its RUNTIME class, not the
            // static type: inside `add(Command $c)` it must answer
            // App\GreetCommand, not Command. Folding the static name is why
            // symfony's "The command defined in %s" named the base class for
            // every subclass. get_class already resolves this off the class id —
            // reuse it, with the null-pointer arm a KIND_OBJ slot can still hold.
            if ($debug && ($a->type->class ?? '') !== ''
                && ($a->type->class ?? '') !== 'Resource') {
                return $this->biGetClass([$a], $nNull);
            }
            $objName = $nObj;
            // A statically-typed \Resource: the class is known here, so fold the
            // name rather than call the prelude helper — the helper would have to
            // run unconditionally under the null-select below and would deref a
            // null receiver. Cost of folding: `closed` is a RUNTIME flag, so a
            // closed handle reports "resource"/"resource (stream)" where php says
            // "resource (closed)". The cell path — which is what `fopen(): \Resource|false`
            // actually produces — reads the flag and gets it exact.
            if (($a->type->class ?? '') === 'Resource') {
                $objName = $debug ? 'resource (stream)' : 'resource';
            }
            $out = $this->emitNode($a);
            $out .= $this->regFreshObjArg($a);
            $out .= $this->coerceToI64();
            $isN = $this->ssa->allocReg();
            $out .= '  ' . $isN . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $isN . ', ptr ' . $this->strRef($nNull) . ', ptr ' . $this->strRef($objName) . "\n";
            $this->lastValue = $sel;
            $this->lastValueType = 'ptr';
            return $out;
        }
        elseif ($k === Type::KIND_CLOSURE) { $name = $debug ? 'Closure' : $nObj; }
        $this->lastValue = $this->strRef($name);
        $this->lastValueType = 'ptr';
        return '';
    }

    /** @param Node[] $args  min ($pred slt) / max ($pred sgt), n-ary. */
    private function biMinMax(array $args, string $pred): string
    {
        $allStr = true;
        foreach ($args as $a) {
            if ($a->type->kind !== Type::KIND_STRING) { $allStr = false; }
        }
        $count = \count($args);
        if ($count > 1) {
            foreach ($args as $sa) {
                if ($sa->kind !== Node::KIND_SPREAD) { continue; }
                // A spread beside fixed operands (`min(5, ...$xs)`): the operand
                // list is a run-time property, so php's variadic loop runs over
                // the packed list in the stdlib fold. Emitted one by one, the
                // spread's ARRAY was compared as an operand.
                if (!isset($this->definedFns[$this->mangle('__mc_minmax_of')])) {
                    $this->libcExtra['manticore___mc_minmax_of'] =
                        'declare i64 @manticore___mc_minmax_of(i64, i64)';
                }
                $out = $this->emitArgPack($args, false);
                $pk = $this->lastValue;
                $out .= $this->boxToCell(Type::vec(Type::cell()));
                $box = $this->lastValue;
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = call i64 @manticore___mc_minmax_of(i64 ' . $box
                      . ', i64 ' . ($pred === 'sgt' ? '1' : '0') . ")\n";
                $out .= '  call void @__mir_array_release_cell(ptr ' . $pk . ")\n";
                $this->lastValue = $r;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        // ONE array argument is the "max of its ELEMENTS" form (`max([1,2,3])`
        // is 3, not the array). The numeric paths below unboxed the array
        // POINTER as an int and printed a raw address; defer to the stdlib fold,
        // which compares the elements with `<` / `>` and so rides the same table.
        // ANY lone operand is that form (php accepts nothing but an array
        // there, and the stdlib fold throws its TypeError for the rest): the
        // int path unboxed the array a cell holds and answered its address.
        if ($count === 1) {
            if (!isset($this->definedFns[$this->mangle('__mc_minmax_of')])) {
                $this->libcExtra['manticore___mc_minmax_of'] =
                    'declare i64 @manticore___mc_minmax_of(i64, i64)';
            }
            $out = $this->emitNode($args[0]);
            // `$args[0]` so a concrete-element source is FREED by the rebuild
            // ({@see EmitLlvm::cellifySourceFlavor}) — `max(explode($d, $s))`
            // stranded the exploded vec on every call.
            $out .= $this->boxToCell($args[0]->type, $args[0]);
            $arr = $this->lastValue;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @manticore___mc_minmax_of(i64 ' . $arr
                  . ', i64 ' . ($pred === 'sgt' ? '1' : '0') . ")\n";
            // …and the REBUILT cell array is the caller's. Safe against the
            // element it just handed back: `__mc_minmax_of` is a PHP body, so
            // the +1 return convention already retained the winner
            // ({@see EmitLlvmModule::emitReturn}, the borrowed-cell arm).
            $out .= $this->cellBoxTempDrop($args[0]->type, $arr, $args[0]);
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Two or more operands. php has TWO algorithms and they disagree on
        // ties and on NAN: a direct two-argument call runs the FRAMELESS body
        // (`max`: `lhs >= rhs ? lhs : rhs`, `min`: `lhs < rhs ? lhs : rhs`), and
        // three or more run the variadic loop (replace only on a strict win).
        // Only operands whose order is plain machine arithmetic stay inline —
        // all ints, all floats, all strings; everything else (a cell, null, a
        // bool, an array, an int beside a float — php's exactness rule for
        // large ints) is php's comparison in the stdlib. {@see InferCalls}
        // mirrors the result types.
        $allInt = true;
        $allFloat = true;
        foreach ($args as $a) {
            if ($a->type->kind !== Type::KIND_INT) { $allInt = false; }
            if ($a->type->kind !== Type::KIND_FLOAT) { $allFloat = false; }
        }
        $isMax = $pred === 'sgt';
        if ($allFloat) { return $this->minMaxFloats($args, $isMax); }
        if ($allStr) {
            $this->rt->needsTaggedCompare = true;
            // sgt/slt = the variadic loop's strict win; a two-argument `min`
            // takes the RIGHT operand unless the left is strictly smaller.
            $fpred = $isMax ? 'sgt' : ($count === 2 ? 'sle' : 'slt');
            $out = $this->emitNode($args[0]);
            $out .= $this->shallowBoxToCell($args[0]->type);
            $acc = $this->lastValue;
            for ($i = 1; $i < $count; $i = $i + 1) {
                $out .= $this->emitNode($args[$i]);
                $out .= $this->shallowBoxToCell($args[$i]->type);
                $v = $this->lastValue;
                $c = $this->ssa->allocReg();
                $out .= '  ' . $c . ' = call i64 @__manticore_tagged_compare(i64 ' . $v . ', i64 ' . $acc . ")\n";
                $cmp = $this->ssa->allocReg();
                $out .= '  ' . $cmp . ' = icmp ' . $fpred . ' i64 ' . $c . ", 0\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $cmp . ', i64 ' . $v . ', i64 ' . $acc . "\n";
                $acc = $sel;
            }
            // Unmask the winning cell back to the string pointer it boxes, so
            // the result stays a `string` rather than leaking a cell.
            $mp = $this->ssa->allocReg();
            $out .= '  ' . $mp . ' = and i64 ' . $acc . ", 281474976710655\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $mp . " to ptr\n";
            $this->lastValue = $pp;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if (!$allInt) {
            return $count === 2 ? $this->minMaxFold2($args, $isMax) : $this->minMaxFoldN($args, $isMax);
        }
        // All ints: equal ints are the same value, so the tie rule is moot.
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $acc = $this->lastValue;
        for ($i = 1; $i < $count; $i = $i + 1) {
            $out .= $this->emitNode($args[$i]);
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = icmp ' . $pred . ' i64 ' . $v . ', ' . $acc . "\n";
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $cmp . ', i64 ' . $v . ', i64 ' . $acc . "\n";
            $acc = $sel;
        }
        return $this->finishI64($out, $acc);
    }

    /**
     * All-float min/max, php's own double compares: two arguments are the
     * frameless body (`max`: keep the left when `l >= r`; `min`: keep the left
     * when `l < r` — a NAN on either side hands back the RIGHT), three or more
     * the variadic loop (replace when `acc < v` / `acc > v`, a NAN never wins
     * nor loses). Ordered fcmp is false on NAN, which is exactly C's `<`.
     * @param Node[] $args
     */
    private function minMaxFloats(array $args, bool $isMax): string
    {
        $count = \count($args);
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceDoubleOperand($args[0]);
        $acc = $this->lastValue;
        for ($i = 1; $i < $count; $i = $i + 1) {
            $out .= $this->emitNode($args[$i]);
            $out .= $this->coerceDoubleOperand($args[$i]);
            $v = $this->lastValue;
            $cmp = $this->ssa->allocReg();
            $sel = $this->ssa->allocReg();
            if ($count === 2) {
                $out .= '  ' . $cmp . ' = fcmp ' . ($isMax ? 'oge' : 'olt') . ' double ' . $acc . ', ' . $v . "\n";
                $out .= '  ' . $sel . ' = select i1 ' . $cmp . ', double ' . $acc . ', double ' . $v . "\n";
            } else {
                $out .= '  ' . $cmp . ' = fcmp ' . ($isMax ? 'olt' : 'ogt') . ' double ' . $acc . ', ' . $v . "\n";
                $out .= '  ' . $sel . ' = select i1 ' . $cmp . ', double ' . $v . ', double ' . $acc . "\n";
            }
            $acc = $sel;
        }
        $this->lastValue = $acc;
        $this->lastValueType = 'double';
        return $out;
    }

    /**
     * `max(a, b)` / `min(a, b)` over operands php orders by its full
     * comparison: the stdlib `__mc_minmax2` is php's frameless two-argument
     * body. Its cell return is +1 by the return convention; the operands'
     * boxes are dropped as any cell-taking builtin drops them.
     * @param Node[] $args
     */
    private function minMaxFold2(array $args, bool $isMax): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        if (!isset($this->definedFns[$this->mangle('__mc_minmax2')])) {
            $this->libcExtra['manticore___mc_minmax2'] =
                'declare i64 @manticore___mc_minmax2(i64, i64, i64)';
        }
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type, $args[0]);
        $l = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->boxToCell($args[1]->type, $args[1]);
        $rv = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mc_minmax2(i64 ' . $l . ', i64 ' . $rv
              . ', i64 ' . ($isMax ? '1' : '0') . ")\n";
        $out .= $this->cellBoxTempDrop($args[1]->type, $rv, $args[1]);
        $out .= $this->cellBoxTempDrop($args[0]->type, $l, $args[0]);
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Three or more operands php orders by its full comparison: collected into
     * a fresh cell list (each element co-owned, the operand boxes dropped) and
     * folded by `__mc_minmax_n`, php's variadic loop. The list is dropped after
     * the call; the +1 winner is the caller's.
     * @param Node[] $args
     */
    private function minMaxFoldN(array $args, bool $isMax): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        if (!isset($this->definedFns[$this->mangle('__mc_minmax_n')])) {
            $this->libcExtra['manticore___mc_minmax_n'] =
                'declare i64 @manticore___mc_minmax_n(i64, i64)';
        }
        $count = \count($args);
        $cur = $this->ssa->allocReg();
        $out = '  ' . $cur . ' = call ptr @__mir_array_alloc(i64 ' . $count . ")\n";
        foreach ($args as $a) {
            $out .= $this->emitNode($a);
            $out .= $this->boxToCell($a->type, $a);
            $v = $this->lastValue;
            $out .= '  call void @__mir_cell_retain(i64 ' . $v . ")\n";
            $nx = $this->ssa->allocReg();
            $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $v . ")\n";
            $out .= $this->cellBoxTempDrop($a->type, $v, $a);
            $cur = $nx;
        }
        $out .= $this->emitElemHintStamp($cur, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $list = $this->ssa->allocReg();
        $out .= '  ' . $list . ' = call i64 @__manticore_box_array(ptr ' . $cur . ")\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mc_minmax_n(i64 ' . $list
              . ', i64 ' . ($isMax ? '1' : '0') . ")\n";
        $out .= '  call void @__mir_cell_drop(i64 ' . $list . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args */
    private function biDechex(array $args): string
    {
        $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceIntArg($args[0]);
        $v = $this->lastValue;
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . " = call ptr @__mir_str_alloc(i64 17)\n";
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr ' . $buf . ', i64 17, ptr @.fmt.x, i64 ' . $v . ")\n";
        $tl = $this->ssa->allocReg();
        $out .= '  ' . $tl . ' = sext i32 ' . $tmp . " to i64\n";
        $out .= '  call void @__mir_str_set_len(ptr ' . $buf . ', i64 ' . $tl . ")\n";
        $this->lastValue = $buf; $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args  substr($s, $start[, $len]). */
    private function biSubstr(array $args): string
    {
        $this->rt->needsSubstr = true;
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitIntArg($args[1]);
        $start = $this->lastValue;
        // start / length normalization (negative offsets, clamping) lives in
        // the runtime @__mir_substr to match Zend exactly. `haveLen` = 0 means
        // "length omitted → to end of string".
        if (\count($args) >= 3 && $args[2]->type->kind === Type::KIND_CELL) {
            // A `null` length means "to the end" (php 8): test the tag before the int coercion folds null to 0.
            $this->rt->needsTagged = true;
            $out .= $this->emitNode($args[2]) . $this->coerceToI64();
            $cw = $this->lastValue;
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = call i64 @__manticore_tag(i64 ' . $cw . ")\n";
            $nl = $this->ssa->allocReg();
            $out .= '  ' . $nl . ' = icmp eq i64 ' . $tg . ", 3\n";
            $hv = $this->ssa->allocReg();
            $out .= '  ' . $hv . ' = select i1 ' . $nl . ", i64 0, i64 1\n";
            $this->lastValue = $cw;
            $out .= $this->coerceIntArg($args[2]);
            $len = $this->lastValue;
            $haveLen = $hv;
        } elseif (\count($args) >= 3 && $args[2]->type->kind !== Type::KIND_NULL) {
            $out .= $this->emitIntArg($args[2]);
            $len = $this->lastValue;
            $haveLen = '1';
        } else {
            if (\count($args) >= 3) { $out .= $this->emitNode($args[2]); }
            $len = '0';
            $haveLen = '0';
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_substr(ptr ' . $s . ', i64 ' . $start . ', i64 ' . $len . ', i64 ' . $haveLen . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $this->lastValue = $reg; $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args */
    private function biStrRepeat(array $args): string
    {
        $this->rt->needsStrRepeat = true;
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceIntArg($args[1]);
        $n = $this->lastValue;
        $neg = $this->ssa->allocReg();
        $out .= '  ' . $neg . ' = icmp slt i64 ' . $n . ", 0\n";
        $out .= $this->emitThrowIf($neg, 'ValueError', 'str_repeat(): Argument #2 ($times) must be greater than or equal to 0', 'str_repeat');
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_str_repeat(ptr ' . $s . ', i64 ' . $n . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $this->lastValue = $reg; $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args  strtolower / strtoupper via $fn helper. */
    private function biCaseConv(array $args, string $fn): string
    {
        if ($fn === '__mir_strtolower') { $this->rt->needsStrtolower = true; }
        else { $this->rt->needsStrtoupper = true; }
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @' . $fn . '(ptr ' . $a0 . ")\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        $this->lastValue = $reg; $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args */
    private function biStrpos(array $args, bool $ci = false): string
    {
        if ($ci) { $this->rt->needsStrCase = true; $this->rt->needsStrFind = true; $this->libcExtra['llvm.cttz.i16'] = 'declare i16 @llvm.cttz.i16(i16, i1)'; } else { $this->rt->needsStrpos = true; }
        // Binary-safe: header lengths (needsConcat pulls __mir_strlen) plus a
        // memchr/memcmp scan. NOT strlen/strstr — a NUL in either argument made
        // the search silently wrong.
        $this->rt->needsConcat = true;
        $this->libcExtra['memchr'] = 'declare ptr @memchr(ptr, i32, i64)';
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $n = $this->lastValue;
        // Optional 3rd arg: byte offset to start searching from (default 0).
        $off = '0';
        if (\count($args) >= 3) {
            $out .= $this->emitNode($args[2]);
            $out .= $this->coerceIntArg($args[2]);
            $off = $this->lastValue;
            $hl = $this->ssa->allocReg();
            $out .= '  ' . $hl . ' = call i64 @__mir_strlen(ptr ' . $h . ")\n";
            $nh = $this->ssa->allocReg();
            $out .= '  ' . $nh . ' = sub i64 0, ' . $hl . "\n";
            $b1 = $this->ssa->allocReg();
            $out .= '  ' . $b1 . ' = icmp sgt i64 ' . $off . ', ' . $hl . "\n";
            $b2 = $this->ssa->allocReg();
            $out .= '  ' . $b2 . ' = icmp slt i64 ' . $off . ', ' . $nh . "\n";
            $bad = $this->ssa->allocReg();
            $out .= '  ' . $bad . ' = or i1 ' . $b1 . ', ' . $b2 . "\n";
            $fn = $ci ? 'stripos' : 'strpos';
            $out .= $this->emitThrowIf($bad, 'ValueError', $fn . '(): Argument #3 ($offset) must be contained in argument #1 ($haystack)', $fn);
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @' . ($ci ? '__mir_stripos' : '__mir_strpos') . '(ptr ' . $h . ', ptr ' . $n
              . ', i64 ' . $off . ")\n";
        // __mir_strpos tags on every `ret` (hit, hitoff, miss —
        // EmitLlvmRuntime.php's emitted body has no untagged path).
        $this->markCellBoxed($reg);
        $out .= $this->freeStrTemp($args[0], $h);
        $out .= $this->freeStrTemp($args[1], $n);
        return $this->finishI64($out, $reg);
    }

    /**
     * strcspn($s, $chars [, $offset [, $length]]) → int. The bounded, binary-safe
     * "scan until one of these bytes" primitive: one pass over the span, no
     * overshoot past `$length`. Backs the JSON parser's string scanner (a
     * per-byte PHP loop there costs a 1-char string temp per byte).
     * @param Node[] $args
     */
    private function biStrcspn(array $args): string
    {
        $this->rt->needsStrcspn = true;
        $this->rt->needsConcat = true;   // pulls __mir_strlen + the string decls
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $cs = $this->lastValue;
        $off = '0';
        if (\count($args) >= 3) {
            $out .= $this->emitNode($args[2]);
            $out .= $this->coerceIntArg($args[2]);
            $off = $this->lastValue;
        }
        $len = '0';
        $haveLen = '0';
        if (\count($args) >= 4 && $args[3]->type->kind === Type::KIND_NULL) {
            // `strcspn($s, $c, 0, null)`: no length, to the end (#825)
            $out .= $this->emitNode($args[3]);
        } elseif (\count($args) >= 4) {
            $out .= $this->emitNode($args[3]);
            if ($args[3]->type->kind === Type::KIND_CELL) {
                // a `?int` length: a null cell is no length (#825)
                $out .= $this->coerceToI64();
                $nn = $this->ssa->allocReg();
                $out .= '  ' . $nn . ' = icmp ne i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
                $haveLen = $this->ssa->allocReg();
                $out .= '  ' . $haveLen . ' = zext i1 ' . $nn . " to i64\n";
            } else {
                $haveLen = '1';
            }
            $out .= $this->coerceIntArg($args[3]);
            $len = $this->lastValue;
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_strcspn(ptr ' . $s . ', ptr ' . $cs
              . ', i64 ' . $off . ', i64 ' . $len . ', i64 ' . $haveLen . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $out .= $this->freeStrTemp($args[1], $cs);
        return $this->finishI64($out, $reg);
    }

    /**
     * `strtr__bytes($s, $from, $to)` — the byte-map form of strtr in one native pass (the PHP body in
     * Runtime/Stdlib/StringsExtra.php is the builder's fallback). A fresh +1 string; an input with
     * nothing to translate comes back as itself, retained, so `HeaderBag`'s per-key lower-casing allocates nothing.
     * @param Node[] $args
     */
    private function biStrtrBytes(array $args): string
    {
        $this->rt->needsStrtrBytes = true;
        $this->rt->needsConcat = true;   // __mir_strlen + __mir_str_alloc
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $from = $this->lastValue;
        $out .= $this->emitPtrArg($args[2]);
        $to = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_strtr_bytes(ptr ' . $s . ', ptr ' . $from . ', ptr ' . $to . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $out .= $this->freeStrTemp($args[1], $from);
        $out .= $this->freeStrTemp($args[2], $to);
        $this->lastValue = $reg; $this->lastValueType = 'ptr';
        return $out;
    }

    /** `__mc_crc32b(string): int` — the reflected CRC-32 (php's crc32()) as a
     *  call of `__mir_crc32b` (CRC32 instructions on arm64, zlib on x86_64:
     *  {@see EmitLlvmRuntime}); the PHP body in Runtime/Stdlib/Hash.php is the
     *  builder's fallback. @param Node[] $args */
    private function biCrc32b(array $args): string
    {
        $this->rt->needsCrc32 = true;
        if (\Manticore\host_arch() !== 'arm64') {
            $this->ffiLibs['z'] = true;   // __mir_crc32b calls zlib's crc32()
        }
        $this->rt->needsConcat = true;   // __mir_strlen
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_crc32b(ptr ' . $s . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        return $this->finishI64($out, $reg);
    }

    /** The `__mir_*` helper behind a `__mc_*` codec builtin, '' when `$name` is not one. */
    private function codecFn(string $name): string
    {
        if ($name === '__mc_b64_enc') { return '__mir_b64_enc'; }
        if ($name === '__mc_b64_dec') { return '__mir_b64_dec'; }
        if ($name === '__mc_b64_ok') { return '__mir_b64_ok'; }
        if ($name === '__mc_hex_ok') { return '__mir_hex_ok'; }
        if ($name === '__mc_bin2hex') { return '__mir_bin2hex'; }
        if ($name === '__mc_hex2bin') { return '__mir_hex2bin'; }
        return '';
    }

    /** `__mc_b64_enc` / `__mc_b64_dec` / `__mc_b64_ok` / `__mc_bin2hex` / `__mc_hex2bin`
     *  (string): whole-buffer codecs ({@see RuntimeLibrary::codec}); the PHP bodies
     *  in Runtime/Stdlib are the bootstrap fallback. @param Node[] $args */
    private function biCodec(array $args, string $fn): string
    {
        $this->rt->needsCodec = true;
        $this->rt->needsConcat = true;   // __mir_strlen
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $reg = $this->ssa->allocReg();
        if ($fn === '__mir_b64_ok' || $fn === '__mir_hex_ok') {
            $out .= '  ' . $reg . ' = call i64 @' . $fn . '(ptr ' . $s . ")\n";
            $out .= $this->freeStrTemp($args[0], $s);
            return $this->finishI64($out, $reg);
        }
        $out .= '  ' . $reg . ' = call ptr @' . $fn . '(ptr ' . $s . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** `__float_bits(float): int` — the IEEE-754 bit pattern of a double as an
     *  i64 (bitcast, no conversion). Backs the PHP shortest-float encoder.
     *  @param Node[] $args */
    private function biFloatBits(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceTo('double');
        $d = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = bitcast double ' . $d . " to i64\n";
        return $this->finishI64($out, $reg);
    }

    /** `__ugt(a, b): bool` — unsigned `a > b` on the raw 64-bit patterns (PHP's
     *  `>` is signed; Ryu's pow5Factor needs the unsigned compare).
     *  @param Node[] $args */
    private function biUgt(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $a = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $b = $this->lastValue;
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = icmp ugt i64 ' . $a . ', ' . $b . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = zext i1 ' . $c . " to i64\n";
        return $this->finishI64($out, $reg);
    }

    /** `__ryu_msp(m, idx, j, inv): int` — Ryu mulShift over the pow5 table entry
     *  at `idx` (inverse when `inv`), the one 128-bit primitive the PHP encoder
     *  needs. {@see \Compile\Mir\RuntimeLibrary::ryuMsp}.
     *  @param Node[] $args */
    private function biRyuMsp(array $args): string
    {
        $this->rt->needsRyu = true;
        $vals = [];
        $out = '';
        for ($k = 0; $k < 4; $k = $k + 1) {
            $out .= $this->emitNode($args[$k]);
            $out .= $this->coerceToI64();
            $vals[] = $this->lastValue;
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_ryu_msp(i64 ' . $vals[0]
              . ', i64 ' . $vals[1] . ', i64 ' . $vals[2] . ', i64 ' . $vals[3] . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * The output-buffer primitives, as one table.
     *
     * Every one is a single call into the funnel runtime, so the shape is a
     * signature table rather than a method each: `[llvm return, arg types]`.
     * Argument coercion is by declared type — a level is an int, a payload is a
     * ptr — and the result lands in lastValue exactly as any other builtin's.
     *
     * @param Node[] $args
     */
    private function biOb(string $name, array $args): string
    {
        // name → [symbol, return llvm type, arg llvm types]
        $sig = [
            'flush'               => ['@__mir_out_flush',     'void', []],
            '__mir_out_write_str' => ['@__mir_out_str',       'void', ['ptr']],
            '__mir_ob_push'       => ['@__mir_ob_push',       'i64',  []],
            '__mir_ob_pop'        => ['@__mir_ob_pop',        'i64',  []],
            '__mir_ob_level'      => ['@__mir_ob_level',      'i64',  []],
            '__mir_ob_len'        => ['@__mir_ob_len',        'i64',  ['i64']],
            '__mir_ob_peek'       => ['@__mir_ob_peek',       'ptr',  ['i64']],
            '__mir_ob_take'       => ['@__mir_ob_take',       'ptr',  ['i64']],
            '__mir_ob_clean'      => ['@__mir_ob_clean',      'void', ['i64']],
            '__mir_ob_inuse'      => ['@__mir_ob_set_inuse',   'void', ['i64', 'i64']],
            '__mir_ob_implicit'   => ['@__mir_ob_set_implicit', 'void', ['i64']],
            '__mir_ob_incb'       => ['@__mir_ob_set_incb',    'void', ['i64']],
        ];
        if (!isset($sig[$name])) {
            throw new \RuntimeException('EmitLlvm: unknown output-buffer builtin ' . $name);
        }
        $sym = $sig[$name][0];
        $ret = $sig[$name][1];
        $atys = $sig[$name][2];
        $this->rt->needsOutBuf = true;
        $out = '';
        $vals = [];
        foreach ($atys as $i => $aty) {
            $out .= $this->emitNode($args[$i]);
            $out .= $aty === 'ptr' ? $this->coerceToPtr() : $this->coerceToI64();
            $vals[] = $aty . ' ' . $this->lastValue;
        }
        $call = $sym . '(' . \implode(', ', $vals) . ')';
        if ($ret === 'void') {
            $out .= '  call void ' . $call . "\n";
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ' . $ret . ' ' . $call . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = $ret;
        return $out;
    }

    /**
     * `print $x` — one echo operand, then the constant 1 PHP's `print` yields.
     * The whole render is {@see EmitLlvmExpr::emitEchoOne}, so `print` and
     * `echo` cannot drift apart on a type.
     *
     * @param Node[] $args
     */
    private function biPrint(array $args): string
    {
        $out = $this->emitEchoOne($args[0]);
        $this->lastValue = '1';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `print_r($v [, $return])`. DEEP-boxes the value (a nested array's elements
     * become tagged cells, so the recursive walker reads real cells, not raw
     * pointers), then calls the prelude backend — which BUILDS the text. What
     * happens to that text is the mode, php's:
     *
     *   - `print_r($v)` / `print_r($v, false)` writes it and yields `true`
     *   - `print_r($v, true)` yields the string and writes nothing
     *   - a RUNTIME flag picks between the two at runtime, so the result is a
     *     cell (a boxed string on one arm, boxed `true` on the other)
     *
     * The literal test is {@see Node::literalBool} — the same predicate
     * {@see InferCalls::builtinReturnType} types the call with.
     *
     * @param Node[] $args
     */
    private function biPrintR(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $bv = $this->lastValue;
        if (!isset($this->definedFns[$this->mangle('__mir_print_r_str')])) {
            $this->libcExtra['manticore___mir_print_r_str']
                = 'declare i64 @manticore___mir_print_r_str(i64, i64)';
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mir_print_r_str(i64 '
              . $bv . ", i64 0)\n";
        $out .= $this->cellBoxTempDrop($args[0]->type, $bv, $args[0]);
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";

        $want = Node::literalBool($args[1] ?? null);
        if ($want === true) {
            $this->lastValue = $p;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($want === false || !isset($args[1])) {
            $out .= $this->emitOutStr($p);
            $this->lastValue = '1';
            $this->lastValueType = 'i64';
            return $out;
        }
        // Runtime flag. Both arms answer a cell so the one static type covers
        // php's string-or-true; the write lives on the false arm only.
        $this->rt->needsTagged = true;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $fl = $this->ssa->allocReg();
        $out .= '  ' . $fl . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
        $lRet = $this->ssa->allocLabel('pr.ret');
        $lOut = $this->ssa->allocLabel('pr.out');
        $lEnd = $this->ssa->allocLabel('pr.end');
        $out .= '  br i1 ' . $fl . ', label %' . $lRet . ', label %' . $lOut . "\n";
        $out .= $lRet . ":\n";
        $cs = $this->ssa->allocReg();
        $out .= '  ' . $cs . ' = call i64 @__manticore_box_ptr(ptr ' . $p . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lOut . ":\n";
        $out .= $this->emitOutStr($p);
        $cb = $this->ssa->allocReg();
        $out .= '  ' . $cb . " = call i64 @__manticore_box_bool(i64 1)\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $c = $this->ssa->allocReg();
        $out .= '  ' . $c . ' = phi i64 [' . $cs . ', %' . $lRet . '], ['
              . $cb . ', %' . $lOut . "]\n";
        // Both incoming values box by construction ($cs = box_ptr, $cb =
        // box_bool, right above).
        $this->markCellBoxed($c);
        $this->lastValue = $c;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args  explode($delim, $subject [, $limit]) → vec[string].
     *  A codegen builtin (single-scan __mir_str_explode) — replaces the prelude
     *  PHP explode's per-segment strpos-cell + substr-malloc + append overhead. */
    private function biExplode(array $args): string
    {
        $this->rt->needsStrExplode = true;
        $this->libcExtra['memmem'] = 'declare ptr @memmem(ptr, i64, ptr, i64)';
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $delim = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $subj = $this->lastValue;
        if (\count($args) >= 3) {
            $out .= $this->emitNode($args[2]);
            $out .= $this->coerceIntArg($args[2]);
            $limit = $this->lastValue;
        } else {
            $limit = '9223372036854775807';
        }
        $out .= $this->throwIfEmptyStr($args[0], $delim, 'explode',
            'explode(): Argument #1 ($separator) must not be empty, use str_split() to split a string into characters');
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_str_explode(ptr ' . $delim
              . ', ptr ' . $subj . ', i64 ' . $limit . ")\n";
        $out .= $this->freeStrTemp($args[0], $delim);
        $out .= $this->freeStrTemp($args[1], $subj);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** php's ValueError from `$fn` when the string argument `$arg`, emitted as `$ptr`, is empty. A
     *  non-empty literal needs no test. */
    private function throwIfEmptyStr(Node $arg, string $ptr, string $fn, string $message): string
    {
        if ($arg->kind === Node::KIND_STRING_CONST && $arg->value !== '') { return ''; }
        $this->rt->needsConcat = true;   // __mir_strlen
        $len = $this->ssa->allocReg();
        $out = '  ' . $len . ' = call i64 @__mir_strlen(ptr ' . $ptr . ")\n";
        $empty = $this->ssa->allocReg();
        $out .= '  ' . $empty . ' = icmp eq i64 ' . $len . ", 0\n";
        return $out . $this->emitThrowIf($empty, 'ValueError', $message, $fn);
    }

    /**
     * The native scan {@see InlineClosures::nativeScanShape} picks for this
     * call, or '' — also '' when the third argument is not a literal, since the
     * strictness then is not known here.
     *
     * @param Node[] $args
     */
    private function inArrayShape(array $args): string
    {
        $strict = false;
        if (\count($args) === 3) {
            if ($args[2]->kind !== Node::KIND_BOOL_CONST) { return ''; }
            $strict = $args[2]->value === true;
        } elseif (\count($args) !== 2) {
            return '';
        }
        if ($args[1]->type->kind !== Type::KIND_ARRAY) { return ''; }
        return InlineClosures::nativeScanShape($args[0]->type, $args[1]->type->element ?? null, $strict);
    }

    /**
     * Strict `in_array` of a string over a string vec → `__mir_array_in_str`.
     *
     * @param Node[] $args
     */
    private function biInArrayStr(array $args): string
    {
        $this->rt->needsConcat = true;   // pulls __mir_strlen
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $needle = $this->lastValue;
        $out .= $this->emitArrPtrArg($args[1]);
        $arr = $this->lastValue;
        $nw = $this->ssa->allocReg();
        $out .= '  ' . $nw . ' = ptrtoint ptr ' . $needle . " to i64\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i1 @__mir_array_in_str(ptr ' . $arr . ', i64 ' . $nw . ")\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
        $out .= $this->freeStrTemp($args[0], $needle);
        return $this->finishI64($out, $z);
    }

    /**
     * `in_array` of an int / float / bool over a vec of the same kind →
     * `__mir_array_in_word`. The needle travels as its 64-bit word (a float as
     * its bits); the element kind is the hint code the buffer is read by.
     *
     * @param Node[] $args
     */
    private function biInArrayWord(array $args, string $shape): string
    {
        $out = $this->emitNode($args[0]);
        if ($shape === 'float') {
            $out .= $this->coerceTo('double');
            $w = $this->ssa->allocReg();
            $out .= '  ' . $w . ' = bitcast double ' . $this->lastValue . " to i64\n";
        } else {
            $out .= $this->coerceToI64();
            $w = $this->lastValue;
        }
        $out .= $this->emitArrPtrArg($args[1]);
        $arr = $this->lastValue;
        $hint = $this->elementHintCodeForType($args[0]->type);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i1 @__mir_array_in_word(ptr ' . $arr . ', i64 ' . $w
              . ', i64 ' . (string)$hint . ', i64 ' . ($shape === 'float' ? '1' : '0') . ")\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
        return $this->finishI64($out, $z);
    }

    /**
     * `__mc_search($needle, $arr)` — strict `array_search` of a string / int /
     * float / bool over an array of the same kind: the position the native scan
     * finds ({@see UnifiedArrayRuntime::emitInArrayStr} with `$pos`), turned into
     * the key cell, or `false`. Only emitted for a shape `nativeScanShape` covers.
     *
     * @param Node[] $args
     */
    private function biSearch(array $args): string
    {
        $shape = InlineClosures::nativeScanShape($args[0]->type, $args[1]->type->element ?? null, true);
        $this->rt->needsTagged = true;
        $this->rt->needsCellKey = true;
        if ($shape === 'str') {
            $this->rt->needsConcat = true;
            $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
            $out = $this->emitPtrArg($args[0]);
            $needle = $this->lastValue;
            $out .= $this->emitArrPtrArg($args[1]);
            $arr = $this->lastValue;
            $nw = $this->ssa->allocReg();
            $out .= '  ' . $nw . ' = ptrtoint ptr ' . $needle . " to i64\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = call i64 @__mir_array_find_str(ptr ' . $arr . ', i64 ' . $nw . ")\n";
            $out .= $this->freeStrTemp($args[0], $needle);
        } else {
            $out = $this->emitNode($args[0]);
            if ($shape === 'float') {
                $out .= $this->coerceTo('double');
                $w = $this->ssa->allocReg();
                $out .= '  ' . $w . ' = bitcast double ' . $this->lastValue . " to i64\n";
            } else {
                $out .= $this->coerceToI64();
                $w = $this->lastValue;
            }
            $out .= $this->emitArrPtrArg($args[1]);
            $arr = $this->lastValue;
            $hint = $this->elementHintCodeForType($args[0]->type);
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = call i64 @__mir_array_find_word(ptr ' . $arr . ', i64 ' . $w
                  . ', i64 ' . (string)$hint . ', i64 ' . ($shape === 'float' ? '1' : '0') . ")\n";
        }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $nf = $this->ssa->allocLabel('as.nf');
        $hit = $this->ssa->allocLabel('as.hit');
        $done = $this->ssa->allocLabel('as.done');
        $neg = $this->ssa->allocReg();
        $out .= '  ' . $neg . ' = icmp slt i64 ' . $p . ", 0\n";
        $out .= '  br i1 ' . $neg . ', label %' . $nf . ', label %' . $hit . "\n";
        $out .= $nf . ":\n";
        $bf = $this->ssa->allocReg();
        $out .= '  ' . $bf . " = call i64 @__manticore_box_bool(i64 0)\n";
        $out .= '  store i64 ' . $bf . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $hit . ":\n";
        $k = $this->ssa->allocReg();
        $out .= '  ' . $k . ' = call i64 @__mir_array_key_cell_at(ptr ' . $arr . ', i64 ' . $p . ")\n";
        $out .= $this->cellEndpointRetain($k);
        $out .= '  store i64 ' . $k . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->markCellBoxed($r);
        return $this->finishI64($out, $r);
    }

    /** @param Node[] $args  implode($sep, $vec) / join. */
    private function biImplode(array $args): string
    {
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        // php implode has two forms: `implode($sep, $array)` and the one-arg
        // `implode($array)` (separator defaults to ""). In the one-arg form the
        // array is $args[0] — reading $args[1] here dereferenced a null node and
        // SIGSEGV'd the compiler.
        if (\count($args) >= 2) {
            $out = $this->emitPtrArg($args[0]);
            $sep = $this->lastValue;
            $arr = $args[1];
        } else {
            $out = '';
            $sep = $this->strSymBytes('@.cstr.empty');
            $arr = $args[0];
        }
        // A non-string element vec (int/float/mixed) is boxed into a cell-array
        // and joined via tagged_to_str per element — the raw C implode would
        // inttoptr a non-pointer value and fault. A known string vec keeps the
        // fast path.
        $elem = $arr->type->element ?? null;
        // A RAW-int element vec joins natively (digit-count + int_fmt straight
        // into an exact-size buffer) — no boxToCell whole-array rebuild, no
        // tagged_to_str temp per element. ($arr, not $args[1] — the one-arg
        // implode($array) form puts the array at $args[0].)
        if ($elem !== null && $elem->kind === Type::KIND_INT) {
            $out .= $this->emitNode($arr);
            $out .= $this->coerceToPtr();
            $vec = $this->lastValue;
            $this->rt->needsIntStr = true;
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call ptr @__mir_array_implode_int(ptr ' . $sep . ', ptr ' . $vec . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // A raw double IS a valid cell (untagged bits are the float repr), so a
        // vec[float] joins via the cell runtime DIRECTLY — the boxToCell pass
        // over a float vec was an identity element copy of the whole array.
        if ($elem !== null && $elem->kind === Type::KIND_FLOAT) {
            $out .= $this->emitNode($arr);
            $out .= $this->coerceToPtr();
            $vec = $this->lastValue;
            $this->rt->needsTaggedToStr = true;
            $this->rt->needsImplodeCell = true;
            $this->rt->needsIntStr = true;
            $this->rt->needsStrRc = true;
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call ptr @__mir_array_implode_float(ptr ' . $sep . ', ptr ' . $vec
                . ', ptr @__mir_array_implode_cell)' . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $useCell = $elem === null || $elem->kind !== Type::KIND_STRING;
        $out .= $this->emitNode($arr);
        if ($useCell) {
            // An ERASED carrier must NOT go through boxToCell: with no static
            // type to dispatch on it falls through to __manticore_box_int,
            // whose 48-bit fit test fails on an already-tagged word and takes
            // the HEAP arm — implode then read a fresh malloc(8) as an array and
            // answered "". The word is already either a tagged cell or a raw
            // pointer, and the 48-bit mask is the identity on the raw one;
            // implode_cell decodes each element by the array's own repr.
            $boxed = '';
            if ($arr->type->kind === Type::KIND_UNKNOWN) {
                $out .= $this->coerceToI64();
                $out .= $this->cellToPtr();
            } else {
                $out .= $this->boxToCell($arr->type);
                $boxed = $this->lastValue;
                $out .= $this->cellToPtr();
            }
            $vec = $this->lastValue;
            $this->rt->needsTaggedToStr = true;
            $this->rt->needsImplodeCell = true;
            $reg = $this->ssa->allocReg();
            // A Stringable element joins as its __toString(): the module's own
            // `__mir_obj_to_str` rides in as a pointer the central join calls.
            if ($this->hasObjToStr) {
                $out .= '  ' . $reg . ' = call ptr @__mir_array_implode_cell_obj(ptr ' . $sep . ', ptr ' . $vec
                    . ", ptr @manticore___mir_obj_to_str)\n";
            } else {
                $out .= '  ' . $reg . ' = call ptr @__mir_array_implode_cell(ptr ' . $sep . ', ptr ' . $vec . ")\n";
            }
            // implode joins into a fresh string and keeps nothing of the walk —
            // so a REBUILT cell-array is dead here ({@see cellBoxTempDrop}).
            if ($boxed !== '') { $out .= $this->cellBoxTempDrop($arr->type, $boxed, $arr); }
            $this->lastValue = $reg; $this->lastValueType = 'ptr';
            return $out;
        }
        $out .= $this->coerceToPtr();
        $vec = $this->lastValue;
        // `__mir_array_implode` itself masks each element by the array's
        // ELEMENT-HINT nibble, so a `string[]` that actually holds boxed cells
        // (`array_values(array_keys($assoc))`) joins correctly without the join
        // having to guess here.
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_array_implode(ptr ' . $sep . ', ptr ' . $vec . ")\n";
        $this->lastValue = $reg; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `var_dump($a, $b, …)` — dump each arg by its STATIC type. A typed float
     * goes straight to the shortest round-trip (`__mir_float_shortest`, PHP
     * serialize_precision=-1) instead of through the cell box, which truncates
     * the mantissa to 48 bits (the NaN-box is lossy for doubles). Every other
     * type boxes and recurses through the tagged `__mir_var_dump`.
     *
     * @param Node[] $args
     */
    private function biVarDump(array $args): string
    {
        $this->libcExtra['printf'] = 'declare i32 @printf(ptr, ...)';
        $out = '';
        // php evaluates EVERY argument before var_dump prints the first:
        // `var_dump(f(1), f(2))` shows both calls' output ahead of the dumps.
        /** @var array<int, array{0: bool, 1: string}> float? + the value register */
        $vals = [];
        /** @var string[] */
        $freshObjs = [];
        /** @var array<int, array{0: string, 1: string}> */
        $freshCells = [];
        /** @var string[] */
        $freshClosures = [];
        foreach ($args as $a) {
            if ($a->type->kind === Type::KIND_FLOAT) {
                $out .= $this->emitNode($a);
                $out .= $this->coerceTo('double');
                $vals[] = [true, $this->lastValue];
            } else {
                $out .= $this->emitNode($a);
                // An OWNED object temp (`var_dump(new C)`, `var_dump(mk())`) is given
                // back once dumped; stranding it ran its destructor at exit and kept
                // its handle out of the free list.
                if (($a->type->kind === Type::KIND_OBJ || $a->type->kind === Type::KIND_UNION)
                    && ($this->lastValueType === 'ptr' || $this->lastValueType === 'i64')
                    && \str_starts_with($this->lastValue, '%')
                    && ($this->freshRcArgFlavor($a) === 'obj'
                        || ($a->kind === Node::KIND_CALL && !$this->lastCallWasBuiltin && $a->type->kind === Type::KIND_OBJ))) {
                    $fp = $this->lastValue;
                    if ($this->lastValueType === 'i64') {
                        $fp = $this->ssa->allocReg();
                        $out .= '  ' . $fp . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
                    }
                    $freshObjs[] = $fp;
                } elseif ($a->type->kind === Type::KIND_CELL && \str_starts_with($this->lastValue, '%')) {
                    // …and so is an owned CELL temp: `var_dump(f() ?: 'x')`, a
                    // mixed-returning call. A cell boxes to itself below.
                    $cf = $this->freshRcArgFlavor($a);
                    if ($cf !== '') {
                        $out .= $this->coerceToI64();
                        $freshCells[] = [$this->lastValue, $cf];
                    }
                }
                if ($a->kind === Node::KIND_CLOSURE) {
                    // a literal dumped in place dies here, giving its handle back
                    $out .= $this->coerceToPtr();
                    $freshClosures[] = $this->lastValue;
                }
                // An erased value may already BE a cell (array_shift over a
                // bare-`array` answers a boxed NULL on empty); box_int would
                // re-box it and print the carrier as an integer.
                $out .= $a->type->kind === Type::KIND_UNKNOWN
                    ? $this->boxUnknownShallowIr()
                    : $this->boxToCell($a->type);
                $vals[] = [false, $this->lastValue];
            }
        }
        foreach ($vals as $v) {
            if ($v[0]) {
                // Shortest round-trip via the Ryu core (uppercase E, no forced
                // `.0` — var_dump form), byte-exact with php and faster than the
                // old snprintf-probe. The core takes the raw i64 bits.
                $bitsr = $this->ssa->allocReg();
                $out .= '  ' . $bitsr . ' = bitcast double ' . $v[1] . " to i64\n";
                $fsi = $this->ssa->allocReg();
                $out .= '  ' . $fsi . ' = call i64 @manticore___mc_dtoa_core(i64 ' . $bitsr . ', i64 1, i64 0)' . "\n";
                $fs = $this->ssa->allocReg();
                $out .= '  ' . $fs . ' = inttoptr i64 ' . $fsi . " to ptr\n";
                $out .= $this->emitOutLit('float(');
                $out .= $this->emitOutStr($fs);
                $out .= $this->emitOutLit(")\n");
            } else {
                $out .= '  call i64 @manticore___mir_var_dump(i64 ' . $v[1] . ', i64 0)' . "\n";
            }
        }
        if ($freshObjs !== []) { $this->rt->needsRc = true; }
        foreach ($freshObjs as $fo) { $out .= '  call void @__mir_rc_release(ptr ' . $fo . ")\n"; }
        foreach ($freshCells as $fc) { $out .= $this->rcReleaseReg($fc[0], $fc[1]); }
        foreach ($freshClosures as $fc) {
            $this->rt->needsClosureRc = true;
            $out .= '  call void @__mir_closure_release(ptr ' . $fc . ")\n";
        }
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mir_float_repr($v)` — internal: the SHORTEST decimal that strtod
     * re-parses to the same double (PHP serialize_precision -1), used by the
     * recursive var_dump prelude for a float value. A plain `(string)$v` cast is
     * PHP precision-14 ("0.3"), which differs from var_dump's shortest
     * ("0.30000000000000004"). A cell arg is unboxed by tag to a double; a typed
     * float coerces directly. Returns a fresh string ptr.
     * @param Node[] $args
     */
    private function biFloatRepr(array $args): string
    {
        $a = $args[0];
        $out = $this->emitNode($a);
        if ($a->type->kind === Type::KIND_CELL) {
            $this->rt->needsTaggedToFloat = true;
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $d; $this->lastValueType = 'double';
        } else {
            $out .= $this->coerceTo('double');
        }
        // Ryu shortest, var_dump form (uppercase E, no forced `.0`).
        $bitsr = $this->ssa->allocReg();
        $out .= '  ' . $bitsr . ' = bitcast double ' . $this->lastValue . " to i64\n";
        $fsi = $this->ssa->allocReg();
        $out .= '  ' . $fsi . ' = call i64 @manticore___mc_dtoa_core(i64 ' . $bitsr . ', i64 1, i64 0)' . "\n";
        $fs = $this->ssa->allocReg();
        $out .= '  ' . $fs . ' = inttoptr i64 ' . $fsi . " to ptr\n";
        $this->lastValue = $fs;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * @param Node[] $args  sprintf / printf. The format must be a
     * string literal (translated PHP→C at compile time: %d→%lld,
     * %x→%llx, %s/%f kept). $toStdout=true → printf (returns length);
     * else snprintf into a 256-byte buffer (returns the string).
     */
    private function biSprintf(array $args, bool $toStdout): ?string
    {
        $a0 = $args[0];
        // A RUNTIME (non-literal) format can't be translated at compile time —
        // pack the args and drive the runtime {@see \__mc_format} engine.
        // …and so can't a spread: its arity is a run-time property. Tested by
        // node, not type: a `mixed` pack is typed cell and passed the `%s` gate
        // below as ONE string argument.
        if ($a0->kind !== Node::KIND_STRING_CONST) {
            return $this->biFormatRuntime($args, $toStdout);
        }
        foreach ($args as $sa) {
            if ($sa->kind === Node::KIND_SPREAD) { return $this->biFormatRuntime($args, $toStdout); }
        }
        $fmt = $a0->value;
        // Translate specifiers + record per-arg conversion kind.
        $trans = '';
        $convs = [];
        // Set when a `%e`/`%E` conversion is present: C pads the
        // exponent to 2 digits, PHP uses the minimum → post-fix the result.
        $hasExp = false;
        $n = \strlen($fmt);
        $i = 0;
        while ($i < $n) {
            $ch = \substr($fmt, $i, 1);
            if ($ch !== '%') { $trans .= $ch; $i = $i + 1; continue; }
            $j = $i + 1;
            if (\substr($fmt, $j, 1) === '%') { $trans .= '%%'; $i = $j + 1; continue; }
            // Parse a full spec: %[flags][width][.precision]conv. The previous
            // single-char read dropped the arg on %.3f / %05d / %-8s etc.
            $prefix = '';
            while ($j < $n) {
                $c = \substr($fmt, $j, 1);
                if ($c === '-' || $c === '+' || $c === '0' || $c === '#') {
                    $prefix .= $c; $j = $j + 1;
                } elseif ($c === ' ') {
                    // PHP's space flag is space-PADDING (the default), not C's
                    // sign-space — drop it so `% d` matches PHP (`5`, not ` 5`).
                    $j = $j + 1;
                } elseif ($c === "'") {
                    // A `%'X` custom pad char has no C-snprintf equivalent — this
                    // compile-time translator can't express it, so drive the whole
                    // format through the runtime __mc_format engine, which does.
                    return $this->biFormatRuntime($args, $toStdout);
                } else { break; }
            }
            while ($j < $n) {
                $o = \ord(\substr($fmt, $j, 1));
                if ($o >= 48 && $o <= 57) { $prefix .= \substr($fmt, $j, 1); $j = $j + 1; }
                else { break; }
            }
            if ($j < $n && \substr($fmt, $j, 1) === '.') {
                $prefix .= '.'; $j = $j + 1;
                while ($j < $n) {
                    $o = \ord(\substr($fmt, $j, 1));
                    if ($o >= 48 && $o <= 57) { $prefix .= \substr($fmt, $j, 1); $j = $j + 1; }
                    else { break; }
                }
            }
            if ($j >= $n) { return $this->biFormatRuntime($args, $toStdout); }
            $conv = \substr($fmt, $j, 1);
            $j = $j + 1;
            // i64 args carry the `ll` length modifier; doubles pass as-is.
            if ($conv === 'd' || $conv === 'i') { $trans .= '%' . $prefix . 'lld'; $convs[] = 'd'; }
            elseif ($conv === 'u') { $trans .= '%' . $prefix . 'llu'; $convs[] = 'd'; }
            elseif ($conv === 'x') { $trans .= '%' . $prefix . 'llx'; $convs[] = 'd'; }
            elseif ($conv === 'X') { $trans .= '%' . $prefix . 'llX'; $convs[] = 'd'; }
            elseif ($conv === 'o') { $trans .= '%' . $prefix . 'llo'; $convs[] = 'd'; }
            elseif ($conv === 'c') { $trans .= '%' . $prefix . 'c'; $convs[] = 'd'; }
            elseif ($conv === 's') { $trans .= '%' . $prefix . 's'; $convs[] = 's'; }
            elseif ($conv === 'g' || $conv === 'G') {
                // Restore an integral mantissa's .0 per field, before width padding.
                return $this->biFormatRuntime($args, $toStdout);
            } elseif ($conv === 'f' || $conv === 'F' || $conv === 'e' || $conv === 'E') {
                $trans .= '%' . $prefix . $conv; $convs[] = 'f';
                if ($conv !== 'f' && $conv !== 'F') { $hasExp = true; }
            } elseif ($conv === 'b') {
                // PHP `%b` (binary) — C printf has no `%b`. Pre-convert the arg to
                // a binary string via decbin and emit it through `%s`; width/pad
                // flags in `$prefix` apply to the string (plain `%b` is exact).
                $trans .= '%' . $prefix . 's'; $convs[] = 'b';
            } else {
                // `%5%`, an unknown conversion (a ValueError), a trailing `%`: the runtime engine answers
                return $this->biFormatRuntime($args, $toStdout);
            }
            $i = $j;
        }
        $argN = \count($convs);
        // A `%s` over a non-string static type (int / float / bool / null /
        // object) needs php's string conversion, not a pointer reinterpret:
        // `sprintf('%s', 5)` handed libc strlen the integer 5. The runtime
        // engine owns those conversions.
        for ($ci = 0; $ci < $argN && $ci + 1 < \count($args); $ci = $ci + 1) {
            $ck = $args[$ci + 1]->type->kind;
            if ($convs[$ci] !== 's') {
                // A numeric conversion over a string / array / object carrier
                // would printf the pointer: php parses the numeric string.
                if ($ck === Type::KIND_STRING || $ck === Type::KIND_ARRAY || $ck === Type::KIND_OBJ
                    || $ck === Type::KIND_CLOSURE || $ck === Type::KIND_UNION) {
                    return $this->biFormatRuntime($args, $toStdout);
                }
                continue;
            }
            // A cell may hold a number, which `__manticore_tagged_to_str` renders: the engine gives that back.
            if ($ck !== Type::KIND_STRING && $ck !== Type::KIND_UNKNOWN) {
                return $this->biFormatRuntime($args, $toStdout);
            }
        }
        // A positional `%n$` spec or fewer args than conversions needs the
        // runtime {@see \__mc_format} engine (arg reordering / a missing arg is
        // "" in PHP) — the inline path can do neither, and would crash on an
        // out-of-range `$args[$a + 1]`.
        if (\count($args) < $argN + 1 || \strpos($fmt, '$') !== false) {
            return $this->biFormatRuntime($args, $toStdout);
        }
        $fmtId = $this->pool->intern($trans);
        $fmtPtr = $this->strLitId($fmtId);
        // Evaluate + coerce each consumed arg in order.
        $out = '';
        $vararg = '';
        for ($a = 0; $a < $argN; $a = $a + 1) {
            $argNode = $args[$a + 1];
            $out .= $this->emitNode($argNode);
            $conv = $convs[$a];
            if ($conv === 's') {
                // A `mixed`/cell `%s` arg → stringify by tag (int→"9", a string
                // cell→its bytes); a plain value coerces to a ptr directly.
                if ($argNode->type->kind === Type::KIND_CELL) {
                    $this->rt->needsTaggedToStr = true;
                    $s = $this->ssa->allocReg();
                    $out .= '  ' . $s . ' = call ptr @__manticore_tagged_to_str(i64 ' . $this->lastValue . ")\n";
                    $this->lastValue = $s; $this->lastValueType = 'ptr';
                } elseif ($argNode->type->kind === Type::KIND_UNKNOWN) {
                    // An ERASED `%s` arg may be boxed or raw, and `inttoptr` of a
                    // tagged word is what printf then walked — symfony's
                    // `sprintf('  <info>%s</info>…', $name)` over an element of an
                    // erased array faulted in libc strlen. cell_to_strptr strips a
                    // pointer-shaped payload and renders a scalar tag, so it is
                    // the identity on an already-raw string.
                    // (%d / %f keep the plain coercion: neither answer is right for
                    // both shapes there, and today's is right for the raw one.)
                    $out .= $this->unboxCellToType(Type::string_());
                    $out .= $this->coerceToPtr();
                } else {
                    $out .= $this->coerceToPtr();
                }
                $vararg .= ', ptr ' . $this->lastValue;
            }
            elseif ($conv === 'f') {
                // A `mixed`/cell `%f`/`%e` arg → unbox to double BY TAG
                // (tagged_to_double); coerceTo('double') would sitofp the tagged
                // i64 bits (a NaN-boxed double read as an integer → garbage).
                if ($argNode->type->kind === Type::KIND_CELL) {
                    $this->rt->needsTaggedToFloat = true;
                    $d = $this->ssa->allocReg();
                    $out .= '  ' . $d . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
                    $this->lastValue = $d; $this->lastValueType = 'double';
                } else {
                    $out .= $this->coerceTo('double');
                }
                $vararg .= ', double ' . $this->lastValue;
            }
            elseif ($conv === 'b') {
                // `%b` → decbin(arg) string, passed through the `%s` slot. Declare
                // decbin as an extern ONLY when it is not defined in this module
                // (a linked stdlib.o); a self-contained build embeds its define,
                // and a second `declare` there is a redefinition error.
                if (!isset($this->definedFns[$this->mangle('decbin')])) {
                    $this->libcExtra['manticore_decbin'] = 'declare i64 @manticore_decbin(i64)';
                }
                if ($argNode->type->kind === Type::KIND_CELL) {
                    $this->rt->needsTaggedToInt = true;
                    $iv = $this->ssa->allocReg();
                    $out .= '  ' . $iv . ' = call i64 @__manticore_tagged_to_int(i64 ' . $this->lastValue . ")\n";
                    $this->lastValue = $iv;
                } else {
                    $out .= $this->coerceToI64();
                }
                $bs = $this->ssa->allocReg();
                $out .= '  ' . $bs . ' = call i64 @manticore_decbin(i64 ' . $this->lastValue . ")\n";
                $bp = $this->ssa->allocReg();
                $out .= '  ' . $bp . ' = inttoptr i64 ' . $bs . " to ptr\n";
                $vararg .= ', ptr ' . $bp;
            }
            else {
                // A `mixed`/cell `%d`/`%x`/… arg → unbox to i64 by tag (a boxed
                // int's payload, a float truncated) rather than passing the
                // tagged carrier bits straight to printf.
                if ($argNode->type->kind === Type::KIND_CELL) {
                    $this->rt->needsTaggedToInt = true;
                    $this->rt->needsStrtol = true;
                    $iv = $this->ssa->allocReg();
                    $out .= '  ' . $iv . ' = call i64 @__manticore_tagged_to_int(i64 ' . $this->lastValue . ")\n";
                    $this->lastValue = $iv; $this->lastValueType = 'i64';
                } else {
                    $out .= $this->coerceToI64();
                }
                $vararg .= ', i64 ' . $this->lastValue;
            }
        }
        // To stdout with no exponent to fix: render into an exactly-sized buffer,
        // then funnel. Two snprintf passes rather than one printf — the bytes
        // have to EXIST before the funnel can decide between stdout and an open
        // ob_start() buffer. The size probe also retires the 255-byte clamp the
        // buffered path below still carries: a long `printf` used to truncate.
        // The vararg registers are already-materialised SSA values, so naming
        // them in both calls re-reads them, it does not re-evaluate anything.
        if ($toStdout && !$hasExp) {
            $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
            $need = $this->ssa->allocReg();
            $out .= '  ' . $need . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr null, i64 0, ptr '
                  . $fmtPtr . $vararg . ")\n";
            $need64 = $this->ssa->allocReg();
            $out .= '  ' . $need64 . ' = sext i32 ' . $need . " to i64\n";
            // snprintf answers negative on an encoding error; render nothing.
            $bad = $this->ssa->allocReg();
            $n = $this->ssa->allocReg();
            $out .= '  ' . $bad . ' = icmp slt i64 ' . $need64 . ", 0\n";
            $out .= '  ' . $n . ' = select i1 ' . $bad . ', i64 0, i64 ' . $need64 . "\n";
            $cap = $this->ssa->allocReg();
            $out .= '  ' . $cap . ' = add i64 ' . $n . ", 1\n";
            $buf = $this->ssa->allocReg();
            $out .= '  ' . $buf . ' = call ptr @__mir_str_alloc(i64 ' . $cap . ")\n";
            $wrote = $this->ssa->allocReg();
            $out .= '  ' . $wrote . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr ' . $buf
                  . ', i64 ' . $cap . ', ptr ' . $fmtPtr . $vararg . ")\n";
            $out .= '  call void @__mir_str_set_len(ptr ' . $buf . ', i64 ' . $n . ")\n";
            $out .= $this->emitOutWrite($buf, $n);
            $bi = $this->ssa->allocReg();
            $out .= '  ' . $bi . ' = ptrtoint ptr ' . $buf . " to i64\n";
            $out .= $this->rcReleaseReg($bi, 'str');
            $this->lastValue = $n; $this->lastValueType = 'i64';
            return $out;
        }
        // Format into a buffer (sprintf; also printf when %e/%E needs fixing).
        $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
        // Sized by a probe pass, as the stdout path is: a fixed 256-byte buffer
        // CLAMPED every sprintf to 255 bytes — php-cs-fixer's diff template cut
        // its hunk off mid-header.
        $need = $this->ssa->allocReg();
        $out .= '  ' . $need . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr null, i64 0, ptr '
              . $fmtPtr . $vararg . ")\n";
        $need64 = $this->ssa->allocReg();
        $out .= '  ' . $need64 . ' = sext i32 ' . $need . " to i64\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = icmp slt i64 ' . $need64 . ", 0\n";
        $cl = $this->ssa->allocReg();
        $out .= '  ' . $cl . ' = select i1 ' . $bad . ', i64 0, i64 ' . $need64 . "\n";
        $cap = $this->ssa->allocReg();
        $out .= '  ' . $cap . ' = add i64 ' . $cl . ", 1\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr @__mir_str_alloc(i64 ' . $cap . ")\n";
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr ' . $buf . ', i64 ' . $cap
              . ', ptr ' . $fmtPtr . $vararg . ")\n";
        $out .= '  call void @__mir_str_set_len(ptr ' . $buf . ', i64 ' . $cl . ")\n";
        // PHP-style exponent (`e+03` → `e+3`): rewrite via the stdlib helper,
        // then release the intermediate snprintf buffer. Declare the extern only
        // when it is not defined in-module (self-contained build embeds it).
        if ($hasExp) {
            if (!isset($this->definedFns[$this->mangle('__mc_fix_exp')])) {
                $this->libcExtra['manticore___mc_fix_exp'] = 'declare i64 @manticore___mc_fix_exp(i64)';
            }
            $bi = $this->ssa->allocReg();
            $out .= '  ' . $bi . ' = ptrtoint ptr ' . $buf . " to i64\n";
            $fx = $this->ssa->allocReg();
            $out .= '  ' . $fx . ' = call i64 @manticore___mc_fix_exp(i64 ' . $bi . ")\n";
            $out .= $this->rcReleaseReg($bi, 'str');
            $fp = $this->ssa->allocReg();
            $out .= '  ' . $fp . ' = inttoptr i64 ' . $fx . " to ptr\n";
            $buf = $fp;
        }
        if ($toStdout) {
            // Funnel the fixed buffer, then release it (owned intermediate, not
            // returned). The byte count is the buffer's own length, read BEFORE
            // the release.
            $rl = $this->ssa->allocReg();
            $out .= '  ' . $rl . ' = call i64 @__mir_strlen(ptr ' . $buf . ")\n";
            $out .= $this->emitOutStr($buf);
            if ($hasExp) {
                $bi2 = $this->ssa->allocReg();
                $out .= '  ' . $bi2 . ' = ptrtoint ptr ' . $buf . " to i64\n";
                $out .= $this->rcReleaseReg($bi2, 'str');
            }
            $this->lastValue = $rl; $this->lastValueType = 'i64';
            return $out;
        }
        $this->lastValue = $buf; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Runtime single-conversion formatter: `__mc_fmt_int/float/str($cfmt, $val)`
     * → snprintf the ONE value through the already-C-translated spec `$cfmt`
     * (e.g. `%+08lld`, `%-10.3f`, `%.5s`) into a fresh string. The runtime
     * `sprintf`/`vsprintf`/`fprintf` engine ({@see \__mc_format}) parses the PHP
     * format itself and drives one of these per conversion — the moving-format
     * analogue of {@see biSprintf}'s compile-time inline. `$kind` picks the C
     * vararg type: i=i64, f=double, s=char*. snprintf is declared ONCE as
     * variadic so all three calls share a compatible `@snprintf`.
     * @param Node[] $args
     */
    private function biFmt1(array $args, string $kind): ?string
    {
        if (\count($args) !== 2) { return null; }
        $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
        $rendered = '';
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToPtr();
        $fmtPtr = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $vk = $args[1]->type->kind;
        // The engine passes the RAW arg (a mixed/nullable element of `...$args`);
        // a tagged value (cell / erased unknown) is NaN-boxed and must be unboxed
        // BY TAG (never sitofp'd), so coerce to the i64 carrier first (ptr→i64)
        // then run the tagged decoder. A statically-concrete scalar coerces plain.
        $tagged = ($vk === Type::KIND_CELL || $vk === Type::KIND_UNKNOWN);
        if ($kind === 'f') {
            if ($tagged) {
                $this->rt->needsTaggedToFloat = true;
                $out .= $this->coerceToI64();
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
                $this->lastValue = $d; $this->lastValueType = 'double';
            } else {
                $out .= $this->coerceTo('double');
            }
            $vtype = 'double';
        } elseif ($kind === 's') {
            if ($tagged) {
                $this->rt->needsTaggedToStr = true;
                $out .= $this->coerceToI64();
                $cw = $this->lastValue;
                $s = $this->ssa->allocReg();
                $out .= '  ' . $s . ' = call ptr @__manticore_tagged_to_str(i64 ' . $cw . ")\n";
                // A string cell answers its own payload; a number is RENDERED, and that buffer is ours.
                $pm = $this->ssa->allocReg();
                $out .= '  ' . $pm . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $pp = $this->ssa->allocReg();
                $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
                $rendered = $this->ssa->allocReg();
                $out .= '  ' . $rendered . ' = icmp ne ptr ' . $s . ', ' . $pp . "\n";
                $this->lastValue = $s; $this->lastValueType = 'ptr';
            } else {
                $out .= $this->coerceToPtr();
            }
            $vtype = 'ptr';
        } else {
            if ($tagged) {
                $this->rt->needsTaggedToInt = true;
                $this->rt->needsStrtol = true; // tagged_to_int parses a string cell via strtol
                $out .= $this->coerceToI64();
                $iv = $this->ssa->allocReg();
                $out .= '  ' . $iv . ' = call i64 @__manticore_tagged_to_int(i64 ' . $this->lastValue . ")\n";
                $this->lastValue = $iv; $this->lastValueType = 'i64';
            } else {
                $out .= $this->coerceToI64();
            }
            $vtype = 'i64';
        }
        $val = $this->lastValue;
        // Sized by a probe pass: a fixed 256-byte buffer clamped a long `%s`
        // (or a wide `%-300s`) to 255 bytes.
        $need = $this->ssa->allocReg();
        $out .= '  ' . $need . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr null, i64 0, ptr '
              . $fmtPtr . ', ' . $vtype . ' ' . $val . ")\n";
        $need64 = $this->ssa->allocReg();
        $out .= '  ' . $need64 . ' = sext i32 ' . $need . " to i64\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = icmp slt i64 ' . $need64 . ", 0\n";
        $cl = $this->ssa->allocReg();
        $out .= '  ' . $cl . ' = select i1 ' . $bad . ', i64 0, i64 ' . $need64 . "\n";
        $cap = $this->ssa->allocReg();
        $out .= '  ' . $cap . ' = add i64 ' . $cl . ", 1\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr @__mir_str_alloc(i64 ' . $cap . ")\n";
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . ' = call i32 (ptr, i64, ptr, ...) @snprintf(ptr ' . $buf
              . ', i64 ' . $cap . ', ptr ' . $fmtPtr . ', ' . $vtype . ' ' . $val . ")\n";
        $out .= '  call void @__mir_str_set_len(ptr ' . $buf . ', i64 ' . $cl . ")\n";
        if ($rendered !== '') {
            $this->rt->needsStrRc = true;
            $dropL = $this->ssa->allocLabel('fmt.rendered');
            $doneL = $this->ssa->allocLabel('fmt.done');
            $out .= '  br i1 ' . $rendered . ', label %' . $dropL . ', label %' . $doneL . "\n";
            $out .= $dropL . ":\n  call void @__mir_rc_release_s(ptr " . $val . ")\n  br label %" . $doneL . "\n";
            $out .= $doneL . ":\n";
        }
        $this->lastValue = $buf; $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Runtime `sprintf`/`printf` whose format the compiler cannot translate at
     * compile time (variable format, positional `%n$`, or fewer args than
     * conversions): pack the individual arg nodes into a packed cell array and
     * drive the stdlib {@see \__mc_format} engine. `sprintf($f, ...$arr)` passes
     * the spread's array straight through. printf echoes the result.
     *
     * `@param Node[]` is LOAD-BEARING, not documentation: a bare `array` param
     * carries an UNKNOWN element, so `$args[$k]` reads the slot raw and the
     * frame epilogue releases that value under the wrong representation —
     * libmalloc aborts with "pointer being freed was not allocated" the moment
     * a program calls sprintf() with a non-literal format. Every other bi* entry
     * point already annotates this; this one did not.
     *
     * @param Node[] $args
     */
    private function biFormatRuntime(array $args, bool $toStdout): string
    {
        if ($args[0]->kind === Node::KIND_SPREAD) {
            // The format is the first unpacked value. Shift a fresh cell pack so
            // the caller's array is untouched and each spread runs only once.
            $out = $this->emitArgPack($args, true);
            $pack = $this->lastValue;
            $len = $this->ssa->allocReg();
            $empty = $this->ssa->allocReg();
            $drop = $this->ssa->allocReg();
            $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $pack . ")\n";
            $out .= '  ' . $empty . ' = icmp eq i64 ' . $len . ", 0\n";
            $out .= '  ' . $drop . ' = select i1 ' . $empty . ', ptr ' . $pack . ", ptr null\n";
            $out .= '  call void @__mir_array_release_cell(ptr ' . $drop . ")\n";
            $fn = $toStdout ? 'printf' : 'sprintf';
            $out .= $this->emitThrowIf($empty, 'ArgumentCountError', $fn . '() expects at least 1 argument, 0 given', $fn);

            $cell = $this->ssa->allocReg();
            $out .= '  ' . $cell . ' = call i64 @__mir_array_shift_cell(ptr ' . $pack . ")\n";
            $out .= $this->coerceCellToStr($cell);
            $out .= $this->rcReleaseReg($cell, 'cell');
            $fmtI = $this->ssa->allocReg();
            $arrI = $this->ssa->allocReg();
            $out .= '  ' . $fmtI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $out .= '  ' . $arrI . ' = ptrtoint ptr ' . $pack . " to i64\n";
            $out = $this->formatCallAndFinish($out, $fmtI, $arrI, $toStdout, true);
            return $out . $this->rcReleaseReg($fmtI, 'str');
        }
        // Spread `...$arr`: the array IS the argument list — hand it over as-is.
        if (\count($args) === 2 && $args[1]->kind === Node::KIND_SPREAD) {
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToStr($args[0]);
            $fmtI = $this->ssa->allocReg();
            $out .= '  ' . $fmtI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $out .= $this->emitSpreadOperand($args[1]->operand);
            $arrI = $this->ssa->allocReg();
            $out .= '  ' . $arrI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            return $this->formatCallAndFinish($out, $fmtI, $arrI, $toStdout, false);
        }
        $hdr = \Compile\MemoryAbi::ARRAY_HEADER_SIZE;
        $esz = \Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE;
        $count = \count($args) - 1;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToStr($args[0]);
        $fmtI = $this->ssa->allocReg();
        $out .= '  ' . $fmtI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        $hasSpread = false;
        for ($k = 1; $k <= $count; $k = $k + 1) {
            if ($args[$k]->kind === Node::KIND_SPREAD) { $hasSpread = true; }
        }
        if ($hasSpread) {
            // Fixed args AND a spread (`sprintf($f, $a, ...$b)`). Handing the
            // spread over as ONE value formatted the pack itself as "Array".
            $rest = [];
            for ($k = 1; $k <= $count; $k = $k + 1) { $rest[] = $args[$k]; }
            $out .= $this->emitArgPack($rest, true);
            $packedI = $this->ssa->allocReg();
            $out .= '  ' . $packedI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            return $this->formatCallAndFinish($out, $fmtI, $packedI, $toStdout, true);
        }
        // Pack args[1..] into a packed CELL array (mirrors emitArrayLitDirect).
        $arr = $this->ssa->allocReg();
        $out .= '  ' . $arr . ' = call ptr @__mir_array_alloc(i64 ' . (string)$count . ")\n";
        for ($k = 1; $k <= $count; $k = $k + 1) {
            $el = $args[$k];
            $out .= $this->emitNode($el);
            if ($el->type->kind === Type::KIND_OBJ || $el->type->kind === Type::KIND_CLOSURE) {
                // The formatter lives in the stdlib object, which knows no user
                // class: convert HERE, where __toString resolves (or php's Error
                // for an object without one). The fresh string moves into the pack.
                $out .= $this->coerceToStr($el);
                $out .= $this->boxToCell(Type::string_());
            } else {
                $out .= $this->retainCellPayload($el);
                $out .= $this->boxToCell($el->type);
            }
            $val = $this->lastValue;
            $off = $hdr + ($k - 1) * $esz;
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 ' . (string)$off . "\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $p . "\n";
        }
        $out .= '  store i64 ' . (string)$count . ', ptr ' . $arr . "\n";
        $ni = $this->ssa->allocReg();
        $out .= '  ' . $ni . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 '
              . (string)\Compile\MemoryAbi::ARRAY_NEXT_INT_OFFSET . "\n";
        $out .= '  store i64 ' . (string)$count . ', ptr ' . $ni . "\n";
        $arrI = $this->ssa->allocReg();
        $out .= '  ' . $arrI . ' = ptrtoint ptr ' . $arr . " to i64\n";
        return $this->formatCallAndFinish($out, $fmtI, $arrI, $toStdout, true);
    }

    /**
     * The argument list of a variadic builtin called with a spread among its
     * arguments, built like the literal `[$a, ...$b]`: each fixed arg boxed and
     * appended in order (its payload co-owned), each spread merged with php's
     * key rules. Leaves the fresh cell array's pointer in lastValue; the caller
     * releases it with `__mir_array_release_cell`. `$objToStr` converts an object
     * arg HERE, where its `__toString` resolves (the stdlib formatter knows no
     * user class).
     *
     * @param Node[] $args
     */
    private function emitArgPack(array $args, bool $objToStr): string
    {
        $slot = $this->ssa->allocReg();
        $out = '  ' . $slot . " = alloca ptr\n";
        $init = $this->ssa->allocReg();
        $out .= '  ' . $init . ' = call ptr @__mir_array_alloc(i64 ' . (string)\count($args) . ")\n";
        $out .= '  store ptr ' . $init . ', ptr ' . $slot . "\n";
        // Described as a CELL buffer before any merge, so `__mir_array_spread_into`
        // boxes a raw source's words by that source's own hint.
        $cellHint = $this->elementHintCodeForType(Type::cell());
        if ($cellHint !== null) { $out .= $this->emitElemHintStamp($init, $cellHint); }
        foreach ($args as $el) {
            if ($el->kind === Node::KIND_SPREAD) {
                $out .= $this->emitArraySpreadUnified($slot, $this->asSpreadNode($el), true);
                continue;
            }
            $out .= $this->emitNode($el);
            if ($objToStr && ($el->type->kind === Type::KIND_OBJ || $el->type->kind === Type::KIND_CLOSURE)) {
                $out .= $this->coerceToStr($el);
                $out .= $this->boxToCell(Type::string_());
            } else {
                $out .= $this->retainCellPayload($el);
                $out .= $this->boxToCell($el->type);
            }
            $val = $this->lastValue;
            $cur = $this->ssa->allocReg();
            $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
            $next = $this->ssa->allocReg();
            $out .= '  ' . $next . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $val . ")\n";
            $out .= '  store ptr ' . $next . ', ptr ' . $slot . "\n";
        }
        $packed = $this->ssa->allocReg();
        $out .= '  ' . $packed . ' = load ptr, ptr ' . $slot . "\n";
        $this->lastValue = $packed;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** Emit the `__mc_format` call + printf/return tail shared by biFormatRuntime. */
    private function formatCallAndFinish(string $out, string $fmtI, string $arrI, bool $toStdout, bool $releaseArr): string
    {
        if (!isset($this->definedFns[$this->mangle('__mc_format')])) {
            $this->libcExtra['manticore___mc_format'] = 'declare i64 @manticore___mc_format(i64, i64)';
        }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = call i64 @manticore___mc_format(i64 ' . $fmtI . ', i64 ' . $arrI . ")\n";
        if ($releaseArr) {
            // The packed temp co-owned each boxed arg (retainCellPayload); dropping
            // it releases them, balancing the retain.
            $ap = $this->ssa->allocReg();
            $out .= '  ' . $ap . ' = inttoptr i64 ' . $arrI . " to ptr\n";
            $out .= '  call void @__mir_array_release_cell(ptr ' . $ap . ")\n";
        }
        if ($toStdout) {
            $rp = $this->ssa->allocReg();
            $out .= '  ' . $rp . ' = inttoptr i64 ' . $res . " to ptr\n";
            // Length read BEFORE the release — the result is the byte count, and
            // after the release the header it lives in may already be pooled.
            $len = $this->ssa->allocReg();
            $out .= '  ' . $len . ' = call i64 @__mir_strlen(ptr ' . $rp . ")\n";
            $out .= $this->emitOutStr($rp);
            $out .= $this->rcReleaseReg($res, 'str');
            $this->lastValue = $len; $this->lastValueType = 'i64';
            return $out;
        }
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = inttoptr i64 ' . $res . " to ptr\n";
        $this->lastValue = $rp; $this->lastValueType = 'ptr';
        return $out;
    }

    /** `gc_collect_cycles()` → run the Bacon-Rajan collector, return freed count. */
    private function biGcCollect(): string
    {
        $this->rt->needsRc = true;
        $reg = $this->ssa->allocReg();
        // ⚠ A LIBRARY carries no collector. Its class tables (child walkers, the
        // acyclic set) know only the library's own classes, and the shared hooks
        // in `__mir_rc_release` resolve to whichever copy keeps a symbol after
        // inlining — the stdlib's `add_root` without its `unroot` buffered every
        // Fiber of a program that never collects and never freed one. A library
        // call reaches the program's collector through a weak hook instead.
        if ($this->emitLibrary) {
            return $this->finishI64('  ' . $reg . " = call i64 @__mc_gc_collect_weak()\n", $reg);
        }
        $this->rt->needsCc = true;
        $out = '  ' . $reg . " = call i64 @__manticore_cc_collect_cycles()\n";
        return $this->finishI64($out, $reg);
    }

    /** `gc_disable()` / `gc_enable()` → flip the flag that gates AUTOMATIC collection. */
    private function biGcSwitch(int $off): string
    {
        $this->rt->needsGcFlag = true;
        $this->rt->needsRc = true;
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return '  store i64 ' . (string)$off . ", ptr @__manticore_cc_gcoff\n";
    }

    /** `gc_enabled()` → whether automatic collection is on. */
    private function biGcEnabled(): string
    {
        $this->rt->needsGcFlag = true;
        $this->rt->needsRc = true;
        $off = $this->ssa->allocReg();
        $reg = $this->ssa->allocReg();
        $out = '  ' . $off . " = load i64, ptr @__manticore_cc_gcoff\n";
        $out .= '  ' . $reg . ' = xor i64 ' . $off . ", 1\n";
        return $this->finishI64($out, $reg);
    }

    /** `__mc_gc_roots()` → the cycle collector's buffered candidate count (gc_status()['roots']). */
    private function biGcRoots(): string
    {
        $this->rt->needsGcFlag = true;
        $this->rt->needsRc = true;
        $y = $this->ssa->allocReg();
        $o = $this->ssa->allocReg();
        $reg = $this->ssa->allocReg();
        $out = '  ' . $y . " = load i64, ptr @__manticore_cc_count\n";
        $out .= '  ' . $o . " = load i64, ptr @__manticore_cc_ocount\n";
        $out .= '  ' . $reg . ' = add i64 ' . $y . ', ' . $o . "\n";
        return $this->finishI64($out, $reg);
    }

    /** Set the i64 result + return the accumulated IR. */
    private function finishI64(string $out, string $reg): string
    {
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args  exit/die — libc exit(code); 0 when no arg. */
    private function biExit(array $args): string
    {
        $this->libcExtra['exit'] = 'declare void @exit(i32) noreturn';
        $code = '0';
        $out = '';
        if (\count($args) >= 1) {
            $out .= $this->emitNode($args[0]);
            // A string arg (`exit("msg")`) prints then exits 0; the
            // compiler only ever passes an int status, so coerce to i64.
            if ($args[0]->type->kind === Type::KIND_INT
                || $args[0]->type->kind === Type::KIND_BOOL) {
                $out .= $this->coerceToI64();
                $code = $this->ssa->allocReg();
                $out .= '  ' . $code . ' = trunc i64 ' . $this->lastValue . " to i32\n";
            }
        }
        $out .= '  call void @exit(i32 ' . $code . ")\n";
        // exit is noreturn; leave a dummy value for any dead fall-through.
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args  error_log($msg) — write "$msg\n" to stderr (fd 2). */
    private function biErrorLog(array $args): string
    {
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $this->libcExtra['write']  = 'declare i64 @write(i32, ptr, i64)';
        // fd 2 bypasses stdout's stdio buffer, so drain it first or a diagnostic
        // overtakes the output it is about. Only matters since `echo` became
        // buffered — it used to write(1, …) unbuffered and self-order.
        $out = $this->emitOutFlush();
        $out .= $this->emitPtrArg($args[0]);
        $msg = $this->lastValue;
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @strlen(ptr ' . $msg . ")\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = call i64 @write(i32 2, ptr ' . $msg . ', i64 ' . $len . ")\n";
        $nl = $this->ssa->allocReg();
        $out .= '  ' . $nl . " = alloca i8\n";
        $out .= '  store i8 10, ptr ' . $nl . "\n";
        $w2 = $this->ssa->allocReg();
        $out .= '  ' . $w2 . ' = call i64 @write(i32 2, ptr ' . $nl . ", i64 1)\n";
        $out .= $this->freeStrTemp($args[0], $msg);
        // PHP error_log returns true.
        $this->lastValue = '1';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_refl_of($o)` — the object's reflection metadata block as a raw
     * address, or 0 when the class has none (no reflection reaches it, or it is
     * a `#[Struct]` with no header at all).
     *
     * Object → descriptor (header slot 0) → rmeta (descriptor offset 16). The
     * same double indirection as {@see EmitLlvm::emitLoadClassId}, one field
     * further along. Internal: the surface is `prelude/reflection.php`.
     *
     * @param Node[] $args
     */
    private function biMcReflOf(array $args): string
    {
        $out = $this->emitPtrArg($args[0], true);
        $objp = $this->lastValue;
        $descI = $this->ssa->allocReg();
        $out .= '  ' . $descI . ' = load i64, ptr ' . $objp . "\n";
        $descP = $this->ssa->allocReg();
        $out .= '  ' . $descP . ' = inttoptr i64 ' . $descI . " to ptr\n";
        $mp = $this->ssa->allocReg();
        $out .= '  ' . $mp . ' = getelementptr i8, ptr ' . $descP
              . ', i64 ' . (string)\Compile\MemoryAbi::DESCRIPTOR_RMETA_OFFSET . "\n";
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = load ptr, ptr ' . $mp . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = ptrtoint ptr ' . $m . " to i64\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_cap()` — the index table's slot count, after forcing it built.
     *
     * With {@see biMcReflSlot}, this is how the prelude ENUMERATES the class
     * table (get_declared_classes and friends). Iterating the index rather than
     * the list is deliberate: the table is a flat array, so a walk is
     * cache-friendly and needs no node-chasing builtins. Empty slots read 0 and
     * are skipped.
     *
     * @param Node[] $args
     */
    private function biMcReflCap(array $args): string
    {
        $out = "  call ptr @__mc_refl_index()\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . " = load i64, ptr @__mc_refl_idx_cap\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_slot($i)` — the rmeta handle in index slot `$i`, or 0 if empty.
     *
     * No bounds check: the only caller is the prelude's own `0 .. cap-1` loop.
     * A null table (calloc failed) answers 0 for every slot, so enumeration
     * degrades to "no classes" rather than dereferencing null.
     *
     * @param Node[] $args
     */
    private function biMcReflSlot(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $i = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'sl.ok.' . $lbl;
        $noL = 'sl.no.' . $lbl;
        $endL = 'sl.end.' . $lbl;
        $tab = $this->ssa->allocReg();
        $out .= '  ' . $tab . " = load ptr, ptr @__mc_refl_idx\n";
        $tz = $this->ssa->allocReg();
        $out .= '  ' . $tz . ' = icmp eq ptr ' . $tab . ", null\n";
        $out .= '  br i1 ' . $tz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $noL . ":\n  br label %" . $endL . "\n";
        $out .= $okL . ":\n";
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = getelementptr ptr, ptr ' . $tab . ', i64 ' . $i . "\n";
        $sv = $this->ssa->allocReg();
        $out .= '  ' . $sv . ' = load ptr, ptr ' . $sp . "\n";
        $si = $this->ssa->allocReg();
        $out .= '  ' . $si . ' = ptrtoint ptr ' . $sv . " to i64\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ 0, %' . $noL . ' ], [ ' . $si . ', %' . $okL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_refl_find($name)` — an rmeta handle by class name, or 0.
     *
     * This is the one lookup a compile-time fold cannot do: the name is a
     * runtime string. It walks the registry the `@llvm.global_ctors` entries
     * built, which is what makes reflection work ACROSS separately-linked
     * objects — user.o and stdlib.o each register their own classes into the
     * same list, with no central table for anyone to forget to update.
     *
     * The arg is a `string`-typed value; its bytes are NUL-terminated, so strcmp
     * reads them directly. `coerceToPtr` is what makes the operand a `ptr`
     * whether it arrived as a runtime i64 or as a literal — a string CONSTANT is
     * already a `getelementptr` constexpr of type ptr, so an unconditional
     * `inttoptr i64` would be a type mismatch clang rejects.
     *
     * @param Node[] $args
     */
    private function biMcReflFind(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToNamePtr($args[0]);
        $sp = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_find(ptr ' . $sp . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_fn_find($name)` — a free function's metadata-row address (as an
     * int) by name, or 0. The function-registry twin of {@see biMcReflFind}
     * (Ф5, ReflectionFunction).
     *
     * @param Node[] $args
     */
    private function biMcReflFnFind(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToNamePtr($args[0]);
        $sp = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_fn_find(ptr ' . $sp . ")\n";
        return $this->finishI64($out, $reg);
    }

    /** @return array{0: string, 1: string} IR, then the register: the slot count in env `$env`'s shape bits */
    private function closureSlotsIr(string $env): array
    {
        $mp = $this->ssa->allocReg();
        $out = '  ' . $mp . ' = getelementptr i8, ptr ' . $env . ', i64 ' . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
        $mw = $this->ssa->allocReg();
        $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $mw . ', ' . (string)(\Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT + 1) . "\n";
        $n = $this->ssa->allocReg();
        $out .= '  ' . $n . ' = and i64 ' . $sh . ", 32767\n";
        return [$out, $n];
    }

    /** `__mc_clo_view($closure)`: the env's view literal ({@see closureViewWord}), `''` when it has none.
     *  @param Node[] $args */
    private function biMcCloView(array $args): string
    {
        $out = $this->emitPtrArg($args[0], true);
        $env = $this->lastValue;
        [$ir, $slots] = $this->closureSlotsIr($env);
        $out .= $ir;
        $at = $this->ssa->allocReg();
        $out .= '  ' . $at . ' = add i64 ' . $slots . ", 1\n";
        $vp = $this->ssa->allocReg();
        $out .= '  ' . $vp . ' = getelementptr i64, ptr ' . $env . ', i64 ' . $at . "\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $vp . "\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = icmp eq i64 ' . $w . ", 0\n";
        $vs = $this->ssa->allocReg();
        $out .= '  ' . $vs . ' = inttoptr i64 ' . $w . " to ptr\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $z . ', ptr ' . $this->strLitId($this->pool->intern('')) . ', ptr ' . $vs . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_refl_clo_find($closure)` — the metadata-row address (as an int) of a
     * closure literal, keyed by the code pointer at env slot 0, or 0.
     *
     * @param Node[] $args
     */
    private function biMcReflCloFind(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToNamePtr($args[0]);
        $env = $this->lastValue;
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = load i64, ptr ' . $env . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_clo_find(i64 ' . $fp . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_clo_this($closure)` — the `$this` a closure env carries (shape bit 0
     * of the env's magic word, object at slot 1), as a counted object cell, or the
     * null cell for an unbound / static closure.
     *
     * @param Node[] $args
     */
    private function biMcReflCloThis(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToNamePtr($args[0]);
        $env = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $nullV = $this->ssa->allocReg();
        $out .= '  ' . $nullV . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $nullV . ', ptr ' . $res . "\n";
        $mp = $this->ssa->allocReg();
        $out .= '  ' . $mp . ' = getelementptr inbounds i8, ptr ' . $env . ', i64 ' . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
        $mw = $this->ssa->allocReg();
        $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $mw . ', ' . (string)\Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT . "\n";
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i64 ' . $sh . ", 1\n";
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = getelementptr inbounds i64, ptr ' . $env . ", i64 1\n";
        $sv = $this->ssa->allocReg();
        $out .= '  ' . $sv . ' = load i64, ptr ' . $sp . "\n";
        $has = $this->ssa->allocReg();
        $out .= '  ' . $has . ' = icmp ne i64 ' . $bit . ", 0\n";
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $sv . ", 0\n";
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = and i1 ' . $has . ', ' . $nz . "\n";
        $yes = $this->ssa->allocLabel('cth.yes');
        $done = $this->ssa->allocLabel('cth.done');
        $out .= '  br i1 ' . $ok . ', label %' . $yes . ', label %' . $done . "\n";
        $out .= $yes . ":\n";
        $op = $this->ssa->allocReg();
        $out .= '  ' . $op . ' = inttoptr i64 ' . $sv . " to ptr\n";
        $out .= '  call void @__mir_rc_retain(ptr ' . $op . ")\n";
        $bo = $this->ssa->allocReg();
        $out .= '  ' . $bo . ' = call i64 @__manticore_box_object(ptr ' . $op . ")\n";
        $out .= '  store i64 ' . $bo . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $done . "\n";
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->rt->needsRc = true;
        $out = $this->finishI64($out, $r);
        $this->markCellOpaque($this->lastValue);
        return $out;
    }

    /**
     * `__mc_refl_clo_cap($closure, $kind, $i)` — the `$i`-th captured value of a
     * closure env as a counted cell, boxed by the capture-table `$kind`
     * ({@see \Compile\MemoryAbi::RMETA_CAP_INT} …): the env keeps each capture in
     * the representation of its static type, so the reader needs the kind the
     * metadata row recorded. The null cell for an unsupported (by-ref) capture.
     *
     * @param Node[] $args
     */
    private function biMcReflCloCap(array $args): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToPtr();
        $env = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $kind = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceToI64();
        $idx = $this->lastValue;
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . ' = add i64 ' . $idx . ", 1\n";
        $gp = $this->ssa->allocReg();
        $out .= '  ' . $gp . ' = getelementptr inbounds i64, ptr ' . $env . ', i64 ' . $slot . "\n";
        $raw = $this->ssa->allocReg();
        $out .= '  ' . $raw . ' = load i64, ptr ' . $gp . "\n";
        $isRef = $this->ssa->allocReg();
        $out .= '  ' . $isRef . ' = icmp sgt i64 ' . $kind . ", 8\n";
        $slotP = $this->ssa->allocReg();
        $out .= '  ' . $slotP . ' = inttoptr i64 ' . $raw . " to ptr\n";
        $from = $this->ssa->allocReg();
        $out .= '  ' . $from . ' = select i1 ' . $isRef . ', ptr ' . $slotP . ', ptr ' . $gp . "\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $from . "\n";
        $base = $this->ssa->allocReg();
        $out .= '  ' . $base . ' = select i1 ' . $isRef . ', i64 8, i64 0' . "\n";
        $plain = $this->ssa->allocReg();
        $out .= '  ' . $plain . ' = sub i64 ' . $kind . ', ' . $base . "\n";
        $kind = $plain;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $nullV = $this->ssa->allocReg();
        $out .= '  ' . $nullV . " = call i64 @__manticore_box_null()\n";
        $out .= '  store i64 ' . $nullV . ', ptr ' . $res . "\n";
        $done = $this->ssa->allocLabel('ccap.done');
        $labels = [];
        $sw = '  switch i64 ' . $kind . ', label %' . $done . " [\n";
        foreach ([1, 2, 3, 4, 5, 6, 7] as $k) {
            $labels[$k] = $this->ssa->allocLabel('ccap.k' . (string)$k);
            $sw .= '    i64 ' . (string)$k . ', label %' . $labels[$k] . "\n";
        }
        $out .= $sw . "  ]\n";
        foreach ($labels as $k => $lbl) {
            $out .= $lbl . ":\n";
            $b = $this->ssa->allocReg();
            if ($k === 1) {
                $out .= '  ' . $b . ' = call i64 @__manticore_box_int(i64 ' . $w . ")\n";
            } elseif ($k === 2) {
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = bitcast i64 ' . $w . " to double\n";
                $out .= '  ' . $b . ' = call i64 @__manticore_box_float(double ' . $d . ")\n";
            } elseif ($k === 3) {
                $out .= '  ' . $b . ' = call i64 @__manticore_box_bool(i64 ' . $w . ")\n";
            } elseif ($k === 7) {
                $b = $w;
            } else {
                $p = $this->ssa->allocReg();
                $out .= '  ' . $p . ' = inttoptr i64 ' . $w . " to ptr\n";
                $fn = $k === 4 ? '__manticore_box_ptr' : ($k === 5 ? '__manticore_box_array' : '__manticore_box_object');
                $out .= '  ' . $b . ' = call i64 @' . $fn . '(ptr ' . $p . ")\n";
            }
            if ($k >= 4) { $out .= '  call void @__mir_cell_retain(i64 ' . $b . ")\n"; }
            $out .= '  store i64 ' . $b . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $done . "\n";
        }
        $out .= $done . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $out = $this->finishI64($out, $r);
        $this->markCellOpaque($this->lastValue);
        return $out;
    }

    /**
     * The value just emitted for a name argument, as a raw string pointer. A
     * property a reference retyped to a CELL (`ReflectionMethod::$name`, see
     * InferScans::scanRefCellProps) arrives boxed: `coerceToPtr` alone handed
     * the TAGGED word to strcmp.
     */
    private function coerceToNamePtr(Node $arg): string
    {
        if ($arg->type->kind !== Type::KIND_CELL && $arg->type->kind !== Type::KIND_UNKNOWN) {
            return $this->coerceToPtr();
        }
        $out = $this->coerceToI64();
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = and i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $m . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_refl_member($h, $name, $wantMethods)` — a member's flags + 1, or 0
     * when absent. The `+1` keeps one i64 answering both "present?" and "what?"
     * (a public non-static member's flags are 0).
     *
     * @param Node[] $args
     */
    private function biMcReflMember(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToNamePtr($args[1]);
        $np = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $w = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_member(i64 ' . $h
              . ', ptr ' . $np . ', i64 ' . $w . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_flags($h)` — the class flags word (final/abstract/…), 0 for a
     * null handle.
     *
     * @param Node[] $args
     */
    private function biMcReflFlags(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'rf.ok.' . $lbl;
        $noL = 'rf.no.' . $lbl;
        $endL = 'rf.end.' . $lbl;
        $hz = $this->ssa->allocReg();
        $out .= '  ' . $hz . ' = icmp eq i64 ' . $h . ", 0\n";
        $out .= '  br i1 ' . $hz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr i8, ptr ' . $hp . ', i64 '
              . (string)\Compile\MemoryAbi::RMETA_FLAGS_OFFSET . "\n";
        $fv = $this->ssa->allocReg();
        $out .= '  ' . $fv . ' = load i64, ptr ' . $fp . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $fv . ', %' . $okL . ' ], [ 0, %' . $noL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_refl_mrow($h, $name)` — a method row's address (as an int), or 0.
     * The prelude caches it, then reads nparams / params / arity off it via
     * {@see emitReflFieldI64}. Ф2d (ReflectionParameter).
     *
     * @param Node[] $args
     */
    private function biMcReflMrow(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToNamePtr($args[1]);
        $np = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_mrow(i64 ' . $h . ', ptr ' . $np . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_prow($h, $name)` — a property row's address (as an int), or 0.
     * The prelude's ReflectionProperty caches it, then reads the type + accessor
     * pointers off the extra struct at its `params` slot. Property-table twin of
     * {@see biMcReflMrow}.
     *
     * @param Node[] $args
     */
    private function biMcReflProw(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToNamePtr($args[1]);
        $np = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_prow(i64 ' . $h . ', ptr ' . $np . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_call1($fn, $obj)` — call a synthesized property GETTER
     * indirectly: `(i64 recv) -> i64 cell`. `$obj` is the receiver (untagged by
     * the getter's typed `$t`; ignored for a static property). 0 fn ⇒ 0 (the
     * prelude checks and throws first). Returns the boxed value cell.
     *
     * @param Node[] $args
     */
    private function biMcReflCall1(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $fn = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $recv = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'c1.ok.' . $lbl;
        $noL = 'c1.no.' . $lbl;
        $endL = 'c1.end.' . $lbl;
        $fz = $this->ssa->allocReg();
        $out .= '  ' . $fz . ' = icmp eq i64 ' . $fn . ", 0\n";
        $out .= '  br i1 ' . $fz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fn . " to ptr\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = call i64 ' . $fp . '(i64 ' . $recv . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n  br label %" . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $cv . ', %' . $okL . ' ], [ 0, %' . $noL . " ]\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_call0($fn)` — call a synthesized nullary factory indirectly:
     * `() -> i64 cell`. The attribute args / newInstance factories. 0 fn ⇒ 0.
     *
     * @param Node[] $args
     */
    private function biMcReflCall0(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $fn = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'c0.ok.' . $lbl;
        $noL = 'c0.no.' . $lbl;
        $endL = 'c0.end.' . $lbl;
        $fz = $this->ssa->allocReg();
        $out .= '  ' . $fz . ' = icmp eq i64 ' . $fn . ", 0\n";
        $out .= '  br i1 ' . $fz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fn . " to ptr\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = call i64 ' . $fp . "()\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n  br label %" . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $cv . ', %' . $okL . ' ], [ 0, %' . $noL . " ]\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_prop_set($fn, $obj, $val)` — call a synthesized property SETTER
     * indirectly: `(i64 recv, i64 val cell) -> void`. No-op when fn is 0.
     *
     * @param Node[] $args
     */
    private function biMcReflPropSet(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $fn = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $recv = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceToI64();
        $val = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'ps.ok.' . $lbl;
        $endL = 'ps.end.' . $lbl;
        $fz = $this->ssa->allocReg();
        $out .= '  ' . $fz . ' = icmp eq i64 ' . $fn . ", 0\n";
        $out .= '  br i1 ' . $fz . ', label %' . $endL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fn . " to ptr\n";
        $out .= '  call void ' . $fp . '(i64 ' . $recv . ', i64 ' . $val . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        // A void builtin still yields a value slot; 0 is never read.
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . " = add i64 0, 0\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * Load an i64 field (or a ptr field, ptrtoint'd) at `$off` from a row/rmeta
     * handle in `$args[0]`; 0 when the handle is null. The reader half of the
     * `__mc_refl_row_*` builtins.
     *
     * @param Node[] $args
     */
    /**
     * `__mc_refl_row_at($base, $i)` — the address of row `i` of a method/property/constant table.
     * @param Node[] $args
     */
    private function biMcReflRowAt(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $base = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $off = $this->ssa->allocReg();
        $out .= '  ' . $off . ' = mul i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::RMETA_ROW_SIZE . "\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = add i64 ' . $base . ', ' . $off . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * @param Node[] $args
     */
    private function emitReflFieldI64(array $args, int $off, bool $isPtr): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'rfl.ok.' . $lbl;
        $noL = 'rfl.no.' . $lbl;
        $endL = 'rfl.end.' . $lbl;
        $hz = $this->ssa->allocReg();
        $out .= '  ' . $hz . ' = icmp eq i64 ' . $h . ", 0\n";
        $out .= '  br i1 ' . $hz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr i8, ptr ' . $hp . ', i64 ' . (string)$off . "\n";
        $fv = $this->ssa->allocReg();
        if ($isPtr) {
            $pv = $this->ssa->allocReg();
            $out .= '  ' . $pv . ' = load ptr, ptr ' . $fp . "\n";
            $out .= '  ' . $fv . ' = ptrtoint ptr ' . $pv . " to i64\n";
        } else {
            $out .= '  ' . $fv . ' = load i64, ptr ' . $fp . "\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n  br label %" . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $fv . ', %' . $okL . ' ], [ 0, %' . $noL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Read a parameter entry's field at `$off`: `params_ptr + i*PARAM_SIZE + off`.
     * `$args[0]` is the params-table base (from `__mc_refl_row_params`), `$args[1]`
     * the index. Bounds are the caller's (the prelude's `0..nparams-1` loop). A
     * ptr field (name / type) is returned as an int the caller reads as a string.
     *
     * @param Node[] $args
     */
    private function emitReflParamField(array $args, int $off, bool $isPtr, ?int $stride = null): string
    {
        $stride = $stride ?? \Compile\MemoryAbi::RMETA_PARAM_SIZE;
        $out = $this->emitNode($args[0]);
        $base = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $idx = $this->lastValue;
        $bp = $this->ssa->allocReg();
        $out .= '  ' . $bp . ' = inttoptr i64 ' . $base . " to ptr\n";
        $eoff = $this->ssa->allocReg();
        $out .= '  ' . $eoff . ' = mul i64 ' . $idx . ', '
              . (string)$stride . "\n";
        $ep = $this->ssa->allocReg();
        $out .= '  ' . $ep . ' = getelementptr i8, ptr ' . $bp . ', i64 ' . $eoff . "\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr i8, ptr ' . $ep . ', i64 ' . (string)$off . "\n";
        $reg = $this->ssa->allocReg();
        if ($isPtr) {
            $pv = $this->ssa->allocReg();
            $out .= '  ' . $pv . ' = load ptr, ptr ' . $fp . "\n";
            $out .= '  ' . $reg . ' = ptrtoint ptr ' . $pv . " to i64\n";
        } else {
            $out .= '  ' . $reg . ' = load i64, ptr ' . $fp . "\n";
        }
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_tramp($h, $name)` — a method's invoke-trampoline pointer (as an
     * int), or 0 when absent / not invokable. The prelude's ReflectionMethod
     * feeds this to {@see biMcReflInvoke}.
     *
     * @param Node[] $args
     */
    private function biMcReflTramp(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToNamePtr($args[1]);
        $np = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mc_refl_tramp(i64 ' . $h . ', ptr ' . $np . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_ctor($h)` — the class's constructor-trampoline pointer (as an
     * int), or 0 when the class is abstract / has no synthesized ctor trampoline.
     * `newInstance()` calls it via {@see biMcReflInvoke} with a null receiver.
     * A dedicated rmeta slot ({@see \Compile\MemoryAbi::RMETA_CTOR_TRAMP_OFFSET})
     * because a class with no user `__construct` still constructs.
     *
     * @param Node[] $args
     */
    private function biMcReflCtor(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'rc.ok.' . $lbl;
        $noL = 'rc.no.' . $lbl;
        $endL = 'rc.end.' . $lbl;
        $hz = $this->ssa->allocReg();
        $out .= '  ' . $hz . ' = icmp eq i64 ' . $h . ", 0\n";
        $out .= '  br i1 ' . $hz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $cp = $this->ssa->allocReg();
        $out .= '  ' . $cp . ' = getelementptr i8, ptr ' . $hp . ', i64 '
              . (string)\Compile\MemoryAbi::RMETA_CTOR_TRAMP_OFFSET . "\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = load ptr, ptr ' . $cp . "\n";
        $ci = $this->ssa->allocReg();
        $out .= '  ' . $ci . ' = ptrtoint ptr ' . $cv . " to i64\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $ci . ', %' . $okL . ' ], [ 0, %' . $noL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_refl_invoke($tramp, $recv, $args)` — call a synthesized trampoline
     * indirectly: `(i64 recv, ptr args) -> i64 cell`. The trampoline untags the
     * receiver itself (its `$t` is a typed object), so `$recv` passes through as
     * the prelude holds it (0 for a static method / constructor). `$args` is the
     * boxed `mixed[]` argument array. Returns the boxed result cell.
     *
     * @param Node[] $args
     */
    private function biMcReflInvoke(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $tramp = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $recv = $this->lastValue;
        $out .= $this->emitNode($args[2]);
        $out .= $this->coerceToNamePtr($args[2]);
        $ap = $this->lastValue;
        $argsI = $this->ssa->allocReg();
        $out .= '  ' . $argsI . ' = ptrtoint ptr ' . $ap . " to i64\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $tramp . " to ptr\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 ' . $fp . '(i64 ' . $recv . ', i64 ' . $argsI . ")\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * `__mc_refl_parent($h)` — the parent's rmeta handle, or 0 at the root.
     *
     * Resolved through the NAME (`find(parent_name)`), not the id: the registry
     * is name-keyed, and the parent's block may live in another object file
     * where a direct pointer would need a relocation the emitter cannot form.
     *
     * @param Node[] $args
     */
    private function biMcReflParent(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'rp.ok.' . $lbl;
        $noL = 'rp.no.' . $lbl;
        $endL = 'rp.end.' . $lbl;
        $hz = $this->ssa->allocReg();
        $out .= '  ' . $hz . ' = icmp eq i64 ' . $h . ", 0\n";
        $out .= '  br i1 ' . $hz . ', label %' . $noL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $pnp = $this->ssa->allocReg();
        $out .= '  ' . $pnp . ' = getelementptr i8, ptr ' . $hp . ', i64 '
              . (string)\Compile\MemoryAbi::RMETA_PARENT_NAME_OFFSET . "\n";
        $pn = $this->ssa->allocReg();
        $out .= '  ' . $pn . ' = load ptr, ptr ' . $pnp . "\n";
        $pz = $this->ssa->allocReg();
        $out .= '  ' . $pz . ' = icmp eq ptr ' . $pn . ", null\n";
        $findL = 'rp.find.' . $lbl;
        $out .= '  br i1 ' . $pz . ', label %' . $noL . ', label %' . $findL . "\n";
        $out .= $findL . ":\n";
        $fr = $this->ssa->allocReg();
        $out .= '  ' . $fr . ' = call i64 @__mc_refl_find(ptr ' . $pn . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $fr . ', %' . $findL . ' ], [ 0, %' . $noL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_refl_name($h)` — the class name out of an rmeta handle.
     *
     * The stored pointer is an immortal (`rc -1`) headered string literal, so it
     * is returned as-is: no copy, no retain, and nothing can free it under the
     * caller. A 0 handle yields an empty string rather than faulting — callers
     * come from PHP, where a wild read would be unexplainable.
     *
     * @param Node[] $args
     */
    private function biMcReflName(array $args): string
    {
        $out = $this->emitNode($args[0]);
        $h = $this->lastValue;
        $lbl = (string)$this->ssa->allocReg();
        $lbl = \str_replace('%', '', $lbl);
        $okL = 'rn.ok.' . $lbl;
        $nullL = 'rn.null.' . $lbl;
        $endL = 'rn.end.' . $lbl;
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq i64 ' . $h . ", 0\n";
        $out .= '  br i1 ' . $isNull . ', label %' . $nullL . ', label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $np = $this->ssa->allocReg();
        $out .= '  ' . $np . ' = getelementptr i8, ptr ' . $hp
              . ', i64 ' . (string)\Compile\MemoryAbi::RMETA_NAME_OFFSET . "\n";
        $nv = $this->ssa->allocReg();
        $out .= '  ' . $nv . ' = load ptr, ptr ' . $np . "\n";
        $ni = $this->ssa->allocReg();
        $out .= '  ' . $ni . ' = ptrtoint ptr ' . $nv . " to i64\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $nullL . ":\n";
        $empty = $this->ssa->allocReg();
        $out .= '  ' . $empty . ' = ptrtoint ptr ' . $this->litStr('') . " to i64\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $ni . ', %' . $okL . ' ], [ '
              . $empty . ', %' . $nullL . " ]\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param Node[] $args  __mc_obj_addr($o) — the object ADDRESS, what the weak
     *  registry keys by and its death hook is handed. Not the php handle. */
    private function biObjAddr(array $args): string
    {
        $out = $this->emitPtrArg($args[0], true);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        return $this->finishI64($out, $reg);
    }

    /** @param Node[] $args  __mc_array_id($v) — an array's buffer address (its identity while held), 0 for anything else. */
    private function biArrayId(array $args): string
    {
        $t = $args[0]->type;
        $out = $this->emitNode($args[0]);
        if ($t->kind === Type::KIND_ARRAY) {
            $out .= $this->coerceToPtr();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            return $this->finishI64($out, $reg);
        }
        if ($t->kind !== Type::KIND_CELL) {
            return $this->finishI64($out, '0');
        }
        $out .= $this->coerceToI64();
        $c = $this->lastValue;
        $tag = $this->ssa->allocReg();
        $out .= '  ' . $tag . ' = lshr i64 ' . $c . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_SHIFT . "\n";
        $tm = $this->ssa->allocReg();
        $out .= '  ' . $tm . ' = and i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_MASK . "\n";
        $is = $this->ssa->allocReg();
        $out .= '  ' . $is . ' = icmp eq i64 ' . $tm . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_ARRAY . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = and i64 ' . $c . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = select i1 ' . $is . ', i64 ' . $p . ", i64 0\n";
        return $this->finishI64($out, $reg);
    }

    /** @param Node[] $args  spl_object_id($o) — the object pointer as a
     * stable per-object int (unique among live objects). */
    private function biSplObjectId(array $args): string
    {
        $out = $this->emitPtrArg($args[0], true);
        $p = $this->lastValue;
        $t = $args[0]->type;
        if ($t->kind === Type::KIND_CLOSURE || ($t->kind === Type::KIND_OBJ && ($t->class === 'Closure' || $this->isClosureClass($t->class ?? '')))) {
            // the env's handle, one word past its slots
            [$ir, $slots] = $this->closureSlotsIr($p);
            $hp = $this->ssa->allocReg();
            $ir .= '  ' . $hp . ' = getelementptr i64, ptr ' . $p . ', i64 ' . $slots . "\n";
            $hv = $this->ssa->allocReg();
            $ir .= '  ' . $hv . ' = load i64, ptr ' . $hp . "\n";
            return $this->finishI64($out . $ir, $hv);
        }
        // An ordinary object answers its php-style handle (header word). Anything
        // else that reaches here (an enum case singleton, a closure env, a
        // #[Struct] value) has no such word and keeps its address.
        $mp = $this->ssa->allocReg();
        $out .= '  ' . $mp . ' = getelementptr inbounds i8, ptr ' . $p . ", i64 -8\n";
        $mw = $this->ssa->allocReg();
        $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
        $isO = $this->ssa->allocReg();
        $out .= '  ' . $isO . ' = icmp eq i64 ' . $mw . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
        $oL = $this->ssa->allocLabel('oid.obj');
        $aL = $this->ssa->allocLabel('oid.addr');
        $eL = $this->ssa->allocLabel('oid.end');
        $out .= '  br i1 ' . $isO . ', label %' . $oL . ', label %' . $aL . "\n";
        $out .= $oL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = getelementptr inbounds i8, ptr ' . $p . ', i64 ' . (string)\Compile\MemoryAbi::OBJECT_HANDLE_OFFSET . "\n";
        $hv = $this->ssa->allocReg();
        $out .= '  ' . $hv . ' = load i64, ptr ' . $hp . "\n";
        $out .= '  br label %' . $eL . "\n";
        $out .= $aL . ":\n";
        $av = $this->ssa->allocReg();
        $out .= '  ' . $av . ' = ptrtoint ptr ' . $p . " to i64\n";
        $out .= '  br label %' . $eL . "\n";
        $out .= $eL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = phi i64 [ ' . $hv . ', %' . $oL . ' ], [ ' . $av . ', %' . $aL . " ]\n";
        return $this->finishI64($out, $reg);
    }

    /**
     * A receiver whose static type names no class but which DOES hold one at
     * run time: a cell / mixed / union slot, or a classless `object` hint
     * (what `ReflectionAttribute::newInstance()` and friends hand back).
     *
     * `Type::$class` is only meaningful on an OBJ type. Reading it off a
     * cell/unknown type used to go through `?? ''`, and a null `?string` field
     * does NOT read back as null natively — the raw 0 came back as a non-empty
     * string that rendered empty, so the class-known path fired for a receiver
     * that had no class at all and get_class() returned ''. Green under Zend,
     * wrong in every self-built compiler. Decide on the KIND.
     */
    private function getClassReceiverIsErased(Type $t): bool
    {
        return !($t->kind === Type::KIND_OBJ && ($t->class ?? '') !== '');
    }

    /** @param Node[] $args  get_class($o) — the operand's class name. Uses the
     * static type when there is one (matches `::class`), else dispatches on the
     * runtime class id.
     *
     * `$nullName` (get_debug_type) names the arm for a KIND_OBJ slot holding a
     * NULL pointer — a plain-ternary null arm keeps the obj type, and the class
     * id would be read off address 0. Empty (get_class) keeps the unguarded
     * load, which is what every existing caller already relies on. */
    private function biGetClass(array $args, string $nullName = ''): string
    {
        $t = $args[0]->type;
        if ($t->kind === Type::KIND_CLOSURE || ($t->kind === Type::KIND_OBJ && $this->isClosureClass($t->class ?? ''))) {
            $out = $this->emitNode($args[0]);
            $this->lastValue = $this->strLitId($this->pool->intern('Closure'));
            $this->lastValueType = 'ptr';
            return $out;
        }
        $erased = $this->getClassReceiverIsErased($t);
        $cls = $erased ? '' : ($t->class ?? '');
        // Candidate runtime classes = every class that IS-A $cls — extends AND
        // implements. selfAndDescendants only walks `parent`, so an INTERFACE
        // static type (e.g. `Throwable`, from a catch var or a `: Throwable`
        // return) had an empty set and fell to the static-name path, printing
        // the interface name instead of the concrete class. classIsA follows
        // interface implementation, so implementors are included.
        $cands = [];
        if ($cls !== '') {
            if (isset($this->classes[$cls])) { $cands[] = $cls; }
            foreach ($this->classes as $cd) {
                if ($cd->name !== $cls && $this->classIsA($cd->name, $cls)) { $cands[] = $cd->name; }
            }
        } else {
            // An ERASED receiver — a cell / mixed / `object|string` param, or a
            // bare `object` hint. `type->class` is null there, and the `?? ''`
            // used to fall straight through to the monomorphic path, which emits
            // the STATIC name as a literal: get_class() returned the EMPTY STRING
            // for every such receiver, silently. Nothing about it is unknowable at
            // run time — the object header carries the class_id — so switch over
            // every class exactly like a polymorphic receiver. Only reached where
            // the type is genuinely unknown, so the switch is not on a hot path.
            foreach ($this->classes as $cd) {
                if ($cd->isStruct) { continue; }
                $cands[] = $cd->name;
            }
        }
        // Unknown class, or a monomorphic one (no subclass) — the static type
        // is exact, so emit the name literal directly. An ERASED receiver never
        // qualifies, whatever the candidate count: its static type names no
        // class, so the literal would be the empty string.
        if (!$erased && \count($cands) <= 1) {
            $out = $this->emitNode($args[0]);
            // The one candidate, not the static name: an INTERFACE (or a class
            // the program never declares) with a single implementor is that
            // implementor at run time, and get_class() answered `I`.
            $exact = \count($cands) === 1 ? $cands[0] : $cls;
            $lit = $this->strLitId($this->pool->intern($this->displayClassName($exact)));
            if ($nullName !== '') {
                $out .= $this->coerceToI64();
                $isN = $this->ssa->allocReg();
                $out .= '  ' . $isN . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $isN . ', ptr '
                      . $this->strRef($nullName) . ', ptr ' . $lit . "\n";
                $this->lastValue = $sel;
                $this->lastValueType = 'ptr';
                return $out;
            }
            $this->lastValue = $lit;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // Polymorphic receiver: read the runtime class_id from the object
        // header and switch to the actual class name (PHP's get_class is the
        // runtime class, not the static type — matters inside an inherited
        // method on a subclass instance).
        $out = $this->emitNode($args[0]);
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca ptr\n";
        $endL = $this->ssa->allocLabel('gc.end');
        $defL = $this->ssa->allocLabel('gc.def');
        if ($args[0]->type->kind === Type::KIND_CELL) {
            // A cell carries the object POINTER in its low 48 bits behind tag 8.
            // Handing the tagged word straight to inttoptr reads the class id
            // from a wild address — the default arm then printed ''. Check the
            // tag, then unbox.
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
            $out .= $this->cellTagIr($raw);
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
            $objL = $this->ssa->allocLabel('gc.obj');
            $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $defL . "\n";
            $out .= $objL . ":\n";
            $payload = $this->ssa->allocReg();
            $out .= '  ' . $payload . ' = and i64 ' . $raw . ", 281474976710655\n";
            $objp = $this->ssa->allocReg();
            $out .= '  ' . $objp . ' = inttoptr i64 ' . $payload . " to ptr\n";
        } elseif ($args[0]->type->kind === Type::KIND_UNKNOWN) {
            // An UNKNOWN slot holds EITHER shape: a boxed object cell (an
            // element of an erased array, a `get_object_vars()` value) or a raw
            // pointer (a classless `object` hint, which lowers to UNKNOWN and
            // not to KIND_OBJ). The cell arm above cannot serve it — a raw
            // pointer's tag bits are 0, so `tag == 8` would send every raw
            // receiver to the default arm. Mask only when the tag says object;
            // the mask is the identity on a userspace address either way.
            // `Parser\Dump::shortClass(object $o)` took a tagged word here and
            // read the class id off a wild address (dump-ast SIGSEGV on any
            // non-empty array literal).
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
            $out .= $this->cellTagIr($raw);
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
            $masked = $this->ssa->allocReg();
            $out .= '  ' . $masked . ' = and i64 ' . $raw . ", 281474976710655\n";
            $pick = $this->ssa->allocReg();
            $out .= '  ' . $pick . ' = select i1 ' . $isObj . ', i64 ' . $masked
                  . ', i64 ' . $raw . "\n";
            $objp = $this->ssa->allocReg();
            $out .= '  ' . $objp . ' = inttoptr i64 ' . $pick . " to ptr\n";
        } else {
            $out .= $this->coerceToPtr();
            $objp = $this->lastValue;
        }
        if ($nullName !== '') {
            $nz = $this->ssa->allocReg();
            $out .= '  ' . $nz . ' = icmp eq ptr ' . $objp . ", null\n";
            $nullL = $this->ssa->allocLabel('gc.null');
            $liveL = $this->ssa->allocLabel('gc.live');
            $out .= '  br i1 ' . $nz . ', label %' . $nullL . ', label %' . $liveL . "\n";
            $out .= $nullL . ":\n";
            $out .= '  store ptr ' . $this->strRef($nullName) . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $liveL . ":\n";
        }
        if ($erased) {
            // A closure env carries no class id: a plain rc at -8 (no allocator
            // tag) and CLOSURE_TAG_MAGIC at -32, read only when -8 is untagged.
            $tp = $this->ssa->allocReg();
            $out .= '  ' . $tp . ' = getelementptr inbounds i8, ptr ' . $objp . ", i64 -8\n";
            $tw = $this->ssa->allocReg();
            $out .= '  ' . $tw . ' = load i64, ptr ' . $tp . "\n";
            $hi = $this->ssa->allocReg();
            $out .= '  ' . $hi . ' = lshr i64 ' . $tw . ", 48\n";
            $tagged = $this->ssa->allocReg();
            $out .= '  ' . $tagged . ' = icmp eq i64 ' . $hi . ', '
                  . (string)(\Compile\MemoryAbi::RC_TAG_MAGIC >> 48) . "\n";
            $cloChk = $this->ssa->allocLabel('gc.clochk');
            $cloL = $this->ssa->allocLabel('gc.clo');
            $clsL = $this->ssa->allocLabel('gc.cls');
            $out .= '  br i1 ' . $tagged . ', label %' . $clsL . ', label %' . $cloChk . "\n";
            $out .= $cloChk . ":\n";
            $cp = $this->ssa->allocReg();
            $out .= '  ' . $cp . ' = getelementptr inbounds i8, ptr ' . $objp . ', i64 '
                  . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
            $cw = $this->ssa->allocReg();
            $out .= '  ' . $cw . ' = load i64, ptr ' . $cp . "\n";
            $cwm = $this->ssa->allocReg();
            $out .= '  ' . $cwm . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
            $isClo = $this->ssa->allocReg();
            $out .= '  ' . $isClo . ' = icmp eq i64 ' . $cwm . ', '
                  . (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC . "\n";
            $genChk = $this->ssa->allocLabel('gc.genchk');
            $genL = $this->ssa->allocLabel('gc.gen');
            $out .= '  br i1 ' . $isClo . ', label %' . $cloL . ', label %' . $genChk . "\n";
            $out .= $cloL . ":\n";
            $out .= '  store ptr ' . $this->strLitId($this->pool->intern('Closure')) . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            // A Generator frame has no class id either: string-shaped header, GENERATOR_TAG_MAGIC@-24.
            $out .= $genChk . ":\n";
            $gp = $this->ssa->allocReg();
            $out .= '  ' . $gp . ' = getelementptr inbounds i8, ptr ' . $objp . ", i64 -24\n";
            $gw = $this->ssa->allocReg();
            $out .= '  ' . $gw . ' = load i64, ptr ' . $gp . "\n";
            $isGen = $this->ssa->allocReg();
            $out .= '  ' . $isGen . ' = icmp eq i64 ' . $gw . ', ' . (string)\Compile\MemoryAbi::GENERATOR_TAG_MAGIC . "\n";
            $out .= '  br i1 ' . $isGen . ', label %' . $genL . ', label %' . $clsL . "\n";
            $out .= $genL . ":\n";
            $out .= '  store ptr ' . $this->strLitId($this->pool->intern('Generator')) . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $clsL . ":\n";
        }
        $out .= $this->emitLoadClassId($objp);
        $cid = $this->classIdReg;
        if ($erased) {
            // ONE copy per module, CALLED — not spliced into every site. An
            // erased receiver names no class, so the candidate set is the
            // WHOLE class table (38 759 arms on symfony-demo T5) and the arm
            // bodies depend on nothing but the class id. Spliced, it was
            // 115.0 MB of `gc.*` blocks plus their share of 207.7 MB of
            // `cid.*` binary search, in a 1.74 GB module. Fourth instance of
            // the shape {@see emitObjectVarsOfPtr} named — and the third
            // reached through {@see emitAdaptiveClassIdBranch}.
            $this->needsGetClassFn = true;
            $gcr = $this->ssa->allocReg();
            $out .= '  ' . $gcr . ' = call ptr @' . $this->mirHelperSym('__mir_get_class') . '(i64 ' . $cid . ")\n";
            $out .= '  store ptr ' . $gcr . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
        } else {
            $caseMap = [];
            $bodies = '';
            foreach ($cands as $c) {
                $cd = $this->classes[$c] ?? null;
                if ($cd === null) { continue; }
                $caseL = $this->ssa->allocLabel('gc.case');
                $caseMap[$cd->classId] = $caseL;
                $bodies .= $caseL . ":\n";
                $bodies .= '  store ptr ' . $this->strLitId($this->pool->intern($this->displayClassName($c))) . ', ptr ' . $res . "\n";
                $bodies .= '  br label %' . $endL . "\n";
            }
            $switch = $this->emitAdaptiveClassIdBranch($cid, $caseMap, $defL);
            $out .= $switch . $bodies;
        }
        $out .= $defL . ":\n";
        $out .= '  store ptr ' . $this->strLitId($this->pool->intern($this->displayClassName($cls))) . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load ptr, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * The array-buffer pointer for a builtin's array argument, whatever repr it
     * arrived in. A CELL base carries the pointer NaN-boxed, so the tag has to
     * be stripped — a bare `coerceToPtr` inttoptr's the tagged word and the
     * runtime walks a wild address. Mirrors the read/write paths in
     * {@see EmitLlvmArrays::emitArrayAccessUnified}.
     *
     * `array_shift($_SERVER['argv'])` is exactly this shape — the value read out
     * of a mixed assoc is a cell — and it SIGSEGV'd every console app on its
     * first line.
     */
    private function arrayArgToPtr(Node $arg): string
    {
        return $arg->type->kind === Type::KIND_CELL
            ? $this->cellToPtr()
            : $this->coerceToPtr();
    }

    /**
     * `array_pop($v)` — shrink the vec length in place (header[0]) and
     * return the last element. No realloc; the slot still points at the
     * same buffer so the caller sees the new length. A 0-length pop reads
     * a header slot (discarded by the select) and returns 0/null.
     * No CoW — matches the owned-worklist usage in the self-host source.
     */
    private function biArrayPop(Call $c): string
    {
        $out = $this->emitNode($c->args[0]);
        $out .= $this->arrayArgToPtr($c->args[0]);
        $arr = $this->lastValue;
        $out .= $this->mutArrayCow($c->args[0], $arr);
        $arr = $this->lastValue;
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = call i64 @' . $this->takeSymbol($c, 'pop') . '(ptr ' . $arr . ")\n";
        return $out . $this->finishElem($c, $v);
    }

    /**
     * `__mir_array_pop` / `_shift` answer a RAW carrier and 0 on empty; the
     * `_cell` variants answer a self-describing cell and NULL. An erased
     * consumer needs the latter — `while (null !== $t = array_shift($a))` never
     * terminated against the raw 0, since a 0 is not a null cell.
     */
    private function takeSymbol(Call $c, string $which): string
    {
        $k = $c->type->kind;
        $cellish = $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN;
        return '__mir_array_' . $which . ($cellish ? '_cell' : '');
    }

    /**
     * Copy-on-write before an IN-PLACE array mutation, and thread the (possibly
     * new) buffer back into the variable's slot. Leaves the buffer to mutate in
     * `lastValue`.
     *
     * array_pop / array_shift mutate the header directly and used to skip this
     * entirely, which is only sound while the buffer is uniquely owned. PHP
     * arrays are VALUES: `$tokens = $this->tokens; array_shift($tokens);` must
     * not touch the property — symfony's ArgvInput::getParameterOption does
     * exactly that and drained `$this->tokens`, then freed a buffer the property
     * still pointed at. COW only copies when the buffer is actually shared, so
     * a uniquely-owned worklist (the self-host source's usage) is unaffected.
     */
    private function mutArrayCow(Node $arrNode, string $arr, bool $writeBack = true): string
    {
        $k = $arrNode->kind;
        if ($k === Node::KIND_ARRAY_ACCESS && $this->elemMutAddressable($arrNode)) {
            // An element (`array_shift($a['q'])`): the inner array is a value of the outer one,
            // shared with a copy of it or with a literal. Take the element's slot the way a `&`
            // binding does (that separates the outer array), copy the inner one if it is shared,
            // and put the result back in the slot. Mutating the element in place changed every
            // other holder of it (#601).
            $out = (string)$this->byRefAddrOf($arrNode);
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = load ptr, ptr ' . $slot . "\n";
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $this->cowSymbolFor($arrNode->type, $arrNode) . '(ptr ' . $p . ")\n";
            $out .= '  store ptr ' . $cow . ', ptr ' . $slot . "\n";
            $this->elemMutNode = $arrNode;
            $this->elemMutSlot = $slot;
            $this->lastValue = $cow;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($k !== Node::KIND_LOAD_LOCAL && $k !== Node::KIND_PROPERTY_ACCESS
            && $k !== Node::KIND_STATIC_PROP) {
            $this->lastValue = $arr;
            $this->lastValueType = 'ptr';
            return '';
        }
        $cow = $this->ssa->allocReg();
        $out = '  ' . $cow . ' = call ptr ' . $this->cowSymbolFor($arrNode->type, $arrNode)
             . '(ptr ' . $arr . ")\n";
        if ($writeBack) {
            $out .= $this->vecWriteBack($arrNode, $cow, $arrNode->type->kind === Type::KIND_CELL);
        }
        $this->lastValue = $cow;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `array_shift($v)` — return element 0.
     *
     * Into a slot {@see vecWriteBack} can store to, `__mir_array_shift_mv`
     * drops element 0 of a uniquely owned packed buffer by moving the HEADER
     * one slot on (O(1), the array pointer changes — {@see
     * MemoryAbi::ARRAY_HEAD_GAP_OFFSET}) and the moved buffer is written back,
     * the way a relocating unshift is. Any other base keeps the in-place
     * `__mir_array_shift` (memmove of the tail, pointer unchanged): a moved
     * buffer nobody stores back would leave its holder on the old header.
     */
    private function biArrayShift(Call $c): string
    {
        $this->libcExtra['memmove'] = 'declare ptr @memmove(ptr, ptr, i64)';
        $arrNode = $c->args[0];
        $out = $this->emitNode($arrNode);
        $out .= $this->arrayArgToPtr($arrNode);
        $arr = $this->lastValue;
        if (!$this->canVecWriteBack($arrNode)) {
            $out .= $this->mutArrayCow($arrNode, $arr);
            $arr = $this->lastValue;
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = call i64 @' . $this->takeSymbol($c, 'shift') . '(ptr ' . $arr . ")\n";
            return $out . $this->finishElem($c, $v);
        }
        $out .= $this->mutArrayCow($arrNode, $arr, false);
        $arr = $this->lastValue;
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = call i64 @' . $this->takeSymbol($c, 'shift_mv') . '(ptr ' . $arr
              . ', ptr ' . $slot . ")\n";
        $np = $this->ssa->allocReg();
        $out .= '  ' . $np . ' = load ptr, ptr ' . $slot . "\n";
        $out .= $this->vecWriteBack($arrNode, $np, $arrNode->type->kind === Type::KIND_CELL);
        return $out . $this->finishElem($c, $v);
    }

    /** Whether {@see vecWriteBack} stores into a slot for this base, rather than dropping the buffer. */
    /** The element slot {@see mutArrayCow} separated, for the {@see vecWriteBack} that follows it. */
    private ?Node $elemMutNode = null;
    private string $elemMutSlot = '';

    /**
     * Can an in-place array builtin work through this element's slot? The chain is
     * evaluated again to find the slot, so it must have no effect: locals, properties
     * and static properties indexed by locals or constants. Only an outer array whose
     * elements are statically arrays: its slot holds the inner array raw and never a
     * reference box, so the slot word IS the buffer.
     */
    private function elemMutAddressable(Node $n): bool
    {
        if ($n->kind !== Node::KIND_ARRAY_ACCESS) { return false; }
        $aa = $n;
        if ($aa->refStored) { return false; }
        $ot = $aa->array->type;
        if ($ot->kind !== Type::KIND_ARRAY || $ot->element === null || $ot->element->kind !== Type::KIND_ARRAY) { return false; }
        $ik = $aa->index->kind;
        if ($ik !== Node::KIND_LOAD_LOCAL && $ik !== Node::KIND_INT_CONST && $ik !== Node::KIND_STRING_CONST) { return false; }
        if (!$this->arrayElemAddressable($aa, false)) { return false; }
        $b = $aa->array;
        while (true) {
            $bk = $b->kind;
            if ($bk === Node::KIND_LOAD_LOCAL || $bk === Node::KIND_STATIC_PROP) { return true; }
            if ($bk === Node::KIND_PROPERTY_ACCESS) { $b = $b->object; continue; }
            if ($bk === Node::KIND_ARRAY_ACCESS) {
                $bik = $b->index->kind;
                if ($bik !== Node::KIND_LOAD_LOCAL && $bik !== Node::KIND_INT_CONST && $bik !== Node::KIND_STRING_CONST) { return false; }
                $b = $b->array;
                continue;
            }
            return false;
        }
    }

    private function canVecWriteBack(Node $arrNode): bool
    {
        $k = $arrNode->kind;
        if ($k === Node::KIND_ARRAY_ACCESS) { return $this->elemMutAddressable($arrNode); }
        if ($k === Node::KIND_LOAD_LOCAL) {
            return isset($this->locals->globalBacked[$arrNode->name])
                || isset($this->locals->slots[$arrNode->name]);
        }
        return $k === Node::KIND_PROPERTY_ACCESS || $k === Node::KIND_STATIC_PROP;
    }

    /**
     * `array_unshift($v, $x, …)` — prepend every value: realloc to len+1
     * capacity, slide the existing elements right one slot (memmove), store the
     * value at index 0, bump length, and after the last one write the relocated
     * ptr back through the array's local / property slot. Returns the new count.
     *
     * php's signature is `array_unshift(array &$array, mixed ...$values)`, and
     * this used to implement only the TWO-argument shape — "the only shape the
     * self-host source uses". Every value past the second was dropped IN
     * SILENCE: `$a = [3,4]; array_unshift($a, 1, 2)` answered `3: 1,3,4` where
     * php answers `4: 1,2,3,4`. The corpus has 5 such sites.
     *
     * Widening the emitter beats routing to a PHP body. The by-ref array is the
     * problem: a `function f(array &$arr, array $vals)` helper is miscompiled
     * the moment a SECOND call site gives `$vals` a different element type —
     * Monomorphize keys the specialization on `$vals` alone, so the by-ref
     * array's erased element channel is re-typed from the other call site and
     * the caller reads its elements as denormals. Here the repr is known and
     * `vecWriteBack` already speaks it.
     *
     * Values are EMITTED left to right (php's evaluation order — an argument
     * may call) and PREPENDED right to left, which is what puts them in front
     * in source order. Only the final pointer is written back; the intermediate
     * ones alias the same growing buffer.
     */
    private function biArrayUnshift(Call $c): string
    {
        $arrNode = $c->args[0];
        $out = $this->emitNode($arrNode);
        // arrayArgToPtr, NOT a bare coerceToPtr: a CELL base carries the buffer
        // pointer NaN-boxed, and inttoptr-ing the tagged word walks a wild
        // address. array_pop / array_shift have used it since
        // `array_shift($_SERVER['argv'])` SIGSEGV'd every console app; unshift
        // was left on the bare coercion and crashed on the same shape
        // (`function g(mixed $m) { array_unshift($m, 'a'); }`).
        // Boxed exactly when an element STORE would box
        // ({@see EmitLlvmArrays::storeElemBoxesValue}): an erased base carries
        // its elements NaN-boxed, and so does a vec whose ELEMENT is a cell —
        // which is what a mixed-value unshift infers now
        // ({@see InferCalls::inferUnshiftElem}). Reading only the base's own
        // kind missed the second shape and stored raw words into a cell vec.
        // ⚠ Two different questions, and they are NOT the same flag: how each
        // VALUE is stored (boxed for a cell element channel) vs how the
        // relocated BUFFER goes back into the slot (boxed only when the SLOT
        // itself is a cell). A `vec[cell]` local holds a raw pointer to a
        // buffer of boxed elements.
        $bt = $arrNode->type;
        $slotIsCell = $bt->kind === Type::KIND_CELL;
        $cellBase = $slotIsCell
            || ($bt->element !== null && $bt->element->kind === Type::KIND_CELL);
        $out .= $this->arrayArgToPtr($arrNode);
        // COW before the prepend, as array_shift does: this REALLOCS, so a
        // buffer some other variable still holds would be moved out from under
        // it. `$d = $c; array_unshift($c, 6);` printed `d=` — $d left pointing
        // at the freed base — where php keeps `7,8`.
        $out .= $this->mutArrayCow($arrNode, $this->lastValue);
        $cur = $this->lastValue;
        $vals = [];
        $packs = [];
        $i = 1;
        while ($i < \count($c->args)) {
            // `...$pack` — a runtime array with no fixed count to expand
            // against, which is why this call used to be REFUSED outright (the
            // symfony tier-4 blocker). The pack POINTER is collected here and
            // `__mir_array_unshift_all` walks it below.
            if ($c->args[$i]->kind === Node::KIND_SPREAD) {
                $out .= $this->emitNode($c->args[$i]->operand);
                $out .= $this->arrayArgToPtr($c->args[$i]->operand);
                $vals[] = $this->lastValue;
                $packs[] = true;
                $i = $i + 1;
                continue;
            }
            $packs[] = false;
            $out .= $this->emitNode($c->args[$i]);
            // A cell base stores its elements BOXED — the same answer
            // {@see EmitLlvmArrays::storeElemBoxesValue} gives, and for the same
            // reason: the reader decodes by tag, so a raw word read back is a
            // denormal. (An `unknown` element channel is the parked
            // element-repr gap and deliberately still stores raw.)
            if ($cellBase) {
                $out .= $this->retainCellPayload($c->args[$i]);
                $out .= $this->boxToCell($c->args[$i]->type, $c->args[$i]);
                // …and into a buffer that IS a cell buffer: the base's buffer
                // may still be raw-hinted (`["last"]` flat-boxed into a `mixed`
                // slot), and a boxed word among raw ones is read by the hint —
                // the element drop released the tagged word as a string.
                // `__mir_elem_encode` cellifies it in place, as an element
                // store does ({@see EmitLlvmArrays::emitElemEncode}).
                $enc = $this->ssa->allocReg();
                $out .= '  ' . $enc . ' = call i64 @__mir_elem_encode(ptr ' . $cur . ', i64 '
                      . $this->lastValue . ")\n";
                $vals[] = $enc;
                $i = $i + 1;
                continue;
            }
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $out .= $this->rcRetainByType($c->args[$i], $v, null, 2);
            // Encode by the buffer's RUNTIME hint — the same gate a raw
            // element store takes ({@see EmitLlvmArrays::emitElemEncodeRaw}).
            // A by-ref param specialized to `vec[cell]` can be retyped to
            // `vec[obj]` by a whole store that cellified the buffer; storing
            // the raw pointer here left a word the caller read as a denormal
            // float (#776). Append already went through encode_raw; unshift
            // did not.
            $kind = $this->elementHintCodeForType($c->args[$i]->type) ?? 0;
            if ($kind === 0 && $c->args[$i]->type->kind === Type::KIND_NULL) {
                $kind = \Compile\MemoryAbi::ARRAY_ELEM_HINT_STR;
            }
            $enc = $this->ssa->allocReg();
            $erased = $bt->element === null || $bt->element->kind === Type::KIND_UNKNOWN;
            $out .= '  ' . $enc . ' = call i64 @__mir_elem_encode_raw(ptr ' . $cur
                  . ', i64 ' . $v . ', i64 ' . (string)$kind . ', i64 '
                  . ($erased ? '1' : '0') . ")\n";
            // Boxed or raw by the buffer's RUNTIME hint — a probe's answer.
            $this->markCellProbed($enc);
            $vals[] = $enc;
            $i = $i + 1;
        }
        $j = \count($vals) - 1;
        while ($j >= 0) {
            $new = $this->ssa->allocReg();
            $out .= $packs[$j]
                ? '  ' . $new . ' = call ptr @__mir_array_unshift_all(ptr ' . $cur
                  . ', ptr ' . $vals[$j] . ")\n"
                : '  ' . $new . ' = call ptr @__mir_array_unshift(ptr ' . $cur
                  . ', i64 ' . $vals[$j] . ")\n";
            $cur = $new;
            $j = $j - 1;
        }
        // The base's OWN representation decides how the relocated buffer goes
        // back into its slot: a cell slot is read by tag, so a `ptrtoint` word
        // stored there reads back as a denormal. Every other mutator passes this
        // ({@see mutArrayCow}, EmitLlvmArrays' element stores); unshift did not,
        // and only `arrayArgToPtr` above made the shape reachable instead of
        // fatal.
        $out .= $this->vecWriteBack($arrNode, $cur, $slotIsCell);
        $nl = $this->ssa->allocReg();
        $out .= '  ' . $nl . ' = load i64, ptr ' . $cur . "\n";
        $this->lastValue = $nl;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `putenv("NAME=value")` sets, `putenv("NAME")` unsets — php's own split on
     * the first `=`. Returns bool.
     *
     * Straight through to libc, with NO shadow table, and that is the whole
     * reason it round-trips: `getenv` ({@see biGetenv}) reads the real environ
     * and `$_SERVER`/`$_ENV` are built from it, so one store is visible to all
     * three. Note php behaves the same way about the arrays — they are a
     * snapshot taken at startup, so a later putenv does not appear in them.
     *
     * `setenv`/`unsetenv` rather than C's `putenv`: C's takes ownership of the
     * buffer it is handed, and ours is an rc'd MIR string that will be freed.
     * @param Node[] $args
     */
    private function biPutenv(array $args): string
    {
        $this->libcExtra['setenv'] = 'declare i32 @setenv(ptr, ptr, i32)';
        $this->libcExtra['unsetenv'] = 'declare i32 @unsetenv(ptr)';
        $this->libcExtra['strchr'] = 'declare ptr @strchr(ptr, i32)';
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['free'] = 'declare void @free(ptr)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $eq = $this->ssa->allocReg();
        $out .= '  ' . $eq . ' = call ptr @strchr(ptr ' . $s . ", i32 61)\n";
        $hasEq = $this->ssa->allocReg();
        $out .= '  ' . $hasEq . ' = icmp ne ptr ' . $eq . ", null\n";
        $lSet = $this->ssa->allocLabel('penv.set');
        $lUnset = $this->ssa->allocLabel('penv.unset');
        $lEnd = $this->ssa->allocLabel('penv.end');
        $out .= '  br i1 ' . $hasEq . ', label %' . $lSet . ', label %' . $lUnset . "\n";
        $out .= $lSet . ":\n";
        // The name has to be its OWN NUL-terminated buffer. Splitting in place
        // by writing a NUL over the '=' is what a C program would do and it is
        // wrong here: the argument is usually a STRING LITERAL, which is
        // immutable, so the store is UB — LLVM keeps the original bytes and
        // setenv then receives "NAME=value" as the NAME. A name containing '='
        // is EINVAL, so putenv answered false and nothing was ever set.
        $nameLen = $this->ssa->allocReg();
        $eqI = $this->ssa->allocReg();
        $sI = $this->ssa->allocReg();
        $out .= '  ' . $eqI . ' = ptrtoint ptr ' . $eq . " to i64\n";
        $out .= '  ' . $sI . ' = ptrtoint ptr ' . $s . " to i64\n";
        $out .= '  ' . $nameLen . ' = sub i64 ' . $eqI . ', ' . $sI . "\n";
        $bufSz = $this->ssa->allocReg();
        $out .= '  ' . $bufSz . ' = add i64 ' . $nameLen . ", 1\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr @malloc(i64 ' . $bufSz . ")\n";
        $cp = $this->ssa->allocReg();
        $out .= '  ' . $cp . ' = call ptr @memcpy(ptr ' . $buf . ', ptr ' . $s
              . ', i64 ' . $nameLen . ")\n";
        $term = $this->ssa->allocReg();
        $out .= '  ' . $term . ' = getelementptr inbounds i8, ptr ' . $buf
              . ', i64 ' . $nameLen . "\n";
        $out .= '  store i8 0, ptr ' . $term . "\n";
        $val = $this->ssa->allocReg();
        $out .= '  ' . $val . ' = getelementptr inbounds i8, ptr ' . $eq . ", i64 1\n";
        $rc1 = $this->ssa->allocReg();
        $out .= '  ' . $rc1 . ' = call i32 @setenv(ptr ' . $buf . ', ptr ' . $val . ", i32 1)\n";
        $out .= '  call void @free(ptr ' . $buf . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lUnset . ":\n";
        $rc2 = $this->ssa->allocReg();
        $out .= '  ' . $rc2 . ' = call i32 @unsetenv(ptr ' . $s . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $rc = $this->ssa->allocReg();
        $out .= '  ' . $rc . ' = phi i32 [' . $rc1 . ', %' . $lSet . '], ['
              . $rc2 . ', %' . $lUnset . "]\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = icmp eq i32 ' . $rc . ", 0\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $ok . " to i64\n";
        return $this->finishI64($out, $r);
    }

    /** @param Node[] $args  getenv($name) — `string|false` tagged cell:
     * a copy of the C env string, or boxed false when unset. */
    private function biGetenv(array $args): string
    {
        // php's `getenv()` with NO name is the WHOLE environment as an assoc
        // array. LowerExprs rewrites that shape to a `$_ENV` read, which is what
        // keeps the builder alive through tree-shaking — but a call that reaches
        // the emitter without having gone through that rewrite used to read
        // `$args[0]` anyway: an undefined index under Zend, a NULL node and a
        // SIGSEGV inside emitNode self-hosted. It is the tier-4 build's crash,
        // and `tools/audit/builtin_arity_scan.php` had listed `getenv` as
        // arity-divergent-but-unprobed months before.
        //
        // The same walker either way (`__mc_env`, prelude/cli.php, already gated
        // on `calls('getenv')`), so the two spellings cannot drift.
        if (\count($args) === 0) {
            $sym = $this->mangle('__mc_env');
            if (!isset($this->definedFns[$sym])) {
                // Nothing to call — answer php's shape with an empty array
                // rather than emit a link stub.
                $r = $this->ssa->allocReg();
                $this->lastValue = $r;
                $this->lastValueType = 'ptr';
                return '  ' . $r . " = call ptr @__mir_array_alloc(i64 0)\n";
            }
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = call i64 @manticore_' . $sym . "()\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";
            $this->lastValue = $p;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $this->rt->needsTagged = true;
        $this->libcExtra['getenv'] = 'declare ptr @getenv(ptr)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $nm = $this->lastValue;
        $ev = $this->ssa->allocReg();
        $out .= '  ' . $ev . ' = call ptr @getenv(ptr ' . $nm . ")\n";
        $out .= $this->freeStrTemp($args[0], $nm);
        $this->rt->needsStrRc = true;
        $isnull = $this->ssa->allocReg();
        $out .= '  ' . $isnull . ' = icmp eq ptr ' . $ev . ", null\n";
        $lSet = $this->ssa->allocLabel('genv.set');
        $lNull = $this->ssa->allocLabel('genv.null');
        $lEnd = $this->ssa->allocLabel('genv.end');
        $out .= '  br i1 ' . $isnull . ', label %' . $lNull . ', label %' . $lSet . "\n";
        $out .= $lSet . ":\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @strlen(ptr ' . $ev . ")\n";
        $sz = $this->ssa->allocReg();
        $out .= '  ' . $sz . ' = add i64 ' . $len . ", 1\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr @__mir_str_alloc(i64 ' . $sz . ")\n";
        $mc = $this->ssa->allocReg();
        $out .= '  ' . $mc . ' = call ptr @memcpy(ptr ' . $buf . ', ptr ' . $ev . ', i64 ' . $sz . ")\n";
        $sc = $this->ssa->allocReg();
        $out .= '  ' . $sc . ' = call i64 @__manticore_box_ptr(ptr ' . $buf . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lNull . ":\n";
        $fc = $this->ssa->allocReg();
        $out .= '  ' . $fc . " = call i64 @__manticore_box_bool(i64 0)\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi i64 [' . $sc . ', %' . $lSet . '], ['
              . $fc . ', %' . $lNull . "]\n";
        // Both incoming values box by construction ($sc = box_ptr, $fc =
        // box_bool, right above) — the phi carries no third arm.
        $this->markCellBoxed($r);
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Ptr to an interned string literal. */
    private function litStr(string $s): string
    {
        return $this->strLitId($this->pool->intern($s));
    }

    // --- Reflection Tier-1 (compile-time class queries, no runtime metadata) ---

    /** Resolve a class name from a reflection arg — a string literal or an
     *  obj-typed value. '' when not statically known (→ Tier-2). */
    private function reflClassName(Node $arg): string
    {
        if ($arg->kind === Node::KIND_STRING_CONST) {
            return \ltrim($arg->value, '\\');
        }
        if ($arg->type->kind === Type::KIND_CLOSURE) { return 'Closure'; }
        if ($arg->type->kind !== Type::KIND_OBJ) { return ''; }
        // Type::class is populated for concrete object types only. Do not
        // route erased scalar/cell metadata through ltrim(null) natively.
        return \ltrim($arg->type->class, '\\');
    }

    /**
     * `__mir_throw_error('<message>')` — throw `\Error(<message>)` AT USE.
     *
     * A reference to a constant this build cannot resolve used to be a hard
     * compile error, which is stricter than php: php resolves a constant when
     * the expression is EVALUATED, so a reference sitting behind a guard that
     * is false costs nothing. symfony/cache reads `\APC_ITER_KEY` inside a
     * method guarded by `class_exists(\APCUIterator::class, false)` — without
     * ext-apcu php never looks at it, while whole-program AOT refused to build
     * at all, and that single reference stopped an entire tier.
     *
     * Emitted inline rather than as a prelude call on purpose: prelude demand
     * is computed from the SOURCE TEXT, and a call the compiler synthesises is
     * not in the source, so it could never gate itself in.
     *
     * Static detection is not lost — the analyzer reports `undefined.constant`
     * for exactly this, and it runs closed-world over the whole source set.
     */
    /**
     * `Call to undefined method C::m()` / `Call to a member function m() on <type>`
     * for an erased receiver, as ONE cold helper per method name: the get_class /
     * get_debug_type select chains and the Error construction were spliced
     * (~570 IR lines) into every erased call site.
     * @param Node[] $args
     */
    private function biMemberCallError(array $args): string
    {
        $m = $this->reflLitStr($args[1]);
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $v = $this->lastValue;
        $key = '__mir_mcerr|' . $m;
        $sym = '@' . $this->mirHelperSym('__mir_mcerr_' . \dechex($this->fnvHash64($m)));
        if (!isset($this->dynamicMethodHelpers[$key])) {
            $this->dynamicMethodHelpers[$key] = '';
            $oldSsa = $this->ssa;
            $oldLocals = $this->locals;
            $oldCf = $this->cf;
            $oldArena = $this->arena;
            $oldLast = $this->lastValue;
            $oldLastType = $this->lastValueType;
            $oldVdResult = $this->vdResult;
            $oldVdArm = $this->vdArmList;
            $oldVdArgc = $this->vdSiteArgc;
            $oldSpread = $this->spreadTail;
            $oldPad = $this->lastPadArgs;
            $oldNeedsBacktrace = $this->rt->needsBacktrace;
            $oldCellProv = $this->cellProv;
            $oldCellSinkOrd = $this->cellSinkOrd;
            $oldCellSinkFn = $this->cellSinkFnOverride;
            $oldBtLine = $this->btLineOverride;
            $oldBtFile = $this->btFileOverride;
            $oldBtSsa = $this->btLineOverrideSsa;
            $this->ssa = new \Compile\Mir\SsaBuilder();
            $this->ssa->reset();
            $this->resetCellGuardFrame();
            $this->cellSinkFnOverride = \ltrim($sym, '@');
            $this->locals = new \Compile\Mir\LocalSlots();
            $this->cf = new \Compile\Mir\ControlFlow();
            $this->arena = new \Compile\Mir\ArenaContext();
            $this->spreadTail = null;
            $this->lastPadArgs = '';
            // The Error is the call site's, not that of the first frame asking for this helper.
            $this->useSiteTraceParams();
            $slot = $this->ssa->allocReg();
            $this->locals->slots['__mc_mce'] = $slot;
            $body = 'define hidden i64 ' . $sym . "(i64 %v, i64 %btline, ptr %btfile) noinline cold {\nentry:\n";
            $body .= '  ' . $slot . " = alloca i64\n  store i64 %v, ptr " . $slot . "\n";
            $cell = Type::cell();
            $str = fn (string $x): Node => new \Compile\Mir\StringConst($x, Type::string_());
            $t = fn (): Node => new \Compile\Mir\LoadLocal('__mc_mce', $cell);
            $call = fn (string $fn, array $a, Type $ty): Node => new \Compile\Mir\Call($fn, $a, $ty);
            $missing = new \Compile\Mir\Ternary($call('is_object', [$t()], Type::bool_()),
                new \Compile\Mir\Concat(new \Compile\Mir\Concat($str('Call to undefined method '),
                    $call('get_class', [$t()], Type::string_())), $str('::' . $m . '()')),
                new \Compile\Mir\Concat($str('Call to a member function ' . $m . '() on '),
                    $call('get_debug_type', [$t()], Type::string_())),
                Type::string_());
            $body .= $this->emitNode($call('__mir_throw_error', [$missing], $cell));
            $body .= $this->coerceToI64();
            $body .= '  ret i64 ' . $this->lastValue . "\n}\n\n";
            $this->dynamicMethodHelpers[$key] = $body;
            $this->ssa = $oldSsa;
            $this->locals = $oldLocals;
            $this->cf = $oldCf;
            $this->arena = $oldArena;
            $this->lastValue = $oldLast;
            $this->lastValueType = $oldLastType;
            $this->vdResult = $oldVdResult;
            $this->vdArmList = $oldVdArm;
            $this->vdSiteArgc = $oldVdArgc;
            $this->spreadTail = $oldSpread;
            $this->lastPadArgs = $oldPad;
            $this->rt->needsBacktrace = $oldNeedsBacktrace;
            $this->cellProv = $oldCellProv;
            $this->cellSinkOrd = $oldCellSinkOrd;
            $this->cellSinkFnOverride = $oldCellSinkFn;
            $this->btLineOverride = $oldBtLine;
            $this->btFileOverride = $oldBtFile;
            $this->btLineOverrideSsa = $oldBtSsa;
        }
        $site = $this->siteTraceArgs(0, $out);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $sym . '(i64 ' . $v . ', ' . $site . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }
    /**
     * @param Node[] $args
     */
    private function biThrowError(array $args, string $cls = 'Error'): string
    {
        // The message is the ARGUMENT NODE, not a re-wrapped literal. It used to
        // go through reflLitStr, which answers '' for anything that is not a
        // string constant — so a message assembled at runtime (php puts the
        // offending name in it, as in "Access to undeclared static property
        // C::$name") threw an Error with an EMPTY message. A literal still
        // lowers to the same constant it always did.
        $message = \count($args) > 0
            ? $args[0]
            : new \Compile\Mir\StringConst('', Type::string_());
        $throw = new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj($cls, [
                $message,
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj($cls)),
            Type::void(),
        );
        $out = $this->emitNode($throw);
        // The throw never returns, so nothing consumes this — but
        // the expression still has to leave a well-typed value behind for the
        // consumer the type system thinks exists.
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** A string-literal arg's value, or '' when not a literal. */
    private function reflLitStr(Node $arg): string
    {
        return $arg->kind === Node::KIND_STRING_CONST
            ? $arg->value : '';
    }

    /** Emit each arg for its side effects, discard the values. @param Node[] $args */
    private function reflEvalArgs(array $args): string
    {
        $out = '';
        foreach ($args as $a) { $out .= $this->emitNode($a); }
        return $out;
    }

    private function biConstBool(string $out, bool $v): string
    {
        $this->lastValue = $v ? '1' : '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** class_exists / enum_exists / interface_exists / trait_exists — a
     *  static-table membership fold. `$kind` selects the table; class_exists
     *  also matches enums (PHP: an enum IS a class), never interfaces/traits. */
    /**
     * `class_alias($class, $alias)` — register a second NAME for a class.
     *
     * The registry answers it ({@see \Compile\Mir\RuntimeLibrary}), so every
     * name-resolved question — `class_exists`, `ReflectionClass`, an erased
     * `new $n` — inherits the alias with no further plumbing. False when the
     * target is not in the reflectable set, which is php's answer too when the
     * class does not exist.
     *
     * The third argument ($autoload) is accepted and ignored: there is no
     * autoloader in a closed world, every class is already linked or absent.
     *
     * @param Node[] $args
     */
    private function biClassAlias(array $args): string
    {
        if (\count($args) < 2) { return $this->biConstBool('', false); }
        $this->rt->needsStrcmp = true;
        $out = $this->emitNode($args[0]);
        $out .= $args[0]->type->kind === Type::KIND_CELL
            ? $this->cellToPtr() : $this->coerceToPtr();
        $orig = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $args[1]->type->kind === Type::KIND_CELL
            ? $this->cellToPtr() : $this->coerceToPtr();
        $alias = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mc_class_alias(ptr ' . $orig
              . ', ptr ' . $alias . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** php resolves class names case-insensitively: the declared spelling of `$name`, else `$name`. */
    private function declaredTypeCase(string $name): string
    {
        foreach ([$this->classes, $this->enums, $this->interfaceNames, $this->traitNames] as $tbl) {
            if (isset($tbl[$name])) { return $name; }
        }
        foreach ([$this->classes, $this->enums, $this->interfaceNames, $this->traitNames] as $tbl) {
            foreach ($tbl as $k => $unused) {
                if (\strcasecmp((string)$k, $name) === 0) { return (string)$k; }
            }
        }
        return $name;
    }

    /**
     * @param Node[] $args
     */
    private function biClassExists(array $args, string $kind): string
    {
        $name = $this->reflClassName($args[0]);
        if ($name === '') {
            // A name known only at run time. This used to fold FALSE — a silent
            // WRONG ANSWER (`$n="F"."oo"; class_exists($n)` said false where php
            // says true), because there was no runtime class table to ask. There
            // is one now: the registry. ReflectAnalysis makes such a call site a
            // reflectAll root, so every class is in it.
            return $this->biExistsDynamic($args[0], $kind);
        }
        // A literal name this module does not declare may still exist at run
        // time — `class_alias()` registers one. Folding FALSE there is a wrong
        // answer, so ask the registry instead; only a module that actually
        // calls class_alias pays for it, because the fold is what keeps a
        // `if (class_exists('Vendor\\X'))` guard from dragging its whole body in.
        if ($this->hasClassAlias && !isset($this->classes[$name])
            && !isset($this->enums[$name]) && !isset($this->interfaceNames[$name])
            && !isset($this->traitNames[$name])) {
            return $this->biExistsDynamic($args[0], $kind);
        }
        $name = $this->declaredTypeCase($name);
        $out = $this->reflEvalArgs($args);
        $exists = false;
        if ($kind === 'enum') { $exists = isset($this->enums[$name]); }
        elseif ($kind === 'interface') { $exists = isset($this->interfaceNames[$name]); }
        elseif ($kind === 'trait') { $exists = isset($this->traitNames[$name]); }
        else { $exists = isset($this->classes[$name]) || isset($this->enums[$name]) || \strcasecmp($name, 'Closure') === 0 || \strcasecmp($name, 'Generator') === 0; }
        return $this->biConstBool($out, $exists);
    }

    /**
     * `class_exists($runtimeName)` and friends — answered from the registry.
     *
     * One table serves all four because php's own answers are not uniform and
     * the flags encode exactly that: an ENUM *is* a class (`class_exists('E')`
     * is true) while an INTERFACE and a TRAIT are not. So `class_exists` is
     * "registered AND not interface AND not trait", and each of the others is
     * its own bit.
     *
     * @param Node[] $args
     */
    private function biExistsDynamic(Node $arg, string $kind): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitNode($arg);
        // The name can arrive NaN-BOXED — `class_exists($n)` where `$n` came out
        // of a cell slot (`is_object($x) ? get_class($x) : $x` on a
        // `object|string` param is the canonical shape). coerceToPtr would
        // inttoptr the tag bits and __mc_refl_find would walk a bogus pointer.
        $out .= $arg->type->kind === Type::KIND_CELL
            ? $this->cellToPtr() : $this->coerceToPtr();
        $nameP = $this->lastValue;
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = call i64 @__mc_refl_find(ptr ' . $nameP . ")\n";
        $found = $this->ssa->allocReg();
        $out .= '  ' . $found . ' = icmp ne i64 ' . $h . ", 0\n";
        $lbl = \str_replace('%', '', (string)$this->ssa->allocReg());
        $okL = 'ex.ok.' . $lbl;
        $noL = 'ex.no.' . $lbl;
        $endL = 'ex.end.' . $lbl;
        // An explicit `no` arm: a phi names its PREDECESSOR BLOCK, and the block
        // we branch from here is whatever the caller was already emitting into —
        // not something this function can name.
        $out .= '  br i1 ' . $found . ', label %' . $okL . ', label %' . $noL . "\n";
        $out .= $noL . ":\n";
        // Closure and Generator are engine classes with no registry row.
        $nob = '0';
        if ($kind === '' || $kind === 'class') {
            $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
            $c1 = $this->ssa->allocReg();
            $out .= '  ' . $c1 . ' = call i32 @strcasecmp(ptr ' . $nameP . ', ptr ' . $this->strLitId($this->pool->intern('Closure')) . ")\n";
            $c2 = $this->ssa->allocReg();
            $out .= '  ' . $c2 . ' = call i32 @strcasecmp(ptr ' . $nameP . ', ptr ' . $this->strLitId($this->pool->intern('Generator')) . ")\n";
            $e1 = $this->ssa->allocReg();
            $out .= '  ' . $e1 . ' = icmp eq i32 ' . $c1 . ", 0\n";
            $e2 = $this->ssa->allocReg();
            $out .= '  ' . $e2 . ' = icmp eq i32 ' . $c2 . ", 0\n";
            $e3 = $this->ssa->allocReg();
            $out .= '  ' . $e3 . ' = or i1 ' . $e1 . ', ' . $e2 . "\n";
            $nob = $this->ssa->allocReg();
            $out .= '  ' . $nob . ' = zext i1 ' . $e3 . " to i64\n";
        }
        $out .= '  br label %' . $endL . "\n";
        $out .= $okL . ":\n";
        // Load the flags inline. `__mc_refl_flags` is a BUILTIN — it emits IR at
        // a PHP call site — so there is no LLVM function by that name to call.
        // We are in the non-null arm, so the handle is known good.
        $hptr = $this->ssa->allocReg();
        $out .= '  ' . $hptr . ' = inttoptr i64 ' . $h . " to ptr\n";
        $flp = $this->ssa->allocReg();
        $out .= '  ' . $flp . ' = getelementptr i8, ptr ' . $hptr . ', i64 '
              . (string)\Compile\MemoryAbi::RMETA_FLAGS_OFFSET . "\n";
        $fl = $this->ssa->allocReg();
        $out .= '  ' . $fl . ' = load i64, ptr ' . $flp . "\n";
        $want = $this->ssa->allocReg();
        if ($kind === 'enum') {
            $out .= '  ' . $want . ' = and i64 ' . $fl . ', '
                  . (string)\Compile\MemoryAbi::RMETA_FLAG_ENUM . "\n";
        } elseif ($kind === 'interface') {
            $out .= '  ' . $want . ' = and i64 ' . $fl . ', '
                  . (string)\Compile\MemoryAbi::RMETA_FLAG_INTERFACE . "\n";
        } elseif ($kind === 'trait') {
            $out .= '  ' . $want . ' = and i64 ' . $fl . ', '
                  . (string)\Compile\MemoryAbi::RMETA_FLAG_TRAIT . "\n";
        } else {
            // A class is anything registered that is neither an interface nor a
            // trait — enums included, as php has it.
            $out .= '  ' . $want . ' = and i64 ' . $fl . ', '
                  . (string)(\Compile\MemoryAbi::RMETA_FLAG_INTERFACE
                             | \Compile\MemoryAbi::RMETA_FLAG_TRAIT) . "\n";
        }
        $bit = $this->ssa->allocReg();
        $cmp = $kind === '' || $kind === 'class' ? 'eq' : 'ne';
        $out .= '  ' . $bit . ' = icmp ' . $cmp . ' i64 ' . $want . ", 0\n";
        // i64, not i1: {@see biConstBool} — the static arm of this same builtin —
        // hands back '1'/'0' as i64, and the consumer boxes an i64.
        $bit64 = $this->ssa->allocReg();
        $out .= '  ' . $bit64 . ' = zext i1 ' . $bit . " to i64\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi i64 [ ' . $nob . ', %' . $noL . ' ], [ ' . $bit64 . ', %' . $okL . " ]\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** is_callable($x) — see {@see emitIsCallable} for the resolved forms. */
    /**
     * Is `$class::$method` declared `static`? Reads {@see ClassDef::$methodMeta},
     * which carries inherited methods, so no parent walk is needed here.
     *
     * Fails PERMISSIVE: an unknown class, or a method with no user declaration to
     * describe (a synthesised ctor, a property hook), answers true. Those entries
     * are compiler-internal, and folding is_callable to false on one would be a
     * silent wrong answer — the pre-metadata behavior is the safe floor.
     */
    private function methodIsStatic(string $class, string $method): bool
    {
        $cd = $this->classes[\ltrim($class, '\\')] ?? null;
        if ($cd === null) { return true; }
        $mm = $cd->methodMeta[$method] ?? null;
        if ($mm === null) { return true; }
        return $mm->isStatic;
    }

    /**
     * @param Node[] $args
     */
    private function biIsCallable(array $args): string
    {
        // Route through a `Node`-typed helper: reading `$args[0]->type->…` off
        // the untyped array element directly reads a wrong (unpinned) offset
        // under self-host; a typed param pins the node (same discipline as
        // reflClassName). Every concrete arm lives in {@see emitIsCallable}.
        return $this->emitIsCallable($args[0]);
    }

    /**
     * is_callable($x). Compile-time-resolvable forms:
     *  - a "fn" / "C::m" string literal → user-function / method existence fold
     *  - a [recv, "m"] two-element array literal → method_exists fold
     *  - a Closure value, or an object with __invoke → runtime ptr!=0 (a null-arm
     *    closure / null object is NOT callable)
     *  - a tagged cell carrying an object/closure (tag 8) → runtime tag check
     *  Any other static type folds to false. A NON-literal string that names a
     *  function only at runtime needs a runtime function registry we don't keep
     *  → folded false (documented gap; callable literals bound to a `callable`
     *  param are already lowered to closures upstream, so they hit the ptr path).
     *  The `'C::m'` / `['C', 'm']` class-name forms require the method to be
     *  STATIC: PHP 8 needs an instance otherwise. The `[$obj, 'm']` object form
     *  supplies one, so it folds on existence alone.
     *  Still folds on VISIBILITY-blind existence: `is_callable('C::privateStatic')`
     *  from outside C reports true where PHP reports false. Deciding it needs the
     *  calling scope (inside C the same expression IS true), which this emitter
     *  does not thread through. Tracked with the reflection epic.
     */
    private function emitIsCallable(Node $a): string
    {
        // "fn" / "C::m" string literal. A bare name matches a USER function only
        // (builtins/stdlib externs aren't in fnParamTypes — a name like 'strlen'
        // folds false; documented gap, matches the runtime-registry limitation).
        if ($a->kind === Node::KIND_STRING_CONST) {
            $s = $a->value;
            $sep = \strpos($s, '::');
            if ($sep !== false) {
                $c = \ltrim(\substr($s, 0, $sep), '\\');
                $m = \substr($s, $sep + 2);
                // No instance in a 'C::m' string ⇒ PHP 8 needs a static method.
                $ok = $this->resolveMethodClass($c, $m) !== '' && $this->methodIsStatic($c, $m);
            } else {
                $ok = isset($this->sigs->paramTypes[$s]) || isset($this->sigs->paramTypes[\ltrim($s, '\\')]);
            }
            return $this->biConstBool($this->emitNode($a), $ok);
        }
        // [recv, "method"] two-element array literal.
        if ($a->kind === Node::KIND_ARRAY_LIT) {
            if (\count($a->elements) === 2) {
                $recv = MaterializeBoxes::unboxed($a->elements[0]->value);
                $cls = $this->reflClassName($recv);
                $m   = $this->reflLitStr(MaterializeBoxes::unboxed($a->elements[1]->value));
                // A method NAME known only at run time (`[$loader, $method]`,
                // symfony's ObjectLoader) asks the runtime tables.
                if ($m === '') { return $this->emitIsCallableDyn($a); }
                $ok  = $cls !== '' && $m !== '' && $this->resolveMethodClass($cls, $m) !== '';
                // ['C', 'm'] names a CLASS — no instance, so PHP 8 needs a static
                // method. [$obj, 'm'] supplies one and stays existence-only.
                if ($ok && $recv->kind === Node::KIND_STRING_CONST && !$this->methodIsStatic($cls, $m)) {
                    $ok = false;
                }
                return $this->biConstBool($this->emitNode($a), $ok);
            }
        }
        $k = $a->type->kind;
        // A Closure — or an object whose class declares __invoke — is callable
        // iff its pointer is non-null. A closure value carries the object type
        // `obj<__closure_N>` (not KIND_CLOSURE), so match that class prefix too.
        $ptrCallable = ($k === Type::KIND_CLOSURE);
        if ($k === Type::KIND_OBJ) {
            $ocls = $a->type->class ?? '';
            if ($ocls !== ''
                && (\str_starts_with($ocls, '__closure_')
                    || $this->resolveMethodClass($ocls, '__invoke') !== '')) {
                $ptrCallable = true;
            }
        }
        if ($ptrCallable) {
            $out = $this->emitNode($a);
            $out .= $this->coerceToI64();
            $ne = $this->ssa->allocReg();
            $out .= '  ' . $ne . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $ne . " to i64\n";
            return $this->finishI64($out, $z);
        }
        // An erased value, a string (a function name) or an array is decided at run time.
        if ($k === Type::KIND_CELL || $k === Type::KIND_STRING || $a->type->isArray()) {
            return $this->emitIsCallableDyn($a);
        }
        // int/float/bool/null/plain object/non-literal string/array → not callable.
        return $this->biConstBool($this->emitNode($a), false);
    }

    /**
     * is_callable($v) of a value whose shape is known only at run time: a
     * Closure, an object with __invoke, or a two-element `[$objOrClass,
     * 'method']` whose method (or `__call` / `__callStatic`) exists. Evaluated
     * as a condition over a scratch cell holding `$v`, through the same
     * builtins user code reaches.
     * ponytail: visibility-blind like the literal fold above; a function NAME
     * is looked up in the closed-world table `function_exists` uses, and a
     * `'C::m'` string built at run time still answers false.
     */
    private function emitIsCallableDyn(Node $a): string
    {
        $out = $this->emitNode($a);
        if ($a->type->kind !== Type::KIND_CELL) { $out .= $this->boxToCell($a->type); }
        $out .= $this->coerceToI64();
        $name = '__iscb' . \substr($this->ssa->allocReg(), 2);
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $this->locals->slots[$name] = $slot;
        $cell = Type::cell();
        $bool = Type::bool_();
        $t = fn (): Node => new \Compile\Mir\LoadLocal($name, $cell);
        $el = fn (int $i): Node => new \Compile\Mir\ArrayAccess_($t(), new \Compile\Mir\IntConst($i, Type::int_()), $cell);
        $call = fn (string $f, array $args): Node => new \Compile\Mir\Call($f, $args, $bool);
        $and = fn (Node $x, Node $y): Node => new \Compile\Mir\Ternary($x, $y, new \Compile\Mir\BoolConst(false, $bool), $bool);
        $or = fn (Node $x, Node $y): Node => new \Compile\Mir\Ternary($x, new \Compile\Mir\BoolConst(true, $bool), $y, $bool);
        $str = fn (string $s): Node => new \Compile\Mir\StringConst($s, Type::string_());
        $invokable = $or(new \Compile\Mir\Instanceof_($t(), 'Closure'),
            $and($call('is_object', [$t()]), $call('method_exists', [$t(), $str('__invoke')])));
        $pair = $and($call('is_array', [$t()]),
            $and(new \Compile\Mir\Cmp(new \Compile\Mir\Call('count', [$t()], Type::int_()), new \Compile\Mir\IntConst(2, Type::int_()), '==='),
            $and($call('array_key_exists', [new \Compile\Mir\IntConst(0, Type::int_()), $t()]),
            $and($call('array_key_exists', [new \Compile\Mir\IntConst(1, Type::int_()), $t()]),
            $and($call('is_string', [$el(1)]),
            $or($and($call('is_object', [$el(0)]),
                    $or($call('__mir_callable_method_exists', [$el(0), $el(1)]), $call('method_exists', [$el(0), $str('__call')]))),
                $and($call('is_string', [$el(0)]),
                    $or($call('__mir_callable_method_exists', [$el(0), $el(1)]), $call('method_exists', [$el(0), $str('__callStatic')])))))))));
        // A function NAME: the closed-world table answers it, as function_exists($v) does.
        $callable = $or($invokable, $pair);
        if (\count($this->knownFnNames) > 0) {
            $callable = $or($and($call('is_string', [$t()]), $call('__mir_fn_exists', [$t()])), $callable);
        }
        $out .= $this->emitNode($callable);
        return $out . $this->coerceToI64();
    }

    /**
     * method_exists($obj|'C', 'm') — walk the parent chain for the method.
     * @param Node[] $args
     */
    private function biMethodExists(array $args): string
    {
        if (\count($args) < 2) { return $this->biMethodExistsDynamic($args); }
        $cls = $this->reflClassName($args[0]);
        $m = $this->reflLitStr($args[1]);
        if ($cls !== '' && $m !== '') {
            $found = $this->classHasMethodCI($cls, $m);
            // An object's STATIC class is a lower bound: `method_exists($this,
            // 'processToken')` in an abstract parent asks about the runtime
            // subclass (php-cs-fixer's AbstractTransformer). Fold `false` only
            // when no class below it declares the method either.
            if ($found || $args[0]->kind === Node::KIND_STRING_CONST
                || !$this->subclassDeclaresMethod($cls, $m)) {
                return $this->biConstBool($this->reflEvalArgs($args), $found);
            }
            if ($args[0]->type->kind === Type::KIND_OBJ) {
                return $this->biMethodExistsByClassId($args, $cls, $m);
            }
        }
        $k = $args[0]->type->kind;
        if ($m !== '' && !$this->moduleIsLibrary
            && ($k === Type::KIND_CELL || ($k === Type::KIND_OBJ && !$this->isClosureClass($args[0]->type->class ?? '')))) {
            return $this->biMethodExistsErased($args, $m);
        }
        return $this->biMethodExistsDynamic($args);
    }

    /**
     * `method_exists($v, 'm')` over a value whose class is known only at run time: its class id
     * against the classes the name table lists `m` for. The table search costs `get_class()`
     * plus name compares over shared namespace prefixes — Laravel asks it per middleware per
     * request, and the `__call`-reroute predicate twice per erased call. A library module does
     * not see the program's classes and keeps the table; a boxed STRING (a class name) too.
     * @param Node[] $args
     */
    private function biMethodExistsErased(array $args, string $m): string
    {
        // A closure carries no class id: its methods go through the table, which knows `Closure`.
        $lm = \strtolower($m);
        if (\in_array($lm, ['__construct', '__invoke', 'bind', 'bindto', 'call', 'fromcallable', 'getcurrent'], true)) {
            return $this->biMethodExistsDynamic($args);
        }
        $this->ensureMethodClassIds();
        $ids = $this->methodClassIds[\strtolower($m)] ?? [];
        if ($args[0]->type->kind !== Type::KIND_CELL) {
            return $this->emitClassIdTest($args[0], $ids);
        }
        return $this->biMethodExistsErasedCell($args, $ids);
    }

    /**
     * Build {@see $methodClassIds}: lower-cased method name => the ids of every class (enum, `Closure`)
     * that has it, inherited included — what `method_exists($obj, 'm')` answers per class.
     */
    private function ensureMethodClassIds(): void
    {
        if ($this->methodClassIds === null) {
            $idx = [];
            foreach ($this->reflMethodOwners() as $owner) {
                $cd = $this->classes[$owner] ?? null;
                $ed = $this->enums[$owner] ?? null;
                $id = $cd !== null ? $cd->classId : ($ed !== null ? $ed->classId : 0);
                if ($id <= 0 || ($cd !== null && $cd->isStruct)) { continue; }
                $seen = [];
                foreach ($this->reflAllMethods($owner) as $mm) {
                    $lc = \strtolower((string)$mm);
                    if (isset($seen[$lc])) { continue; }
                    $seen[$lc] = true;
                    $idx[$lc][] = $id;
                }
            }
            $this->methodClassIds = $idx;
        }
    }

    /**
     * {@see biMethodExistsErased} over a cell subject: a class name or an object, decided at run time.
     * @param Node[] $args
     * @param int[] $ids
     */
    private function biMethodExistsErasedCell(array $args, array $ids): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $w = $this->lastValue;
        $sn = '__mex' . \substr($this->ssa->allocReg(), 2);
        $slot = $this->ssa->allocReg();
        $res = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n  store i64 " . $w . ', ptr ' . $slot . "\n";
        $out .= '  ' . $res . " = alloca i64\n";
        $this->locals->slots[$sn] = $slot;
        $out .= $this->cellTagIr($w);
        $isStr = $this->ssa->allocReg();
        $out .= '  ' . $isStr . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
        $strL = $this->ssa->allocLabel('mex.str');
        $objL = $this->ssa->allocLabel('mex.obj');
        $doneL = $this->ssa->allocLabel('mex.done');
        $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $objL . "\n";
        $out .= $strL . ":\n";
        $out .= $this->biMethodExistsDynamic([new \Compile\Mir\LoadLocal($sn, Type::cell()), $args[1]]);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n  br label %" . $doneL . "\n";
        $out .= $objL . ":\n";
        $out .= $this->classIdTestTail(new \Compile\Mir\LoadLocal($sn, Type::cell()), $ids, $w);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n  br label %" . $doneL . "\n";
        $out .= $doneL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `method_exists($obj, 'm')` whose answer depends only on WHICH subclass of
     * the static class `$obj` is: a class-id membership test over the classes
     * below `$cls` that have `m`. The runtime scan compared the name against
     * every (class, method) row with strcasecmp — php-cs-fixer's
     * AbstractTransformer::process asks it for every transformer of every file,
     * 4% of the whole run.
     * @param Node[] $args
     */
    private function biMethodExistsByClassId(array $args, string $cls, string $m): string
    {
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToPtr();
        $obj = $this->lastValue;
        $out .= $this->emitLoadClassId($obj);
        $cid = $this->classIdReg;
        $acc = 'false';
        foreach ($this->classes as $cd) {
            if (!$this->classIsA($cd->name, $cls) || !$this->classHasMethodCI($cd->name, $m)) { continue; }
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $cid . ', ' . (string)$cd->classId . "\n";
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $acc . ', ' . $eq . "\n";
            $acc = $or;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $acc . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Does `$cls` or an ancestor declare `$m`? Method names are
     *  case-insensitive in php. */
    private function classHasMethodCI(string $cls, string $m): bool
    {
        if ($this->resolveMethodClass($cls, $m) !== '') { return true; }
        if ((\strcasecmp($cls, 'Closure') === 0 || $this->isClosureClass($cls)) && \in_array(\strtolower($m), ['__construct', '__invoke'], true)) { return true; }
        foreach ($this->reflAllMethods($cls) as $name) {
            if (\strcasecmp((string)$name, $m) === 0) { return true; }
        }
        return false;
    }

    /**
     * The classes the method tables list: every class, every enum (one without methods
     * owns no ClassDef) and `Closure`, whose closures are classes of their own.
     * @return string[]
     */
    private function reflMethodOwners(): array
    {
        $o = [];
        foreach ($this->classes as $cd) {
            if (!$this->isClosureClass($cd->name)) { $o[$cd->name] = true; }
        }
        foreach ($this->enums as $ed) { $o[$ed->name] = true; }
        $o['Closure'] = true;
        $names = [];
        foreach ($o as $n => $_) { $names[] = (string)$n; }
        return $names;
    }

    /** Whether a class that is-a `$cls` (other than itself) declares `$m`. */
    private function subclassDeclaresMethod(string $cls, string $m): bool
    {
        foreach ($this->classes as $cd) {
            $nm = $cd->name;
            if ($nm !== $cls && $this->classIsA($nm, $cls) && $this->classHasMethodCI($nm, $m)) {
                return true;
            }
        }
        return false;
    }

    /** Class-name C string (ptr) of a method_exists/get_class_methods subject: a name, an object, or an erased cell of either. */
    private function emitSubjectClassName(Node $subject): string
    {
        if ($this->subjectIsString($subject)) {
            $out = $this->emitPtrArg($subject, true);
            $clsP = $this->lastValue;
        } elseif ($subject->type->kind === Type::KIND_CELL) {
            // An erased subject is a class NAME or an object only at run time:
            // get_class() of the name answered '' (`method_exists($cls, $m)`
            // over a `mixed $cls` was always false).
            $out = $this->emitNode($subject);
            $out .= $this->coerceToI64();
            $w = $this->lastValue;
            $out .= $this->cellTagIr($w);
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
            $strL = $this->ssa->allocLabel('mex.str');
            $objL = $this->ssa->allocLabel('mex.obj');
            $joinL = $this->ssa->allocLabel('mex.join');
            $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $objL . "\n";
            $out .= $strL . ":\n";
            $sm = $this->ssa->allocReg();
            $out .= '  ' . $sm . ' = and i64 ' . $w . ", 281474976710655\n";
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $sm . " to ptr\n";
            $out .= '  br label %' . $joinL . "\n";
            $out .= $objL . ":\n";
            $sn = '__mex' . \substr($this->ssa->allocReg(), 2);
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 ' . $w . ', ptr ' . $slot . "\n";
            $this->locals->slots[$sn] = $slot;
            $out .= $this->biGetClass([new \Compile\Mir\LoadLocal($sn, Type::cell())]);
            $out .= $this->coerceToPtr();
            $op = $this->lastValue;
            $objEnd = $this->ssa->allocLabel('mex.objend');
            $out .= '  br label %' . $objEnd . "\n" . $objEnd . ":\n";
            $out .= '  br label %' . $joinL . "\n";
            $out .= $joinL . ":\n";
            $clsP = $this->ssa->allocReg();
            $out .= '  ' . $clsP . ' = phi ptr [ ' . $sp . ', %' . $strL . ' ], [ ' . $op . ', %' . $objEnd . " ]\n";
        } else {
            $out = $this->biGetClass([$subject]);
            $clsP = $this->lastValue;
        }
        $this->lastValue = $clsP;
        return $out;
    }

    /**
     * `method_exists($o, $m)` where the class or the method name is only known
     * at RUNTIME — a scan of the closed-world (class, method) table
     * ({@see EmitLlvmModule}). Exactly what `function_exists($var)` does, and
     * fixed for the same reason: the fold answered FALSE for every non-literal
     * argument, silently, and a dispatcher asking `method_exists($obj, $method)`
     * is the normal way to ask. The literal form still folds; both are decided
     * by the same enumeration ({@see reflAllMethods}), so they agree.
     *
     * The class name comes from {@see biGetClass} for an object receiver, which
     * already knows how to read a class id out of an obj / cell / unknown slot
     * and hand back the display name — the same name the table is built from.
     * A STRING receiver IS the class name.
     * @param Node[] $args
     */
    private function biMethodExistsDynamic(array $args, bool $forCallable = false): string
    {
        // php's own answer to a one-argument call is an ArgumentCountError, but
        // a COMPILER CRASH is the worst possible answer to any program: reading
        // `$args[1]` here is an undefined index under Zend and a null node —
        // SIGSEGV inside emitNode — self-hosted. The old fold had the same hole
        // through reflLitStr.
        if (\count($args) < 2) {
            return $this->biConstBool($this->reflEvalArgs($args), false);
        }
        $this->rt->needsMethodExists = true;
        $out = $this->emitSubjectClassName($args[0]);
        $clsP = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $mP = $this->lastValue;
        $r = $this->ssa->allocReg();
        $fn = $forCallable ? '__mir_callable_method_exists' : '__mir_method_exists';
        $out .= '  ' . $r . ' = call i64 @' . $fn . '(ptr ' . $clsP
              . ', ptr ' . $mP . ")\n";
        $out .= $this->freeStrTemp($args[1], $mP);
        return $this->finishI64($out, $r);
    }

    /**
     * property_exists($obj|'C', 'p') — walk the parent chain for the prop.
     * @param Node[] $args
     */
    private function biPropertyExists(array $args): string
    {
        $out = $this->biPropertyExistsDeclared($args);
        // An OBJECT also answers for its dynamic properties (the bag). Only a
        // statically-typed object read twice for free (a local, a literal name).
        $o = $args[0] ?? null;
        $k = $args[1] ?? null;
        if ($o === null || $k === null || $o->kind !== Node::KIND_LOAD_LOCAL
            || $o->type->kind !== Type::KIND_OBJ
            || ($k->kind !== Node::KIND_STRING_CONST && $k->kind !== Node::KIND_LOAD_LOCAL)) {
            return $out;
        }
        $cd = $this->classes[$o->type->class ?? ''] ?? null;
        if ($cd !== null && !$cd->usesBag()) { return $out; }
        $declared = $this->lastValue;
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 ' . $declared . ', ptr ' . $slot . "\n";
        $out .= $this->emitNode($o);
        $out .= $this->coerceToPtr();
        $objPtr = $this->lastValue;
        $out .= $cd !== null ? $this->emitBagPtrAt($objPtr, $cd->bagOffset()) : $this->emitBagOfUnknownClass($objPtr);
        $bagP = $cd !== null ? $this->bagPtrReg : $this->lastValue;
        $out .= $this->emitPtrArg($k);
        $keyP = $this->lastValue;
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp eq ptr ' . $bagP . ", null\n";
        $safe = $this->ssa->allocReg();
        $out .= '  ' . $safe . ' = select i1 ' . $nz . ', ptr @__mir_zero_word, ptr ' . $bagP . "\n";
        $has = $this->ssa->allocReg();
        $out .= '  ' . $has . ' = call i64 @__mir_array_isset_str(ptr ' . $safe . ', ptr ' . $keyP . ", i64 0, i64 0)\n";
        $d = $this->ssa->allocReg();
        $out .= '  ' . $d . ' = icmp ne i64 ' . $declared . ", 0\n";
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = icmp ne i64 ' . $has . ", 0\n";
        $o2 = $this->ssa->allocReg();
        $out .= '  ' . $o2 . ' = or i1 ' . $d . ', ' . $h . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $o2 . " to i64\n";
        return $this->finishI64($out, $r);
    }

    /** @param Node[] $args */
    private function biPropertyExistsDeclared(array $args): string
    {
        if (\count($args) < 2) {
            return $this->biConstBool($this->reflEvalArgs($args), false);
        }
        $cls = $this->reflClassName($args[0]);
        $p = $this->reflLitStr($args[1]);
        if ($cls !== '' && $p !== '') {
            $out = $this->reflEvalArgs($args);
            return $this->biConstBool($out, $this->reflPropertyDecl($cls, $p) !== '');
        }
        // A runtime class or property name — the same table scan
        // {@see biMethodExistsDynamic} uses, over the property rows, and the
        // same short-argument guard.
        if (\count($args) < 2) {
            return $this->biConstBool($this->reflEvalArgs($args), false);
        }
        $this->rt->needsPropExists = true;
        if ($this->subjectIsString($args[0])) {
            $out = $this->emitPtrArg($args[0], true);
            $clsP = $this->lastValue;
        } else {
            $out = $this->biGetClass([$args[0]]);
            $clsP = $this->lastValue;
        }
        $out .= $this->emitPtrArg($args[1]);
        $pP = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_property_exists(ptr ' . $clsP
              . ', ptr ' . $pP . ")\n";
        $out .= $this->freeStrTemp($args[1], $pP);
        return $this->finishI64($out, $r);
    }

    /** Every property name visible on $cls — own plus inherited plus static,
     *  which is what php's property_exists() answers over.
     *  @return string[] */
    private function reflAllProps(string $cls): array
    {
        $names = [];
        $seen = [];
        $c = $cls;
        while ($c !== '') {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { break; }
            foreach ($cd->propertyNames as $p) {
                if ($cd->isShadowSlot($p)) { continue; }
                if (!isset($seen[$p])) { $seen[$p] = true; $names[] = $p; }
            }
            foreach ($cd->staticPropNames as $p) {
                if (!isset($seen[$p])) { $seen[$p] = true; $names[] = $p; }
            }
            $c = $cd->parent;
        }
        return $names;
    }

    /** The ancestor class that declares property $p, or '' if none. */
    private function reflPropertyDecl(string $cls, string $p): string
    {
        $c = $cls;
        while ($c !== '') {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { return ''; }
            if ($cd->propertyOffset($p) !== -1) { return $c; }
            $c = $cd->parent;
        }
        return '';
    }

    /**
     * The `allow_string` third argument, folded. php's defaults are OPPOSITE —
     * `is_a(..., false)`, `is_subclass_of(..., true)` — so the default is the
     * caller's to pass. `null` means the argument is a RUNTIME value and cannot
     * be folded; {@see biIsA} answers that with a real branch rather than
     * guessing the default, which answered `n` for a `$flag` that was true.
     * @param Node[] $args
     */
    private function allowStringArg(array $args, bool $default): ?bool
    {
        if (\count($args) < 3) { return $default; }
        $a = $args[2];
        if ($a->kind === Node::KIND_BOOL_CONST) { return (bool)$a->value; }
        if ($a->kind === Node::KIND_INT_CONST) { return $a->value !== 0; }
        return null;
    }

    /**
     * Whether the SUBJECT is a class-name STRING rather than an object. php
     * only resolves a string subject as a class name when `allow_string` is on;
     * with it off the answer is false however related the two classes are.
     */
    private function subjectIsString(Node $a): bool
    {
        return $a->kind === Node::KIND_STRING_CONST
            || ($a->type->kind ?? -1) === Type::KIND_STRING;
    }

    /** is_a($obj|'C', 'X') / is_subclass_of (strict — excludes the class itself).
     *  Reuses the instanceof ancestor+interface walk ({@see classIsA}).
     *
     *  `$allowString` is php's third argument. Ignoring it answered `y` for
     *  `is_a('Derived', 'Base')` where php answers `n`: the subject is a STRING
     *  and is_a's default is false, so php never resolves it as a class name.
     *  `reflClassName` cannot see the difference — it returns the literal for a
     *  string and the class for an object — so the test has to be made here,
     *  before the fold. */
    /**
     * @param Node[] $args
     */
    private function biIsA(array $args, bool $strict, ?bool $allowString = true): string
    {
        // An ERASED local subject with allow_string on is a string or an object, known only at run time: pick the
        // arm by tag. `is_a($class, VoterInterface::class, true)` over a `mixed` class name read false.
        $sk = $args[0]->type->kind;
        if ($allowString === true && ($sk === Type::KIND_CELL || $sk === Type::KIND_UNKNOWN)
            && $args[0]->kind === Node::KIND_LOAD_LOCAL) {
            $fn = $strict ? 'is_subclass_of' : 'is_a';
            $bool = Type::bool_();
            $strArm = new \Compile\Mir\Call($fn, [
                new \Compile\Mir\Call('strval', [$args[0]], Type::string_()),
                $args[1],
                new \Compile\Mir\BoolConst(true, $bool),
            ], $bool);
            $objArm = new \Compile\Mir\Call($fn, [
                $args[0],
                $args[1],
                new \Compile\Mir\BoolConst(false, $bool),
            ], $bool);
            $isStr = new \Compile\Mir\Call('is_string', [$args[0]], $bool);
            return $this->emitNode(new \Compile\Mir\Ternary($isStr, $strArm, $objArm, $bool));
        }
        // allow_string only ever matters for a STRING subject: an object is
        // resolved either way.
        if ($this->subjectIsString($args[0])) {
            // A string subject with allow_string off is false in php whatever
            // the classes are, so nothing below needs to run. The arguments are
            // still emitted for their side effects.
            if ($allowString === false) {
                return $this->biConstBool($this->reflEvalArgs($args), false);
            }
            // A RUNTIME flag: the class relation is still a compile-time fact,
            // so the branch is a select over the folded answer and 0. The flag
            // is emitted HERE and the recursive call gets the two-argument
            // slice, so each argument is emitted exactly once, in php's order.
            if ($allowString === null) {
                $out = $this->biIsA([$args[0], $args[1]], $strict, true);
                $val = $this->lastValue;
                $out .= $this->emitNode($args[2]);
                $out .= $this->coerceToI64();
                $c = $this->ssa->allocReg();
                $out .= '  ' . $c . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = select i1 ' . $c . ', i64 ' . $val . ", i64 0\n";
                $this->lastValue = $r;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        $target = $this->reflClassName($args[1]);
        if ($target !== '' && $args[1]->kind === Node::KIND_STRING_CONST) { $target = $this->declaredTypeCase($target); }
        // `Closure` has no ClassDef to fold against.
        if ($args[1]->kind === Node::KIND_STRING_CONST && \strtolower($target) === 'closure'
            && !$this->subjectIsString($args[0])) {
            return $strict
                ? $this->biConstBool($this->reflEvalArgs($args), false)
                : $this->emitClosureTest($args[0]);
        }
        // A runtime-valued target class (`$obj instanceof $cls`, lowered to is_a):
        // the name is only known at runtime, so enumerate the module's classes and
        // match the runtime string against each, testing the operand's class_id
        // against that class's is-a id set (same idiom as emitNewDynObj).
        if ($this->classArgIsObject($args[1]) || ($target === '' && $this->classArgIsRuntime($args[1]))) {
            return $this->biIsADynamic($args, $strict, $allowString === true);
        }
        $sub = $this->reflClassName($args[0]);
        // A runtime STRING subject with allow_string on — `is_a($class,
        // Driver::class, true)`, which is EVERY 3-argument site in the pinned
        // corpus. `reflClassName` answers '' for a variable, so the fold below
        // said false for a name that names a real subclass. The class relation
        // is still compile-time: only "which name is it" is runtime, so this is
        // a string compare against the classes that already ARE-A the target.
        if ($target !== '' && $sub === '' && $this->subjectIsString($args[0])) {
            return $this->biIsAStringSubject($args, $strict, $target);
        }
        // A runtime SUBJECT. `reflClassName` answers '' for an erased slot and,
        // for an INTERFACE-typed one, a name that has no ClassDef — and
        // `classIsA` bails on the first unknown name. Either way the fold below
        // answered FALSE for a value whose class is simply not a compile-time
        // fact. `instanceof` never had the problem (it reads the descriptor at
        // slot 0), and `$x instanceof $cls` LOWERS TO is_a ({@see
        // Parser::…instanceof}), so the hole was dynamic-instanceof too.
        // The target is a literal here, so its id set is compile-time; only the
        // subject needs the runtime read.
        if ($target !== '' && $args[1]->kind === Node::KIND_STRING_CONST
            && !isset($this->classes[$sub])
            && $this->subjectNeedsRuntimeClass($args[0])
        ) {
            $ids = $this->instanceofMatchIds($target);
            if ($strict) {
                // is_subclass_of is PROPER: drop the target's own id, exactly
                // the way the runtime-name table does ({@see EmitLlvmModule::isaDynTable}).
                $ownId = isset($this->classes[$target]) ? $this->classes[$target]->classId : -1;
                $keep = [];
                foreach ($ids as $id) { if ($id !== $ownId) { $keep[] = $id; } }
                $ids = $keep;
            }
            return $this->emitClassIdTest($args[0], $ids);
        }
        $out = $this->reflEvalArgs($args);
        $r = $sub !== '' && $target !== ''
            && (!$strict || $sub !== $target)
            && $this->classIsA($sub, $target);
        return $this->biConstBool($out, $r);
    }

    /**
     * `is_a($nameVar, 'Target', true)` — the subject is a class-name STRING
     * only known at runtime. Every class that is-a the target is known HERE, so
     * the test is `strcmp(subject, "C") == 0` OR-ed over that set; no class-id
     * read, because a string has no descriptor to read one from.
     *
     * php matches class names case-insensitively, so the compare folds ASCII case.
     * @param Node[] $args
     */
    private function biIsAStringSubject(array $args, bool $strict, string $target): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        // A minted subject (`strval($x)` — what an erased subject is unboxed by,
        // {@see biIsA} — or `strtolower(...)`) is consumed by the compares and
        // dropped here: Laravel's Container::build leaked one class name per make().
        $fresh = $this->isFreshStringTemp($args[0]) ? $this->lastValue : '';
        $strP = $this->ssa->allocReg();
        $out .= '  ' . $strP . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
        $out .= $this->emitNode($args[1]);
        $out .= $this->realClassName($strP);
        $strP = $this->lastValue;
        $acc = '';
        foreach ($this->classes as $name => $cd) {
            if ($strict && $name === $target) { continue; }
            if (!$this->classIsA($name, $target)) { continue; }
            $lit = $this->strLitId($this->pool->intern($name));
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @__mir_name_icmp(ptr ' . $strP . ', ptr ' . $lit . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            if ($acc === '') { $acc = $eq; continue; }
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $acc . ', ' . $eq . "\n";
            $acc = $or;
        }
        if ($fresh !== '') { $out .= $this->rcReleaseReg($fresh, 'str'); }
        if ($acc === '') { return $this->biConstBool($out, false); }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $acc . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The declared name behind the runtime class name in `$ptr` ({@see \Compile\Mir\RuntimeLibrary}): php skips a
     *  leading `\` and resolves a `class_alias()`. Leaves the pointer in `lastValue`. */
    private function realClassName(string $ptr): string
    {
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return '  ' . $r . ' = call ptr @__mc_class_real_name(ptr ' . $ptr . ")\n";
    }

    /** True when the SUBJECT's class can only be known at runtime: an erased
     *  carrier, or an object whose static type names no class this module
     *  defines (an interface / a `Foo|Bar` union / bare `object`). A statically
     *  non-object subject keeps the constant fold — reading a class id out of a
     *  string or an int is a wild load. */
    private function subjectNeedsRuntimeClass(Node $arg): bool
    {
        $k = $arg->type->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) { return true; }
        if ($k !== Type::KIND_OBJ) { return false; }
        // An ENUM case travels as an ORDINAL and a closure carries no class
        // descriptor at slot 0, so neither may be read as an object pointer.
        $c = $arg->type->class ?? '';
        return !($c !== '' && ($this->isEnumClass($c) || $this->isClosureClass($c)));
    }

    /** A target-class arg that is an OBJECT (`$x instanceof $obj`): php tests against the
     *  object's runtime class. An enum case carries no class descriptor. */
    private function classArgIsObject(Node $arg): bool
    {
        if ($this->isClosureValueType($arg->type)) { return true; }
        if ($arg->type->kind !== Type::KIND_OBJ) { return false; }
        $c = $arg->type->class ?? '';
        return !($c !== '' && $this->isEnumClass($c));
    }

    /** A target-class arg named by a runtime value (string / cell / unknown),
     *  not a compile-time class name. */
    private function classArgIsRuntime(Node $arg): bool
    {
        $k = $arg->type->kind;
        return $k === Type::KIND_STRING || $k === Type::KIND_CELL
            || $k === Type::KIND_UNKNOWN;
    }

    /** is_a / is_subclass_of with a runtime target class name. Loads the
     *  operand's class_id once (guarding null / non-object cells / scalars),
     *  then ORs, over every module class C, `strcmp(name,"C")==0 AND class_id
     *  in idsOf(C)`. `idsOf` is C's is-a set (descendants + implementers); the
     *  strict form drops C's own id (proper-subclass only). */
    /**
     * @param Node[] $args
     */
    private function biIsADynamic(array $args, bool $strict, bool $allowString = false): string
    {
        // A scalar operand (string/int/float/bool/null) is an instance of
        // nothing — the 2-arg is_a never treats a string as a class name.
        $ok = $args[0]->type->kind;
        if ($ok === Type::KIND_STRING && $allowString) {
            // …unless allow_string is on and BOTH names are runtime strings.
            // `getAttributes($className, IS_INSTANCEOF)` inside the reflection
            // prelude is exactly that, and it answered a flat FALSE: the
            // string-subject arm needs a literal TARGET to enumerate against,
            // and the dynamic-target arm reads a class id off what is only a
            // string. Neither can serve, so the closed world's is-a EDGES go
            // into a table and the two names are matched against it at runtime.
            $this->rt->needsClassIsa = true;
            $out = $this->emitPtrArg($args[0], true);
            $subP = $this->lastValue;
            $out .= $this->emitPtrArg($args[1], true);
            $tgtP = $this->lastValue;
            $out .= $this->realClassName($subP);
            $subP = $this->lastValue;
            $out .= $this->realClassName($tgtP);
            $tgtP = $this->lastValue;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__mir_class_isa(ptr ' . $subP
                  . ', ptr ' . $tgtP . ")\n";
            if (!$strict) { return $this->finishI64($out, $r); }
            // is_subclass_of is PROPER: the class is not its own subclass, so a
            // name equal to the target loses.
            $this->rt->needsStrcmp = true;
            $same = $this->ssa->allocReg();
            $out .= '  ' . $same . ' = call i32 @__mir_name_icmp(ptr ' . $subP
                  . ', ptr ' . $tgtP . ")\n";
            $isSame = $this->ssa->allocReg();
            $out .= '  ' . $isSame . ' = icmp eq i32 ' . $same . ", 0\n";
            $rr = $this->ssa->allocReg();
            $out .= '  ' . $rr . ' = select i1 ' . $isSame . ', i64 0, i64 ' . $r . "\n";
            return $this->finishI64($out, $rr);
        }
        if ($ok === Type::KIND_STRING || $ok === Type::KIND_INT
            || $ok === Type::KIND_FLOAT || $ok === Type::KIND_BOOL
            || $ok === Type::KIND_NULL || $args[0]->type->isArray()) {
            $out = $this->reflEvalArgs($args);
            return $this->biConstBool($out, false);
        }
        $this->rt->needsStrcmp = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->coerceToI64();
        $obj = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $tgtWord = $this->lastValue;
        $strP = $this->ssa->allocReg();
        $tkind = $args[1]->type->kind;
        if ($tkind === Type::KIND_CELL) {
            // A boxed word is no address: a string payload is stripped, a
            // scalar rendered. (An object cell takes the class-id arm below.)
            $this->rt->needsCellToStrPtr = true;
            $this->rt->needsTaggedToStr = true;
        } else {
            $out .= '  ' . $strP . ' = inttoptr i64 ' . $tgtWord . " to ptr\n";
        }

        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $slot . "\n";
        $objL = $this->ssa->allocLabel('isa.obj');
        $doneL = $this->ssa->allocLabel('isa.done');
        $enumCid = '';
        $subCls = $ok === Type::KIND_OBJ ? ($args[0]->type->class ?? '') : '';
        if ($subCls !== '' && isset($this->enums[$subCls]) && $this->enums[$subCls]->classId > 0) {
            $enumCid = (string)$this->enums[$subCls]->classId;
        }

        if ($ok === Type::KIND_CELL) {
            $out .= $this->cellTagIr($obj);
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
            $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $doneL . "\n";
            $out .= $objL . ":\n";
            $payload = $this->ssa->allocReg();
            $out .= '  ' . $payload . ' = and i64 ' . $obj . ", 281474976710655\n";
            $objp = $this->ssa->allocReg();
            $out .= '  ' . $objp . ' = inttoptr i64 ' . $payload . " to ptr\n";
        } elseif ($enumCid !== '') {
            // A statically typed enum case travels as its ORDINAL — no object to read an id from, and 0 is a case.
            $out .= '  br label %' . $objL . "\n" . $objL . ":\n";
            $objp = 'null';
        } else {
            $isNull = $this->ssa->allocReg();
            $out .= '  ' . $isNull . ' = icmp eq i64 ' . $obj . ", 0\n";
            $out .= '  br i1 ' . $isNull . ', label %' . $doneL . ', label %' . $objL . "\n";
            $out .= $objL . ":\n";
            $objp = $this->ssa->allocReg();
            $out .= '  ' . $objp . ' = inttoptr i64 ' . $obj . " to ptr\n";
        }
        if ($enumCid !== '') {
            $cid = $enumCid;
        } else {
            $out .= $this->emitClassIdOrClosure($obj, $objp, $args[0]->type);
            $cid = $this->classIdReg;
        }
        // The target NAME is a runtime string, so the class relation is looked
        // up, not unrolled: one module table over every class, interface and
        // enum ({@see EmitLlvmModule::isaDynTable}). An arm per candidate was a
        // strcmp chain the size of the class table at EVERY site — 1 264 of
        // them in one symfony resolver, and clang's SLP vectorizer spent seconds
        // on each.
        $this->rt->needsIsaDyn = true;
        // `$x instanceof $obj`: the target is the OBJECT's class, not a name.
        $tk = $args[1]->type->kind;
        $tgtI = $tgtWord;
        $tobjL = '';
        $tgtIsObj = $tk === Type::KIND_OBJ || $tk === Type::KIND_CLOSURE;
        if ($tgtIsObj || $tk === Type::KIND_CELL || $tk === Type::KIND_UNKNOWN) {
            $tobjL = $this->ssa->allocLabel('isa.tobj');
            $tstrL = $this->ssa->allocLabel('isa.tstr');
            if ($tgtIsObj) {
                $isObjT = $this->ssa->allocReg();
                $out .= '  ' . $isObjT . ' = icmp ne i64 ' . $tgtI . ", 0\n";
                $out .= '  br i1 ' . $isObjT . ', label %' . $tobjL . ', label %' . $doneL . "\n";
                $out .= $tobjL . ":\n";
                $tp = $this->ssa->allocReg();
                $out .= '  ' . $tp . ' = inttoptr i64 ' . $tgtI . " to ptr\n";
            } elseif ($tk === Type::KIND_UNKNOWN) {
                // An ERASED target is a raw pointer: an object carries the rc tag
                // at -8, a closure its own tag, a string neither.
                $chkL = $this->ssa->allocLabel('isa.tchk');
                $nzT = $this->ssa->allocReg();
                $out .= '  ' . $nzT . ' = icmp ugt i64 ' . $tgtI . ", 65535\n";
                $out .= '  br i1 ' . $nzT . ', label %' . $chkL . ', label %' . $tstrL . "\n";
                $out .= $chkL . ":\n";
                $tp = $this->ssa->allocReg();
                $out .= '  ' . $tp . ' = inttoptr i64 ' . $tgtI . " to ptr\n";
                $mpT = $this->ssa->allocReg();
                $out .= '  ' . $mpT . ' = getelementptr inbounds i8, ptr ' . $tp . ", i64 -8\n";
                $mvT = $this->ssa->allocReg();
                $out .= '  ' . $mvT . ' = load i64, ptr ' . $mpT . "\n";
                $hasTag = $this->ssa->allocReg();
                $out .= '  ' . $hasTag . ' = icmp eq i64 ' . $mvT . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
                $out .= $this->closureTestIr($tgtI, $args[1]->type);
                $isCloT = $this->ssa->allocReg();
                $out .= '  ' . $isCloT . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                $isObjT = $this->ssa->allocReg();
                $out .= '  ' . $isObjT . ' = or i1 ' . $hasTag . ', ' . $isCloT . "\n";
                $out .= '  br i1 ' . $isObjT . ', label %' . $tobjL . ', label %' . $tstrL . "\n";
                $out .= $tobjL . ":\n";
            } else {
                $out .= $this->cellTagIr($tgtI);
                $isObjT = $this->ssa->allocReg();
                $out .= '  ' . $isObjT . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
                $out .= '  br i1 ' . $isObjT . ', label %' . $tobjL . ', label %' . $tstrL . "\n";
                $out .= $tobjL . ":\n";
                $tpay = $this->ssa->allocReg();
                $out .= '  ' . $tpay . ' = and i64 ' . $tgtI . ", 281474976710655\n";
                $tp = $this->ssa->allocReg();
                $out .= '  ' . $tp . ' = inttoptr i64 ' . $tpay . " to ptr\n";
            }
            $out .= $this->emitClassIdOrClosure($tgtI, $tp, $args[1]->type);
            $tcid = $this->classIdReg;
            $thit = $this->ssa->allocReg();
            $out .= '  ' . $thit . ' = call i64 @' . $this->mirHelperSym('__mir_isa_dyn_id') . '(i64 ' . $cid . ', i64 ' . $tcid
                  . ', i64 ' . ($strict ? '1' : '0') . ")\n";
            $out .= '  store i64 ' . $thit . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $doneL . "\n";
            if (!$tgtIsObj) {
                $out .= $tstrL . ":\n";
                if ($tk === Type::KIND_CELL) {
                    $out .= '  ' . $strP . ' = call ptr @__manticore_cell_to_strptr_s(i64 ' . $tgtWord . ")\n";
                }
            }
        }
        $hit = $this->ssa->allocReg();
        $out .= '  ' . $hit . ' = call i64 @' . $this->mirHelperSym('__mir_isa_dyn') . '(i64 ' . $cid . ', ptr ' . $strP
              . ', i64 ' . ($strict ? '1' : '0') . ")\n";
        $out .= '  store i64 ' . $hit . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * get_parent_class($obj|'C') — parent name string, or boxed false.
     * @param Node[] $args
     */
    private function biGetParentClass(array $args): string
    {
        $this->rt->needsTagged = true;
        $cls = \count($args) >= 1 ? $this->reflClassName($args[0]) : '';
        if (\count($args) >= 1 && ($cls === '' || !isset($this->classes[$cls]))) {
            return $this->biGetParentClassDynamic($args[0]);
        }
        $out = \count($args) >= 1 ? $this->reflEvalArgs($args) : '';
        $parent = ($cls !== '' && isset($this->classes[$cls]))
            ? \ltrim($this->classes[$cls]->parent, '\\') : '';
        $r = $this->ssa->allocReg();
        if ($parent === '') {
            $out .= '  ' . $r . " = call i64 @__manticore_box_bool(i64 0)\n";
        } else {
            $out .= '  ' . $r . ' = call i64 @__manticore_box_ptr(ptr '
                  . $this->litStr($parent) . ")\n";
        }
        // Both arms are a direct box call on $r — chosen at COMPILE time
        // (the class table is closed), so $r is boxed by construction either
        // way, not a runtime merge of a boxed and an unboxed path.
        $this->markCellBoxed($r);
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** get_parent_class() of a class only the registry knows — a runtime name, an erased object, a class the module pruned.
     *  The parent's NAME rides in the rmeta, so no second lookup. */
    private function biGetParentClassDynamic(Node $arg): string
    {
        $this->rt->needsStrcmp = true;
        $out = $this->emitSubjectClassName($arg);
        $nameP = $this->lastValue;
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = call i64 @__mc_refl_find(ptr ' . $nameP . ")\n";
        $none = $this->ssa->allocReg();
        $out .= '  ' . $none . ' = icmp eq i64 ' . $h . ", 0\n";
        $haveL = $this->ssa->allocLabel('gpc.have');
        $yesL = $this->ssa->allocLabel('gpc.yes');
        $noL = $this->ssa->allocLabel('gpc.no');
        $endL = $this->ssa->allocLabel('gpc.end');
        $out .= '  br i1 ' . $none . ', label %' . $noL . ', label %' . $haveL . "\n";
        $out .= $haveL . ":\n";
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = inttoptr i64 ' . $h . " to ptr\n";
        $pp = $this->ssa->allocReg();
        $out .= '  ' . $pp . ' = getelementptr i8, ptr ' . $hp . ', i64 ' . (string)\Compile\MemoryAbi::RMETA_PARENT_NAME_OFFSET . "\n";
        $pn = $this->ssa->allocReg();
        $out .= '  ' . $pn . ' = load ptr, ptr ' . $pp . "\n";
        $pnull = $this->ssa->allocReg();
        $out .= '  ' . $pnull . ' = icmp eq ptr ' . $pn . ", null\n";
        $out .= '  br i1 ' . $pnull . ', label %' . $noL . ', label %' . $yesL . "\n";
        $out .= $yesL . ":\n";
        $b1 = $this->ssa->allocReg();
        $out .= '  ' . $b1 . ' = call i64 @__manticore_box_ptr(ptr ' . $pn . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $noL . ":\n";
        $b0 = $this->ssa->allocReg();
        $out .= '  ' . $b0 . " = call i64 @__manticore_box_bool(i64 0)\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi i64 [ ' . $b1 . ', %' . $yesL . ' ], [ ' . $b0 . ', %' . $noL . " ]\n";
        $this->markCellBoxed($r);
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** get_class_methods($obj|'C') — vec[cell] of declared + inherited method
     *  names. The full list is known at compile time → a fixed append chain. */
    /**
     * @param Node[] $args
     */
    private function biGetClassMethods(array $args): string
    {
        $this->rt->needsTagged = true;
        $cls = $this->reflClassName($args[0]);
        if ($cls === '' && $args[0]->kind !== Node::KIND_STRING_CONST
            && ($this->subjectIsString($args[0]) || $args[0]->type->kind === Type::KIND_CELL)) {
            // A class name only known at run time: look it up in the closed-world table.
            $this->rt->needsClassMethods = true;
            $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
            $out = $this->emitSubjectClassName($args[0]);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call ptr @__mir_class_methods(ptr ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $out = $this->reflEvalArgs($args);
        $names = $this->reflAllMethods($cls);
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = call ptr @__mir_array_alloc(i64 '
              . (string)\count($names) . ")\n";
        foreach ($names as $nm) {
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = call i64 @__manticore_box_ptr(ptr '
                  . $this->litStr($nm) . ")\n";
            $nx = $this->ssa->allocReg();
            $out .= '  ' . $nx . ' = call ptr @__mir_array_append(ptr '
                  . $cur . ', i64 ' . $b . ")\n";
            $cur = $nx;
        }
        $this->lastValue = $cur;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Declared + inherited method names (parent chain, child-first, deduped).
     * @return string[]
     */
    private function reflAllMethods(string $cls): array
    {
        if ($cls === 'Closure' || $this->isClosureClass($cls)) {
            return ['bind', 'bindTo', 'call', 'fromCallable', 'getCurrent'];
        }
        $names = [];
        $seen = [];
        $ed = $this->enums[$cls] ?? null;
        if ($ed !== null) {
            // php lists the declared methods, then the built-ins.
            $c = $cls;
            $cd = $this->classes[$c] ?? null;
            if ($cd !== null) {
                foreach ($cd->methodNames as $m => $_) { $seen[$m] = true; $names[] = $m; }
            }
            foreach ($ed->backing !== '' ? ['cases', 'from', 'tryFrom'] : ['cases'] as $b) {
                if (!isset($seen[$b])) { $names[] = $b; }
            }
            return $names;
        }
        $c = $cls;
        while ($c !== '') {
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { break; }
            foreach ($cd->methodNames as $m => $_) {
                if (!isset($seen[$m])) { $seen[$m] = true; $names[] = $m; }
            }
            $c = $cd->parent;
        }
        return $names;
    }

    /**
     * `get_object_vars($o)` — assoc[string, cell] of the object's declared
     * properties (name → boxed value). Walks the static class layout; an
     * unknown class yields an empty map. Cell-valued so a foreach over the
     * result sees tagged values.
     * @param Node[] $args
     */
    private function biGetObjectVars(array $args): string
    {
        $this->rt->needsTagged = true;
        $obj = $args[0];
        $cls = $obj->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls])) {
            $out = $this->emitNode($obj);
            $out .= $this->coerceToPtr();
            $objPtr = $this->lastValue;
            $out .= $this->emitDeclaredPropsArray($objPtr, $cls);
            // Declared first, bag second — php's order, and the same union the
            // erased arm ({@see emitObjectVarsByClassId}) already does. This arm
            // answered the declared half alone, so a dynamic property was
            // invisible to get_object_vars() while `(array)$o` showed it.
            $cd = $this->classes[$cls];
            if ($cd->usesBag()) {
                $props = $this->lastValue;
                $bg = $this->ssa->allocReg();
                $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr
                      . ', i64 ' . (string)$cd->bagOffset() . "\n";
                $bagI = $this->ssa->allocReg();
                $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
                $bagP = $this->ssa->allocReg();
                $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
                // The bag is null until the first dynamic store, and a fresh
                // instance of a class that takes one SOMEWHERE has never written
                // it. Branch rather than call: an empty channel is the common
                // case, and it costs a compare.
                $isNull = $this->ssa->allocReg();
                $out .= '  ' . $isNull . ' = icmp eq ptr ' . $bagP . ", null\n";
                $slot = $this->ssa->allocReg();
                $doL = $this->ssa->allocLabel('gov.bag');
                $endL = $this->ssa->allocLabel('gov.end');
                $out = '  ' . $slot . " = alloca ptr\n" . $out;
                $out .= '  store ptr ' . $props . ', ptr ' . $slot . "\n";
                $out .= '  br i1 ' . $isNull . ', label %' . $endL . ', label %' . $doL . "\n";
                $out .= $doL . ":\n";
                $un = $this->ssa->allocReg();
                $out .= '  ' . $un . ' = call ptr @__mir_array_union(ptr ' . $props
                      . ', ptr ' . $bagP . ")\n";
                // `+` copied (and co-owned) the declared map: release it.
                $this->rt->needsRc = true;
                $out .= '  call void @__mir_array_release(ptr ' . $props . ")\n";
                $out .= '  store ptr ' . $un . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $endL . ":\n";
                $fin = $this->ssa->allocReg();
                $out .= '  ' . $fin . ' = load ptr, ptr ' . $slot . "\n";
                $this->lastValue = $fin;
                $this->lastValueType = 'ptr';
            }
            return $out;
        }
        return $this->emitObjectVarsByClassId($obj);
    }

    /**
     * `get_object_vars($o)` on a receiver whose STATIC type names no class — a
     * `: mixed` return, a mixed property, an array element.
     *
     * {@see emitDeclaredPropsArray} keys off the static class name, so an erased
     * receiver walked NO properties and the call answered an EMPTY array. That is
     * what made `get_object_vars()`, `(array)$o` and `json_encode()` of such a
     * value render `{}` while `var_dump` of the very same value was correct —
     * var_dump dispatches on the RUNTIME class (`__mir_dump_object`'s instanceof
     * chain) and this did not.
     *
     * Same class_id switch {@see EmitLlvmObjects::emitCellPropertyRead} uses: one
     * arm per class that has a declared layout, and the dynamic BAG as the
     * default, which is what a stdClass — every `json_decode` result and every
     * `(object)` cast — actually carries.
     */
    private function emitObjectVarsByClassId(Node $obj): string
    {
        $this->rt->needsTagged = true;
        $k = $obj->type->kind;
        $out = $this->emitNode($obj);
        $out .= ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN)
            ? $this->cellToPtr() : $this->coerceToPtr();
        return $out . $this->emitObjectVarsOfPtr($this->lastValue);
    }

    /**
     * {@see emitObjectVarsByClassId} over an object pointer already in hand —
     * the `(array)` cast's runtime-kind dispatch is inside a branch and cannot
     * re-emit its operand. lastValue ← an OWNED assoc ptr on every arm (the
     * declared arm mints one, the bag arm co-owns), so the caller must not
     * retain it again.
     */
    /** php's `(array)` key for a property: "\0*\0name" protected, "\0Declarer\0name" private. */
    /** The throwables' captured stack (`traceNames` / `traceLines`) is ours, not
     *  php's property set: no object view shows it. */
    private function isThrowableTraceSlot(\Compile\Mir\ClassDef $cd, string $pn): bool
    {
        if ($pn !== 'traceNames' && $pn !== 'traceLines' && $pn !== 'traceFiles' && $pn !== 'traceArgs') { return false; }
        $pm = $cd->propertyMeta[$pn] ?? null;
        $decl = $pm !== null && $pm->declaringClass !== '' ? $pm->declaringClass : $cd->name;
        return $decl === 'Exception' || $decl === 'Error';
    }
    private function mangledPropKey(\Compile\Mir\ClassDef $cd, string $pn): string
    {
        $pm = $cd->propertyMeta[$pn] ?? null;
        if ($pm === null || $pm->visibility === 'public') { return $pn; }
        if ($pm->visibility === 'protected') { return "\0*\0" . $pn; }
        $decl = \ltrim($pm->declaringClass !== '' ? $pm->declaringClass : $cd->name, '\\');
        return "\0" . $decl . "\0" . $pm->name;
    }

    private function emitObjectVarsOfPtr(string $objPtr, bool $mangle = false): string
    {
        // ONE copy per module, CALLED — not spliced into every site. The walk is
        // a switch with one arm per class that declares properties, and each arm
        // BUILDS an assoc (an alloc, a `set_str` per property, a box per value),
        // so a single expansion is ~350 KB of IR for a 262-class table. Eleven
        // sites carried one each: `Parser\Dump::field` alone reached 3.86 MB —
        // 6.7% of the whole module in ONE function, at 660x its PHP source,
        // against a module average of 12x. Three functions held 6.3 MB (10%).
        //
        // `internal` because the body is specialized from THIS module's class
        // table — a shared symbol would let the linker pick another module's
        // table ({@see EmitLlvm::linkonceRuntime} is for the preamble, whose
        // helpers carry no module-local information). `noinline` because -O2
        // would otherwise splice it straight back into the few callers.
        if ($mangle) { $this->needsObjectVarsMgFn = true; } else { $this->needsObjectVarsFn = true; }
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return '  ' . $r . ' = call ptr @' . $this->mirHelperSym($mangle ? '__mir_object_vars_mg' : '__mir_object_vars') . '(ptr ' . $objPtr . ")\n";
    }

    /**
     * The one shared body an ERASED `get_class()` calls: class id -> name.
     *
     * Emitted beside the function bodies, not in the preamble — the string
     * pool is still open here, and {@see EmitLlvm::litStr} may not be called
     * once the preamble is being written.
     *
     * `internal` for the reason {@see emitObjectVarsFn} gives: the body is
     * specialized from THIS module's class table, and a coalesced symbol
     * would let the linker fold in another module's.
     */
    private function emitGetClassFn(): string
    {
        // An open-addressing table keyed by class id (ids are {@see \Compile\Mir\ClassDef::stableId}
        // hashes, never 0): the switch over every class was a ≥1 MB optnone body that a mixed
        // receiver's get_class() walked as a binary search.
        /** @var array<int, string> $names */
        $names = [];
        foreach ($this->classes as $cd) {
            if ($cd->isStruct) { continue; }
            $names[$cd->classId] = $this->strLitId($this->pool->intern($this->displayClassName($cd->name)));
        }
        // An enum without methods owns no ClassDef, only an id: its singletons
        // still reach here through a mixed receiver (get_class, the string-
        // conversion Error).
        foreach ($this->enums as $ed) {
            if ($ed->classId <= 0 || isset($this->classes[$ed->name])) { continue; }
            $names[$ed->classId] = $this->strLitId($this->pool->intern($this->displayClassName($ed->name)));
        }
        $size = 16;
        while ($size < 2 * \count($names)) { $size = $size * 2; }
        $mask = $size - 1;
        /** @var int[] $keys */
        $keys = \array_fill(0, $size, 0);
        /** @var string[] $vals */
        $vals = \array_fill(0, $size, 'null');
        foreach ($names as $id => $lit) {
            $i = $id & $mask;
            while ($keys[$i] !== 0) { $i = ($i + 1) & $mask; }
            $keys[$i] = $id;
            $vals[$i] = $lit;
        }
        $kr = [];
        $vr = [];
        for ($i = 0; $i < $size; $i++) {
            $kr[] = 'i64 ' . (string)$keys[$i];
            $vr[] = 'ptr ' . $vals[$i];
        }
        $n = (string)$size;
        $kt = '@' . $this->mirHelperSym('__mir_get_class_keys');
        $vt = '@' . $this->mirHelperSym('__mir_get_class_names');
        $empty = $this->strLitId($this->pool->intern(''));
        return $kt . ' = linkonce_odr constant [' . $n . ' x i64] [' . \implode(', ', $kr) . "]\n"
            . $vt . ' = linkonce_odr constant [' . $n . ' x ptr] [' . \implode(', ', $vr) . "]\n"
            . 'define linkonce_odr ptr @' . $this->mirHelperSym('__mir_get_class') . "(i64 %c) {\nentry:\n"
            . '  %h = and i64 %c, ' . (string)$mask . "\n  br label %probe\nprobe:\n"
            . "  %i = phi i64 [ %h, %entry ], [ %i2, %next ]\n"
            . '  %kp = getelementptr inbounds [' . $n . ' x i64], ptr ' . $kt . ", i64 0, i64 %i\n"
            . "  %k = load i64, ptr %kp\n  %hit = icmp eq i64 %k, %c\n  br i1 %hit, label %found, label %miss\n"
            . "miss:\n  %end = icmp eq i64 %k, 0\n  br i1 %end, label %none, label %next\n"
            . "next:\n  %i1 = add i64 %i, 1\n  %i2 = and i64 %i1, " . (string)$mask . "\n  br label %probe\n"
            . 'found:' . "\n" . '  %vp = getelementptr inbounds [' . $n . ' x ptr], ptr ' . $vt . ", i64 0, i64 %i\n"
            . "  %v = load ptr, ptr %vp\n  ret ptr %v\n"
            . 'none:' . "\n" . '  ret ptr ' . $empty . "\n}\n\n";
    }

    /** The one shared body {@see emitObjectVarsOfPtr} calls. Emitted beside the
     *  function bodies (not the preamble) when a site asked for it. */
    private function emitObjectVarsFn(bool $mangle = false): string
    {
        $this->ssa->reset();
        $body = $this->emitObjectVarsInline('%gov.obj', $mangle);
        // Not `optnone`, for all it costs clang: unoptimized, the switch below is a chain of
        // compares over every class, and Eloquent's `(array) $row` on a stdClass per fetched
        // row walked all of it (5% of a request).
        $helpers = $this->ovarsHelperBodies;
        $this->ovarsHelperBodies = '';
        return $helpers . 'define linkonce_odr ptr @' . $this->mirHelperSym($mangle ? '__mir_object_vars_mg' : '__mir_object_vars') . "(ptr %gov.obj) noinline {\n"
            . "entry:\n" . $body . '  ret ptr ' . $this->lastValue . "\n}\n\n";
    }

    /** Bodies of the per-class `get_object_vars` helpers, emitted beside the dispatcher. */
    private string $ovarsHelperBodies = '';

    /** `(ptr obj) -> ptr`: the declared properties of one class (and its dynamic bag) as an array. */
    private function emitObjectVarsClassFn(string $sym, string $cname, \Compile\Mir\ClassDef $cd, bool $mangle): string
    {
        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $this->ssa = new \Compile\Mir\SsaBuilder();
        $this->ssa->reset();
        $body = $this->emitDeclaredPropsArray('%o', $cname, false, false, $mangle);
        $props = $this->lastValue;
        // A class can have BOTH — `#[AllowDynamicProperties] class Q { public int $a; }`
        // with `$q->extra = 9`. Declared first, bag second, php's order.
        if ($cd->usesBag()) {
            $bg = $this->ssa->allocReg();
            $body .= '  ' . $bg . ' = getelementptr inbounds i8, ptr %o, i64 ' . (string)$cd->bagOffset() . "\n";
            $bagI = $this->ssa->allocReg();
            $body .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
            $bagP = $this->ssa->allocReg();
            $body .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
            $un = $this->ssa->allocReg();
            $body .= '  ' . $un . ' = call ptr @__mir_array_union(ptr ' . $props . ', ptr ' . $bagP . ")\n";
            $this->rt->needsRc = true;
            $body .= '  call void @__mir_array_release(ptr ' . $props . ")\n";
            $props = $un;
        }
        $out = 'define internal ptr ' . $sym . "(ptr %o) {\nentry:\n" . $body . '  ret ptr ' . $props . "\n}\n\n";
        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        return $out;
    }

    private function emitObjectVarsInline(string $objPtr, bool $mangle = false): string
    {
        $this->rt->needsTagged = true;
        $out = '';

        /** @var array<string,mixed> */
        $holders = [];
        foreach ($this->classes as $cname => $cd) {
            if ($cd->propertyNames === []) { continue; }
            $holders[$cname] = $cd;
        }
        if ($holders === [] && $this->enums === []) {
            return $out . $this->emitObjectVarsFallback($objPtr);
        }

        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $end = $this->ssa->allocLabel('gov.end');
        $def = $this->ssa->allocLabel('gov.default');
        $switch = '  switch i64 ' . $cid . ', label %' . $def . " [\n";
        $bodies = '';
        // One small function per class, the switch only calls it: inline, every class's
        // property walk sat in ONE function — 360K lines of IR in a Laravel build, the
        // largest single function clang had to hold.
        foreach ($holders as $cname => $cd) {
            $lbl = $this->ssa->allocLabel('gov.case');
            $switch .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
            $hsym = '@' . $this->mirHelperSym('__mir_ovars_' . (string)$cd->classId . ($mangle ? '_mg' : ''));
            $this->ovarsHelperBodies .= $this->emitObjectVarsClassFn($hsym, (string)$cname, $cd, $mangle);
            $hr = $this->ssa->allocReg();
            $hi = $this->ssa->allocReg();
            $bodies .= $lbl . ":\n";
            $bodies .= '  ' . $hr . ' = call ptr ' . $hsym . '(ptr ' . $objPtr . ")\n";
            $bodies .= '  ' . $hi . ' = ptrtoint ptr ' . $hr . " to i64\n";
            $bodies .= '  store i64 ' . $hi . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        // ⚠ An ENUM CASE is an object to every erased consumer, and it is NOT
        // one of the shapes the fallback can read: its singleton is a
        // read-only `{ ENUM_TAG_MAGIC, desc, 0, ordinal }` constant with a
        // descriptor whose props fn is null, so the fallback fell through to
        // the dynamic-BAG arm and dereferenced the ordinal word as a bag
        // pointer — `get_object_vars($case)` / `(array)$case` on an erased
        // receiver SIGSEGVd. php answers `[name => …]`, plus `value` when the
        // enum is backed; the tables are already emitted per enum and indexed
        // by the ordinal at +16 ({@see EmitLlvm::emitEnumCellSingletons},
        // {@see EmitLlvmObjects::emitEnumCellPropLoad}).
        foreach ($this->enums as $ename => $ed) {
            if (isset($holders[$ename])) { continue; }
            $lbl = $this->ssa->allocLabel('gov.enum');
            $switch .= '    i64 ' . (string)$ed->classId . ', label %' . $lbl . "\n";
            $bodies .= $lbl . ":\n";
            $bodies .= $this->emitEnumVarsArray($objPtr, $ename, $ed);
            $ei = $this->ssa->allocReg();
            $bodies .= '  ' . $ei . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $bodies .= '  store i64 ' . $ei . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch .= "  ]\n";
        $bodies .= $def . ":\n";
        $bodies .= $this->emitObjectVarsFallback($objPtr);
        $bi = $this->ssa->allocReg();
        $bodies .= '  ' . $bi . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        $bodies .= '  store i64 ' . $bi . ', ptr ' . $res . "\n";
        $bodies .= '  br label %' . $end . "\n";

        $out .= $switch . $bodies . $end . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** The object's dynamic bag, co-owned — the bag belongs to the object, and a
     *  call result is released by the caller by convention, so without the retain
     *  the first use would free the object's own properties ({@see biObjBag}). */
    /**
     * The arm for a class this module's table does not name — which, in
     * `manticore_stdlib.o`, is EVERY user class: `__mir_object_vars` is
     * `internal` and specialized from the emitting module's class table, so the
     * json walker's `(array)$v` there answered the bag alone and
     * `json_encode($obj, ANY_FLAG)` printed `{}` for every object.
     *
     * The descriptor closes it. `@__mir_props_<id>` is a pure function of the
     * CLASS, emitted beside the descriptor wherever the class is defined and
     * reachable through the descriptor's 5th field ({@see
     * \Compile\Mir\RuntimeLibrary::propsFnSymbol}) — the producer side was
     * already there with only this consumer missing. It returns a FRESH assoc
     * (declared properties, then the bag), so this arm is owned like the others.
     * A null descriptor keeps the old bag-only answer; a class with neither
     * properties nor a bag answers a fresh empty array.
     */
    private function emitObjectVarsFallback(string $objPtr): string
    {
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $haveL = $this->ssa->allocLabel('gov.desc');
        $callL = $this->ssa->allocLabel('gov.props');
        $bagL  = $this->ssa->allocLabel('gov.bag');
        $noneL = $this->ssa->allocLabel('gov.none');
        $endL  = $this->ssa->allocLabel('gov.fbend');
        $di = $this->ssa->allocReg();
        $out .= '  ' . $di . ' = load i64, ptr ' . $objPtr . "\n";
        $dz = $this->ssa->allocReg();
        $out .= '  ' . $dz . ' = icmp eq i64 ' . $di . ", 0\n";
        $out .= '  br i1 ' . $dz . ', label %' . $bagL . ', label %' . $haveL . "\n";
        $out .= $haveL . ":\n";
        $dp = $this->ssa->allocReg();
        $out .= '  ' . $dp . ' = inttoptr i64 ' . $di . " to ptr\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr i8, ptr ' . $dp . ', i64 ' . (string)\Compile\MemoryAbi::DESCRIPTOR_PROPS_FN_OFFSET . "\n";
        $fn = $this->ssa->allocReg();
        $out .= '  ' . $fn . ' = load ptr, ptr ' . $fp . "\n";
        $fz = $this->ssa->allocReg();
        $out .= '  ' . $fz . ' = icmp eq ptr ' . $fn . ", null\n";
        $out .= '  br i1 ' . $fz . ', label %' . $noneL . ', label %' . $callL . "\n";
        // A described class without a props view declares nothing and has no
        // bag: every class with either one gets the view. Its object ends at
        // the header, so the bag word the arm below reads is past the end.
        $out .= $noneL . ":\n";
        $ea = $this->ssa->allocReg();
        $out .= '  ' . $ea . " = call ptr @__mir_array_alloc(i64 0)\n";
        $ei = $this->ssa->allocReg();
        $out .= '  ' . $ei . ' = ptrtoint ptr ' . $ea . " to i64\n";
        $out .= '  store i64 ' . $ei . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $callL . ":\n";
        $pv = $this->ssa->allocReg();
        $out .= '  ' . $pv . ' = call i64 ' . $fn . '(ptr ' . $objPtr . ")\n";
        $out .= '  store i64 ' . $pv . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $bagL . ":\n";
        $out .= $this->emitBagCoOwned($objPtr);
        $bi = $this->ssa->allocReg();
        $out .= '  ' . $bi . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        $out .= '  store i64 ' . $bi . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $rv = $this->ssa->allocReg();
        $out .= '  ' . $rv . ' = load i64, ptr ' . $res . "\n";
        $rp = $this->ssa->allocReg();
        $out .= '  ' . $rp . ' = inttoptr i64 ' . $rv . " to ptr\n";
        $this->lastValue = $rp;
        $this->lastValueType = 'ptr';
        return $out;
    }

    private function emitBagCoOwned(string $objPtr): string
    {
        $out = $this->emitBagOfUnknownClass($objPtr);
        $bagP = $this->lastValue;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        // Element depth, not buffer-only — see {@see biObjBag}.
        $out .= '  call void @__mir_array_retain_cell(ptr ' . $bagP . ")\n";
        $this->lastValue = $bagP;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * The DECLARED properties of an already-emitted object pointer, as a fresh
     * cell-valued assoc. Split out of {@see biGetObjectVars} so the `(array)`
     * cast can reuse it without emitting its operand a SECOND time (which would
     * run the operand's side effects twice).
     */
    /**
     * One enum CASE as php sees it through reflection: `[name => <case>]`, plus
     * `[value => <backing>]` when the enum is backed. The ordinal is at +16 of
     * the case singleton and the per-enum `__names` / `__values` tables are
     * already emitted and indexed by it, so this arm reads the same two globals
     * the direct `$case->name` / `$case->value` path does.
     *
     * `$nameKey` / `$valueKey` are ready-made operands for the two map KEYS.
     * A caller in the PREAMBLE must pass them: `litStr` registers a pooled
     * `@.str.N` lazily, and by preamble time the pool is already written — the
     * reference dangled and clang refused the module (`use of undefined value`).
     *
     * The boxed name/value are LITERAL globals (immortal, rc = -1), so the map
     * that now holds them needs no mirror retain — its release runs
     * `__mir_cell_drop` per element, which is a no-op on an immortal string.
     */
    private function emitEnumVarsArray(string $objPtr, string $ecls, \Compile\Mir\EnumDef $ed,
        string $nameKey = '', string $valueKey = ''): string
    {
        $this->rt->needsTagged = true;
        $en = $this->mangle($ecls);
        $n = (string)\count($ed->caseNames);
        $g0 = $this->ssa->allocReg();
        $out = '  ' . $g0 . ' = getelementptr i8, ptr ' . $objPtr . ", i64 16\n";
        $ord = $this->ssa->allocReg();
        $out .= '  ' . $ord . ' = load i64, ptr ' . $g0 . "\n";
        $arr = $this->ssa->allocReg();
        $out .= '  ' . $arr . " = call ptr @__mir_array_alloc(i64 0)\n";
        $gepN = $this->ssa->allocReg();
        $out .= '  ' . $gepN . ' = getelementptr inbounds [' . $n . ' x ptr], ptr @'
              . $en . '__names, i64 0, i64 ' . $ord . "\n";
        $nameP = $this->ssa->allocReg();
        $out .= '  ' . $nameP . ' = load ptr, ptr ' . $gepN . "\n";
        $nameB = $this->ssa->allocReg();
        $out .= '  ' . $nameB . ' = call i64 @__manticore_box_ptr(ptr ' . $nameP . ")\n";
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = call ptr @__mir_array_set_str(ptr ' . $arr . ', ptr '
              . ($nameKey !== '' ? $nameKey : $this->litStr('name')) . ', i64 ' . $nameB . ", i64 0, i64 0)\n";
        $backing = $this->edBacking($ed);
        if ($backing === 'int' || $backing === 'string') {
            $isInt = $backing === 'int';
            $gepV = $this->ssa->allocReg();
            $out .= '  ' . $gepV . ' = getelementptr inbounds [' . $n . ' x '
                  . ($isInt ? 'i64' : 'ptr') . '], ptr @' . $en
                  . '__values, i64 0, i64 ' . $ord . "\n";
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load ' . ($isInt ? 'i64' : 'ptr') . ', ptr ' . $gepV . "\n";
            $vb = $this->ssa->allocReg();
            $out .= '  ' . $vb . ' = call i64 @__manticore_box_'
                  . ($isInt ? 'int(i64 ' : 'ptr(ptr ') . $v . ")\n";
            $nxt = $this->ssa->allocReg();
            $out .= '  ' . $nxt . ' = call ptr @__mir_array_set_str(ptr ' . $cur . ', ptr '
                  . ($valueKey !== '' ? $valueKey : $this->litStr('value')) . ', i64 ' . $vb . ", i64 0, i64 0)\n";
            $cur = $nxt;
        }
        $this->lastValue = $cur;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `Uncomparable` / `CompareNone` when the class or an ancestor carries
     * `#[\Manticore\Attr\Uncomparable]` / `#[\Manticore\Attr\CompareNone]`,
     * else ''. php's compare handler is inherited, so the mark is too.
     */
    private function classCmpMark(\Compile\Mir\ClassDef $cd): string
    {
        $c = $cd;
        $guard = 0;
        while ($c !== null && $guard < 64) {
            foreach ($c->attributes as $an) {
                $bare = \ltrim($an, '\\');
                if ($bare === 'Manticore\Attr\Uncomparable') { return 'Uncomparable'; }
                if ($bare === 'Manticore\Attr\CompareNone') { return 'CompareNone'; }
            }
            $c = ($c->parent !== '' && isset($this->classes[$c->parent])) ? $this->classes[$c->parent] : null;
            $guard = $guard + 1;
        }
        return '';
    }

    /**
     * The properties a class marks `#[\Manticore\Attr\CompareKey]` — its
     * compare view, when non-empty ({@see \Compile\MemoryAbi::CMP_GROUP_KEYED}).
     *
     * @return array<string, bool>
     */
    private function cmpKeyProps(\Compile\Mir\ClassDef $cd): array
    {
        $out = [];
        foreach ($cd->propertyMeta as $pn => $pm) {
            foreach ($pm->attributes as $an) {
                if (\ltrim($an, '\\') === 'Manticore\Attr\CompareKey') { $out[$pn] = true; }
            }
        }
        return $out;
    }

    /**
     * `$forCompare`: the COMPARE view ({@see \Compile\MemoryAbi::
     * DESCRIPTOR_CMP_VIEW_FN_OFFSET}) — every property whatever its visibility
     * (or only the `#[CompareKey]` ones), and an enum-typed property boxed as
     * its case SINGLETON, since two ordinals of different enums are the same
     * word.
     */
    private function emitDeclaredPropsArray(string $objp, string $cls, bool $publicOnly = false, bool $forCompare = false, bool $mangle = false): string
    {
        $this->rt->needsTagged = true;
        $out = '';
        // `(array)` of a date is php's public state, not the slots that hold it.
        $stateOf = $mangle ? $this->resolveMethodClass($cls, '__mcJson') : '';
        if ($stateOf !== '' && $this->hasEmittedFunction($stateOf . '____mcJson')) {
            $oi = $this->ssa->allocReg();
            $r = $this->ssa->allocReg();
            $p = $this->ssa->allocReg();
            $out .= '  ' . $oi . ' = ptrtoint ptr ' . $objp . " to i64\n"
                . '  ' . $r . ' = call i64 @manticore_' . $this->mangle($stateOf) . '____mcJson(i64 ' . $oi . ")\n"
                . '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";
            $this->lastValue = $p;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // Sized and HASHED from the start: the map is string-keyed by
        // construction, and growing from capacity 0 cost a realloc per
        // property plus the promotion to hashed — per object, on every
        // json_encode / get_object_vars / (array) of it.
        $n = 0;
        if ($cls !== '' && isset($this->classes[$cls])) {
            $cd = $this->classes[$cls];
            $keyed = $forCompare ? $this->cmpKeyProps($cd) : [];
            foreach ($cd->propertyNames as $pn) {
                if (($cd->propertyTypes[$pn] ?? null) === null) { continue; }
                if (!$mangle && !$forCompare && $cd->isShadowSlot($pn)) { continue; }
                if ($keyed !== [] && !isset($keyed[$pn])) { continue; }
                if ($mangle && isset($cd->virtualProps[$pn])) { continue; }
                if ($this->isBufSlot($cd, $pn) || $this->isThrowableTraceSlot($cd, $pn)) { continue; }
                if ($publicOnly && !$forCompare) {
                    $pm = $cd->propertyMeta[$pn] ?? null;
                    if ($pm !== null && $pm->visibility !== 'public') { continue; }
                }
                $n = $n + 1;
            }
        }
        $initg = $this->ssa->allocReg();
        $out .= '  ' . $initg . ($n > 0
            ? ' = call ptr @__mir_array_alloc_hashed(i64 ' . (string)$n . ")\n"
            : " = call ptr @__mir_array_alloc(i64 0)\n");
        $cur = $initg;
        if ($cls !== '' && isset($this->classes[$cls])) {
            $cd = $this->classes[$cls];
            $keyed = $forCompare ? $this->cmpKeyProps($cd) : [];
            foreach ($cd->propertyNames as $pn) {
                $pt = $cd->propertyTypes[$pn] ?? null;
                if ($pt === null) { continue; }
                if (!$mangle && !$forCompare && $cd->isShadowSlot($pn)) { continue; }
                if ($keyed !== [] && !isset($keyed[$pn])) { continue; }
                if ($mangle && isset($cd->virtualProps[$pn])) { continue; }
                if ($this->isBufSlot($cd, $pn) || $this->isThrowableTraceSlot($cd, $pn)) { continue; }
                // php serializes ONLY public properties from an object; a
                // missing meta entry is a compiler-synthesised slot, which is
                // public by construction. `(array)$o` and an in-scope
                // get_object_vars() still want them all, so this is opt-in.
                // The compare view takes every enum-typed property regardless.
                if ($publicOnly && !($forCompare && $this->isEnumType($pt))) {
                    $pm = $cd->propertyMeta[$pn] ?? null;
                    if ($pm !== null && $pm->visibility !== 'public') { continue; }
                }
                // php leaves an uninitialized typed property out of every view.
                $ini = '';
                if (!$forCompare && $cd->initChecked($pn)) {
                    $ini = $this->emitInitTest($objp, $cd, $pn, $cd->propertyOffset($pn), '', $out);
                }
                $lSkip = '';
                $lSetEnd = '';
                $lJoin = '';
                $curBefore = $cur;
                if ($ini !== '') {
                    $lSet = $this->ssa->allocLabel('pv.set');
                    $lSkip = $this->ssa->allocLabel('pv.skip');
                    $lSetEnd = $this->ssa->allocLabel('pv.setend');
                    $lJoin = $this->ssa->allocLabel('pv.join');
                    $out .= '  br i1 ' . $ini . ', label %' . $lSet . ', label %' . $lSkip . "\n" . $lSet . ":\n";
                }
                $out .= $this->emitDeclaredPropCell($objp, $cd, $pn, $pt, !$mangle && !$forCompare);
                $boxed = $this->lastValue;
                // ⚠ THE MAP OWNS ITS ELEMENTS. A cell that BORROWS the slot's
                // reference — a cell, a string, an object, an already-cell-repr
                // array — needs the mirror retain: the map is an
                // `assoc[string,cell]` and its release runs `__mir_cell_drop` on
                // each element. Without it every `get_object_vars()` (and every
                // `(array)$o`, which lands here too) SILENTLY DROPPED one
                // reference from every object-valued property of the receiver:
                // `$o->in->v` printed "" three calls later, and
                // `Parser\Dump::payload()` — one get_object_vars per AST node —
                // is what took an `Ast\Span` to rc 0 under a live
                // `FunctionDecl`. Same root and same fix as `array_merge`'s
                // erased element COPY ({@see retainCellPayload}). A minted cell
                // (a nested concrete array is rebuilt) is the map's already, and
                // an enum case is an immortal singleton.
                if ($this->propCellMode === 1) {
                    $this->rt->needsRc = true;
                    $this->rt->needsStrRc = true;
                    $out .= '  call void @__mir_cell_retain(i64 ' . $boxed . ")\n";
                }
                $next = $this->ssa->allocReg();
                $out .= '  ' . $next . ' = call ptr @__mir_array_set_str(ptr '
                      . $cur . ', ptr ' . $this->litStr($mangle ? $this->mangledPropKey($cd, $pn) : $pn) . ', i64 ' . $boxed . ", i64 0, i64 0)\n";
                $cur = $next;
                if ($ini !== '') {
                    $joined = $this->ssa->allocReg();
                    $out .= '  br label %' . $lSetEnd . "\n" . $lSetEnd . ":\n"
                          . '  br label %' . $lJoin . "\n"
                          . $lSkip . ":\n  br label %" . $lJoin . "\n"
                          . $lJoin . ":\n"
                          . '  ' . $joined . ' = phi ptr [ ' . $next . ', %' . $lSetEnd . ' ], [ '
                          . $curBefore . ', %' . $lSkip . " ]\n";
                    $cur = $joined;
                }
            }
        }
        // The map OWNS one count of every cell it holds (above): say so in its
        // repr and hint, so a copy (`+`, a mutated closure param's prologue copy) co-owns
        // them and a repr-mode release drops them. Unstamped, a copy shared the
        // words uncounted and outlived the map's own drop of them.
        if ($n > 0) {
            $out .= $this->emitReprStamp($cur, \Compile\MemoryAbi::ARRAY_REPR_CELL);
            $out .= $this->emitElemHintStamp($cur, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        }
        $this->lastValue = $cur;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** How the cell {@see emitDeclaredPropCell} left in lastValue holds its
     *  payload: 0 an immortal enum singleton, 1 BORROWED from the slot,
     *  2 MINTED (a fresh +1, or a plain scalar). */
    private int $propCellMode = 0;

    /**
     * Declared property `$pn` of the object at `$objp` as a CELL, in lastValue;
     * {@see $propCellMode} says who owns it. An enum-typed slot holds the case
     * ORDINAL, and every view of the object shows the case itself (its
     * immortal singleton): boxed as a raw value the ordinal reached
     * json_encode / (array) / get_object_vars as a denormal float. Any other
     * slot goes through boxRawValue and NOT boxToCell: the slot holds a RAW
     * carrier, and a float slot's carrier is a double's BIT PATTERN — boxToCell
     * treats its input as a value already in cell shape, so a
     * `public float $f = 2.5` came back as float(4.6128119E+18). boxRawValue is
     * the raw-slot → cell converter the property READ path already uses
     * ({@see EmitLlvmObjects::emitFixedPropLoad}).
     */
    private function emitDeclaredPropCell(string $objp, \Compile\Mir\ClassDef $cd, string $pn, Type $pt, bool $viaHook = false): string
    {
        $hookGet = $viaHook ? ($cd->propHooks[$pn]['get'] ?? '') : '';
        if ($hookGet !== '') {
            // get_object_vars() reads through the get hook, as php does. The hook
            // returns a fresh value, so the map owns the minted cell outright.
            $ti = $this->ssa->allocReg();
            $hv = $this->ssa->allocReg();
            $out = '  ' . $ti . ' = ptrtoint ptr ' . $objp . " to i64\n";
            $out .= '  ' . $hv . ' = call i64 @manticore_' . $this->mangle($hookGet) . '(i64 ' . $ti . ")\n";
            $out .= $this->boxRawValue($hv, $pt);
            $this->propCellMode = 2;
            return $out;
        }
        $off = (string)$cd->propertyOffset($pn);
        $g = $this->ssa->allocReg();
        $out = '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objp . ', i64 ' . $off . "\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $g . "\n";
        if ($this->isEnumType($pt)) {
            $pp = '';
            $out .= $this->emitEnumSingletonPtr((string)$pt->class, $v, $pp);
            $boxed = $this->ssa->allocReg();
            $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $pp . ")\n";
            $this->propCellMode = 0;
            $this->lastValue = $boxed;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A bare / nullable `array` hint erases the slot's type to UNKNOWN, and
        // boxRawValue passes an unknown through as an already-boxed cell: the raw
        // buffer pointer reached `(array)$o` / get_object_vars as a denormal
        // float. The property READ boxes it the same way
        // ({@see EmitLlvmObjects::emitFixedPropLoad}).
        if (($cd->propertyArrayHinted[$pn] ?? false) && $pt->kind === Type::KIND_UNKNOWN) {
            $this->rt->needsTagged = true;
            $ap = $this->ssa->allocReg();
            $out .= '  ' . $ap . ' = inttoptr i64 ' . $v . " to ptr\n";
            $ab = $this->ssa->allocReg();
            $out .= '  ' . $ab . ' = call i64 @__manticore_box_array(ptr ' . $ap . ")\n";
            $this->propCellMode = 1;
            $this->lastValue = $ab;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out .= $this->boxRawValue($v, $pt);
        $this->propCellMode = $this->boxRawValueBorrows($pt) ? 1 : 2;
        return $out;
    }

    /**
     * The body of `@__mir_pvisit_<id>` ({@see \Compile\MemoryAbi::
     * DESCRIPTOR_VISIT_FN_OFFSET}): the public view {@see
     * emitDeclaredPropsArray} builds for json_encode, WALKED instead — one
     * `cb(ctx, name, cell)` per property in declaration order, the cell
     * borrowed for the call (a minted one is dropped after it), then
     * `cb(ctx, null, bag)` with the dynamic bag. Expects `%o`, `%ctx`, `%cb`.
     */
    private function emitDeclaredPropsVisit(string $cls): string
    {
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $out = '';
        if ($cls === '' || !isset($this->classes[$cls])) { return $out; }
        $cd = $this->classes[$cls];
        foreach ($cd->propertyNames as $pn) {
            $pt = $cd->propertyTypes[$pn] ?? null;
            if ($pt === null) { continue; }
            if ($this->isBufSlot($cd, $pn) || $this->isThrowableTraceSlot($cd, $pn)) { continue; }
            $pm = $cd->propertyMeta[$pn] ?? null;
            if ($pm !== null && $pm->visibility !== 'public') { continue; }
            $ini = $cd->initChecked($pn)
                ? $this->emitInitTest('%o', $cd, $pn, $cd->propertyOffset($pn), '', $out) : '';
            $lSkip = '';
            if ($ini !== '') {
                $lSet = $this->ssa->allocLabel('pw.set');
                $lSkip = $this->ssa->allocLabel('pw.skip');
                $out .= '  br i1 ' . $ini . ', label %' . $lSet . ', label %' . $lSkip . "\n" . $lSet . ":\n";
            }
            $out .= $this->emitDeclaredPropCell('%o', $cd, $pn, $pt, true);
            $boxed = $this->lastValue;
            $out .= '  call void %cb(ptr %ctx, ptr ' . $this->litStr($pn) . ', i64 ' . $boxed . ")\n";
            if ($this->propCellMode === 2) {
                $out .= '  call void @__mir_cell_drop(i64 ' . $boxed . ")\n";
            }
            if ($lSkip !== '') { $out .= '  br label %' . $lSkip . "\n" . $lSkip . ":\n"; }
        }
        if ($cd->usesBag()) {
            $bg = $this->ssa->allocReg();
            $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr %o, i64 ' . (string)$cd->bagOffset() . "\n";
            $bv = $this->ssa->allocReg();
            $out .= '  ' . $bv . ' = load i64, ptr ' . $bg . "\n";
            $out .= '  call void %cb(ptr %ctx, ptr null, i64 ' . $bv . ")\n";
        }
        return $out;
    }

    /**
     * `var_export($x, true)` — PHP-literal string. Scalar-accurate
     * (string→`'..'`, null→`NULL`, bool→`true`/`false`, int/float→text);
     * the self-host call sites pass `?string` / scalars in diagnostic
     * messages. The optional 2nd arg (always `true`) is ignored.
     * @param Node[] $args
     */
    /**
     * `var_export($v)` prints and returns null; `var_export($v, true)` returns
     * the string and prints nothing. Only the second form worked — the $return
     * argument was ignored and the string was always just handed back, so a
     * bare `var_export($v);` statement printed nothing at all.
     *
     * Echo mode yields "" rather than null, so `echo var_export(1);` still
     * prints exactly `1` (php.net echoes the null to the same effect).
     * @param Node[] $args
     */
    private function biVarExport(array $args): string
    {
        $out = $this->varExportStr($args);
        $wantString = \count($args) >= 2
            && $args[1]->kind === Node::KIND_BOOL_CONST
            && (bool)$args[1]->value;
        if ($wantString) {
            return $out;
        }
        $out .= $this->coerceToPtr();
        $buf = $this->lastValue;
        $this->rt->needsStrRc = true;
        $out .= $this->emitOutStr($buf);
        $out .= '  call void @__mir_rc_release_s(ptr ' . $buf . ")\n";
        $this->lastValue = $this->litStr('');
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args  The var_export text for $args[0], as a ptr in lastValue. */
    private function varExportStr(array $args): string
    {
        $this->rt->needsConcat = true;
        $k = $args[0]->type->kind;
        if ($k === Type::KIND_NULL) {
            $this->lastValue = $this->litStr('NULL');
            $this->lastValueType = 'ptr';
            return '';
        }
        if ($k === Type::KIND_BOOL) {
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToI64();
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = select i1 ' . $b . ', ptr ' . $this->litStr('true')
                  . ', ptr ' . $this->litStr('false') . "\n";
            $this->lastValue = $r;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($k === Type::KIND_INT) {
            $this->rt->needsIntStr = true;
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToI64();
            $r = $this->ssa->allocReg();
            $iv = $this->lastValue;
            $out .= '  ' . $r . ' = call ptr @__mir_int_to_str(i64 ' . $iv . ")\n";
            $isMin = $this->ssa->allocReg();
            $out .= '  ' . $isMin . ' = icmp eq i64 ' . $iv . ", -9223372036854775808\n";
            $r2 = $this->ssa->allocReg();
            $out .= '  ' . $r2 . ' = select i1 ' . $isMin . ', ptr ' . $this->litStr('-9223372036854775807-1') . ', ptr ' . $r . "\n";
            $this->lastValue = $r2;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($k === Type::KIND_FLOAT) {
            // Ryu shortest, var_export form: uppercase E AND a forced `.0` on an
            // integer-valued decimal (100.0 -> "100.0") so it re-parses as float.
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceTo('double');
            $bitsr = $this->ssa->allocReg();
            $out .= '  ' . $bitsr . ' = bitcast double ' . $this->lastValue . " to i64\n";
            $fsi = $this->ssa->allocReg();
            $out .= '  ' . $fsi . ' = call i64 @manticore___mc_dtoa_core(i64 ' . $bitsr . ', i64 1, i64 1)' . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = inttoptr i64 ' . $fsi . " to ptr\n";
            $this->lastValue = $r;
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($k === Type::KIND_STRING) {
            // `'` . $s . `'`, with NULL when the (nullable) string is null. The
            // body goes through the SAME escaper the array walk uses — a
            // statically-typed string used to skip it, so `var_export("a'b")`
            // printed an unquotable literal while `var_export(["a'b"])` did not.
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToPtr();
            $s = $this->lastValue;
            return $out . $this->quoteOrNull($s);
        }
        if ($k === Type::KIND_CELL && $this->isArrayKeyLocal($args[0])) {
            // A local only ever bound as an ARRAY foreach key holds int, string or
            // (before its first binding) null: three tags cover it — an int renders
            // bare, a string quotes. The walker below would also do, but it
            // reaches the per-class object exporter, which a program that never
            // exports an object then compiles for every class it declares.
            $this->rt->needsTaggedToStr = true;
            $out = $this->emitNode($args[0]);
            $out .= $this->coerceToI64();
            $v = $this->lastValue;
            $nib = $this->ssa->allocReg();
            $out .= '  ' . $nib . ' = lshr i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_SHIFT . "\n";
            $tg = $this->ssa->allocReg();
            $out .= '  ' . $tg . ' = and i64 ' . $nib . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_MASK . "\n";
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $tg . ", 4\n";
            $lInt = $this->ssa->allocLabel('ke.int');
            $lStr = $this->ssa->allocLabel('ke.str');
            $lEnd = $this->ssa->allocLabel('ke.end');
            $out .= '  br i1 ' . $isStr . ', label %' . $lStr . ', label %' . $lInt . "\n";
            $out .= $lInt . ":\n";
            $ir = $this->ssa->allocReg();
            $out .= '  ' . $ir . ' = call ptr @__manticore_tagged_to_str(i64 ' . $v . ")\n";
            $isNull = $this->ssa->allocReg();
            $isNt = $this->ssa->allocReg();
            $out .= '  ' . $isNt . ' = icmp eq i64 ' . $tg . ", 3\n";
            $isZ = $this->ssa->allocReg();
            $out .= '  ' . $isZ . ' = icmp eq i64 ' . $v . ", 0\n";
            $out .= '  ' . $isNull . ' = or i1 ' . $isNt . ', ' . $isZ . "\n";
            $ip = $this->ssa->allocReg();
            $out .= '  ' . $ip . ' = select i1 ' . $isNull . ', ptr ' . $this->litStr('NULL') . ', ptr ' . $ir . "\n";
            $out .= '  br label %' . $lEnd . "\n";
            $out .= $lStr . ":\n";
            $pm = $this->ssa->allocReg();
            $out .= '  ' . $pm . ' = and i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
            $out .= $this->quoteOrNull($pp);
            $q = $this->lastValue;
            $lQ = $this->ssa->allocLabel('ke.q');
            $out .= '  br label %' . $lQ . "\n" . $lQ . ":\n";
            $out .= '  br label %' . $lEnd . "\n";
            $out .= $lEnd . ":\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = phi ptr [ ' . $ip . ', %' . $lInt . ' ], [ ' . $q . ', %' . $lQ . " ]\n";
            $out .= $this->cellBoxTempDrop($args[0]->type, $v, $args[0]);
            $this->lastValue = $r;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // Arrays, objects, `mixed` and unions: the type is only known from the
        // NaN tag at runtime, so hand off to the recursive walker rather than
        // emitting the walk inline. boxToCell rebuilds a homogeneous array with
        // its elements boxed, which is exactly what that walk needs to read.
        //
        // The walker is the PRELUDE's `__mir_var_export`, not the stdlib's old
        // array-only `__mc_var_export_cell`: the stdlib is a prebuilt `.o` and
        // cannot be handed an object, so an object nested inside an array had
        // nowhere to go. The prelude version's object arm calls the per-class
        // `__mir_export_object` generated beside it.
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $cv = $this->lastValue;
        if (!isset($this->definedFns[$this->mangle('__mir_var_export')])) {
            $this->libcExtra['manticore___mir_var_export']
                = 'declare i64 @manticore___mir_var_export(i64, i64)';
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mir_var_export(i64 '
              . $cv . ", i64 0)\n";
        $out .= $this->cellBoxTempDrop($args[0]->type, $cv, $args[0]);
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $r . " to ptr\n";
        $this->lastValue = $p;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Build `$pre . $s . $post`, or `$nullLit` when `$s` is a null ptr.
     * Leaves the result ptr in lastValue. Used by var_export/json_encode
     * for nullable strings (avoids strlen(null) in concat).
     */
    private function wrapOrNull(string $s, string $pre, string $post, string $nullLit): string
    {
        $this->rt->needsStrRc = true;
        $isnull = $this->ssa->allocReg();
        $out = '  ' . $isnull . ' = icmp eq ptr ' . $s . ", null\n";
        $lNull = $this->ssa->allocLabel('we.null');
        $lSet = $this->ssa->allocLabel('we.set');
        $lEnd = $this->ssa->allocLabel('we.end');
        $out .= '  br i1 ' . $isnull . ', label %' . $lNull . ', label %' . $lSet . "\n";
        $out .= $lSet . ":\n";
        $c1 = $this->ssa->allocReg();
        $out .= '  ' . $c1 . ' = call ptr @__mir_concat(ptr ' . $this->litStr($pre) . ', ptr ' . $s . ")\n";
        $c2 = $this->ssa->allocReg();
        $out .= '  ' . $c2 . ' = call ptr @__mir_concat(ptr ' . $c1 . ', ptr ' . $this->litStr($post) . ")\n";
        $out .= '  call void @__mir_rc_release_s(ptr ' . $c1 . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lNull . ":\n";
        $nl = $this->litStr($nullLit);
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi ptr [' . $c2 . ', %' . $lSet . '], [' . $nl . ', %' . $lNull . "]\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * var_export of a nullable string: `'` . escaped($s) . `'`, or `NULL`.
     * The escape runs INSIDE the non-null arm — __mc_var_export_qstr takes a
     * `string`, and handing it a null would fault before the test.
     */
    private function quoteOrNull(string $s): string
    {
        if (!isset($this->definedFns[$this->mangle('__mc_var_export_qstr')])) {
            $this->libcExtra['manticore___mc_var_export_qstr']
                = 'declare i64 @manticore___mc_var_export_qstr(i64)';
        }
        $this->rt->needsStrRc = true;
        $isnull = $this->ssa->allocReg();
        $out = '  ' . $isnull . ' = icmp eq ptr ' . $s . ", null\n";
        $lNull = $this->ssa->allocLabel('qe.null');
        $lSet = $this->ssa->allocLabel('qe.set');
        $lEnd = $this->ssa->allocLabel('qe.end');
        $out .= '  br i1 ' . $isnull . ', label %' . $lNull . ', label %' . $lSet . "\n";
        $out .= $lSet . ":\n";
        $si = $this->ssa->allocReg();
        $out .= '  ' . $si . ' = ptrtoint ptr ' . $s . " to i64\n";
        $qi = $this->ssa->allocReg();
        $out .= '  ' . $qi . ' = call i64 @manticore___mc_var_export_qstr(i64 ' . $si . ")\n";
        $qp = $this->ssa->allocReg();
        $out .= '  ' . $qp . ' = inttoptr i64 ' . $qi . " to ptr\n";
        $c1 = $this->ssa->allocReg();
        $out .= '  ' . $c1 . ' = call ptr @__mir_concat(ptr ' . $this->litStr("'") . ', ptr ' . $qp . ")\n";
        $c2 = $this->ssa->allocReg();
        $out .= '  ' . $c2 . ' = call ptr @__mir_concat(ptr ' . $c1 . ', ptr ' . $this->litStr("'") . ")\n";
        $out .= '  call void @__mir_rc_release_s(ptr ' . $qp . ")\n";
        $out .= '  call void @__mir_rc_release_s(ptr ' . $c1 . ")\n";
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lNull . ":\n";
        $nl = $this->litStr('NULL');
        $out .= '  br label %' . $lEnd . "\n";
        $out .= $lEnd . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi ptr [' . $c2 . ', %' . $lSet . '], [' . $nl . ', %' . $lNull . "]\n";
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args  strrev($s) — byte-reversed copy. */
    private function biStrrev(array $args): string
    {
        $this->rt->needsStrrev = true;
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_strrev(ptr ' . $a0 . ")\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** @param Node[] $args  addslashes($s) — backslash-escape ' " \. */
    private function biAddslashes(array $args): string
    {
        $this->rt->needsAddslashes = true;
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_addslashes(ptr ' . $a0 . ")\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_json_escape($s)` — native replacement for the PHP stdlib escaper
     * (hot: called once per string key + string value while encoding). Escapes
     * `"` `\` and the C0 controls \b \t \n \f \r; other bytes pass through raw
     * (matches the PHP {@see \__mc_json_escape}). @param Node[] $args
     */
    private function biJsonEscape(array $args): string
    {
        $this->rt->needsJsonEscape = true;
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $out = $this->emitPtrArg($args[0]);
        $a0 = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_json_escape(ptr ' . $a0 . ")\n";
        $out .= $this->freeStrTemp($args[0], $a0);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Can this json_* call take the INLINE native path? Every optional argument
     * must be absent, a literal, or a plain local: the JSON_THROW_ON_ERROR arm
     * reads `$flags` a second time ({@see jsonThrowTail}), so it may only be a
     * value that reading twice cannot change. Anything else — a call, a
     * property — keeps the compiled-PHP body. `$assocLit` additionally pins
     * json_decode's `$associative` to a literal.
     *
     * ⚠ Ask what an argument IS, never how many there are. Lowering PADS
     * omitted defaults, so giving a stdlib function a new defaulted parameter
     * rewrites every existing call site into a wider one — and an arity-counting
     * gate then hands the whole builtin back to the compiled-PHP body without a
     * word. Widening `json_encode` to `($value, $flags = 0, $depth = 512)` once
     * moved EVERY `json_encode($v)` in every program off the native encoder.
     * @param Node[] $args
     */
    private function jsonInline(array $args, int $max, bool $assocLit): bool
    {
        $n = \count($args);
        if ($n < 1 || $n > $max) { return false; }
        for ($i = 1; $i < $n; $i = $i + 1) {
            $k = $args[$i]->kind;
            $lit = $k === Node::KIND_INT_CONST || $k === Node::KIND_BOOL_CONST
                || $k === Node::KIND_NULL_CONST;
            if ($assocLit && $i === 1 && !$lit) { return false; }
            if (!$lit && $k !== Node::KIND_LOAD_LOCAL) { return false; }
        }
        return true;
    }

    /**
     * Optional int argument `$i` as an i64 operand, left in lastValue: the
     * literal, `$default` when absent (or a null literal), else the emitted
     * value. Returns the IR. @param Node[] $args
     */
    private function jsonIntOperand(array $args, int $i, int $default): string
    {
        $this->lastValueType = 'i64';
        if (!isset($args[$i]) || $args[$i]->kind === Node::KIND_NULL_CONST) {
            $this->lastValue = (string)$default;
            return '';
        }
        $lit = Node::literalInt($args[$i]);
        if ($lit !== null) {
            $this->lastValue = (string)$lit;
            return '';
        }
        return $this->emitIntArg($args[$i]);
    }

    /**
     * Can this call run under JSON_THROW_ON_ERROR? A literal `$flags` says;
     * a runtime one might. @param Node[] $args
     */
    private function jsonMayThrow(array $args, int $i): bool
    {
        if (!isset($args[$i]) || $args[$i]->kind === Node::KIND_NULL_CONST) { return false; }
        $lit = Node::literalInt($args[$i]);
        return $lit === null || ($lit & 4194304) !== 0;
    }

    /**
     * JSON_THROW_ON_ERROR's bracket around an inline call: before it, snapshot
     * the error slot (php leaves json_last_error() untouched in this mode);
     * after it, the stdlib `__mc_json_throw` restores the slot and raises
     * JsonException with php's message and code when the call failed. It reads
     * the `$flags` ARGUMENT again, which {@see jsonInline} guarantees is safe,
     * and decides the mode itself, so a runtime `$flags` needs no IR test —
     * except to free the call's own result (`$release`) on the path that
     * throws. `$enc`: json_encode, where JSON_PARTIAL_OUTPUT_ON_ERROR turns the
     * mode off. Nothing when a literal rules the mode out.
     * @param Node[] $args
     */
    private function jsonThrowSnap(array $args, int $i): string
    {
        if (!$this->jsonMayThrow($args, $i)) { return ''; }
        $r = $this->ssa->allocReg();
        return '  ' . $r . " = call i64 @manticore___mc_json_err(i64 -2)\n";
    }

    /** @param Node[] $args */
    private function jsonThrowTail(array $args, int $i, string $flags, string $err,
                                   int $enc, string $release): string
    {
        if (!$this->jsonMayThrow($args, $i)) { return ''; }
        $this->rt->needsExceptions = true;
        $mask = $enc !== 0 ? (4194304 | 512) : 4194304;
        $thrL = $this->ssa->allocLabel('json.throw');
        $okL = $this->ssa->allocLabel('json.ok');
        $joinL = $this->ssa->allocLabel('json.join');
        $bad = $this->ssa->allocReg();
        $out = '  ' . $bad . ' = icmp ne i64 ' . $err . ", 0\n";
        $m = $this->ssa->allocReg();
        $out .= '  ' . $m . ' = and i64 ' . $flags . ', ' . (string)$mask . "\n";
        $on = $this->ssa->allocReg();
        $out .= '  ' . $on . ' = icmp eq i64 ' . $m . ", 4194304\n";
        $cond = $this->ssa->allocReg();
        $out .= '  ' . $cond . ' = and i1 ' . $bad . ', ' . $on . "\n";
        $out .= '  br i1 ' . $cond . ', label %' . $thrL . ', label %' . $okL . "\n";
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $flagArg = $args[$i];
        $encArg = new \Compile\Mir\IntConst($enc, Type::int_());
        $out .= $thrL . ":\n" . $release;
        $out .= $this->emitNode(new \Compile\Mir\Call('__mc_json_throw', [$flagArg, $encArg], Type::void()));
        $out .= '  br label %' . $joinL . "\n";
        $out .= $okL . ":\n";
        $out .= $this->emitNode(new \Compile\Mir\Call('__mc_json_throw', [$flagArg, $encArg], Type::void()));
        $out .= '  br label %' . $joinL . "\n";
        $out .= $joinL . ":\n";
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        return $out;
    }

    /** The runtime the native encoder links. */
    private function jsonEncNeeds(): void
    {
        $this->rt->needsJsonEnc = true;
        $this->rt->needsRc = true;        // __mir_cell_retain / _drop (the JsonSerializable arm)
        $this->rt->needsIntStr = true;    // __mir_int_len / __mir_int_fmt + unbox_int
        $this->rt->needsStrRc = true;     // __mir_rc_release_str (float / object temps)
        $this->rt->needsConcat = true;    // __mir_strlen + string runtime decls
        $this->rt->needsTagged = true;    // box helpers for boxToCell
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        // NB: manticore___mc_json_enc / _numcheck are auto-injected as stdlib
        // externs (declare i64 @…(i64…)); do NOT re-declare them here.
    }

    /**
     * `json_encode($value, $flags, $depth)` — the native single-buffer encoder
     * ({@see \Compile\Mir\RuntimeLibrary::jsonEnc}) with every flag php has,
     * read at RUNTIME, so a `$flags` local costs nothing over a literal. The
     * result is `string|false`, a CELL: false when the walk failed, unless
     * JSON_PARTIAL_OUTPUT_ON_ERROR keeps what it wrote.
     * @param Node[] $args
     */
    private function biJsonEncode(array $args): string
    {
        $this->jsonEncNeeds();
        $out = $this->jsonIntOperand($args, 1, 0);
        $flags = $this->lastValue;
        $out .= $this->jsonIntOperand($args, 2, 512);
        $depth = $this->lastValue;
        $out .= $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $cell = $this->lastValue;
        $out .= $this->jsonThrowSnap($args, 1);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_json_encf(i64 ' . $cell . ', i64 ' . $flags
              . ', i64 ' . $depth . ")\n";
        // The encoder READ the cell into its own buffer and kept nothing.
        $out .= $this->cellBoxTempDrop($args[0]->type, $cell, $args[0]);
        $err = $this->ssa->allocReg();
        $out .= '  ' . $err . " = call i64 @manticore___mc_json_err(i64 -1)\n";
        $out .= $this->jsonThrowTail($args, 1, $flags, $err, 1,
            '  call void @__mir_rc_release_s(ptr ' . $reg . ")\n");
        $pf = $this->ssa->allocReg();
        $out .= '  ' . $pf . ' = and i64 ' . $flags . ", 512\n";
        $part = $this->ssa->allocReg();
        $out .= '  ' . $part . ' = icmp ne i64 ' . $pf . ", 0\n";
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = icmp eq i64 ' . $err . ", 0\n";
        $keep = $this->ssa->allocReg();
        $out .= '  ' . $keep . ' = or i1 ' . $ok . ', ' . $part . "\n";
        $keepL = $this->ssa->allocLabel('jenc.keep');
        $failL = $this->ssa->allocLabel('jenc.fail');
        $joinL = $this->ssa->allocLabel('jenc.join');
        $out .= '  br i1 ' . $keep . ', label %' . $keepL . ', label %' . $failL . "\n";
        $out .= $keepL . ":\n";
        $sc = $this->ssa->allocReg();
        $out .= '  ' . $sc . ' = call i64 @__manticore_box_ptr(ptr ' . $reg . ")\n";
        $out .= '  br label %' . $joinL . "\n";
        // A failed call answers false and the buffer it wrote is nobody's.
        $out .= $failL . ":\n";
        $out .= '  call void @__mir_rc_release_s(ptr ' . $reg . ")\n";
        $fc = $this->ssa->allocReg();
        $out .= '  ' . $fc . " = call i64 @__manticore_box_bool(i64 0)\n";
        $out .= '  br label %' . $joinL . "\n";
        $out .= $joinL . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = phi i64 [' . $sc . ', %' . $keepL . '], [' . $fc . ', %' . $failL . "]\n";
        // Both incoming values are a direct box call right above — boxed by
        // construction on both arms.
        $this->markCellBoxed($res);
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `__mc_json_encode_native($value, $flags, $depth)` — the encoder alone,
     * for the stdlib `json_encode` body (the call the inline path declined):
     * the raw buffer, with the outcome left in the error slot. Its PHP twin is
     * the compiled walker, for a compiler that does not know this builtin.
     * @param Node[] $args
     */
    private function biJsonEncodeNative(array $args): string
    {
        $this->jsonEncNeeds();
        $out = $this->emitIntArg($args[1]);
        $flags = $this->lastValue;
        $out .= $this->emitIntArg($args[2]);
        $depth = $this->lastValue;
        $out .= $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $cell = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_json_encf(i64 ' . $cell . ', i64 ' . $flags
              . ', i64 ' . $depth . ")\n";
        $out .= $this->cellBoxTempDrop($args[0]->type, $cell, $args[0]);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `__mc_ser_native($value)` — serialize() of the common shapes through the
     * native single-buffer writer ({@see \Compile\Mir\RuntimeLibrary::serEnc}).
     * Objects go through this module's per-class writers ({@see emitSerObjFn}).
     * The answer is "" for a value it does not own (a reference, a closure, a
     * class it bails on); the PHP body in the stdlib always answers "" and is
     * the bootstrap twin.
     * @param Node[] $args
     */
    private function biSerNative(array $args): string
    {
        $this->jsonEncNeeds();
        $this->rt->needsSerEnc = true;
        $this->rt->needsRc = true;
        $this->needsSerObjFn = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type);
        $cell = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_ser_encf(i64 ' . $cell . ', ptr @'
            . $this->mirHelperSym('__mir_sero') . ")\n";
        $out .= $this->cellBoxTempDrop($args[0]->type, $cell, $args[0]);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Whether the native serializer writes an object of `$cname` itself. It
     * bails (and the PHP walker serializes the whole value) on a class whose
     * form is not its slots: `__serialize` / `__sleep`, a date's `__mcJson`
     * state, a resource, an erased #[TypeDef] slot, a raw buffer or a
     * Throwable's trace slot.
     */
    private function serNativeOwns(string $cname, \Compile\Mir\ClassDef $cd): bool
    {
        if ($cd->isStruct || $cd->typeDefProp !== '') { return false; }
        if ($this->resolveMethodClass($cname, '__serialize') !== ''
            || $this->resolveMethodClass($cname, '__sleep') !== ''
            || $this->resolveMethodClass($cname, '__mcJson') !== '') { return false; }
        if ($this->classIsA($cname, 'Resource')) { return false; }
        foreach ($cd->propertyNames as $pn) {
            if (isset($cd->virtualProps[$pn])) { continue; }
            $pt = $cd->propertyTypes[$pn] ?? null;
            if ($pt === null) { return false; }
            if ($this->isBufSlot($cd, $pn) || $this->isThrowableTraceSlot($cd, $pn)) { return false; }
            $tdc = $pt->typeDefClass();
            if ($tdc !== null && isset($this->classes[$tdc]) && $this->classes[$tdc]->typeDefProp !== '') { return false; }
        }
        return true;
    }

    /**
     * `@__mir_sero(ptr slotp, ptr lp, ptr obj) -> i64`: the object arm of
     * `@__mir_ser_app` for this module's classes — a switch on the class id
     * whose arms each call one small per-class writer. 0 = not ours (the
     * caller falls back to the PHP walker). The serializer's state (buffer,
     * var-hash counter, seen map) is behind `slotp`; the caller has already
     * counted and recorded this object.
     */
    private function emitSerObjFn(): string
    {
        $helpers = '';
        $cases = '';
        $arms = '';
        $i = 0;
        foreach ($this->classes as $cname => $cd) {
            if (isset($this->enums[$cname]) || !$this->serNativeOwns((string)$cname, $cd)) { continue; }
            $sym = '@' . $this->mirHelperSym('__mir_sero_' . (string)$cd->classId);
            $helpers .= $this->emitSerObjClassFn($sym, (string)$cname, $cd);
            $cases .= '    i64 ' . (string)$cd->classId . ', label %c' . (string)$i . "\n";
            $arms .= 'c' . (string)$i . ":\n  %r" . (string)$i . ' = call i64 ' . $sym
                . "(ptr %slotp, ptr %lp, ptr %o)\n  ret i64 %r" . (string)$i . "\n";
            $i = $i + 1;
        }
        // An enum case is `E:<len>:"Enum:Case";`, one literal per case.
        foreach ($this->enums as $ename => $ed) {
            if ($ed->classId <= 0 || $ed->caseNames === []) { continue; }
            $disp = $this->displayClassName((string)$ename);
            $lits = [];
            foreach ($ed->caseNames as $cn) {
                $nm = $disp . ':' . $cn;
                $lits[] = 'ptr ' . $this->litStr('E:' . (string)\strlen($nm) . ':"' . $nm . '";');
            }
            $n = (string)\count($lits);
            $tbl = '@' . $this->mirHelperSym('__mir_sere_' . (string)$ed->classId);
            $helpers .= $tbl . ' = internal constant [' . $n . ' x ptr] [' . \implode(', ', $lits) . "]\n";
            $cases .= '    i64 ' . (string)$ed->classId . ', label %c' . (string)$i . "\n";
            $s = (string)$i;
            $arms .= 'c' . $s . ":\n"
                . '  %og' . $s . " = getelementptr inbounds i8, ptr %o, i64 16\n"
                . '  %ord' . $s . ' = load i64, ptr %og' . $s . "\n"
                . '  %lp' . $s . ' = getelementptr inbounds [' . $n . ' x ptr], ptr ' . $tbl . ', i64 0, i64 %ord' . $s . "\n"
                . '  %ls' . $s . ' = load ptr, ptr %lp' . $s . "\n"
                . '  %ln' . $s . ' = getelementptr inbounds i8, ptr %ls' . $s . ", i64 -16\n"
                . '  %ll' . $s . ' = load i64, ptr %ln' . $s . "\n"
                . '  call void @__mir_json_ncat(ptr %slotp, ptr %lp, ptr %ls' . $s . ', i64 %ll' . $s . ")\n"
                . "  ret i64 1\n";
            $i = $i + 1;
        }
        return $helpers
            . 'define linkonce_odr i64 @' . $this->mirHelperSym('__mir_sero') . "(ptr %slotp, ptr %lp, ptr %o) noinline {\nentry:\n"
            . "  %di = load i64, ptr %o\n  %dz = icmp eq i64 %di, 0\n  br i1 %dz, label %none, label %desc\n"
            . "desc:\n  %dp = inttoptr i64 %di to ptr\n  %cid = load i64, ptr %dp\n"
            . "  switch i64 %cid, label %none [\n" . $cases . "  ]\n"
            . "none:\n  ret i64 0\n" . $arms . "}\n\n";
    }

    /**
     * One class's writer: `O:<len>:"<Class>":<count>:{`, then `s:N:"<key>";`
     * and the slot's value per serialized slot (an uninitialized typed slot is
     * left out, keys visibility-mangled), then the dynamic bag under string
     * keys, then `}`. The count is a literal unless a slot may be
     * uninitialized or the class has a bag. A slot is read as a BORROWED cell
     * ({@see emitDeclaredPropCell}); a minted one is dropped after its write.
     */
    private function emitSerObjClassFn(string $sym, string $cname, \Compile\Mir\ClassDef $cd): string
    {
        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $this->ssa = new \Compile\Mir\SsaBuilder();
        $this->ssa->reset();
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $props = [];
        $maybe = 0;
        foreach ($cd->propertyNames as $pn) {
            if (isset($cd->virtualProps[$pn])) { continue; }
            $props[] = $pn;
            if ($cd->initChecked($pn)) { $maybe = $maybe + 1; }
        }
        $disp = $this->displayClassName($cname);
        $head = 'O:' . (string)\strlen($disp) . ':"' . $disp . '":';
        $bag = $cd->usesBag();
        $body = '';
        $bagP = '';
        if ($maybe === 0 && !$bag) {
            $lit = $head . (string)\count($props) . ':{';
            $body .= '  call void @__mir_json_ncat(ptr %slotp, ptr %lp, ptr ' . $this->litStr($lit) . ', i64 ' . (string)\strlen($lit) . ")\n";
        } else {
            $cnt = (string)(\count($props) - $maybe);
            foreach ($props as $pn) {
                if (!$cd->initChecked($pn)) { continue; }
                $ini = $this->emitInitTest('%o', $cd, $pn, $cd->propertyOffset($pn), '', $body);
                if ($ini === '') { $ini = 'true'; }
                $z = $this->ssa->allocReg();
                $c2 = $this->ssa->allocReg();
                $body .= '  ' . $z . ' = zext i1 ' . $ini . " to i64\n"
                    . '  ' . $c2 . ' = add i64 ' . $cnt . ', ' . $z . "\n";
                $cnt = $c2;
            }
            if ($bag) {
                $bg = $this->ssa->allocReg();
                $bw = $this->ssa->allocReg();
                $bz = $this->ssa->allocReg();
                $bagP = $this->ssa->allocReg();
                $bl = $this->ssa->allocReg();
                $c3 = $this->ssa->allocReg();
                $lHave = $this->ssa->allocLabel('sb.have');
                $lJoin = $this->ssa->allocLabel('sb.join');
                $lFrom = $this->ssa->allocLabel('sb.from');
                $body .= '  ' . $bg . ' = getelementptr inbounds i8, ptr %o, i64 ' . (string)$cd->bagOffset() . "\n"
                    . '  ' . $bw . ' = load i64, ptr ' . $bg . "\n"
                    . '  ' . $bagP . ' = inttoptr i64 ' . $bw . " to ptr\n"
                    . '  ' . $bz . ' = icmp eq i64 ' . $bw . ", 0\n"
                    . '  br label %' . $lFrom . "\n" . $lFrom . ":\n"
                    . '  br i1 ' . $bz . ', label %' . $lJoin . ', label %' . $lHave . "\n"
                    . $lHave . ":\n"
                    . '  ' . $bl . ' = call i64 @__mir_array_live_len(ptr ' . $bagP . ")\n"
                    . '  br label %' . $lJoin . "\n" . $lJoin . ":\n"
                    . '  ' . $c3 . ' = phi i64 [ 0, %' . $lFrom . ' ], [ ' . $bl . ', %' . $lHave . " ]\n";
                $c4 = $this->ssa->allocReg();
                $body .= '  ' . $c4 . ' = add i64 ' . $cnt . ', ' . $c3 . "\n";
                $cnt = $c4;
            }
            $body .= '  call void @__mir_json_ncat(ptr %slotp, ptr %lp, ptr ' . $this->litStr($head) . ', i64 ' . (string)\strlen($head) . ")\n"
                . '  call void @__mir_ser_cnt(ptr %slotp, ptr %lp, i64 ' . $cnt . ")\n";
        }
        foreach ($props as $pn) {
            $pt = $cd->propertyTypes[$pn];
            $lSkip = '';
            if ($cd->initChecked($pn)) {
                $ini = $this->emitInitTest('%o', $cd, $pn, $cd->propertyOffset($pn), '', $body);
                if ($ini !== '') {
                    $lSet = $this->ssa->allocLabel('so.set');
                    $lSkip = $this->ssa->allocLabel('so.skip');
                    $body .= '  br i1 ' . $ini . ', label %' . $lSet . ', label %' . $lSkip . "\n" . $lSet . ":\n";
                }
            }
            $key = $this->mangledPropKey($cd, $pn);
            $rec = 's:' . (string)\strlen($key) . ':"' . $key . '";';
            $body .= '  call void @__mir_json_ncat(ptr %slotp, ptr %lp, ptr ' . $this->litStr($rec) . ', i64 ' . (string)\strlen($rec) . ")\n";
            $body .= $this->emitDeclaredPropCell('%o', $cd, $pn, $pt, false);
            $boxed = $this->lastValue;
            $ok = $this->ssa->allocReg();
            $body .= '  ' . $ok . ' = call i64 @__mir_ser_app(ptr %slotp, ptr %lp, i64 ' . $boxed . ")\n";
            if ($this->propCellMode === 2) {
                $body .= '  call void @__mir_cell_drop(i64 ' . $boxed . ")\n";
            }
            $good = $this->ssa->allocReg();
            $lOk = $this->ssa->allocLabel('so.ok');
            $body .= '  ' . $good . ' = icmp ne i64 ' . $ok . ", 0\n"
                . '  br i1 ' . $good . ', label %' . $lOk . ", label %bail\n" . $lOk . ":\n";
            if ($lSkip !== '') { $body .= '  br label %' . $lSkip . "\n" . $lSkip . ":\n"; }
        }
        if ($bag) {
            $bz2 = $this->ssa->allocReg();
            $bok = $this->ssa->allocReg();
            $bgood = $this->ssa->allocReg();
            $lHave = $this->ssa->allocLabel('sb.walk');
            $lEnd = $this->ssa->allocLabel('sb.end');
            if ($bagP === '') {
                $bg = $this->ssa->allocReg();
                $bw = $this->ssa->allocReg();
                $bagP = $this->ssa->allocReg();
                $body .= '  ' . $bg . ' = getelementptr inbounds i8, ptr %o, i64 ' . (string)$cd->bagOffset() . "\n"
                    . '  ' . $bw . ' = load i64, ptr ' . $bg . "\n"
                    . '  ' . $bagP . ' = inttoptr i64 ' . $bw . " to ptr\n";
            }
            $body .= '  ' . $bz2 . ' = icmp eq ptr ' . $bagP . ", null\n"
                . '  br i1 ' . $bz2 . ', label %' . $lEnd . ', label %' . $lHave . "\n" . $lHave . ":\n"
                . '  ' . $bok . ' = call i64 @__mir_ser_ents(ptr %slotp, ptr %lp, ptr ' . $bagP . ", i64 1)\n"
                . '  ' . $bgood . ' = icmp ne i64 ' . $bok . ", 0\n"
                . '  br i1 ' . $bgood . ', label %' . $lEnd . ", label %bail\n" . $lEnd . ":\n";
        }
        $out = 'define internal i64 ' . $sym . "(ptr %slotp, ptr %lp, ptr %o) {\nentry:\n" . $body
            . "  call void @__mir_json_putc(ptr %slotp, ptr %lp, i64 125)\n  ret i64 1\nbail:\n  ret i64 0\n}\n\n";
        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        return $out;
    }

    /** The runtime the native unserializer links. */
    private function unserNeeds(): void
    {
        $this->rt->needsUnserDec = true;
        $this->rt->needsStrRc = true;     // __mir_rc_release_str on a key temp
        $this->rt->needsConcat = true;    // __mir_str_new
        $this->rt->needsTagged = true;    // the box_* helpers
        $this->rt->needsRc = true;        // __mir_cell_drop of a half-built array
        $this->libcExtra['strtod'] = \Compile\Mir\RuntimeLibrary::strtodDecl();
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
    }

    /**
     * `__mc_unser_native($data)` — unserialize() of scalars and arrays of them
     * ({@see \Compile\Mir\RuntimeLibrary::unserDec}). The cell is meaningful only
     * when `__mc_unser_ok()` answers 1 right after; otherwise the input holds
     * something the fast parser does not own and the caller runs the PHP parser.
     * The stdlib bodies (null / 0) are the bootstrap twins. @param Node[] $args
     */
    private function biUnserNative(array $args): string
    {
        $this->unserNeeds();
        $out = $this->emitPtrArg($args[0]);
        $sp = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_us_decf(ptr ' . $sp . ")\n";
        $out .= $this->freeStrTemp($args[0], $sp);
        $this->markCellBoxed($reg);
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** `__mc_unser_ok()` — 1 when the last `__mc_unser_native` parsed its input. */
    private function biUnserOk(): string
    {
        $this->unserNeeds();
        $reg = $this->ssa->allocReg();
        return $this->finishI64('  ' . $reg . " = load i64, ptr @__mir_us_ok\n", $reg);
    }

    /** The runtime the native decoder links. */
    private function jsonDecNeeds(): void
    {
        $this->rt->needsJsonDec = true;
        $this->rt->needsStrRc = true;     // __mir_rc_release_str on the key temp
        $this->rt->needsConcat = true;    // __mir_strlen / __mir_str_new / set_len
        $this->rt->needsTagged = true;    // the box_* helpers
        $this->rt->needsRc = true;        // __mir_cell_drop of a rejected document
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $this->libcExtra['strtod'] = \Compile\Mir\RuntimeLibrary::strtodDecl();
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
    }

    /**
     * Inline json_decode / json_validate need a `$depth` php accepts: a
     * literal one is checked here (a bad literal keeps the PHP body, which
     * throws), a runtime one at the call. @param Node[] $args
     */
    private function jsonDepthOk(array $args, int $i): bool
    {
        if (!isset($args[$i])) { return true; }
        $lit = Node::literalInt($args[$i]);
        if ($lit === null) { return $args[$i]->kind === Node::KIND_LOAD_LOCAL; }
        return $lit > 0 && $lit < 2147483647;
    }

    /** php's ValueErrors for a runtime `$depth`. */
    private function jsonDepthGuard(string $fn, string $depth, bool $literal): string
    {
        if ($literal) { return ''; }
        $lo = $this->ssa->allocReg();
        $out = '  ' . $lo . ' = icmp sle i64 ' . $depth . ", 0\n";
        $out .= $this->emitThrowIf($lo, 'ValueError',
            $fn . '(): Argument #' . ($fn === 'json_validate' ? '2' : '3') . ' ($depth) must be greater than 0');
        $hi = $this->ssa->allocReg();
        $out .= '  ' . $hi . ' = icmp sge i64 ' . $depth . ", 2147483647\n";
        $out .= $this->emitThrowIf($hi, 'ValueError',
            $fn . '(): Argument #' . ($fn === 'json_validate' ? '2' : '3') . ' ($depth) must be less than 2147483647');
        return $out;
    }

    /**
     * `json_decode($json, $associative, $depth, $flags)` — native recursive
     * descent ({@see \Compile\Mir\RuntimeLibrary::jsonDec}): a strict parser
     * with php's error codes, `$depth`, JSON_BIGINT_AS_STRING,
     * JSON_OBJECT_AS_ARRAY and the INVALID_UTF8 flags, all at RUNTIME. Returns
     * a NaN-boxed cell — null when the document was rejected, and the decoder
     * frees whatever it had built. `$associative` must be a literal (php's rule:
     * true → arrays; null → JSON_OBJECT_AS_ARRAY decides; false → stdClass).
     *
     * Inline in the PROGRAM's module, never through the stdlib body: building
     * a stdClass needs the class's layout and descriptor, which only a module
     * that has the class table can spell. @param Node[] $args
     */
    private function biJsonDecode(array $args): string
    {
        $this->jsonDecNeeds();
        $out = $this->jsonIntOperand($args, 3, 0);
        $flags = $this->lastValue;
        $out .= $this->jsonIntOperand($args, 2, 512);
        $depth = $this->lastValue;
        $out .= $this->jsonDepthGuard('json_decode', $depth,
            !isset($args[2]) || Node::literalInt($args[2]) !== null);
        $assoc = Node::literalBool($args[1] ?? null);
        if ($assoc !== null) {
            $mode = $assoc ? '1' : '0';
        } elseif (Node::literalInt($args[3] ?? null) !== null || !isset($args[3])) {
            $mode = ((Node::literalInt($args[3] ?? null) ?? 0) & 1) !== 0 ? '1' : '0';
        } else {
            $mode = $this->ssa->allocReg();
            $out .= '  ' . $mode . ' = and i64 ' . $flags . ", 1\n";
        }
        $out .= $this->emitPtrArg($args[0]);
        $sp = $this->lastValue;
        $out .= $this->jsonThrowSnap($args, 3);
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_json_decf(ptr ' . $sp . ', i64 ' . $mode
              . ', i64 ' . $depth . ', i64 ' . $flags . ")\n";
        $out .= $this->freeStrTemp($args[0], $sp);
        $err = $this->ssa->allocReg();
        $out .= '  ' . $err . " = call i64 @manticore___mc_json_err(i64 -1)\n";
        // A rejected document already answered null — nothing to release.
        $out .= $this->jsonThrowTail($args, 3, $flags, $err, 0, '');
        // Every `ret` of __mir_json_decf and its helpers is a box_* call: boxed
        // by construction.
        $this->markCellBoxed($reg);
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `json_validate($json, $depth, $flags)` — the native decoder's verdict,
     * the value discarded. php allows only JSON_INVALID_UTF8_IGNORE in
     * `$flags`; anything else keeps the PHP body, which says so.
     * @param Node[] $args
     */
    private function biJsonValidate(array $args): string
    {
        $this->jsonDecNeeds();
        $out = $this->jsonIntOperand($args, 2, 0);
        $flags = $this->lastValue;
        $out .= $this->jsonIntOperand($args, 1, 512);
        $depth = $this->lastValue;
        $out .= $this->jsonDepthGuard('json_validate', $depth,
            !isset($args[1]) || Node::literalInt($args[1]) !== null);
        $out .= $this->emitPtrArg($args[0]);
        $sp = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_json_decf(ptr ' . $sp . ', i64 1, i64 '
              . $depth . ', i64 ' . $flags . ")\n";
        $out .= $this->freeStrTemp($args[0], $sp);
        $out .= '  call void @__mir_cell_drop(i64 ' . $reg . ")\n";
        $err = $this->ssa->allocReg();
        $out .= '  ' . $err . " = call i64 @manticore___mc_json_err(i64 -1)\n";
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = icmp eq i64 ' . $err . ", 0\n";
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $ok . " to i64\n";
        return $this->finishI64($out, $z);
    }

    /**
     * `__mc_json_ser($obj)` — the value json encodes in the object's place
     * ({@see \Compile\Mir\RuntimeLibrary::jsonSer}); the stdlib identity body
     * is the bootstrap twin. The result is the caller's +1.
     * @param Node[] $args
     */
    private function biJsonSer(array $args): string
    {
        $this->rt->needsJsonSer = true;
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out = $this->emitNode($args[0]);
        $out .= $this->boxToCell($args[0]->type, $args[0]);
        $cell = $this->lastValue;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__mir_json_ser(i64 ' . $cell . ")\n";
        $out .= $this->cellBoxTempDrop($args[0]->type, $cell, $args[0]);
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($r);
        return $out;
    }

    /**
     * `__mir_str_replace_one($search, $replace, $subject)` — native single
     * pair worker (the stdlib str_replace loop's inner call). Two passes:
     * count matches to size the output exactly, then memcpy each inter-match
     * chunk straight subject→out (no per-chunk `substr` malloc, unlike the PHP
     * worker). @param Node[] $args
     */
    private function biStrReplaceOne(array $args, bool $ci = false): string
    {
        if ($ci) { $this->rt->needsStrCase = true; $this->rt->needsStrFind = true; $this->libcExtra['llvm.cttz.i16'] = 'declare i16 @llvm.cttz.i16(i16, i1)'; } else { $this->rt->needsStrReplaceOne = true; }
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
        $this->libcExtra['memmem'] = 'declare ptr @memmem(ptr, i64, ptr, i64)';
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $this->libcExtra['memchr'] = 'declare ptr @memchr(ptr, i32, i64)';
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $se = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $rp = $this->lastValue;
        $out .= $this->emitPtrArg($args[2]);
        $sj = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @' . ($ci ? '__mir_str_ireplace_one' : '__mir_str_replace_one') . '(ptr ' . $se
              . ', ptr ' . $rp . ', ptr ' . $sj . ")\n";
        $out .= $this->freeStrTemp($args[0], $se);
        $out .= $this->freeStrTemp($args[1], $rp);
        $out .= $this->freeStrTemp($args[2], $sj);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** `__mc_url_encode($s, $raw)` / `__mc_url_decode($s, $raw)`: whole-buffer
     *  percent codecs ({@see RuntimeLibrary::urlCodec}); the PHP bodies in
     *  Runtime/Stdlib/Encoding.php are the bootstrap fallback. @param Node[] $args */
    private function biUrlCodec(array $args, string $fn): string
    {
        $this->rt->needsUrlCodec = true;
        $this->rt->needsConcat = true;   // __mir_strlen
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $out = $this->emitPtrArg($args[0]);
        $s = $this->lastValue;
        $out .= $this->emitNode($args[1]);
        $out .= $this->coerceToI64();
        $raw = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @' . $fn . '(ptr ' . $s . ', i64 ' . $raw . ")\n";
        $out .= $this->freeStrTemp($args[0], $s);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** True for `substr_count($h, $n)` with the offset/length defaults the call
     *  lowering fills in (`0`, `null`): the whole-string count the builtin does. */
    /**
     * @param Node[] $args
     */
    private function substrCountPlain(array $args): bool
    {
        $c = \count($args);
        if ($c === 2) { return true; }
        if ($c < 3 || $c > 4) { return false; }
        if (Node::literalInt($args[2]) !== 0) { return false; }
        return $c === 3 || $args[3]->kind === Node::KIND_NULL_CONST;
    }

    /** `substr_count($h, $n)` (2-arg form): memchr/memmem loop, binary-safe;
     *  the PHP body in Runtime/Stdlib/Strings.php is the bootstrap fallback.
     *  @param Node[] $args */
    private function biSubstrCount(array $args): string
    {
        $this->rt->needsStrFind = true;
        $this->rt->needsConcat = true;   // __mir_strlen
        $this->libcExtra['memmem'] = 'declare ptr @memmem(ptr, i64, ptr, i64)';
        $this->libcExtra['memcmp'] = 'declare i32 @memcmp(ptr, ptr, i64)';
        $this->libcExtra['memchr'] = 'declare ptr @memchr(ptr, i32, i64)';
        $out = $this->emitPtrArg($args[0]);
        $h = $this->lastValue;
        $out .= $this->emitPtrArg($args[1]);
        $n = $this->lastValue;
        $out .= $this->throwIfEmptyStr($args[1], $n, 'substr_count', 'substr_count(): Argument #2 ($needle) must not be empty');
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_substr_count(ptr ' . $h . ', ptr ' . $n . ")\n";
        $out .= $this->freeStrTemp($args[0], $h);
        $out .= $this->freeStrTemp($args[1], $n);
        return $this->finishI64($out, $reg);
    }

    /** Write a relocated vec ptr back through `$arrNode`'s local or
     * property storage (shared by array_unshift / future realloc ops). */
    private function vecWriteBack(Node $arrNode, string $arr2, bool $asCell = false): string
    {
        if ($arrNode->kind === Node::KIND_ARRAY_ACCESS && $this->elemMutNode === $arrNode) {
            // Into the element slot mutArrayCow separated, in the outer array's repr; any other
            // element base is a nested store, re-stored into its parent below.
            return '  store ptr ' . $arr2 . ', ptr ' . $this->elemMutSlot . "\n";
        }
        if ($arrNode->kind === Node::KIND_LOAD_LOCAL) {
            $name = $arrNode->name;
            // Global-backed (`global $arr`): the (possibly realloced) buffer must
            // be stored back into the module cell so `$arr[] = …` inside one
            // function is visible to `__main` and every other `global $arr` scope.
            // Without this the append result is discarded and the global keeps the
            // stale base.
            if (isset($this->locals->globalBacked[$name])) {
                $asI = $this->ssa->allocReg();
                // A `$GLOBALS`-viewed cell holds the buffer BOXED (flat), as the
                // plain store into it does ({@see EmitLlvmLocals::boxForViewSlot}).
                $out = $this->packArrayBack($arr2, $asI, $asCell || $this->isGlobalsViewName($name));
                $out .= '  store i64 ' . $asI . ', ptr '
                      . $this->locals->globalBacked[$name] . "\n";
                return $out;
            }
            if (!isset($this->locals->slots[$name])) { return ''; }
            $asI = $this->ssa->allocReg();
            $out = $this->packArrayBack($arr2, $asI, $asCell);
            if (isset($this->locals->refLocals[$name])) {
                // By-ref param: the slot holds the CALLER's address — store the
                // (possibly realloced) buffer THROUGH it, so `$arr[] = …` on a
                // `&$arr` is visible to the caller. Writing the slot directly
                // would clobber the address and leave the caller's array stale.
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
                $p = $this->ssa->allocReg();
                $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
                $out .= '  store i64 ' . $asI . ', ptr ' . $p . "\n";
            } else {
                $out .= '  store i64 ' . $asI . ', ptr ' . $this->locals->slots[$name] . "\n";
            }
            return $out;
        }
        if ($arrNode->kind === Node::KIND_PROPERTY_ACCESS
            && $this->propertyOffsetOrNull($arrNode->object, $arrNode->property) === null) {
            // An ERASED receiver (`$s` a cell after `$s = 0; … $s = new S2()`)
            // has no static slot: the relocated buffer goes back through the
            // shared class_id writer, as the plain store does
            // ({@see EmitLlvmObjects::emitCellStoreProperty}). The static arm
            // below inttoptr'd the TAGGED receiver and wrote a guessed offset —
            // `array_shift($s->j)` SIGSEGV'd storing through 0xfff8….
            $out = $this->emitObjPtrOf($arrNode->object);
            $objp = $this->lastValue;
            $this->rt->needsTagged = true;
            $cv = $this->ssa->allocReg();
            $out .= '  ' . $cv . ' = call i64 @__manticore_box_array(ptr ' . $arr2 . ")\n";
            $out .= '  call void ' . $this->cellPropertyWriteHelper($arrNode->property)
                  . '(ptr ' . $objp . ', i64 ' . $cv . ")\n";
            return $out;
        }
        if ($arrNode->kind === Node::KIND_PROPERTY_ACCESS) {
            $out = $this->emitNode($arrNode->object);
            $out .= $this->coerceToPtr();
            $objp = $this->lastValue;
            $out .= $this->propSlotGep($arrNode->object, $objp, $arrNode->property);
            $g = $this->lastValue;
            $asI = $this->ssa->allocReg();
            $out .= $this->packArrayBack($arr2, $asI, $asCell);
            // A slot a `&` bound holds `cell(REF, box)`: the buffer is the box's, and the
            // binding stays. The count moved with the buffer, so nothing is dropped here.
            if ($asCell && $this->propMayHoldRef($arrNode->object, null, $arrNode->property)) {
                $out .= $this->refSlotTargetIr($g);
                $g = $this->lastValue;
            }
            $out .= '  store i64 ' . $asI . ', ptr ' . $g . "\n";
            $out .= $this->emitInitMark($objp, $this->initMapHolder($arrNode->object, $arrNode->property),
                $arrNode->property, $this->propertyOffsetOrNull($arrNode->object, $arrNode->property) ?? -1, $g);
            return $out;
        }
        // Nested element store (`$m[k][...] = v`): the modified inner array
        // must be re-stored into the parent at its key, and the (possibly
        // realloced) parent threaded further up the chain. Without this the
        // inner mutation lands on a copy the parent never sees.
        if ($arrNode->kind === Node::KIND_ARRAY_ACCESS) {
            $parentCell = $arrNode->array->type->kind === Type::KIND_CELL;
            $out = $this->emitNode($arrNode->array);
            $out .= $parentCell ? $this->cellToPtr() : $this->coerceToPtr();
            $parentPtr = $this->lastValue;
            // The inner array is stored back as the parent's element; box it
            // when the parent holds cells (mixed/cell element type). A parent
            // that is ITSELF a cell (`$g[a][b][c]`: the middle `$g[a]` reads out
            // of a cell array as a bare cell — {@see InferNodes::inferArrayAccess})
            // is a mixed container whose elements are cells, so box there too,
            // else the deeper level stores the middle array RAW → var_dump garbage.
            $innerCell = $parentCell
                || ($arrNode->array->type->element !== null
                    && $arrNode->array->type->element->kind === Type::KIND_CELL);
            $valI = $this->ssa->allocReg();
            $out .= $this->packArrayBack($arr2, $valI, $innerCell);
            // An ERASED parent (`array $c` taking a typed array from one caller and a
            // json_decode cell array from another) is described only by its runtime
            // hint: the inner array goes in boxed when the buffer is CELL-hinted and
            // raw otherwise, as a plain raw element store does ({@see emitElemEncodeRaw}).
            $erasedParent = !$innerCell && $arrNode->array->type->kind === Type::KIND_UNKNOWN;
            if ($erasedParent) {
                $encRaw = $this->ssa->allocReg();
                $out .= '  ' . $encRaw . ' = call i64 @__mir_elem_encode_raw(ptr ' . $parentPtr . ', i64 ' . $valI . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR . ", i64 0)\n";
                $this->markCellProbed($encRaw);
                $valI = $encRaw;
            }
            // A boxed inner array lands in the parent through a bare set: describe
            // the parent as a CELL buffer first, as a plain element store does
            // ({@see emitElemEncode}). Left undescribed (hint 0, repr 0), a runtime
            // walker - spread, merge, copy - takes no count on the inner arrays it
            // copies out, and the copy's release frees them under the parent.
            if ($innerCell) {
                $enc = $this->ssa->allocReg();
                $out .= '  ' . $enc . ' = call i64 @__mir_elem_encode(ptr ' . $parentPtr . ', i64 ' . $valI . ")\n";
                $valI = $enc;
            }
            $keyIsCell = $this->keyRidesCellChannel($arrNode->index);
            $keyIsString = !$keyIsCell
                && ($arrNode->index->type->kind === Type::KIND_STRING
                    || $arrNode->index->kind === Node::KIND_STRING_CONST);
            // The parent's slot may hold a REFERENCE (`$v = [&$b]; $v[0][] = 2`):
            // the inner array was reached THROUGH it, so it goes back through it
            // too, the way a plain element store does ({@see emitElemWriteThrough}).
            // A bare set replaced the binding with the buffer — the reference was
            // lost, and the buffer, now in two slots on one count, freed twice.
            // Only a cell-elemented parent can hold a REF cell.
            $throughRef = $innerCell && $this->rt->needsRefCells;
            $outerWrote = $this->elemWroteThroughRef;
            $parent2 = $this->ssa->allocReg();
            if ($keyIsCell) {
                $this->rt->needsCellKey = true;
                $out .= $this->emitNode($arrNode->index);
                $out .= $this->coerceToI64();
                $key = $this->lastValue;
                if ($throughRef) {
                    $cur = $this->ssa->allocReg();
                    $out .= '  ' . $cur . ' = call i64 @__mir_array_get_cell(ptr ' . $parentPtr . ', i64 ' . $key . ")\n";
                    $out .= $this->emitElemWriteThrough($cur, $valI);
                    $valI = $this->elemValReg;
                }
                $out .= '  ' . $parent2 . ' = call ptr @__mir_array_set_cell(ptr '
                      . $parentPtr . ', i64 ' . $key . ', i64 ' . $valI . ")\n";
            } elseif ($keyIsString) {
                $out .= $this->emitNode($arrNode->index);
                $out .= $this->coerceToPtr();
                $key = $this->lastValue;
                if ($throughRef) {
                    $cur = $this->ssa->allocReg();
                    $out .= '  ' . $cur . ' = call i64 @__mir_array_get_str(ptr ' . $parentPtr . ', ptr ' . $key
                          . $this->litKeyHashArgs($arrNode->index) . ")\n";
                    $out .= $this->emitElemWriteThrough($cur, $valI);
                    $valI = $this->elemValReg;
                }
                $out .= '  ' . $parent2 . ' = call ptr @__mir_array_set_str(ptr '
                      . $parentPtr . ', ptr ' . $key . ', i64 ' . $valI
                      . $this->litKeyHashArgs($arrNode->index) . ")\n";
            } else {
                $out .= $this->emitNode($arrNode->index);
                $out .= $this->coerceToI64();
                $idx = $this->lastValue;
                if ($throughRef) {
                    $cur = $this->ssa->allocReg();
                    $out .= '  ' . $cur . ' = call i64 @__mir_array_get_int(ptr ' . $parentPtr . ', i64 ' . $idx . ")\n";
                    $out .= $this->emitElemWriteThrough($cur, $valI);
                    $valI = $this->elemValReg;
                }
                $out .= '  ' . $parent2 . ' = call ptr @__mir_array_set_int(ptr '
                      . $parentPtr . ', i64 ' . $idx . ', i64 ' . $valI . ")\n";
            }
            $this->elemWroteThroughRef = $outerWrote;
            // A RAW inner array written back into an ERASED parent: describe it
            // the way the plain erased store of an array value does, or a
            // reader of the unstamped buffer takes the pointer for an int.
            if (!$innerCell && !$parentCell
                && ($erasedParent || ($arrNode->array->type->isArray()
                    && ($arrNode->array->type->element === null
                        || $arrNode->array->type->element->kind === Type::KIND_UNKNOWN)))) {
                $out .= '  call void @__mir_elem_stamp_raw(ptr ' . $parent2 . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_REPR_ARR . ")\n";
            }
            $out .= $this->vecWriteBack($arrNode->array, $parent2, $parentCell);
            return $out;
        }
        // `Class::$arr[k] = v` — thread the (possibly realloced) buffer back
        // into the static-property global cell, else the next read reloads the
        // stale pre-grow pointer (a first string-keyed store reallocs from the
        // empty `[]` default → the write is silently lost).
        if ($arrNode->kind === Node::KIND_STATIC_PROP) {
            $asI = $this->ssa->allocReg();
            $out = $this->packArrayBack($arr2, $asI, $asCell);
            $out .= '  store i64 ' . $asI . ', ptr ' . $arrNode->global . "\n";
            return $out;
        }
        return '';
    }

    /**
     * Emit the i64 written back into an array-holding slot. A cell-typed slot
     * (mixed property / param) must hold a NaN-boxed array cell, not a raw
     * pointer — else a later tag-checking consumer (is_array / var_dump)
     * misreads it; box back when $asCell. $reg is the pre-allocated dest SSA.
     */
    private function packArrayBack(string $ptr, string $reg, bool $asCell): string
    {
        if ($asCell) {
            $this->rt->needsTagged = true;
            return '  ' . $reg . ' = call i64 @__manticore_box_array(ptr ' . $ptr . ")\n";
        }
        return '  ' . $reg . ' = ptrtoint ptr ' . $ptr . " to i64\n";
    }

    /**
     * Finish a builtin whose i64 result carries the vec element type:
     * bitcast to double when InferTypes flavoured the call float, else
     * leave the i64 carrier (ptr-flavoured types ride the i64 too).
     */
    private function finishElem(Call $c, string $reg): string
    {
        if ($c->type->kind === Type::KIND_FLOAT) {
            $f = $this->ssa->allocReg();
            $this->lastValue = $f;
            $this->lastValueType = 'double';
            return '  ' . $f . ' = bitcast i64 ' . $reg . " to double\n";
        }
        $isPtr = $c->type->kind === Type::KIND_STRING
            || $c->type->kind === Type::KIND_ARRAY
            || $c->type->kind === Type::KIND_OBJ;
        if ($isPtr) {
            // The element rides the vec as an i64 carrier; surface it as a
            // real ptr so string/obj/array consumers (echo %s, etc.) type.
            $p = $this->ssa->allocReg();
            $this->lastValue = $p;
            $this->lastValueType = 'ptr';
            return '  ' . $p . ' = inttoptr i64 ' . $reg . " to ptr\n";
        }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return '';
    }
}
